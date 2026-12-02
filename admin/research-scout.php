<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-openai.php';

$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');

$configured = llama_research_openai_key(app_config()) !== null;
$result = null;
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])) {
        $error = 'Your session expired. Reload and try again.';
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
