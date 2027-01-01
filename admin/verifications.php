<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/admin-users.php';
require_once dirname(__DIR__) . '/app/admin-verifications.php';
require_once __DIR__ . '/_dashboard.php';

$adminUser = moderation_require_admin();
$db = db();

$search = trim((string) ($_GET['q'] ?? ''));
$state = trim((string) ($_GET['state'] ?? ''));

$validStates = ['', 'revisit', 'fresh', 'aging', 'attention', 'never'];
if (!in_array($state, $validStates, true)) {
    $state = '';
}
$matching = admin_place_freshness_filtered_rows($db, $search, $state);
$total = count($matching);
$perPage = 20;
$totalPages = max(1, (int) ceil($total / $perPage));
$page = max(1, min($totalPages, (int) ($_GET['page'] ?? 1)));
$items = array_slice($matching, ($page - 1) * $perPage, $perPage);
$pageUrl = static fn (int $number): string => '/verifications.php?' . http_build_query([
    'q' => $search, 'state' => $state, 'page' => $number,
]);
$freshnessStats = admin_place_freshness_stats($db);
$recentChecks = admin_place_recent_field_checks($db, 100);

$stats = admin_dashboard_stats($db);

$adminNavCounts = [
    'new_places' => $stats['new_places'],
    'updates' => $stats['updates'],
    'reports' => $stats['reports'],
    'orders' => $stats['orders'],
    'scout_reviews' => $stats['scout_reviews'],
];

$adminPageTitle = 'Place Freshness';
$adminPageEyebrow = 'Places';
$adminActiveNav = 'verifications';

require __DIR__ . '/_header.php';
?>

<section class="admin-panel admin-verification-intro-panel">
    <header class="admin-panel-header">
        <div>
            <p>Field freshness</p>
            <h2>How recently was each Place physically checked?</h2>
        </div>

        <span>
            Official-source checks do not reset field freshness. This page tracks real-world visits and geofenced check-ins.
        </span>
    </header>
</section>

<section class="admin-verification-stat-grid" aria-label="Place freshness summary">
    <div class="is-fresh">
        <span>Fresh</span>
        <strong><?= number_format((int) $freshnessStats['fresh']) ?></strong>
        <small>Checked within 6 months</small>
    </div>

    <div class="is-aging">
        <span>Aging</span>
        <strong><?= number_format((int) $freshnessStats['aging']) ?></strong>
        <small>6 to 12 months</small>
    </div>

    <div class="is-attention">
        <span>Needs attention</span>
        <strong><?= number_format((int) $freshnessStats['attention']) ?></strong>
        <small>More than 1 year</small>
    </div>

    <div class="is-never">
        <span>Never checked</span>
        <strong><?= number_format((int) $freshnessStats['never_checked']) ?></strong>
        <small>No field check recorded</small>
    </div>
</section>

<section class="admin-panel admin-user-filter-panel">
    <form class="admin-verification-filters" method="get">
        <label class="admin-user-search">
            <span>Search</span>
            <div>
                <i aria-hidden="true"><?= llama_icon('search') ?></i>
                <input
                    type="search"
                    name="q"
                    value="<?= moderation_e($search) ?>"
                    placeholder="Place, town, county, state, or Place ID"
                >
            </div>
        </label>

        <label>
            <span>Freshness</span>
            <select name="state">
                <option value="">All published Places</option>
                <option value="revisit" <?= $state === 'revisit' ? 'selected' : '' ?>>Places to revisit</option>
                <option value="fresh" <?= $state === 'fresh' ? 'selected' : '' ?>>Fresh</option>
                <option value="aging" <?= $state === 'aging' ? 'selected' : '' ?>>Aging</option>
                <option value="attention" <?= $state === 'attention' ? 'selected' : '' ?>>Needs attention</option>
                <option value="never" <?= $state === 'never' ? 'selected' : '' ?>>Never checked</option>
            </select>
        </label>

        <div class="admin-user-filter-actions">
            <button class="admin-button" type="submit">Filter</button>
            <a class="admin-button is-muted" href="/verifications.php">Clear</a>
        </div>
    </form>
</section>

