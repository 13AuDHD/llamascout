<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-budget.php';

$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');

$configured = llama_research_openai_key(app_config()) !== null;
$result = null;
$error = '';
$notice = '';
$budget = null;
$db = db();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])) {
        $error = 'Your session expired. Reload and try again.';
    } elseif (($_POST['research_action'] ?? '') === 'save_settings') {
        try {
            if (!is_string($_POST['model_id'] ?? null) || !is_string($_POST['budget_usd'] ?? null)) {
                throw new InvalidArgumentException('Choose a model and budget.');
            }
            llama_research_budget_save($db, $_POST['model_id'], llama_research_budget_parse($_POST['budget_usd']));
            header('Location: /research-scout.php?saved=1', true, 303);
            exit;
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            $error = 'Research settings could not be saved. Verify the budget migration is installed.';
        }
    } elseif (($_POST['research_action'] ?? '') !== 'test_connection') {
        $error = 'Choose a valid Research Scout action.';
    } else {
        try {
            $result = llama_research_openai_test();
        } catch (Throwable $exception) {
            // Do not surface or log exception details: they could contain credentials.
            $error = 'Connection test could not complete. Check private configuration, PHP cURL and outbound HTTPS.';
        }
    }
}
try {
    $budget = llama_research_budget_snapshot($db);
} catch (Throwable $exception) {
    // Fail closed if the ledger or settings are unavailable.
}
if (($_GET['saved'] ?? '') === '1' && $budget !== null) $notice = 'Research settings saved.';
$money = static fn (int $micros): string => '
$adminPageEyebrow = 'Map Data';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Provider setup</p>
            <h2>OpenAI connection</h2>
        </div>
        <span><?= $configured ? 'Key configured' : 'Key missing' ?></span>
    </header>
    <div class="admin-panel-body">
        <p>Test the server connection and discover available models. The key stays in the private server configuration and is never displayed.</p>
        <p>This test only lists models. It does not run a model, search the web, transmit campground data, or consume generation tokens.</p>
        <?php if ($error !== ''): ?>
            <div class="admin-notice is-error" role="alert"><p><?= moderation_e($error) ?></p></div>
        <?php endif; ?>
        <?php if ($result !== null): ?>
            <div class="admin-notice <?= $result['ok'] ? 'is-success' : 'is-error' ?>" role="status">
                <p><?= moderation_e($result['message']) ?></p>
            </div>
        <?php endif; ?>
        <form method="post" action="/research-scout.php">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="research_action" value="test_connection">
            <button type="submit" class="admin-button" <?= $configured ? '' : 'disabled' ?>>Test connection</button>
        </form>
    </div>
