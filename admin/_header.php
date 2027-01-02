<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/branding.php';
require_once dirname(__DIR__) . '/app/icons.php';
require_once __DIR__ . '/_support-counts.php';

if (!isset($adminUser) || !is_array($adminUser)) {
    $adminUser = moderation_require_admin();
}

$config = llama_config();

$siteUrl = rtrim(
    (string) ($config['app']['url'] ?? 'https://llamascout.com'),
    '/'
);

$accountUrl = rtrim(
    (string) ($config['app']['account_url'] ?? 'https://account.llamascout.com'),
    '/'
);

$adminUrl = rtrim(
    (string) ($config['app']['admin_url'] ?? 'https://admin.llamascout.com'),
    '/'
);

$adminPageTitle = (string) ($adminPageTitle ?? 'Dashboard');
$adminPageEyebrow = (string) ($adminPageEyebrow ?? 'Llama Scout Admin');
$adminActiveNav = (string) ($adminActiveNav ?? '');
$adminPageActions = (string) ($adminPageActions ?? '');

$adminActiveHeaderPin = 'original';
try {
    $adminActiveHeaderPin = llama_active_header_pin(llama_site_setting(db(), LLAMA_HEADER_PIN_SETTING));
} catch (Throwable) {
    // Match the public header's fallback when branding settings are unavailable.
}
$adminActiveHeaderPinUrl = llama_header_pin_asset_url($siteUrl, $adminActiveHeaderPin);
$adminActiveHeaderPinLabel = llama_header_pin_options()[$adminActiveHeaderPin];
$adminNavCounts['new_places'] ??= array_sum(moderation_new_submission_counts(db()));
$adminNavCounts['updates'] ??= array_sum(moderation_update_counts(db()));

$adminUserId = (int) ($adminUser['id'] ?? 0);
$adminDisplayName = trim((string) ($adminUser['display_name'] ?? ''));
$adminUsername = trim((string) ($adminUser['username'] ?? ''));

$adminShellRole =
    user_has_role(
        'owner',
        $adminUserId
    )
        ? 'Owner'
        : 'Admin';

if ($adminDisplayName === '') {
    $adminDisplayName = $adminUsername !== ''
        ? $adminUsername
        : 'Admin';
}

$adminSupportCount = admin_support_queue_counts(db())['total'];

/*
 * Badge review is a global Admin queue. Match the Badges page
 * "Needs Review" total so the sidebar shows pending work everywhere.
 */
$adminBadgeReviewCount = 0;

try {
    $adminBadgeReviewCount += (int) db()
        ->query(
            "SELECT COUNT(*)
             FROM user_badges
             WHERE review_status <> 'earned'"
        )
        ->fetchColumn();
} catch (Throwable $exception) {
    // Badge award storage may not exist yet on an incomplete install.
}

try {
    $adminBadgeReviewCount += (int) db()
        ->query(
            "SELECT COUNT(*)
             FROM badge_credential_submissions
             WHERE status = 'pending'"
        )
        ->fetchColumn();
} catch (Throwable $exception) {
    // Credential review storage is optional until its migration is installed.
}

/*
 * Newsletter queue count is also global. Keep this optional so
 * Admin still loads safely before the newsletter migration exists.
 */
$adminNewsletterQueueCount = 0;

try {
    $adminNewsletterQueueCount = (int) db()
        ->query(
            "SELECT COUNT(*)
             FROM newsletter_issues
             WHERE status IN ('scheduled','sending')
               AND sent_at IS NULL"
        )
        ->fetchColumn();
} catch (Throwable $exception) {
    $adminNewsletterQueueCount = 0;
}

/*
 * Open application errors are a global Admin queue.
 * Show the count beside Error Log on every Admin page.
 */
$adminOpenErrorCount = 0;

try {
    $adminOpenErrorCount = (int) db()
        ->query(
            "SELECT COUNT(*)
             FROM application_errors
             WHERE resolution_status = 'open'"
        )
        ->fetchColumn();
} catch (Throwable $exception) {
    $adminOpenErrorCount = 0;
}



