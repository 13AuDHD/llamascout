<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/_dashboard.php';
require_once dirname(__DIR__) . '/app/resource-submissions.php';

$adminUser = moderation_require_admin();
$db = db();

$tabs = ['places' => 'Places', 'sites' => 'Sites', 'resources' => 'Resources'];
$tab = $_GET['tab'] ?? (($_GET['kind'] ?? '') === 'resource' ? 'resources' : 'places');
$tab = is_string($tab) && isset($tabs[$tab]) ? $tab : 'places';
if ($tab === 'sites') {
    require_once dirname(__DIR__) . '/app/site-submissions.php';
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if ($tab !== 'sites') {
        http_response_code(405);
        exit;
    }
    llama_place_report_require_rating_version_page($_POST);
}

if ($tab === 'sites') {
    $ready = llama_site_submissions_ready($db);
    $error = '';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!moderation_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
            $error = 'Your session expired. Reload before reviewing this Site.';
        } elseif (!$ready) {
            $error = 'Install the standalone Site submissions migration first.';
        } else {
            try {
                $siteId = llama_site_submission_moderate(
                    $db,
                    (int) ($_POST['submission_id'] ?? 0),
                    (int) ($adminUser['id'] ?? 0),
                    (string) ($_POST['site_decision'] ?? ''),
                    (string) ($_POST['review_notes'] ?? '')
                );
                header('Location: /submissions.php?tab=sites&reviewed=1'
                    . ($siteId ? '&site=' . $siteId : ''), true, 303);
                exit;
            } catch (Throwable $exception) {
                llama_log_caught_exception($exception, 'admin.site.review',
                    ['actor_id' => (int) ($adminUser['id'] ?? 0)]);
                $error = $exception instanceof InvalidArgumentException
                    || ($exception instanceof RuntimeException
                        && str_contains($exception->getMessage(), 'already exists'))
                    ? $exception->getMessage()
                    : 'This Site review could not be saved. No Site was published.';
            }
        }
    }
    $items = $ready ? llama_site_submission_queue($db, 100) : [];
    $siteFields = llama_site_submission_fields();
    $e = static fn (mixed $v): string => moderation_e($v);
} else {
    $items = $tab === 'resources'
        ? llama_resource_submission_queue($db, false)
        : moderation_new_place_queue($db);
}

$stats = admin_dashboard_stats($db);
$counts = $stats['new_submission_counts'];
$adminNavCounts = [
    'new_places' => $stats['new_places'],
    'updates' => $stats['updates'],
    'reports' => $stats['reports'],
    'orders' => $stats['orders'],
    'scout_reviews' => $stats['scout_reviews'],
];

$adminPageTitle = 'New Submissions';
$adminPageEyebrow = 'Moderation';
$adminActiveNav = 'submissions';

require __DIR__ . '/_header.php';
?>

<nav class="admin-submission-tabs" aria-label="Submission queues">
    <?php foreach ($tabs as $key => $label): ?>
        <a href="/submissions.php?tab=<?= $key ?>"
            data-submission-tab="<?= $key ?>"
            <?= $tab === $key ? 'aria-current="page"' : '' ?>>
            <span><?= $label ?></span>
            <strong><?= number_format($counts[$key]) ?></strong>
        </a>
    <?php endforeach; ?>
</nav>

<?php if ($tab === 'sites'): ?>
    <?php require __DIR__ . '/_submission-site-queue.php'; ?>
<?php else: ?>
<?php
$resourceReviewNotice = $tab === 'resources' ? match ($_GET['resource_review'] ?? '') {
    'approved' => 'Resource contribution approved.',
    'rejected' => 'Resource contribution rejected.',
    'needs-changes' => 'Changes requested from the contributor.',
    default => '',
} : '';
?>
<?php if ($resourceReviewNotice !== ''): ?>
    <div class="admin-user-notice is-success" role="status"><?= moderation_e($resourceReviewNotice) ?></div>
<?php endif; ?>

<section class="admin-panel">

    <?php if (!$items): ?>

        <div class="admin-empty-state">
            <i aria-hidden="true"><?= llama_icon('circle-check') ?></i>
            <h2>Queue clear.</h2>
            <p>There are no new <?= $tab === 'resources' ? 'Resource' : 'Place' ?> submissions waiting for review.</p>
        </div>

    <?php else: ?>

        <div class="admin-queue-list">
            <?php foreach ($items as $item): ?>
                <?php $isResource = !empty($item['is_resource']); ?>
                <article class="admin-queue-card">
                    <div>
                        <span class="admin-queue-type"><?= $isResource ? 'New Resource' : 'New Place' ?></span>
                        <h2><?= moderation_e($item['place_name']) ?></h2>
                        <?php if ($isResource && llama_resource_pending_parent_id($item['parent_reference'] ?? null) > 0): ?>
                            <p>Linked to Parent Place submission #<?= llama_resource_pending_parent_id($item['parent_reference']) ?></p>
                        <?php endif; ?>
                        <p>
                            <?= moderation_e($item['display_name'] ?: ($item['username'] ?: 'Former Llama Scout Member')) ?>
                            · submitted <?= moderation_e(
                                llama_format_viewer_datetime(
                                    (string) $item['submitted_at']
                                )
                            ) ?>
                            <?php if (!$isResource): ?>· <?= moderation_e($item['role_at_submission'] ?: 'user') ?><?php endif; ?>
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
                            href="<?= $isResource ? '/resources.php?submission=' : '/moderate-submission.php?id=' ?><?= (int) $item['id'] ?>"
                        >
                            Review
                        </a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

    <?php endif; ?>

</section>
<?php endif; ?>

<?php require __DIR__ . '/_footer.php'; ?>
