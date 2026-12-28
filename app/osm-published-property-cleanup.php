<?php
declare(strict_types=1);
require_once __DIR__.'/osm-resource-publication.php';
require_once __DIR__.'/admin-resources.php';

const LLAMA_OSM_PROPERTY_CLEANUP_LIMIT=500;

function llama_osm_published_property_ready(PDO $db): bool {
    try {
        foreach (['resource_images','resource_weekly_hours','resource_submissions','resource_scout_reports'] as $table)
            $db->query("SELECT resource_id FROM ".$table." LIMIT 0");
        $db->query('SELECT target_resource_id FROM resource_submissions LIMIT 0');
        $db->query('SELECT parent_place_id FROM resources LIMIT 0');
        $db->query('SELECT import_mode FROM osm_resource_import_jobs LIMIT 0');
        return llama_osm_publication_ready($db);
    } catch (PDOException $e) {
        if (in_array($e->getCode(),['42S02','42S22'],true)) return false;
        throw $e;
    }
}

function llama_osm_published_property_snapshot(PDO $db,string $region,bool $lock=false): ?array {
    if (!isset(llama_osm_resource_states()[$region])) throw new InvalidArgumentException('Select a state.');
    $q=$db->prepare("SELECT batch_id,snapshot_date,import_mode FROM osm_resource_import_jobs WHERE region=? AND status='complete'".($lock?' FOR UPDATE':''));
    $q->execute([$region]);
    $job=$q->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$job || $job['import_mode']==='full') return $job;
    $q=$db->prepare("SELECT 1 FROM osm_nearest_services WHERE region=? AND snapshot_date=? AND osm_type='node' AND JSON_EXTRACT(address_tags,'$.\"llama:context:checked\"') IS NOT NULL LIMIT 1");
    $q->execute([$region,$job['snapshot_date']]);
    return $q->fetchColumn()?$job:null;
}

/** Current full source or positively checked browser points only. */
function llama_osm_published_property_groups(PDO $db,string $region): array {
    $job=llama_osm_published_property_snapshot($db,$region);
    if (!$job) return [];
    $sql=<<<'SQL'
SELECT JSON_UNQUOTE(JSON_EXTRACT(s.address_tags,'$."llama:context:id"')) AS property_id,
       MAX(JSON_UNQUOTE(JSON_EXTRACT(s.address_tags,'$."llama:context:name"'))) AS property_name,
       MAX(JSON_UNQUOTE(JSON_EXTRACT(s.address_tags,'$."llama:context:kind"'))) AS property_kind,
       COUNT(DISTINCT r.id) AS total
FROM osm_resource_publications p
JOIN resources r ON r.id=p.resource_id AND r.is_active=1
JOIN osm_nearest_services s ON s.region=p.region AND s.osm_type=p.osm_type AND s.osm_id=p.osm_id
WHERE p.region=? AND p.disposition='published' AND s.snapshot_date=?
AND JSON_UNQUOTE(JSON_EXTRACT(s.address_tags,'$."llama:context:kind"')) IN ('campus','school','mall','hospital','stadium','theme_park','water_park','zoo','resort','military','hotel','airport')
AND s.service_type IN ('potable_water','water_fill','bottle_refill','toilet','shower')
GROUP BY property_id ORDER BY total DESC,property_id LIMIT 100
SQL;
    if ($job['import_mode']!=='full') $sql=str_replace('GROUP BY property_id',"AND s.osm_type='node' AND JSON_EXTRACT(s.address_tags,'$.\"llama:context:checked\"') IS NOT NULL GROUP BY property_id",$sql);
    $q=$db->prepare($sql); $q->execute([$region,$job['snapshot_date']]);
    return array_values(array_filter($q->fetchAll(PDO::FETCH_ASSOC),static fn($row)=>preg_match('~^(way|relation)/[1-9][0-9]{0,19}$~D',(string)$row['property_id'])));
}

/** Fail closed for anything with uncertain ownership, an edit or useful
 * additional services. Even source-filled details are preserved when their origin is uncertain. */
