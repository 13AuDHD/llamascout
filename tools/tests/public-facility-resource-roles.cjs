'use strict';

// Public terminology and color contract. Schema keys intentionally stay "area".
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

const theme = read('css/site.css');
const resourceMap = read('css/map.css');
const resourceDetail = read('css/resource-detail.css');
const mapJs = read('js/map.js');
const publicFeatures = read('api/place-map-public-areas.php');
const fullPlaceMap = read('js/place-map.js');
const areaSelector = read('partials/place/overnight-options.php');
const facilityForm = read('partials/place-report/add-area-form.php');
const facilityJs = read('js/place-explorer.js');
const facilityCardCss = read('css/site/features/place-explorer.css');
const report = read('partials/place/scout-report/index.php');
const tabs = read('partials/place-report/contribution-tabs.php');
const addPlace = read('add-place.php');
const resources = read('resource-contribution.php');
const resourceForm = read('partials/resources/contribution.php');
const resourceSubmissions = read('app/resource-submissions.php');

assert.match(theme, /--resource-accent:\s*#147f83\s*;/,
    'All Resource map pins and cards must inherit the teal token');
assert.match(resourceMap, /\.map-resource-marker\s*\{[^}]*background:\s*var\(--resource-accent\)/s);
assert.match(resourceMap, /\.map-resource-legend-symbol\s*\{[^}]*background:\s*var\(--resource-accent\)/s);
assert.match(resourceMap, /\.map-resource-card\s*\{[^}]*border:\s*3px solid var\(--resource-accent\)/s);
assert.match(resourceMap, /\.map-resource-marker\.is-service-dump_station/);
assert.match(resourceMap, /\.map-resource-marker\.is-service-propane/);
assert.match(resourceMap, /\.map-resource-marker\.is-service-water_fill/);
assert.match(resourceDetail, /border-inline-start:\s*4px solid var\(--resource-accent\)/);
assert.match(mapJs, /resourceMarkerIcon\(/,
    'Existing service-specific marker icons must remain in use');

assert.match(tabs, /'resource'\s*=>\s*\[\s*'description' => 'Describe a Resource[^']*either standalone or inside a Place/,
    'Unified Resource intro must cover both ownership options');
assert.doesNotMatch(tabs, /<h2\b/, 'Shared intro boxes must not repeat the page heading');
assert.match(facilityForm, /'facility_area' => 'Resource'/);
assert.doesNotMatch(facilityForm, /'camping_area'\s*=>/);
assert.doesNotMatch(facilityForm, /'parking_area'\s*=>/);
assert.match(facilityForm, /name="area_feature_type"/,
    'Public Facility form reuses the existing record type key');
assert.match(facilityForm, /name="area_name"/);
assert.match(facilityForm, /name="area_coordinates"/);
assert.match(facilityForm, /name="submit_area"/);
assert.match(areaSelector, /if \(\$featureType !== 'facility_area'\)/,
    'Only actual Facilities should appear in the visitor selection list');
assert.match(publicFeatures, /'facility_area'/);
assert.doesNotMatch(publicFeatures, /'camping_area'\s*,/);
assert.doesNotMatch(publicFeatures, /'parking_area'\s*,/);
assert.match(fullPlaceMap, /feature\.feature_type !== 'camping_area'/);
assert.match(fullPlaceMap, /feature\.feature_type !== 'parking_area'/);
assert.match(facilityJs, /featureType !== 'facility_area'/);
assert.match(facilityCardCss, /\[data-stay-area-kind="facility"\]/);
assert.match(report, /Resource Scout Report/);
assert.doesNotMatch(areaSelector, /Sites and Areas|Select a Site or Area/);
assert.match(areaSelector, /Sites and Resources/);
const linkedResourceCards = read('partials/place/facilities.php');
const placeMap = read('partials/place/map.php');
const resourcePage = read('resource.php');
assert.match(linkedResourceCards, /Resources \(<\?= count\(\$placeFacilities\)/);
assert.match(linkedResourceCards, /<a class="place-campsite-row place-linked-facility"/);
assert.match(linkedResourceCards, /data-explorer-resource=/);
assert.match(linkedResourceCards, /href="\/place\.php\?slug=[\s\S]*?&amp;resource=/,
    'Compact linked Resource cards must deep-link to their Parent Place tab');
assert.match(placeMap, /data-explorer-resource=/);
assert.match(resourcePage, /hash_equals\(\(string\) \$facilityParent\['slug'\]/);
assert.match(resourcePage, /header\('Location: \/place\.php\?slug='/);
assert.match(placeMap, /View Resource details/);
assert.match(placeMap, /Fit Resources/);
assert.match(placeMap, /\$placeMapHasExactCoordinates \? \(\$placeFacilities \?\? \[\]\) : \[\]/,
    'Linked Resource point templates must not expose coordinates outside exact-coordinate access');
assert.match(resourcePage, /Llama Scout Resource/);
assert.match(resourcePage, /Update Resource/);
assert.doesNotMatch(resourcePage, /\$isFacility \? 'Facility' : 'Resource'/,
    'Both ownership types use the same public page label');
assert.match(resourcePage, /\$isFacility \? ' is-facility' : ''/,
    'Linked Resource keeps its existing purple styling class');

assert.doesNotMatch(tabs, /data-contribution-facility-link/,
    'New contributions must not expose a separate Facility link');
assert.doesNotMatch(addPlace, /require __DIR__ \. '\/partials\/place-report\/add-area-form\.php'/,
    'No bundled Facility form should remain inside Add Place');
assert.match(tabs, /data-contribution-resource-link/);
assert.match(tabs, /resource-contribution\.php/,
    'Resource tab continues to route to its dedicated submission form');
assert.match(addPlace, /partials\/place-report\/contribution-tabs\.php/);
assert.match(resources, /\$resourceLabel = 'Resource';/,
    'Both ownership options must use the Resource label');
assert.match(resources, /resource_parent_choice/);
assert.match(read('partials/resources/fields.php'), /Does this Resource belong to a Place\?/);
assert.doesNotMatch(resources,
    /if \(!\$posted && !\$isUpdate && !\$revision\)\s*\{\s*header\(/s,
    'The new Resource route must never loop back to the Place form');
assert.match(resources, /llama_resource_submit\(/);
assert.match(resourceSubmissions, /INSERT INTO resource_submissions/,
    'New Resource uses the already-established moderation queue');
assert.match(resourceForm, /'Submit ' \. \$resourceFormLabel \. ' for Review'/);
assert.match(resources, /account\.llamascout\.com\/contributions\.php\?submitted=/,
    'New Resource should return to contributor submissions');

console.log('PASS: standalone Resource pins, legacy Area markers and independently submitted Parent-linked Facilities');


const markerWindow = {};
require('node:vm').runInNewContext(read('js/map-markers.js'), {window: markerWindow});
const markerLibrary = markerWindow.LlamaScoutMarkers;
for (const type of Object.keys(markerLibrary.placeSymbols)) {
    assert.notEqual(markerLibrary.placeSymbol(type), 'generic', type);
    assert.match(markerLibrary.svg('place', {type}), /<svg/);
}
for (const service of Object.keys(markerLibrary.services)) {
    assert.ok(markerLibrary.svg('resource', {}, service).includes('/assets/icons/' + markerLibrary.services[service] + '.svg'));
}
assert.equal(markerLibrary.placeSymbol('constructor'), 'generic');
assert.equal(markerLibrary.placeSymbol('unknown-category'), 'generic');
const combined = markerLibrary.status({is_closed: true, operating_status: 'seasonal', is_featured: true, is_saved: true, camping_fee_status: 'paid', map_partner: {relationship: 'affiliate'}});
assert.equal(combined.outline, '#ef4444');
assert.equal(combined.left, 'seasonal');
assert.equal(Array.from(combined.right).join(','), 'saved,featured');
assert.equal(markerLibrary.status({is_closed: true}).left, 'closed');
assert.equal(markerLibrary.status({is_featured: true}).outline, '#4294ff');
assert.equal(markerLibrary.status({camping_fee_status: 'unknown'}).right.length, 0);
assert.equal(markerLibrary.status({camping_fee_status: 'mixed'}).right[0], 'mixed');
assert.match(markerLibrary.svg('attached'), /<rect/);
assert.match(markerLibrary.svg('site'), /<circle/);
assert.ok(read('map.php').indexOf('/js/map-markers.js') < read('map.php').indexOf('/js/map.js'));
assert.match(mapJs, /LlamaScoutMarkers\.icon\(L, 'place'/);
assert.match(mapJs, /LlamaScoutMarkers\.icon\(L, 'resource'/);

assert.match(markerLibrary.svg('place', {type: 'dispersed-camping'}), /href="\/favicon\.svg"/);
assert.doesNotMatch(markerLibrary.svg('place', {type: 'developed-campground'}), /favicon\.svg/);
assert.ok(markerLibrary.svg('place', {type: 'dispersed-camping', is_closed: true}).includes('stroke="#ef4444"'));

const scoutPin = markerLibrary.svg('place', {type: 'dispersed-camping', is_featured: true});
assert.match(scoutPin, /href="\/favicon\.svg"/);
assert.match(scoutPin, /stroke="#4294ff"/);
assert.match(markerLibrary.svg('place', {type:'dispersed-camping', is_closed:true, operating_status:'seasonal'}), /stroke="#ef4444"/);
assert.doesNotMatch(markerLibrary.svg('place', {type:'developed-campground'}), /href="\/favicon\.svg"/);
assert.match(markerLibrary.svg('place', {type:'fairgrounds'}), /href="\/assets\/icons\/ferris-wheel\.svg"/);
assert.match(read('assets/icons/ferris-wheel.svg'), /fill="currentColor"/);
const branded = {type:'rv-park-resort', is_featured:true, camping_fee_status:'paid', map_partner:{id:1, show_map_markers:true, marker_icon:'example-partner', relationship:'affiliate'}};
assert.match(markerLibrary.svg('place', branded), /href="\/assets\/icons\/example-partner\.svg"/);
assert.match(markerLibrary.svg('place', branded), /stroke="#4294ff"/);
assert.doesNotMatch(markerLibrary.svg('place', {...branded, is_closed:true}), /example-partner\.svg/);
assert.doesNotMatch(markerLibrary.svg('place', {...branded, type:'dispersed-camping'}), /example-partner\.svg/);
assert.doesNotMatch(markerLibrary.svg('place', {...branded, map_partner:{...branded.map_partner, marker_icon:'../evil'}}), /evil/);
assert.equal(Array.from(markerLibrary.statusLabels(branded)).join(','), 'Featured,Affiliate,Paid camping');
assert.match(fullPlaceMap, /LlamaScoutMarkers\.icon\(L, 'place', markerRecord/);
assert.match(read('partials/place/map.php'), /data-place-marker=/);
assert.match(read('partials/place/map.php'), /llama_closure_enrich_map_places/);
assert.ok(read('partials/place/map.php').indexOf('/js/map-markers.js') < read('partials/place/map.php').indexOf('/js/place-map.js'));

assert.equal(markerLibrary.siteRecord({seasonal_operating_status:'closed'}).operating_status, 'seasonal');
assert.equal(markerLibrary.siteRecord({is_closed:true, operating_status:'temporary', seasonal_operating_status:'closed'}).operating_status, 'temporary');
assert.match(markerLibrary.svg('site', markerLibrary.siteRecord({is_closed:true, operating_status:'temporary'})), /stroke="#ef4444"/);
assert.match(read('js/place-campsite-points.js'), /LlamaScoutMarkers\.icon\(L, 'site'/);
assert.ok(read('api/place-campsite-points.php').indexOf('llama_site_can_read(') < read('api/place-campsite-points.php').indexOf('llama_campsite_closure_enrich('));

assert.equal(markerLibrary.status({is_saved:true}).outline, '#4294ff');
assert.equal(Array.from(markerLibrary.status({is_saved:true,is_featured:true}).right).join(','), 'saved,featured');
assert.equal(markerLibrary.status({is_saved:true,is_closed:true}).outline, '#ef4444');
const savedApi = read('api/places.php');
assert.ok(savedApi.indexOf('places_map(true,') < savedApi.indexOf('llama_saved_enrich_map_places('));
assert.match(savedApi, /llama_saved_enrich_map_places\(db\(\), \$places, \$viewerUserId\)/);
assert.match(read('app/saved-places.php'), /SELECT place_id FROM user_saved_places WHERE user_id = \?/);
assert.match(read('partials/place/map.php'), /\$placeMarker\['is_saved'\] = !empty\(\$isSaved\)/);
assert.match(read('account/index.php'), /\/map\.php\?saved=1#map-explorer/);
assert.match(mapJs, /savedOnly && !isSavedPlace\(place\)/);
assert.match(mapJs, /savedOnly \|\| requestId !== resourceRequestId/);
assert.match(mapJs, /if \(savedOnly\) return; \/\/ Do not overwrite/);

const displayMap = read('map.php');
assert.match(displayMap, /\['places' => 'Places', 'resources' => 'Resources', 'status' => 'Status'\]/);
assert.match(displayMap, /class="map-tools-control map-layer-toolbar"/);
assert.match(displayMap, /class="map-tools-panel map-layer-panel"[^\n]+ hidden>/);
assert.doesNotMatch(displayMap, /class="map-count-badge"|data-map-scroll=|Stored Place locations/);
assert.match(read('css/map-tools.css'), /\.map-layer-toolbar \.map-tools-panel\s*\{\s*top: auto;\s*bottom: calc\(100% \+ 7px\)/);
assert.match(resourceMap, /bottom: var\(--map-display-controls-offset, 74px\)/);
assert.match(mapJs, /setOpenGroup\(activeLayerGroup === group \? null : group\)/);
assert.match(mapJs, /setAttribute\('aria-expanded', String\(open\)\)/);
assert.match(mapJs, /document\.addEventListener\('keydown', event =>/);
assert.match(mapJs, /preferences\.matchesPlaceGroup\(place, placeFilters\)/);
assert.match(mapJs, /preferences\.matchesStatus\(place, statusFilters\)/);
assert.match(mapJs, /LlamaScoutMarkers\.statusIcon\(key\)/);
assert.match(markerLibrary.statusIcon('featured'), /#226cd4/);
assert.match(markerLibrary.statusIcon('seasonal'), /#be292e/);
assert.equal(markerLibrary.statusIcon('constructor'), '');

assert.ok(read('map.php').indexOf('/js/map-place-clusters.js') < read('map.php').indexOf('/js/map.js'));
assert.match(mapJs, /filteredPlaces = places\.filter\(matches\)/);
assert.match(mapJs, /placeClusters\.plan\(filteredPlaces,map\.getZoom\(\),padded\)/);
assert.match(mapJs, /places = placeClusters\.uniquePlaces\(data\.places\)/);
assert.match(mapJs, /visiblePlaces\.slice\(0,placeClusters\.CARD_LIMIT\)/);
assert.match(mapJs, /map\.on\('moveend', \(\) => \{\s*if \(!placesLoaded\) return;\s*renderPlaceMarkers\(\)/);
assert.match(read('map.php'), /id="place-results-summary"/);
assert.match(resourceMap, /\.map-place-cluster\s*\{/);
assert.match(read('api/places.php'), /places_map\(true, \$viewerUserId > 0 \? \$viewerUserId : null\)/);

const fakeLeaflet = {divIcon: options => options};
const sharedAttached = markerLibrary.featureIcon(fakeLeaflet, {feature_type:'facility_area',resource_type:'water_station',marker_service_type:'potable_water'});
assert.match(sharedAttached.html, /<rect/);
assert.match(sharedAttached.html, /#9765cb/);
assert.match(sharedAttached.html, /at-water-tap\.svg/);
assert.deepEqual(Array.from(sharedAttached.iconAnchor), [13,13]);
assert.match(markerLibrary.featureIcon(fakeLeaflet, {feature_type:'camping_site'}).html, /#d78218/);
assert.match(markerLibrary.featureIcon(fakeLeaflet, {feature_type:'place_boundary'}, {type:'fairgrounds'}).html, /ferris-wheel\.svg/);
assert.match(markerLibrary.icon(fakeLeaflet,'attached',{service_type:'shower'}).html, /at-shower-facilities\.svg/);
assert.match(markerLibrary.featureIcon(fakeLeaflet, {feature_type:'facility_area',facility_kind:'toilet'}).html, /at-toilet\.svg/);
const adminMarkerWindow = {location:{hostname:'admin.llamascout.com'}};
require('node:vm').runInNewContext(read('js/map-markers.js'), {window:adminMarkerWindow});
assert.match(adminMarkerWindow.LlamaScoutMarkers.icon(fakeLeaflet,'resource',{resource_type:'water_station'}).html, /https:\/\/llamascout\.com\/assets\/icons\/at-water-tap\.svg/);
const editorMap = read('js/place-map-editor.js');
const editorPage = read('place-map-editor.php');
assert.ok(editorPage.indexOf('/js/map-markers.js') < editorPage.indexOf('/js/place-map-editor.js'));
assert.match(editorMap, /draggable:true, icon:sharedMarkers\.icon\(L,'attached'/);
assert.match(editorMap, /resourcePreview\.on\('dragend'/);
assert.match(editorPage, /data-place-pin-edit disabled>Move Place pin/);
assert.match(editorMap, /placePinPreview\.on\('dragend'/);
assert.match(editorMap, /if \(placePinEditing\) \{\s*L\.DomEvent\.stopPropagation\(event\);/);
assert.match(editorMap, /action:'save_place_point', latitude:point\.lat\.toFixed\(7\), longitude:point\.lng\.toFixed\(7\)/);
assert.match(editorMap, /expected_latitude:savedPlacePoint\.lat, expected_longitude:savedPlacePoint\.lng/);
assert.match(editorMap, /placeMarker\.setLatLng\(savedPlacePoint\)/);
const pinApi = read('app/place-map-features-endpoint.php');
const pinAction = pinApi.slice(pinApi.indexOf("if ($action === 'save_place_point')"),pinApi.indexOf("if (in_array($action, ['save_resource_point'"));
assert.match(pinAction, /!user_is_admin\(\$userId\) && !user_is_owner\(\$userId\)/);
assert.match(pinAction, /SELECT latitude, longitude FROM places WHERE id = \? FOR UPDATE/);
assert.match(pinAction, /llama_place_report_publish_data\(\$db, \$placeId, \$coordinates \+ \['_answer_state'=>\[\]\], \['latitude','longitude'\]\)/);
assert.doesNotMatch(pinAction, /UPDATE place_campsites|UPDATE resources|UPDATE place_map_features/);
assert.ok(pinApi.indexOf('community_verify_csrf(') < pinApi.indexOf("if ($action === 'save_place_point')"));
assert.match(editorMap, /if \(handlePointPlacement\(event\)\) return;/);
assert.match(editorMap, /sharedMarkers\.icon\(L,'site'/);
assert.match(read('app/place-map-resources.php'), /SELECT id, name, resource_type, marker_service_type/);
assert.match(fullPlaceMap, /LlamaScoutMarkers\.featureIcon\(L, feature, markerRecord\)/);
assert.match(placeMap, /data-marker-service=/);
assert.match(read('js/resource-location-map.js'), /LlamaScoutMarkers\.icon\(L, 'resource'/);
assert.match(read('js/map-contribute.js'), /LlamaScoutMarkers\.featureIcon\(L,feature,placeRecord\),interactive:false/);
assert.match(read('js/admin/place-map.js'), /sharedMarkers\.icon\(L,'attached',facility\)/);
assert.match(read('js/admin/place-map.js'), /pin\.getElement\(\)\?\.classList\.toggle\('is-map-selected'/);

const affiliateIcon = markerLibrary.statusIcon('affiliate');
assert.match(affiliateIcon, /#a47b09/);
assert.match(affiliateIcon, /stroke-linecap="round"/);
assert.doesNotMatch(affiliateIcon, />A<\/text>/);
assert.match(markerLibrary.svg('place', {type:'rv-park-resort',map_partner:{relationship:'affiliate'}}), /#a47b09/);
