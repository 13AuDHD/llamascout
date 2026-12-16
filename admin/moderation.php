<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/admin-users.php';
require_once dirname(__DIR__) . '/app/admin-moderation.php';
require_once __DIR__ . '/_dashboard.php';
require_once dirname(__DIR__) . '/app/resource-submissions.php';

$adminUser = moderation_require_admin();
$db = db();

$queueStats =
    admin_moderation_stats($db);

$newResources = llama_resource_submission_queue($db, false, 40);
$resourceUpdates = llama_resource_submission_queue($db, true, 40);
$newSites = $queueStats['new_sites'] > 0 ? admin_moderation_new_sites($db) : [];
$newSubmissions = array_slice(
    llama_resource_merge_queue(array_merge(admin_moderation_new_places($db), $newSites), $newResources),
    0,
    40
);
$updates = array_slice(llama_resource_merge_queue(admin_moderation_updates($db), $resourceUpdates), 0, 40);
if ($newSubmissions) {
    $queueStats['oldest_submission'] = $newSubmissions[0]['submitted_at'];
}
if ($updates) {
    $queueStats['oldest_update'] = $updates[0]['submitted_at'];
}

$reports =
    admin_moderation_reports($db);

$stats =
    admin_dashboard_stats($db);
$queueStats['new_places'] = $stats['new_places'];
$queueStats['updates'] = $stats['updates'];

$adminNavCounts = [
    'new_places' => $stats['new_places'],
    'updates' => $stats['updates'],
    'reports' => $stats['reports'],
    'orders' => $stats['orders'],
    'scout_reviews' => $stats['scout_reviews'],
];

$adminPageTitle = 'Moderation';
$adminPageEyebrow = 'Places';
$adminActiveNav = 'moderation';

require __DIR__ . '/_header.php';
?>

<section class="admin-moderation-overview-grid">

<?php if ($queueStats['legacy_areas'] > 0): ?>
<a href="/area-submissions.php">
    <span>Legacy Area Submissions</span>
    <strong><?= number_format($queueStats['legacy_areas']) ?></strong>
    <small>Oldest: <?= moderation_e(admin_moderation_age_label($queueStats['oldest_legacy_area'])) ?></small>
</a>
<?php endif; ?>

<a href="/submissions.php">
    <span>New Submissions</span>
    <strong>
        <?= number_format(
            $queueStats['new_places']
        ) ?>
    </strong>
    <small>
        Oldest:
        <?= moderation_e(
            admin_moderation_age_label(
                $queueStats['oldest_submission']
            )
        ) ?>
    </small>
</a>

<a href="/updates.php">
    <span>Updates</span>
    <strong>
        <?= number_format(
            $queueStats['updates']
        ) ?>
    </strong>
    <small>
        Oldest:
        <?= moderation_e(
            admin_moderation_age_label(
                $queueStats['oldest_update']
            )
        ) ?>
    </small>
</a>

<a href="/reports.php">
    <span>Reports</span>
    <strong>
        <?= number_format(
            $queueStats['reports']
        ) ?>
    </strong>
    <small>
        Oldest:
        <?= moderation_e(
            admin_moderation_age_label(
                $queueStats['oldest_report']
            )
        ) ?>
    </small>
</a>

</section>


<div class="admin-moderation-console-grid">

<section class="admin-panel">

<header class="admin-panel-header">
    <div>
        <p>Queue</p>
        <h2>New Submissions</h2>
    </div>

    <a class="admin-button is-muted" href="/submissions.php">
        Full queue
    </a>
</header>

<?php if (!$newSubmissions): ?>

<div class="admin-empty-state">
    <i aria-hidden="true"><?= llama_icon('circle-check') ?></i>
    <p>No new Place, Site or Resource submissions waiting.</p>
</div>

<?php else: ?>

<div class="admin-moderation-console-list">

<?php foreach ($newSubmissions as $item): ?>

<article>

<span class="admin-user-table-avatar">
    <img
        src="<?= moderation_e(
            admin_user_avatar_src(
                (string) (
                    $item['profile_image_src']
                    ?? ''
                ),
                $siteUrl
            )
        ) ?>"
        alt=""
        loading="lazy"
    >
</span>

<div>
    <strong>
        <?= moderation_e(
            (string) $item['place_name']
        ) ?>
    </strong>

    <span>
        <?= moderation_e(
            (string) $item['contributor_name']
        ) ?>
        ·
        <?= moderation_e(
            ucwords(
                str_replace(
                    ['-', '_'],
                    ' ',
                    (string) $item['status']
                )
            )
        ) ?>
    </span>

    <small>
        Waiting
        <?= moderation_e(
            admin_moderation_age_label(
                (string) $item['submitted_at']
            )
        ) ?>
        ·
        <?= !empty($item['is_site']) ? 'New Site' : (!empty($item['is_resource']) ? 'New Resource' : 'New Place · ' . moderation_e($item['role_at_submission'] ?: 'member')) ?>
    </small>
