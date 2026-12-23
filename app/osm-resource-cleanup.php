<?php
declare(strict_types=1);

require_once __DIR__.'/osm-resource-publication.php';

const LLAMA_OSM_CLEANUP_BATCH=100;

/**
 * Only operate on a completed, freshly classified point snapshot. A positive
 * new classifier row distinguishes these snapshots from pre-classification
 * imports. Old area records retained by the browser importer are not eligible.
 */
function llama_osm_cleanup_status(PDO $db,string $region): array
{
    $name=llama_osm_resource_states()[$region] ?? null;
    if (!$name) throw new InvalidArgumentException('Select a state.');
    $stmt=$db->prepare('SELECT * FROM osm_resource_import_jobs WHERE region=?');
    $stmt->execute([$region]);
    $job=$stmt->fetch(PDO::FETCH_ASSOC);
    $status=$job['status'] ?? 'missing';
    $ready=false;
    if ($status==='complete' && !empty($job['snapshot_date'])) {
        $stmt=$db->prepare("SELECT 1 FROM osm_nearest_services WHERE region=? AND osm_type='node' AND snapshot_date=?
            AND service_type IN ('water_fill','bottle_refill','public_trash') LIMIT 1");
        $stmt->execute([$region,$job['snapshot_date']]);
        $ready=(bool)$stmt->fetchColumn();
    }
    $local=$status==='importing' && ($job['import_mode'] ?? 'local')!=='browser';
    $message=match (true) {
        $ready => $name.' ready for cleanup.',
        $status==='error' => $name.': '.($job['message'] ?: 'Refresh failed.'),
        $status==='queued' => $name.' refresh queued.',
        $local => $name.' is being imported by the local worker.',
        $status==='importing' => $name.' refresh in progress.',
        $status==='complete' => $name.' snapshot lacks the new water/trash classifications.',
        default => $name.' needs a source refresh.',
    };
    return ['ready'=>$ready,'status'=>$status,'message'=>$message,'local'=>$local,
        'batch_id'=>$job['batch_id'] ?? '', 'snapshot_date'=>$job['snapshot_date'] ?? null,
        'rows'=>(int)($job['received_rows'] ?? 0),
        'percent'=>!empty($job['source_bytes']) ? min(100,(int)floor(100*(int)$job['source_offset']/(int)$job['source_bytes'])) : 0];
}

function llama_osm_cleanup_snapshot(PDO $db,string $region): array
{
    $state=llama_osm_cleanup_status($db,$region);
    if (!$state['ready']) throw new RuntimeException($state['message']);
    return $state;
}

/** Conservative protection: no edits to Resource, services, or submitted/attached content. */
function llama_osm_cleanup_decision(array $r,array $baseline,array $services,array $source,bool $archiveMissing=false): array
{
    $keep=static fn(string $reason):array=>['action'=>'preserved','services'=>[],'reason'=>$reason];
    $old=$baseline['services'] ?? [];
    if ($old!==['potable_water'] && $old!==['trash']) return $keep('Original import includes other services or has no baseline');
    $service=$old[0];
    if (!$r['is_active'] || $r['source_provider']!=='OpenStreetMap'
        || $r['source_external_id']!==$r['osm_type'].'/'.$r['osm_id']
        || $r['resource_type']!==($service==='trash'?'waste_disposal':'water_station')
        || $r['marker_service_type']!==$service) return $keep('Resource identity or type changed');
    if ($r['verified_at']!==null) return $keep('Verified Resource');
    if (!empty($r['parent_place_id'])) return $keep('Linked to a Place');
    if (!empty($r['has_content'])) return $keep('Photos, hours or Scout contributions');
    if ($r['created_by']!==null) return $keep('Manually created Resource');
    if ($r['status']!=='unknown' || ($r['hours_mode'] ?? '')!=='unknown') return $keep('Status or hours added');
    if (!isset($baseline['latitude'],$baseline['longitude'],$baseline['name'])) return $keep('Incomplete original baseline');
    if (abs((float)$r['latitude']-(float)$baseline['latitude'])>0.000001
        || abs((float)$r['longitude']-(float)$baseline['longitude'])>0.000001) return $keep('Resource coordinates edited');
    $name=mb_substr(trim((string)$baseline['name']),0,160);
    $suffix=' ('.llama_osm_resource_states()[$r['region']].' '.$r['osm_type'].' '.$r['osm_id'].')';
    $sourceName=mb_substr($name,0,160-mb_strlen($suffix)).$suffix;
    if (!in_array($r['name'],[$name,$sourceName],true) || $r['slug']!==llama_resource_slug($r['name'])) return $keep('Name or URL edited');
    foreach (['street_address','city','county','postal_code','phone','website_url','hours_text','notes','experience_json','fixed_open_hour','fixed_close_hour'] as $field) {
        if (($r[$field] ?? null)!==null && $r[$field]!=='') return $keep('Added details: '.$field);
    }
    if (($r['access_policy'] ?? 'unknown')!=='unknown' || count($services)!==1) return $keep('Access or service configuration changed');
    $s=$services[0];
    if ($s['service_type']!==$service || !(int)$s['is_active'] || $s['status']!=='unknown'
        || $s['fee_status']!=='unknown' || $s['created_at']!==$s['updated_at']
        || $s['fee_description']!==null || $s['access_notes']!==null || $s['notes']!==null) return $keep('Service details edited');
    if ($r['created_at']!==$r['updated_at']) return $keep('Resource updated after publication');
    // Source absence is not proof of a fountain or restricted dumpster.
    // Keep missing, moved, or differently classified non-water/waste features for review.
    if (!$source) return $archiveMissing ? ['action'=>'archived','services'=>[],'reason'=>'Missing from refreshed source'] : $keep('Missing from refreshed source');
    foreach ($source as $row) {
        if (abs((float)$row['latitude']-(float)$r['latitude'])>0.000001
            || abs((float)$row['longitude']-(float)$r['longitude'])>0.000001) return $keep('Source coordinates changed');
    }
    $types=array_column($source,'service_type');
    if ($service==='trash') {
        if (in_array('public_trash',$types,true)) return ['action'=>'kept','services'=>[]];
        if (array_diff($types,['trash']) || !in_array('trash',$types,true)) return $keep('Source service classification changed');
        return ['action'=>'archived','services'=>[]];
    }
    if (array_diff($types,['potable_water','water_fill','bottle_refill'])) return $keep('Source service classification changed');
    $fill=array_values(array_intersect(['water_fill','bottle_refill'],$types));
    if ($fill) {
        foreach ($source as $row) {
            $tags=json_decode((string)($row['address_tags']??''),true) ?: [];
            if (($reason=llama_osm_water_fixture_reason($tags,$fill))!==null) return $keep($reason);
        }
        return ['action'=>'reclassified','services'=>array_values(array_intersect(['water_fill','bottle_refill','potable_water'],$types))];
    }
    if ($types===['potable_water']) return ['action'=>'archived','services'=>[]];
    return $keep('Source service classification changed');
}

/** Scan at most 100 published identities. Preview and apply use the same rules. */
function llama_osm_cleanup_step(PDO $db,string $region,int $cursor,string $mode,int $actor,string $batch='',bool $archiveMissing=false): array
{
    if (!in_array($mode,['preview','apply'],true) || $actor<1 || $cursor<0) throw new InvalidArgumentException('Invalid cleanup request.');
    $hash=substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $locks=[];
    try {
        foreach (['llama-osm-local-','llama-osm-writes-','llama-osm-publication-'] as $prefix) {
            $lock=$db->prepare('SELECT GET_LOCK(?,0)');
            $lock->execute([$prefix.$hash]);
            if ((int)$lock->fetchColumn()!==1) throw new RuntimeException('Another OSM operation is active. Pause it before cleanup.');
            $locks[]=$prefix.$hash;
        }
        $job=llama_osm_cleanup_snapshot($db,$region);
        if ($batch!=='' && !hash_equals($job['batch_id'],$batch)) throw new RuntimeException('State snapshot changed. Preview again.');
        if ($mode==='apply' && $batch==='') throw new InvalidArgumentException('Preview cleanup first.');
        $db->beginTransaction();
        $stmt=$db->prepare("SELECT r.*,p.region,p.osm_type,p.osm_id,p.source_snapshot,
            (EXISTS(SELECT 1 FROM resource_images i WHERE i.resource_id=r.id)
             OR EXISTS(SELECT 1 FROM resource_weekly_hours h WHERE h.resource_id=r.id)
             OR EXISTS(SELECT 1 FROM resource_submissions sub WHERE sub.target_resource_id=r.id OR sub.resource_id=r.id)
             OR EXISTS(SELECT 1 FROM resource_scout_reports sr WHERE sr.resource_id=r.id)) AS has_content
            FROM osm_resource_publications p JOIN resources r ON r.id=p.resource_id
            WHERE p.region=? AND p.osm_type='node' AND p.disposition='published' AND r.id>?
            AND r.is_active=1 AND r.marker_service_type IN ('potable_water','trash')
            ORDER BY r.id LIMIT ".LLAMA_OSM_CLEANUP_BATCH.($mode==='apply'?' FOR UPDATE':''));
        $stmt->execute([$region,$cursor]);
        $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
        $serviceRows=$db->prepare('SELECT * FROM resource_services WHERE resource_id=? ORDER BY sort_order,id'.($mode==='apply'?' FOR UPDATE':''));
        $sourceRows=$db->prepare('SELECT service_type,latitude,longitude,address_tags FROM osm_nearest_services WHERE region=? AND osm_type=? AND osm_id=? AND snapshot_date=?');
        $archive=$db->prepare('UPDATE resources SET is_active=0,updated_by=? WHERE id=?');
        $marker=$db->prepare('UPDATE resources SET marker_service_type=?,updated_by=? WHERE id=?');
        $renameService=$db->prepare('UPDATE resource_services SET service_type=?,sort_order=0 WHERE id=?');
        $orderService=$db->prepare('UPDATE resource_services SET sort_order=? WHERE id=?');
        $addService=$db->prepare("INSERT INTO resource_services (resource_id,service_type,status,fee_status,sort_order,is_active) VALUES (?,?,'unknown','unknown',?,1)");
        $record=$db->prepare('UPDATE osm_resource_publications SET reason=? WHERE resource_id=? AND disposition=\'published\'');
        $counts=['archived'=>0,'reclassified'=>0,'kept'=>0,'preserved'=>0];
        $preserved=[];
        foreach ($rows as $r) {
            $cursor=(int)$r['id'];
            $baseline=json_decode($r['source_snapshot'],true,32,JSON_THROW_ON_ERROR);
            $serviceRows->execute([$cursor]); $services=$serviceRows->fetchAll(PDO::FETCH_ASSOC);
            $sourceRows->execute([$region,$r['osm_type'],$r['osm_id'],$job['snapshot_date']]);
            $decision=llama_osm_cleanup_decision($r,$baseline,$services,$sourceRows->fetchAll(PDO::FETCH_ASSOC),$archiveMissing);
            $counts[$decision['action']]++;
            if ($decision['action']==='preserved') $preserved[]=['id'=>$cursor,'name'=>$r['name'],'reason'=>$decision['reason']];
            if ($mode==='preview') continue;
            if ($decision['action']==='archived') {
                $archive->execute([$actor,$cursor]);
                $record->execute(['Automatically archived by OSM cleanup: '.$r['marker_service_type'].' - '.($decision['reason'] ?? 'not qualified for publication'),$cursor]);
            } elseif ($decision['action']==='reclassified') {
                $new=$decision['services'];
                $marker->execute([$new[0],$actor,$cursor]);
                if (in_array('potable_water',$new,true)) {
                    $orderService->execute([array_search('potable_water',$new,true),$services[0]['id']]);
                    foreach ($new as $i=>$type) if ($type!=='potable_water') $addService->execute([$cursor,$type,$i]);
                } else {
                    $renameService->execute([$new[0],$services[0]['id']]);
                    foreach (array_slice($new,1) as $i=>$type) $addService->execute([$cursor,$type,$i+1]);
                }
                $record->execute(['Automatically reclassified by OSM cleanup: '.implode(', ',$new),$cursor]);
            }
        }
        $db->commit();
        return $counts+['preserved_rows'=>$preserved,'cursor'=>$cursor,'batch'=>$job['batch_id'],'done'=>count($rows)<LLAMA_OSM_CLEANUP_BATCH];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    } finally {
        foreach (array_reverse($locks) as $name) $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
    }
}
