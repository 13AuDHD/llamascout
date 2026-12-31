<?php
declare(strict_types=1);
require_once __DIR__ . '/research-scout-site-ai.php';
require_once __DIR__ . '/research-scout-apply-place.php';
require_once __DIR__ . '/research-scout-apply-rates.php';
require_once __DIR__ . '/research-scout-resources.php';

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

function llama_research_batch_start(PDO $db,int $placeId,int $actor,string $mode,array $models,bool $autoApply=false,bool $background=false): string
{
    if (!in_array($mode,['free','ridb','local','web'],true) || !$models || count($models)>1000) {
        throw new InvalidArgumentException('Choose a Place with active Sites and a valid research mode.');
    }
    // Site 0 is a distinct Place-wide pass; never generalize a Site fact.
    $queue = array_values(array_map('intval',array_keys($models)));
    if (in_array($mode,['local','web'],true)) {
        array_unshift($queue,0);
        // Once per linked campground, aggregate mobile ratings before individual Site passes.
        if ($mode === 'web') array_splice($queue,1,0,[-3]);
        // Rates depend on the Site facts applied earlier in this batch.
        $queue[] = -1;
    }
    // Resource discovery reuses recorded Place facts, with no paid request.
    $queue[] = -2;
    $context = ['id'=>$placeId,'site_count'=>count($models),'queue'=>$queue,'batch_mode'=>$mode,'auto_apply'=>$autoApply];
    $result = llama_research_batch_empty();
    $result['campground_batch'] = ['mode'=>$mode,'queue'=>$queue,'cursor'=>0,'revision'=>0,
        'inflight'=>null,'statuses'=>[],'review_runs'=>[],'paused'=>'',
        'auto_apply'=>$autoApply,'pending_apply'=>null,'applications'=>[],'rates_runs'=>[], 'background'=>$background];
    $db->beginTransaction();
    try {
        if ($background) {
            $placeLock = $db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');
            $placeLock->execute([$placeId]);
            if (!$placeLock->fetchColumn()) throw new InvalidArgumentException('Place no longer exists.');
            $active = $db->prepare("SELECT run_id FROM research_scout_runs WHERE place_id=? AND status='partial' AND JSON_UNQUOTE(JSON_EXTRACT(result_json,'$.campground_batch.background'))='true' LIMIT 1");
            $active->execute([$placeId]);
            if ($active->fetchColumn()) throw new InvalidArgumentException('This Place already has an active background research batch. Resume that batch instead.');
        }
        $id = llama_research_run_start($db,$placeId,$actor,$mode === 'web' ? 'web':'local',$context,
            in_array($mode,['free','ridb'],true) ? 'ridb-structured':'gpt-6-luna');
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
function llama_research_batch_claim(PDO $db,int $placeId,string $id,int $actor,int $revision,bool $skipInterrupted=false,bool $backgroundOnly=false): ?array
{
    $db->beginTransaction();
    try {
        if ($backgroundOnly) {
            $actorLock = $db->prepare("SELECT status FROM users WHERE id=? FOR UPDATE");
            $actorLock->execute([$actor]);
            if ($actorLock->fetchColumn() !== 'active') { $db->commit(); return null; }
            $roleLock = $db->prepare("SELECT ur.user_id FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND r.slug IN ('owner','admin') LIMIT 1 FOR UPDATE");
            $roleLock->execute([$actor]);
            if (!$roleLock->fetchColumn()) { $db->commit(); return null; }
        }
        $run = llama_research_batch_read($db,$placeId,$id,$actor,true);
        $result = $run['result']; $batch = $result['campground_batch'];
        if ($run['status'] === 'completed' || $batch['revision'] !== $revision
            || ($backgroundOnly && (empty($batch['background']) || ($batch['paused'] ?? '') !== ''))) {
            $db->commit(); return null;
        }
        if ($batch['inflight'] !== null) {
            // Never automatically retry an uncertain provider outcome.
            if (!$skipInterrupted || time() - $batch['inflight']['started'] < 240) {
                $db->commit(); return null;
            }
            if (($batch['inflight']['kind'] ?? '') === 'apply') {
                // No paid request occurs in application. Release an uncertain
                // write claim; the canonical writers recheck applied markers.
                $batch['paused'] = 'Interrupted application; resume to reconcile saved answers.';
            } else {
                $batch['statuses'][] = ['site_id'=>$batch['inflight']['site_id'],'status'=>'Interrupted; not retried','count'=>0];
                $batch['cursor']++;
            }
            $batch['revision']++; $batch['inflight'] = null;
            $result['campground_batch'] = $batch;
            llama_research_run_save($db,$placeId,$id,$result,
                $batch['cursor'] >= count($batch['queue']) && empty($batch['pending_apply']) ? 'completed':'partial');
            $db->commit(); return null;
        }
        $pending = $batch['pending_apply'] ?? null;
        $siteId = $pending !== null ? $pending['site_id'] : ($batch['queue'][$batch['cursor']] ?? null);
        if ($siteId === null) { $db->commit(); return null; }
        $batch['inflight'] = ['site_id'=>$siteId,'kind'=>$pending !== null ? 'apply':'research',
            'started'=>time(),'token'=>bin2hex(random_bytes(16))];
        $batch['paused'] = ''; $batch['revision']++;
        $result['campground_batch'] = $batch;
        llama_research_run_save($db,$placeId,$id,$result,'partial');
        $db->commit();
        return ['site_id'=>$siteId,'mode'=>$batch['mode'],'token'=>$batch['inflight']['token'],
            'kind'=>$batch['inflight']['kind'],'pending_apply'=>$pending,'parent_run_id'=>$id];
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
            in_array($batch['mode'],['free','ridb'],true) ? 'ridb-structured':'gpt-6-luna');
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
            if ($claim['site_id'] === -2) {
                $findings = $next['resource_findings'] ?? [];
                $batch['resource_findings'] = $findings;
                if (!empty($batch['auto_apply']) && $findings) {
                    $batch['pending_apply'] = ['run_id'=>$id,'site_id'=>-2,'hashes'=>array_keys($findings)];
                }
                $count = count($findings);
            } elseif ($claim['site_id'] === -1) {
                $rates = llama_research_rates_review_proposals($next+['rate_closure_proposals'=>[]]);
                if ($rates) {
                    $rateId = llama_research_run_start($db,$placeId,$actor,!empty($next['web_mode']) ? 'web':'local',
                        ['id'=>$placeId,'site_count'=>(int)$run['site_count'],'campground_parent'=>$id],'gpt-6-luna-rates');
                    llama_research_run_save($db,$placeId,$rateId,$next,'completed');
                    $batch['rates_runs'][] = $rateId;
                    if (!empty($batch['auto_apply'])) {
                        $batch['pending_apply'] = ['run_id'=>$rateId,'site_id'=>-1,'hashes'=>array_keys($rates)];
                    }
                }
                $count = count($rates);
            } else {
                llama_research_batch_review_group($db,$placeId,$actor,$batch,$next,$claim['site_id'],(int)$run['site_count']);
                if (!empty($batch['auto_apply']) && $next['proposals']) {
                    $batch['pending_apply'] = ['run_id'=>end($batch['review_runs']),'site_id'=>$claim['site_id'],
                        'hashes'=>array_keys(llama_research_review_proposals($next))];
                }
                $count = count($next['proposals']);
            }
            $batch['statuses'][] = ['site_id'=>$claim['site_id'],'status'=>$status,'count'=>$count,
                'web_calls'=>(int)($next['web_calls']??0),'estimated_microusd'=>(int)($next['estimated_microusd']??0),
                'diagnostic_counts'=>$next['diagnostics']['counts']??[]];
            $batch['cursor']++;
            foreach (['input_tokens','output_tokens','estimated_microusd','web_calls'] as $key) $result[$key] += (int)($next[$key] ?? 0);
            $result['web_mode'] = $result['web_mode'] || !empty($next['web_mode']);
        }
        if (!empty($batch['background']) && !$pause && (str_contains($status,'not retried') || str_starts_with($status,'Partial:'))) {
            $batch['paused'] = 'Background paused for review: ' . $status;
        }
        $batch['inflight'] = null; $batch['revision']++;
        $done = $batch['cursor'] >= count($batch['queue']) && empty($batch['pending_apply']);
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

/** Only exact, supported factual proposals qualify for automatic application.
 * Web Place evidence must resolve to a linked Recreation.gov facility or
 * an independently linked, exact agency campground page. Visitor observations
 * are not enabled here.
 */
/** A linked official forest homepage may identify the managing unit for
 * fire links only. It does not authorize other campground answers. */
function llama_research_fire_agency_pages(array $agencyPages,array $official): array
{
    foreach ($official['links']??[] as $link) {
        $url=$link['url']??null;
        if (!llama_research_fire_unit($url)) continue;
        $p=parse_url($url);$path=rtrim((string)($p['path']??''),'/');
        if (isset($p['query']) || isset($p['fragment'])) continue;
        if (!preg_match('~^/r[0-9]{1,2}/[a-z0-9-]+$~D',$path)) continue;
        if (!preg_match('~^(?:official (?:website|site)|(?:[a-z0-9 &.-]+ )?national forests?(?: & [a-z0-9 &.-]+ national grassland)?)$~iD',trim((string)($link['title']??'')))) continue;
        $agencyPages[]=$link;
    }
    return $agencyPages;
}

function llama_research_auto_eligible(array $item,array $linkedIds,array $agencyPages=[]): bool
{
    // A missing fire restrictions link is a narrow exception to the usual
    // review-only URL policy. The consulted index must be in the same
    // independently linked land-management unit as the campground.
    if (($item['key']??'')==='current_fire_restrictions_url') {
        $url=$item['value']??null;
        if (($item['scope']??'')!=='place' || empty($item['external']) || !empty($item['visitor_observation'])
            || trim((string)($item['evidence']??''))==='' || $url!==($item['source_url']??null)
            || !llama_research_fire_restrictions_url($url)) return false;
        $unit=llama_research_fire_unit($url);
        $units=[];
        foreach ($agencyPages as $page) {
            $linked=llama_research_fire_unit($page['url']??null);
            if ($linked!==null) $units[$linked]=true;
        }
        return $unit!==null && count($units)===1 && isset($units[$unit]);
    }
    if (!empty($item['visitor_observation']) || !empty($item['broad_research']) || !in_array($item['scope'] ?? '',['place','site'],true)
        || trim((string)($item['evidence'] ?? '')) === '') return false;
    // Notes and contact links are preserved as research candidates, but
    // free-form generated text or contact details require review. Numeric
    // and enumerated facts still follow the automatic path.
    $field = llama_report_question((string)($item['key'] ?? ''));
    if ($field && (in_array($field['type'],['text','textarea','url','email'],true)
        && !in_array($item['key'],['season_begins','season_ends'],true))) return false;
    if (empty($item['external'])) return true;
    if ($item['scope'] === 'site') {
        return in_array((string)($item['ridb_facility_id'] ?? ''),$linkedIds,true)
            && llama_research_site_web_url($item['source_url'] ?? null,$item);
    }
    $url = $item['source_url'] ?? null;
    if (!llama_research_pilot_web_url($url)) return false;
    $parts = parse_url($url);
    $pageKey = llama_research_official_page_key($url);
    foreach ($agencyPages as $page) {
        if ($pageKey !== null && $pageKey === llama_research_official_page_key($page['url'] ?? null)) return true;
    }
    if (!in_array(strtolower($parts['host'] ?? ''),['recreation.gov','www.recreation.gov'],true)
        || isset($parts['query']) || isset($parts['fragment'])
        || !preg_match('~^/camping/campgrounds/([0-9]{1,20})/?$~D',(string)($parts['path'] ?? ''),$m)) return false;
    return in_array($m[1],$linkedIds,true);
}

/** Reuse the same canonical, locked writers and readback as manual review.
 * A durable pending application prevents an interruption from repeating AI.
 * Never change a previous explicit rejection; never reapply an applied row.
 */
function llama_research_batch_apply(PDO $db,int $placeId,int $actor,array $pending): array
{
    $id = $pending['run_id'];
    $run = llama_research_run_get($db,$placeId,$id);
    if (!$run || (int)$run['actor_user_id'] !== $actor || !is_array($run['result'])) {
        throw new RuntimeException('Saved application group unavailable.');
    }
    if ($pending['site_id'] === -2) {
        $findings = $run['result']['campground_batch']['resource_findings'] ?? [];
        if (array_keys($findings) !== $pending['hashes']) throw new RuntimeException('Saved Resource findings changed.');
        return llama_research_resource_apply($db,$placeId,$actor,$findings);
    }
    if ($pending['site_id'] === -1) return llama_research_batch_apply_rates($db,$placeId,$actor,$pending,$run);
    $proposals = llama_research_review_proposals($run['result']);
    $states = llama_research_review_states($db,$id,$proposals);
    $linked = llama_research_pilot_linked_ids($db,$placeId);
    $place = admin_place_get($db,$placeId);
    if (!$place) throw new RuntimeException('Place unavailable.');
    $official=llama_place_facility_public_data($db,$placeId);
    $agencyPages = llama_research_linked_agency_pages((string)$place['name'],$official);
    $fireAgencyPages=llama_research_fire_agency_pages($agencyPages,$official);
    $selected = [];
    if ($pending['site_id'] === -3) require_once __DIR__ . '/research-scout-external-baselines.php';
    foreach ($pending['hashes'] as $hash) {
        $item = $proposals[$hash] ?? null;
        if (!$item) throw new RuntimeException('Saved proposal changed.');
        $eligible = $pending['site_id'] === -3
            ? (!empty($item['campground_coverage']) && llama_research_coverage_proposal_valid($item,$linked))
            : llama_research_auto_eligible($item,$linked,($item['key']??'')==='current_fire_restrictions_url'?$fireAgencyPages:$agencyPages);
        if (($states[$hash]['decision'] ?? 'pending') === 'pending' && $eligible) $selected[] = $hash;
    }
    if ($selected) {
        llama_research_review_save($db,$placeId,$id,$actor,$selected,'approved',true,
            llama_research_review_version($proposals,$states),true);
    }
    // Group may contain earlier targets. Applied markers and the planners
    // prevent overwriting/replaying; all pending or rejected rows stay out.
    if ($pending['site_id'] === 0) {
        $plan = llama_research_apply_place_preview($db,$placeId,$id);
        if ($plan['input']) llama_research_apply_place($db,$placeId,$id,$actor,$plan['version'],true,true);
    } else {
        $plan = llama_research_apply_site_preview($db,$placeId,$id);
        if ($plan['write_count']) llama_research_apply_sites($db,$placeId,$id,$actor,$plan['version'],true,true);
    }
    $states = llama_research_review_states($db,$id,$proposals);
    $applied = 0; $remaining = 0;
    foreach ($pending['hashes'] as $hash) {
        if (!empty($states[$hash]['applied_at'])) $applied++;
        else $remaining++;
    }
    return ['applied'=>$applied,'remaining'=>$remaining];
}

/** Release application claims after a successful write or a retryable DB failure.
 * The research group is already saved; retrying never performs a paid request.
 */
function llama_research_batch_apply_finish(PDO $db,int $placeId,string $id,int $actor,array $claim,?array $out): void
{
    $db->beginTransaction();
    try {
        $run = llama_research_batch_read($db,$placeId,$id,$actor,true);
        $result = $run['result']; $batch = $result['campground_batch'];
        if (($batch['inflight']['kind'] ?? '') !== 'apply'
            || !hash_equals((string)($batch['inflight']['token'] ?? ''),$claim['token'])
            || $batch['pending_apply'] !== $claim['pending_apply']) {
            throw new RuntimeException('Application claim changed.');
        }
        if ($out === null) {
            $batch['paused'] = 'Database enrichment paused. Saved research retained; resume to apply without another paid request.';
        } else {
            $batch['applications'][] = ['site_id'=>$claim['site_id'],'run_id'=>$claim['pending_apply']['run_id']]+$out;
            $batch['pending_apply'] = null;
            $batch['paused'] = '';
        }
        $batch['inflight'] = null; $batch['revision']++;
        $done = $batch['cursor'] >= count($batch['queue']) && empty($batch['pending_apply']);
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
 * Save evidence before attempting any automatic database application.
 */
function llama_research_batch_target(PDO &$db,PDO $cache,int $placeId,array $claim,?callable $runner=null): array
{
    $siteId = $claim['site_id']; $mode = $claim['mode'];
    if ($siteId === -2) {
        $result = llama_research_batch_empty();
        $result['resource_findings'] = llama_research_resource_discover($db,$placeId,$claim['parent_run_id']);
        return ['result'=>$result,'status'=>count($result['resource_findings']).' shared amenity Resource candidates','pause'=>false];
    }
    if ($siteId === -3) return llama_research_batch_coverage_target($db,$placeId,$mode);
    if ($siteId === -1) {
        if (function_exists('llama_database_handles')
            && (llama_database_handles()['ridb_database'] ?? null) === $cache
            && !$cache->inTransaction()) unset($cache);
        return llama_research_batch_rates_target($db,$placeId,$mode);
    }
    $result = llama_research_batch_empty();
    $context = null;
    $freeStatus = '';
    if ($siteId === 0) {
        $context = llama_research_pilot_context($db,$placeId);
        // Individual Site passes handle actual Site identities.
        $context['fields'] = array_filter($context['fields'],static fn(array $f): bool => $f['scope'] === 'place');
    } else {
        try {
            $models = llama_research_apply_site_models($db,$placeId);
            $free = llama_research_individual_preview($db,$cache,$placeId,$siteId,$models,in_array($mode,['ridb','web'],true));
            $result = $free['result'];
            $freeStatus = (string) ($free['statuses'][$siteId] ?? 'Cached source did not supply a status.');
            if (in_array($mode,['local','web'],true)) {
                $context = llama_research_site_ai_context($db,$cache,$placeId,$siteId,$models);
                foreach ($result['proposals'] as $proposal) unset($context['fields'][$proposal['key']]);
            }
        } catch (InvalidArgumentException $e) {
            return ['result'=>$result,'status'=>'No eligible verified Site source or active Site','pause'=>false];
        }
    }
    if (in_array($mode,['free','ridb'],true)) {
        $label=$mode==='ridb'?'Free official data':'Cached scan';
        return ['result'=>$result,'status'=>$label.': '.$freeStatus
            . ($result['proposals']?'':'. No new supported facts; unresolved questions remain.'),'pause'=>false];
    }
    if (!$context || !$context['fields']) {
        return ['result'=>$result,'status'=>$result['proposals'] ? 'Cached facts found; no additional eligible questions.':'No remaining eligible questions for this source identity.','pause'=>false];
    }
    if ($mode === 'local' && $context['source'] === '') {
        return ['result'=>$result,'status'=>count($context['fields']).' unanswered eligible questions, but no cached evidence. Official web research needed.','pause'=>false];
    }
    $budget = llama_research_budget_snapshot($db);
    $maximum = $mode === 'web' ? llama_research_pilot_workflow_reservation($context['source'] !== '') : llama_research_pilot_reservation();
    if ($budget['model_id'] !== 'gpt-6-luna' || $budget['available'] < $maximum
        || llama_research_openai_key(app_config()) === null || !function_exists('curl_init')) {
        if ($result['proposals']) return ['result'=>$result,'status'=>count($result['proposals']).' free supported findings; paid research unavailable for remaining questions','pause'=>false];
        return ['result'=>llama_research_batch_empty(),'status'=>'Paused: model, API configuration or remaining budget unavailable. Current target has not been charged.','pause'=>true];
    }
    try {
        // The RIDB evidence is materialized; do not keep a second local
        // reference to an idle cache PDO when the pilot releases its pool.
        if (function_exists('llama_database_handles')
            && (llama_database_handles()['ridb_database'] ?? null) === $cache
            && !$cache->inTransaction()) unset($cache);
        $runner ??= static function(array $input,string $mode) use (&$db): array {
            return $mode === 'web' ? llama_research_pilot_run_workflow($db,$input)
                : llama_research_pilot_run($db,$input,false);
        };
        $paid = $runner($context,$mode);
        $merged = llama_research_batch_merge($result,$paid,$siteId);
        $status = !empty($paid['web_error']) ? 'Partial: official web pass unavailable; cached results retained'
            : (count($merged['proposals']) > 0 ? count($merged['proposals']).' supported findings' : 'No supported findings from ' . ($mode === 'web' ? 'official web research' : 'cached AI research') . '; unresolved questions remain.');
        return ['result'=>$merged,'status'=>$status,'pause'=>false];
    } catch (Throwable $e) {
        return ['result'=>$result,'status'=>'Paid research did not complete; cached facts retained. Check usage ledger; not retried.','pause'=>false];
    }
}


/** One official aggregate mobile-coverage pass per campground, never one paid
 * request per campsite for the same published aggregate. */
function llama_research_batch_coverage_target(PDO &$db,int $placeId,string $mode,?callable $runner=null): array
{
    require_once __DIR__ . '/research-scout-broad.php';
    $result = llama_research_batch_empty();
    if ($mode !== 'web') return ['result'=>$result,'status'=>'Official mobile coverage requires authorized web research','pause'=>false];
    $ctx = llama_research_broad_context($db,llama_research_pilot_context($db,$placeId),true);
    if (count($ctx['ridb_ids']) !== 1) {
        return ['result'=>$result,'status'=>'Coverage unresolved: no single verified campground ratings identity','pause'=>false];
    }
    if (empty($ctx['research_coverage'])) {
        return ['result'=>$result,'status'=>'All eligible carrier fields already have recorded values; no paid coverage request made','pause'=>false];
    }
    // Limit this call to the published aggregate, not individual reviews or other research.
    $ctx['fields']=[]; $ctx['place_fields']=[]; $ctx['site_fields']=[]; $ctx['targets']=[];
    $ctx['research_base_pricing']=false;
    $budget=llama_research_budget_snapshot($db);
    if ($budget['model_id']!=='gpt-6-luna' || $budget['available']<llama_research_pilot_reservation(true)
        || llama_research_openai_key(app_config())===null || !function_exists('curl_init')) {
        return ['result'=>$result,'status'=>'Paused: insufficient available budget or configuration for mobile coverage','pause'=>true];
    }
    try {
        $runner ??= static function(array $input) use (&$db): array { return llama_research_pilot_run($db,$input,true); };
        $result = $runner($ctx);
        $result['proposals']=array_values(array_filter($result['proposals']??[],static fn(array $p): bool => !empty($p['campground_coverage'])));
        return ['result'=>$result,'status'=>count($result['proposals']).' verified published campground carrier averages; no invented Site measurements','pause'=>false];
    } catch (Throwable $e) {
        return ['result'=>$result,'status'=>'Mobile coverage research did not complete; not retried. Check usage ledger.','pause'=>false];
    }
}

/** The price/season step is kept distinct from ordinary question answers.
 * Source excerpts are validated by the existing rates extractor. No network
 * request is repeated by the application step.
 */
function llama_research_batch_rates_target(PDO &$db,int $placeId,string $mode,?callable $runner=null): array
{
    $result = llama_research_batch_empty();
    $context = llama_research_pilot_context($db,$placeId);
    // Never automatically treat previously edited descriptions as an
    // official published price. Use the linked RIDB source passages.
    $sources = array_values(array_filter($context['sources'],static fn(array $s): bool =>
        preg_match('/^(?:Cached RIDB |Fresh RIDB |RIDB )/',(string)($s['label'] ?? '')) === 1));
    $scan = llama_research_rates_findings($sources);
    $sources = array_map(static fn(array $f): array =>
        ['label'=>$f['source_label'],'text'=>$f['evidence']],$scan['findings']);
    $pages = $context['official_web_pages'] ?? [];
    $linkedIds = $context['ridb_ids'] ?? [];
    $web = $mode === 'web' && ($pages || $linkedIds);
    if ((!$sources && !$web) || $mode === 'free') {
        return ['result'=>$result,'status'=>'No eligible cached official pricing or seasonal passages','pause'=>false];
    }
    $budget = llama_research_budget_snapshot($db);
    $reserve = ($sources ? llama_research_pilot_reservation() : 0) + ($web ? llama_research_pilot_reservation(true) : 0);
    if ($budget['model_id'] !== 'gpt-6-luna' || $budget['available'] < $reserve
        || llama_research_openai_key(app_config()) === null || !function_exists('curl_init')) {
        return ['result'=>$result,'status'=>'Paused: insufficient budget or research configuration for Rates & Closures.','pause'=>true];
    }
    $input = ['id'=>$placeId,'name'=>$context['name'],'site_count'=>$context['site_count'],
        'rates_ai'=>true,'sources'=>$sources,'source'=>implode("\n",array_column($sources,'text')),
        'fields'=>['rates_ai'=>true],'locality'=>$context['locality'] ?? '',
        'ridb_ids'=>$linkedIds,'official_web_pages'=>$pages,
        'official_pages'=>llama_research_rates_official_pages($linkedIds,$pages)];
    $runner ??= static function(array $input,bool $search) use (&$db): array {
        return llama_research_pilot_run($db,$input,$search);
    };
    try {
        if ($sources) $result = $runner($input,false);
    } catch (Throwable $e) {
        return ['result'=>$result,'status'=>'Rates & Closures research did not complete; not retried. Check usage ledger.','pause'=>false];
    }
    if ($web) {
        $input['already_found'] = array_map(static function(array $item): array {
            unset($item['evidence'],$item['source_label'],$item['source_index'],$item['source_url']);
            return $item;
        },$result['rate_closure_proposals'] ?? []);
        try {
            $online = $runner($input,true);
            $result = llama_research_batch_merge_rates($result,$online);
        } catch (Throwable $e) {
            return ['result'=>$result,'status'=>'Partial: official web pricing unavailable; cached findings retained.','pause'=>false];
        }
    }
    return ['result'=>$result,'status'=>count($result['rate_closure_proposals'] ?? []).' Rates & Closures findings from official data','pause'=>false];
}

/** Only the existing exact, supported operations qualify for automatic
 * acceptance. Other findings remain pending for the owner's review.
 */
function llama_research_batch_rate_eligible(array $item,array $linkedIds=[],array $agencyPages=[]): bool
{
    if (trim((string)($item['evidence'] ?? '')) === '' || ($item['qualifiers'] ?? null) !== '') return false;
    if (isset($item['source_url'])) {
        if (!llama_research_rate_source_bound($item['source_url'],$linkedIds,$agencyPages)) return false;
    } elseif (!preg_match('/^(?:Cached RIDB |Fresh RIDB |RIDB )/',(string)($item['source_label'] ?? ''))) return false;
    if ($item['kind'] === 'rate') {
        return llama_research_rates_category($item) !== null
            && $item['fee_kind'] === 'camping' && $item['unit'] === 'night'
            && $item['amount_min'] !== '' && $item['amount_max'] !== ''
            && (float)$item['amount_min'] === (float)$item['amount_max'];
    }
    if ($item['kind'] === 'operating_season') return $item['scope'] === 'whole_place'
        && in_array($item['date_kind'],['annual','dated'],true)
        && $item['start'] !== '' && $item['end'] !== '';
    return $item['kind'] === 'reservation' && $item['scope'] === 'whole_place'
        && $item['reservation_method'] === 'required' && $item['date_kind'] === 'none';
}

/** Re-read the current rates after each transaction. Seasons go first so
 * an explicitly seasonal price can use the newly saved exact period.
 * Existing prices and conflicts are protected by the ordinary rate planner.
 */
function llama_research_batch_apply_rates(PDO $db,int $placeId,int $actor,array $pending,array $run): array
{
    $id = $pending['run_id'];
    if ($run['model_id'] !== 'gpt-6-luna-rates' || $run['status'] !== 'completed') {
        throw new RuntimeException('Saved Rates & Closures findings unavailable.');
    }
    $items = llama_research_rates_review_proposals($run['result']);
    $place = admin_place_get($db,$placeId);
    if (!$place) throw new RuntimeException('Place unavailable.');
    $linkedIds = llama_research_pilot_linked_ids($db,$placeId);
    $agencyPages = llama_research_linked_agency_pages((string)$place['name'],llama_place_facility_public_data($db,$placeId));
    $states = llama_research_review_states($db,$id,$items);
    $selected = [];
    foreach ($pending['hashes'] as $hash) {
        $item = $items[$hash] ?? null;
        if (!$item) throw new RuntimeException('Saved rate finding changed.');
        if (($states[$hash]['decision'] ?? 'pending') === 'pending' && llama_research_batch_rate_eligible($item,$linkedIds,$agencyPages)) {
            $selected[] = $hash;
        }
    }
    if ($selected) llama_research_review_save($db,$placeId,$id,$actor,$selected,'approved',true,
        llama_research_review_version($items,$states),true);
    $ordered = $pending['hashes'];
    usort($ordered,static fn(string $a,string $b): int =>
        (int)($items[$b]['kind'] === 'operating_season') <=> (int)($items[$a]['kind'] === 'operating_season'));
    foreach ($ordered as $hash) {
        $plan = llama_research_rates_apply_preview($db,$placeId,$id);
        if (!llama_research_batch_rate_eligible($items[$hash],$linkedIds,$agencyPages) || empty($plan['rows'][$hash]['action'])) continue;
        // Do not auto-create one of several disagreeing operating windows.
        if ($items[$hash]['kind'] === 'operating_season') {
            foreach ($items as $otherHash=>$other) {
                if ($otherHash !== $hash && $other['kind'] === 'operating_season'
                    && ($plan['states'][$otherHash]['decision'] ?? 'pending') !== 'rejected'
                    && [$other['date_kind'],$other['start'],$other['end']] !==
                        [$items[$hash]['date_kind'],$items[$hash]['start'],$items[$hash]['end']]) continue 2;
            }
        }
        llama_research_rates_apply($db,$placeId,$id,$actor,$hash,$plan['version'],true,true);
    }
    $states = llama_research_review_states($db,$id,$items);
    $applied = 0;
    foreach ($pending['hashes'] as $hash) if (!empty($states[$hash]['applied_at'])) $applied++;
    return ['applied'=>$applied,'remaining'=>count($pending['hashes'])-$applied];
}


/** Identical facts from the two passes do not become competing rates.
 * Distinct values/qualifiers remain available to the conflict checks.
 */
function llama_research_batch_merge_rates(array $local,array $web): array
{
    $items = [];
    foreach (array_merge($local['rate_closure_proposals'] ?? [],$web['rate_closure_proposals'] ?? []) as $item) {
        $identity = $item;
        unset($identity['evidence'],$identity['source_label'],$identity['source_url'],$identity['source_index']);
        foreach (['target','qualifiers'] as $key) $identity[$key] = strtolower(trim($identity[$key]));
        foreach (['amount_min','amount_max'] as $key) if ($identity[$key] !== '') $identity[$key] = (float)$identity[$key];
        ksort($identity);
        $key = hash('sha256',serialize($identity));
        if (!isset($items[$key])) $items[$key] = $item;
    }
    $local['rate_closure_proposals'] = array_values($items);
    foreach (['input_tokens','output_tokens','estimated_microusd','web_calls'] as $key) {
        $local[$key] = (int)($local[$key] ?? 0)+(int)($web[$key] ?? 0);
    }
    $local['web_mode'] = true;
    $local['request_ids'] = array_merge($local['request_ids'] ?? [],$web['request_ids'] ?? []);
    return $local;
}
