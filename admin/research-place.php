<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-runs.php';
$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');
$db = db();
$placeId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
$context = null;
$budget = null;
$error = '';
$result = null;
$canRun = false;
$history = [];
$selectedRun = null;
$storageReady = false;
$saveWarning = '';
try {
    $history = llama_research_run_history($db,$placeId);
    $storageReady = true;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        $selectedId = is_string($_GET['run'] ?? null) ? $_GET['run'] : ($history[0]['run_id'] ?? '');
        if ($selectedId !== '') {
            $selectedRun = llama_research_run_get($db,$placeId,$selectedId);
            if (!$selectedRun) $error = 'Saved research run not found for this Place.';
            elseif (in_array($selectedRun['model_id'],['ridb-rates','gpt-6-luna-rates'],true)) {
                // Keep dedicated evidence runs out of questionnaire proposal rendering.
                if (isset($_GET['run'])) {
                    $path = $selectedRun['model_id'] === 'gpt-6-luna-rates' ? '/research-rates-ai.php' : '/research-rates.php';
                    header('Location: '.$path.'?id='.$placeId.'&run='.$selectedId,true,303);
                    exit;
                }
                $selectedRun = null;
                foreach ($history as $entry) {
                    if (in_array($entry['model_id'],['ridb-rates','gpt-6-luna-rates'],true)) continue;
                    $selectedRun = llama_research_run_get($db,$placeId,$entry['run_id']);
                    break;
                }
                $result = $selectedRun['result'] ?? null;
            } else $result = $selectedRun['result'];
        }
    }
} catch (Throwable $e) {
    $storageReady = false;
    $error = 'Saved research storage unavailable. Run the Research Scout runs migration before making paid requests.';
}
$refresh = $_SESSION['research_pilot_ridb_refresh'] ?? [];
if (!is_array($refresh) || ($refresh['actor'] ?? 0) !== (int)$adminUser['id']
    || ($refresh['place'] ?? 0) !== $placeId || ($refresh['expires'] ?? 0) < time()) $refresh = [];
