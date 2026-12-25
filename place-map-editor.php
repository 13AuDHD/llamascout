<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/place-map-features.php';
require_once __DIR__ . '/app/place-map-admin-access.php';
require_once __DIR__ . '/app/place-map.php';
require_once __DIR__ . '/app/resources.php';

require_verified_email();

$user = current_user();
$userId = (int) ($user['id'] ?? 0);

if (
    $userId < 1
    || !llama_contributor_can(
        db(),
        $userId,
        'field_report'
    )
) {
    http_response_code(403);
    exit('Scout access is required.');
}

$slug = trim(
    (string) (
        $_GET['slug']
        ?? ''
    )
);

$place =
    $slug !== ''
        ? place_member_by_slug(
            $slug
        )
        : null;

if (!$place) {
    $place = llama_place_map_unlisted_admin(db(), $slug, $user);
    if ($place) header('Cache-Control: private, no-store');
}

if (!$place) {
    http_response_code(404);
    exit('Place not found.');
}

$latitude =
    isset($place['latitude'])
    && is_numeric($place['latitude'])
        ? (float) $place['latitude']
        : null;

$longitude =
    isset($place['longitude'])
    && is_numeric($place['longitude'])
        ? (float) $place['longitude']
        : null;

if (
    $latitude === null
    || $longitude === null
) {
    http_response_code(422);

    exit(
        'This Place needs exact coordinates before mapped areas can be edited.'
    );
}

$pageTitle =
    'Edit Map | '
    . (string) $place['name']
    . ' | Llama Scout';

$pageStyles = [
    'site/pages/place-map-editor.css',
];

$canEditBoundaries = user_has_role('admin', $userId)
    || user_has_role('master-scout', $userId);

$returnToAdmin = ($_GET['from'] ?? '') === 'admin';
$returnUrl = $returnToAdmin
    ? 'https://admin.llamascout.com/place.php?id=' . (int) $place['id'] . '#place-report'
    : '/place.php?slug=' . rawurlencode((string) $place['slug']);

require __DIR__ . '/partials/header.php';
?>

<link
    rel="stylesheet"
    href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
>

<section
    class="mapped-area-editor"
    data-mapped-area-editor
    data-place-slug="<?= htmlspecialchars((string) $place['slug'], ENT_QUOTES, 'UTF-8') ?>"
    data-place-name="<?= htmlspecialchars((string) $place['name'], ENT_QUOTES, 'UTF-8') ?>"
    data-place-type="<?= htmlspecialchars((string) ($place['type'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
    data-place-latitude="<?= htmlspecialchars((string) $latitude, ENT_QUOTES, 'UTF-8') ?>"
    data-place-longitude="<?= htmlspecialchars((string) $longitude, ENT_QUOTES, 'UTF-8') ?>"
    data-csrf-token="<?= htmlspecialchars(community_csrf_token(), ENT_QUOTES, 'UTF-8') ?>"
    data-map-mode="place"
    data-can-edit-boundaries="<?= $canEditBoundaries ? '1' : '0' ?>"
    data-can-edit-place-pin="<?= (user_is_admin($userId) || user_is_owner($userId)) ? '1' : '0' ?>"
