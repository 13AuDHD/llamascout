<?php
declare(strict_types=1);
require_once __DIR__.'/resource-reconciliation.php';
require_once __DIR__.'/osm-resource-import.php';

function llama_reconcile_jobs_ready(PDO $db): bool {
    try { $db->query('SELECT run_id,through_id FROM resource_reconcile_jobs LIMIT 0'); return llama_resource_reconcile_ready($db); }
    catch (PDOException $e) { if (in_array($e->getCode(),['42S02','42S22'],true)) return false; throw $e; }
}
function llama_reconcile_job_status(PDO $db,string $region): ?array {
    $q=$db->prepare('SELECT * FROM resource_reconcile_jobs WHERE region=?');
    $q->execute([$region]); return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}
function llama_reconcile_job_step(PDO $db,string $region,int $actor,bool $start=false,?string $run=null): array {
    if ($actor<1 || !isset(llama_osm_resource_states()[$region])) throw new InvalidArgumentException('Select a state.');
    if (!llama_reconcile_jobs_ready($db)) throw new RuntimeException('Install the reconciliation progress migration first.');
    $lock='llama-osm-local-'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $q=$db->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$lock]);
    if ((int)$q->fetchColumn()!==1) return ['waiting'=>true,'message'=>'Another import or reconciliation step is active.'];
    try {
        $job=llama_reconcile_job_status($db,$region);
        // A lost start response must resume the same run, not reset it.
        if ($start && (!$job || ($job['status']==='complete' && $run!==$job['run_id']))) {
            if (!is_string($run) || !preg_match('/^[a-f0-9]{32}$/D',$run)) throw new InvalidArgumentException('Invalid reconciliation run.');
            $q=$db->prepare("SELECT COUNT(*) AS total,COALESCE(MAX(r.id),0) AS through_id FROM osm_resource_publications p
                JOIN resources r ON r.id=p.resource_id WHERE p.region=? AND p.disposition='published' AND r.is_active=1 AND r.parent_place_id IS NULL");
            $q->execute([$region]); $scope=$q->fetch(PDO::FETCH_ASSOC);
            $q=$db->prepare("INSERT INTO resource_reconcile_jobs(region,run_id,through_id,total) VALUES(?,?,?,?)
                ON DUPLICATE KEY UPDATE run_id=VALUES(run_id),through_id=VALUES(through_id),total=VALUES(total),after_id=0,checked=0,updated=0,review_count=0,status='running'");
            $q->execute([$region,$run,$scope['through_id'],$scope['total']]);
            $job=llama_reconcile_job_status($db,$region);
        }
        if (!$job) return ['job'=>null];
        if (!$start && $run!==$job['run_id']) throw new RuntimeException('Reconciliation changed in another tab. Reload this state.');
        if ($job['status']==='complete') return ['job'=>$job];
        $checkpoint=$db->prepare("UPDATE resource_reconcile_jobs SET after_id=?,checked=checked+1,updated=updated+?,review_count=review_count+?
            WHERE region=? AND run_id=? AND status='running'");
        $result=llama_resource_reconcile_batch($db,$actor,$region,(int)$job['after_id'],true,'',5,
            static function(array $row) use ($checkpoint,$region,$job): void {
                $checkpoint->execute([$row['id'],(int)!empty($row['changes']),(int)empty($row['changes']),$region,$job['run_id']]);
                if ($checkpoint->rowCount()!==1) throw new RuntimeException('Reconciliation changed; reload the state.');
            },(int)$job['through_id'],2.0);
        if ($result['done']) $db->prepare("UPDATE resource_reconcile_jobs SET status='complete' WHERE region=? AND run_id=?")->execute([$region,$job['run_id']]);
        return ['job'=>llama_reconcile_job_status($db,$region),'results'=>$result['results']];
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}

/** Read persisted work for all states in two queries, without creating jobs,
 * spending address credits or loading coordinate/provider result payloads. */
function llama_reconcile_state_markers(PDO $db,array $states): array {
    try {
        $jobs=array_column($db->query('SELECT region,status,checked,total,updated_at FROM resource_reconcile_jobs')->fetchAll(PDO::FETCH_ASSOC),null,'region');
    } catch (PDOException $e) {
        if (in_array((string)$e->getCode(),['42S02','42S22'],true)) return [];
        throw $e;
    }
    $byName=array_flip($states);
    $repairs=[];
    try {
        // Current batches carry their original state on every input. Ignore
        // older unscoped or mixed-state jobs rather than guessing their scope.
        $rows=$db->query("SELECT status,updated_at,JSON_LENGTH(inputs) AS input_count,
            JSON_EXTRACT(inputs,'$[*].state_region') AS state_names
            FROM resource_address_batch_jobs ORDER BY id DESC");
        while ($row=$rows->fetch(PDO::FETCH_ASSOC)) {
            $names=json_decode((string)$row['state_names'],true);
            if (!is_array($names) || !$names || count($names)!==(int)$row['input_count']) continue;
            $unique=array_values(array_unique($names));
            if (count($unique)!==1 || !isset($byName[$unique[0]])) continue;
            $region=$byName[$unique[0]];
            if (!isset($repairs[$region])) $repairs[$region]=$row;
        }
    } catch (PDOException $e) {
        if (!in_array((string)$e->getCode(),['42S02','42S22'],true)) throw $e;
    }
    $out=[];
    foreach ($states as $region=>$name) {
        $job=$jobs[$region]??null;
        $repair=$repairs[$region]??null;
        $repaired=($repair['status']??'')==='complete';
        if ($repair && !$repaired) {
            $label=($repair['status']==='blocked')?'Address repair blocked':'Address repair pending';
        } elseif (($job['status']??'')==='running') {
            $label='Reconciliation in progress';
        } elseif ($repaired && (!$job || (string)$repair['updated_at']>(string)$job['updated_at'])) {
            $label='Address batch saved · reconcile next';
        } elseif (($job['status']??'')==='complete') {
            $label=$repaired?'✓ Reconciled after address repair':'✓ Saved data reconciled';
        } else {
            $label='Not reconciled';
        }
        $out[$region]=['label'=>$label,'address_repaired'=>$repaired];
    }
    return $out;
}
