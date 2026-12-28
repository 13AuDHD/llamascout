<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/contribution-presentation.php';
require_once __DIR__ . '/app/branding.php';
require_once __DIR__ . '/app/homepage-discovery.php';
require_once __DIR__ . '/app/map-initial-view.php';

// bootstrap.php disables page caching; never share one visitor’s hint with another.
$approximateMapLocation = llama_approximate_map_location($_SERVER);

$mapUser = current_user();
$mapUserId =
    is_array($mapUser)
        ? (int) ($mapUser['id'] ?? 0)
        : 0;

$hasMapMemberAccess =
    user_has_member_access(
        $mapUserId > 0
            ? $mapUserId
            : null
    );

$pageTitle = 'Camping Map, Campgrounds & RV Resources | Llama Scout';
$pageDescription = 'Find campgrounds, RV parks, overnight parking, water fills, RV dump stations, showers and laundry. Plan camping and overlanding trips with Llama Scout.';
$canonicalUrl = 'https://llamascout.com/';
$pageSocialImage = llama_contribution_photo_url(db());
$pageSocialImageAlt = 'Llama Scout default outdoor image';
$pageStructuredData = [
    '@context' => 'https://schema.org',
    '@graph' => [
        [
            '@type' => 'WebSite',
            '@id' => $canonicalUrl . '#website',
            'url' => $canonicalUrl,
            'name' => 'Llama Scout',
            'description' => $pageDescription,
            'inLanguage' => 'en-US',
            'publisher' => ['@id' => $canonicalUrl . '#organization'],
        ],
        [
            '@type' => 'Organization',
            '@id' => $canonicalUrl . '#organization',
            'name' => 'Llama Scout',
            'url' => $canonicalUrl,
            'logo' => llama_brand_logo_dark_url(),
            'slogan' => 'Know the place before you go.',
        ],
    ],
];
$homepageLinks = llama_homepage_public_links(db());

require __DIR__ . '/partials/header.php';
require __DIR__ . '/partials/cell-coverage-update-banner.php';
?>

<link
    rel="stylesheet"
    href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
>

<link rel="stylesheet" href="/css/map-markers.css?v=<?= (int) filemtime(__DIR__ . '/css/map-markers.css') ?>">
<link rel="stylesheet" href="/css/map-tools.css?v=<?= (int) filemtime(__DIR__ . '/css/map-tools.css') ?>">

