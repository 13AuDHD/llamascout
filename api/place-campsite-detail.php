<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/place-campsites.php';
require_once dirname(__DIR__) . '/app/place-pricing.php';
require_once dirname(__DIR__) . '/app/site-visibility.php';
require_once dirname(__DIR__) . '/app/place-campsite-media.php';
require_once dirname(__DIR__) . '/app/place-map-features.php';
require_once dirname(__DIR__) . '/app/campsite-closure-display.php';
require_once dirname(__DIR__) . '/app/place-report.php';
require_once dirname(__DIR__) . '/app/place-report/scoped-warnings.php';
require_once dirname(__DIR__) . '/app/place-report/season-public.php';
require_once dirname(__DIR__) . '/app/place-report/site-booking.php';
require_once dirname(__DIR__) . '/app/community-activity.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function llama_place_campsite_detail_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Avoid transferring the same Site photograph repeatedly when an import
 * has created multiple image rows referencing the same asset.
 *
 * Distinct images remain untouched. Records aren't deleted or changed.
 */
function llama_place_campsite_detail_unique_images(array $images): array
{
    $unique = [];
    $seen = [];

    foreach ($images as $image) {
        if (!is_array($image)) {
            continue;
        }

        $src = trim((string) ($image['src'] ?? ''));
        if ($src === '') {
            continue;
        }

        // The same URL may occur with a different fragment or query ordering.
        // Ignore fragment identifiers, but preserve query parameters since they
        // can identify legitimately different image variants/assets.
        $withoutFragment = explode('#', $src, 2)[0];
        $key = strtolower($withoutFragment);

        if (isset($seen[$key])) {
            continue;
        }

        $seen[$key] = true;
        $unique[] = $image;
    }

    return $unique;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    llama_place_campsite_detail_json(['ok' => false, 'error' => 'Method not allowed.'], 405);
}

if (!is_string($_GET['slug'] ?? '') || !is_string($_GET['site'] ?? '')
    || !is_string($_GET['mode'] ?? '')) {
    llama_place_campsite_detail_json(['ok' => false, 'error' => 'Invalid Site request.'], 400);
}
$slug = trim((string) ($_GET['slug'] ?? ''));
$campsiteId = max(0, (int) ($_GET['site'] ?? 0));
if ($slug === '' || $campsiteId < 1) {
    llama_place_campsite_detail_json(['ok' => false, 'error' => 'A Place and Site are required.'], 400);
}

$publicPlace = place_public_by_slug($slug);
if (!$publicPlace) {
    llama_place_campsite_detail_json(['ok' => false, 'error' => 'Place not found.'], 404);
}

$placeId = (int) ($publicPlace['id'] ?? 0);
$user = current_user();
$userId = (int) ($user['id'] ?? 0);
$canRead = $userId > 0 && user_has_place_complete_access($placeId, $userId);
$mode = strtolower(trim((string) ($_GET['mode'] ?? '')));
if ($mode === 'estimate' && (!preg_match('/^[1-9][0-9]*$/D', $_GET['site'] ?? '')
    || filter_var($_GET['site'], FILTER_VALIDATE_INT) === false)) {
    llama_place_campsite_detail_json(['ok' => false, 'error' => 'Invalid Site ID.'], 400);
}

if (!in_array($mode, ['', 'media', 'report', 'history', 'estimate'], true)) {
    llama_place_campsite_detail_json(
        ['ok' => false, 'error' => 'Invalid Site detail mode.'],
        400
    );
}

