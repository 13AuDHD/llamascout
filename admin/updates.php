<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/_dashboard.php';
require_once dirname(__DIR__) . '/app/resource-submissions.php';

$adminUser = moderation_require_admin();
$db = db();

$tabs = ['places' => 'Places', 'sites' => 'Sites', 'resources' => 'Resources'];
$tab = $_GET['tab'] ?? (isset($_GET['resource_review']) ? 'resources' : 'places');
$tab = is_string($tab) && isset($tabs[$tab]) ? $tab : 'places';
$items = $tab === 'resources'
    ? llama_resource_submission_queue($db, true)
    : moderation_update_queue($db, $tab);

$stats = admin_dashboard_stats($db);
$counts = $stats['update_counts'];

$adminNavCounts = [
    'new_places' => $stats['new_places'],
    'updates' => $stats['updates'],
    'reports' => $stats['reports'],
    'orders' => $stats['orders'],
    'scout_reviews' => $stats['scout_reviews'],
];

$adminPageTitle = 'Updates';
$adminPageEyebrow = 'Moderation';
$adminActiveNav = 'updates';

require __DIR__ . '/_header.php';

?>

<?php
$queuePath = '/updates.php';
$queueLabel = 'Update queues';
require __DIR__ . '/_moderation-queue-tabs.php';
?>

<?php
$resourceReviewNotice = $tab === 'resources' ? match ($_GET['resource_review'] ?? '') {
    'approved' => 'Resource contribution approved.',
    'rejected' => 'Resource contribution rejected.',
    'needs-changes' => 'Changes requested from the contributor.',
    default => '',
} : '';
$updateReviewNotice = $tab !== 'resources' ? (isset($_GET['approved']) ? 'Update approved.'
    : (isset($_GET['deleted']) ? 'Update deleted.' : (isset($_GET['updated']) ? 'Update review saved.' : ''))) : '';
?>
<?php if ($updateReviewNotice !== ''): ?>
    <div class="admin-user-notice is-success" role="status"><?= moderation_e($updateReviewNotice) ?></div>
<?php endif; ?>
<?php if ($resourceReviewNotice !== ''): ?>
    <div class="admin-user-notice is-success" role="status"><?= moderation_e($resourceReviewNotice) ?></div>
<?php endif; ?>

<section class="admin-panel">

    <?php if (!$items): ?>

        <div class="admin-empty-state">
            <i aria-hidden="true"><?= llama_icon('circle-check') ?></i>
            <h2>Queue clear.</h2>
            <p>There are no <?= moderation_e(rtrim($tabs[$tab], 's')) ?> updates waiting for review.</p>
        </div>

    <?php else: ?>

        <div class="admin-queue-list">
            <?php foreach ($items as $item): ?>
                <?php $isResource = !empty($item['is_resource']); ?>
                <?php $details = moderation_update_queue_details($item); ?>

                <article class="admin-queue-card">
                    <div>
                        <span class="admin-queue-type"><?= moderation_e($details['type']) ?></span>
                        <h2><?= moderation_e($details['target_label'] ?: $item['place_name']) ?></h2>
                        <?php if ($details['target_label'] !== ''): ?>
                            <p>Parent Place: <?= moderation_e($item['place_name']) ?></p>
                        <?php endif; ?>
                        <p>
                            <?= moderation_e($item['display_name'] ?: ($item['username'] ?: 'Former Llama Scout Member')) ?>
                            <?php if (!$isResource): ?>· <?= $details['change_count'] ?> changed field<?= $details['change_count'] === 1 ? '' : 's' ?><?php endif; ?>
                            · submitted <?= moderation_e(
                                llama_format_viewer_datetime(
                                    (string) $item['submitted_at']
                                )
                            ) ?>
                        </p>
                    </div>

                    <div class="admin-queue-actions">
                        <span class="admin-status-pill">
                            <?= moderation_e(
                                moderation_status_label(
                                    (string) $item['status']
                                )
                            ) ?>
                        </span>

                        <a
                            class="admin-button"
                            href="<?= $isResource ? '/resources.php?submission=' : '/moderate-update.php?id=' ?><?= (int) $item['id'] ?>"
                        >
                            Review
                        </a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

    <?php endif; ?>

</section>

<?php require __DIR__ . '/_footer.php'; ?>
