<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-pilot.php';
$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');
$db = db();
$placeId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
$context = null;
$budget = null;
$error = '';
$result = null;
$canRun = false;
try {
    $context = llama_research_pilot_context($db,$placeId);
    $budget = llama_research_budget_snapshot($db);
    $canRun = $budget['model_id'] === 'gpt-6-luna'
        && $budget['available'] >= llama_research_pilot_reservation()
        && llama_research_openai_key(app_config()) !== null
        && function_exists('curl_init') && $context['source'] !== '' && $context['fields']
        && session_status() === PHP_SESSION_ACTIVE;
} catch (Throwable $e) {
    $error = 'Place or research budget unavailable. Check the Place and the budget migration.';
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $nonce = $_POST['pilot_nonce'] ?? null;
    $pending = $_SESSION['research_pilot_nonce'] ?? null;
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])
        || !is_string($nonce) || !is_array($pending) || !is_string($pending['token'] ?? null)
        || !hash_equals($pending['token'],$nonce) || $pending['place'] !== $placeId
        || ($pending['actor'] ?? 0) !== (int)$adminUser['id']) {
        $error = 'The research form expired or was already submitted. Review the preview before running again.';
    } else {
        unset($_SESSION['research_pilot_nonce']);
        if (!$canRun || ($pending['hash'] ?? '') !== hash('sha256',serialize($context))) {
            $error = 'The Place, eligible questions or budget changed. Review the current preview.';
        } else {
            try {
                $result = llama_research_pilot_run($db,$context);
            } catch (Throwable $e) {
                $error = $e instanceof RuntimeException ? $e->getMessage() : 'Research could not be completed.';
            }
            // Do not rerun automatically or retain a result as a published fact.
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
        'hash'=>hash('sha256',serialize($context))];
}
$adminPageTitle = 'Research Place';
$adminPageEyebrow = 'Research Scout';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div>
        <p>Existing description extraction pilot</p>
        <h2><?= moderation_e($context['name'] ?? 'Choose a Place') ?></h2>
    </div>
    <?php if ($placeId > 0): ?><a class="admin-button is-muted" href="/place.php?id=<?= $placeId ?>">Back to Place</a><?php endif; ?>
    </header>
    <div class="admin-panel-body">
        <?php if ($error !== ''): ?><div class="admin-notice is-error" role="alert"><p><?= moderation_e($error) ?></p></div><?php endif; ?>
        <p>This pilot sends only the Place name, existing description and applicable unanswered factual questions to OpenAI. No external web search, Site or Resource edits, or publishing.</p>
        <?php if ($context !== null): ?>
            <p><?= count($context['fields']) ?> eligible questions. Model: GPT-6 Luna. Maximum reserved per request: $0.27; unused reservation is released when usage is returned.</p>
            <details><summary>Source description</summary><p><?= nl2br(moderation_e($context['source'])) ?></p></details>
            <details><summary>Eligible questions</summary><ul>
                <?php foreach ($context['fields'] as $field): ?><li><?= moderation_e($field['label']) ?></li><?php endforeach; ?>
            </ul></details>
            <?php if ($budget !== null): ?>
                <p>Remaining application budget: <?= moderation_e('$' . number_format($budget['available']/1000000,6)) ?></p>
            <?php endif; ?>
            <?php if ($nonce !== ''): ?>
                <form method="post" action="/research-place.php?id=<?= $placeId ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="pilot_nonce" value="<?= moderation_e($nonce) ?>">
                    <button type="submit" class="admin-button">Run paid extraction</button>
                </form>
            <?php elseif ($result === null): ?>
                <p>To run the pilot, open this Place again with a description, eligible questions, the Luna model selected and at least $0.27 available.</p>
            <?php endif; ?>
        <?php endif; ?>
        <p><a href="/research-scout.php">Research Scout settings and usage</a></p>
    </div>
</section>
<?php if ($result !== null): ?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Preview only</p><h2><?= count($result['proposals']) ?> proposed answers</h2></div></header>
    <div class="admin-panel-body">
        <p>Estimated upper-rate usage cost: <?= moderation_e('$' . number_format($result['estimated_microusd']/1000000,6)) ?>;
            <?= (int)$result['input_tokens'] ?> input and <?= (int)$result['output_tokens'] ?> output tokens.</p>
        <p>Check that the evidence supports the answer and applies to the entire Place. An exact excerpt is not proof that the interpretation is correct. Nothing is saved to the questionnaire. This preview is not retained after leaving the page.</p>
        <?php foreach ($result['proposals'] as $item): ?>
            <div class="admin-panel">
                <p><strong><?= moderation_e($item['label']) ?>:</strong> <?= moderation_e($item['answer_label']) ?></p>
                <p><?= moderation_e($item['evidence']) ?></p>
            </div>
        <?php endforeach; ?>
        <?php if (!$result['proposals']): ?><p>No supported answers passed validation.</p><?php endif; ?>
    </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/_footer.php'; ?>