try {
    $db = db();
    $site = llama_place_campsite($db, $placeId, $campsiteId);
    if (!$site) {
        llama_place_campsite_detail_json(['ok' => false, 'error' => 'Site not found.'], 404);
    }

    $restrictedSiteIds = $canRead ? [] : llama_site_restricted_visibility_ids($db, $placeId);
    if (!llama_site_can_read($publicPlace, $site, $canRead, $restrictedSiteIds)) {
        // Do not confirm that a restricted dispersed Site ID exists.
        llama_place_campsite_detail_json(['ok' => false, 'error' => 'Site not found.'], 404);
    }

    /*
     * Site media has its own access tier.
     *
     * A visible public Site may expose photo previews to Guests and allow any
     * signed-in Member to open those photos. Full Scout answers and immutable
     * history still require Complete Place access.
     */
    if ($mode === '' || $mode === 'media') {
        $images =
            llama_place_campsite_images(
                $db,
                $placeId,
                $campsiteId
            );

        $sitePayload =
            $canRead
                ? $site
                : [
                    'id' => (int) ($site['id'] ?? 0),
                    'display_name' => (string) ($site['display_name'] ?? ''),
                    'site_code' => (string) ($site['site_code'] ?? ''),
                    'site_name' => (string) ($site['site_name'] ?? ''),
                ];

        llama_place_campsite_detail_json([
            'ok' => true,
            'site' => $sitePayload,
            'images' =>
                llama_place_campsite_detail_unique_images(
                    $images
                ),
            'photo_access' => [
                'can_preview' => true,
                'can_open' => $userId > 0,
            ],
        ]);
    }

    if (!$canRead) {
        llama_place_campsite_detail_json(
            ['ok' => false, 'error' => 'Complete Place access is required.'],
            403
        );
    }

    // Authorized Site history is read directly from immutable approved reports.
    // This mode never changes the existing Site detail/report response shape.
    if ($mode === 'history') {
        $target = llama_report_verified_target(
            $db, $placeId, 'site', 'campsite_record', $campsiteId
        );
        $history = llama_scout_report_target_history(
            $db,
            $placeId,
            (string) $target['scope'],
            (string) $target['source'],
            (int) $target['id']
        );
        llama_place_campsite_detail_json([
            'ok' => true,
            'siteId' => $campsiteId,
            'reports' => $history,
        ]);
    }

    $place = place_member_by_slug($slug);
    if (!$place) {
        llama_place_campsite_detail_json(['ok' => false, 'error' => 'Place not found.'], 404);
    }

    // Estimation is an additional read mode of the same authorized Site
    // endpoint, not a separate access tier. Do not load media/history or
    // accept client-provided price, season, report or operating facts.
    if ($mode === 'estimate') {
        require_once dirname(__DIR__) . '/app/public-stay-estimate.php';
        try {
            $request = llama_stay_estimate_request($_GET);
        } catch (InvalidArgumentException $exception) {
            llama_place_campsite_detail_json(['ok' => false, 'error' => $exception->getMessage()], 400);
        }
        if ($request['arrival'] < llama_closure_local_today((string) ($place['state'] ?? ''))) {
            llama_place_campsite_detail_json(['ok' => false, 'error' => 'Select an arrival date today or later.'], 400);
        }
        if (llama_pricing_site_unit(array_replace($site, ['place_type' => $place['type'] ?? ''])) !== 'night') {
            llama_place_campsite_detail_json(['ok' => false, 'error' => 'Select an overnight Site.'], 400);
        }
        try {
            $estimate = llama_public_stay_estimate($db, $place, $site, $request);
        } catch (InvalidArgumentException $exception) {
            llama_log_caught_exception($exception, 'place.campsite.estimate', [
                'place_id' => $placeId, 'campsite_id' => $campsiteId,
            ]);
            llama_place_campsite_detail_json(['ok' => false, 'error' => 'This stay cannot be estimated from the published records.'], 422);
        }
        llama_place_campsite_detail_json(['ok' => true, 'estimate' => $estimate]);
    }

    $enriched = llama_campsite_closure_enrich($db, $placeId, [$site]);
    $site = $enriched[0] ?? $site;
    $placeClosure = llama_public_place_active_closure($db, $placeId);
    $site['place_verified_closed'] = $placeClosure !== null;
    if ($placeClosure !== null) {
        $site['is_closed'] = true;
        if (($site['operating_status'] ?? 'open') === 'open') {
            $site['operating_status'] = $placeClosure['status'];
            $site['closure_reason'] = $placeClosure['reason'];
            $site['closure_began'] = $placeClosure['closure_began'];
            $site['expected_reopening'] = $placeClosure['expected_reopening'];
            $site['closure_verified_at'] = $placeClosure['verified_at'];
        }
    }

    $currentModel =
        llama_place_report_current_answer_model_with_history(
            $db,
            $placeId,
            [
                'scope' =>
                    'site',

                'source' =>
                    'campsite_record',

                'id' =>
                    $campsiteId,
            ]
        );

    $currentAnswers =
        (array) (
            $currentModel['answers']
            ?? []
        );

    // Positive official RIDB reservability is a Site baseline fact.
    // Keep its source provenance and never overwrite a canonical Site answer.
    if (empty($currentAnswers['site_reservation_method']['recorded'])) {
        $normalBooking = llama_public_site_booking_methods(
            $db, $placeId, null, [$campsiteId]
        );
        if (($normalBooking[$campsiteId] ?? null) === 'reservable') {
            $field = llama_report_question('site_reservation_method');
            if (is_array($field)) {
                $currentAnswers['site_reservation_method'] =
                    llama_place_report_current_answer_envelope(
                        $field,
                        true,
                        'reservable',
                        [
                            'scope' => 'site',
                            'source' => 'campsite_record',
                            'id' => $campsiteId,
                        ],
                        [
                            'scope' => 'site',
                            'source' => 'campsite_record',
                            'id' => $campsiteId,
                            'origin_type' => 'campsite_baseline',
                            'imported' => true,
                            'provider' => 'Recreation.gov / RIDB',
                            'source_updated_at' => $site['source_updated_at'] ?? null,
                        ]
                    );
            }
        }
    }



    $seasonSpecificSources = [];
    $today = llama_closure_local_today((string) ($place['state'] ?? ''));
    $seasonState = llama_public_season_selection(
        $db, $placeId, $_GET['season'] ?? null, $today, $_GET['season_date'] ?? null
    );
    $activeSeason = $seasonState['selected'] ?? null;
    if (is_array($activeSeason)) {
        $seasonId = (int) $activeSeason['id'];
        $seasonalSite = llama_public_season_site_answers(
            $db, $placeId, $seasonId,
            (array) ($currentModel['target'] ?? []),
            $currentAnswers
        );
        $currentAnswers = $seasonalSite['answers'];
        $seasonSpecificSources = (array) ($seasonalSite['sources'] ?? []);
    }
    $schedule = llama_public_effective_site_schedule($db, $placeId, $seasonState, [$campsiteId], $today);
    $site['seasonal_operating_status'] = $schedule['statuses'][$campsiteId] ?? null;
    $booking = llama_public_site_booking_methods($db, $placeId,
        isset($schedule['season']['id']) ? (int) $schedule['season']['id'] : null, [$campsiteId]);
    $site['reservation_method'] = llama_season_effective_booking_method(
        $schedule['season'], $site['seasonal_operating_status'], $booking[$campsiteId] ?? null,
        !empty($site['is_closed'])
    );



    $effectiveValues =
        llama_place_report_current_answer_values(
            $currentAnswers,
            'effective'
        );

    // One canonical report projection for Site and mapped Facility. The
    // report_inapplicable_keys list also prevents legacy client fallback.
    // Keep raw effective answers privately for the separate warning engine.
    $projection = llama_public_scoped_report_projection(
        $currentAnswers,
        ['scope' => 'site', 'source' => 'campsite_record', 'id' => $campsiteId],
        (string) ($place['type'] ?? $publicPlace['type'] ?? ''),
        array_replace(llama_report_answer_sources($db, $currentAnswers), $seasonSpecificSources)
    );
    $ratings = [];
    try {
        $ratings = llama_report_community_ratings_for_verified_target(
            $db, $placeId, $currentModel['target'], llama_place_report_rating_scale_version()
        );
    } catch (Throwable $exception) {
        llama_log_caught_exception($exception, 'scout-report.site-community-ratings');
    }
    // Current published carrier answers still support a calculated score
    // when the optional ledger has no eligible history or cannot be read.
    $calculatedCellRating = null;
    $projection = llama_report_apply_community_rating_projection(
        $projection, $ratings, $seasonSpecificSources, $calculatedCellRating
    );
    $site = array_replace($site, $projection);

    // This runs only after Complete Place access and exact Site visibility checks.
    // Do not let optional activity history prevent loading the Site report.
    try {
        $site['community_activity_html'] = llama_community_activity_html(
            llama_community_activity($db,$placeId,$campsiteId,$userId,$canRead)
        );
    } catch (Throwable $exception) {
        llama_log_caught_exception($exception,'scout-report.site-community-activity');
    }

    $site['report_warnings'] =
        llama_scoped_report_quick_warnings(
            $effectiveValues, (string) ($place['type'] ?? $publicPlace['type'] ?? ''), $calculatedCellRating
        );

    [$rateDoc, $rateDate] = llama_pricing_public_night(
        llama_pricing_document($db, $place), $activeSeason, $_GET['season'] ?? null, $seasonState['preview_date']
    );
    // Only Complete Access reaches this report response. Include inherited
    // Place requirements and this Site's exceptions, never other Site IDs.
    $site['reservation_requirements'] = llama_reservation_public_requirements(
        $rateDoc, $seasonState['seasons'] ?? [], $campsiteId
    );
    $site['summary'] = llama_place_campsite_summary($site);
    $site = llama_pricing_enrich_sites($db, $place, [$site], $rateDoc, $rateDate, true)[0];
    require_once dirname(__DIR__) . '/app/public-fee-details.php';
    $site['fee_details'] = llama_public_fee_details($rateDoc,
        llama_public_fee_site_values($currentAnswers,$effectiveValues),
        $campsiteId, $rateDoc['_season_id'] ?? null, $site['_fee_vehicle_amount'] ?? null);
    unset($site['_fee_vehicle_amount']);
    // Capability describes the supported estimator scope, not availability.
    // Closed overnight Sites can still be evaluated for future dates.
    $site['stay_estimate_available'] = llama_pricing_site_unit(
        array_replace($site, ['place_type' => $place['type'] ?? ''])
    ) === 'night';

    llama_place_campsite_detail_json([
        'ok' => true,
        'site' => $site,
        'images' => [],
    ]);
} catch (Throwable $exception) {
    llama_log_caught_exception($exception, 'place.campsite.detail.api', [
        'place_id' => $placeId,
        'campsite_id' => $campsiteId,
        'user_id' => $userId,
    ]);
    llama_place_campsite_detail_json([
        'ok' => false,
        'error' => 'Site details could not be loaded.',
    ], 500);
}