</div>

<a
    class="admin-button"
    href="<?= !empty($item['is_site']) ? '/submissions.php?tab=sites#site-submission-' : (!empty($item['is_resource']) ? '/resources.php?submission=' : '/moderate-submission.php?id=') ?><?= (int) $item['id'] ?>"
>
    Review
</a>

</article>

<?php endforeach; ?>

</div>

<?php endif; ?>

</section>


<section class="admin-panel">

<header class="admin-panel-header">
    <div>
        <p>Queue</p>
        <h2>Updates</h2>
    </div>

    <a class="admin-button is-muted" href="/updates.php">
        Full queue
    </a>
</header>

<?php if (!$updates): ?>

<div class="admin-empty-state">
    <i aria-hidden="true"><?= llama_icon('circle-check') ?></i>
    <p>No Place, Site or Resource updates waiting.</p>
</div>

<?php else: ?>

<div class="admin-moderation-console-list">

<?php foreach ($updates as $item): ?>
<?php
$details = moderation_update_queue_details($item);
?>

<article>

<span class="admin-user-table-avatar">
    <img
        src="<?= moderation_e(
            admin_user_avatar_src(
                (string) (
                    $item['profile_image_src']
                    ?? ''
                ),
                $siteUrl
            )
        ) ?>"
        alt=""
        loading="lazy"
    >
</span>

<div>
    <strong>
        <?= moderation_e(
            $details['target_label'] ?: (string) $item['place_name']
        ) ?>
    </strong>
    <?php if ($details['target_label'] !== ''): ?>
        <small>Parent Place: <?= moderation_e($item['place_name']) ?></small>
    <?php endif; ?>

    <span>
        <?= moderation_e(
            (string) $item['contributor_name']
        ) ?>
        ·
        <?= moderation_e($details['type']) ?>
        <?php if ($details['change_count'] !== null): ?>
            · <?= number_format($details['change_count']) ?> changed field<?= $details['change_count'] === 1 ? '' : 's' ?>
        <?php endif; ?>
    </span>

    <small>
        Waiting
        <?= moderation_e(
            admin_moderation_age_label(
                (string) $item['submitted_at']
            )
        ) ?>
        ·
        <?= moderation_e(
            ucwords(
                str_replace(
                    ['-', '_'],
                    ' ',
                    (string) ($item['update_type'] ?? $item['status'])
                )
            )
        ) ?>
    </small>
</div>

<a
    class="admin-button"
    href="<?= !empty($item['is_resource']) ? '/resources.php?submission=' : '/moderate-update.php?id=' ?><?= (int) $item['id'] ?>"
>
    Review
</a>

</article>

<?php endforeach; ?>

</div>

<?php endif; ?>

</section>


<section class="admin-panel admin-moderation-reports-panel">

<header class="admin-panel-header">
    <div>
        <p>Queue</p>
        <h2>Problem Reports</h2>
    </div>

    <a class="admin-button is-muted" href="/reports.php">
        Full queue
    </a>
</header>

<?php if (!$reports): ?>

<div class="admin-empty-state">
    <i aria-hidden="true"><?= llama_icon('circle-check') ?></i>
    <p>No open problem reports.</p>
</div>

<?php else: ?>

<div class="admin-moderation-console-list">

<?php foreach ($reports as $item): ?>

<article>

<span class="admin-user-table-avatar">
    <img
        src="<?= moderation_e(
            admin_user_avatar_src(
                (string) (
                    $item['profile_image_src']
                    ?? ''
                ),
                $siteUrl
            )
        ) ?>"
        alt=""
        loading="lazy"
    >
</span>

<div>
    <strong>
        <?= moderation_e(
            (string) $item['place_name']
        ) ?>
    </strong>

    <span>
        <?= moderation_e(
            ucwords(
                str_replace(
                    ['-', '_'],
                    ' ',
                    (string) $item['problem_type']
                )
            )
        ) ?>
        ·
        <?= moderation_e(
            (string) $item['contributor_name']
        ) ?>
    </span>

    <small>
        Waiting
        <?= moderation_e(
            admin_moderation_age_label(
                (string) $item['created_at']
            )
        ) ?>
        ·
        <?= number_format(
            (int) $item['image_count']
        ) ?>
        photo<?= (int) $item['image_count'] === 1 ? '' : 's' ?>
    </small>
</div>

<a
    class="admin-button"
    href="/moderate-report.php?id=<?= (int) $item['id'] ?>"
>
    Review
</a>

</article>

<?php endforeach; ?>

</div>

<?php endif; ?>

</section>

</div>

<?php require __DIR__ . '/_footer.php'; ?>
