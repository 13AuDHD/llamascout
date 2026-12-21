<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/branding.php';
require_once dirname(__DIR__) . '/app/shop-cart.php';
require_once dirname(__DIR__) . '/app/promotion-banner.php';
require_once dirname(__DIR__) . '/app/page-styles.php';
require_once dirname(__DIR__) . '/app/icons.php';

$user = current_user();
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

$userId = !empty($user['id']) ? (int) $user['id'] : 0;
$isOwner = $userId > 0 && user_has_role('owner', $userId);
$isAdmin = $userId > 0 && user_has_role('admin', $userId);
$canAccessAdmin = $isOwner || $isAdmin;

$pageRobots = trim((string) ($pageRobots ?? ''));
$pageDescription = trim((string) ($pageDescription ?? ''));
$canonicalUrl = trim((string) ($canonicalUrl ?? ''));
$pageSocialImage = trim((string) ($pageSocialImage ?? ''));
$pageSocialType = trim((string) ($pageSocialType ?? 'website'));

if ($pageSocialType === '') {
    $pageSocialType = 'website';
}

$activeHeaderPin = 'original';
try {
    $activeHeaderPin = llama_active_header_pin(llama_site_setting(db(), LLAMA_HEADER_PIN_SETTING));
} catch (Throwable) {
    // Branding is optional. The original must render if settings are unavailable.
}

$requestScript = (string) ($_SERVER['SCRIPT_NAME'] ?? '');

$pageStylesheets = llama_merge_page_styles(
    llama_page_styles($requestScript),
    $pageStyles ?? []
);

$serviceIssueEnabled = false;
$serviceIssueMessage = '';

try {
    $serviceIssueEnabled =
        llama_site_setting_bool(
            db(),
            'service_issue_enabled',
            false
        );

    $serviceIssueMessage =
        trim(
            (string)
            llama_site_setting(
                db(),
                'service_issue_message',
                'Llama Scout is experiencing intermittent service issues beyond our control. The llamas are negotiating a fix.'
            )
        );
} catch (Throwable) {
    $serviceIssueEnabled = false;
    $serviceIssueMessage = '';
}

if (
    $serviceIssueEnabled
    && $serviceIssueMessage === ''
) {
    $serviceIssueMessage =
        'Llama Scout is experiencing intermittent service issues beyond our control. The llamas are negotiating a fix.';
}

$activeWebsitePromotion = null;

try {
    $activeWebsitePromotion = llama_active_website_promotion(db());
} catch (Throwable) {
    $activeWebsitePromotion = null;
}

$promotionBannerText = $activeWebsitePromotion
    ? llama_promotion_banner_text($activeWebsitePromotion)
    : '';

$promotionBannerUrl = $activeWebsitePromotion
    ? llama_promotion_banner_url($activeWebsitePromotion, $siteUrl)
    : '';

$promotionBannerEndsAt = $activeWebsitePromotion
    ? llama_promotion_banner_end_iso(
        (string) ($activeWebsitePromotion['ends_at'] ?? '')
    )
    : '';
?>
<!doctype html>
<html
    lang="en"
    data-site-shell="public"
