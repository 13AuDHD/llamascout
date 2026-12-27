<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/place-map.php';

$placeMapHasExactCoordinates =
    ($place['coordinate_status'] ?? 'missing') !== 'missing'
    && isset(
        $place['latitude'],
        $place['longitude']
    )
    && is_numeric(
        $place['latitude']
    )
    && is_numeric(
        $place['longitude']
    );

$placeMapLatitude =
    $placeMapHasExactCoordinates
        ? (float) $place['latitude']
        : null;

$placeMapLongitude =
    $placeMapHasExactCoordinates
        ? (float) $place['longitude']
        : null;

if (
    $placeMapLatitude === null
    || $placeMapLongitude === null
) {
    ?>
    <section class="place-map-section" aria-labelledby="place-map-heading">
        <div class="place-map-heading">
            <div>
                <p class="eyebrow">Map</p>
                <h2 id="place-map-heading">Location unavailable</h2>
            </div>
        </div>
        <p class="place-map-note">
            This Place does not have usable stored coordinates yet.
        </p>
    </section>
    <?php
    return;
}

// The Place lookup and coordinate visibility check above have already run.
$placeMarker = [
    'id' => (int) ($place['id'] ?? 0),
    'type' => (string) ($place['type'] ?? ''),
    'status' => (string) ($place['status'] ?? ''),
];
require_once dirname(__DIR__, 2) . '/app/camping-fee-map.php';
require_once dirname(__DIR__, 2) . '/app/map-partner-branding.php';
require_once dirname(__DIR__, 2) . '/app/closure-map-status.php';
foreach (['llama_camping_fee_enrich_map_places', 'llama_map_partner_branding', 'llama_closure_enrich_map_places'] as $enrichMarker) {
    try {
        // Use the authorized Place for enrichment; publish only marker metadata below.
        $placeMarker = $enrichMarker(db(), [array_merge($place, $placeMarker)])[0];
    } catch (Throwable $exception) {
        llama_log_caught_exception($exception, 'place.map.marker', ['place_id' => (int) ($place['id'] ?? 0)]);
    }
}
$placeMarker = array_intersect_key($placeMarker, array_flip([
    'type', 'status', 'is_featured', 'is_closed', 'operating_status',
    'camping_fee_status', 'map_partner',
]));
$placeMarker['is_saved'] = !empty($isSaved);

$placeMapHasLayerAccess =
    !empty(
        $hasCompleteAccess
    );

$placeMapCanEditAreas =
    $placeMapHasExactCoordinates
    && (int) ($userId ?? 0) > 0
    && llama_contributor_can(
        db(),
        (int) $userId,
        'field_report'
    );

$placeMapMaxZoom = 20;
$dispersedRoadSections=[];
$dispersedRoadToday=llama_closure_local_today((string)($place['state']??''));
$dispersedRoadView=['season_id'=>0,'place_closed'=>!empty($placeMarker['is_closed']),'place_open'=>false,'preview_name'=>null,'preview_id'=>0];
$dispersedRoadSeasons=[];$dispersedRoadPlaceFacts=[];
if ($placeMapHasLayerAccess && ($place['type']??'')==='dispersed-camping') {
    require_once dirname(__DIR__,2).'/app/place-dispersed-roads.php';
    try {
        $dispersedRoadSections=llama_dispersed_road_read(db(),(int)$place['id'])['sections'];
        if($dispersedRoadSections){
            require_once dirname(__DIR__,2).'/app/place-report/season-public.php';
            $roadPlaceId=(int)$place['id'];
            $roadSeasons=llama_seasons_for_place(db(),$roadPlaceId);
            // Initialize today's context first, so a preview lookup failure
            // never suppresses a current closure or linked section season.
            $dispersedRoadView['season_id']=(int)(llama_season_for_date($roadSeasons,$dispersedRoadToday)['id']??0);
            $dispersedRoadSeasons=array_values(array_filter($roadSeasons,static fn($s)=>llama_operating_calendar_has_dated_seasons([$s])));
            $dispersedRoadView=llama_road_map_season_preview($roadSeasons,llama_operating_calendar_facts(db(),$roadPlaceId),$_GET['season']??null,$dispersedRoadToday,!empty($placeMarker['is_closed']),llama_public_place_verified_closed(db(),$roadPlaceId));
            $dispersedRoadPlaceFacts=llama_road_place_popup_facts(db(),$roadPlaceId,(int)$dispersedRoadView['season_id']);
        }
    } catch (Throwable $exception) {
        llama_log_caught_exception($exception,'place.map.dispersed_road',['place_id'=>(int)$place['id']]);
    }
}

