<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/short-links.php';

$adminUser = moderation_require_admin();
$db = db();
$adminPageTitle = 'Short Links';
$adminPageEyebrow = 'Communications';
$adminActiveNav = 'short-links';
$notice = '';
$error = '';
$created = null;
$links = [];
$page = max(1, min(1000000, (int) ($_GET['page'] ?? 1)));
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!moderation_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
            throw new InvalidArgumentException('Your session token expired. Reload and try again.');
        }
        $created = llama_short_link_create($db, (string) ($_POST['destination'] ?? ''), (int) $adminUser['id']);
        $notice = 'Short link ready. Copy it and use it anywhere.';
    }
    $offset = ($page - 1) * 50;
    $links = $db->query("SELECT * FROM short_links ORDER BY created_at DESC, code DESC LIMIT 51 OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
} catch (InvalidArgumentException $exception) {
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    $ref = llama_log_caught_exception($exception, 'admin.short_links');
    $error = llama_error_message_with_reference('Short Links unavailable. Confirm the database migration has been applied.', $ref);
}
require __DIR__ . '/_header.php';
?>
<?php if ($notice): ?><div class="admin-user-notice is-success"><?= moderation_e($notice) ?></div><?php endif; ?>
<?php if ($error): ?><div class="admin-user-notice is-error"><?= moderation_e($error) ?></div><?php endif; ?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Social media and sharing</p><h2>Create Short Link</h2></div></header>
    <form method="post" style="padding:1rem;display:grid;gap:.75rem">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <label for="destination">Public Llama Scout URL</label>
        <input id="destination" type="text" name="destination" required maxlength="1024" placeholder="https://llamascout.com/place.php?slug=airport-park">
        <div><button type="submit" class="admin-button">Create or find link</button></div>
    </form>
    <?php if ($created): ?>
        <div style="padding:1rem;display:grid;gap:.75rem">
            <label for="new-link">Your short link</label>
            <input id="new-link" type="text" readonly value="<?= moderation_e(llama_short_link_url($created['code'])) ?>" onclick="this.select()">
            <div><button type="button" data-copy-link="new-link" class="admin-button is-secondary">Copy</button></div>
        </div>
    <?php endif; ?>
</section>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Permanent aliases</p><h2>Saved Short Links</h2></div></header>
    <div style="overflow:auto;padding:1rem">
        <?php if (!$links): ?><p>No short links on this page.</p><?php endif; ?>
        <?php foreach (array_slice($links, 0, 50) as $link): ?>
            <?php $inputId = 'short-' . (string) $link['code']; ?>
            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:.5rem;padding:.75rem 0;border-bottom:1px solid currentColor">
                <input type="text" readonly id="<?= moderation_e($inputId) ?>" value="<?= moderation_e(llama_short_link_url($link['code'])) ?>" onclick="this.select()">
                <button type="button" data-copy-link="<?= moderation_e($inputId) ?>" class="admin-button is-secondary">Copy</button>
                <span><?= moderation_e($link['target_kind'] === 'page' ? $link['target_path'] : ucfirst($link['target_kind']) . ' #' . $link['entity_id']) ?></span>
            </div>
        <?php endforeach; ?>
        <p>
            <?php if ($page > 1): ?><a href="?page=<?= $page - 1 ?>">Previous</a><?php endif; ?>
            <?php if (count($links) > 50): ?><a href="?page=<?= $page + 1 ?>">Next</a><?php endif; ?>
        </p>
    </div>
</section>
<script>
document.querySelectorAll('[data-copy-link]').forEach((button) => {
    button.addEventListener('click', async () => {
        const input = document.getElementById(button.dataset.copyLink);
        input.select();
        try {
            await navigator.clipboard.writeText(input.value);
            button.textContent = 'Copied';
        } catch (_) {
            button.textContent = 'Selected — copy';
        }
    });
});
</script>
<?php require __DIR__ . '/_footer.php'; ?>