>
<head>
    <meta charset="utf-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
    <link rel="manifest" href="/site.webmanifest">
    <meta name="theme-color" content="#0A3D25">

    <title><?= htmlspecialchars($pageTitle ?? 'Llama Scout', ENT_QUOTES, 'UTF-8') ?></title>

    <?php if ($pageDescription !== ''): ?>
        <meta
            name="description"
            content="<?= htmlspecialchars($pageDescription, ENT_QUOTES, 'UTF-8') ?>"
        >
    <?php endif; ?>

    <?php if ($pageRobots !== ''): ?>
        <meta
            name="robots"
            content="<?= htmlspecialchars($pageRobots, ENT_QUOTES, 'UTF-8') ?>"
        >
    <?php endif; ?>

    <?php if ($canonicalUrl !== ''): ?>
        <link
            rel="canonical"
            href="<?= htmlspecialchars($canonicalUrl, ENT_QUOTES, 'UTF-8') ?>"
        >
    <?php endif; ?>

    <meta
        property="og:title"
        content="<?= htmlspecialchars($pageTitle ?? 'Llama Scout', ENT_QUOTES, 'UTF-8') ?>"
    >

    <meta property="og:site_name" content="Llama Scout">

    <meta
        property="og:type"
        content="<?= htmlspecialchars($pageSocialType, ENT_QUOTES, 'UTF-8') ?>"
    >

    <?php if ($pageDescription !== ''): ?>
        <meta
            property="og:description"
            content="<?= htmlspecialchars($pageDescription, ENT_QUOTES, 'UTF-8') ?>"
        >
    <?php endif; ?>

    <?php if ($canonicalUrl !== ''): ?>
        <meta
            property="og:url"
            content="<?= htmlspecialchars($canonicalUrl, ENT_QUOTES, 'UTF-8') ?>"
        >
    <?php endif; ?>

    <?php if ($pageSocialImage !== ''): ?>
        <?php if (!empty($pageSocialImageAlt)): ?>
            <meta property="og:image:alt" content="<?= htmlspecialchars((string) $pageSocialImageAlt, ENT_QUOTES, 'UTF-8') ?>">
            <meta name="twitter:image:alt" content="<?= htmlspecialchars((string) $pageSocialImageAlt, ENT_QUOTES, 'UTF-8') ?>">
        <?php endif; ?>
        <meta name="twitter:image" content="<?= htmlspecialchars($pageSocialImage, ENT_QUOTES, 'UTF-8') ?>">
        <meta
            property="og:image"
            content="<?= htmlspecialchars($pageSocialImage, ENT_QUOTES, 'UTF-8') ?>"
        >
        <meta
            name="twitter:card"
            content="summary_large_image"
        >
    <?php else: ?>
        <meta
            name="twitter:card"
            content="summary"
        >
    <?php endif; ?>

    <meta
        name="twitter:title"
        content="<?= htmlspecialchars($pageTitle ?? 'Llama Scout', ENT_QUOTES, 'UTF-8') ?>"
    >

    <?php if ($pageDescription !== ''): ?>
        <meta
            name="twitter:description"
            content="<?= htmlspecialchars($pageDescription, ENT_QUOTES, 'UTF-8') ?>"
        >
    <?php endif; ?>

    <?php if (!empty($pageStructuredData) && is_array($pageStructuredData)): ?>
        <?php $structuredJson = json_encode($pageStructuredData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); ?>
        <?php if ($structuredJson !== false): ?>
            <script type="application/ld+json"><?= $structuredJson ?></script>
        <?php endif; ?>
    <?php endif; ?>

    <script>
        (function () {
            try {
                const theme = localStorage.getItem('llama-theme');
                const fontSize = localStorage.getItem('llama-font-size');
                const reducedMotion = localStorage.getItem('llama-reduced-motion');
                const focusIndicators = localStorage.getItem(
                    'llama-focus-indicators'
                );
                if (theme) {
                    document.documentElement.dataset.theme = theme;
                }

                if (fontSize) {
                    document.documentElement.dataset.fontSize = fontSize;
                }

                if (reducedMotion === 'true') {
                    document.documentElement.dataset.reducedMotion = 'true';
                }

                document.documentElement.dataset.focusIndicators =
                    focusIndicators === 'always'
                        ? 'always'
                        : 'auto';

            } catch (e) {
                // Accessibility preferences are optional.
            }
        })();
    </script>

    <?php
    // Version local stylesheets by modification time so Safari picks up
    // changes after deployment instead of reusing stale CSS.
    $publicStyleUrl = static function (string $stylesheet) use ($siteUrl): string {
        $path = dirname(__DIR__) . '/css/' . $stylesheet;
        $version = is_file($path) ? (int) filemtime($path) : 0;
        return $siteUrl . '/css/' . $stylesheet
            . ($version > 0 ? '?v=' . $version : '');
    };
    ?>
    <link
        rel="stylesheet"
        href="<?= htmlspecialchars($publicStyleUrl('site.css'), ENT_QUOTES, 'UTF-8') ?>"
    >

    <?php foreach ($pageStylesheets as $stylesheet): ?>
        <link
            rel="stylesheet"
            href="<?= htmlspecialchars($publicStyleUrl($stylesheet), ENT_QUOTES, 'UTF-8') ?>"
        >
    <?php endforeach; ?>
</head>

<body>

<a class="skip-link" href="#main-content">
    Skip to main content
</a>

<?php if ($serviceIssueEnabled && $serviceIssueMessage !== ''): ?>
<div
    class="site-service-issue-banner"
    role="status"
    aria-live="polite"