$placeMapIsScopedContributor =
    $placeMapHasLayerAccess
    && empty(
        $hasGlobalCompleteAccess
    )
    && !empty(
        $hasEarnedPlaceAccess
    );

$placeMapTiles =
    $placeMapHasLayerAccess
        ? llama_place_map_member_tiles()
        : [
            'available' => false,
            'light' => '',
            'dark' => '',
        ];

$placeMapCellApi =
    '/api/place-cell-coverage.php?slug='
    . rawurlencode(
        (string) (
            $place['slug']
            ?? ''
        )
    );

$placeMapFeaturesApi =
    (
        $placeMapHasLayerAccess
            ? '/api/place-map-features.php?slug='
            : '/api/place-map-public-areas.php?slug='
    )
    . rawurlencode(
        (string) (
            $place['slug']
            ?? ''
        )
    );

$placeExplorerCategory = in_array(
    (string) ($place['type'] ?? ''),
    [
        'developed-campground', 'dispersed-camping', 'camping-area',
        'rv-park-resort', 'membership-host', 'private-property', 'fairgrounds',
    ],
    true
) ? 'camping' : (
    in_array(
        (string) ($place['type'] ?? ''),
        [
            'rest-area', 'public-parking', 'travel-center', 'truck-stop',
            'retail-parking', 'restaurant-parking', 'casino-parking',
            'hospital-parking', 'medical-office-parking', 'church-parking', 'street-parking',
            'other-parking', 'vehicle-pulloff',
        ],
        true
    ) ? 'parking' : 'other'
);
$placeExplorerPhoto = !empty($heroImage['src'])
    ? place_image_url((string) $heroImage['src'])
    : '';
$placeExplorerSiteCount = 0;
if ($placeMapHasLayerAccess) {
    try {
        $countQuery = db()->prepare(
            'SELECT COUNT(*) FROM place_campsites WHERE place_id = ? AND is_active = 1'
        );
        $countQuery->execute([(int) ($place['id'] ?? 0)]);
        $placeExplorerSiteCount = (int) $countQuery->fetchColumn();
    } catch (Throwable $exception) {
        llama_log_caught_exception($exception, 'place.explorer.site_count', [
            'place_id' => (int) ($place['id'] ?? 0),
        ]);
    }
}

$placeMapEditorUrl =
    (user_is_admin((int) ($userId ?? 0))
        ? '/place-map-editor.php?slug='
        : '/map-contribute.php?slug=')
    . rawurlencode(
        (string) (
            $place['slug']
            ?? ''
        )
    );
?>

<link
    rel="stylesheet"
    href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
>

<link rel="stylesheet" href="/css/map-markers.css?v=<?= (int) filemtime(dirname(__DIR__, 2) . '/css/map-markers.css') ?>">
<link rel="stylesheet" href="/css/site/features/place-map-site-popup.css?v=<?= (int) filemtime(dirname(__DIR__, 2) . '/css/site/features/place-map-site-popup.css') ?>">
<?php if ($dispersedRoadSections): ?>
<link rel="stylesheet" href="/css/site/features/road-map-popup.css?v=<?= (int) filemtime(dirname(__DIR__, 2) . '/css/site/features/road-map-popup.css') ?>">
<?php endif; ?>
<link rel="stylesheet" href="/css/site/features/place-explorer.css">

<section
    class="place-map-section"
    aria-labelledby="place-map-heading"
