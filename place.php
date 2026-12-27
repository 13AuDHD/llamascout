<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/compare-reports.php';
require_once __DIR__ . '/app/place-history-timeline.php';
require_once __DIR__ . '/app/place-campsites.php';
require_once __DIR__ . '/app/community-activity.php';

function place_h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function place_image_url(?string $src): string
{
    $src = trim((string) $src);

    if ($src === '') {
        return '';
    }

    if (preg_match('~^https?://~i', $src)) {
        return $src;
    }

    return '/' . ltrim($src, '/');
}

function place_yes_no(mixed $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }

    return (int) $value === 1
        ? 'Yes'
        : 'No';
}

function place_report_rating_item(
    string $label,
    mixed $value
): void {
    if ($value === null || $value === '') {
        return;
    }

    $rating = (int) $value;

    if ($rating < 1 || $rating > 5) {
        return;
    }
    ?>

    <div class="scout-report-item scout-report-rating-item">

        <div class="scout-rating-content">
            <span><?= place_h($label) ?></span>
            <strong><?= place_h($rating) ?>/5</strong>
        </div>

        <div
            class="scout-rating-dots"
            aria-label="<?= place_h($rating) ?> out of 5"
        >
            <?php for ($i = 1; $i <= 5; $i++): ?>
                <span
                    class="scout-rating-dot<?= $i <= $rating ? ' is-filled' : '' ?>"
                    aria-hidden="true"
                ></span>
            <?php endfor; ?>
        </div>

    </div>

    <?php
}

function place_report_item(
    string $label,
    mixed $value,
    ?string $icon = null
): void {
    if ($value === null || $value === '') {
        return;
    }
    ?>

    <div class="scout-report-item scout-report-value-item">

        <div class="scout-report-value-content">
            <span><?= place_h($label) ?></span>
            <strong><?= place_h($value) ?></strong>
        </div>

        <?php if ($icon): ?>
            <i aria-hidden="true">
                <?= llama_icon(
                    $icon,
                    [
                        'class' =>
                            'scout-report-value-icon',
                    ]
                ) ?>
            </i>
        <?php endif; ?>

    </div>

    <?php
}

$slug =
    trim(
        (string) (
            $_GET['slug']
            ?? ''
        )
    );

$user =
    current_user();

$userId =
    !empty(
        $user['id']
    )
        ? (int) $user['id']
        : 0;

$hasGlobalCompleteAccess =
    user_has_member_access(
        $userId > 0
            ? $userId
            : null
    );

$hasEarnedPlaceAccess =
    false;

$hasCompleteAccess =
    $hasGlobalCompleteAccess;

$place =
    null;

if ($slug !== '') {
    /*
     * One authorized Place presentation model for every viewer.
     * Place-level visibility is enforced inside the loader before the
     * structurally complete object is hydrated.
     */
    $place =
        place_presentation_by_slug(
            $slug
        );

    if (
        $place
        && !$hasGlobalCompleteAccess
        && $userId > 0
        && user_has_place_complete_access(
            (int) $place['id'],
            $userId
        )
    ) {
        $hasEarnedPlaceAccess =
            true;

        $hasCompleteAccess =
            true;
    }
}

if (!$place) {
    http_response_code(
        404
    );

    $pageTitle =
        'Place Not Found | Llama Scout';

    require
        __DIR__
        . '/partials/header.php';
    ?>

    <section class="place-not-found">
        <h1>Place not found</h1>

        <p>
            This place is unavailable or has not been published.
        </p>

        <p>
            <a href="/map.php">
                Return to the map
            </a>
        </p>
    </section>

    <?php

    require
        __DIR__
        . '/partials/footer.php';

    exit;
}

/*
 * Issue #41 access vocabulary.
 *
 * "Member" means a signed-in account. Complete Access is a separate
 * entitlement supplied globally or earned for this specific Place.
 */
$isLoggedIn =
    $userId > 0;