<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Published Places</p>
            <h2>
                <?= number_format($total) ?> Place<?= $total === 1 ? '' : 's' ?> shown
            </h2>
        </div>

        <div>
            <span><?= $total ? number_format(($page - 1) * $perPage + 1) . '–' . number_format(min($total, $page * $perPage)) . ' of ' . number_format($total) : '0 matches' ?></span>
            <a class="admin-button" href="/places.php">Browse Places</a>
        </div>
    </header>

    <?php if (!$items): ?>
        <div class="admin-empty-state">
            <i aria-hidden="true"><?= llama_icon('binoculars') ?></i>
            <h3>No Places match these filters.</h3>
            <p>Try changing the search or freshness filter.</p>
        </div>
    <?php else: ?>
        <div class="admin-freshness-place-list">
            <?php foreach ($items as $item): ?>
                <?php $freshness = (string) ($item['freshness_state'] ?? 'never'); ?>

                <article class="admin-freshness-place-row is-<?= moderation_e($freshness) ?>">
                    <span class="admin-verification-light" aria-hidden="true"></span>

                    <div class="admin-freshness-place-main">
                        <div>
                            <strong><?= moderation_e((string) $item['name']) ?></strong>
                            <span>
                                <?= moderation_e(
                                    implode(
                                        ' · ',
                                        array_filter([
                                            $item['city'] ?? null,
                                            $item['county'] ?? null,
                                            $item['state'] ?? null,
                                        ])
                                    ) ?: 'Location not recorded'
                                ) ?>
                            </span>
                        </div>

                        <?php if ((int) ($item['open_report_count'] ?? 0) > 0): ?>
                            <span class="is-report">
                                <i aria-hidden="true"><?= llama_icon('alert-triangle') ?></i>
                                <?= number_format((int) $item['open_report_count']) ?> open report<?= (int) $item['open_report_count'] === 1 ? '' : 's' ?>
                            </span>
                        <?php endif; ?>
                        <div class="admin-freshness-place-dates">
                            <span>
                                <small>Overall</small>
                                <strong><?= moderation_e(llama_place_freshness_relative_label($item['overall_last_checked_at'] ?? null)) ?></strong>
                            </span>
                            <span>
                                <small>Community</small>
                                <strong><?= moderation_e(llama_place_freshness_relative_label($item['community_last_checked_at'] ?? null)) ?></strong>
                            </span>
                            <span>
                                <small>Scout</small>
                                <strong><?= moderation_e(llama_place_freshness_relative_label($item['scout_last_checked_at'] ?? null)) ?></strong>
                            </span>
                        </div>
                    </div>

                    <div class="admin-freshness-place-side">
                        <span class="admin-status-pill is-<?= moderation_e($freshness) ?>">
                            <?= moderation_e((string) ($item['freshness_label'] ?? 'Never checked')) ?>
                        </span>

                        <div>
                            <a class="admin-button" href="/place.php?id=<?= (int) $item['id'] ?>">Manage</a>
                            <a
                                class="admin-button is-muted"
                                href="https://llamascout.com/place.php?slug=<?= rawurlencode((string) $item['slug']) ?>"
                                target="_blank"
                                rel="noopener"
                            >View</a>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if ($totalPages > 1): ?>
        <nav class="admin-user-filter-actions" aria-label="Published Places pages" style="display:flex;flex-wrap:wrap;gap:.5rem;margin-top:1rem">
            <?php if ($page > 1): ?>
                <a class="admin-button is-muted" href="<?= moderation_e($pageUrl($page - 1)) ?>">Previous</a>
            <?php endif; ?>
            <?php
            $pageNumbers = array_values(array_unique(array_merge([1], range(max(1, $page - 2), min($totalPages, $page + 2)), [$totalPages])));
            $previousNumber = 0;
            foreach ($pageNumbers as $number):
            ?>
                <?php if ($previousNumber && $number > $previousNumber + 1): ?><span aria-hidden="true">…</span><?php endif; ?>
                <?php if ($number === $page): ?>
                    <span class="admin-button" aria-current="page"><?= $number ?></span>
                <?php else: ?>
                    <a class="admin-button is-muted" href="<?= moderation_e($pageUrl($number)) ?>"><?= $number ?></a>
                <?php endif; ?>
                <?php $previousNumber = $number; ?>
            <?php endforeach; ?>
            <?php if ($page < $totalPages): ?>
                <a class="admin-button is-muted" href="<?= moderation_e($pageUrl($page + 1)) ?>">Next</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</section>

<section class="admin-panel admin-recent-field-checks-panel">
    <header class="admin-panel-header">
        <div>
            <p>Recent activity</p>
            <h2>Field Checks</h2>
        </div>

        <span>
            Check-ins are geofenced. Older Scout field visits are retained as legacy field checks.
        </span>
    </header>

    <?php if (!$recentChecks): ?>
        <div class="admin-empty-state">
            <i aria-hidden="true"><?= llama_icon('current-location') ?></i>
            <h3>No field checks recorded yet.</h3>
            <p>New check-ins will appear here after the Check In workflow is used.</p>
        </div>
    <?php else: ?>
        <div class="admin-verification-list">
            <?php foreach ($recentChecks as $item): ?>
                <?php
                $level = llama_contribution_level_normalize(
                    (string) ($item['contribution_level'] ?? 'community')
                );
                ?>

                <article class="admin-verification-row">
                    <span class="admin-verification-check-icon" aria-hidden="true">
                        <?= llama_icon(llama_contribution_level_icon($level)) ?>
                    </span>

                    <div class="admin-verification-main">
                        <div class="admin-verification-heading">
                            <div>
                                <span><?= moderation_e(llama_contribution_level_short_label($level)) ?> field check</span>
                                <h2><?= moderation_e((string) $item['place_name']) ?></h2>
                            </div>

                            <span class="admin-status-pill">
                                <?= moderation_e(llama_contribution_level_short_label($level)) ?>
                            </span>
                        </div>

                        <p>
                            <?= moderation_e((string) $item['checker_name']) ?>
                            · <?= moderation_e(llama_format_viewer_datetime((string) $item['checked_at'])) ?>
                            <?php if ((string) $item['record_kind'] === 'checkin'): ?>
                                · geofenced
                            <?php else: ?>
                                · legacy Scout field visit
                            <?php endif; ?>
                        </p>

                        <?php if ((string) $item['record_kind'] === 'checkin'): ?>
                            <p>
                                <?= number_format((float) $item['distance_meters'], 0) ?> m from pin
                                · GPS accuracy <?= number_format((float) $item['accuracy_meters'], 0) ?> m
                                <?php if ((int) $item['points_awarded'] > 0): ?>
                                    · +<?= number_format((int) $item['points_awarded']) ?> points
                                <?php endif; ?>
                            </p>
                        <?php endif; ?>
                    </div>

                    <div class="admin-verification-actions">
                        <a class="admin-button" href="/place.php?id=<?= (int) $item['place_id'] ?>">Manage Place</a>
                        <?php if (in_array((string) $item['place_status'], ['active', 'featured'], true)): ?>
                            <a
                                class="admin-button is-muted"
                                href="https://llamascout.com/place.php?slug=<?= rawurlencode((string) $item['place_slug']) ?>"
                                target="_blank"
                                rel="noopener"
                            >View</a>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/_footer.php'; ?>
