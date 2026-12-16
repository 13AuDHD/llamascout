<?php
declare(strict_types=1);

require_once __DIR__ . '/research-scout-runs.php';
require_once __DIR__ . '/admin-users.php';

/** Approval belongs to an exact saved proposal, not just its question key. */
function llama_research_review_proposals(array $result): array
{
    $rows = [];
    $proposals = $result['proposals'] ?? null;
    if (!is_array($proposals) || !array_is_list($proposals) || count($proposals)>500) {
        throw new RuntimeException('Invalid saved proposals.');
    }
    foreach ($proposals as $item) {
        if (!is_array($item)) throw new RuntimeException('Invalid saved proposal.');
        foreach (['key','scope','label','value','answer_label','evidence','source_label','source_url'] as $key) {
            if (!is_string($item[$key] ?? null)) throw new RuntimeException('Invalid saved proposal field.');
        }
        $visitor = ($item['visitor_observation'] ?? false) === true;
        $broad = ($item['broad_research'] ?? false) === true;
        if ($broad) require_once __DIR__ . '/research-scout-broad.php';
        $supplied=($item['supplied_evidence']??false)===true;
        if ($broad && ($visitor || !in_array($item['scope'],['place','site'],true)
            || ($supplied ? ($item['external']!==false || $item['source_url']!=='') : (empty($item['external']) || !llama_research_broad_source_url($item['source_url']))))) throw new RuntimeException('Invalid broad research source.');
        if ($visitor) require_once __DIR__ . '/research-scout-visitor.php';
        if ($visitor && (!$item['external'] || $item['scope']==='all_sites'
            || !llama_research_visitor_source_url($item['source_url']))) throw new RuntimeException('Invalid visitor source.');
        if (!in_array($item['scope'],['place','all_sites','site'],true)
            || !is_bool($item['external'] ?? null)
            || ($item['external'] && !$visitor && !$broad && !llama_research_pilot_web_url($item['source_url']))
            || (!$item['external'] && $item['source_url'] !== '')) {
            throw new RuntimeException('Invalid saved proposal scope or source.');
        }
        if ($item['scope'] === 'site' && (!is_int($item['site_id'] ?? null) || $item['site_id'] < 1
            || !is_string($item['site_label'] ?? null)
            || ($broad ? (!is_string($item['site_identity'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D',$item['site_identity']))
                : (!is_string($item['ridb_site_id'] ?? null) || !preg_match('/^[0-9]{1,20}$/D',$item['ridb_site_id'])
                || !is_string($item['ridb_facility_id'] ?? null) || !preg_match('/^[0-9]{1,20}$/D',$item['ridb_facility_id']))))) {
            throw new RuntimeException('Invalid individual Site identity.');
        }
        if (isset($item['ridb_group_identity']) && ($item['scope']!=='site' || $broad
            || !is_string($item['ridb_group_identity']) || !preg_match('/^[a-f0-9]{64}$/D',$item['ridb_group_identity']))) {
            throw new RuntimeException('Invalid confirmed source group identity.');
        }
        $snapshot = $item;
        ksort($snapshot);
        $hash = hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        if (isset($rows[$hash])) throw new RuntimeException('Duplicate saved proposal.');
        $rows[$hash] = $item;
    }
    return $rows;
}

/** Only current proposal hashes are considered; a replaced snapshot cannot inherit approval. */
function llama_research_review_states(PDO $db,string $runId,array $proposals): array
{
    $stmt = $db->prepare('SELECT proposal_hash,decision,reviewer_user_id,reviewed_at,applied_at,applied_by_user_id
        FROM research_scout_reviews WHERE run_id=? ORDER BY proposal_hash');
    $stmt->execute([$runId]);
    $states = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $hash = (string)$row['proposal_hash'];
        if (isset($proposals[$hash])) $states[$hash] = $row;
    }
    return $states;
}

function llama_research_review_version(array $proposals,array $states): string
{
    ksort($proposals);
    ksort($states);
    return hash('sha256',serialize([array_keys($proposals),$states]));
}

function llama_research_review_selection(array $proposals,array $selected,string $decision,bool $confirmed): array
{
    if (!in_array($decision,['approved','rejected','pending'],true)
        || !$selected || count($selected)>500 || ($decision === 'approved' && !$confirmed)) {
        throw new InvalidArgumentException('Select proposals and confirm the review decision.');
    }
    $hashes = [];
    foreach ($selected as $hash) {
        if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D',$hash) || !isset($proposals[$hash])) {
            throw new InvalidArgumentException('Selection does not belong to the current saved result.');
        }
        $hashes[$hash] = true;
    }
    return array_keys($hashes);
}

/** Serialize review decisions with updates to the saved run, without writing answers. */
function llama_research_review_save(PDO $db,int $placeId,string $runId,int $actor,array $selected,
    string $decision,bool $confirmed,string $version,bool $automatic=false): int
{
    if ($placeId<1 || $actor<1 || !preg_match('/^[a-f0-9]{32}$/D',$runId)
        || !preg_match('/^[a-f0-9]{64}$/D',$version)) throw new InvalidArgumentException('Invalid research review.');
    $db->beginTransaction();
    try {
        $lock = $db->prepare('SELECT model_id,status,result_json FROM research_scout_runs
            WHERE run_id=? AND place_id=? FOR UPDATE');
        $lock->execute([$runId,$placeId]);
        $run = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$run || !in_array($run['status'],['completed','partial'],true) || $run['result_json'] === null) {
            throw new InvalidArgumentException('No reviewable research snapshot for this Place.');
        }
        $result = json_decode($run['result_json'],true,512,JSON_THROW_ON_ERROR);
        if ($run['model_id'] === 'gpt-6-luna-rates') {
            require_once __DIR__ . '/research-scout-apply-rates.php';
            $proposals = llama_research_rates_review_proposals($result);
        } else {
            $proposals = llama_research_review_proposals($result);
        }
        $states = llama_research_review_states($db,$runId,$proposals);
        if (!hash_equals(llama_research_review_version($proposals,$states),$version)) {
            throw new InvalidArgumentException('The research or decisions changed. Reload the review before submitting.');
        }
        if ($decision === 'approve_pending') {
            $decision = 'approved';
            $selected = array_keys(array_filter($proposals,static fn(array $item,string $hash): bool =>
                ($states[$hash]['decision'] ?? 'pending') === 'pending',ARRAY_FILTER_USE_BOTH));
        }
        $hashes = llama_research_review_selection($proposals,$selected,$decision,$confirmed);
        $stmt = $db->prepare('INSERT INTO research_scout_reviews
            (run_id,proposal_hash,decision,reviewer_user_id,reviewed_at)
            VALUES (?,?,?,?,UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE decision=VALUES(decision),
                reviewer_user_id=VALUES(reviewer_user_id),reviewed_at=UTC_TIMESTAMP()');
        $changed = [];
        $enrichmentContext=null;
        foreach ($hashes as $hash) {
            if ($automatic && (!empty($proposals[$hash]['supplied_evidence']) || !empty($proposals[$hash]['visitor_observation']))) throw new InvalidArgumentException('Public web observations require explicit human review.');
            if (!empty($proposals[$hash]['campground_coverage']) || ($automatic && !empty($proposals[$hash]['broad_research']))) {
                require_once __DIR__ . '/research-scout-enrichment.php';
                $enrichmentContext ??= llama_research_enrichment_context($db,$placeId,true);
                if (!(!empty($proposals[$hash]['campground_coverage']) && !empty($proposals[$hash]['supplied_evidence']) && !$automatic
                    ? llama_research_coverage_proposal_valid($proposals[$hash],$enrichmentContext['linked'])
                    : llama_research_enrichment_eligible($proposals[$hash],$enrichmentContext))) {
                    throw new InvalidArgumentException('Unbound public web findings require explicit human review.');
                }
            }
            if (($states[$hash]['decision'] ?? 'pending') === $decision) continue;
            if (!empty($states[$hash]['applied_at'])) {
                throw new InvalidArgumentException('An applied proposal cannot be returned to pending or rejected. Edit the questionnaire directly to correct it.');
            }
            $stmt->execute([$runId,$hash,$decision,$actor]);
            $changed[] = ['proposal_hash'=>$hash,'key'=>$proposals[$hash]['key'],'scope'=>$proposals[$hash]['scope']];
        }
        if ($changed) admin_users_audit($db,$actor,null,
            $automatic ? 'research_scout.proposals_auto_approved':'research_scout.proposals_reviewed',
            $automatic ? 'Automatically accepted supported research under administrator-authorized enrichment.':'Recorded research proposal review decisions.',
            ['place_id'=>$placeId,'run_id'=>$runId,'decision'=>$decision,'automatic'=>$automatic,'proposals'=>$changed]);
        $db->commit();
        return count($changed);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
