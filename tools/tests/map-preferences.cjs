const assert = require('node:assert/strict');
const prefs = require('../../js/map-preferences.js');

const map = new Map();
const storage = {getItem: key => map.get(key) ?? null, setItem: (key, value) => map.set(key,value)};
assert.equal(prefs.readLayer(storage), 'auto');
prefs.saveLayer(storage, 'street');
assert.equal(prefs.readLayer(storage, ['auto', 'street', 'satellite']), 'street');
const reopenedStorage = {getItem: key => map.get(key) ?? null};
assert.equal(prefs.readLayer(reopenedStorage), 'street');
prefs.saveLayer(storage, 'dark');
assert.equal(prefs.readLayer(storage, ['street', 'satellite'], 'street'), 'street');
assert.equal(prefs.readLayer(storage), 'dark', 'unavailable layer fallback does not overwrite the choice');
prefs.saveLayer(storage, 'bogus');
assert.equal(prefs.readLayer(storage), 'dark');
prefs.saveLayer(storage, 'auto');
assert.equal(prefs.readLayer(storage), 'auto');
assert.equal(prefs.readLayer(null), 'auto');
assert.equal(prefs.readView(storage),null);
assert.deepEqual(prefs.readFilters(storage),Object.keys(prefs.groups));
prefs.saveFilters(storage,[]);
assert.deepEqual(prefs.readFilters(storage),[], "explicit Hide All survives reopening");
prefs.saveView(storage,{lat:37.3,lng:-107.4,zoom:12});
assert.deepEqual(prefs.readView(storage),{lat:37.3,lng:-107.4,zoom:12});
prefs.saveView(storage,{lat:40,lng:253,zoom:10});
assert.deepEqual(prefs.readView(storage),{lat:40,lng:-107,zoom:10});
prefs.saveView(storage,{lat:95,lng:0,zoom:10});
assert.equal(prefs.readView(storage).lat,40);
map.set('llama-map-view-v1','{"lat":37,"lng":-107,"zoom":99}');
assert.equal(prefs.readView(storage),null);
map.set('llama-map-view-v1','broken JSON');
assert.equal(prefs.readView(storage),null);
prefs.saveFilters(storage,['water','laundry','water','invalid','__proto__']);
assert.deepEqual(prefs.readFilters(storage),['water','laundry']);
assert.deepEqual([...prefs.serviceTypes(['water'])],['water_fill']);
const resource = {marker_service_type:'fuel',services:[{service_type:'fuel'},{service_type:'potable_water'},{service_type:'shower'}]};
assert.equal(prefs.matchingService(resource,[]),null);
assert.equal(prefs.matchingService(resource,['water']),null);
assert.deepEqual([...prefs.serviceTypes(['bottle_refill'])],['bottle_refill']);
assert.equal(prefs.matchingService({services:[{service_type:'bottle_refill'}]},['bottle_refill']),'bottle_refill');
assert.equal(prefs.matchingService(resource,['water','fuel']),'fuel');
assert.equal(prefs.matchingService(resource,['laundry']),null);
assert.deepEqual([...prefs.serviceTypes(['pool'])],['pool']);
assert.equal(prefs.matchingService({marker_service_type:'shower',services:[{service_type:'pool'},{service_type:'shower'}]},['pool']),'pool');
assert.equal(prefs.matchingService(resource,['pool']),null);
assert.equal(prefs.matchingService({services:[{service_type:'water_fill'}]},['water']),'water_fill');
assert.equal(prefs.matchingService({services:[{service_type:'recycling'}]},['other']),'recycling');
assert.equal(prefs.readView(null),null);
assert.deepEqual(prefs.readFilters(null),Object.keys(prefs.groups));
assert.doesNotThrow(()=>prefs.saveView(null,{lat:1,lng:2,zoom:3}));
assert.doesNotThrow(()=>prefs.saveFilters(null,['water']));
assert.deepEqual(prefs.initialView(null,{lat:33.7,lng:-114.2}),{lat:33.7,lng:-114.2,zoom:10});
assert.deepEqual(prefs.initialView({lat:40,lng:-107,zoom:13},{lat:33.7,lng:-114.2}),{lat:40,lng:-107,zoom:13});
assert.deepEqual(prefs.initialView(null,{lat:NaN,lng:-114.2}),{lat:39.5,lng:-98.35,zoom:4});
assert.deepEqual(prefs.initialView(null,{lat:99,lng:0}),{lat:39.5,lng:-98.35,zoom:4});
assert.deepEqual(prefs.initialView(null,{lat:0,lng:0}),{lat:39.5,lng:-98.35,zoom:4});
console.log('PASS: saved viewport, safe storage fallback, service groups and multi-service marker selection.');

