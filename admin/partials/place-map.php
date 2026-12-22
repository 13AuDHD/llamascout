<?php

declare(strict_types=1);

$mapFeatures =
    is_array($adminPlaceMapFeatures ?? null)
        ? $adminPlaceMapFeatures
        : [];

$mapSites = [];
foreach ($adminPlaceCampsites as $site) {
    if (llama_coordinate_status($site['latitude'], $site['longitude']) === 'missing') {
        continue;
    }
    $mapSites[] = array_intersect_key($site, array_flip(['id', 'latitude', 'longitude', 'label']));
}

// Link child Facilities to the Place map using their own coordinates.
// No duplicate map_feature record or Edit Map workflow is required.
$mapFacilities = [];
foreach ((array) ($adminPlaceFacilities ?? []) as $facility) {
    if (!llama_resource_coordinates_valid(
        $facility['latitude'] ?? null, $facility['longitude'] ?? null
    )) {
        continue;
    }
    $mapFacilities[] = [
        'id' => (int) ($facility['id'] ?? 0),
        'label' => (string) ($facility['name'] ?? 'Resource'),
        'resource_type' => (string) ($facility['resource_type'] ?? ''),
        'marker_service_type' => (string) ($facility['marker_service_type'] ?? ''),
        'latitude' => (float) $facility['latitude'],
        'longitude' => (float) $facility['longitude'],
    ];
}

$mapRoadSections=[];$mapRoadToday='';$mapRoadClosed=false;$mapRoadSeasonId=0;$mapRoadSeasonIds=[];$mapRoadOpen=false;$mapRoadPlaceFacts=[];
if (($place['type']??'')==='dispersed-camping') {
    require_once dirname(__DIR__,2).'/app/place-dispersed-roads.php';
    try {
        $mapRoadSections=llama_dispersed_road_read($db,(int)$placeId)['sections'];
        $mapRoadToday=llama_closure_local_today((string)($place['state']??''));
        if($mapRoadSections){$ctx=llama_road_season_context($db,(int)$placeId,$mapRoadToday);$mapRoadSeasonId=$ctx['current_id'];$mapRoadSeasonIds=$ctx['active_ids'];$mapRoadOpen=$ctx['place_open'];$mapRoadClosed=$ctx['place_closed'];}
        require_once dirname(__DIR__,2).'/app/place-report/season-public.php';
        $mapRoadClosed=$mapRoadClosed||llama_public_place_verified_closed($db,(int)$placeId);
        if($mapRoadSections)$mapRoadPlaceFacts=llama_road_place_popup_facts($db,(int)$placeId,$mapRoadSeasonId);
    } catch (Throwable $roadError) {
        llama_log_caught_exception($roadError,'admin.place.map.roads',['place_id'=>(int)$placeId]);
    }
}

$mapLatitude =
    isset($place['latitude'])
    && is_numeric($place['latitude'])
        ? (float) $place['latitude']
        : null;

$mapLongitude =
    isset($place['longitude'])
    && is_numeric($place['longitude'])
        ? (float) $place['longitude']
        : null;
?>

<section
    class="admin-place-map-panel"
    id="place-map"
    data-admin-place-map-panel
>
    <header class="admin-place-map-header">
        <div>
            <p>Map</p>
            <h2>Place layout</h2>
            <span class="admin-place-muted">
                Tap a Place boundary, Resource, or Site to edit that selection below. Tap a road section to see its details and edit the road.
            </span>
        </div>

        <?php if (($place['type']??'')==='dispersed-camping'): ?>
        <a class="admin-button is-muted" href="https://llamascout.com/place-road-editor.php?slug=<?= rawurlencode((string)($place['slug']??'')) ?>&amp;from=admin" target="_blank" rel="noopener">Edit roads</a>
        <?php endif; ?>
        <a
            class="admin-button is-muted"
            data-admin-place-map-edit
            href="https://llamascout.com/place-map-editor.php?slug=<?= rawurlencode(
                (string) ($place['slug'] ?? '')
            ) ?>&amp;from=admin"
            target="_blank"
            rel="noopener"
        >
            Edit map
        </a>
    </header>

    <div class="admin-place-map-wrap">
        <div
            class="admin-place-map-style"
            role="group"
            aria-label="Map style"
        >
            <button
                type="button"
                data-admin-map-style="street"
            >
                Street
            </button>

            <button
                type="button"
                data-admin-map-style="satellite"
                class="is-active"
            >
                Satellite
            </button>

            <button
                type="button"
                data-admin-map-style="terrain"
            >
                Terrain
            </button>
        </div>

        <div
            class="admin-place-map"
            data-admin-place-map
            aria-label="Place, Resource, and Site map"
        ></div>
    </div>

    <div
        class="admin-place-map-selection"
        data-admin-place-map-selection
        role="status"
        aria-live="polite"
    >
        <strong><?= $e((string) ($place['name'] ?? 'Place')) ?></strong>
        <span>Place</span>
    </div>

    <script
        type="application/json"
        data-admin-place-map-data
    ><?= json_encode(
        [
            'place' => [
                'id' => $placeId,
                'slug' => (string) ($place['slug'] ?? ''),
                'name' => (string) ($place['name'] ?? ''),
                'type' => (string) ($place['type'] ?? ''),
                'status' => (string) ($place['status'] ?? ''),
                'latitude' => $mapLatitude,
                'longitude' => $mapLongitude,
            ],
            'features' => $mapFeatures,
            'roads' => $mapRoadSections,
            'road_today' => $mapRoadToday,
            'road_current_season_id' => $mapRoadSeasonId,
            'road_active_season_ids' => $mapRoadSeasonIds,
            'road_place_closed' => $mapRoadClosed,
            'road_place_open' => $mapRoadOpen,
            'road_place_facts' => $mapRoadPlaceFacts,
            'sites' => $mapSites,
            'facilities' => $mapFacilities,
        ],
        JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_HEX_TAG
        | JSON_HEX_AMP
        | JSON_HEX_APOS
        | JSON_HEX_QUOT
        | JSON_THROW_ON_ERROR
    ) ?></script>
</section>