>
    <div class="place-map-heading">
        <div>
            <p class="eyebrow">
                Map
            </p>

            <h2 id="place-map-heading">
                Explore around this Place
            </h2>
        </div>

        <div class="place-map-heading-actions">
            <span class="place-map-precision">
                Stored Place location<?= ($place['coordinate_status'] ?? '') === 'unverified'
                    ? ' · Verification pending'
                    : '' ?>
            </span>

            <?php if ($placeMapCanEditAreas): ?>
                <a
                    class="place-map-edit-areas"
                    href="<?= place_h(
                        $placeMapEditorUrl
                    ) ?>"
                >
                    <?= llama_icon(
                        'edit'
                    ) ?>

                    <?= user_is_admin((int) ($userId ?? 0))
                        ? 'Edit map'
                        : 'Propose a boundary' ?>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($dispersedRoadSections): ?>
        <p class="place-map-precision">Road colors: green scheduled open, red closed, gray unknown. Check current road conditions and camping rules separately.</p>
    <?php endif; ?>
    <?php if ($dispersedRoadSections && $dispersedRoadSeasons): ?>
        <form class="scout-report-season-picker" method="get" action="/place.php#place-map-heading">
            <input type="hidden" name="slug" value="<?= place_h($place['slug']) ?>">
            <?php foreach (['site','calendar_year'] as $roadParam): ?>
                <?php if (isset($_GET[$roadParam]) && is_string($_GET[$roadParam]) && preg_match('/^\d{1,10}$/D',$_GET[$roadParam])): ?>
                    <input type="hidden" name="<?= place_h($roadParam) ?>" value="<?= place_h($_GET[$roadParam]) ?>">
                <?php endif; ?>
            <?php endforeach; ?>
            <label for="road-map-season"><strong>Road map season</strong></label>
            <div class="scout-report-season-inputs">
                <select id="road-map-season" name="season">
                    <option value="0" <?= $dispersedRoadView['preview_id']===0?'selected':'' ?>>Current schedule</option>
                    <?php foreach($dispersedRoadSeasons as $roadSeason): ?>
                        <option value="<?= (int)$roadSeason['id'] ?>" <?= $dispersedRoadView['preview_id']===(int)$roadSeason['id']?'selected':'' ?>><?= place_h($roadSeason['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit">View season</button>
            </div>
            <?php if ($dispersedRoadView['preview_name']!==null): ?>
                <small>Previewing <?= place_h($dispersedRoadView['preview_name']) ?>. Active verified closures and additional section closures still apply. The Place pin shows current status.</small>
            <?php endif; ?>
        </form>
    <?php endif; ?>

    <div
        class="map-card place-map-card"
        data-map-member="<?= $placeMapHasLayerAccess ? '1' : '0' ?>"
        data-explorer-name="<?= place_h((string) ($place['name'] ?? '')) ?>"
        data-explorer-category="<?= place_h($placeExplorerCategory) ?>"
        data-explorer-photo="<?= place_h($placeExplorerPhoto) ?>"
        data-explorer-site-count="<?= $placeExplorerSiteCount ?>"
        data-map-scoped="<?= $placeMapIsScopedContributor ? '1' : '0' ?>"
        data-map-light-tile="<?= place_h(
            (string) (
                $placeMapTiles['light']
                ?? ''
            )
        ) ?>"
        data-map-dark-tile="<?= place_h(
            (string) (
                $placeMapTiles['dark']
                ?? ''
            )
        ) ?>"
        data-place-cell-api="<?= place_h(
            $placeMapCellApi
        ) ?>"
        data-place-map-features-api="<?= place_h(
            $placeMapFeaturesApi
        ) ?>"
    >
        <?php foreach (($placeMapHasExactCoordinates ? ($placeFacilities ?? []) : []) as $linkedFacility): ?>
            <?php if (empty($linkedFacility['has_coordinates'])) continue; ?>
            <?php
            $linkedFacilityId = (int) $linkedFacility['id'];
            $linkedFacilityPhoto = trim((string) ($linkedFacility['featured_image']['src'] ?? ''));
            if ($linkedFacilityPhoto === '') {
                require_once dirname(__DIR__, 2) . '/app/contribution-presentation.php';
                $linkedFacilityPhoto = llama_contribution_photo_url($db);
            } else {
                $linkedFacilityPhoto = llama_resource_image_url($linkedFacilityPhoto);
            }
            ?>
            <template data-linked-facility-point
                data-facility-id="<?= $linkedFacilityId ?>"
                data-latitude="<?= place_h((string) $linkedFacility['latitude']) ?>"
                data-longitude="<?= place_h((string) $linkedFacility['longitude']) ?>"
                data-resource-type="<?= place_h((string) ($linkedFacility['resource_type'] ?? '')) ?>"
                data-marker-service="<?= place_h((string) ($linkedFacility['marker_service_type'] ?? '')) ?>"
                data-name="<?= place_h((string) $linkedFacility['name']) ?>">
                <a class="place-explorer-map-card is-purple" data-explorer-resource="<?= place_h((string) $linkedFacility['slug']) ?>" href="/place.php?slug=<?= rawurlencode((string) $place['slug']) ?>&amp;resource=<?= rawurlencode((string) $linkedFacility['slug']) ?>">
                    <?php if ($linkedFacilityPhoto !== ''): ?><img src="<?= place_h($linkedFacilityPhoto) ?>" alt=""><?php endif; ?>
                    <span class="place-explorer-map-card-body">
                        <span>Resource · <?= place_h((string) $linkedFacility['resource_type_label']) ?></span>
                        <strong><?= place_h((string) $linkedFacility['name']) ?></strong>
                        <span>View Resource details</span>
                    </span>
                </a>
            </template>
        <?php endforeach; ?>
        <?php if ($placeMapHasLayerAccess): ?>

            <div
                id="map-layer-control"
                class="map-tools-control"
                aria-label="Map tools"
            >
                <div class="map-tools-bar">

                    <button
                        type="button"
                        class="map-tool-trigger"
                        data-map-tool="map"
                        aria-expanded="false"
                        aria-controls="map-tools-panel-map"
                    >
                        Map

                        <span
                            id="map-tool-map-value"
                            class="map-tool-value"
                        >
                            Auto
                        </span>
                    </button>

                    <button
                        type="button"
                        class="map-tool-trigger"
                        data-map-tool="land"
                        aria-expanded="false"
                        aria-controls="map-tools-panel-land"
                    >
                        Land

                        <span
                            id="map-tool-land-count"
                            class="map-tool-count"
                            hidden
                        >
                            0
                        </span>
                    </button>

                    <button
                        type="button"
                        class="map-tool-trigger"
                        data-map-tool="weather"
                        aria-expanded="false"
                        aria-controls="map-tools-panel-weather"
                    >
                        Weather
                    </button>

                    <button
                        type="button"
                        class="map-tool-trigger"
                        data-map-tool="cell"
                        aria-expanded="false"
                        aria-controls="map-tools-panel-cell"
                    >
                        Cell
                    </button>

                </div>

                <div
                    id="map-tools-panel-map"
                    class="map-tools-panel"
                    data-map-tool-panel="map"
                    hidden
                >
                    <p class="map-tools-panel-title">
                        Map style
                    </p>

                    <div
                        class="map-tools-map-options"
                        role="group"
                        aria-label="Choose map style"
                    >
                        <button
                            type="button"
                            data-map-layer="auto"
                            class="is-active"
                            aria-pressed="true"
                        >
                            Auto
                        </button>

                        <button
                            type="button"
                            data-map-layer="street"
                            aria-pressed="false"
                        >
                            Street
                        </button>

                        <button
                            type="button"
                            data-map-layer="terrain"
                            aria-pressed="false"
                        >
                            Terrain
                        </button>

                        <button
                            type="button"
                            data-map-layer="topo"
                            aria-pressed="false"
                        >
                            Topo
                        </button>

                        <button
                            type="button"
                            data-map-layer="dark"
                            aria-pressed="false"
                        >
                            Dark
                        </button>

                        <button
                            type="button"
                            data-map-layer="satellite"
                            aria-pressed="false"
                        >
                            Satellite
                        </button>
                    </div>
                </div>

                <div
                    id="map-tools-panel-land"
                    class="map-tools-panel"
                    data-map-tool-panel="land"
                    hidden
                >
                    <p class="map-tools-panel-title">
                        Land layers
                    </p>

                    <div id="map-tools-land-slot"></div>
                </div>

                <div
                    id="map-tools-panel-weather"
                    class="map-tools-panel"
                    data-map-tool-panel="weather"
                    hidden
                >
                    <p class="map-tools-panel-title">
                        Weather layers
                    </p>

                    <p class="map-tools-empty">
                        Weather overlays will appear here.
                    </p>
                </div>

                <div
                    id="map-tools-panel-cell"
                    class="map-tools-panel"
                    data-map-tool-panel="cell"
                    hidden
                >
                    <p class="map-tools-panel-title">
                        Cell coverage
                    </p>

                    <p class="map-tools-empty">
                        Carrier coverage layers will appear here.
                    </p>
                </div>
            </div>

        <?php endif; ?>

        <div
            id="llama-map"
            class="place-inline-map"
            data-place-latitude="<?= place_h(
                (string) $placeMapLatitude
            ) ?>"
            data-place-longitude="<?= place_h(
                (string) $placeMapLongitude
            ) ?>"
            data-place-name="<?= place_h(
                (string) (
                    $place['name']
                    ?? 'Place'
                )
            ) ?>"
            data-place-marker="<?= place_h(json_encode($placeMarker, JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}') ?>"
            data-place-max-zoom="<?= $placeMapMaxZoom ?>"
            data-place-exact="<?= $placeMapHasExactCoordinates ? '1' : '0' ?>"
            aria-label="Map showing <?= place_h(
                (string) (
                    $place['name']
                    ?? 'this Place'
                )
            ) ?>"
        ></div>

        <div
            class="place-map-area-legend"
            data-place-map-area-legend
            hidden
            aria-label="Resource map controls"
        >
            <button
                type="button"
                class="place-map-area-legend-item is-place-boundary"
                data-map-feature-toggle="place_boundary"
                aria-pressed="true"
                hidden
            >
                <i aria-hidden="true"></i>
                Place boundary
            </button>

            <button
                type="button"
                class="place-map-area-legend-item is-facility-area"
                data-map-feature-toggle="facility_area"
                aria-pressed="true"
                hidden
            >
                <i aria-hidden="true"></i>
                Resources
            </button>

            <button
                type="button"
                class="place-map-area-legend-item is-camping-site"
                data-map-feature-toggle="camping_site"
                aria-pressed="true"
                hidden
            >
                <i aria-hidden="true"></i>
                Individual campsites
            </button>

            <button
                type="button"
                class="place-map-area-fit"
                data-fit-mapped-areas
                hidden
            >
                Fit Resources
            </button>
        </div>
    </div>

    <?php if ($placeMapHasLayerAccess): ?><p class="place-map-note"><small>Mapped outlines may include data from <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>.</small></p><?php endif; ?>
    <?php if (!$placeMapHasLayerAccess): ?>
        <p class="place-map-note">
            This map uses the Place's stored coordinates.
            Complete Place access unlocks detailed map layers.
        </p>
    <?php endif; ?>
