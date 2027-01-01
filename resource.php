<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/resources.php';
require_once __DIR__ . '/app/resource-report-current-read.php';
require_once __DIR__ . '/app/contribution-presentation.php';

$slug =
    trim(
        (string) (
            $_GET['slug']
            ?? ''
        )
    );

// An archived preview is an admin-only, read-only view. The normal slug
// route and every public discovery reader continue to require active records.
$archivedPreview = ($_GET['archived_preview'] ?? '') === '1';
if ($archivedPreview) {
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Referrer-Policy: no-referrer');
    moderation_require_admin();
    if (!in_array(($_SERVER['REQUEST_METHOD'] ?? 'GET'), ['GET', 'HEAD'], true)) {
        http_response_code(405);
        exit;
    }
    $previewId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $resource = $previewId ? (llama_resources(db(), $previewId, false)[0] ?? []) : [];
    if (!$resource || (int) $resource['is_active'] !== 0) {
        http_response_code(404);
        exit('Archived Resource not found.');
    }
} else {
    $resource = $slug !== '' ? llama_resource_by_slug(db(), $slug) : [];
}

// Facilities are visible only when their Parent Place is viewable.
$facilityParent = null;
if ($resource && (int) ($resource['parent_place_id'] ?? 0) > 0 && $archivedPreview) {
    // An administrator may preview an archived child even if its Parent Place
    // is also archived; the regular public Parent Place guard below is unchanged.
    $parentLookup = db()->prepare('SELECT id, name, slug FROM places WHERE id = ? LIMIT 1');
    $parentLookup->execute([(int) $resource['parent_place_id']]);
    $facilityParent = $parentLookup->fetch(PDO::FETCH_ASSOC) ?: null;
} elseif ($resource && (int) ($resource['parent_place_id'] ?? 0) > 0) {
    $parentLookup = db()->prepare('SELECT slug FROM places WHERE id = ?
        AND status IN ("active", "featured") LIMIT 1');
    $parentLookup->execute([(int) $resource['parent_place_id']]);
    $parentSlug = (string) ($parentLookup->fetchColumn() ?: '');
    $facilityParent = $parentSlug !== '' ? place_presentation_by_slug($parentSlug) : null;
    if (!$facilityParent || (int) $facilityParent['id'] !== (int) $resource['parent_place_id']) {
        $resource = [];
    }
}
$isFacility = $facilityParent !== null;
$inline = !$archivedPreview && ($_GET['inline'] ?? '') === '1';
$parentResourceUrl = $isFacility
    ? ($archivedPreview
        ? 'https://admin.llamascout.com/place.php?id=' . (int) $facilityParent['id']
        : '/place.php?slug=' . rawurlencode((string) $facilityParent['slug']))
    : '';
if ($inline) {
    header('Cache-Control: private, no-store');
    header('Content-Type: text/html; charset=UTF-8');
    // A fragment is available only for the authorized, exact Parent Place.
    if (!$resource || !$isFacility
        || !hash_equals((string) $facilityParent['slug'], (string) ($_GET['parent'] ?? ''))) {
        http_response_code(404);
        exit;
    }
} elseif ($resource && $isFacility && !$archivedPreview) {
    header('Location: /place.php?slug=' . rawurlencode((string) $facilityParent['slug'])
        . '&resource=' . rawurlencode((string) $resource['slug']), true, 302);
    exit;
}

if (!$resource) {
    http_response_code(404);

    $pageTitle =
        'Resource not found | Llama Scout';

    $pageDescription =
        'The requested Llama Scout Resource could not be found.';

    require __DIR__ . '/partials/header.php';
    ?>
    <main class="resource-not-found">
        <div class="place-detail-container">
            <p class="place-detail-eyebrow">Resource</p>
            <h1>Resource not found</h1>
            <p>
                This Resource may have moved, closed, or changed its URL.
            </p>
            <a class="resource-link-button" href="/map.php">
                Explore the map
            </a>
        </div>
    </main>
    <?php
    require __DIR__ . '/partials/footer.php';
    exit;
}

$resourceId =
    (int) (
        $resource['id']
        ?? 0
    );

// TEMPORARY inventory-cleanup shortcut (issue #485).
// Standalone Resource only; platform Owner inherits Admin in user_has_role.
// Remove this block and the matching hero form when cleanup is complete.
$quickArchiveViewer = !$isFacility && !$inline && !$archivedPreview ? current_user() : null;
$quickArchiveActorId = (int) ($quickArchiveViewer['id'] ?? 0);
$canQuickArchive = !$isFacility && !$inline
    && (int) ($resource['parent_place_id'] ?? 0) === 0
    && $quickArchiveActorId > 0 && user_has_role('admin', $quickArchiveActorId)
    && !$archivedPreview;
$quickArchiveError = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['resource_action'] ?? '') === 'quick_archive') {
    if (!$canQuickArchive) {
        http_response_code(403);
        exit('Permission denied.');
    }
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !moderation_verify_csrf($token)) {
        http_response_code(403);
        $quickArchiveError = 'Your session token expired. Reload and try again.';
    } else {
        try {
            require_once __DIR__ . '/app/admin-resources.php';
            // The ID comes from the active Resource resolved by this page,
            // never from an independent posted target or a client redirect.
            admin_resource_deactivate(db(), $quickArchiveActorId, $resourceId);
            header('Location: /map.php', true, 303);
            exit;
        } catch (Throwable $exception) {
            llama_log_caught_exception($exception, 'resource.quick_archive', ['resource_id' => $resourceId]);
            http_response_code(500);
            $quickArchiveError = 'Resource could not be archived. Try again.';
        }
    }
}


