<?php
declare(strict_types=1);
require_once __DIR__ . '/research-scout-site-ai.php';

/** The parent run is a durable queue; normal review runs hold actual proposals. */
function llama_research_batch_empty(): array
{
    return ['proposals'=>[],'diagnostics'=>['returned'=>0,'unrecognized'=>0,'questions'=>[],'counts'=>[]],
        'input_tokens'=>0,'output_tokens'=>0,'estimated_microusd'=>0,'web_calls'=>0,'web_mode'=>false,'request_ids'=>[]];
}

function llama_research_batch_merge(array $base,array $next,int $siteId): array
{
    $base['proposals'] = array_merge($base['proposals'],$next['proposals']);
    foreach (['input_tokens','output_tokens','estimated_microusd','web_calls'] as $key) {
        $base[$key] += (int)($next[$key] ?? 0);
    }
    $base['request_ids'] = array_merge($base['request_ids'],$next['request_ids'] ?? []);
    $base['web_mode'] = $base['web_mode'] || !empty($next['web_mode']);
    foreach ($next['diagnostics']['questions'] ?? [] as $key=>$question) {
        $canonicalKey = preg_replace('/^(?:site:)?'.preg_quote((string)$siteId,'/').':/','',(string)$key);
        $base['diagnostics']['questions'][$siteId.':'.$canonicalKey] = $question;
    }
    $base['diagnostics']['returned'] += (int)($next['diagnostics']['returned'] ?? 0);
    $base['diagnostics']['unrecognized'] += (int)($next['diagnostics']['unrecognized'] ?? 0);
    $base['diagnostics']['counts'] = array_count_values(array_column($base['diagnostics']['questions'],'status'));
    return $base;
}