$placeReportCanViewCommunity =
    $hasCompleteAccess;

/*
 * The page itself was already authorized above. Load the complete published
 * Place record only as the server-side source for the canonical Scout Report.
 * The report renderer performs value-level access checks before emitting HTML.
 * Restricted Places still fail the authorized lookup above and never reach
 * this code for an unauthorized viewer.
 */
$placeReportSource =
    $place;

$isSaved =
    $userId > 0
        ? user_has_saved_place(
            $userId,
            (int) $place['id']
        )
        : false;

$reportError =
    null;

$reportSubmitted =
    isset(
        $_GET['reported']
    )
    && $_GET['reported'] === '1';

$reportOpen =
    isset(
        $_GET['report']
    )
    && $_GET['report'] === '1';

if (
    $_SERVER['REQUEST_METHOD']
    === 'POST'
) {
    if (
        isset(
            $_POST['saved_place_action']
        )
    ) {
        $action =
            (string) (
                $_POST['saved_place_action']
                ?? ''
            );

        $csrfToken =
            (string) (
                $_POST['csrf_token']
                ?? ''
            );

        if (
            $userId < 1
            || !in_array(
                $action,
                [
                    'save',
                    'remove',
                ],
                true
            )
            || !saved_places_verify_csrf(
                $csrfToken
            )
        ) {
            http_response_code(
                400
            );

            exit(
                'Invalid request.'
            );
        }

        if ($action === 'save') {
            save_place_for_user(
                $userId,
                (int) $place['id'],
                (string) $place['slug'],
                (string) $place['name']
            );
        } else {
            remove_saved_place_for_user(
                $userId,
                (int) $place['id']
            );
        }

        header(
            'Location: /place.php?slug='
            . rawurlencode(
                (string) $place['slug']
            ),
            true,
            303
        );

        exit;
    }

    if (
        isset(
            $_POST['place_report_action']
        )
    ) {
        $csrfToken =
            (string) (
                $_POST['csrf_token']
                ?? ''
            );

        $problemType =
            trim(
                (string) (
                    $_POST['problem_type']
                    ?? ''
                )
            );

        $reportDetails =
            trim(
                (string) (
                    $_POST['report_details']
                    ?? ''
                )
            );

        $reportTarget =
            trim(
                (string) (
                    $_POST['report_target']
                    ?? ''
                )
            );

        $reportTargetParts =
            explode(
                '|',
                $reportTarget
            );

        $reportTargetScope =
            trim(
                (string) (
                    $reportTargetParts[0]
                    ?? ''
                )
            );

        $reportTargetSource =
            trim(
                (string) (
                    $reportTargetParts[1]
                    ?? ''
                )
            );

        $reportTargetId =
            (int) (
                $reportTargetParts[2]
                ?? 0
            );

        $reportPhotoToken =
            trim(
                (string) (
                    $_POST['photo_stage_token']
                    ?? ''
                )
            );

        $reportPhotos =
            llama_photo_decode_form_photos(
                $_POST['photos_json']
                ?? '[]'
            );

        if (
            $userId < 1
            || !llama_contributor_can(
                db(),
                $userId,
                'report_problem'
            )
            || !place_report_verify_csrf(
                $csrfToken
            )
        ) {
            http_response_code(
                400
            );

            exit(
                'Invalid request.'
            );
        }

        try {
            submit_place_report(
                $userId,
                (int) $place['id'],
                $problemType,
                $reportDetails,
                $reportPhotoToken,
                $reportPhotos,
                $reportTargetScope,
                $reportTargetSource,
                $reportTargetId
            );

            header(
                'Location: /place.php?slug='
                . rawurlencode(
                    (string) $place['slug']
                )
                . '&reported=1#report-place',
                true,
                303
            );

            exit;
        } catch (
            InvalidArgumentException
            $exception
        ) {
            $reportError =
                $exception
                    ->getMessage();
        }
    }
}

