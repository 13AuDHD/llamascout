const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const sharedCode = read('js/place-map-editor/map-styles.js');
const inspectorCode = read('js/admin/ridb-facility-map.js');
const page = read('admin/ridb-facility.php');
const header = read('admin/_header.php');
const css = read('css/admin/pages/ridb-facility.css');

const addresses = page.indexOf('<h2>Addresses</h2>');
const mapSection = page.indexOf('data-ridb-facility-map');
const sourceSummary = page.indexOf('ridb-source-summary');
const activities = page.indexOf('ridb-source-activities');
assert.ok(sourceSummary >= 0 && sourceSummary < activities && activities < addresses && addresses < mapSection);
assert.match(page, /llama_ridb_import_coordinate_pair\(\$latitude, \$longitude\)/);
assert.ok(page.includes('if ($ridbFacilityMapReady): ?>\n<script src="https://unpkg.com/leaflet@1.9.4'));
assert.ok(header.includes("$adminScriptName === 'ridb-facility.php' && !empty($ridbFacilityMapReady)"));
assert.match(css, /height:\s*clamp\(200px, 26vh, 260px\)/);

function fixture({lat = '32.6736', lng = '-93.3056', available = true} = {}) {
    const canvas = {dataset: {latitude: lat, longitude: lng, name: 'Beaver Dam Campground'}};
    const status = {textContent: ''};
    const button = style => ({
        dataset: {mapStyle: style},
        disabled: true,
        active: false,
        attributes: {},
        handlers: {},
        classList: {toggle: () => {}},
        setAttribute(key, value) { this.attributes[key] = value; },
        addEventListener(key, fn) { this.handlers[key] = fn; },
        click() { if (!this.disabled) this.handlers.click?.(); }
    });
    const buttons = ['street', 'satellite'].map(button);
    const editor = {
        querySelector: selector => selector === '[data-ridb-map-canvas]' ? canvas : status,
        querySelectorAll: () => buttons,
    };
    const map = {
        center: null,
        zoom: null,
        options: null,
        layers: [],
        credits: [],
        markers: [],
        attributionControl: {addAttribution(credit) { map.credits.push(credit); }},
        setView(point, zoom) { this.center = Array.from(point); this.zoom = zoom; return this; },
        removeLayer(layer) { this.layers = this.layers.filter(item => item !== layer); }
    };
    const leaflet = {
        map(element, options) { assert.equal(element, canvas); map.options = options; return map; },
        tileLayer(url, options) {
            return {
                url, options, handlers: {},
                addTo(target) { target.layers.push(this); return this; },
                bringToBack() { return this; },
                on(key, handler) { this.handlers[key] = handler; return this; },
            };
        },
        marker(point, options) {
            return {addTo(target) { target.markers.push({point: Array.from(point), options}); return this; }};
        }
    };
    const window = available ? {L: leaflet} : {};
    const context = {window, document: {querySelector: () => editor}};
    vm.runInNewContext(sharedCode, context);
    vm.runInNewContext(inspectorCode, context);
    return {map, status, buttons, window, leaflet, editor};
}

const {map, status, buttons} = fixture();
assert.deepEqual(map.center, [32.6736, -93.3056]);
assert.equal(map.zoom, 16);
assert.equal(map.options.zoomControl, true);
assert.equal(map.options.scrollWheelZoom, false);
assert.equal(map.layers.length, 1);
assert.match(map.layers[0].url, /tile\.openstreetmap\.org/);
assert.match(map.layers[0].options.attribution, /OpenStreetMap/);
assert.deepEqual(map.markers[0].point, map.center);
assert.equal(map.markers[0].options.draggable, false);
assert.equal(buttons[0].attributes['aria-pressed'], 'true');
assert.equal(buttons[1].attributes['aria-pressed'], 'false');
assert.ok(buttons.every(button => !button.disabled));

buttons[1].click();
assert.equal(map.layers.length, 1);
assert.match(map.layers[0].url, /World_Imagery/);
assert.match(map.layers[0].options.attribution, /Esri/);
assert.equal(buttons[1].attributes['aria-pressed'], 'true');
for (let i = 0; i < 3; i++) map.layers[0].handlers.tileerror();
assert.match(status.textContent, /Satellite tiles are unavailable/);
buttons[0].click();
assert.match(map.layers[0].url, /openstreetmap/);
map.layers[0].handlers.tileload();
assert.equal(status.textContent, '');
assert.deepEqual(map.center, [32.6736, -93.3056], 'Layer changes preserve view');
assert.equal(map.markers.length, 1);
assert.equal(buttons[0].attributes['aria-pressed'], 'true');

for (const options of [{lat: '0', lng: '0'}, {lat: ''}, {lat: '91'}, {lng: '-181'}, {lat: 'bad'}, {available: false}]) {
    const invalid = fixture(options);
    assert.equal(invalid.map.center, null);
    assert.ok(invalid.buttons.every(button => button.disabled));
    assert.match(invalid.status.textContent, /Facility map unavailable/);
}
const existing = fixture();
const styles = existing.window.LlamaPlaceMapEditor.createMapStyles({
    editor: existing.editor, map: existing.map, leaflet: existing.leaflet
});
assert.equal(styles.getMapStyle(), 'satellite', 'Existing map editor keeps its original default');
console.log('PASS: compact RIDB facility map placement, Street default, satellite switching, zoom, attribution, invalid GPS and existing map-editor default.');