function llama_osm_published_property_protection(array $r,array $baseline,array $services,array $source,string $region,string $property): string {
    $fixture=['potable_water','water_fill','bottle_refill','toilet','shower'];
    $old=$baseline['services']??[];
    if (!$old || array_diff($old,$fixture)) return 'Original includes another service or is incomplete';
    if (empty($r['is_active']) || ($r['source_provider']??'')!=='OpenStreetMap'
        || ($r['source_external_id']??'')!==($baseline['osm_type']??'').'/'.($baseline['osm_id']??'')
        || ($r['source_external_id']??'')!==$r['osm_type'].'/'.$r['osm_id']) return 'Original identity changed';
    if (!empty($r['verified_at']) || !empty($r['parent_place_id']) || !empty($r['created_by'])) return 'Verified, Place-linked or manually created';
    if (!empty($r['has_content'])) return 'Photos, hours, submissions or Scout contributions';
    if (($r['created_at']??null)!==($r['updated_at']??null)) return 'Resource updated since publication';
    if (($r['status']??'')!=='unknown' || !in_array($r['hours_mode']??null,[null,'','unknown'],true)
        || ($r['access_policy']??'unknown')!=='unknown') return 'Status, access or hours recorded';
    if (!isset($baseline['latitude'],$baseline['longitude'],$baseline['name']) ||
        abs((float)$r['latitude']-(float)$baseline['latitude'])>0.000001 ||
        abs((float)$r['longitude']-(float)$baseline['longitude'])>0.000001) return 'Original coordinates changed';
    $name=mb_substr(trim((string)$baseline['name']),0,160);
    $suffix=' ('.llama_osm_resource_states()[$region].' '.$r['osm_type'].' '.$r['osm_id'].')';
    if (!in_array($r['name'],[$name,mb_substr($name,0,160-mb_strlen($suffix)).$suffix],true)
        || $r['slug']!==llama_resource_slug($r['name'])) return 'Name or URL edited';
    foreach (['street_address','city','county','postal_code','phone','email','website_url','hours_text','notes','experience_json','fixed_open_hour','fixed_close_hour'] as $field) {
        if (($r[$field]??null)!==null && $r[$field]!=='') return 'Recorded details: '.$field;
    }
    $types=array_column($services,'service_type'); sort($types); $original=$old; sort($original);
    if ($types!==$original || !in_array($r['marker_service_type']??'',$old,true)
        || ($r['resource_type']??'')!==(llama_osm_publication_categories()[$old[0]]??null)) return 'Service configuration changed';
    foreach ($services as $s) {
        if (!(int)$s['is_active'] || $s['status']!=='unknown' || $s['fee_status']!=='unknown'
            || $s['created_at']!==$s['updated_at'] || $s['fee_description']!==null || $s['access_notes']!==null || $s['notes']!==null)
            return 'Service details recorded or edited';
    }
    if (!$source || array_diff(array_column($source,'service_type'),$fixture)) return 'Current source includes another service or is missing';
    foreach ($source as $row) {
        $tags=json_decode((string)$row['address_tags'],true) ?: [];
        if (!llama_osm_access_venue_hold($tags)) return 'Venue does not meet restricted-property policy; preserve visitor facility';
        if (($tags['llama:context:id']??'')!==$property ||
            !in_array($tags['llama:context:kind']??'',['campus','school','mall','hospital','stadium','theme_park','water_park','zoo','resort','military','hotel','airport'],true) ||
            abs((float)$row['latitude']-(float)$r['latitude'])>0.000001 ||
            abs((float)$row['longitude']-(float)$r['longitude'])>0.000001) return 'Current containment or source coordinates changed';
    }
    return '';
}

/** One property, bounded preview with exact row fingerprints. All rows are
 * re-read under locks before writing, and the group must fit in one transaction. */