</section>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Model discovery</p><h2>Research models</h2></div></header>
    <div class="admin-panel-body">
        <?php if ($result !== null && $result['ok']): ?>
            <p><?= (int) $result['count'] ?> model IDs returned by OpenAI. Listed availability does not confirm paid inference or billing.</p>
        <?php else: ?>
            <p>Run the connection test to check model availability.</p>
        <?php endif; ?>
        <table>
            <thead><tr><th>Model</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach (llama_research_openai_models() as $id => $label): ?>
                <tr>
                    <td><?= moderation_e($label) ?><br><code><?= moderation_e($id) ?></code></td>
                    <td><?= $result === null || !$result['ok'] ? 'Not tested' : (isset($result['models'][$id]) ? 'Listed' : 'Not listed') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Safety and spending</p><h2>Research disabled</h2></div></header>
    <div class="admin-panel-body">
        <p>No paid requests are implemented in this phase. This total pilot budget does not reset monthly. It accounts only for requests made through Research Scout, not other OpenAI applications.</p>
        <?php if ($notice !== ''): ?>
            <div class="admin-notice is-success" role="status"><p><?= moderation_e($notice) ?></p></div>
        <?php endif; ?>
        <?php if ($budget === null): ?>
            <div class="admin-notice is-error"><p>Budget ledger unavailable. Install the Research Scout budget migration before saving settings or enabling research.</p></div>
        <?php else: ?>
            <form method="post" action="/research-scout.php">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="research_action" value="save_settings">
                <p><label for="research-model">Default research model</label><br>
                    <select name="model_id" id="research-model">
                        <?php foreach (llama_research_openai_models() as $id => $label): ?>
                            <option value="<?= moderation_e($id) ?>" <?= $budget['model_id'] === $id ? 'selected' : '' ?>><?= moderation_e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <p><label for="research-budget">Total pilot budget (USD)</label><br>
                    <input type="number" name="budget_usd" id="research-budget" min="0" max="1000" step="0.01" required
                           value="<?= moderation_e(number_format($budget['budget_microusd'] / 1000000, 2, '.', '')) ?>">
                </p>
                <button type="submit" class="admin-button">Save settings</button>
            </form>
            <h3>Research Scout usage</h3>
            <table>
                <tbody>
                    <tr><th>Total budget</th><td><?= $money($budget['budget_microusd']) ?></td></tr>
                    <tr><th>Recorded usage cost</th><td><?= $money($budget['settled']) ?></td></tr>
                    <tr><th>Reserved / uncertain cost</th><td><?= $money($budget['held']) ?></td></tr>
                    <tr><th>Remaining application budget</th><td><?= $money($budget['available']) ?></td></tr>
                    <tr><th>Requests recorded</th><td><?= (int) $budget['requests'] ?></td></tr>
                    <tr><th>Uncertain requests</th><td><?= (int) $budget['uncertain'] ?></td></tr>
                    <tr><th>Input tokens</th><td><?= number_format($budget['input_tokens']) ?></td></tr>
                    <tr><th>Output tokens</th><td><?= number_format($budget['output_tokens']) ?></td></tr>
                </tbody>
            </table>
            <p>Uncertain requests retain their reserved cost until usage can be verified. Setting the budget to zero prevents new paid reservations.</p>
        <?php endif; ?>
        <p>Manage project spending limits and key permissions in the <a href="https://platform.openai.com/settings/organization/projects" target="_blank" rel="noopener noreferrer">OpenAI project settings</a>.</p>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
 . number_format($micros / 1000000, 6, '.', '');
$adminPageTitle = 'Research Scout';
$adminPageEyebrow = 'Map Data';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Provider setup</p>
            <h2>OpenAI connection</h2>
        </div>
        <span><?= $configured ? 'Key configured' : 'Key missing' ?></span>
    </header>
    <div class="admin-panel-body">
        <p>Test the server connection and discover available models. The key stays in the private server configuration and is never displayed.</p>
        <p>This test only lists models. It does not run a model, search the web, transmit campground data, or consume generation tokens.</p>
        <?php if ($error !== ''): ?>
            <div class="admin-notice is-error" role="alert"><p><?= moderation_e($error) ?></p></div>
        <?php endif; ?>
        <?php if ($result !== null): ?>
            <div class="admin-notice <?= $result['ok'] ? 'is-success' : 'is-error' ?>" role="status">
                <p><?= moderation_e($result['message']) ?></p>
            </div>
        <?php endif; ?>
        <form method="post" action="/research-scout.php">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="research_action" value="test_connection">
            <button type="submit" class="admin-button" <?= $configured ? '' : 'disabled' ?>>Test connection</button>
        </form>
    </div>
</section>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Model discovery</p><h2>Research models</h2></div></header>
    <div class="admin-panel-body">
        <?php if ($result !== null && $result['ok']): ?>
            <p><?= (int) $result['count'] ?> model IDs returned by OpenAI. Listed availability does not confirm paid inference or billing.</p>
        <?php else: ?>
            <p>Run the connection test to check model availability.</p>
        <?php endif; ?>
        <table>
            <thead><tr><th>Model</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach (llama_research_openai_models() as $id => $label): ?>
                <tr>
                    <td><?= moderation_e($label) ?><br><code><?= moderation_e($id) ?></code></td>
                    <td><?= $result === null || !$result['ok'] ? 'Not tested' : (isset($result['models'][$id]) ? 'Listed' : 'Not listed') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Safety and spending</p><h2>Research disabled</h2></div></header>
    <div class="admin-panel-body">
        <p>No paid requests are implemented in this phase. Research jobs, model selection, usage accounting and application spending controls will be added before generation is enabled.</p>
        <p>Manage project spending limits and key permissions in the <a href="https://platform.openai.com/settings/organization/projects" target="_blank" rel="noopener noreferrer">OpenAI project settings</a>.</p>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