$pageTitle =
    $place['name']
    . ' | Llama Scout';

$locationParts =
    array_filter(
        [
            $place['city']
                ?? null,

            $place['county']
                ?? null,

            $place['state']
                ?? null,
        ]
    );

$db =
    db();
require_once __DIR__ . '/app/resources.php';
// Resolve linked Facilities once using the authorized Place identity, before
// other presentation partials run. The map and cards share these exact rows.
$placeFacilities = llama_place_facilities($db, (int) $place['id']);


/*
 * Build the freshness data before the freshness partial renders.
 *
 * The freshness helper already handles check-ins, legacy field
 * verifications, and the original approved Place contribution.
 */
$placeFreshness =
    llama_place_freshness_summary(
        $db,
        (int) $place['id']
    );

$reportCompleteness = [
    'percent' => 0,
    'answered' => 0,
    'total' => 0,
];

try {
    $completionSourcePlace =
        $place;

    if ($completionSourcePlace) {
        $completionData =
            llama_place_report_data_from_current_place(
                $db,
                $completionSourcePlace
            );

        $completionPhotos =
            is_array(
                $completionSourcePlace['images']
                ?? null
            )
                ? count(
                    $completionSourcePlace['images']
                )
                : 0;

        /*
         * A live published Place has no permanent "Date visited."
         * That belongs to individual Scout reports, so exclude it
         * through the canonical completion engine rather than
         * changing the denominator after the calculation.
         */
        $reportCompleteness =
            llama_place_report_published_place_completion(
                $completionData, $completionPhotos
            );
    }
} catch (
    Throwable
    $exception
) {
    error_log(
        'Llama Scout report completeness error for Place #'
        . (int) $place['id']
        . ': '
        . $exception
            ->getMessage()
    );
}

$canCheckIn =
    $userId > 0
    && llama_contributor_can(
        $db,
        $userId,
        'check_in'
    )
    && llama_place_checkin_has_coordinates(
        $db,
        (int) $place['id']
    );

$canSuggestUpdate =
    $userId > 0
    && user_has_place_complete_access(
        (int) $place['id'],
        $userId
    )
    && llama_contributor_can(
        $db,
        $userId,
        'submit_update'
    );

$canReportProblem =
    $userId > 0
    && llama_contributor_can(
        $db,
        $userId,
        'report_problem'
    );

$placeHistoryTimeline =
    [];

try {
    $placeHistoryTimeline =
        llama_place_history_timeline(
            $db,
            (int) $place['id'],
            (string) $place['slug']
        );
} catch (
    Throwable
    $exception
) {
    error_log(
        'Llama Scout public Place history error: '
        . $exception
            ->getMessage()
    );
}

$galleryImages =
    [];

$heroImage =
    null;

$placePhotoPermissions =
    llama_place_photo_permissions(
        $place,
        $userId
    );

$canPreviewPlacePhotos =
    $placePhotoPermissions['can_preview'];

$canOpenPlaceGallery =
    $placePhotoPermissions['can_open'];

$gallerySourceImages =
    $hasCompleteAccess
        ? (
            $place['images']
            ?? []
        )
        : place_gallery_images(
            (int) $place['id']
        );

if (
    $canPreviewPlacePhotos
    && !empty($gallerySourceImages)
) {
    $galleryImages =
        array_values(
            array_filter(
                $gallerySourceImages,
                static fn (
                    array $image
                ): bool =>
                    trim(
                        (string) (
                            $image['src']
                            ?? ''
                        )
                    )
                    !== ''
            )
        );

    if ($hasCompleteAccess) {
        foreach (
            $galleryImages
            as $image
        ) {
            if (
                !empty(
                    $image['is_featured']
                )
            ) {
                $heroImage =
                    $image;

                break;
            }
        }

        $heroImage ??=
            $galleryImages[0]
            ?? null;
    }
}