const placeKeys = Object.keys(prefs.placeGroups);
const statusKeys = Object.keys(prefs.statusGroups);
assert.deepEqual(prefs.readPlaceFilters(storage),placeKeys);
assert.deepEqual(prefs.readStatusFilters(storage),statusKeys);
assert.equal(prefs.placeGroup({type:'dispersed-camping'}),'scout');
assert.equal(prefs.placeGroup({type:'church-parking'}),'parking');
assert.equal(prefs.placeGroup({type:'travel-center'}),'truck_stop');
assert.equal(prefs.placeGroup({type:'unrecognized'}),'other');
assert.equal(prefs.matchesPlaceGroup({type:'rv-park-resort'},['rv']),true);
assert.equal(prefs.matchesPlaceGroup({type:'rv-park-resort'},[]),false);
assert.equal(prefs.matchesStatus({},statusKeys),true);
assert.equal(prefs.matchesStatus({},[]),false);
assert.equal(prefs.matchesStatus({is_featured:true},['featured']),true);
assert.equal(prefs.matchesStatus({is_featured:true,camping_fee_status:'free'},['featured','paid']),false);
assert.equal(prefs.matchesStatus({is_featured:true,camping_fee_status:'mixed'},['featured','mixed']),true);
assert.equal(prefs.matchesStatus({is_closed:true,operating_status:'seasonal'},['seasonal']),true);
assert.equal(prefs.matchesStatus({is_closed:true,operating_status:'seasonal'},['closed']),false);
assert.equal(prefs.matchesStatus({is_closed:true,camping_fee_status:'paid'},statusKeys.filter(k=>k!=='closed')),false);
assert.equal(prefs.matchesStatus({camping_fee_status:'unknown'},['free']),false);
assert.equal(prefs.matchesStatus({camping_fee_status:'free'},['free']),true);
prefs.savePlaceFilters(storage,['rv','rv','unknown','__proto__']);
assert.deepEqual(prefs.readPlaceFilters(storage),['rv']);
prefs.saveStatusFilters(storage,[]);
assert.deepEqual(prefs.readStatusFilters(storage),[]);
prefs.saveStatusFilters(storage,['featured','invalid','featured']);
assert.deepEqual(prefs.readStatusFilters(storage),['featured']);
assert.deepEqual(prefs.readPlaceFilters(null),placeKeys);
assert.deepEqual(prefs.readStatusFilters(null),statusKeys);
console.log('PASS: map toolbar defaults, Place groups, overlapping status facets, unknown fees and persisted toggles.');

const clusters = require('../../js/map-place-clusters.js');
const place = (id,state,latitude,longitude,extra={}) => ({id,state,latitude,longitude,...extra});
const co1 = place(1,'CO',37.3,-107.4,{type:'dispersed-camping',is_saved:true});
const co2 = place(2,'Colorado',39.7,-105,{type:'rv-park-resort'});
const ut = place(3,'Utah',38.5,-109.6,{type:'developed-campground',is_closed:true});
const rows = [co1,co2,ut,place(4,'CO',null,-107),place(5,'CO',0,0),co1];
const national = clusters.plan(rows,4,[-90,-180,90,180]);
assert.equal(national.mode,'states');
assert.equal(national.clusters.length,2);
assert.equal(national.clusters.find(c=>c.state==='CO').count,2);
assert.equal(national.clusters.find(c=>c.state==='UT').count,1);
assert.equal(national.pins.length,0);
assert.equal(clusters.stateCode(' colorado '),'CO');
assert.equal(clusters.stateCode('constructor'),'');
assert.equal(clusters.uniquePlaces(rows).length,5);
assert.equal(clusters.coordinates({latitude:'',longitude:-107}),null);
assert.equal(clusters.coordinates({latitude:91,longitude:-107}),null);
assert.deepEqual(clusters.coordinates({latitude:0,longitude:-107}),[0,-107]);
const region = clusters.plan(rows,7,[-90,-180,90,180]);
assert.equal(region.mode,'regions');
assert.equal(region.clusters.reduce((n,c)=>n+c.count,0),3);
assert.deepEqual(region.clusters.map(c=>c.key),clusters.plan(rows,7,[36,-109,40,-104]).clusters.map(c=>c.key));
const local = clusters.plan(rows,10,[37,-108,38,-107]);
assert.equal(local.mode,'pins');
assert.equal(local.clusters.length,0);
assert.deepEqual(local.pins.map(p=>p.place.id),[1]);
const crowded = Array.from({length:401},(_,i)=>place(i+1,'CO',37.3+i*.000001,-107.4));
const dense = clusters.plan(crowded,10,[37,-108,38,-107]);
assert.equal(dense.mode,'dense');
assert.equal(dense.clusters.reduce((n,c)=>n+c.count,0)+dense.pins.length,401);
assert.equal(clusters.plan(crowded,20,[37,-108,38,-107]).pins.length,401);
assert.equal(clusters.nextZoom('states',4),6);
assert.equal(clusters.nextZoom('regions',7),9);
assert.equal(clusters.nextZoom('dense',19),20);
assert.equal(clusters.within([52,-179],[50,175,55,185]),true);
const alaska = clusters.plan([place(10,'AK',52,179),place(11,'Alaska',52,-179)],4,[-90,-180,90,180]).clusters[0];
assert.equal(alaska.count,2);
assert.equal(alaska.bounds[3]-alaska.bounds[1],2);
assert.equal(Math.abs(alaska.center[1]),180);
// Map uses the already-authorized dataset and applies user filters BEFORE planning.
const selected = rows.filter(p=>prefs.matchesPlaceGroup(p,['scout']) && p.is_saved);
assert.equal(clusters.plan(selected,4,[-90,-180,90,180]).clusters.reduce((n,c)=>n+c.count,0),1);
assert.equal(clusters.plan([],4,[-90,-180,90,180]).clusters.length,0);
console.log('PASS: state grouping, regional cells, local viewport pins, density fallback, accurate filtered counts and world wrap.');

