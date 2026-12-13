<?php
declare(strict_types=1);
require_once __DIR__.'/location-engine.php';

function llama_resource_address_ready(PDO $db): bool {
    try {
        $db->query('SELECT address_tags FROM osm_nearest_services LIMIT 0');
        $db->query('SELECT resource_id FROM resource_address_enrichment LIMIT 0');
        return true;
    } catch (PDOException $e) {
        if (in_array($e->getCode(),['42S02','42S22'],true)) return false;
        throw $e;
    }
}

function llama_resource_address_missing(string $alias='r'): string {
    return '('.implode(' OR ',array_map(static fn($key)=>"TRIM(COALESCE($alias.$key,''))=''",array_keys(llama_location_address_fields()))).')';
}

/** Recover exact source tags from the latest matching reference, previously
 * saved source scan, or immutable publication baseline. Do not reuse moved
 * objects, held identities or source scans that indicated changed access. */
function llama_resource_cached_osm_address(PDO $db,array $r): array {
    if (($r['source_provider'] ?? '')!=='OpenStreetMap' || !preg_match('~^(node|way|relation)/([1-9][0-9]*)$~D',(string)($r['source_external_id'] ?? ''),$identity)) return [];
    try {
        $stmt=$db->prepare("SELECT region,source_snapshot FROM osm_resource_publications WHERE resource_id=? AND disposition='published' AND osm_type=? AND osm_id=?");
        $stmt->execute([$r['id'],$identity[1],$identity[2]]);
        $p=$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02') return [];
        throw $e;
    }
    if (!$p) return [];
    $base=json_decode((string)$p['source_snapshot'],true);
    if (!isset($base['latitude'],$base['longitude']) || abs((float)$base['latitude']-(float)$r['latitude'])>0.000001
        || abs((float)$base['longitude']-(float)$r['longitude'])>0.000001) return [];
    try {
        $facts=$db->prepare('SELECT tags,review_reason FROM osm_resource_enrichment_facts WHERE region=? AND osm_type=? AND osm_id=?');
        $facts->execute([$p['region'],$identity[1],$identity[2]]);
        $f=$facts->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if ($e->getCode()!=='42S02') throw $e;
        $f=false;
    }
    if ($f && !in_array($f['review_reason'],[null,'','No additional blank fields could be filled','Opening hours require review'],true)) return [];
    $q=$db->prepare('SELECT latitude,longitude,address_tags FROM osm_nearest_services WHERE region=? AND osm_type=? AND osm_id=? AND address_tags IS NOT NULL');
    $q->execute([$p['region'],$identity[1],$identity[2]]);
    $tags=[];
    while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
        if (abs((float)$row['latitude']-(float)$r['latitude'])>0.000001 || abs((float)$row['longitude']-(float)$r['longitude'])>0.000001) continue;
        $tags=array_replace($tags,llama_osm_address_tags(json_decode((string)$row['address_tags'],true) ?: []));
    }
    return array_replace(llama_osm_address_tags($base['address_tags'] ?? []),$tags,
        $f?llama_osm_address_tags(json_decode((string)$f['tags'],true) ?: []):[]);
}

/** One bounded local transaction. A cursor makes a full pass finite even
 * when some rural records legitimately have incomplete addresses. The button can rerun
 * against new cached facts later, without any request or usage charges. */
