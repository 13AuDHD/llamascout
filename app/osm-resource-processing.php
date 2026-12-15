<?php
declare(strict_types=1);
require_once __DIR__.'/osm-resource-enrichment.php';
require_once __DIR__.'/osm-resource-publication.php';

function llama_osm_processing_ready(PDO $db): bool {
    try {
        $db->query('SELECT batch_id,phase,after_resource_id FROM osm_resource_processing_jobs LIMIT 0');
        return llama_enrichment_ready($db) && llama_osm_publication_ready($db);
    } catch (PDOException $e) {
        if (in_array($e->getCode(),['42S02','42S22'],true)) return false;
        throw $e;
    }
}

function llama_osm_processing_status(PDO $db,string $region): ?array {
    $q=$db->prepare('SELECT p.* FROM osm_resource_processing_jobs p JOIN osm_resource_import_jobs j ON j.region=p.region AND j.batch_id=p.batch_id WHERE p.region=?');
    $q->execute([$region]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

function llama_osm_processing_import(PDO $db,string $region,bool $lock=false): array {
    $q=$db->prepare('SELECT region,batch_id,status,snapshot_date,import_mode FROM osm_resource_import_jobs WHERE region=?'.($lock?' FOR UPDATE':''));
    $q->execute([$region]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: [];
}

/** One bounded local processing step, without requesting a state extract again.
 * Source refreshes, enrichers and other state processors share the local lock. */
function llama_osm_processing_step(PDO $db,string $region,int $actor,?string $expectedBatch=null): array {
    if ($actor<1 || !isset(llama_osm_resource_states()[$region])) throw new InvalidArgumentException('Select a valid state.');
    if (!llama_osm_processing_ready($db)) throw new RuntimeException('Run 20261214_osm_state_processing.sql and the existing Resource enrichment migrations first.');
    $lockName='llama-osm-local-'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $lock=$db->prepare('SELECT GET_LOCK(?,0)'); $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn()!==1) throw new LlamaOsmBrowserRetry('Another state operation is active.');
    try {
        $db->beginTransaction();
        $import=llama_osm_processing_import($db,$region,true);
        if (($import['status']??'')!=='complete' || empty($import['snapshot_date'])) {
            $db->rollBack();
            return ['done'=>true,'waiting'=>true,'message'=>'No completed import for this state. Import or refresh it first.'];
        }
        if ($expectedBatch!==null && !hash_equals($expectedBatch,$import['batch_id'])) {
            $db->rollBack();
            return ['done'=>true,'superseded'=>true];
        }
        $batch=$import['batch_id']; $date=$import['snapshot_date'];
        $pointsOnly=$import['import_mode']!=='full';
        $job=llama_osm_processing_status($db,$region);
        if (!$job) {
            $db->prepare("INSERT INTO osm_resource_processing_jobs (region,batch_id) VALUES (?,?)
                ON DUPLICATE KEY UPDATE batch_id=VALUES(batch_id),phase='reconcile',after_resource_id=0,reconciled=0,updated_resources=0,published=0,held=0")->execute([$region,$batch]);
            $job=llama_osm_processing_status($db,$region);
        }
        if ($job['phase']==='reconcile') {
            // Only exact identities from this successful snapshot. Do not apply
            // old area tags retained by a point-only refresh.
            $q=$db->prepare("SELECT p.osm_type,p.osm_id,p.resource_id,p.source_snapshot,
                MIN(s.latitude) AS latitude,MIN(s.longitude) AS longitude,MAX(s.address_tags) AS address_tags
                FROM osm_resource_publications p".LLAMA_ENRICHMENT_ACTIVE_JOIN."
                JOIN osm_nearest_services s ON s.region=p.region AND s.osm_type=p.osm_type AND s.osm_id=p.osm_id
                WHERE p.region=? AND p.disposition='published' AND p.resource_id>? AND s.snapshot_date=?
                ".($pointsOnly?"AND s.osm_type='node'":"")."
                GROUP BY p.resource_id,p.osm_type,p.osm_id,p.source_snapshot ORDER BY p.resource_id LIMIT 25");
            $q->execute([$region,$job['after_resource_id'],$date]); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
            $after=(int)$job['after_resource_id']; $updated=0;
            foreach ($rows as $row) {
                $tags=json_decode((string)$row['address_tags'],true) ?: [];
                $after=(int)$row['resource_id'];
                if ($tags && llama_enrichment_apply($db,['type'=>$row['osm_type'],'id'=>$row['osm_id'],'tags'=>$tags,
                    'latitude'=>(float)$row['latitude'],'longitude'=>(float)$row['longitude']],$row,$region,$date)>0) $updated++;
            }
            $db->prepare("UPDATE osm_resource_processing_jobs SET after_resource_id=?,reconciled=reconciled+?,updated_resources=updated_resources+?,phase=? WHERE region=? AND batch_id=?")
                ->execute([$after,count($rows),$updated,count($rows)<25?'publish':'reconcile',$region,$batch]);
            $db->commit();
        } elseif ($job['phase']==='publish') {
            // Publication owns its transaction; save counters in that same
            // transaction so a lost browser response cannot double-count.
            $db->commit();
            llama_osm_publication_publish($db,$region,'',[],$actor,true,['date'=>$date,'points_only'=>$pointsOnly],
                static function(array $result) use ($db,$region,$batch): void {
                    $current=llama_osm_processing_import($db,$region,true);
                    if (($current['batch_id']??'')!==$batch || ($current['status']??'')!=='complete') throw new RuntimeException('State import changed; resume the new job.');
                    $done=$result['published']+$result['review']===0;
                    $db->prepare("UPDATE osm_resource_processing_jobs SET published=published+?,held=held+?,phase=? WHERE region=? AND batch_id=?")
                        ->execute([$result['published'],$result['review'],$done?'complete':'publish',$region,$batch]);
                });
        } else {
            $db->commit();
        }
        $job=llama_osm_processing_status($db,$region);
        if (!$job) throw new RuntimeException('State import changed; resume the new job.');
        return ['done'=>$job['phase']==='complete','processing'=>$job];
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    }
}

/** Only full jobs explicitly authorized by an administrator are processed
 * automatically by cron. Legacy snapshots remain available for manual Resume. */
function llama_osm_processing_pending_full(PDO $db): ?array {
    if (!llama_osm_resource_requester_ready($db) || !llama_osm_processing_ready($db)) return null;
    $q=$db->query("SELECT j.region,j.batch_id,j.requested_by FROM osm_resource_import_jobs j
        LEFT JOIN osm_resource_processing_jobs p ON p.region=j.region AND p.batch_id=j.batch_id
        WHERE j.import_mode='full' AND j.status='complete' AND j.requested_by>0
        AND (p.region IS NULL OR p.phase<>'complete')
        ORDER BY j.updated_at,j.region LIMIT 1");
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Bounded CLI work; the next scheduled run resumes the committed cursor.
 * A browser can safely resume the same state between scheduled runs. */
function llama_osm_processing_run_full(PDO $db,array $job,int $limit=20): array {
    $result=['done'=>false];
    for ($i=0;$i<max(1,min(20,$limit));$i++) {
        $current=llama_osm_processing_import($db,$job['region']);
        if (($current['batch_id']??'')!==$job['batch_id'] || ($current['status']??'')!=='complete') return ['done'=>true,'superseded'=>true];
        $result=llama_osm_processing_step($db,$job['region'],(int)$job['requested_by'],$job['batch_id']);
        if ($result['done']) break;
        usleep(250000);
    }
    return $result;
}