<section class="map-page">

    <header class="map-hero">
        <div class="map-shell map-hero-grid<?= $hasMapMemberAccess ? ' map-hero-grid-single' : '' ?>">

            <div>
                <p class="map-eyebrow">Llama Scout · Know the place before you go.</p>

                <h1>Find campgrounds, RV stops and camping resources</h1>

                <p class="map-hero-lede">
                    Explore our camping and overlanding map. Find campgrounds,
                    RV parks, overnight parking, water fills, RV dump stations,
                    showers and laundry. Compare amenities and available Scout
                    reports before your next trip.
                </p>

                <p class="map-hero-tip">
                    Search for a town, Place, or Resource, or move the map
                    to explore nearby.
                </p>
            </div>

        </div>
    </header>


    <section class="map-explorer" id="map-explorer" aria-label="Interactive camping and Resource map">
        <div class="map-shell">

            <div class="map-toolbar">

                <label class="map-search">
                    <i aria-hidden="true"><?= llama_icon('search') ?></i>

                    <span class="visually-hidden">Search Places</span>

                    <input
                        id="map-search"
                        type="search"
                        placeholder="Search for a town, Place, or Resource..."
                        autocomplete="off"
                    >
                </label>


                <button
                    id="map-filter-toggle"
                    class="map-filter-toggle"
                    type="button"
                    aria-controls="map-filter-panel"
                    aria-expanded="false"
                >
                    <i aria-hidden="true"><?= llama_icon('adjustments-alt') ?></i>
                    Filters
                    <span id="map-filter-count" class="map-filter-count" hidden></span>
                </button>




                <button
                    id="map-clear"
                    class="map-clear"
                    type="button"
                    hidden
                >
                    Clear
                </button>

            </div>


            <details class="map-code-lookup">
                <summary>Find by code</summary>
                <form action="/go/" method="get">
                    <label for="map-short-code">Enter a Llama Scout code</label>
                    <div class="map-code-lookup-row">
                        <input id="map-short-code" name="code" type="text" required
                               placeholder="e.g. m7x4kf" minlength="6" maxlength="12"
                               pattern="[A-Za-z0-9]{6,12}" autocapitalize="none" autocomplete="off" spellcheck="false">
                        <button type="submit" class="map-filter-toggle">Go</button>
                    </div>
                </form>
            </details>

            <div
                id="map-filter-panel"
                class="map-filter-panel"
                hidden
            >

                <label>
                    <span>State</span>
                    <select id="filter-state">
                        <option value="">All states</option>
                    </select>
                </label>

                <label>
                    <span>County</span>
                    <select id="filter-county">
                        <option value="">All counties</option>
                    </select>
                </label>

                <label>
                    <span>Nearest town</span>
                    <select id="filter-city">
                        <option value="">All towns</option>
                    </select>
                </label>

                <label>
                    <span>Place type</span>
                    <select id="filter-type">
                        <option value="">All Place types</option>
                    </select>
                </label>

                <label>
                    <span>Land manager</span>
                    <select id="filter-land-manager">
                        <option value="">All managers</option>
                    </select>
                </label>

                <label>
                    <span>Land type</span>
                    <select id="filter-land-type">
                        <option value="">All land types</option>
                    </select>
                </label>

                <label>
                    <span>Max elevation</span>
                    <select id="filter-elevation-max">
                        <option value="">Any elevation</option>
                        <option value="5000">Less than 5,000 ft</option>
                        <option value="7000">Less than 7,000 ft</option>
                        <option value="9000">Less than 9,000 ft</option>
                        <option value="11000">Less than 11,000 ft</option>
                    </select>
                </label>

                <label>
                    <span>Amenity</span>
                    <select id="filter-amenity">
                        <option value="">Any amenities</option>
                        <option value="toilets">Toilets</option>
                        <option value="potable_water">Potable water</option>
                        <option value="trash">Trash</option>
                        <option value="fire_ring">Fire ring</option>
                        <option value="picnic_table">Picnic table</option>
                        <option value="bear_box">Bear box</option>
                        <option value="showers">Showers</option>
                        <option value="electricity">Electricity</option>
                        <option value="dump_station">Dump station</option>
                    </select>
                </label>

            </div>


            <div class="map-layout">

                <div class="map-map-column">

                    <div
                        class="map-card"
                        data-map-member="<?= $hasMapMemberAccess ? '1' : '0' ?>"
                    >
                    <?php if ($hasMapMemberAccess): ?>
                    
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
                            <?php if ($approximateMapLocation !== null): ?>
                                data-map-initial-lat="<?= htmlspecialchars((string) $approximateMapLocation['lat'], ENT_QUOTES, 'UTF-8') ?>"
                                data-map-initial-lng="<?= htmlspecialchars((string) $approximateMapLocation['lng'], ENT_QUOTES, 'UTF-8') ?>"
                            <?php endif; ?>
                            class="llama-map"
                            aria-label="Map of Llama Scout Places"
                        ></div>

                        <span id="map-status" class="visually-hidden" role="status" aria-live="polite">Loading map...</span>
                        <section class="map-tools-control map-layer-toolbar" data-map-layer-toolbar aria-label="Map display filters">
                            <div class="map-tools-bar map-layer-tabs<?= $mapUserId > 0 ? ' has-saved' : '' ?>" role="group" aria-label="Map filter categories">
                                <?php foreach (['places' => 'Places', 'resources' => 'Resources', 'status' => 'Status'] as $layerGroup => $layerLabel): ?>
                                    <button type="button" class="map-tool-trigger" data-map-filter-tab="<?= $layerGroup ?>" aria-expanded="false" aria-controls="map-layer-<?= $layerGroup ?>">
                                        <?= $layerLabel ?>
                                        <span class="map-tool-count" data-map-layer-count="<?= $layerGroup ?>" hidden>0</span>
                                    </button>
                                <?php endforeach; ?>
                                <?php if ($mapUserId > 0): ?>
                                    <button id="map-saved-toggle" class="map-tool-trigger map-saved-toggle" type="button"
                                        aria-pressed="false" aria-controls="llama-map place-results">
                                        <i aria-hidden="true"><?= llama_icon('bookmark') ?></i> Saved
                                    </button>
                                <?php endif; ?>
                            </div>
                            <?php foreach (['places', 'resources', 'status'] as $layerGroup): ?>
                                <div class="map-tools-panel map-layer-panel" id="map-layer-<?= $layerGroup ?>" data-map-filter-panel="<?= $layerGroup ?>" hidden>
                                    <p class="map-tools-panel-title"><?= ucfirst($layerGroup) ?></p>
                                    <?php if ($layerGroup === 'status'): ?>
                                        <p class="map-layer-hint">Tap to filter · Match any selected status within each group (closure, highlight, fee)</p>
                                    <?php endif; ?>
                                    <?php if ($layerGroup === 'resources'): ?>
                                        <p class="map-layer-hint" data-map-resource-paused hidden>Paused in Saved mode</p>
                                        <p class="map-layer-hint" data-map-resource-notice role="status" hidden></p>
                                        <div class="map-tools-map-options map-resource-legend map-filter-track" data-map-filter-track="resources" role="group" aria-label="Resource map filters">
                            <?php
                            $resourceFilters = [
                                'water' => ['Water Fill', 'water_fill', 'Taps and water fill stations; confirm potability and filling access'],
                                'bottle_refill' => ['Bottle Refill', 'bottle_refill', 'Drinking-water bottle refill stations'],
                                'dump_station' => ['Dump station', 'dump_station', 'RV waste disposal'],
                                'shower' => ['Showers', 'shower', 'Showers'],
                                'laundry' => ['Laundry', 'laundry', 'Laundry facilities'],
                                'pool' => ['Pools', 'pool', 'Swimming pools'],
                                'propane' => ['Propane', 'propane', 'Propane availability; confirm cylinder filling'],
                                'toilet' => ['Restrooms', 'toilet', 'Restrooms'],
                                'trash' => ['Trash', 'trash', 'Trash disposal'],
                                'fuel' => ['Fuel', 'fuel', 'Fuel stations'],
                                'groceries' => ['Groceries', 'groceries', 'Groceries or convenience store'],
                                'ev_charging' => ['EV charging', 'ev_charging', 'EV charging'],
                                'firewood' => ['Firewood', 'firewood', 'Firewood availability'],
                                'other' => ['Other', 'other', 'Other services, recycling, air and ice'],
                            ];
                            foreach ($resourceFilters as $filter => [$label, $icon, $description]):
                            ?>
                                <button type="button" class="map-resource-legend-item map-display-option" data-resource-filter="<?= htmlspecialchars($filter, ENT_QUOTES, 'UTF-8') ?>" aria-pressed="false" title="<?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?>">
                                    <span class="map-resource-legend-symbol"><i class="map-resource-legend-icon is-service-<?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></i></span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                                </button>
                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="map-tools-map-options map-filter-track" data-map-filter-track="<?= $layerGroup ?>" role="group" aria-label="<?= ucfirst($layerGroup) ?> map filters"></div>
                                    <?php endif; ?>
                                    <div class="map-layer-actions">
                                        <?php if ($layerGroup === 'resources'): ?>
                                            <button type="button" data-resource-show-all>Show all</button>
                                            <button type="button" data-resource-hide-all>Hide all</button>
                                        <?php else: ?>
                                            <button type="button" data-map-show-all="<?= $layerGroup ?>">Show all</button>
                                            <button type="button" data-map-hide-all="<?= $layerGroup ?>">Hide all</button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </section>
                    </div>

                </div>


                <aside class="map-results-column" aria-labelledby="map-results-heading">

                    <div class="map-results-heading">
                        <div>
                            <p class="map-eyebrow">Explore the map</p>
                            <h2 id="map-results-heading">Places &amp; helpful stops</h2>
                        </div>

                        <button
                            id="map-fit-results"
                            type="button"
                            class="map-fit-results"
                        >
                            <i aria-hidden="true"><?= llama_icon('arrows-maximize') ?></i>
                            Fit map
                        </button>
                    </div>

                    <section
                        id="place-results-section"
                        class="map-results-group"
                        aria-labelledby="map-places-heading"
                    >
                        <h3
                            id="map-places-heading"
                            class="map-results-subheading"
                        >
                            Places
                        </h3>

                        <p id="place-results-summary" class="map-results-summary" hidden></p>
                        <div
                            id="place-results"
                            class="map-place-results"
                            aria-live="polite"
                        ></div>
                    </section>

                    <section
                        id="resource-results-section"
                        class="map-results-group"
                        aria-labelledby="map-resources-heading"
                        hidden
                    >
                        <h3
                            id="map-resources-heading"
                            class="map-results-subheading"
                        >
                            Resources
                        </h3>

                        <div
                            id="resource-results"
                            class="map-resource-results"
                            aria-live="polite"
                        ></div>
                    </section>

                    <div
                        id="map-empty"
                        class="map-empty"
                        hidden
                    >
                        <i aria-hidden="true"><?= llama_icon('map-pin') ?></i>
                        <h3>Nothing here just yet.</h3>
                        <p>Try another area, or clear your filters to explore more.</p>
                    </div>

                </aside>

            </div>

        </div>
    </section>

    <noscript><div class="map-shell"><p>The interactive map requires JavaScript. You can still browse public Places, Resources and field guides below.</p></div></noscript>
    <?php require __DIR__ . '/partials/homepage-discovery.php'; ?>

</section>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="/js/map-preferences.js?v=<?= (int) filemtime(__DIR__ . '/js/map-preferences.js') ?>"></script>
<script src="/js/map-place-clusters.js?v=<?= (int) filemtime(__DIR__ . '/js/map-place-clusters.js') ?>"></script>
<script src="/js/map-markers.js?v=<?= (int) filemtime(__DIR__ . '/js/map-markers.js') ?>"></script>
<script src="/js/map.js?v=<?= (int) filemtime(__DIR__ . '/js/map.js') ?>"></script>

<?php if ($hasMapMemberAccess): ?>
    <script src="/js/map-land-overlays.js"></script>
    <script src="/js/map-weather-overlays.js"></script>
    <script src="https://unpkg.com/h3-js@4.2.1"></script>
    <script src="/js/map-cell-overlays.js"></script>
    <script src="/js/map-tools.js"></script>
<?php endif; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
