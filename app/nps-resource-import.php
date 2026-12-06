<?php
declare(strict_types=1);

require_once __DIR__.'/research-scout-resources.php';

/** Shared amenity presence does not identify a building or its GPS pin.
 * Reuse the established Resource vocabulary; do not turn WiFi, camp hosts,
 * or unspecified camp-store services into physical facilities. */
function llama_nps_resource_candidates(array $raw): array
{
    $answers=llama_nps_report_candidates($raw);
    $defs=llama_research_resource_definitions();
    $out=[];
    foreach (['amenity_toilets','amenity_potable_water','amenity_showers','amenity_laundry','amenity_dump_station','amenity_trash'] as $key) {
        $answer=$answers[$key] ?? null;
        if (!$answer || !in_array($answer['input'],$defs[$key]['values'],true)) continue;
        $value=$answer['input'];
        $out[$key]=$defs[$key]+['key'=>$key,'value'=>$value,'path'=>$answer['path'],'evidence'=>$answer['evidence'],
            'status'=>$key==='amenity_potable_water' && $value==='2' ? 'seasonal':'unknown'];
    }
    return $out;
}

function llama_nps_resource_storage_ready(PDO $db): bool
{
    if (!admin_resources_tables_ready($db) || !llama_resource_parent_place_ready($db)) return false;
    $q=$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='resources' AND COLUMN_NAME IN ('latitude','longitude') AND IS_NULLABLE='YES'");
    return (int)$q->fetchColumn()===2;
}

/** Caller owns the Place lock and transaction. Only positive official facts
 * that match current canonical answers may create unmapped Resources. Do
 * not automatically attach nearby mapped records on aggregate evidence. */
function llama_nps_resource_apply(PDO $db,int $placeId,int $actor,array $source,?array $mapped=null): array
{
    if (!$db->inTransaction() || $actor<1 || $placeId<1) throw new InvalidArgumentException('Authorized Place transaction required.');
    $candidates=$mapped ?? llama_nps_resource_candidates($source['raw']);
    $out=['added'=>0,'held'=>0,'existing'=>0,'outcomes'=>[]];
    if (!$candidates) return $out;
    $url=trim((string)($source['source_url'] ?? ''));
    if (!llama_nps_resource_storage_ready($db) || !llama_report_current_store_available($db)
        || !filter_var($url,FILTER_VALIDATE_URL) || strtolower((string)parse_url($url,PHP_URL_SCHEME))!=='https') {
        $out['held']=count($candidates);return $out;
    }
    $current=llama_place_report_current_place_answers($db,$placeId);
    $map=llama_research_resource_map_candidates($db,$placeId);
    $findings=llama_research_resource_match_findings($candidates,$map);
    $q=$db->prepare('SELECT r.id,r.name,r.resource_type,s.service_type FROM resources r
        LEFT JOIN resource_services s ON s.resource_id=r.id WHERE r.parent_place_id=? FOR UPDATE');
    $q->execute([$placeId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $identityLookup=$db->prepare("SELECT id FROM resources WHERE source_provider='National Park Service' AND source_external_id=? LIMIT 1 FOR UPDATE");
    $created=[];
    foreach ($findings as $key=>$candidate) {
        $id='campground:'.$source['record_id'].':'.$key;
        $name=mb_substr($map['place_name'],0,110).' - '.$candidate['name'];
        $identityLookup->execute([$id]);
        if ($identityLookup->fetchColumn() || llama_research_resource_duplicate(array_replace($candidate,['name'=>$name]),$rows)) {
            $out['existing']++;$out['outcomes'][$key]='Existing Resource or source identity preserved.';continue;
        }
        if (llama_research_resource_confirmed_value($current,$key)!==$candidate['value']) {
            $out['held']++;$out['outcomes'][$key]='Current Place answer is missing or differs.';continue;
        }
        if (!$map['complete'] || !empty($candidate['mapped_matches'])) {
            $out['held']++;$out['outcomes'][$key]='Nearby matching Resources or incomplete map scan; review before creating.';continue;
        }
        $evidence=is_array($candidate['evidence']) ? implode('; ',array_map('strval',$candidate['evidence'])) : (string)$candidate['evidence'];
        $notes='NPS reports this shared amenity at the campground. Exact location, quantity, hours, fees and access policy have not been established. Source: '.$candidate['path'].' = '.$evidence;
        $service=$candidate['service'];
        $candidateUrl=$candidate['source_url'] ?? $url;
        if (!filter_var($candidateUrl,FILTER_VALIDATE_URL) || strtolower((string)parse_url($candidateUrl,PHP_URL_SCHEME))!=='https') $candidateUrl=$url;
        $rid=admin_resource_save($db,$actor,0,[
            'parent_place_id'=>$placeId,'name'=>$name,'resource_type'=>$candidate['type'],'coordinates'=>'',
            'marker_service_type'=>$service,'status'=>$candidate['status'],'hours_mode'=>'unknown','access_policy'=>'unknown',
            'services'=>[$service=>['enabled'=>'1','status'=>$candidate['status'],'fee_status'=>'unknown']],
            'source_provider'=>'National Park Service','source_external_id'=>$id,'source_url'=>$candidateUrl,'notes'=>$notes,
        ],true);
        $created[$key]=['resource_id'=>$rid,'path'=>$candidate['path'],'evidence'=>$candidate['evidence']];
        $rows[]=['id'=>$rid,'name'=>$name,'resource_type'=>$candidate['type'],'service_type'=>$service];
        $out['added']++;$out['outcomes'][$key]='Created without a GPS pin.';
    }
    if ($created) admin_users_audit($db,$actor,null,'nps.place_resources_applied','Created unmapped linked Resources from official NPS campground amenities.',
        ['place_id'=>$placeId,'provider'=>'nps','source_id'=>$source['record_id'],'source_hash'=>$source['source_hash'],
            'source_url'=>$url,'resources'=>$created,'outcomes'=>$out['outcomes']]);
    return $out;
}

function llama_nps_resource_preview(PDO $db,?array $linked,array $raw): array
{
    $candidates=llama_nps_resource_candidates($raw);
    $ready=llama_nps_resource_storage_ready($db);
    if (!$linked || !$ready || !$candidates || !in_array($linked['status'],['active','featured'],true))
        return ['ready'=>$ready,'candidates'=>$candidates];
    return ['ready'=>true,'candidates'=>llama_research_resource_match_findings($candidates,
        llama_research_resource_map_candidates($db,(int)$linked['id']))];
}
