<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-site-ai.php';

$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');
$db = db();
$placeId = filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$siteId = filter_var($_GET['site'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$context = null;
$budget = null;
$error = '';
$canRun = false;
$nonce = '';
$web = ($_GET['web'] ?? '') === '1';
$reservation = llama_research_pilot_reservation();
try {
    $context = llama_research_site_ai_context($db,ridb_db(),$placeId,$siteId);
    // Fail closed before making a paid request if saved research is unavailable.
    llama_research_run_history($db,$placeId);
    $budget = llama_research_budget_snapshot($db);
    if ($web) $reservation = llama_research_pilot_workflow_reservation($context['source'] !== '');
    $canRun = $context['fields'] && ($web || $context['source'] !== '')
        && $budget['model_id'] === 'gpt-6-luna'
        && $budget['available'] >= $reservation
        && llama_research_openai_key(app_config()) !== null
        && function_exists('curl_init') && session_status() === PHP_SESSION_ACTIVE;
} catch (InvalidArgumentException $e) {
    $error = $e->getMessage();
} catch (Throwable $e) {
    $error = 'Site evidence, saved research or budget is unavailable.';
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $pending = $_SESSION['research_site_ai_nonce'] ?? null;
    $submitted = $_POST['nonce'] ?? null;
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])
        || !is_string($submitted) || !is_array($pending) || !is_string($pending['token'] ?? null)
        || !hash_equals($pending['token'],$submitted) || ($pending['actor'] ?? 0) !== (int)$adminUser['id']
        || ($pending['place'] ?? 0) !== $placeId || ($pending['site'] ?? 0) !== $siteId
        || ($pending['web'] ?? false) !== $web || ($pending['expires'] ?? 0) < time()) {
        $error = 'This research form expired or was already submitted. Review the current evidence.';
    } else {
        unset($_SESSION['research_site_ai_nonce']);
        if (!$canRun || ($_POST['confirm_run'] ?? '') !== '1'
            || !hash_equals($pending['hash'],llama_research_run_hash($context))) {
            $error = 'Research evidence, eligible answers or budget changed. Reload and confirm the preview.';
        } else {
            try {
                $id = llama_research_site_ai_run($db,$placeId,(int)$adminUser['id'],$context,null,$web);
                header('Location: /research-place.php?id='.$placeId.'&run='.$id,true,303);
                exit;
            } catch (Throwable $e) {
                $error = 'Research or saving did not complete. Check saved research and the usage ledger before retrying.';
            }
        }
    }
    $canRun = false;
} elseif ($canRun) {
    $nonce = bin2hex(random_bytes(32));
    $_SESSION['research_site_ai_nonce'] = ['token'=>$nonce,'actor'=>(int)$adminUser['id'],'place'=>$placeId,
        'site'=>$siteId,'web'=>$web,'hash'=>llama_research_run_hash($context),'expires'=>time()+900];
}
$adminPageTitle = 'Research Site with AI';
$adminPageEyebrow = 'Research Scout';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p><?= $web ? 'Official Site page research' : 'Optional cached-text AI research' ?></p><h2><?= moderation_e((string)($context['individual_site']['site_label'] ?? 'Choose a Site')) ?></h2></div>
        <a class="admin-button is-muted" href="/research-individual-sites.php?id=<?= $placeId ?>&amp;site=<?= $siteId ?>&amp;scan=1">Back to free scan</a>
    </header>
    <div class="admin-panel-body">
        <?php if ($error !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <p>Use the free structured RIDB scan first. Research remaining cached facts and optionally the exact official consumer Site page. No visitor-review ingestion, questionnaire writes or automatic retries.</p>
        <p><a class="admin-button is-muted" href="/research-site-ai.php?id=<?= $placeId ?>&amp;site=<?= $siteId ?><?= $web ? '' : '&amp;web=1' ?>"><?= $web ? 'Use cached facts only' : 'Research missing facts on official Site page' ?></a></p>
        <?php if ($context !== null): ?>
            <p><?= moderation_e($context['name']) ?> · RIDB facility #<?= moderation_e($context['individual_site']['ridb_facility_id']) ?> / Site #<?= moderation_e($context['individual_site']['ridb_site_id']) ?></p>
            <?php $officialPage = llama_research_site_consumer_url((string)$context['individual_site']['ridb_site_id']); ?>
            <?php if ($officialPage): ?><p><a href="<?= moderation_e($officialPage) ?>" target="_blank" rel="noopener noreferrer">Open this exact Site on Recreation.gov</a></p><?php endif; ?>
            <p><?= (int)$context['structured_count'] ?> directly extractable attribute facts excluded from AI candidates; <?= count($context['fields']) ?> remaining eligible unanswered questions.</p>
            <?php if ($context['truncated']): ?><p>Oversized passages omitted to keep the request bounded.</p><?php endif; ?>
            <details><summary>Public source passages (<?= count($context['sources']) ?>)</summary>
                <?php foreach ($context['sources'] as $source): ?>
                    <h4><?= moderation_e($source['label']) ?></h4><p><?= nl2br(moderation_e($source['text'])) ?></p>
                <?php endforeach; ?>
            </details>
            <details><summary>Eligible questions</summary><ul>
                <?php foreach ($context['fields'] as $field): ?><li><?= moderation_e($field['label']) ?></li><?php endforeach; ?>
            </ul></details>
            <?php if ($budget !== null): ?>
                <p>Remaining Research Scout budget: $<?= number_format($budget['available']/1000000,4) ?>. Temporary maximum reservation for this request: $<?= number_format($reservation/1000000,2) ?>. Recorded usage is settled after the response.</p>
            <?php endif; ?>
            <?php if (!$context['fields'] || (!$web && $context['source'] === '')): ?>
                <p>No eligible questions with additional cached material. No paid request is available.</p>
            <?php elseif ($canRun && $nonce !== ''): ?>
                <form method="post" action="/research-site-ai.php?id=<?= $placeId ?>&amp;site=<?= $siteId ?><?= $web ? '&amp;web=1' : '' ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="nonce" value="<?= moderation_e($nonce) ?>">
                    <p><label><input type="checkbox" name="confirm_run" value="1" required> <?= $web ? 'Research cached evidence first, then only remaining questions using the official Site page, within the displayed budget reservation.' : 'Run one paid request using these cached passages and save the proposals for review.' ?></label></p>
                    <button class="admin-button" type="submit"><?= $web ? 'Research official Site page' : 'Research this Site with AI' ?></button>
                </form>
            <?php else: ?><p>Paid research is not currently available. Check budget, configuration, storage or reload the preview.</p><?php endif; ?>
        <?php endif; ?>
        <p><a href="/research-scout.php">Research Scout settings and usage</a></p>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
