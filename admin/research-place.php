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
$canVisitor = false;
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
    $canVisitor = $storageReady && $budget['model_id'] === 'gpt-6-luna'
        && $budget['available'] >= llama_research_pilot_reservation()
        && llama_research_openai_key(app_config()) !== null && function_exists('curl_init')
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
    $visitor = $mode === 'visitor';
    $visitorText = is_string($_POST['visitor_text'] ?? null) ? trim($_POST['visitor_text']) : '';
    $web = $mode === 'web' || ($visitor && $visitorText==='');
    $nonce = $_POST['pilot_nonce'] ?? null;
    $pending = $_SESSION['research_pilot_nonce'] ?? null;
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])
        || !is_string($nonce) || !is_array($pending) || !is_string($pending['token'] ?? null)
        || !hash_equals($pending['token'],$nonce) || $pending['place'] !== $placeId
        || ($pending['actor'] ?? 0) !== (int)$adminUser['id']) {
        $error = 'The research form expired or was already submitted. Review the preview before running again.';
    } else {
        unset($_SESSION['research_pilot_nonce']);
        if (($visitor ? !$canVisitor : !$canRun) || !in_array($mode,['local','web','visitor'],true)
            || (!$visitor && !$web && $context['source'] === '')
            || $budget['available'] < ($visitor ? llama_research_pilot_reservation($web)
                : ($web ? llama_research_pilot_workflow_reservation($context['source'] !== '') : llama_research_pilot_reservation()))
            || ($pending['hash'] ?? '') !== llama_research_run_hash($context)) {
            $error = 'The Place, eligible questions or budget changed. Review the current preview.';
        } else {
            $runId = null;
            try {
                if ($visitor) {
                    require_once dirname(__DIR__).'/app/research-scout-visitor.php';
                    $url=is_string($_POST['visitor_url'] ?? null) ? trim($_POST['visitor_url']) : '';
                    $context=llama_research_visitor_context($db,$context,$url,$visitorText,($_POST['visitor_authorized'] ?? '')==='1');
                }
                $runId = llama_research_run_start($db,$placeId,(int)$adminUser['id'],$web ? 'web':'local',$context);
                $result = $visitor ? llama_research_pilot_run($db,$context,$web)
                    : llama_research_run_execute($db,$placeId,$runId,$context,$web);
                try {
                    $status = !empty($result['web_error']) || ($visitor && ($result['visitor_coverage']['status'] ?? '')!=='review_text_read') ? 'partial' : 'completed';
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
                $error = $visitor && $runId===null && $e instanceof InvalidArgumentException ? $e->getMessage()
                    : 'Research could not complete. Check saved history and the usage ledger before retrying.';
            }
            // No automatic retries or questionnaire writes.
            try { $budget = llama_research_budget_snapshot($db); }
            catch (Throwable $e) { $budget = null; }
            $canRun = false;
        }
    }
}
$nonce = '';
if (($canRun || $canVisitor) && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $nonce = bin2hex(random_bytes(32));
    $_SESSION['research_pilot_nonce'] = ['token'=>$nonce,'place'=>$placeId,'actor'=>(int)$adminUser['id'],
        'hash'=>llama_research_run_hash($context)];
}
// Loading a saved result or submitting a review never calls OpenAI.
$researchProposals = []; $researchStates = []; $researchReviewReady = false;
$researchReviewError = '';
$researchNotice = ''; $researchSaveError = '';
$feedback = $_SESSION['research_results_feedback'] ?? null;
if (is_array($feedback) && ($feedback['place'] ?? 0) === $placeId
    && ($feedback['run'] ?? '') === ($selectedRun['run_id'] ?? null)
    && ($feedback['actor'] ?? 0) === (int)$adminUser['id']) {
    $researchNotice = (string)($feedback['notice'] ?? '');
    $researchSaveError = (string)($feedback['error'] ?? '');
    unset($_SESSION['research_results_feedback']);
}
if ($selectedRun !== null && is_array($result)
    && in_array($selectedRun['status'],['completed','partial'],true)) {
    try {
        require_once dirname(__DIR__).'/app/research-scout-reviews.php';
        $researchProposals = llama_research_review_proposals($result);
        $researchStates = llama_research_review_states($db,$selectedRun['run_id'],$researchProposals);
        $researchReviewReady = true;
    } catch (Throwable $e) {
        llama_log_caught_exception($e,'research.results_review');
        $researchReviewError = 'These saved findings cannot be selected yet. The saved review could not be loaded; no answers have been changed.';
    }
}
$adminPageTitle = 'Research Place';
$adminPageEyebrow = 'Research Scout';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel research-workspace">
    <header class="admin-panel-header research-heading">
        <div><p>Research Scout</p><h2><?= moderation_e($context['name'] ?? 'Choose a Place') ?></h2></div>
        <?php if ($placeId > 0): ?><a class="admin-button is-muted" href="/place.php?id=<?= $placeId ?>">Back to Place</a><?php endif; ?>
    </header>
    <div class="admin-panel-body">
        <?php if ($error !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <div class="research-overview">
            <div class="research-stat"><span>Available research budget</span>
                <strong><?= $budget !== null ? moderation_e('$'.number_format($budget['available']/1000000,2)) : 'Unavailable' ?></strong>
                <a href="/research-scout.php">Budget &amp; usage</a>
            </div>
            <?php if ($context !== null): ?>
                <?php $placeCount = count(array_filter($context['fields'], static fn(array $field): bool => $field['scope'] === 'place')); ?>
                <div class="research-stat"><span>Existing Sites</span><strong><?= (int)$context['site_count'] ?></strong><span><?= $placeCount ?> unanswered Place questions</span></div>
            <?php endif; ?>
            <?php if (is_array($result)): ?>
                <div class="research-stat"><span>Last research cost (estimated)</span><strong><?= moderation_e('$'.number_format((int)($result['estimated_microusd'] ?? 0)/1000000,4)) ?></strong><a href="#research-results">View findings</a></div>
            <?php endif; ?>
        </div>
        <?php if ($context !== null): ?>
        <div class="research-action-grid">
            <?php if ($context['site_count'] > 0): ?>
                <div class="research-action research-action-primary">
                    <h3>Entire campground</h3><p>Research the Place, individual Sites, pricing and shared amenities together.</p>
                    <a class="admin-button" href="/research-campground.php?id=<?= $placeId ?>">Research and fill campground</a>
                </div>
            <?php endif; ?>
            <div class="research-action">
                <h3>Place &amp; shared Site facts</h3>
                <?php if ($nonce !== ''): ?>
                    <form method="post" action="/research-place.php?id=<?= $placeId ?>">
                        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                        <input type="hidden" name="pilot_nonce" value="<?= moderation_e($nonce) ?>">
                        <button type="submit" name="research_mode" value="local" class="admin-button is-muted" <?= $context['source'] === '' ? 'disabled' : '' ?>>Research imported data</button>
                        <button type="submit" name="research_mode" value="web" class="admin-button" <?= $budget['available'] < llama_research_pilot_workflow_reservation($context['source'] !== '') ? 'disabled' : '' ?>>Research imported data + web</button>
                    </form>
                    <p class="research-secondary">Budget required: <?= moderation_e('$'.number_format(llama_research_pilot_reservation()/1000000,2)) ?> imported / <?= moderation_e('$'.number_format(llama_research_pilot_workflow_reservation($context['source'] !== '')/1000000,2)) ?> with web. Temporary holds, not fixed charges.</p>
                <?php else: ?><p class="research-secondary">Paid research unavailable. Check budget, eligible questions and Research Scout settings.</p><?php endif; ?>
            </div>
            <div class="research-action">
                <h3>Visitor observations</h3>
                <p>Research a permitted public review page for missing Place and individual Site facts. Results always require review.</p>
                <?php if ($canVisitor && $nonce !== ''): ?>
                    <form method="post" action="/research-place.php?id=<?= $placeId ?>">
                        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                        <input type="hidden" name="pilot_nonce" value="<?= moderation_e($nonce) ?>">
                        <label>Public source page <input type="url" name="visitor_url" required maxlength="2048" placeholder="https://..." value="<?= !empty($context['ridb_id']) ? moderation_e('https://www.recreation.gov/camping/campgrounds/'.$context['ridb_id']) : '' ?>"></label>
                        <label>Optional review text <textarea name="visitor_text" rows="5" maxlength="42000" placeholder="Paste permitted comment text without reviewer names if the public page cannot be read."></textarea></label>
                        <p class="research-secondary">Leaving text blank uses one bounded web research request. Supplied text uses one local extraction request. Full review-page coverage is not guaranteed. Never use internal APIs or circumvent access restrictions.</p>
                        <label><input type="checkbox" name="visitor_authorized" value="1" required> I have verified permission to use this source in the selected way and removed personal information from any supplied text.</label>
                        <button type="submit" name="research_mode" value="visitor" class="admin-button">Research visitor observations</button>
                        <p class="research-secondary">Budget hold: $0.27 supplied text / $1.20 web. Actual estimated usage is recorded as usual.</p>
                    </form>
                <?php else: ?><p class="research-secondary">Paid research unavailable.</p><?php endif; ?>
            </div>
            <div class="research-action">
                <h3>Free research</h3><p>Find structured facts without an AI request.</p>
                <?php if ($context['site_count'] > 0): ?><a class="admin-button is-muted" href="/research-individual-sites.php?id=<?= $placeId ?>">Scan individual Sites</a><?php endif; ?>
                <a class="admin-button is-muted" href="/research-rates.php?id=<?= $placeId ?>">Scan Rates &amp; Closures</a>
            </div>
        </div>
        <?php endif; ?>
    </div>
</section>
<?php if (is_array($result)): ?>
<section class="admin-panel research-workspace" id="research-results">
    <div class="admin-panel-body">
        <?php if ($researchNotice !== ''): ?><div class="admin-user-notice is-success" role="status"><?= moderation_e($researchNotice) ?></div><?php endif; ?>
        <?php if ($researchSaveError !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($researchSaveError) ?></div><?php endif; ?>
        <?php if ($saveWarning !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($saveWarning) ?></div><?php endif; ?>
        <?php if ($selectedRun !== null && $selectedRun['status'] === 'partial'): ?><p class="research-secondary">Partial results. Check saved usage before retrying an interrupted request.</p><?php endif; ?>
        <?php if (!empty($result['web_error'])): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($result['web_error']) ?></div><?php endif; ?>
        <?php if (!empty($result['campground_batch']) && $selectedRun !== null): ?>
            <p><a class="admin-button" href="/research-campground.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($selectedRun['run_id']) ?>">Open campground progress &amp; results</a></p>
        <?php endif; ?>
        <?php
            $researchResult = $result;
            $researchRun = $selectedRun;
            $researchReturnToPlace = true;
            require __DIR__ . '/partials/research-answer-results.php';
        ?>
        <?php if ($selectedRun !== null && empty($result['campground_batch']) && empty($result['site_target'])
            && $selectedRun['model_id'] !== 'ridb-structured'
            && ($context === null || !hash_equals($selectedRun['context_hash'],llama_research_run_hash($context)))): ?>
            <p class="research-secondary">Place data has changed since this research. Current answers and targets are rechecked when saving.</p>
        <?php endif; ?>
        <details class="research-disclosure"><summary>Run details &amp; unanswered questions</summary>
            <?php if ($selectedRun !== null): ?><p>Run <?= moderation_e($selectedRun['run_id']) ?> · <?= moderation_e($selectedRun['model_id']) ?> · <?= moderation_e($selectedRun['created_at']) ?></p><?php endif; ?>
            <p>Estimated cost: <?= moderation_e('$'.number_format((int)($result['estimated_microusd'] ?? 0)/1000000,6)) ?>;
            <?= (int)($result['input_tokens'] ?? 0) ?> input tokens; <?= (int)($result['output_tokens'] ?? 0) ?> output tokens; <?= (int)($result['web_calls'] ?? 0) ?> web calls.</p>
            <?php if (isset($result['local_count'])): ?><p>Imported: <?= (int)$result['local_count'] ?> findings. Web: <?= (int)$result['web_count'] ?> additional findings.</p><?php endif; ?>
            <?php $diagnosticLabels = [
                'accepted'=>'Found','web_review'=>'Web finding: verify source','unsupported'=>'Insufficient or ambiguous evidence',
                'omitted'=>'Not answered','invalid_format'=>'Invalid result','evidence_rejected'=>'Evidence did not match source',
                'choice_rejected'=>'Answer not in choices','canonical_rejected'=>'Failed question validation','conflicting'=>'Conflicting findings',
            ]; ?>
            <ul><?php foreach (($result['diagnostics']['questions'] ?? []) as $question): ?>
                <li><?= moderation_e(($question['scope'] === 'all_sites' ? 'All Sites: ' : ($question['scope'] === 'place' ? 'Place: ' : '')) . $question['label']) ?>: <?= moderation_e($diagnosticLabels[$question['status']] ?? 'Not available') ?></li>
            <?php endforeach; ?></ul>
        </details>
    </div>
</section>
<?php elseif ($selectedRun !== null): ?><section class="admin-panel research-workspace"><div class="admin-panel-body"><p>This run has no saved result. Check usage before starting another request.</p></div></section><?php endif; ?>

<section class="admin-panel research-workspace">
    <div class="admin-panel-body">
        <details class="research-disclosure"><summary>Saved research history (<?= count($history) ?>)</summary>
            <?php if (!$storageReady): ?><p>Saved research is unavailable.</p><?php elseif (!$history): ?><p>No saved runs yet.</p><?php endif; ?>
            <?php foreach ($history as $saved): ?>
                <p><a href="/research-place.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($saved['run_id']) ?>#research-results"><?= moderation_e($saved['created_at']) ?></a> ·
                <?= moderation_e(match ($saved['model_id']) { 'ridb-rates'=>'Rates & Closures evidence','gpt-6-luna-rates'=>'Rates & Closures AI','ridb-structured'=>'Free Site scan',default=>$saved['research_mode'] === 'web' ? 'Imported + web' : 'Imported only' }) ?> ·
                <?= moderation_e(match ($saved['status']) {'completed'=>'Completed','partial'=>'Partial','failed'=>'Failed','running'=>'In progress',default=>'Status unavailable'}) ?> · <?= (int)$saved['proposal_count'] ?> findings</p>
            <?php endforeach; ?><p>Opening a saved run does not use AI funds.</p>
        </details>
        <?php if ($context !== null): ?>
            <details class="research-disclosure"><summary>Source records &amp; eligible questions</summary>
                <p><?= moderation_e($context['cache_status']) ?></p>
                <?php if ($context['ridb_statuses']): ?>
                    <ul><?php foreach ($context['ridb_statuses'] as $sourceStatus): ?>
                        <li>RIDB #<?= moderation_e($sourceStatus['id']) ?>: <?= moderation_e($sourceStatus['status']) ?> <a href="/ridb-facility.php?id=<?= rawurlencode($sourceStatus['id']) ?>" target="_blank" rel="noopener noreferrer">Inspect</a></li>
                    <?php endforeach; ?></ul>
                    <form method="post" action="/research-place.php?id=<?= $placeId ?>">
                        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                        <input type="hidden" name="research_action" value="refresh_ridb">
                        <label for="refresh-ridb-id">Facility to refresh</label>
                        <select id="refresh-ridb-id" name="ridb_id"><?php foreach ($context['ridb_ids'] as $linkedId): ?><option value="<?= moderation_e($linkedId) ?>">RIDB #<?= moderation_e($linkedId) ?></option><?php endforeach; ?></select>
                        <button class="admin-button is-muted" type="submit">Refresh official RIDB data (free)</button>
                    </form>
                <?php endif; ?>
                <details><summary>Source passages (<?= count($context['sources']) ?>)</summary><?php foreach ($context['sources'] as $source): ?><h3><?= moderation_e($source['label']) ?></h3><p><?= nl2br(moderation_e($source['text'])) ?></p><?php endforeach; ?></details>
                <details><summary>Eligible questions</summary><ul><?php foreach ($context['fields'] as $field): ?><li><?= moderation_e(($field['scope'] === 'all_sites' ? 'All Sites: ' : 'Place: ').$field['label']) ?></li><?php endforeach; ?></ul></details>
            </details>
        <?php endif; ?>
        <details class="research-disclosure"><summary>Research settings &amp; cost details</summary>
            <?php if ($budget !== null): ?><p>Exact available application budget: <?= moderation_e('$'.number_format($budget['available']/1000000,6)) ?>. This is not the provider account balance.</p><?php endif; ?>
            <p>Paid research reserves a conservative maximum before requests. Unused holds are released when usage is returned; uncertain requests may retain their hold. Web research may use up to three tool calls plus token charges. Confirm official web evidence before saving.</p>
            <a href="/research-scout.php">Research Scout settings and usage ledger</a>
        </details>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