// Exercise the real editor basemap switching module with Leaflet-like
// attribution reference counts. Source credit must survive tile removal.
{
    const fs = require('node:fs');
    const vm = require('node:vm');
    const path = require('node:path');
    const root = path.resolve(__dirname,'../..');
    const code = fs.readFileSync(path.join(root,'js/place-map-editor/map-styles.js'),'utf8');
    const window = {};
    vm.runInNewContext(code,{window});
    const credits = new Map();
    const add = credit => credits.set(credit,(credits.get(credit)||0)+1);
    const remove = credit => credits.set(credit,(credits.get(credit)||0)-1);
    const map = {
        attributionControl:{addAttribution:add},
        removeLayer:layer=>remove(layer.options.attribution)
    };
    const leaflet = {
        tileLayer:(url,options)=>({
            options,
            addTo(){add(options.attribution);return this;},
            bringToBack(){return this;},
            on(){return this;}
        })
    };
    const editor={querySelectorAll:()=>[],querySelector:()=>null};
    const styles=window.LlamaPlaceMapEditor.createMapStyles({editor,map,leaflet});
    const osm='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>';
    assert.equal(credits.get(osm),1,'Satellite starts with persistent OSM data credit');
    assert.equal(credits.get('Tiles &copy; Esri and imagery contributors'),1,'Satellite credit retained');
    styles.setMapStyle('street');
    assert.equal(credits.get(osm),2,'Street layer shares identical attribution entry');
    styles.setMapStyle('terrain');
    assert.equal(credits.get(osm),1,'Removing OSM street tiles cannot remove data credit');
    assert.equal(credits.get('Tiles &copy; Esri and contributors'),1,'Terrain credit retained');
    styles.setMapStyle('satellite');
    assert.equal(credits.get(osm),1,'Switching to satellite preserves OSM credit');
    for(const file of ['js/map.js','js/place-map.js','js/admin/place-map.js','admin/js/admin-nearby-place-map.js']){
        const source=fs.readFileSync(path.join(root,file),'utf8');
        assert.match(source,/map\.attributionControl\.addAttribution\(/,file+' adds persistent attribution');
        assert.ok(source.includes(osm),file+' links the copyright notice');
        assert.ok(source.includes('Esri'),file+' retains imagery provider credit');
    }
    console.log('PASS: persistent source attribution and basemap provider credits.');
}

// Place result cards share the grid row height; the inner content must
// stretch too so a second status badge cannot raise the shorter card's details.
{
    const css=require('node:fs').readFileSync(require('node:path').join(__dirname,'../../css/map.css'),'utf8');
    assert.match(css,/\.map-place-card\s*\{[^}]*display:\s*flex;[^}]*flex-direction:\s*column;/);
    assert.match(css,/\.map-place-card\s*>\s*\.map-result-card-content\s*\{[^}]*flex:\s*1 0 auto;/);
    assert.match(css,/\.map-result-card-content\s*\{[^}]*justify-content:\s*space-between;/);
}
