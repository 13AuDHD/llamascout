'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const read = file => fs.readFileSync(path.join(__dirname,'../..',file),'utf8');
const map = read('js/place-map.js');
const points = read('js/place-campsite-points.js');
const api = read('api/place-campsite-points.php');
const css = read('css/site/features/place-map-site-popup.css');
const start = map.indexOf('    const siteNumberMinZoom = ');
const end = map.indexOf('    window.LlamaScoutMap =',start);
assert.ok(start>=0 && end>start);
let zoom=16, visible, zoomEnd;
const fakeMap={getZoom:()=>zoom,on:(event,fn)=>{assert.equal(event,'zoomend');zoomEnd=fn;}};
const mapElement={classList:{toggle:(name,value)=>{assert.equal(name,'show-site-numbers');visible=value;}}};
const bind = vm.runInNewContext(map.slice(start,end)+'; bindSiteNumber',{
    map:fakeMap,mapElement,document:{createElement:()=>({textContent:''})},L:{point:(x,y)=>[x,y]}
});
assert.equal(visible,false);
zoom=18;zoomEnd();assert.equal(visible,true);
zoom=17;zoomEnd();assert.equal(visible,false);
let label,options;
const marker={options:{icon:{options:{iconSize:[32,32]}}},bindTooltip:(node,opts)=>{label=node.textContent;options=opts;}};
bind(marker,'018');assert.equal(label,'018');assert.deepEqual(options.offset,[0,18]);assert.equal(options.permanent,true);assert.equal(options.direction,'bottom');assert.equal(options.interactive,false);
label=undefined;bind(marker,'');assert.equal(label,undefined);
assert.match(points,/handle\.bindSiteNumber\(point, site\.site_code\)/);
assert.equal((api.match(/'site_code' => trim\(\(string\) \(\$row\['site_code'\]/g)||[]).length,2);
assert.match(api,/return llama_place_campsite_type_label\(\$value\)/);
assert.match(points,/markerStatus\.is_closed\s*\? 'place-map-site-popup-pill is-closed'/);
assert.match(css,/\.place-map-site-popup-pill\.is-closed\s*\{[^}]*background: #b91c1c/);
assert.match(css,/\.leaflet-container\.show-site-numbers \.leaflet-tooltip\.place-map-site-number/);
assert.equal((read('partials/place/gallery.php').match(/>Place Gallery<\/h2>/g)||[]).length,2);
console.log('PASS: close-zoom Site numbers, canonical Site labels, closure pill, and Place Gallery heading');

const browser = read('js/place-campsites.js');
const siteCatalog = read('api/place-campsites.php');
const siteService = read('app/place-campsites.php');
const cardCss = read('css/site/features/place-campsites.css');
assert.match(siteCatalog,/\$heroImages = \$canRead \? llama_place_campsite_hero_images/);
assert.match(api,/\$heroImages = \$canRead \? llama_place_campsite_hero_images/);
assert.equal((siteCatalog.match(/'hero_image' =>/g)||[]).length,1);
assert.match(siteService,/ORDER BY campsite_id ASC, is_featured DESC, sort_order ASC, id ASC/);
assert.match(browser,/if \(hasCompleteAccess\) addSiteCardPhoto\(/);
const photoStart = browser.indexOf('    const addSiteCardPhoto =');
const photoEnd = browser.indexOf('    const cellSignal =',photoStart);
let image;
const addPhoto = vm.runInNewContext(browser.slice(photoStart,photoEnd)+'; addSiteCardPhoto',{
    URL,window:{location:{origin:'https://llamascout.com'}},
    document:{createElement(tag){assert.equal(tag,'img');image={addEventListener(event,callback){this[event]=callback;},remove(){this.removed=true;}};return image;}}
});
const classes=new Set();
const button={classList:{add:c=>classes.add(c),remove:c=>classes.delete(c)},appendChild(node){this.photo=node;}};
addPhoto(button,null);assert.equal(button.photo,undefined);
addPhoto(button,'javascript:alert(1)');assert.equal(button.photo,undefined);
addPhoto(button,'//other.example/photo.jpg');assert.equal(button.photo,undefined);
addPhoto(button,'/uploads/site-hero.jpg');
assert.equal(button.photo.src,'https://llamascout.com/uploads/site-hero.jpg');
assert.equal(button.photo.loading,'lazy');
assert.equal(button.photo.width,64);
assert.ok(classes.has('has-site-photo'));
button.photo.error();assert.ok(button.photo.removed);assert.ok(!classes.has('has-site-photo'));
assert.match(cardCss,/grid-template-columns: minmax\(0, 1fr\) 64px/);
assert.match(cardCss,/object-fit: cover/);
console.log('PASS: Site card hero uses shared authorized image, lazy loading and broken-image fallback');