>
    <div class="site-service-issue-banner-inner">
        <i aria-hidden="true">
            <?= llama_icon('alert-triangle') ?>
        </i>

        <strong>
            Service notice:
        </strong>

        <span>
            <?= htmlspecialchars(
                $serviceIssueMessage,
                ENT_QUOTES,
                'UTF-8'
            ) ?>
        </span>
    </div>
</div>
<?php endif; ?>

<?php if ($activeWebsitePromotion && $promotionBannerText !== ''): ?>
<div
    class="site-promotion-banner"
    data-promotion-id="<?= (int) ($activeWebsitePromotion['id'] ?? 0) ?>"
>
    <div class="site-promotion-banner-inner">
        <a
            class="site-promotion-banner-link"
            href="<?= htmlspecialchars($promotionBannerUrl, ENT_QUOTES, 'UTF-8') ?>"
        >
            <?= htmlspecialchars($promotionBannerText, ENT_QUOTES, 'UTF-8') ?>
        </a>

        <?php if (
            !empty($activeWebsitePromotion['show_countdown'])
            && $promotionBannerEndsAt !== ''
        ): ?>
            <span
                class="site-promotion-countdown"
                data-promotion-countdown
                data-ends-at="<?= htmlspecialchars($promotionBannerEndsAt, ENT_QUOTES, 'UTF-8') ?>"
                aria-label="Promotion time remaining"
            >
                <span class="site-promotion-countdown-label">
                    Ends in
                </span>
                <strong data-promotion-countdown-value>--:--:--</strong>
            </span>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<header class="site-header" id="site-header">

    <div class="site-header-inner">

        <a
            class="site-brand"
            href="<?= htmlspecialchars($siteUrl . '/', ENT_QUOTES, 'UTF-8') ?>"
            aria-label="Llama Scout home"
        >
            <?php if ($activeHeaderPin !== 'original'): ?>
                <span class="site-header-pin" aria-hidden="true">
                    <img class="site-header-pin-icon" alt="" src="/images/header-pins/<?= htmlspecialchars($activeHeaderPin, ENT_QUOTES, 'UTF-8') ?>.webp">
                    <img class="site-header-pin-wordmark llama-brand-logo--light" alt="" src="/images/header-pins/wordmark-green.svg">
                    <img class="site-header-pin-wordmark llama-brand-logo--dark" alt="" src="/images/header-pins/wordmark-white.svg">
                </span>
            <?php else: ?>
            <img
                class="llama-brand-logo--light"
                src="<?= htmlspecialchars(llama_brand_logo_dark_url(), ENT_QUOTES, 'UTF-8') ?>"
                alt="Llama Scout"
            >
            <img
                class="llama-brand-logo--dark"
                src="<?= htmlspecialchars(llama_brand_logo_light_url(), ENT_QUOTES, 'UTF-8') ?>"
                alt="Llama Scout"
            >
            <?php endif; ?>
        </a>


        <nav
            class="site-nav"
            id="site-navigation"
            aria-label="Main navigation"
        >

            <a href="<?= htmlspecialchars($siteUrl . '/', ENT_QUOTES, 'UTF-8') ?>">
                <?= llama_icon('map') ?>
                <span>Map</span>
            </a>

            <a href="<?= htmlspecialchars($siteUrl . '/field-guides', ENT_QUOTES, 'UTF-8') ?>">
                <?= llama_icon('compass') ?>
                <span>Guides</span>
            </a>

            <a href="<?= htmlspecialchars($siteUrl . '/about.php', ENT_QUOTES, 'UTF-8') ?>">
                <?= llama_icon('info-circle') ?>
                <span>About</span>
            </a>

            <a href="<?= htmlspecialchars($siteUrl . '/membership', ENT_QUOTES, 'UTF-8') ?>">
                <?= llama_icon('id') ?>
                <span>Membership</span>
            </a>

            <a href="<?= htmlspecialchars($siteUrl . '/shop.php', ENT_QUOTES, 'UTF-8') ?>">
                <?= llama_icon('shopping-bag') ?>
                <span>Shop</span>
            </a>

            <a
                class="site-cart-link"
                href="<?= htmlspecialchars($siteUrl . '/cart.php', ENT_QUOTES, 'UTF-8') ?>"
            >
                <?= llama_icon('shopping-cart') ?>
                <span>Cart</span>

                <?php if (shop_cart_count() > 0): ?>
                    <b class="site-cart-count">
                        <?= shop_cart_count() ?>
                    </b>
                <?php endif; ?>
            </a>

            <?php if ($user): ?>

                <a href="<?= htmlspecialchars($siteUrl . '/add-place.php', ENT_QUOTES, 'UTF-8') ?>">
                    <?= llama_icon('map-pin') ?>
                    <span>Add a Place</span>
                </a>

                <a href="<?= htmlspecialchars($accountUrl . '/', ENT_QUOTES, 'UTF-8') ?>">
                    <?= llama_icon('user') ?>
                    <span>Account</span>
                </a>

                <?php if ($canAccessAdmin): ?>
                    <a
                        class="site-nav-admin"
                        href="<?= htmlspecialchars($adminUrl . '/', ENT_QUOTES, 'UTF-8') ?>"
                    >
                        <?= llama_icon('shield') ?>
                        <span>Admin</span>
                    </a>
                <?php endif; ?>

            <?php else: ?>

                <a href="<?= htmlspecialchars($accountUrl . '/login.php', ENT_QUOTES, 'UTF-8') ?>">
                    <?= llama_icon('login') ?>
                    <span>Sign in</span>
                </a>

            <?php endif; ?>


            <button
                class="accessibility-button accessibility-button-desktop"
                type="button"
                id="accessibility-button"
                aria-controls="accessibility-panel"
                aria-expanded="false"
            >
                <?= llama_icon('accessible') ?>
                <span class="visually-hidden">Accessibility settings</span>
            </button>

        </nav>


        <div class="site-mobile-controls">

            <button
                class="accessibility-button accessibility-button-mobile"
                type="button"
                id="accessibility-button-mobile"
                aria-controls="accessibility-panel"
                aria-expanded="false"
            >
                <?= llama_icon('accessible') ?>
                <span class="visually-hidden">Accessibility settings</span>
            </button>

            <button
                class="site-menu-toggle"
                type="button"
                id="site-menu-toggle"
                aria-controls="site-navigation"
                aria-expanded="false"
                aria-label="Open menu"
            >
                <span class="site-menu-toggle-icon" aria-hidden="true">
                    <span></span>
                    <span></span>
                    <span></span>
                </span>

                <span class="visually-hidden" id="site-menu-toggle-label">
                    Open menu
                </span>
            </button>

        </div>

    </div>


    <div
        class="accessibility-panel"
        id="accessibility-panel"
        hidden
    >
        <div class="accessibility-panel-inner">

            <div class="accessibility-panel-heading">
                <h2>Accessibility</h2>

                <button
                    type="button"
                    class="accessibility-close"
                    id="accessibility-close"
                    aria-label="Close accessibility settings"
                >
                    <?= llama_icon('x') ?>
                </button>
            </div>


            <div class="accessibility-setting">
                <label for="theme-select">
                    <?= llama_icon('sun-moon') ?>
                    Appearance
                </label>

                <select id="theme-select">
                    <option value="system">Use device setting</option>
                    <option value="light">Light</option>
                    <option value="dark">Dark</option>
                </select>
            </div>


            <div class="accessibility-setting">
                <label for="font-size-select">
                    <?= llama_icon('text-size') ?>
                    Text size
                </label>

                <select id="font-size-select">
                    <option value="normal">Normal</option>
                    <option value="large">Large</option>
                    <option value="larger">Extra large</option>
                </select>
            </div>


            <div class="accessibility-setting accessibility-checkbox">
                <input type="checkbox" id="reduced-motion">

                <label for="reduced-motion">
                    <?= llama_icon('walk') ?>
                    Reduce motion
                </label>
            </div>

            <div class="accessibility-setting accessibility-checkbox">
                <input
                    type="checkbox"
                    id="focus-indicators"
                >

                <label for="focus-indicators">
                    <?= llama_icon('eye') ?>
                    Always show focus indicators
                </label>
            </div>

            <button
                type="button"
                class="accessibility-reset"
                id="accessibility-reset"
            >
                Reset accessibility settings
            </button>

        </div>
    </div>

</header>

<main class="site-main" id="main-content">

<script
    src="<?= htmlspecialchars($siteUrl . '/js/promotion-banner.js', ENT_QUOTES, 'UTF-8') ?>"
    defer
></script>