function admin_shell_nav_class(string $key, string $active): string
{
    return $key === $active
        ? 'admin-nav-link is-active'
        : 'admin-nav-link';
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" type="image/svg+xml" href="https://llamascout.com/images/brand/keyline-primary-pin.svg">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
    <link rel="manifest" href="/site.webmanifest">
    <meta name="theme-color" content="#0A3D25">

    <title><?= moderation_e($adminPageTitle) ?> | Llama Scout Admin</title>
    <meta name="robots" content="noindex,nofollow,noarchive">

    <script>
        (function () {
            try {
                const theme = localStorage.getItem('llama-theme');
                const fontSize = localStorage.getItem('llama-font-size');
                const reducedMotion = localStorage.getItem('llama-reduced-motion');

                if (theme) document.documentElement.dataset.theme = theme;
                if (fontSize) document.documentElement.dataset.fontSize = fontSize;
                if (reducedMotion === 'true') {
                    document.documentElement.dataset.reducedMotion = 'true';
                }
            } catch (error) {
                // Preferences are optional.
            }
        })();
    </script>

    <link rel="stylesheet" href="<?= moderation_e($siteUrl . '/css/site.css') ?>">

    <?php
    /*
     * Admin CSS manifest.
     *
     * Every rendered Admin page loads the shared core stylesheet,
     * followed by only the page and reusable feature styles it needs.
     */
    $adminScriptName = basename(
        (string) (
            parse_url(
                (string) (
                    $_SERVER['SCRIPT_NAME']
                    ?? ''
                ),
                PHP_URL_PATH
            )
            ?: ''
        )
    );

    $adminCssManifest = [
        'training.php' => [
            'pages' => ['training.css'],
            'features' => [],
        ],
        'index.php' => [
            'pages' => ['dashboard.css'],
            'features' => [],
        ],
        'analytics.php' => [
            'pages' => ['analytics.css'],
            'features' => [],
        ],
        'system.php' => [
            'pages' => ['system.css'],
            'features' => [
                'testing.css',
                'maintenance-console.css',
            ],
        ],
        'support.php' => [
            'pages' => ['support.css'],
            'features' => [],
        ],
        'users.php' => [
            'pages' => ['users.css'],
            'features' => ['list-filters.css'],
        ],
        'short-links.php' => [
            'pages' => ['short-links.css'],
            'features' => [],
        ],
        'staff-management.php' => [
            'pages' => ['staff-management.css'],
            'features' => [],
        ],
        'user.php' => [
            'pages' => ['user.css'],
            'features' => ['person-detail.css'],
        ],
        'scouts.php' => [
            'pages' => ['scouts.css'],
            'features' => [],
        ],
        'scout.php' => [
            'pages' => ['scout.css'],
            'features' => ['person-detail.css'],
        ],
        'places.php' => [
            'pages' => ['places.css'],
            'features' => ['list-filters.css'],
        ],
        'campsite-pricing.php' => [
            'pages' => ['campsite-pricing.css'],
            'features' => [],
        ],
        'resources.php' => [
            'pages' => ['places.css', 'resources.css'],
            'features' => ['list-filters.css'],
        ],

        'closed-places.php' => [
            'pages' => [],
            'features' => ['closed-places.css'],
        ],
        'place.php' => [
            'pages' => ['place.css'],
            'features' => ['person-detail.css'],
        ],
        'submissions.php' => [
            'pages' => ['site-submissions.css'],
            'features' => ['moderation-queue.css', 'moderation-review.css'],
        ],
        'moderate-submission.php' => [
            'pages' => ['moderate-submission.css'],
            'features' => ['moderation-review.css'],
        ],
        'updates.php' => [
            'pages' => [],
            'features' => ['moderation-queue.css'],
        ],
        'moderate-update.php' => [
            'pages' => ['moderate-update.css'],
            'features' => ['moderation-review.css'],
        ],
        'reports.php' => [
            'pages' => ['reports.css'],
            'features' => ['list-filters.css'],
        ],
        'moderate-report.php' => [
            'pages' => ['moderate-report.css'],
            'features' => [],
        ],
        'verifications.php' => [
            'pages' => ['verifications.css'],
            'features' => ['list-filters.css'],
        ],
        'moderation.php' => [
            'pages' => ['moderation.css'],
            'features' => [],
        ],
        'badges.php' => [
            'pages' => ['badges.css'],
            'features' => ['badge-forms.css'],
        ],
        'badge-admin.php' => [
            'pages' => ['badge-admin.css'],
            'features' => ['badge-forms.css'],
        ],
        'newsletters.php' => [
            'pages' => ['newsletters.css'],
            'features' => [],
        ],
        'memberships.php' => [
            'pages' => ['memberships.css'],
            'features' => [],
        ],
        'partners.php' => [
            'pages' => ['partners.css'],
            'features' => [],
        ],
        'partner.php' => [
            'pages' => ['partner.css'],
            'features' => [],
        ],
        'promotion-codes.php' => [
            'pages' => ['promotion-codes.css'],
            'features' => [],
        ],
        'orders.php' => [
            'pages' => ['orders.css'],
            'features' => [],
        ],
        'order.php' => [
            'pages' => ['order.css'],
            'features' => ['order-workflow.css'],
        ],
        'refund-order.php' => [
            'pages' => ['refund-order.css'],
            'features' => ['order-workflow.css'],
        ],
        'return-order.php' => [
            'pages' => [],
            'features' => ['order-workflow.css'],
        ],
        'item-refund.php' => [
            'pages' => [],
            'features' => ['order-workflow.css'],
        ],
        'products.php' => [
            'pages' => ['products.css'],
            'features' => [],
        ],
        'product-new.php' => [
            'pages' => ['product-new.css'],
            'features' => ['product-workflow.css'],
        ],
        'product.php' => [
            'pages' => ['product.css'],
            'features' => ['product-workflow.css'],
        ],
        'printful.php' => [
            'pages' => ['printful.css'],
            'features' => [],
        ],
        'printful-sync.php' => [
            'pages' => ['printful-sync.css'],
            'features' => [],
        ],
        'printful-orders.php' => [
            'pages' => ['printful-orders.css'],
            'features' => [],
        ],
        'printify.php' => [
            'pages' => ['printify.css'],
            'features' => [],
        ],
        'printify-orders.php' => [
            'pages' => ['printify-orders.css'],
            'features' => [],
        ],
        'printify-webhook.php' => [
            'pages' => ['printify-webhook.css'],
            'features' => [],
        ],
        'integrations.php' => [
            'pages' => ['integrations.css'],
            'features' => [],
        ],
        'policies.php' => [
            'pages' => ['policies.css'],
            'features' => ['policy-forms.css'],
        ],
        'forms.php' => [
            'pages' => ['forms.css'],
            'features' => [],
        ],
        'points.php' => [
            'pages' => ['points.css'],
            'features' => ['policy-forms.css'],
        ],
        'errors.php' => [
            'pages' => ['errors.css'],
            'features' => ['audit-console.css'],
        ],
        'audit.php' => [
            'pages' => [],
            'features' => ['audit-console.css'],
        ],
        'pad-us-sync.php' => [
            'pages' => ['pad-us-sync.css'],
            'features' => [],
        ],
        'pad-us-units.php' => [
            'pages' => ['pad-us-sync.css'],
            'features' => [],
        ],
        'pad-us-classifications.php' => [
            'pages' => ['pad-us-sync.css'],
            'features' => [],
        ],
        'cell-coverage.php' => [
            'pages' => ['cell-coverage.css'],
            'features' => [],
        ],
        'research-place.php' => ['pages' => ['research-results.css'], 'features' => []],
        'research-rates-ai.php' => ['pages' => ['research-results.css'], 'features' => []],
        'research-review.php' => ['pages' => ['research-results.css'], 'features' => []],
        'research-campground.php' => ['pages' => ['research-results.css'], 'features' => []],
        'nps.php' => ['pages' => ['nps-place-import.css','nps-source-explorer.css'], 'features' => []],
        'nps-ridb-matches.php' => ['pages' => ['nps-place-import.css','nps-source-explorer.css','nps-match-review.css'], 'features' => []],
        'nps-field-reconciliation.php' => ['pages' => ['nps-place-import.css','nps-source-explorer.css','nps-field-review.css'], 'features' => []],
        'nps-place-fill.php' => ['pages' => ['nps-place-import.css','nps-source-explorer.css','nps-match-review.css','nps-place-fill.css'], 'features' => []],
        'nps-place-import.php' => ['pages' => ['nps-place-import.css'], 'features' => []],
        'resource-map-data.php' => ['pages' => ['resource-map-data.css'], 'features' => []],
        'state-parks-import.php' => ['pages' => ['state-parks-import.css'], 'features' => []],
        'usfs-road-catalog.php' => [
            'pages' => ['usfs-road-catalog.css'],
            'features' => [],
        ],
        'ridb.php' => [
            'pages' => ['ridb.css'],
            'features' => [],
        ],
        'ridb-import.php' => ['pages' => ['ridb.css','ridb-receipt.css'], 'features' => []],
        'ridb-facility.php' => [
            'pages' => ['ridb-facility.css'],
            'features' => [],
        ],
    ];

    $adminManifestEntry =
        $adminCssManifest[$adminScriptName]
        ?? [
            'pages' => [],
            'features' => [],
        ];

    $adminPageStyles =
        is_array($adminManifestEntry['pages'] ?? null)
            ? $adminManifestEntry['pages']
            : [];

    $adminFeatureStyles =
        is_array($adminManifestEntry['features'] ?? null)
            ? $adminManifestEntry['features']
            : [];
    ?>

    <link
        rel="stylesheet"
        href="<?= moderation_e($siteUrl . '/css/admin/core.css') ?>"
    >

<?php if ($adminScriptName === 'place.php'): ?>
    <link rel="stylesheet" href="<?= moderation_e($siteUrl . '/css/site/features/contribution-tabs.css') ?>">
    <link rel="stylesheet" href="<?= moderation_e($siteUrl . '/css/site/features/resource-form.css') ?>">
<?php endif; ?>

<?php if ($adminScriptName === 'ridb-facility.php' && !empty($ridbFacilityMapReady)): ?>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<?php endif; ?>

<?php foreach ($adminPageStyles as $adminStyle): ?>
        <?php
        $adminStyle = basename((string) $adminStyle);
        ?>
        <link
            rel="stylesheet"
            href="<?= moderation_e(
                $siteUrl
                . '/css/admin/pages/'
                . $adminStyle
            ) ?>"
        >
    <?php endforeach; ?>

    <?php foreach ($adminFeatureStyles as $adminStyle): ?>
        <?php
        $adminStyle = basename((string) $adminStyle);
        ?>
        <link
            rel="stylesheet"
            href="<?= moderation_e(
                $siteUrl
                . '/css/admin/features/'
                . $adminStyle
            ) ?>"
        >
    <?php endforeach; ?>


    <?php if (!empty($adminNeedsPhotoUploader)): ?>
        <link rel="stylesheet" href="<?= moderation_e($siteUrl . '/css/photo-uploader.css') ?>">
    <?php endif; ?>