if (
    !$heroImage
    && !empty($place['featured_image'])
) {
    $heroImage =
        $place['featured_image'];
}

$canonicalUrl =
    'https://llamascout.com/place.php?slug='
    . rawurlencode(
        (string) $place['slug']
    );

/*
 * LS-018 / LS-019:
 * Use the current editable Place Description for SEO and social metadata.
 * Legacy public_summary values no longer override current Place content.
 */
$pageDescription =
    trim(
        (string) (
            $place['description']
            ?? ''
        )
    );

if ($pageDescription === '') {
    $pageDescription =
        'Explore '
        . (string) $place['name']
        . ' on Llama Scout.';
}

$pageStyles = [
    'site/features/place-campsites.css',
    'site/features/place-weather-tabs.css',
    'site/features/operating-calendar.css',
    'site/features/place-linked-facilities.css',
    'resource-detail.css',
    'site/features/place-explorer-tabs.css',
    'contributor-attribution.css',
];

$pageSocialImage =
    '';

if ($heroImage) {
    $pageSocialImage =
        place_image_url(
            (string) (
                $heroImage['src']
                ?? ''
            )
        );

    if (
        $pageSocialImage !== ''
        && !str_starts_with(
            $pageSocialImage,
            'http://'
        )
        && !str_starts_with(
            $pageSocialImage,
            'https://'
        )
    ) {
        $pageSocialImage =
            'https://llamascout.com/'
            . ltrim(
                $pageSocialImage,
                '/'
            );
    }
}

// The same authorized rendering path serves a small seasonal fragment.
if (($_GET['fragment'] ?? '') === 'season') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    ob_start();
    require __DIR__ . '/partials/place/season-map.php';
    require __DIR__ . '/partials/place/season-content.php';
    $seasonHtml = ob_get_clean();
    echo json_encode(['ok'=>true, 'slug'=>(string)$place['slug'], 'html'=>$seasonHtml], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

require
    __DIR__
    . '/partials/header.php';
?>
<script src="/js/place-season-scope.js?v=<?= (int) filemtime(__DIR__ . '/js/place-season-scope.js') ?>"></script>

<article class="place-page">

    <?php
    require
        __DIR__
        . '/partials/place/hero.php';
    ?>

    <?php
    require
        __DIR__
        . '/partials/place/freshness.php';
    ?>

    <?php
    require
        __DIR__
        . '/partials/place/facts-weather-amenities.php';
    ?>

    <?php
    if ($canPreviewPlacePhotos && !$galleryImages) {
        require_once __DIR__ . '/app/contribution-presentation.php';
        $placePhotoFallback = llama_contribution_photo_url($db);
    }
    require __DIR__ . '/partials/place/gallery.php';
    ?>

    <?php require __DIR__ . '/partials/place/season-content.php'; ?>

    <?php
    require
        __DIR__
        . '/partials/place/history.php';
    ?>

    <div data-community-activity-mount aria-live="polite">
        <?php
        try {
            echo llama_community_activity_html(llama_community_activity($db,(int)$place['id'],null,$userId));
        } catch (Throwable $exception) {
            llama_log_caught_exception($exception,'place.community-activity');
        }
        ?>
    </div>

    <?php
    require
        __DIR__
        . '/partials/place/report-problem.php';
    ?>

</article>

<script src="/js/place-gallery.js?v=<?= (int) filemtime(__DIR__ . '/js/place-gallery.js') ?>"></script>
<script src="/js/place.js?v=<?= (int) filemtime(__DIR__ . '/js/place.js') ?>"></script>
<script src="/js/place-campsites.js?v=<?= (int) filemtime(__DIR__ . '/js/place-campsites.js') ?>"></script>
<script src="/js/place-report-seasons.js?v=<?= (int) filemtime(__DIR__ . '/js/place-report-seasons.js') ?>"></script>

<?php
require
    __DIR__
    . '/partials/footer.php';
?>
