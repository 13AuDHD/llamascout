<?php
declare(strict_types=1);

require_once __DIR__ . '/research-scout-batch.php';

/** One owner-authorized queue and existing evidence/apply guards; four specialties. */
function llama_research_scout_roles(): array
{
    return [
        'place'=>'Place Scout',
        'site'=>'Site Scout',
        'rates'=>'Rates Scout',
        'resource'=>'Resource Scout',
    ];
}

function llama_research_scout_role(int $target): string
{
    return match ($target) {
        0 => 'place',
        -1 => 'rates',
        -2 => 'resource',
        default => $target > 0 ? 'site' : throw new InvalidArgumentException('Unknown research target.'),
    };
}

function llama_research_scout_next(array $batch): ?string
{
    if (empty($batch['background']) || !empty($batch['inflight']) || ($batch['paused'] ?? '') !== '') return null;
    $target = $batch['pending_apply']['site_id'] ?? $batch['queue'][(int)($batch['cursor'] ?? 0)] ?? null;
    return is_int($target) ? llama_research_scout_role($target) : null;
}

/** Only administrator-authorized background batches, never old browser-only runs. */
function llama_research_scout_jobs(PDO $db,int $limit=100,?string $role=null): array
{
    $limit = min(500,max(1,$limit));
    if ($role !== null && !isset(llama_research_scout_roles()[$role])) throw new InvalidArgumentException('Unknown Scout.');
    $json = "r.result_json";
    $cursor = "JSON_UNQUOTE(JSON_EXTRACT($json,'$.campground_batch.cursor'))";
    $target = "COALESCE(CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT($json,'$.campground_batch.pending_apply.site_id')),'null') AS SIGNED), CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT($json,CONCAT('$.campground_batch.queue[',$cursor,']'))),'null') AS SIGNED))";
    $paused = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT($json,'$.campground_batch.paused')),'')";
    $inflight = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT($json,'$.campground_batch.inflight.token')),'null')";
    $condition = '';
    if ($role !== null) {
        $targetCondition = match($role) {'place'=>'=0','site'=>'>0','rates'=>'=-1','resource'=>'=-2'};
        $condition = " AND $paused='' AND $inflight IS NULL AND $target $targetCondition";
    }
    $stmt = $db->query("SELECT r.run_id,r.place_id,r.actor_user_id,p.name AS place_name,
        $cursor AS progress_cursor, JSON_LENGTH(JSON_EXTRACT($json,'$.campground_batch.queue')) AS total,
        JSON_UNQUOTE(JSON_EXTRACT($json,'$.campground_batch.revision')) AS revision,
        JSON_UNQUOTE(JSON_EXTRACT($json,'$.campground_batch.mode')) AS mode,
        $target AS target, $paused AS paused, $inflight AS inflight
        FROM research_scout_runs r JOIN places p ON p.id=r.place_id
        JOIN users u ON u.id=r.actor_user_id AND u.status='active'
        WHERE r.status='partial'
          AND JSON_UNQUOTE(JSON_EXTRACT($json,'$.campground_batch.background'))='true'
          AND EXISTS (SELECT 1 FROM user_roles ur JOIN roles rr ON rr.id=ur.role_id WHERE ur.user_id=u.id AND rr.slug IN ('owner','admin'))
          $condition ORDER BY r.created_at ASC LIMIT " . $limit);
    $jobs = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row['cursor'] = (int) $row['progress_cursor'];
        unset($row['progress_cursor']);
        $row['role'] = $row['target'] === null || $row['paused'] !== '' || $row['inflight'] !== null
            ? null : llama_research_scout_role((int) $row['target']);
        // Never expose the internal claim token to an admin dashboard.
        $row['inflight'] = $row['inflight'] !== null;
        $jobs[] = $row;
    }
    return $jobs;
}

function llama_research_scout_set_background(PDO $db,int $placeId,string $runId,int $actor,bool $enabled): void
{
    $db->beginTransaction();
    try {
        if ($enabled) {
            $lock = $db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');
            $lock->execute([$placeId]);
            if (!$lock->fetchColumn()) throw new InvalidArgumentException('Place not found.');
            $other = $db->prepare("SELECT run_id FROM research_scout_runs WHERE place_id=? AND run_id<>? AND status='partial' AND JSON_UNQUOTE(JSON_EXTRACT(result_json,'$.campground_batch.background'))='true' LIMIT 1");
            $other->execute([$placeId,$runId]);
            if ($other->fetchColumn()) throw new InvalidArgumentException('Another background batch is already active for this Place.');
        }
        $run = llama_research_batch_read($db,$placeId,$runId,$actor,true);
        if ($run['status'] !== 'partial') throw new InvalidArgumentException('Only an incomplete batch can be scheduled.');
        $result = $run['result'];
        $batch = $result['campground_batch'];
        if ($enabled && !empty($batch['inflight'])) throw new InvalidArgumentException('Resolve the current uncertain step before resuming background.');
        if ($enabled && !in_array($batch['mode'],['free','local'],true)) throw new InvalidArgumentException('Existing web batches remain browser-controlled.');
        $batch['background']=$enabled;
        if ($enabled) $batch['paused']='';
        // Never change the inflight claim token. A running step finishes and keeps the pause.
        $result['campground_batch']=$batch;
        llama_research_run_save($db,$placeId,$runId,$result,'partial');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** One bounded step; role-specific workers may run different Places concurrently.
 * Existing claim revision and token protect against a duplicate step.
 */
function llama_research_scout_step(PDO &$db,string $role): array
{
    if (!isset(llama_research_scout_roles()[$role])) throw new InvalidArgumentException('Choose a known Scout.');
    foreach (llama_research_scout_jobs($db,20,$role) as $job) {
        if ($job['role'] !== $role) continue;
        $placeId = (int) $job['place_id']; $actor=(int) $job['actor_user_id']; $runId=(string) $job['run_id'];
        $claim = llama_research_batch_claim($db,$placeId,$runId,$actor,(int) $job['revision'],false,true);
        if ($claim === null) continue;
        if (($claim['kind'] ?? '') === 'apply') {
            $applied=null;
            try { $applied=llama_research_batch_apply($db,$placeId,$actor,$claim['pending_apply']); }
            catch (Throwable $e) { /* Existing saved evidence can be reconciled without another charge. */ }
            llama_research_batch_apply_finish($db,$placeId,$runId,$actor,$claim,$applied);
            return ['scout'=>$role,'place_id'=>$placeId,'status'=>$applied === null ? 'Application paused' : 'Applied saved findings'];
        }
        try {
            $out = llama_research_batch_target($db,ridb_db(),$placeId,$claim);
        } catch (Throwable $e) {
            $out=['result'=>llama_research_batch_empty(),'status'=>'Research step unavailable; not retried. Check usage before resuming.','pause'=>false];
        }
        llama_research_batch_finish($db,$placeId,$runId,$actor,$claim,$out['result'],$out['status'],$out['pause']);
        return ['scout'=>$role,'place_id'=>$placeId,'status'=>$out['status']];
    }
    return ['scout'=>$role,'status'=>'No assigned background work'];
}
