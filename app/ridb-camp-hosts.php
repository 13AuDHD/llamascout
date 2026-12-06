<?php
declare(strict_types=1);

require_once __DIR__.'/ridb-import.php';
require_once __DIR__.'/admin-resources.php';

/** Import only explicit Host records from the selected cached facility.
 * Never use the campground centroid or infer firewood, hours, fees or access. */
function llama_ridb_camp_host_candidates(PDO $cache,string $facilityId): array
{
    $q=$cache->prepare('SELECT ridb_campsite_id,source_json FROM ridb_campsites WHERE ridb_facility_id=? ORDER BY ridb_campsite_id LIMIT 1001');
    $q->execute([$facilityId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows)>1000) throw new RuntimeException('Facility inventory exceeds the Host review limit.');
    $out=[];
    foreach ($rows as $row) {
        $raw=json_decode((string)$row['source_json'],true);
        $id=(string)$row['ridb_campsite_id'];
        if (!is_array($raw) || !preg_match('/^[0-9]{1,30}$/D',$id)
            || llama_ridb_site_record_kind($raw)!=='camp_host'
            || llama_ridb_site_identity_value($raw,['CampsiteID','campsiteID'])!==$id) continue;
        $e=llama_ridb_site_source_evidence($raw,$facilityId);
        if ($e['scope']!==$facilityId) continue;
        [$lat,$lon]=llama_ridb_import_coordinate_pair(
            llama_ridb_record_value($raw,['CampsiteLatitude','Latitude','latitude']),
            llama_ridb_record_value($raw,['CampsiteLongitude','Longitude','longitude']));
        $out[$id]=['id'=>$id,'label'=>$e['name'],'latitude'=>$lat,'longitude'=>$lon];
    }
    return $out;
}

/** Resource write is separate from the already committed facility import.
 * Existing Site ownership or possible Host matches require human review. */
function llama_ridb_camp_hosts_import(PDO $db,PDO $cache,int $placeId,int $actor,string $facilityId): array
{
    $out=['added'=>0,'existing'=>0,'held'=>0];
    $candidates=llama_ridb_camp_host_candidates($cache,$facilityId);
    if (!$candidates) return $out;
    if ($placeId<1 || $actor<1 || $db->inTransaction()) throw new InvalidArgumentException('Valid Place and import actor required.');
    if (!admin_resources_tables_ready($db) || !llama_resource_parent_place_ready($db))
        return array_replace($out,['held'=>count($candidates)]);
    $db->beginTransaction();
    try {
        llama_ridb_site_lock_place($db,$placeId);
        if (llama_ridb_import_find_place($db,$facilityId)!==$placeId) throw new RuntimeException('Facility is not linked to this Place.');
        $q=$db->prepare("SELECT id,name,latitude,longitude,source_provider,source_external_id FROM resources WHERE parent_place_id=? AND resource_type='camp_host' FOR UPDATE");
        $q->execute([$placeId]);$hosts=$q->fetchAll(PDO::FETCH_ASSOC);
        $identity=$db->prepare("SELECT id,parent_place_id FROM resources WHERE source_provider='RIDB' AND source_external_id=? LIMIT 1");
        $site=$db->prepare("SELECT id FROM place_campsites WHERE source_provider='ridb' AND source_external_id=? LIMIT 1");
        $created=[];
        foreach ($candidates as $candidate) {
            $id=$candidate['id'];$external='campsite:'.$id;
            $identity->execute([$external]);$existing=$identity->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $out[(int)$existing['parent_place_id']===$placeId?'existing':'held']++;
                continue;
            }
            $site->execute([$id]);
            if ($site->fetchColumn() || llama_ridb_site_link_owner($db,$id)) {$out['held']++;continue;}
            $label=trim($candidate['label']);
            $name=$label==='' || preg_match('/^(?:camp(?:ground)? )?host(?: site)?$/iD',$label)
                ? 'Camp Host' : 'Camp Host ('.mb_substr($label,0,120).')';
            $lat=$candidate['latitude'];$lon=$candidate['longitude'];
            $collision=false;
            foreach ($hosts as $host) {
                // Generic Host records are not sufficient to prove a second facility.
                if (strcasecmp($host['name'],$name)===0 || $host['latitude']===null || $host['longitude']===null
                    || $lat===null || $lon===null
                    || (abs((float)$host['latitude']-$lat)<0.0001 && abs((float)$host['longitude']-$lon)<0.0001)) {
                    $collision=true;break;
                }
            }
            if ($collision) {$out['held']++;continue;}
            $url='https://www.recreation.gov/camping/campsites/'.$id;
            $rid=admin_resource_save($db,$actor,0,[
                'parent_place_id'=>$placeId,'name'=>$name,'resource_type'=>'camp_host',
                'coordinates'=>$lat===null?'':$lat.', '.$lon,'marker_service_type'=>'camp_host',
                'status'=>'unknown','hours_mode'=>'unknown','access_policy'=>'unknown',
                'services'=>['camp_host'=>['enabled'=>'1','status'=>'unknown','fee_status'=>'unknown']],
                'source_provider'=>'RIDB','source_external_id'=>$external,'source_url'=>$url,
                'notes'=>'Official RIDB Host record: '.$label.'. Public contact hours, access and other services have not been verified.',
            ],true);
            $hosts[]=['id'=>$rid,'name'=>$name,'latitude'=>$lat,'longitude'=>$lon];
            $created[]=['resource_id'=>$rid,'source_id'=>$id,'source_url'=>$url];
            $out['added']++;
        }
        if ($created) admin_users_audit($db,$actor,null,'ridb.camp_hosts_imported','Imported explicit Camp Host records as linked Resources.',
            ['place_id'=>$placeId,'facility_id'=>$facilityId,'resources'=>$created]);
        $db->commit();return $out;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function llama_ridb_camp_hosts_after_import(PDO $db,PDO $cache,int $placeId,int $actor,string $facilityId): array
{
    try {return llama_ridb_camp_hosts_import($db,$cache,$placeId,$actor,$facilityId);}
    catch (Throwable $e) {
        if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'ridb.camp_host_import',['place_id'=>$placeId,'facility_id'=>$facilityId]);
        return ['added'=>0,'existing'=>0,'held'=>0,'unavailable'=>true];
    }
}
