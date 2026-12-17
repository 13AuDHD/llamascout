<?php
declare(strict_types=1);

require_once __DIR__ . '/research-scout-pilot.php';

/** Saved snapshots are research proposals, never canonical questionnaire answers. */
function llama_research_run_hash(array $context): string
{
    return hash('sha256',serialize($context));
}

function llama_research_run_start(PDO $db,int $placeId,int $actor,string $mode,array $context,string $model = 'gpt-6-luna'): string
{
    if ($placeId < 1 || $actor < 1 || ($context['id'] ?? 0) !== $placeId
        || !in_array($mode,['local','web'],true) || !in_array($model,['gpt-6-luna','ridb-structured','ridb-rates','gpt-6-luna-rates'],true)
        || (in_array($model,['ridb-structured','ridb-rates','gpt-6-luna-rates'],true) && $mode !== 'local')) throw new InvalidArgumentException('Invalid research run.');
    $id = bin2hex(random_bytes(16));
    // This insert must succeed before any paid request can begin.
    $stmt = $db->prepare('INSERT INTO research_scout_runs
        (run_id,place_id,actor_user_id,model_id,research_mode,context_hash,site_count)
        VALUES (?,?,?,?,?,?,?)');
    $stmt->execute([$id,$placeId,$actor,$model,$mode,llama_research_run_hash($context),(int)$context['site_count']]);
    return $id;
}

/** Encode only the validated result envelope. No API response or prompt is stored. */
function llama_research_run_encode(array $result): string
{
    if (!is_array($result['proposals'] ?? null) || !array_is_list($result['proposals'])
        || !is_array($result['diagnostics']['questions'] ?? null)) {
        throw new InvalidArgumentException('Invalid research result snapshot.');
    }
    $allowed = ['proposals','diagnostics','input_tokens','output_tokens','estimated_microusd',
        'web_calls','web_mode','local_count','web_count','local_cost','web_cost','web_error',
        'web_attempted','web_question_count','request_ids','site_target','campground_batch',
        'rate_closure_findings','rate_closure_omitted','rate_closure_cache_status','rate_closure_proposals','rate_screenshot_draft','rate_closure_evidence_run','visitor_coverage','broad_research','base_rate_proposals','free_source_scan','unified_import','append_parent','append_conflicts'];
    $json = json_encode(array_intersect_key($result,array_fill_keys($allowed,true)),
        JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if (strlen($json) > 1048576) throw new RuntimeException('Research result snapshot exceeds storage limit.');
    return $json;
}

function llama_research_run_save(PDO $db,int $placeId,string $id,array $result,string $status): void
{
    if (!in_array($status,['partial','completed'],true)) throw new InvalidArgumentException('Invalid research run status.');
    $json = llama_research_run_encode($result);
    $stmt = $db->prepare("UPDATE research_scout_runs SET result_json=?, proposal_count=?, status=?
        WHERE run_id=? AND place_id=? AND status IN ('running','partial')");
    $stmt->execute([$json,count($result['rate_screenshot_draft'] ?? $result['rate_closure_proposals'] ?? $result['rate_closure_findings'] ?? $result['proposals']),$status,$id,$placeId]);
    if ($stmt->rowCount() !== 1) {
        // A final partial result may equal the already committed checkpoint.
        $check = $db->prepare('SELECT status,result_json FROM research_scout_runs WHERE run_id=? AND place_id=?');
        $check->execute([$id,$placeId]);
        $row = $check->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] !== $status || $row['result_json'] !== $json) {
            throw new RuntimeException('Research snapshot could not be saved.');
        }
    }
}

function llama_research_run_fail(PDO $db,int $placeId,string $id): void
{
    // Never discard a completed local checkpoint or mark it failed.
    $stmt = $db->prepare("UPDATE research_scout_runs SET status='failed'
        WHERE run_id=? AND place_id=? AND status='running' AND result_json IS NULL");
    $stmt->execute([$id,$placeId]);
}

function llama_research_run_history(PDO $db,int $placeId): array
{
    $stmt = $db->prepare('SELECT run_id,model_id,research_mode,status,proposal_count,created_at,updated_at
        FROM research_scout_runs WHERE place_id=? ORDER BY created_at DESC,run_id DESC LIMIT 30');
    $stmt->execute([$placeId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function llama_research_run_get(PDO $db,int $placeId,string $id): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/D',$id)) return null;
    $stmt = $db->prepare('SELECT * FROM research_scout_runs WHERE run_id=? AND place_id=? LIMIT 1');
    $stmt->execute([$id,$placeId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $row['result'] = null;
    if ($row['result_json'] !== null) {
        $row['result'] = json_decode($row['result_json'],true,512,JSON_THROW_ON_ERROR);
        llama_research_run_encode($row['result']);
    }
    unset($row['result_json']);
    return $row;
}

/** A combined run saves its first pass before attempting the second paid call. */
function llama_research_run_execute(PDO &$db,int $placeId,string $id,array $context,bool $web,?callable $runner=null): array
{
    $runner ??= static function(array $input,bool $search) use (&$db): array {
        return llama_research_pilot_run($db,$input,$search);
    };
    // Broad campground research is one bounded search request, not a
    // separate imported-data pass followed by a search for each Site.
    if (!empty($context['unified_import'])) return $runner($context,$web);
    if (!empty($context['broad_mode'])) return $runner($context,true);
    $checkpoint = static function(array $input,bool $search) use (&$db,$placeId,$id,$runner): array {
        $result = $runner($input,$search);
        if (!$search) llama_research_run_save($db,$placeId,$id,$result,'partial');
        return $result;
    };
    return $web ? llama_research_pilot_run_workflow($db,$context,$checkpoint) : $runner($context,false);
}