</head>

<body class="admin-body">

<a class="skip-link" href="#admin-main">Skip to admin content</a>

<div class="admin-app">

<aside class="admin-sidebar" id="admin-sidebar">

    <div class="admin-sidebar-top">
        <a
            class="admin-brand"
            href="<?= moderation_e($siteUrl . '/') ?>"
            target="_blank"
            rel="noopener"
            aria-label="Open the Llama Scout public site"
        >
            <span class="site-header-pin" title="<?= moderation_e($adminActiveHeaderPinLabel) ?>" aria-hidden="true">
                <img class="site-header-pin-icon" alt="" src="<?= moderation_e($adminActiveHeaderPinUrl) ?>">
                <img class="site-header-pin-wordmark llama-brand-logo--light" alt="" src="<?= moderation_e($siteUrl . '/images/brand/keyline-wordmark-green.svg') ?>">
                <img class="site-header-pin-wordmark llama-brand-logo--dark" alt="" src="<?= moderation_e($siteUrl . '/images/brand/keyline-wordmark-white.svg') ?>">
            </span>
        </a>

        <span class="admin-sidebar-role"><?= moderation_e($adminShellRole) ?></span>

        <button
            class="admin-sidebar-close"
            type="button"
            data-admin-menu-close
            aria-label="Close admin navigation"
        >
            <i  aria-hidden="true"><?= llama_icon('x') ?></i>
        </button>
    </div>

    <nav class="admin-nav" aria-label="Admin">

        <p class="admin-nav-label">Overview</p>

        <a
            class="<?= admin_shell_nav_class('dashboard', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('gauge') ?></i>
            <span>Dashboard</span>
        </a>

        <?php if (user_has_role('owner', $adminUserId)): ?>

        <a
            class="<?= admin_shell_nav_class('analytics', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/analytics.php') ?>"
        >
            <i aria-hidden="true"><?= llama_icon('chart-bar') ?></i>
            <span>Analytics</span>
        </a>

        <?php endif; ?>

        <a
            class="<?= admin_shell_nav_class('support', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/support.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('headset') ?></i>
            <span>Support</span>
            <?php if ($adminSupportCount > 0): ?>
                <b><?= $adminSupportCount ?></b>
            <?php endif; ?>
        </a>

        <a
            class="<?= admin_shell_nav_class('training', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/training.php') ?>"
        >
            <i aria-hidden="true"><?= llama_icon('list-check') ?></i>
            <span>Training &amp; Help</span>
        </a>

        <p class="admin-nav-label">Places</p>

        <a
            class="<?= admin_shell_nav_class('moderation', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/moderation.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('list-check') ?></i>
            <span>Moderation</span>
            <?php
            $moderationTotal =
                (int) ($adminNavCounts['new_places'] ?? 0)
                + (int) ($adminNavCounts['updates'] ?? 0)
                + (int) ($adminNavCounts['reports'] ?? 0);
            ?>
            <?php if ($moderationTotal > 0): ?>
                <b><?= $moderationTotal ?></b>
            <?php endif; ?>
        </a>

        <a
            class="<?= admin_shell_nav_class('places', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/places.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('map') ?></i>
            <span>Places</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('campsite_pricing', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/campsite-pricing.php') ?>"
        >
            <i aria-hidden="true"><?= llama_icon('tag') ?></i>
            <span>Rates &amp; Closures</span>
        </a>

        <a
            class="<?= admin_shell_nav_class(
                'resources',
                $adminActiveNav
            ) ?>"
            href="<?= moderation_e(
                $adminUrl . '/resources.php'
            ) ?>"
        >
            <i aria-hidden="true">
                <?= llama_icon('map-pin') ?>
            </i>

            <span>Resources</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('closed_places', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/closed-places.php') ?>"
        >
            <i aria-hidden="true"><?= llama_icon('alert-triangle') ?></i>
            <span>Closed Places</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('verifications', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/verifications.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('binoculars') ?></i>
            <span>Place Freshness</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('submissions', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/submissions.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('map-pin') ?></i>
            <span>New Submissions</span>
            <?php if (!empty($adminNavCounts['new_places'])): ?>
                <b><?= (int) $adminNavCounts['new_places'] ?></b>
            <?php endif; ?>
        </a>

        <a
            class="<?= admin_shell_nav_class('updates', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/updates.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('edit') ?></i>
            <span>Updates</span>
            <?php if (!empty($adminNavCounts['updates'])): ?>
                <b><?= (int) $adminNavCounts['updates'] ?></b>
            <?php endif; ?>
        </a>

        <a
            class="<?= admin_shell_nav_class('reports', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/reports.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('alert-triangle') ?></i>
            <span>Reports</span>
            <?php if (!empty($adminNavCounts['reports'])): ?>
                <b><?= (int) $adminNavCounts['reports'] ?></b>
            <?php endif; ?>
        </a>

        <p class="admin-nav-label">Map Data</p>

        <a class="<?= admin_shell_nav_class('resource-map-data', $adminActiveNav) ?>"
           href="<?= moderation_e($adminUrl . '/resource-map-data.php') ?>">
            <i aria-hidden="true"><?= llama_icon('map-pin') ?></i>
            <span>Resources</span>
        </a>

        <a
            class="<?= admin_shell_nav_class(
                'cell-coverage',
                $adminActiveNav
            ) ?>"
            href="<?= moderation_e(
                $adminUrl . '/cell-coverage.php'
            ) ?>"
        >
            <i aria-hidden="true">
                <?= llama_icon('map') ?>
            </i>

            <span>Cell Coverage</span>
        </a>

        <a
            class="<?= admin_shell_nav_class(
                'ridb',
                $adminActiveNav
            ) ?>"
            href="<?= moderation_e(
                $adminUrl . '/ridb.php'
            ) ?>"
        >
            <i aria-hidden="true">
                <?= llama_icon('database') ?>
            </i>

            <span>RIDB / Recreation.gov</span>
        </a>

        <a class="<?= admin_shell_nav_class('universal-importer', $adminActiveNav) ?>"
           href="<?= moderation_e($adminUrl . '/universal-import.php') ?>">
            <i aria-hidden="true"><?= llama_icon('database') ?></i>
            <span>Universal Importer</span>
        </a>

        <a class="<?= admin_shell_nav_class('nps-importer', $adminActiveNav) ?>"
           href="<?= moderation_e($adminUrl . '/nps-place-import.php') ?>">
            <i aria-hidden="true"><?= llama_icon('database') ?></i>
            <span>NPS Importer</span>
        </a>

        <a class="<?= admin_shell_nav_class('public-lands-importer', $adminActiveNav) ?>"
           href="<?= moderation_e($adminUrl . '/public-lands-import.php') ?>">
            <i aria-hidden="true"><?= llama_icon('database') ?></i>
            <span>Public Lands Importer</span>
        </a>

        <a class="<?= admin_shell_nav_class('pad-us', $adminActiveNav) ?>"
           href="<?= moderation_e($adminUrl . '/pad-us-sync.php') ?>">
            <i aria-hidden="true"><?= llama_icon('database') ?></i>
            <span>PAD-US Sync</span>
        </a>

        <a class="<?= admin_shell_nav_class('usfs-road-catalog', $adminActiveNav) ?>"
           href="<?= moderation_e($adminUrl . '/usfs-road-catalog.php') ?>">
            <i aria-hidden="true"><?= llama_icon('map') ?></i>
            <span>Forest Service Roads</span>
        </a>

        <a class="<?= admin_shell_nav_class('state-parks-importer', $adminActiveNav) ?>"
           href="<?= moderation_e($adminUrl . '/state-parks-import.php') ?>">
            <i aria-hidden="true"><?= llama_icon('database') ?></i>
            <span>State Parks Importer</span>
        </a>

        <a class="<?= admin_shell_nav_class('research-scout', $adminActiveNav) ?>"
           href="<?= moderation_e($adminUrl . '/research-scout.php') ?>">
            <i aria-hidden="true"><?= llama_icon('database') ?></i>
            <span>Research Scout</span>
        </a>

        <p class="admin-nav-label">People</p>

        <a
            class="<?= admin_shell_nav_class('users', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/users.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('users') ?></i>
            <span>Users</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('scouts', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/scouts.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('binoculars') ?></i>
            <span>Master Scouts</span>
            <?php if (!empty($adminNavCounts['scout_reviews'])): ?>
                <b><?= (int) $adminNavCounts['scout_reviews'] ?></b>
            <?php endif; ?>
        </a>

        <a
            class="<?= admin_shell_nav_class('badges', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/badges.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('award') ?></i>
            <span>Badges</span>
            <?php if ($adminBadgeReviewCount > 0): ?>
                <b><?= $adminBadgeReviewCount ?></b>
            <?php endif; ?>
        </a>

<?php require __DIR__ . '/_communications-nav.php'; ?>

        <p class="admin-nav-label">Commerce</p>

        <a
            class="<?= admin_shell_nav_class('memberships', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/memberships.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('tag') ?></i>
            <span>Pricing & Promotions</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('promotion-codes', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/promotion-codes.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('ticket') ?></i>
            <span>Promotion Codes</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('products', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/products.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('shirt') ?></i>
            <span>Products</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('orders', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/orders.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('package') ?></i>
            <span>Orders</span>
            <?php if (!empty($adminNavCounts['orders'])): ?>
                <b><?= (int) $adminNavCounts['orders'] ?></b>
            <?php endif; ?>
        </a>

        <a
            class="<?= admin_shell_nav_class('partners', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/partners.php') ?>"
        >
            <i aria-hidden="true"><?= llama_icon('users') ?></i>
            <span>Partners</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('printful-orders', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/printful-orders.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('brand-printful') ?></i>
            <span>Printful Orders</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('printify-orders', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/printify-orders.php') ?>"
        >
            <i aria-hidden="true"><?= llama_icon('brand-printify') ?></i>
            <span>Printify Orders</span>
        </a>

        <p class="admin-nav-label">Configuration</p>

        <a
            class="<?= admin_shell_nav_class('policies', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/policies.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('scale') ?></i>
            <span>Policies</span>
        </a>


        <a
            class="<?= admin_shell_nav_class('points', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/points.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('star') ?></i>
            <span>Points</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('integrations', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/integrations.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('plug') ?></i>
            <span>Integrations</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('system', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/system.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('settings') ?></i>
            <span>System</span>
        </a>

        <a
            class="<?= admin_shell_nav_class('errors', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/errors.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('bug') ?></i>
            <span>Error Log</span>

            <?php if ($adminOpenErrorCount > 0): ?>
                <b><?= $adminOpenErrorCount ?></b>
            <?php endif; ?>
        </a>

        <a
            class="<?= admin_shell_nav_class('audit', $adminActiveNav) ?>"
            href="<?= moderation_e($adminUrl . '/audit.php') ?>"
        >
            <i  aria-hidden="true"><?= llama_icon('history') ?></i>
            <span>Audit Log</span>
        </a>

    </nav>

</aside>

<div class="admin-sidebar-scrim" data-admin-menu-close></div>

<div class="admin-workspace">

<header class="admin-topbar">

    <button
        class="admin-menu-button"
        type="button"
        data-admin-menu-open
        aria-controls="admin-sidebar"
        aria-expanded="false"
        aria-label="Open admin navigation"
    >
        <i  aria-hidden="true"><?= llama_icon('menu-2') ?></i>
    </button>

    <div class="admin-topbar-title">
        <span><?= moderation_e($adminPageEyebrow) ?></span>
        <strong><?= moderation_e($adminPageTitle) ?></strong>
    </div>

    <?php
    require __DIR__
        . '/_topbar-user.php';
    ?>

    </header>

    <main class="admin-main" id="admin-main">

<header class="admin-page-header">
    <div<?= $adminActiveNav === 'dashboard' ? ' class="admin-dashboard-heading"' : '' ?>>
        <?php if ($adminActiveNav === 'dashboard'): ?>
            <img class="admin-dashboard-pin" src="<?= moderation_e($adminActiveHeaderPinUrl) ?>"
                 alt="<?= moderation_e('Llama Scout: ' . $adminActiveHeaderPinLabel) ?>"
                 title="<?= moderation_e($adminActiveHeaderPinLabel) ?>">
        <?php endif; ?>
        <p><?= moderation_e($adminPageEyebrow) ?></p>
        <h1><?= moderation_e($adminPageTitle) ?></h1>
    </div>

    <?php if ($adminPageActions !== ''): ?>
        <div class="admin-page-actions">
            <?= $adminPageActions ?>
        </div>
    <?php endif; ?>
</header>