$images =
    llama_resource_images(
        db(),
        $resourceId
    );

$heroImage =
    $images[0]
    ?? [];

// Display-only fallback: never create a gallery row or count the stock photo.
if (trim((string) ($heroImage['src'] ?? '')) === '') {
    $heroImage = [
        'src' => llama_contribution_photo_url(db()),
        'alt_text' => 'Llama Scout default image',
    ];
}

$services =
    array_values(
        array_filter(
            (array) (
                $resource['services']
                ?? []
            ),
            static fn (mixed $service): bool =>
                is_array($service)
        )
    );

$locationParts =
    array_values(
        array_filter([
            trim(
                (string) (
                    $resource['city']
                    ?? ''
                )
            ),
            trim(
                (string) (
                    $resource['state_region']
                    ?? ''
                )
            ),
        ])
    );

$addressParts =
    array_values(
        array_filter([
            trim(
                (string) (
                    $resource['street_address']
                    ?? ''
                )
            ),
            implode(
                ', ',
                $locationParts
            ),
            trim(
                (string) (
                    $resource['postal_code']
                    ?? ''
                )
            ),
        ])
    );

$typeLabel =
    (string) (
        $resource['resource_type_label']
        ?? llama_resource_type_label(
            $resource['resource_type']
            ?? ''
        )
    );

$statusKey =
    (string) (
        $resource['status']
        ?? 'unknown'
    );

$statusLabel =
    llama_resource_statuses()[$statusKey]
    ?? ucfirst(
        str_replace(
            '_',
            ' ',
            $statusKey
        )
    );

$canonicalUrl =
    'https://llamascout.com/resource.php?slug='
    . rawurlencode(
        (string) (
            $resource['slug']
            ?? $slug
        )
    );

$pageTitle =
    (string) $resource['name']
    . ' | Llama Scout Resource';

$pageDescription =
    trim(
        (string) (
            $resource['notes']
            ?? ''
        )
    );

if ($pageDescription === '') {
    $serviceLabels =
        array_values(
            array_filter(
                array_map(
                    static fn (array $service): string =>
                        trim(
                            (string) (
                                $service['service_type_label']
                                ?? ''
                            )
                        ),
                    $services
                )
            )
        );

    $pageDescription =
        (string) $resource['name']
        . ' on Llama Scout'
        . (
            $serviceLabels
                ? ': '
                    . implode(
                        ', ',
                        $serviceLabels
                    )
                : '.'
        );
}

if (!empty($heroImage['src'])) {
    $pageSocialImage =
        llama_resource_image_url(
            $heroImage['src']
        );

    if (
        $pageSocialImage !== ''
        && !preg_match(
            '/^https?:\/\//i',
            $pageSocialImage
        )
    ) {
        $pageSocialImage =
            'https://llamascout.com'
            . $pageSocialImage;
    }
}

$latitude =
    isset($resource['latitude'])
        ? (float) $resource['latitude']
        : null;

$longitude =
    isset($resource['longitude'])
        ? (float) $resource['longitude']
        : null;