function llama_osm_published_property_preview(PDO $db,string $region,string $property,bool $lock=false): array {
    if (!preg_match('~^(way|relation)/[1-9][0-9]{0,19}$~D',$property)) throw new InvalidArgumentException('Choose a mapped property.');
    if (!llama_osm_published_property_ready($db)) throw new RuntimeException('Resource cleanup protection tables are unavailable.');
    $job=llama_osm_published_property_snapshot($db,$region,$lock);
    if (!$job) throw new RuntimeException('Complete a state import and mapped property checks before property cleanup.');
    $sql=<<<'SQL'
SELECT r.*,p.osm_type,p.osm_id,p.source_snapshot,
 (EXISTS(SELECT 1 FROM resource_images i WHERE i.resource_id=r.id)
 OR EXISTS(SELECT 1 FROM resource_weekly_hours h WHERE h.resource_id=r.id)
 OR EXISTS(SELECT 1 FROM resource_submissions sub WHERE sub.target_resource_id=r.id OR sub.resource_id=r.id)
 OR EXISTS(SELECT 1 FROM resource_scout_reports sr WHERE sr.resource_id=r.id)) AS has_content
FROM osm_resource_publications p JOIN resources r ON r.id=p.resource_id
WHERE p.region=? AND p.disposition='published' AND r.is_active=1
AND EXISTS(SELECT 1 FROM osm_nearest_services s WHERE s.region=p.region AND s.osm_type=p.osm_type AND s.osm_id=p.osm_id AND s.snapshot_date=?
AND JSON_UNQUOTE(JSON_EXTRACT(s.address_tags,'$."llama:context:id"'))=?
AND JSON_UNQUOTE(JSON_EXTRACT(s.address_tags,'$."llama:context:kind"')) IN ('campus','school','mall','hospital','stadium','theme_park','water_park','zoo','resort','military','hotel','airport')
AND s.service_type IN ('potable_water','water_fill','bottle_refill','toilet','shower'))
ORDER BY r.id
SQL;
    if ($job['import_mode']!=='full') $sql=str_replace('ORDER BY r.id',"AND p.osm_type='node' AND EXISTS (SELECT 1 FROM osm_nearest_services c WHERE c.region=p.region AND c.osm_type=p.osm_type AND c.osm_id=p.osm_id AND JSON_EXTRACT(c.address_tags,'$.\"llama:context:checked\"') IS NOT NULL) ORDER BY r.id",$sql);
    $q=$db->prepare($sql.' LIMIT '.(LLAMA_OSM_PROPERTY_CLEANUP_LIMIT+1).($lock?' FOR UPDATE':''));
    $q->execute([$region,$job['snapshot_date'],$property]); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows)>LLAMA_OSM_PROPERTY_CLEANUP_LIMIT) throw new RuntimeException('Property exceeds the safe group limit of 500. No Resources changed.');
    $serviceQuery=$db->prepare('SELECT * FROM resource_services WHERE resource_id=? ORDER BY sort_order,id'.($lock?' FOR UPDATE':''));
    $sourceQuery=$db->prepare('SELECT service_type,latitude,longitude,address_tags FROM osm_nearest_services WHERE region=? AND osm_type=? AND osm_id=? AND snapshot_date=? ORDER BY service_type');
    $out=[]; $eligible=[]; $hash=hash_init('sha256');
    hash_update($hash,json_encode([$region,$property,$job],JSON_THROW_ON_ERROR));
    foreach ($rows as $r) {
        $serviceQuery->execute([$r['id']]); $services=$serviceQuery->fetchAll(PDO::FETCH_ASSOC);
        $sourceQuery->execute([$region,$r['osm_type'],$r['osm_id'],$job['snapshot_date']]); $source=$sourceQuery->fetchAll(PDO::FETCH_ASSOC);
        $baseline=json_decode((string)$r['source_snapshot'],true) ?: [];
        $reason=llama_osm_published_property_protection($r,$baseline,$services,$source,$region,$property);
        $out[]=['id'=>(int)$r['id'],'name'=>$r['name'],'reason'=>$reason];
        if ($reason==='') $eligible[]=(int)$r['id'];
        hash_update($hash,json_encode([$r,$services,$source,$reason],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
    }
    return ['rows'=>$out,'eligible'=>$eligible,'token'=>hash_final($hash)];
}

function llama_osm_published_property_archive(PDO $db,string $region,string $property,string $token,int $actor,?array $selected=null): int {
    if ($actor<1 || !preg_match('/^[a-f0-9]{64}$/D',$token)) throw new InvalidArgumentException('Preview this group before archiving.');
    $hash=substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32); $locks=[];
    try {
        foreach (['llama-osm-local-','llama-osm-writes-','llama-osm-publication-'] as $prefix) {
            $q=$db->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$prefix.$hash]);
            if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Another state operation is active. Pause it before cleanup.');
            $locks[]=$prefix.$hash;
        }
        $db->beginTransaction();
        $preview=llama_osm_published_property_preview($db,$region,$property,true);
        if (!hash_equals($preview['token'],$token)) throw new RuntimeException('Property group changed. Preview it again.');
        // Automatic cleanup keeps every protection rule. An explicit admin
        // selection is the equivalent of individual reversible archive actions.
        $ids=$preview['eligible'];
        if ($selected!==null) {
            if (!$selected || count($selected)>LLAMA_OSM_PROPERTY_CLEANUP_LIMIT) throw new InvalidArgumentException('Select Resources from this preview.');
            $shown=array_column($preview['rows'],'id');
            $ids=[];
            foreach ($selected as $value) {
                $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if ($id===false || !in_array($id,$shown,true)) throw new InvalidArgumentException('A selected Resource is outside this property preview.');
                $ids[]=$id;
            }
            $ids=array_values(array_unique($ids));
        }
        if (!$ids) throw new RuntimeException('No eligible Resources. Preview the group again.');
        $write=$db->prepare('UPDATE resources SET is_active=0,updated_by=? WHERE id=? AND is_active=1');
        $record=$db->prepare("UPDATE osm_resource_publications SET reason=? WHERE region=? AND resource_id=? AND disposition='published'");
        foreach ($ids as $id) {
            $write->execute([$actor,$id]);
            if ($write->rowCount()!==1) throw new RuntimeException('Resource changed. Preview again.');
            $record->execute([($selected===null?'Archived by admin during published property review: ':'Manually selected for archival during published property review: ').$property,$region,$id]);
        }
        $db->commit(); return count($ids);
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        foreach (array_reverse($locks) as $name) $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
    }
}

/** Individual owner/admin decision, using the normal reversible Resource
 * archive action rather than the automatic group eligibility rules. */
function llama_osm_published_property_archive_one(PDO $db,string $region,string $property,int $resourceId,int $actor): array {
    if ($actor<1 || $resourceId<1) throw new InvalidArgumentException('Choose a Resource to archive.');
    $preview=llama_osm_published_property_preview($db,$region,$property);
    if (!in_array($resourceId,array_column($preview['rows'],'id'),true))
        throw new InvalidArgumentException('That Resource is no longer in this property preview.');
    admin_resource_deactivate($db,$actor,$resourceId);
    return llama_osm_published_property_preview($db,$region,$property);
}