try {
    $context = llama_research_pilot_context($db,$placeId,$refresh);
    $budget = llama_research_budget_snapshot($db);
    $canRun = $storageReady && $budget['model_id'] === 'gpt-6-luna'
        && $budget['available'] >= llama_research_pilot_reservation()
        && llama_research_openai_key(app_config()) !== null
        && function_exists('curl_init') && $context['fields']
        && ($context['source'] !== '' || $budget['available'] >= llama_research_pilot_reservation(true))
        && session_status() === PHP_SESSION_ACTIVE;
} catch (Throwable $e) {
    if ($error === '') $error = 'Place or research budget unavailable. Check the Place and the budget migration.';
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['research_action'] ?? '') === 'refresh_ridb') {
    $refreshId = is_string($_POST['ridb_id'] ?? null) ? $_POST['ridb_id'] : '';
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])) {
        $error = 'Your session expired. Reload and try again.';
    } elseif (!$context || !in_array($refreshId,$context['ridb_ids'],true)
        || session_status() !== PHP_SESSION_ACTIVE) {
        $error = 'No linked RIDB facility is available to refresh.';
    } else {
        try {
            $fresh = llama_research_pilot_refresh_ridb($refreshId);
            $records = [];
            foreach ($context['ridb_ids'] as $linkedId) {
                $entry = $refresh['records'][$linkedId] ?? null;
                if (is_array($entry) && ($entry['expires'] ?? 0) >= time() && is_array($entry['record'] ?? null)) {
                    $records[$linkedId] = $entry;
                }
            }
            $records[$refreshId] = ['record'=>$fresh,'expires'=>time()+1800];
            $_SESSION['research_pilot_ridb_refresh'] = ['place'=>$placeId,'actor'=>(int)$adminUser['id'],
                'expires'=>time()+1800,'records'=>$records];
            unset($_SESSION['research_pilot_nonce']);
            header('Location: /research-place.php?id=' . $placeId, true, 303);
            exit;
        } catch (Throwable $e) {
            $error = 'The official RIDB record could not be refreshed. Existing sources are still available.';
        }
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $mode = $_POST['research_mode'] ?? 'local';
    $web = $mode === 'web';
    $nonce = $_POST['pilot_nonce'] ?? null;
    $pending = $_SESSION['research_pilot_nonce'] ?? null;
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])
        || !is_string($nonce) || !is_array($pending) || !is_string($pending['token'] ?? null)
        || !hash_equals($pending['token'],$nonce) || $pending['place'] !== $placeId
        || ($pending['actor'] ?? 0) !== (int)$adminUser['id']) {
        $error = 'The research form expired or was already submitted. Review the preview before running again.';
    } else {
        unset($_SESSION['research_pilot_nonce']);
        if (!$canRun || !in_array($mode,['local','web'],true)
            || (!$web && $context['source'] === '')
            || $budget['available'] < ($web ? llama_research_pilot_workflow_reservation($context['source'] !== '') : llama_research_pilot_reservation())
            || ($pending['hash'] ?? '') !== llama_research_run_hash($context)) {
            $error = 'The Place, eligible questions or budget changed. Review the current preview.';
        } else {
            $runId = null;
            try {
                $runId = llama_research_run_start($db,$placeId,(int)$adminUser['id'],$mode,$context);
                $result = llama_research_run_execute($db,$placeId,$runId,$context,$web);
                try {
                    $status = !empty($result['web_error']) ? 'partial' : 'completed';
                    llama_research_run_save($db,$placeId,$runId,$result,$status);
                    header('Location: /research-place.php?id='.$placeId.'&run='.$runId,true,303);
                    exit;
                } catch (Throwable $e) {
                    $saveWarning = 'Research returned, but the final snapshot could not be saved. Results below may be lost on leaving this page. Check saved history and usage before retrying.';
                }
            } catch (Throwable $e) {
                if ($runId !== null) {
                    try { llama_research_run_fail($db,$placeId,$runId); } catch (Throwable $ignored) {}
                }
                $error = 'Research could not complete. Check saved history and the usage ledger before retrying.';
            }
            // No automatic retries or questionnaire writes.
            try { $budget = llama_research_budget_snapshot($db); }
            catch (Throwable $e) { $budget = null; }
            $canRun = false;
        }
    }
}
$nonce = '';
if ($canRun && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $nonce = bin2hex(random_bytes(32));
    $_SESSION['research_pilot_nonce'] = ['token'=>$nonce,'place'=>$placeId,'actor'=>(int)$adminUser['id'],
        'hash'=>llama_research_run_hash($context)];
}
$adminPageTitle = 'Research Place';
$adminPageEyebrow = 'Research Scout';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div>
        <p>Expanded official-source extraction pilot</p>
        <h2><?= moderation_e($context['name'] ?? 'Choose a Place') ?></h2>
    </div>
    <?php if ($placeId > 0): ?><a class="admin-button is-muted" href="/place.php?id=<?= $placeId ?>">Back to Place</a><?php endif; ?>
    </header>
    <div class="admin-panel-body">
        <?php if ($error !== ''): ?><div class="admin-notice is-error" role="alert"><p><?= moderation_e($error) ?></p></div><?php endif; ?>
        <p>This pilot sends the Place name, public description, available official facts from all linked RIDB facility records and factual question candidates to OpenAI. Place candidates exclude recorded answers; universal Site candidates are separate review-only facts, not per-Site changes. Combined research extracts imported facts first, then sends only unresolved questions to official-site web research. No Resource edits or publishing.</p>
        <?php if ($context !== null): ?>
            <?php $placeCount = count(array_filter($context['fields'], static fn(array $field): bool => $field['scope'] === 'place')); ?>
            <p><?= $placeCount ?> unanswered Place questions; <?= count($context['fields']) - $placeCount ?> universal Site question candidates across <?= (int)$context['site_count'] ?> existing Sites. Model: GPT-6 Luna (medium reasoning). Unused reservations are released when usage is returned.</p>
            <p><?= moderation_e($context['cache_status']) ?></p>
            <p><a class="admin-button is-muted" href="/research-rates.php?id=<?= $placeId ?>">Research Rates &amp; Closures (free evidence scan)</a></p>
            <?php if ($context['site_count'] > 0): ?>
                <p><a class="admin-button" href="/research-campground.php?id=<?= $placeId ?>">Research and fill entire campground</a>
                <a class="admin-button is-muted" href="/research-individual-sites.php?id=<?= $placeId ?>">Research individual Sites (free RIDB scan)</a></p>
            <?php endif; ?>
            <p>Pets Allowed: <?= moderation_e($context['pet_status']) ?></p>
            <?php if ($context['ridb_statuses']): ?>
                <h3>Linked RIDB facilities</h3>
                <ul>
                <?php foreach ($context['ridb_statuses'] as $sourceStatus): ?>
                    <li>RIDB #<?= moderation_e($sourceStatus['id']) ?>: <?= moderation_e($sourceStatus['status']) ?>
                        <a href="/ridb-facility.php?id=<?= rawurlencode($sourceStatus['id']) ?>" target="_blank" rel="noopener noreferrer">Inspect</a></li>
                <?php endforeach; ?>
                </ul>
                <form method="post" action="/research-place.php?id=<?= $placeId ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="research_action" value="refresh_ridb">
                    <label for="refresh-ridb-id">Facility to refresh</label>
                    <select id="refresh-ridb-id" name="ridb_id">
                        <?php foreach ($context['ridb_ids'] as $linkedId): ?>
                            <option value="<?= moderation_e($linkedId) ?>">RIDB #<?= moderation_e($linkedId) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="admin-button is-muted">Fetch latest official RIDB record</button>
                </form>
                <p>All available linked cached records are included automatically. Refresh an individual record through the official API if needed. Each refreshed record stays in this Admin session for 30 minutes; no AI call is made.</p>
            <?php endif; ?>
            <details><summary>Source material (<?= count($context['sources']) ?> passages; 42 KB total limit)</summary>
                <?php foreach ($context['sources'] as $source): ?>
                    <h3><?= moderation_e($source['label']) ?></h3><p><?= nl2br(moderation_e($source['text'])) ?></p>
                <?php endforeach; ?>
            </details>
            <details><summary>Eligible questions</summary><ul>
                <?php foreach ($context['fields'] as $field): ?><li><?= moderation_e(($field['scope'] === 'all_sites' ? 'All Sites: ' : 'Place: ') . $field['label']) ?></li><?php endforeach; ?>
            </ul></details>
            <?php if ($budget !== null): ?>
                <p>Remaining application budget: <?= moderation_e('$' . number_format($budget['available']/1000000,6)) ?></p>
            <?php endif; ?>
            <?php if ($nonce !== ''): ?>
                <form method="post" action="/research-place.php?id=<?= $placeId ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="pilot_nonce" value="<?= moderation_e($nonce) ?>">
                    <button type="submit" name="research_mode" value="local" class="admin-button" <?= $context['source'] === '' ? 'disabled' : '' ?>>Research imported data</button>
                    <button type="submit" name="research_mode" value="web" class="admin-button" <?= $budget['available'] < llama_research_pilot_workflow_reservation($context['source'] !== '') ? 'disabled' : '' ?>>Research imported data, then missing answers online</button>
                    <p>Imported-data reservation: $0.27. Combined mode requires up to $1.47 available (or $1.20 without local source text). Each pass reserves separately; these are conservative holds, not expected charges. Up to three web tool calls, only for questions unresolved after local extraction. Each web call costs $0.01 plus tokens. Uncertain requests retain their reservation. Web claims require manual source verification.</p>
                </form>
            <?php elseif ($result === null): ?>
                <p>To run the pilot, open this Place again with eligible questions, the Luna model selected and enough budget for the selected mode.</p>
            <?php endif; ?>
        <?php endif; ?>
        <p><a href="/research-scout.php">Research Scout settings and usage</a></p>
        <?php if ($storageReady): ?>
            <h3>Saved research history</h3>
            <?php if (!$history): ?><p>No saved runs for this Place yet.</p><?php endif; ?>
            <?php foreach ($history as $saved): ?>
                <p><a href="/research-place.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($saved['run_id']) ?>"><?= moderation_e($saved['created_at']) ?></a>
                    · <?= moderation_e(match ($saved['model_id']) { 'ridb-rates'=>'Rates & Closures evidence scan','gpt-6-luna-rates'=>'Rates & Closures AI research','ridb-structured'=>'Free RIDB Site scan',default=>$saved['research_mode'] === 'web' ? 'Imported + web' : 'Imported only' }) ?>
                    · <?= moderation_e(match ($saved['status']) {
                        'completed'=>'Completed','partial'=>'Partial / checkpoint saved','failed'=>'Failed','running'=>'Started; outcome not yet recorded',default=>'Unknown',
                    }) ?> · <?= (int)$saved['proposal_count'] ?> <?= $saved['model_id'] === 'ridb-rates' ? 'passages' : 'proposals' ?></p>
            <?php endforeach; ?>
            <p>Opening saved research does not call OpenAI. The latest 30 runs are listed. A new research request is always explicit.</p>
        <?php endif; ?>
        <?php if ($selectedRun !== null && $result === null): ?>
            <p>This run has no saved result. Check the usage ledger before starting another request.</p>
        <?php endif; ?>
    </div>