</section>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="/js/map-markers.js?v=<?= (int) filemtime(dirname(__DIR__, 2) . '/js/map-markers.js') ?>"></script>
<?php if ($dispersedRoadSections): ?>
<script type="application/json" id="place-dispersed-road-data"><?= json_encode(['sections'=>$dispersedRoadSections,'today'=>$dispersedRoadToday,'place_closed'=>$dispersedRoadView['place_closed'],'current_season_id'=>$dispersedRoadView['season_id'],'active_season_ids'=>$dispersedRoadView['season_ids']??[],'place_open'=>$dispersedRoadView['place_open'],'place_facts'=>$dispersedRoadPlaceFacts],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
<?php endif; ?>
<script src="/js/map-preferences.js?v=<?= (int) filemtime(dirname(__DIR__, 2) . '/js/map-preferences.js') ?>"></script>
<script src="/js/place-map.js?v=<?= (int) filemtime(dirname(__DIR__, 2) . '/js/place-map.js') ?>"></script>
<?php if ($dispersedRoadSections): ?>
<script src="/js/dispersed-road-state.js?v=<?= (int)filemtime(dirname(__DIR__,2).'/js/dispersed-road-state.js') ?>"></script>
<script src="/js/place-dispersed-roads.js?v=<?= (int)filemtime(dirname(__DIR__,2).'/js/place-dispersed-roads.js') ?>"></script>
<?php endif; ?>

<!--
    The Place/Site explorer is part of the shared V3 navigation shell, not a
    Complete Access map layer. Guests and free Members need it so selecting a
    Site still leaves the parent Place button available to return to Place details.
-->
<script src="/js/place-explorer.js?v=<?= (int) filemtime(dirname(__DIR__, 2) . '/js/place-explorer.js') ?>" defer></script>

<?php if ($placeMapHasLayerAccess): ?>
    <script src="/js/place-campsite-points.js?v=<?= (int) filemtime(dirname(__DIR__, 2) . '/js/place-campsite-points.js') ?>"></script>
    <script src="/js/map-land-overlays.js?v=<?= (int) filemtime(dirname(__DIR__, 2) . '/js/map-land-overlays.js') ?>"></script>
    <script src="/js/map-weather-overlays.js?v=<?= (int) filemtime(dirname(__DIR__, 2) . '/js/map-weather-overlays.js') ?>"></script>
    <script src="https://unpkg.com/h3-js@4.2.1"></script>
    <script src="/js/place-map-cell-overlays.js?v=<?= (int) filemtime(dirname(__DIR__, 2) . '/js/place-map-cell-overlays.js') ?>"></script>
    <script src="/js/map-tools.js?v=<?= (int) filemtime(dirname(__DIR__, 2) . '/js/map-tools.js') ?>"></script>
<?php endif; ?>
