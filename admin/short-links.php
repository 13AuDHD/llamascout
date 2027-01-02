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
$searchKind = ($_GET['kind'] ?? '') === 'resource' ? 'resource' : 'place';
$searchQuery = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$searchResults = [];
$page = max(1, min(1000000, (int) ($_GET['page'] ?? 1)));
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!moderation_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
            throw new InvalidArgumentException('Your session token expired. Reload and try again.');
        }
        $created = llama_short_link_create($db, (string) ($_POST['destination'] ?? ''), (int) $adminUser['id']);
        $notice = 'Short link ready. Copy it and use it anywhere.';
    }
    if ($searchQuery !== '') $searchResults = llama_short_link_search($db, $searchQuery, $searchKind);
    $offset = ($page - 1) * 50;
    $links = $db->query("SELECT l.*, CASE WHEN l.target_kind = 'place' THEN p.name
        WHEN l.target_kind = 'resource' THEN r.name ELSE l.target_path END AS destination_name
        FROM short_links l LEFT JOIN places p ON l.target_kind = 'place' AND l.entity_id = p.id
        LEFT JOIN resources r ON l.target_kind = 'resource' AND l.entity_id = r.id
        ORDER BY l.created_at DESC, l.code DESC LIMIT 51 OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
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
    <form method="get" class="admin-form short-link-search">
        <label for="short-kind"><span>Find</span>
        <select id="short-kind" name="kind">
            <option value="place" <?= $searchKind === 'place' ? 'selected' : '' ?>>Places</option>
            <option value="resource" <?= $searchKind === 'resource' ? 'selected' : '' ?>>Resources</option>
        </select></label>
        <label for="short-search"><span>Search by name or number</span>
        <input id="short-search" type="search" name="q" required maxlength="100"
               placeholder="<?= $searchKind === 'resource' ? 'e.g. Dump Station or 123' : 'e.g. Airport Park or 124' ?>"
               value="<?= moderation_e($searchQuery) ?>"></label>
        <div><button type="submit" class="admin-button">Search</button></div>
    </form>
    <?php if ($searchQuery !== ''): ?>
        <div class="short-link-results">
            <?php if (!$searchResults): ?><p>No matching active <?= $searchKind === 'place' ? 'Places' : 'Resources' ?>.</p><?php endif; ?>
            <?php foreach ($searchResults as $result): ?>
                <div class="short-link-row short-link-result">
                    <div><strong><?= moderation_e($result['name']) ?></strong><br>
                        <?= $searchKind === 'resource' ? 'Resource' : 'Place' ?> #<?= (int) $result['id'] ?>
                        <?php if ($result['city'] || $result['region']): ?> · <?= moderation_e(implode(', ', array_filter([$result['city'], $result['region']]))) ?><?php endif; ?>
                        <?php if (!empty($result['member_only'])): ?> · <strong>Access required</strong><?php endif; ?>
                    </div>
                    <?php if ($result['code']): ?>
                        <div class="short-link-copy">
                            <input type="text" readonly id="result-<?= moderation_e($result['code']) ?>"
                                   value="<?= moderation_e(llama_short_link_url($result['code'])) ?>" onclick="this.select()">
                            <button type="button" data-copy-link="result-<?= moderation_e($result['code']) ?>" class="admin-button is-secondary">Copy</button>
                        </div>
                    <?php else: ?>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                            <input type="hidden" name="destination" value="<?= moderation_e('/' . $searchKind . '.php?slug=' . rawurlencode($result['slug'])) ?>">
                            <button type="submit" class="admin-button">Create short link</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <details class="short-link-paste">
        <summary>Paste a public URL instead</summary>
    <form method="post" class="admin-form short-link-paste-form">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <label for="destination"><span>Llama Scout page URL</span>
        <input id="destination" type="text" name="destination" required maxlength="1024" placeholder="https://llamascout.com/place.php?slug=airport-park"></label>
        <div><button type="submit" class="admin-button">Create or find link</button></div>
    </form>
    </details>
    <?php if ($created): ?>
        <div class="short-link-results short-link-created">
            <label for="new-link">Your short link</label>
            <input id="new-link" type="text" readonly value="<?= moderation_e(llama_short_link_url($created['code'])) ?>" onclick="this.select()">
            <div><button type="button" data-copy-link="new-link" class="admin-button is-secondary">Copy</button></div>
        </div>
    <?php endif; ?>
</section>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Permanent aliases</p><h2>Saved Short Links</h2></div></header>
    <div class="short-link-saved">
        <?php if (!$links): ?><p>No short links on this page.</p><?php endif; ?>
        <?php foreach (array_slice($links, 0, 50) as $link): ?>
            <?php $inputId = 'short-' . (string) $link['code']; ?>
            <div class="short-link-row short-link-saved-row">
                <div class="short-link-copy"><input type="text" readonly aria-label="Saved short link" id="<?= moderation_e($inputId) ?>" value="<?= moderation_e(llama_short_link_url($link['code'])) ?>" onclick="this.select()">
                <button type="button" data-copy-link="<?= moderation_e($inputId) ?>" class="admin-button is-secondary">Copy</button></div>
                <span><?= moderation_e($link['destination_name'] ?: ucfirst($link['target_kind']) . ' #' . $link['entity_id']) ?></span>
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