// Do not disclose coordinates through a child when its Parent Place does not
// expose exact coordinates to this viewer.
if ($inline && (($facilityParent['coordinate_status'] ?? 'missing') === 'missing'
    || !isset($facilityParent['latitude'], $facilityParent['longitude']))) {
    $latitude = $longitude = null;
}
$coordinates = $latitude !== null && $longitude !== null
    ? $latitude . ',' . $longitude
    : '';
$googleDirectionsUrl = $coordinates !== ''
    ? 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($coordinates)
    : '';
$appleDirectionsUrl = $coordinates !== ''
    ? 'https://maps.apple.com/directions?destination=' . rawurlencode($coordinates) . '&mode=driving'
    : '';
$onxMapUrl = 'https://webmap.onxmaps.com/offroad/';
$phoneRaw = trim((string) ($resource['phone'] ?? ''));
$phoneDigits = preg_replace('/\D+/', '', $phoneRaw) ?? '';
$phoneNational = strlen($phoneDigits) === 11 && $phoneDigits[0] === '1'
    ? substr($phoneDigits, 1)
    : $phoneDigits;
$phoneDisplay = strlen($phoneNational) === 10
    ? '(' . substr($phoneNational, 0, 3) . ')' . substr($phoneNational, 3, 3) . '-' . substr($phoneNational, 6)
    : $phoneRaw;
$phoneHref = preg_replace('/[^0-9+]/', '', $phoneRaw) ?? '';

$sourceDateRaw =
    trim(
        (string) (
            $resource['verified_at']
            ?? $resource['source_updated_at']
            ?? ''
        )
    );

$sourceDateLabel = '';

if ($sourceDateRaw !== '') {
    try {
        $sourceDateLabel =
            (new DateTimeImmutable($sourceDateRaw))
                ->format('M j, Y');
    } catch (Throwable) {
        $sourceDateLabel = '';
    }
}

if ($archivedPreview) {
    // Render the public Resource detail using its normal styles, without the
    // public navigation, promotions, analytics or place-map requests.
    require_once __DIR__ . '/app/page-styles.php';
    $previewStyles = array_merge(['site.css'], llama_page_styles('/resource.php'));
    ?>
    <!doctype html>
    <html lang="en" data-site-shell="public"><head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow, noarchive">
        <title><?= htmlspecialchars($pageTitle . ' | Archived preview', ENT_QUOTES, 'UTF-8') ?></title>
        <script src="/js/theme-preference.js"></script>
        <?php foreach ($previewStyles as $style): ?>
            <link rel="stylesheet" href="/css/<?= htmlspecialchars($style, ENT_QUOTES, 'UTF-8') ?>">
        <?php endforeach; ?>
    </head><body>
    <main id="main-content">
    <?php
} elseif (!$inline) {
    require __DIR__ . '/partials/header.php';
}
$inlineViewer = $inline ? current_user() : null;
$inlinePhotoPermissions = $inline
    ? llama_place_photo_permissions($facilityParent, (int) ($inlineViewer['id'] ?? 0))
    : ['can_open' => true, 'can_preview' => true];
?>

<article class="resource-page<?= $isFacility ? ' is-facility' : '' ?>">

<?php if ($inline): ?>
<header class="resource-inline-heading">
    <div>
        <p class="place-detail-eyebrow">Resource · <?= htmlspecialchars($typeLabel, ENT_QUOTES, 'UTF-8') ?></p>
        <h3><?= htmlspecialchars((string) $resource['name'], ENT_QUOTES, 'UTF-8') ?></h3>
        <p><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></p>
    </div>
    <a class="resource-link-button" href="/resource-contribution.php?resource_id=<?= $resourceId ?>">Update Resource</a>