function llama_resource_address_step(PDO $db,string $state='',int $afterId=0): array {
    if (!llama_resource_address_ready($db)) throw new RuntimeException('Address enrichment storage is unavailable.');
    llama_postal_city_reference();
    $lock='llama-address-enrichment-'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $stmt=$db->prepare('SELECT GET_LOCK(?,0)');$stmt->execute([$lock]);
    if ((int)$stmt->fetchColumn()!==1) throw new RuntimeException('Another address job is running.');
    try {
        $db->beginTransaction();
        $sql="SELECT r.*,e.candidate AS lookup_candidate,e.applied_fields AS lookup_applied,e.latitude AS lookup_lat,e.longitude AS lookup_lon,e.status AS lookup_status
            FROM resources r LEFT JOIN resource_address_enrichment e ON e.resource_id=r.id
            WHERE r.id>? AND r.is_active=1 AND r.parent_place_id IS NULL AND ".llama_resource_address_missing();
        $params=[max(0,$afterId)];
        if ($state!=='') {$sql.=' AND r.state_region=?';$params[]=$state;}
        $stmt=$db->prepare($sql.' ORDER BY r.id LIMIT 100 FOR UPDATE');
        $stmt->execute($params);$rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {$db->commit();return ['done'=>true,'next_id'=>$afterId,'processed'=>0,'cities_saved'=>0,'zip_saved'=>0,'fields_saved'=>0,'completed_addresses'=>0,'unresolved'=>0,'requests'=>0];}
        $saveHistory=$db->prepare("INSERT INTO resource_address_enrichment (resource_id,latitude,longitude,status,candidate,applied_fields)
            VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE latitude=VALUES(latitude),longitude=VALUES(longitude),
            status=VALUES(status),candidate=VALUES(candidate),applied_fields=VALUES(applied_fields),updated_at=CURRENT_TIMESTAMP");
        $cities=$zips=$unresolved=$fieldCount=$completed=0;
        foreach ($rows as $r) {
            $afterId=(int)$r['id'];
            $same=$r['lookup_lat']!==null && (string)$r['lookup_lat']===(string)$r['latitude'] && (string)$r['lookup_lon']===(string)$r['longitude'];
            $candidate=$same?json_decode((string)$r['lookup_candidate'],true):[];
            $candidate=is_array($candidate)?$candidate:[];
            $history=$same?json_decode((string)$r['lookup_applied'],true):[];
            $history=is_array($history)?$history:[];
            $result=llama_location_resolve_address($db,$r,$candidate,llama_resource_cached_osm_address($db,$r));
            $fields=$result['fields'];
            if ($fields) {
                // The row is already locked; update only the fixed resolver keys.
                $set=[];$params=[];
                foreach (llama_location_address_fields() as $key=>$max) {
                    if (!isset($fields[$key])) continue;
                    $set[]=$key.'=?';$params[]=$fields[$key];
                }
                $params[]=$afterId;
                $write=$db->prepare('UPDATE resources SET '.implode(',',$set).' WHERE id=?');
                $write->execute($params);
                if ($write->rowCount()!==1) throw new RuntimeException('Resource changed during local address completion.');
                $cities+=isset($fields['city'])?1:0;
                $zips+=isset($fields['postal_code'])?1:0;
                $fieldCount+=count($fields);
                $history=array_replace($history,$fields);
            }
            if ($result['missing']) ++$unresolved; else ++$completed;
            // Preserve legacy evidence and city provenance for public display.
            if (isset($fields['city'])) {
                $candidate['postal_city_v1']=['source'=>$result['source'],'reason'=>$result['reason'],
                    'fields'=>array_intersect_key($fields,['city'=>true,'postal_code'=>true]),'details'=>$result['details']];
            }
            $priorSources=$candidate['address_completion']['sources'] ?? [];
            $candidate['address_completion']=['sources'=>array_replace(is_array($priorSources)?$priorSources:[],$result['sources']),
                'reason'=>$result['reason'],'missing'=>$result['missing']];
            $status=!$result['missing']?'filled':($history?'partial':(!empty($candidate['fields'])?'review':'none'));
            $saveHistory->execute([$afterId,$r['latitude'],$r['longitude'],$status,
                json_encode($candidate,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),json_encode((object)$history,JSON_THROW_ON_ERROR)]);
        }
        $db->commit();
        return ['done'=>false,'next_id'=>$afterId,'processed'=>count($rows),'cities_saved'=>$cities,'zip_saved'=>$zips,'fields_saved'=>$fieldCount,'completed_addresses'=>$completed,'unresolved'=>$unresolved,'requests'=>0];
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}