>
    <header class="mapped-area-editor-header">
        <div>
            <p class="eyebrow">Edit Map</p>
            <h1>Place layout</h1>
            <p>
                <?php if (($place['type'] ?? '') === 'dispersed-camping'): ?>
                    Position Place, Site and Resource pins using the saved road line as a blue reference.
                    Edit the road itself in the dispersed camping road editor.
                <?php else: ?>
                    Draw the Place boundary and position Place, Site and Resource pins
                    from one unified editor.
                <?php endif; ?>
            </p>
        </div>

        <a
            class="mapped-area-editor-back"
            href="<?= htmlspecialchars($returnUrl, ENT_QUOTES, 'UTF-8') ?>"
            <?= $returnToAdmin ? 'data-map-admin-return' : '' ?>
        >
            <?= $returnToAdmin ? 'Back to Admin report' : 'Back to Place' ?>
        </a>
    </header>

    <?php if ((user_is_admin($userId) || user_is_owner($userId)) && in_array($place['type'] ?? '', ['developed-campground','rv-park-resort','dispersed-camping','camping-area'], true)): ?>
        <div class="mapped-area-boundary-import" data-osm-boundary-controls>
            <button type="button" class="is-primary" data-import-osm-boundary disabled>Find Boundary</button>
            <button type="button" data-show-saved-boundary hidden>Show saved boundary</button>
            <p class="mapped-area-editor-status" data-osm-boundary-availability>Loading saved boundaries…</p>
            <p class="mapped-area-editor-status" data-osm-boundary-status role="status" aria-live="polite" hidden></p>
        </div>
    <?php endif; ?>
    <div class="mapped-area-editor-map-card">
        <div
            class="mapped-area-map-toolbar mapped-area-map-toolbar--draw"
            aria-label="Map editing controls"
        >
            <?php if (user_is_admin($userId) || user_is_owner($userId)): ?>
                <button type="button" data-place-pin-edit disabled>Move Place pin</button>
                <button type="button" data-place-pin-save hidden disabled>Save Place pin</button>
                <button type="button" data-place-pin-cancel hidden>Cancel</button>
            <?php endif; ?>
            <?php if (($place['type'] ?? '')==='dispersed-camping' && (user_is_admin($userId) || user_is_owner($userId))): ?>
                <a class="mapped-area-editor-back" href="/place-road-editor.php?slug=<?= rawurlencode((string)$place['slug']) ?><?= $returnToAdmin?'&amp;from=admin':'' ?>">Edit dispersed camping road</a>
            <?php endif; ?>
            <button type="button" data-start-drawing>Draw boundary</button>
            <button type="button" data-finish-drawing disabled>Finish</button>
            <button type="button" data-undo-point disabled>Undo</button>
            <button type="button" data-site-map-pick hidden>Place Site pin</button>
            <button type="button" data-resource-map-pick hidden>Place Resource pin</button>
        </div>

        <div
            class="mapped-area-map-toolbar mapped-area-map-toolbar--style"
            role="group"
            aria-label="Map style"
        >
            <button type="button" data-map-style="street">Street</button>
            <button type="button" data-map-style="satellite" class="is-active">Satellite</button>
            <button type="button" data-map-style="terrain">Terrain</button>
        </div>

        <div
            id="mapped-area-editor-map"
            class="mapped-area-editor-map"
            aria-label="Place layout editor"
        ></div>

        <div class="mapped-area-editor-point-count" data-point-count hidden>
            0 points
        </div>

        <button
            type="button"
            class="mapped-area-fit-all"
            data-fit-all-areas
            disabled
        >
            Fit all
        </button>
    </div>

    <?php if (user_is_admin($userId) || user_is_owner($userId)): ?>
        <section class="mapped-area-editor-card mapped-area-nearby" data-nearby-resources hidden>
            <div class="mapped-area-nearby-heading">
                <label><input type="checkbox" data-nearby-toggle checked> Nearby Resources</label>
                <span data-nearby-status role="status" aria-live="polite"></span>
            </div>
            <p>Teal pins are existing standalone Resources. Select a pin to inspect it, attach it to this Place, or add it to a batch.</p>
            <div data-nearby-selection hidden>
                <strong data-nearby-selection-count></strong>
                <div data-nearby-selected-list></div>
                <div class="mapped-area-nearby-actions">
                    <button type="button" data-nearby-attach-selected>Attach selected</button>
                    <button type="button" data-nearby-clear>Clear selection</button>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <div class="mapped-area-editor-card" data-place-pin-panel hidden>
        <strong>Place pin location</strong>
        <p>Drag the green pin or tap the correct location on the map. Save Place pin to update the coordinates.</p>
        <p data-place-pin-coordinates></p>
        <p data-place-pin-status role="status" aria-live="polite"></p>
    </div>

    <section class="mapped-area-editor-card mapped-area-editor-unified-card">
        <div class="mapped-area-editor-selection-header">
            <div>
                <h2>Edit selection</h2>
                <p>
                    Choose Place boundaries, Area boundaries or facility points,
                    and exact Site and Resource locations.
                </p>
            </div>

            <div class="mapped-area-editor-mode-tabs" role="group" aria-label="Map object type">
                <button type="button" class="is-active" data-map-mode-button="place">
                    Place
                </button>
                <button type="button" data-map-mode-button="site">
                    Site
                </button>
                <button type="button" data-map-mode-button="resource">
                    Resource
                </button>
            </div>
        </div>

        <div class="mapped-area-editor-object-panel" data-polygon-editor>
            <input type="hidden" data-feature-type value="place_boundary">

            <div class="mapped-area-editor-object-fields">
                <div class="mapped-area-editor-object-identity">
                    <strong data-object-kind>Place</strong>
                    <p data-object-explanation>
                        The green boundary represents this Place.
                    </p>
                </div>

                <label>
                    <span>Label</span>
                    <input
                        type="text"
                        maxlength="120"
                        data-feature-label
                        value="<?= htmlspecialchars((string) $place['name'], ENT_QUOTES, 'UTF-8') ?>"
                    >
                </label>

                <label data-area-type-field hidden>
                    <span>Area type</span>
                    <select data-area-feature-type>
                        <option value="camping_area">Camping area</option>
                        <option value="parking_area">Parking area</option>
                        <option value="facility_area">Resource / amenity point</option>
                    </select>
                </label>
            </div>

            <div class="mapped-area-editor-place-boundary-note" data-place-boundary-note>
                <strong>Place boundary</strong>
                <span>
                    Every green boundary saved here belongs directly to
                    <?= htmlspecialchars((string) $place['name'], ENT_QUOTES, 'UTF-8') ?>.
                </span>
            </div>

            <div class="mapped-area-editor-stay-fields" data-area-details hidden>
                <label>
                    <span>Area use</span>
                    <select data-area-use>
                        <option value="">Not specified</option>
                    </select>
                </label>

                <label data-overnight-status-field hidden>
                    <span>Overnight vehicle stay</span>
                    <select data-overnight-status>
                        <option value="">Not specified</option>
                        <?php foreach (llama_place_map_overnight_status_options() as $value => $label): ?>
                            <option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <p class="mapped-area-editor-area-note" data-area-details-note></p>
            </div>

            <div class="mapped-area-editor-summary" data-feature-summary hidden>
                <div>
                    <span>Points</span>
                    <strong data-summary-points>0</strong>
                </div>
                <div>
                    <span>Source</span>
                    <strong data-summary-source>Manual</strong>
                </div>
                <div>
                    <span>GPS accuracy</span>
                    <strong data-summary-accuracy>--</strong>
                </div>
                <div>
                    <span>Updated</span>
                    <strong data-summary-updated>--</strong>
                </div>
            </div>
        </div>

        <section class="mapped-area-editor-site-point-panel mapped-area-editor-facility-panel" data-facility-panel hidden>
            <h3>Resource / amenity</h3>
            <p>Add a facility inside this Place. Its condition and service details belong to its Area Scout Report.</p>
            <label>Resource type
                <select data-facility-kind>
                    <option value="">Choose a facility type</option>
                    <?php foreach (llama_place_facility_kind_options() as $kind => $label): ?>
                        <option value="<?= htmlspecialchars($kind, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Resource name
                <input type="text" maxlength="120" placeholder="Bathhouse A" data-facility-name>
            </label>
            <div class="mapped-area-editor-site-coordinates">
                <label>Latitude <input type="text" inputmode="decimal" data-facility-latitude></label>
                <label>Longitude <input type="text" inputmode="decimal" data-facility-longitude></label>
            </div>
            <div class="mapped-area-editor-facility-actions">
                <button type="button" data-facility-pick>Place Area point on map</button>
                <button type="button" data-facility-new>New facility</button>
            </div>
            <p class="mapped-area-editor-help" data-facility-status role="status">Tap the map, or enter the GPS coordinates.</p>
        </section>
        <div class="mapped-area-editor-site-point-panel" data-resource-point-panel hidden>
            <div class="mapped-area-editor-object-fields">
                <div class="mapped-area-editor-object-identity">
                    <strong>Resource</strong>
                    <p>Resources attached to this Place have purple pins. Select one to edit its location or add a new Resource.</p>
                </div>
                <label><span>Resource</span><select data-resource-point-target><option value="new">New Resource</option></select></label>
            </div>
            <div class="mapped-area-editor-object-fields" data-resource-point-new>
                <label><span>Resource name</span><input type="text" maxlength="160" data-resource-point-name placeholder="e.g. Bathhouse A"></label>
                <label><span>Resource type</span><select data-resource-point-type>
                    <option value="">Choose type</option>
                    <?php foreach (llama_resource_types() as $value => $label): ?>
                        <option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select></label>
                <label><span>Service</span><select data-resource-point-service>
                    <option value="">Choose Service</option>
                    <?php foreach (llama_resource_service_types() as $value => $label): ?>
                        <option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select></label>
            </div>
            <div class="mapped-area-editor-site-coordinates">
                <label><span>Latitude</span><input type="text" inputmode="decimal" data-resource-point-latitude></label>
                <label><span>Longitude</span><input type="text" inputmode="decimal" data-resource-point-longitude></label>
            </div>
            <p class="mapped-area-editor-help" data-resource-point-status role="status">Choose a Resource, then place its pin on the map or enter coordinates.</p>
            <a data-resource-manage-link hidden>Manage Resource details</a>
            <?php if (user_is_admin($userId) || user_is_owner($userId)): ?>
                <button type="button" data-resource-detach hidden>Detach from this Place</button>
            <?php endif; ?>
        </div>
        <div class="mapped-area-editor-site-point-panel" data-site-point-panel hidden>
            <div class="mapped-area-editor-object-fields">
                <div class="mapped-area-editor-object-identity">
                    <strong>Site</strong>
                    <p>
                        A Site is one exact location. It does not need its own boundary.
                    </p>
                </div>

                <label>
                    <span>Site</span>
                    <select data-site-point-target>
                        <option value="new">New Site</option>
                    </select>
                </label>

                <label data-site-point-new-name>
                    <span data-site-name-label>Site name</span>
                    <input
                        type="text"
                        maxlength="120"
                        placeholder="e.g. G014, Riverside pullout"
                        data-site-point-name
                    >
                </label>
            </div>

            <div class="mapped-area-editor-site-coordinates" data-site-rename-controls hidden>
                <label>
                    <span>Site number / identifier</span>
                    <input type="text" maxlength="100" data-site-rename-code>
                </label>
                <button type="button" data-site-rename-save disabled>Save Site name</button>
            </div>
            <div class="mapped-area-editor-site-coordinates">
                <label>
                    <span>Latitude</span>
                    <input type="text" inputmode="decimal" data-site-point-latitude>
                </label>
                <label>
                    <span>Longitude</span>
                    <input type="text" inputmode="decimal" data-site-point-longitude>
                </label>
            </div>

            <p class="mapped-area-editor-help" data-site-point-status>
                Select an existing Site or create a new one, then place its exact point.
            </p>
            <button type="button" data-remove-site-outline hidden>Remove Site outline (keep pin)</button>
        </div>

        <div class="mapped-area-editor-tool-grid">
            <section class="mapped-area-editor-tool-panel">
                <div class="mapped-area-editor-tool-heading">
                    <div>
                        <h3>Device GPS</h3>
                        <p>Collect boundary points or set the selected Site or Resource location.</p>
                    </div>
                    <span class="mapped-area-gps-state" data-gps-state>Off</span>
                </div>

                <div class="mapped-area-gps-reading" data-gps-reading hidden>
                    <div>
                        <span>Latitude</span>
                        <strong data-gps-latitude>--</strong>
                    </div>
                    <div>
                        <span>Longitude</span>
                        <strong data-gps-longitude>--</strong>
                    </div>
                    <div>
                        <span>Accuracy</span>
                        <strong data-gps-accuracy>--</strong>
                    </div>
                </div>

                <div class="mapped-area-gps-actions">
                    <button type="button" data-start-gps>Start GPS</button>
                    <button type="button" data-stop-gps disabled>Stop GPS</button>
                    <button type="button" data-add-gps-point disabled>Add GPS point</button>
                    <button type="button" data-center-gps disabled>Center on me</button>
                </div>
            </section>

            <section class="mapped-area-editor-tool-panel" data-shape-tools>
                <div class="mapped-area-editor-tool-heading">
                    <div>
                        <h3>Edit shape</h3>
                        <p>Modify the selected Place boundary or Area.</p>
                    </div>
                </div>

                <div class="mapped-area-selected-point" data-selected-point hidden>
                    <div>
                        <span>Point</span>
                        <strong data-selected-point-number>--</strong>
                    </div>
                    <div>
                        <span>Latitude</span>
                        <strong data-selected-point-latitude>--</strong>
                    </div>
                    <div>
                        <span>Longitude</span>
                        <strong data-selected-point-longitude>--</strong>
                    </div>
                    <div>
                        <span>Source</span>
                        <strong data-selected-point-source>--</strong>
                    </div>
                </div>

                <div class="mapped-area-shape-actions">
                    <button type="button" data-remove-point disabled>Remove point</button>
                    <button type="button" data-use-gps-point disabled>Replace with GPS</button>
                    <button type="button" data-move-area disabled>Move shape</button>
                    <button type="button" data-revert-feature disabled>Revert changes</button>
                </div>
            </section>
        </div>

        <div class="mapped-area-editor-records">
            <div class="mapped-area-editor-card-heading">
                <div>
                    <h3>Mapped records</h3>
                    <p class="mapped-area-editor-card-subtitle">
                        Select a saved boundary or legacy map record here. Select Site and Resource pins on the map or in their respective tabs.
                    </p>
                </div>

                <button type="button" data-new-feature>New boundary / Area</button>
            </div>

            <div class="mapped-area-editor-list" data-feature-list>
                <p>Loading map records...</p>
            </div>
        </div>

        <p class="mapped-area-editor-help" data-editor-help>
            Draw the Place boundary on the map, or use Device GPS to collect its points.
        </p>

        <div class="mapped-area-editor-footer">
            <div>
                <span class="mapped-area-editor-unsaved" data-unsaved-state hidden>Unsaved</span>
                <p class="mapped-area-editor-status" data-editor-status role="status" aria-live="polite"></p>
            </div>

            <div class="mapped-area-editor-save-actions">
                <button type="button" class="is-danger" data-delete-feature disabled>Delete</button>
                <button type="button" class="is-primary" data-save-feature disabled>Save changes</button>
                <button type="button" data-discard-site-point hidden>Discard unsaved pin</button>
                <button type="button" class="is-danger" data-delete-site hidden>Delete Site permanently</button>
                <button type="button" class="is-primary" data-save-site-point hidden>Save Site point</button>
                <button type="button" class="is-primary" data-facility-save hidden>Save legacy point</button>
                <button type="button" data-resource-point-discard hidden>Discard unsaved pin</button>
                <button type="button" class="is-danger" data-resource-point-remove hidden>Remove Resource pin</button>
                <button type="button" class="is-primary" data-resource-point-save hidden>Save Resource point</button>
            </div>
        </div>
    </section>
</section>

<p><small>Mapped outlines may include data from <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>, BLM or USACE. Colorado Parks and Wildlife campsite locations may supplement estimates. Estimated outlines are generated from Site coordinates and are not property boundaries.</small></p>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<link rel="stylesheet" href="/css/map-markers.css?v=<?= (int) filemtime(__DIR__ . '/css/map-markers.css') ?>">
<script src="/js/map-markers.js?v=<?= (int) filemtime(__DIR__ . '/js/map-markers.js') ?>"></script>
<script src="/js/place-map-editor/feature-state.js"></script>
<script src="/js/place-map-editor/geometry.js"></script>
<script src="/js/place-map-editor/gps.js"></script>
<script src="/js/place-map-editor/map-styles.js?v=<?= (int) filemtime(__DIR__ . '/js/place-map-editor/map-styles.js') ?>"></script>
<script src="/js/place-map-editor.js?v=<?= (int) filemtime(__DIR__ . '/js/place-map-editor.js') ?>"></script>

<?php require __DIR__ . '/partials/footer.php'; ?>