</section>
<?php if ($result !== null): ?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p><?= $selectedRun !== null ? 'Saved research preview' : 'Unsaved research preview' ?></p><h2><?= count($result['proposals']) ?> proposed answers</h2></div></header>
    <div class="admin-panel-body">
        <?php if ($saveWarning !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($saveWarning) ?></div><?php endif; ?>
        <?php if ($selectedRun !== null): ?>
            <p>Run <?= moderation_e($selectedRun['run_id']) ?> · <?= moderation_e($selectedRun['created_at']) ?> · <?= moderation_e($selectedRun['model_id']) ?>
                · <?= (int)$selectedRun['site_count'] ?> Sites at research time.</p>
            <?php if (in_array($selectedRun['status'],['completed','partial'],true) && $result['proposals']): ?>
                <?php
                    $directProposals=[]; $directStates=[]; $directCount=0;
                    try {
                        require_once dirname(__DIR__).'/app/research-scout-reviews.php';
                        $directProposals=llama_research_review_proposals($result);
                        $directStates=llama_research_review_states($db,$selectedRun['run_id'],$directProposals);
                        foreach ($directProposals as $hash=>$item) {
                            if (empty($directStates[$hash]['applied_at']) && in_array($directStates[$hash]['decision']??'pending',['pending','approved'],true)) $directCount++;
                        }
                    } catch (Throwable $e) { $directCount=0; }
                ?>
                <div class="admin-user-form-actions">
                    <?php if ($directCount>0): ?>
                        <form method="post" action="/research-review.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($selectedRun['run_id']) ?>">
                            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                            <input type="hidden" name="version" value="<?= moderation_e(llama_research_review_version($directProposals,$directStates)) ?>">
                            <button class="admin-button" type="submit" name="decision" value="save_all">Save all <?= $directCount ?> remaining suggestions to Place / Sites</button>
                        </form>
                    <?php endif; ?>
                    <a class="admin-button is-secondary" href="/research-review.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($selectedRun['run_id']) ?>">Choose individual answers to save</a>
                </div>
                <p>Saving writes to the questionnaires, not just the research history. Review the evidence below before saving all. Previously recorded answers are protected.</p>
            <?php endif; ?>
            <?php if ($selectedRun['status'] === 'partial'): ?><p>Partial result: a later pass may not have completed or been saved. Check usage before retrying.</p><?php endif; ?>
            <?php if (!empty($result['campground_batch'])): ?>
                <p><a class="admin-button" href="/research-campground.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($selectedRun['run_id']) ?>">Open campground research progress and review groups</a></p>
            <?php elseif (!empty($result['site_target'])): ?><p>Individual Site AI research: <?= moderation_e($result['site_target']['site_label']) ?> (RIDB #<?= moderation_e($result['site_target']['ridb_site_id']) ?>). Exact targets and current answers are rechecked before application.</p>
            <?php elseif ($selectedRun['model_id'] === 'ridb-structured'): ?><p>Structured Site scan: exact targets and current answers are rechecked before application.</p>
            <?php elseif ($context === null || !hash_equals($selectedRun['context_hash'],llama_research_run_hash($context))): ?>
                <p>Current research context differs from this snapshot or could not be loaded. Recheck evidence and existing answers before applying anything.</p>
            <?php endif; ?>
        <?php endif; ?>
        <p>Estimated upper-rate usage cost: <?= moderation_e('$' . number_format($result['estimated_microusd']/1000000,6)) ?>;
            <?= (int)$result['input_tokens'] ?> input and <?= (int)$result['output_tokens'] ?> output tokens; <?= (int)$result['web_calls'] ?> web tool calls.</p>
        <?php if (isset($result['local_count'])): ?>
            <p>Imported-data pass: <?= (int)$result['local_count'] ?> proposals.
                Web pass: <?= (int)$result['web_count'] ?> additional proposals from <?= (int)$result['web_question_count'] ?> remaining questions.</p>
            <?php if (!$result['web_attempted']): ?><p>Web research skipped: all eligible questions were resolved locally.</p><?php endif; ?>
            <?php if ($result['web_error'] !== ''): ?><div class="admin-notice is-error" role="alert"><p><?= moderation_e($result['web_error']) ?></p></div><?php endif; ?>
            <p>Successful-pass estimated costs: imported data <?= moderation_e('$'.number_format($result['local_cost']/1000000,6)) ?>;
                web <?= moderation_e('$'.number_format($result['web_cost']/1000000,6)) ?>.</p>
        <?php endif; ?>
        <p>Check the evidence, scope, and any conflicting existing information. All Sites proposals require universal applicability; existing individual answers have not been compared. An exact excerpt is not proof of a correct interpretation. For saved research, use the save buttons above to write selected or all remaining answers directly to the questionnaires. Saved suggestions remain in research history.</p>
        <?php foreach ($result['proposals'] as $item): ?>
            <div class="admin-panel">
                <p><strong><?= moderation_e(($item['scope'] === 'site' ? $item['site_label'].': ' : ($item['scope'] === 'all_sites' ? 'All Sites: ' : 'Place: ')) . $item['label']) ?>:</strong> <?= moderation_e($item['answer_label']) ?></p>
                <p><?= moderation_e($item['evidence']) ?></p>
                <p>Source: <?= moderation_e($item['source_label']) ?>
                <?php if (!empty($item['external']) && llama_research_pilot_web_url($item['source_url'] ?? null)): ?>
                    <a href="<?= moderation_e($item['source_url']) ?>" target="_blank" rel="noopener noreferrer">Open official source</a>
                    <br>Web claim: source URL was returned by the search tool, but the factual claim has not been independently verified.
                <?php endif; ?></p>
            </div>
        <?php endforeach; ?>
        <?php if (!$result['proposals']): ?><p>No supported answers passed validation.</p><?php endif; ?>
        <?php
        $diagnosticLabels = [
            'accepted'=>'Accepted proposal','web_review'=>'Web proposal: verify source','unsupported'=>'Model reported insufficient or ambiguous evidence',
            'omitted'=>'Model did not answer','invalid_format'=>'Invalid result format',
            'evidence_rejected'=>'Evidence did not match local text or a consulted official URL','choice_rejected'=>'Answer not in available choices',
            'canonical_rejected'=>'Failed canonical question validation','conflicting'=>'Conflicting proposals',
        ];
        $diagnostics = $result['diagnostics'];
        ?>
        <h3>Extraction coverage</h3>
        <p><?= (int)$diagnostics['returned'] ?> entries returned across the completed pass(es), covering <?= count($diagnostics['questions']) ?> unique eligible questions.
            <?= (int)$diagnostics['unrecognized'] ?> entries did not identify an eligible question.</p>
        <details open><summary>Question-by-question results</summary>
            <ul>
            <?php foreach ($diagnostics['questions'] as $question): ?>
                <li><?= moderation_e(($question['scope'] === 'site' ? '' : ($question['scope'] === 'all_sites' ? 'All Sites: ' : 'Place: ')) . $question['label']) ?>:
                    <?= moderation_e($diagnosticLabels[$question['status']] ?? 'Not available') ?></li>
            <?php endforeach; ?>
            </ul>
        </details>
    </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/_footer.php'; ?>