function llama_research_batch_start(PDO $db,int $placeId,int $actor,string $mode,array $models): string
{
    if (!in_array($mode,['free','local','web'],true) || !$models || count($models)>1000) {
        throw new InvalidArgumentException('Choose a Place with active Sites and a valid research mode.');
    }
    // Site 0 is a distinct Place-wide pass; never generalize a Site fact.
    $queue = array_values(array_map('intval',array_keys($models)));
    if ($mode !== 'free') array_unshift($queue,0);
    $context = ['id'=>$placeId,'site_count'=>count($models),'queue'=>$queue,'batch_mode'=>$mode];
    $result = llama_research_batch_empty();
    $result['campground_batch'] = ['mode'=>$mode,'queue'=>$queue,'cursor'=>0,'revision'=>0,
        'inflight'=>null,'statuses'=>[],'review_runs'=>[],'paused'=>''];
    $db->beginTransaction();
    try {
        $id = llama_research_run_start($db,$placeId,$actor,$mode === 'web' ? 'web':'local',$context,
            $mode === 'free' ? 'ridb-structured':'gpt-6-luna');
        llama_research_run_save($db,$placeId,$id,$result,'partial');
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function llama_research_batch_read(PDO $db,int $placeId,string $id,int $actor,bool $lock=false): array
{
    if ($lock) {
        $stmt = $db->prepare('SELECT run_id FROM research_scout_runs WHERE place_id=? AND run_id=? FOR UPDATE');
        $stmt->execute([$placeId,$id]);
        if (!$stmt->fetchColumn()) throw new InvalidArgumentException('Research batch not found.');
    }
    $run = llama_research_run_get($db,$placeId,$id);
    if (!$run || (int)$run['actor_user_id'] !== $actor || !is_array($run['result']['campground_batch'] ?? null)) {
        throw new InvalidArgumentException('Research batch not found for this administrator.');
    }
    return $run;
}

/** Claim once, commit before any network call. Reloads cannot repeat a charged request. */
function llama_research_batch_claim(PDO $db,int $placeId,string $id,int $actor,int $revision,bool $skipInterrupted=false): ?array
{
    $db->beginTransaction();
    try {
        $run = llama_research_batch_read($db,$placeId,$id,$actor,true);
        $result = $run['result']; $batch = $result['campground_batch'];
        if ($run['status'] === 'completed' || $batch['revision'] !== $revision) {
            $db->commit(); return null;
        }
        if ($batch['inflight'] !== null) {
            // Never automatically retry an uncertain provider outcome.
            if (!$skipInterrupted || time() - $batch['inflight']['started'] < 240) {
                $db->commit(); return null;
            }
            $batch['statuses'][] = ['site_id'=>$batch['inflight']['site_id'],'status'=>'Interrupted; not retried','count'=>0];
            $batch['cursor']++; $batch['revision']++; $batch['inflight'] = null;
            $result['campground_batch'] = $batch;
            llama_research_run_save($db,$placeId,$id,$result,
                $batch['cursor'] >= count($batch['queue']) ? 'completed':'partial');
            $db->commit(); return null;
        }
        $siteId = $batch['queue'][$batch['cursor']] ?? null;
        if ($siteId === null) { $db->commit(); return null; }
        $batch['inflight'] = ['site_id'=>$siteId,'started'=>time(),'token'=>bin2hex(random_bytes(16))];
        $batch['paused'] = ''; $batch['revision']++;
        $result['campground_batch'] = $batch;
        llama_research_run_save($db,$placeId,$id,$result,'partial');
        $db->commit();
        return ['site_id'=>$siteId,'mode'=>$batch['mode'],'token'=>$batch['inflight']['token']];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Keep the established 500-proposal review limit; automatically open another group. */
function llama_research_batch_review_group(PDO $db,int $placeId,int $actor,array &$batch,array $next,int $siteId,int $siteCount): void
{
    if (!$next['proposals']) return;
    if (count($next['proposals'])>500) throw new RuntimeException('One target exceeded the review limit.');
    $groupId = end($batch['review_runs']);
    $merged = null;
    if ($groupId) {
        $lock = $db->prepare('SELECT run_id FROM research_scout_runs WHERE place_id=? AND run_id=? FOR UPDATE');
        $lock->execute([$placeId,$groupId]);
        $group = llama_research_run_get($db,$placeId,$groupId);
        if ($group && $group['status'] === 'partial') {
            $candidate = llama_research_batch_merge($group['result'],$next,$siteId);
            if (count($candidate['proposals'])<=500) {
                try { llama_research_run_encode($candidate); $merged = $candidate; }
                catch (RuntimeException $e) { /* Start a new bounded review group. */ }
            }
            if ($merged === null) llama_research_run_save($db,$placeId,$groupId,$group['result'],'completed');
        }
    }
    if ($merged === null) {
        $groupId = llama_research_run_start($db,$placeId,$actor,$batch['mode'] === 'web' ? 'web':'local',
            ['id'=>$placeId,'site_count'=>$siteCount,'campground_review_group'=>count($batch['review_runs'])+1],
            $batch['mode'] === 'free' ? 'ridb-structured':'gpt-6-luna');
        $batch['review_runs'][] = $groupId;
        $merged = llama_research_batch_merge(llama_research_batch_empty(),$next,$siteId);
    }
    llama_research_run_save($db,$placeId,$groupId,$merged,'partial');
}

/** Preserve results and progress atomically after a step. Pause does not consume the target. */
function llama_research_batch_finish(PDO $db,int $placeId,string $id,int $actor,array $claim,array $next,string $status,bool $pause=false): void
{
    $db->beginTransaction();
    try {
        $run = llama_research_batch_read($db,$placeId,$id,$actor,true);
        $result = $run['result']; $batch = $result['campground_batch'];
        if (!hash_equals((string)($batch['inflight']['token'] ?? ''),$claim['token'])) {
            throw new RuntimeException('Research batch claim changed; no result was attached.');
        }
        if ($pause) {
            $batch['paused'] = $status;
        } else {
            llama_research_batch_review_group($db,$placeId,$actor,$batch,$next,$claim['site_id'],(int)$run['site_count']);
            $batch['statuses'][] = ['site_id'=>$claim['site_id'],'status'=>$status,'count'=>count($next['proposals'])];
            $batch['cursor']++;
            foreach (['input_tokens','output_tokens','estimated_microusd','web_calls'] as $key) $result[$key] += (int)($next[$key] ?? 0);
            $result['web_mode'] = $result['web_mode'] || !empty($next['web_mode']);
        }
        $batch['inflight'] = null; $batch['revision']++;
        $done = $batch['cursor'] >= count($batch['queue']);
        if ($done && $batch['review_runs']) {
            $last = end($batch['review_runs']);
            $group = llama_research_run_get($db,$placeId,$last);
            if ($group && $group['status'] === 'partial') llama_research_run_save($db,$placeId,$last,$group['result'],'completed');
        }
        $result['campground_batch'] = $batch;
        llama_research_run_save($db,$placeId,$id,$result,$done ? 'completed':'partial');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Free exact structured facts first; paid passes only for missing candidates.
 * All writes are proposals; the existing approval/application checks remain authoritative.
 */
function llama_research_batch_target(PDO $db,PDO $cache,int $placeId,array $claim,?callable $runner=null): array
{
    $siteId = $claim['site_id']; $mode = $claim['mode'];
    $result = llama_research_batch_empty();
    $context = null;
    if ($siteId === 0) {
        $context = llama_research_pilot_context($db,$placeId);
        // Individual Site passes handle actual Site identities.
        $context['fields'] = array_filter($context['fields'],static fn(array $f): bool => $f['scope'] === 'place');
    } else {
        try {
            $models = llama_research_apply_site_models($db,$placeId);
            $free = llama_research_individual_preview($db,$cache,$placeId,$siteId,$models);
            $result = $free['result'];
            if ($mode !== 'free') {
                $context = llama_research_site_ai_context($db,$cache,$placeId,$siteId,$models);
                foreach ($result['proposals'] as $proposal) unset($context['fields'][$proposal['key']]);
            }
        } catch (InvalidArgumentException $e) {
            return ['result'=>$result,'status'=>'No eligible verified Site source or active Site','pause'=>false];
        }
    }
    if ($mode === 'free' || !$context || !$context['fields'] || ($mode === 'local' && $context['source'] === '')) {
        return ['result'=>$result,'status'=>$result['proposals'] ? 'Cached facts found':'No additional eligible facts','pause'=>false];
    }
    $budget = llama_research_budget_snapshot($db);
    $maximum = $mode === 'web' ? llama_research_pilot_workflow_reservation($context['source'] !== '') : llama_research_pilot_reservation();
    if ($budget['model_id'] !== 'gpt-6-luna' || $budget['available'] < $maximum
        || llama_research_openai_key(app_config()) === null || !function_exists('curl_init')) {
        return ['result'=>llama_research_batch_empty(),'status'=>'Paused: model, API configuration or remaining budget unavailable. Current target has not been charged.','pause'=>true];
    }
    try {
        $runner ??= static fn(array $input,string $mode): array => $mode === 'web'
            ? llama_research_pilot_run_workflow($db,$input) : llama_research_pilot_run($db,$input,false);
        $paid = $runner($context,$mode);
        $merged = llama_research_batch_merge($result,$paid,$siteId);
        return ['result'=>$merged,'status'=>!empty($paid['web_error']) ? 'Partial: official web pass unavailable; cached results retained' : 'Research completed','pause'=>false];
    } catch (Throwable $e) {
        return ['result'=>$result,'status'=>'Paid research did not complete; cached facts retained. Check usage ledger; not retried.','pause'=>false];
    }
}