</header>
<?php else: ?>
<header class="place-detail-hero<?= $heroImage ? ' has-image' : ' no-image' ?>">

    <?php if ($heroImage): ?>
        <img
            class="place-detail-hero-image"
            src="<?= htmlspecialchars(
                llama_resource_image_url(
                    $heroImage['src']
                    ?? ''
                ),
                ENT_QUOTES,
                'UTF-8'
            ) ?>"
            alt="<?= htmlspecialchars(
                (string) (
                    $heroImage['alt_text']
                    ?? $resource['name']
                    ?? 'Resource'
                ),
                ENT_QUOTES,
                'UTF-8'
            ) ?>"
        >
    <?php endif; ?>

    <div class="place-detail-hero-shade" aria-hidden="true"></div>

    <div class="place-detail-hero-inner">

        <a class="place-detail-back" href="<?= $archivedPreview
            ? 'https://admin.llamascout.com/resources.php?archived=1'
            : ($isFacility ? htmlspecialchars($parentResourceUrl, ENT_QUOTES, 'UTF-8') : '/map.php') ?>">
            <i aria-hidden="true"><?= llama_icon('arrow-left') ?></i>
            <?= $archivedPreview ? 'Back to Archived Resources' : ($isFacility ? 'Back to Parent Place' : 'Explore Map') ?>
        </a>

        <div class="place-detail-hero-content">

            <div class="place-detail-title-block">
                <?php if ($archivedPreview): ?>
                    <p class="place-detail-eyebrow">Archived Resource · Admin preview only</p>
                <?php endif; ?>

                <p class="place-detail-eyebrow">
                    Resource · <?= htmlspecialchars(
                        $typeLabel,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </p>

                <h1><?= htmlspecialchars(
                    (string) $resource['name'],
                    ENT_QUOTES,
                    'UTF-8'
                ) ?></h1>

                <?php if ($isFacility): ?>
                    <p class="place-detail-location">
                        Inside <a href="<?= htmlspecialchars($parentResourceUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(
                            (string) $facilityParent['name'], ENT_QUOTES, 'UTF-8'
                        ) ?></a>
                    </p>
                <?php endif; ?>

                <?php if ($locationParts): ?>
                    <p class="place-detail-location">
                        <i aria-hidden="true"><?= llama_icon('map-pin') ?></i>
                        <?= htmlspecialchars(
                            implode(', ', $locationParts),
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>
                    </p>
                <?php endif; ?>

                <div class="resource-hero-pills">

                    <span class="resource-status-pill is-<?= htmlspecialchars(
                        $statusKey,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>">
                        <?= htmlspecialchars(
                            $statusLabel,
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>
                    </span>

                    <?php foreach (
                        array_slice($services, 0, 5)
                        as $service
                    ): ?>
                        <span>
                            <?= htmlspecialchars(
                                (string) (
                                    $service['service_type_label']
                                    ?? ''
                                ),
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>
                        </span>
                    <?php endforeach; ?>

                </div>

            </div>

            <div class="place-detail-actions">
                <a class="place-detail-action-button" href="<?= $archivedPreview ? 'https://admin.llamascout.com/resources.php?id=' . $resourceId : '/resource-contribution.php?resource_id=' . $resourceId ?>">
                    <i aria-hidden="true"><?= llama_icon('edit') ?></i>
                    <?= $archivedPreview ? 'Manage Resource' : 'Update Resource' ?>
                </a>

                <?php if ($canQuickArchive): ?>
                    <?php /* TEMPORARY inventory-cleanup shortcut (issue #485). */ ?>
                    <form method="post"
                          action="/resource.php?slug=<?= rawurlencode((string) $resource['slug']) ?>"
                          onsubmit="return confirm('Archive this Resource? Its data will be retained and it can be restored in Admin.');">
                        <input type="hidden" name="resource_action" value="quick_archive">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(moderation_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <button type="submit" class="place-detail-action-button">
                            Archive Resource
                        </button>
                    </form>
                    <?php if ($quickArchiveError !== ''): ?>
                        <p role="alert"><?= htmlspecialchars($quickArchiveError, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if (!$archivedPreview && $coordinates !== ''): ?>
                    <button class="place-detail-action-button" type="button"
                            data-map-directions-open
                            aria-haspopup="dialog" aria-controls="map-directions-dialog">
                        <i aria-hidden="true"><?= llama_icon('current-location') ?></i>
                        Directions
                    </button>
                <?php endif; ?>

                <?php if ($phoneRaw !== ''): ?>
                    <a class="place-detail-action-button"
                       href="tel:<?= htmlspecialchars($phoneHref, ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($phoneDisplay, ENT_QUOTES, 'UTF-8') ?>
                    </a>
                <?php endif; ?>

                <?php if (!empty($resource['website_url'])): ?>
                    <a
                        class="place-detail-action-button"
                        href="<?= htmlspecialchars(
                            (string) $resource['website_url'],
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        Website
                    </a>
                <?php endif; ?>

            </div>

        </div>
    </div>
</header>
<?php endif; ?>

<div class="place-detail-container resource-detail-body">
<?php if (!$isFacility && !$archivedPreview): ?>
    <?php require __DIR__ . '/partials/resources/location-map.php'; ?>
<?php endif; ?>
<?php if ($archivedPreview): ?>
    <p class="resource-photo-credit">This resource is archived and not visible on the public map or active inventory. This preview does not restore it.</p>
<?php endif; ?>

<?php if (!$inline && ($heroImage['source_provider'] ?? '') === 'KartaView'): ?>
    <p class="resource-photo-credit">Nearby street view, not a verified Resource photo. <?= htmlspecialchars((string)($heroImage['caption'] ?? ''),ENT_QUOTES,'UTF-8') ?> · <a href="https://creativecommons.org/licenses/by-sa/4.0/">License</a> · <a href="<?= htmlspecialchars((string)$heroImage['source_url'],ENT_QUOTES,'UTF-8') ?>" target="_blank" rel="noopener noreferrer">View location on KartaView</a></p>
<?php endif; ?>
<?php if (!$inline && ($heroImage['source_provider'] ?? '') === 'Wikimedia Commons'
    && str_starts_with((string)($heroImage['source_url'] ?? ''),'https://commons.wikimedia.org/wiki/File:')): ?>
    <p class="resource-photo-credit">Hero photo: <a href="<?= htmlspecialchars($heroImage['source_url'],ENT_QUOTES,'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars((string)($heroImage['caption'] ?? 'Wikimedia Commons'),ENT_QUOTES,'UTF-8') ?></a> · Wikimedia Commons (display thumbnail)</p>
<?php endif; ?>

<section class="resource-detail-section">
    <div class="resource-section-heading">
        <p class="place-detail-eyebrow">Services</p>
        <h2>What you can get here</h2>
    </div>

    <div class="resource-service-grid">

    <?php foreach ($services as $service): ?>
        <?php
        $serviceStatusKey =
            (string) (
                $service['status']
                ?? 'unknown'
            );

        $serviceStatus =
            llama_resource_statuses()[
                $serviceStatusKey
            ]
            ?? ucfirst(
                str_replace(
                    '_',
                    ' ',
                    $serviceStatusKey
                )
            );

        $feeKey =
            (string) (
                $service['fee_status']
                ?? 'unknown'
            );

        $feeLabel =
            llama_resource_fee_statuses()[
                $feeKey
            ]
            ?? ucfirst($feeKey);
        ?>

        <article class="resource-service-card">

            <header>
                <div>
                    <p>Service</p>
                    <h3><?= htmlspecialchars(
                        (string) (
                            $service['service_type_label']
                            ?? 'Service'
                        ),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?></h3>
                </div>

                <span class="resource-service-status is-<?= htmlspecialchars(
                    $serviceStatusKey,
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>">
                    <?= htmlspecialchars(
                        $serviceStatus,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </span>
            </header>

            <dl class="resource-service-facts">

                <div>
                    <dt>Cost</dt>
                    <dd>
                        <?= htmlspecialchars(
                            (string) (
                                $service['fee_description']
                                ?: $feeLabel
                            ),
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>
                    </dd>
                </div>

                <?php if (!empty($service['access_notes'])): ?>
                <div>
                    <dt>Access</dt>
                    <dd><?= nl2br(
                        htmlspecialchars(
                            (string) $service['access_notes'],
                            ENT_QUOTES,
                            'UTF-8'
                        )
                    ) ?></dd>
                </div>
                <?php endif; ?>

                <?php if (!empty($service['notes'])): ?>
                <div>
                    <dt>Notes</dt>
                    <dd><?= nl2br(
                        htmlspecialchars(
                            (string) $service['notes'],
                            ENT_QUOTES,
                            'UTF-8'
                        )
                    ) ?></dd>
                </div>
                <?php endif; ?>

            </dl>

        </article>

    <?php endforeach; ?>

    </div>
</section>

<section class="resource-detail-section resource-info-grid">

    <article class="resource-info-card">
        <p class="place-detail-eyebrow">Location</p>
        <h2>Contact &amp; location</h2>

        <dl class="resource-info-list">

            <?php if ($isFacility): ?>
            <div>
                <dt>Parent Place</dt>
                <dd><a href="<?= htmlspecialchars($parentResourceUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(
                    (string) $facilityParent['name'], ENT_QUOTES, 'UTF-8'
                ) ?></a></dd>
            </div>
            <?php endif; ?>

            <?php
            $bulkAddressCredit = false;
            $postalCityCredit = false;
            $geographicCityCredit = false;
            try {
                $addressCreditStmt = db()->prepare('SELECT applied_fields,candidate FROM resource_address_enrichment WHERE resource_id=? AND latitude=? AND longitude=?');
                $addressCreditStmt->execute([$resourceId,$resource['latitude'],$resource['longitude']]);
                $addressRow=$addressCreditStmt->fetch(PDO::FETCH_ASSOC);
                $addressCredit=json_decode((string)($addressRow['applied_fields'] ?? ''),true);
                $lookup=json_decode((string)($addressRow['candidate'] ?? ''),true);
                $postal=$lookup['postal_city_v1'] ?? [];
                if (is_array($addressCredit) && !empty($postal['fields']['city']) && ($postal['fields']['city'] === ($resource['city'] ?? ''))) {
                    $postalCityCredit=($postal['source'] ?? '')==='postal_reference';
                    $geographicCityCredit=($postal['source'] ?? '')==='osm_locality';
                    if ($postalCityCredit || $geographicCityCredit) {
                        unset($addressCredit['city']);
                        if (isset($postal['fields']['postal_code'])) unset($addressCredit['postal_code']);
                    }
                }
                $bulkAddressCredit=is_array($addressCredit) && count($addressCredit)>0;
            } catch (PDOException $exception) {
                // Optional enrichment storage; existing Resources still render.
            }
            ?>
            <?php if ($addressParts): ?>
            <div>
                <dt>Address / location</dt>
                <dd><?= htmlspecialchars(
                    implode(', ', $addressParts),
                    ENT_QUOTES,
                    'UTF-8'
                ) ?><?php if ($bulkAddressCredit): ?> <small>Coordinate-derived address (approximate): <a href="https://www.geoapify.com/">Geoapify</a> / <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a></small><?php endif; ?><?php if ($postalCityCredit): ?> <small>City from ZIP reference: <a href="https://github.com/pseudosavant/usps-zip-codes">USPS ZIP Codes</a> / <a href="https://github.com/ReadyAPIs-com/curated-us-zips">Ready APIs</a> (<a href="https://simplemaps.com/data/us-zips">SimpleMaps</a>, <a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a>). Street address not verified.</small><?php endif; ?><?php if ($geographicCityCredit): ?> <small>Town is a geographic reference; use the map pin for directions. <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a></small><?php endif; ?></dd>
            </div>
            <?php endif; ?>

            <div>
                <dt>Who can use this Resource?</dt>
                <dd><?= htmlspecialchars(llama_resource_access_label($resource['access_policy'] ?? null), ENT_QUOTES, 'UTF-8') ?></dd>
            </div>

            <?php if (!empty($resource['hours_text'])): ?>
            <div>
                <dt>Hours</dt>
                <dd><?= htmlspecialchars(
                    (string) $resource['hours_text'],
                    ENT_QUOTES,
                    'UTF-8'
                ) ?></dd>
            </div>
            <?php endif; ?>

            <?php if ($phoneRaw !== ''): ?>
            <div>
                <dt>Phone</dt>
                <dd><?= htmlspecialchars($phoneDisplay, ENT_QUOTES, 'UTF-8') ?></dd>
            </div>
            <?php endif; ?>

            <?php if ($latitude !== null && $longitude !== null): ?>
            <div>
                <dt>GPS</dt>
                <dd>
                    <?= number_format($latitude, 6, '.', '') ?>,
                    <?= number_format($longitude, 6, '.', '') ?>
                </dd>
            </div>
            <?php endif; ?>

        </dl>
    </article>

    <article class="resource-info-card">
        <p class="place-detail-eyebrow">Details</p>
        <h2>Resource notes</h2>

        <?php if (!empty($resource['notes'])): ?>
            <p class="resource-notes">
                <?= nl2br(
                    htmlspecialchars(
                        (string) $resource['notes'],
                        ENT_QUOTES,
                        'UTF-8'
                    )
                ) ?>
            </p>
        <?php else: ?>
            <p class="resource-notes is-empty">
                No general Resource notes have been added yet.
            </p>
        <?php endif; ?>

        <?php if (
            !empty($resource['source_provider'])
            || $sourceDateLabel !== ''
        ): ?>
            <div class="resource-source">
                <?php if (!empty($resource['source_provider'])): ?>
                    <span>
                        <?php if (($resource['source_provider'] ?? '') === 'OpenStreetMap'): ?>
                            Imported from <a href="https://www.openstreetmap.org/copyright">© OpenStreetMap contributors</a> (ODbL).
                            <?= empty($resource['verified_at']) ? 'Not yet verified.' : 'Verification recorded.' ?>
                        <?php else: ?>
                        Source:
                        <?= htmlspecialchars(
                            (string) $resource['source_provider'],
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>
                        <?php endif; ?>
                    </span>
                <?php endif; ?>

                <?php if ($sourceDateLabel !== ''): ?>
                    <span>
                        <?= ($resource['source_provider'] ?? '') === 'OpenStreetMap'
                            ? (!empty($resource['verified_at']) ? 'Verified' : 'Source snapshot')
                            : 'Verified / updated' ?>
                        <?= htmlspecialchars(
                            $sourceDateLabel,
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>
                    </span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </article>

</section>

<?php
// This read-only projection preserves the Resource / linked-Facility target
// identity while deriving question labels, options, and answer states from the
// same shared manifest used by Add, Update, Admin, and moderation.
$resourceReportRead = llama_resource_report_read(db(), $resource);
$resourceReport = $resourceReportRead['projection'];
$experienceSections = [];
foreach ($resourceReport['groups'] as $group) {
    $rows = [];
    foreach ($group['answers'] as $answer) {
        // Only recorded, nonempty observations appear publicly. Unanswered
        // values remain available to Update/verification through the model.
        if (!$answer['recorded'] || $answer['value'] === []) {
            continue;
        }
        $rows[] = [
            'label' => $answer['label'],
            'value' => $answer['display_value'],
        ];
    }
    if ($rows) {
        $experienceSections[] = [
            'service' => $group['service_label'],
            'group' => $group['group_label'],
            'rows' => $rows,
        ];
    }
}
?>
<?php if ($experienceSections || $inline): ?>
<section class="resource-detail-section resource-experience-display">
    <div class="resource-section-heading">
        <p class="place-detail-eyebrow">Experience</p>
        <h2><?= $inline ? 'Scout Report' : 'Scout observations' ?></h2>
        <?php if (!$experienceSections): ?><p>No Scout observations have been reported for this Resource yet.</p><?php endif; ?>
    </div>
    <div class="resource-experience-display-grid">
        <?php foreach ($experienceSections as $section): ?>
            <article class="resource-info-card">
                <p class="place-detail-eyebrow"><?= htmlspecialchars($section['service'], ENT_QUOTES, 'UTF-8') ?></p>
                <h3><?= htmlspecialchars($section['group'], ENT_QUOTES, 'UTF-8') ?></h3>
                <dl class="resource-info-list">
                    <?php foreach ($section['rows'] as $row): ?>
                        <div>
                            <dt><?= htmlspecialchars($row['label'], ENT_QUOTES, 'UTF-8') ?></dt>
                            <dd><?= nl2br(htmlspecialchars($row['value'], ENT_QUOTES, 'UTF-8')) ?></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
            </article>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($images && !empty($inlinePhotoPermissions['can_preview'])): ?>
<section class="place-photo-gallery-section resource-photo-section">

    <div class="place-photo-gallery-heading">
        <div>
            <p class="place-detail-eyebrow">Photos</p>
            <h2>Resource gallery</h2>
        </div>

        <span>
            <?= count($images) ?>
            <?= count($images) === 1 ? 'photo' : 'photos' ?>
        </span>
    </div>

    <div
        class="place-photo-gallery"
        <?= !empty($inlinePhotoPermissions['can_open']) ? 'data-place-gallery' : '' ?>
    >
        <?php foreach ($images as $index => $image): ?>
            <?php if (!empty($inlinePhotoPermissions['can_open'])): ?>
            <button
                class="place-photo-thumb<?= !empty($image['is_featured']) ? ' is-featured' : '' ?>"
                type="button"
                data-gallery-open="<?= (int) $index ?>"
                <?php if (in_array(($image['source_provider'] ?? ''),['Wikimedia Commons','KartaView'],true)): ?>
                    data-photo-credit="<?= htmlspecialchars((string)($image['caption'] ?? 'Wikimedia Commons'),ENT_QUOTES,'UTF-8') ?>"
                <?php endif; ?>
                aria-label="Open Resource photo <?= (int) $index + 1 ?>"
            >
            <?php else: ?>
            <div class="place-photo-thumb">
            <?php endif; ?>
                <img
                    src="<?= htmlspecialchars(
                        llama_resource_image_url(
                            $image['src']
                            ?? ''
                        ),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                    alt="<?= htmlspecialchars(
                        (string) (
                            $image['alt_text']
                            ?? $resource['name']
                            ?? 'Resource'
                        ),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                    loading="lazy"
                >

                <?php if (!empty($image['is_featured'])): ?>
                    <span class="place-photo-featured-label">
                        Hero
                    </span>
                <?php endif; ?>
            <?php if (!empty($inlinePhotoPermissions['can_open'])): ?></button><?php else: ?></div><?php endif; ?>
        <?php endforeach; ?>
    </div>
    <?php foreach ($images as $index=>$image): ?>
        <?php if (($image['source_provider'] ?? '') === 'KartaView'): ?>
            <p class="resource-photo-credit">Photo <?= (int)$index+1 ?>: <?= htmlspecialchars((string)($image['caption'] ?? ''),ENT_QUOTES,'UTF-8') ?> · <a href="https://creativecommons.org/licenses/by-sa/4.0/">License</a> · <a href="<?= htmlspecialchars((string)$image['source_url'],ENT_QUOTES,'UTF-8') ?>" target="_blank" rel="noopener noreferrer">KartaView location</a></p>
        <?php endif; ?>
        <?php if (($image['source_provider'] ?? '') === 'Wikimedia Commons' && str_starts_with((string)($image['source_url'] ?? ''),'https://commons.wikimedia.org/wiki/File:')): ?>
            <p class="resource-photo-credit">Photo <?= (int)$index+1 ?>: <a href="<?= htmlspecialchars($image['source_url'],ENT_QUOTES,'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars((string)($image['caption'] ?? 'Wikimedia Commons'),ENT_QUOTES,'UTF-8') ?></a> · Wikimedia Commons (display thumbnail)</p>
        <?php endif; ?>
    <?php endforeach; ?>

</section>

<?php if (!$inline): ?>
<dialog
    class="place-gallery-lightbox"
    id="place-gallery-lightbox"
    aria-label="Resource photo viewer"
>
    <div class="place-gallery-lightbox-inner">
        <div class="place-gallery-lightbox-top">
            <span id="place-gallery-counter"></span>
            <button
                type="button"
                class="place-gallery-close"
                id="place-gallery-close"
                aria-label="Close photo viewer"
            >
                ×
            </button>
        </div>

        <div class="place-gallery-stage">
            <button
                type="button"
                class="place-gallery-arrow is-previous"
                id="place-gallery-previous"
                aria-label="Previous photo"
            >
                ‹
            </button>

            <img
                id="place-gallery-large-image"
                src=""
                alt=""
            >

            <button
                type="button"
                class="place-gallery-arrow is-next"
                id="place-gallery-next"
                aria-label="Next photo"
            >
                ›
            </button>
        </div>

        <p
            class="place-gallery-caption"
            id="place-gallery-caption"
        ></p>

        <div
            class="place-gallery-lightbox-thumbs"
            id="place-gallery-lightbox-thumbs"
        ></div>
    </div>
</dialog>
<?php endif; ?>
<?php endif; ?>

</div>

</article>

<?php if ($inline) exit; ?>
<?php if (!$archivedPreview && $coordinates !== ''): ?>
<?php
$directionsContext = 'resource';
$directionsCoordinates = $coordinates;
$directionsGoogleUrl = $googleDirectionsUrl;
$directionsAppleUrl = $appleDirectionsUrl;
$directionsOnxUrl = $onxMapUrl;
require __DIR__ . '/partials/map-directions-dialog.php';
?>
<?php endif; ?>

<script src="/js/place-gallery.js"></script>

<?php if ($archivedPreview): ?>
    </main></body></html>
<?php else: ?>
    <?php require __DIR__ . '/partials/footer.php'; ?>
<?php endif; ?>
