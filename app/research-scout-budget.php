<?php
declare(strict_types=1);

require_once __DIR__ . '/research-scout-openai.php';

/** Monetary values are integer millionths of a US dollar, not floats. */
function llama_research_budget_parse(string $dollars): int
{
    $dollars = trim($dollars);
    if (!preg_match('/^(0|[1-9][0-9]{0,3})(?:\.([0-9]{1,2}))?$/D', $dollars, $parts)) {
        throw new InvalidArgumentException('Enter a budget between $0 and $1,000 with up to two decimal places.');
    }
    $micros = (int) $parts[1] * 1000000 + (int) str_pad($parts[2] ?? '', 6, '0');
    if ($micros > 1000000000) throw new InvalidArgumentException('The maximum pilot budget is $1,000.');
    return $micros;
}

function llama_research_budget_available(int $budget, int $settled, int $held): int
{
    return max(0, $budget - $settled - $held);
}

/** A missing or invalid singleton is a hard failure, not unlimited credit. */
function llama_research_budget_settings(PDO $db, bool $lock = false): array
{
    $row = $db->query('SELECT model_id, budget_microusd FROM research_scout_settings WHERE id = 1'
        . ($lock ? ' FOR UPDATE' : ''))->fetch(PDO::FETCH_ASSOC);
    if (!$row || !isset(llama_research_openai_models()[$row['model_id']])
        || !is_numeric($row['budget_microusd'])
        || (int) $row['budget_microusd'] < 0 || (int) $row['budget_microusd'] > 1000000000) {
        throw new RuntimeException('Research Scout budget settings are unavailable.');
    }
    return ['model_id'=>(string) $row['model_id'], 'budget_microusd'=>(int) $row['budget_microusd']];
}

function llama_research_budget_totals(PDO $db): array
{
    $row = $db->query("SELECT
        COALESCE(SUM(CASE WHEN status = 'settled' THEN actual_microusd ELSE 0 END), 0) AS settled,
        COALESCE(SUM(CASE WHEN status IN ('reserved','uncertain') THEN reserved_microusd ELSE 0 END), 0) AS held,
        COALESCE(SUM(input_tokens),0) AS input_tokens,
        COALESCE(SUM(output_tokens),0) AS output_tokens,
        COUNT(*) AS requests,
        COALESCE(SUM(status = 'uncertain'),0) AS uncertain,
        COALESCE(SUM(status = 'settled' AND actual_microusd IS NULL),0) AS invalid
        FROM research_scout_usage")->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int) $row['invalid'] !== 0) throw new RuntimeException('Research Scout usage ledger is invalid.');
    return array_map('intval', $row);
}

function llama_research_budget_snapshot(PDO $db): array
{
    $settings = llama_research_budget_settings($db);
    $totals = llama_research_budget_totals($db);
    return $settings + $totals + ['available'=>llama_research_budget_available(
        $settings['budget_microusd'], $totals['settled'], $totals['held']
    )];
}

function llama_research_budget_save(PDO $db, string $model, int $budget): void
{
    if (!isset(llama_research_openai_models()[$model]) || $budget < 0 || $budget > 1000000000) {
        throw new InvalidArgumentException('Choose a supported model and valid budget.');
    }
    $db->beginTransaction();
    try {
        llama_research_budget_settings($db, true);
        $stmt = $db->prepare('UPDATE research_scout_settings SET model_id=?, budget_microusd=? WHERE id=1');
        $stmt->execute([$model, $budget]);
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) $db->rollBack();
        throw $exception;
    }
}

/**
 * Future paid callers must calculate a conservative maximum server-side cost
 * before sending any request. Serialize the budget check and reservation on
 * the singleton lock. This helper itself never sends a paid request.
 */
function llama_research_budget_reserve(PDO $db, string $model, int $maximumMicros): string
{
    if ($maximumMicros <= 0) throw new InvalidArgumentException('A positive maximum request cost is required.');
    $db->beginTransaction();
    try {
        $settings = llama_research_budget_settings($db, true);
        $totals = llama_research_budget_totals($db);
        if ($model !== $settings['model_id']
            || $maximumMicros > llama_research_budget_available($settings['budget_microusd'], $totals['settled'], $totals['held'])) {
            throw new RuntimeException('Research request exceeds the selected model or remaining budget.');
        }
        $id = bin2hex(random_bytes(16));
        $stmt = $db->prepare('INSERT INTO research_scout_usage (request_id,model_id,reserved_microusd) VALUES (?,?,?)');
        $stmt->execute([$id,$model,$maximumMicros]);
        $db->commit();
        return $id;
    } catch (Throwable $exception) {
        if ($db->inTransaction()) $db->rollBack();
        throw $exception;
    }
}

/**
 * Unknown outcomes remain reserved. Only verified provider usage (including
 * verified zero charge) may settle a request. Never retry an ambiguous call
 * without reserving another maximum. Actual overruns are recorded, not hidden.
 */
function llama_research_budget_finish(PDO $db, string $requestId, ?int $actualMicros, ?int $inputTokens = null, ?int $outputTokens = null): void
{
    if (!preg_match('/^[a-f0-9]{32}$/D', $requestId)
        || ($actualMicros !== null && $actualMicros < 0)
        || ($inputTokens !== null && $inputTokens < 0)
        || ($outputTokens !== null && $outputTokens < 0)) {
        throw new InvalidArgumentException('Invalid research usage result.');
    }
    $db->beginTransaction();
    try {
        llama_research_budget_settings($db, true);
        $stmt = $db->prepare("UPDATE research_scout_usage SET status=?, actual_microusd=?, input_tokens=?, output_tokens=?
            WHERE request_id=? AND status IN ('reserved','uncertain')");
        $stmt->execute([$actualMicros === null ? 'uncertain' : 'settled', $actualMicros, $inputTokens, $outputTokens, $requestId]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Research usage record was not changed; check its state.');
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) $db->rollBack();
        throw $exception;
    }
}
