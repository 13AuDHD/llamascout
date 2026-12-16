<?php
// Both moderation queues share this one tab layout.
if (!isset($adminUser, $tabs, $tab, $counts, $queuePath, $queueLabel)) {
    http_response_code(404);
    exit;
}
?>
<nav class="admin-submission-tabs" aria-label="<?= moderation_e($queueLabel) ?>">
    <?php foreach ($tabs as $key => $label): ?>
        <a href="<?= moderation_e($queuePath . '?tab=' . $key) ?>"
            data-submission-tab="<?= $key ?>"
            <?= $tab === $key ? 'aria-current="page"' : '' ?>>
            <span><?= $label ?></span>
            <strong><?= number_format($counts[$key]) ?></strong>
        </a>
    <?php endforeach; ?>
</nav>
