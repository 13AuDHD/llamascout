'use strict';
const assert=require('node:assert/strict');
const road=require('../../js/dispersed-road-state.js');
const coords=[[-107.04,37.01],[-107.02,37.01],[-107,37.01]];
assert.deepEqual(road.split(coords,[-107.03,37.0101]),[[coords[0],[-107.03,37.01]],[[-107.03,37.01],coords[1],coords[2]]]);
assert.deepEqual(road.split(coords,coords[1]),[coords.slice(0,2),coords.slice(1)]);
assert.equal(road.split(coords,coords[0]),null);
assert.equal(road.split(coords,coords[2]),null);
const s={status:'scouted',land:'usfs'};
const date='2027-01-10';
assert.equal(road.status(s,date),'scouted');
assert.equal(road.status({...s,land:'private_unknown'},date),'unknown');
assert.equal(road.status({...s,status:'excluded'},date),'unknown');
assert.equal(road.status({...s,land:'unverified'},date),'unknown');
const closed={...s,closure:{status:'temporary',closure_began:'2027-01-01',expected_reopening:'2027-02-01'}};
assert.equal(road.status(closed,'2026-12-31'),'scouted');
assert.equal(road.status(closed,date),'closed');
assert.equal(road.status(closed,'2027-02-01'),'scouted');
assert.equal(road.status({...closed,land:'private_unknown'},date),'closed');
assert.equal(road.status(s,date,true),'closed');
assert.equal(road.status({...s,closure:{status:'permanent'}},date),'closed');
assert.equal(road.status({...s,status:'unknown'},date),'unknown');
console.log('Road split and three-color closure semantics passed');

const annual={...s,closure:{status:'seasonal',repeat_annually:true,start_mmdd:'11-01',reopen_mmdd:'05-15'}};
for(const year of ['2026','2027','2028','2030']){
    assert.equal(road.status(annual,year+'-10-31'),'scouted');
    assert.equal(road.status(annual,year+'-11-01'),'closed');
    assert.equal(road.status(annual,year+'-01-01'),'closed');
    assert.equal(road.status(annual,year+'-05-14'),'closed');
    assert.equal(road.status(annual,year+'-05-15'),'scouted');
}
const summer={...annual,closure:{...annual.closure,start_mmdd:'06-01',reopen_mmdd:'09-01'}};
assert.equal(road.status(summer,'2028-01-01'),'scouted');
assert.equal(road.status(summer,'2028-06-01'),'closed');
assert.equal(road.status(summer,'2028-09-01'),'scouted');
const leap={...annual,closure:{...annual.closure,start_mmdd:'02-29',reopen_mmdd:'04-01'}};
assert.equal(road.status(leap,'2027-02-28'),'scouted');
assert.equal(road.status(leap,'2027-03-01'),'closed');
assert.equal(road.status(leap,'2028-02-29'),'closed');
assert.equal(road.status({...annual,land:'private_unknown'},'2027-05-15'),'unknown');
assert.equal(road.status(annual,'2027-05-15',true),'closed');
console.log('Annual seasonal closure recurrence passed');

// Guard against reusing the polygon editor's absolute-positioned toolbar.
const fs=require('node:fs'),path=require('node:path');
const root=path.resolve(__dirname,'../..');
const page=fs.readFileSync(path.join(root,'place-road-editor.php'),'utf8');
const css=fs.readFileSync(path.join(root,'css/site/pages/place-map-editor.css'),'utf8');
const toolbar=page.match(/<div class="dispersed-road-toolbar"[^>]*>([\s\S]*?)<\/div>/);
assert.ok(toolbar,'Road editor uses a dedicated toolbar');
for(const control of ['data-road-new','data-road-finish','data-road-undo','data-road-cancel','data-road-find'])assert.ok(toolbar[1].includes(control),control+' is in the toolbar');
assert.ok(page.indexOf(toolbar[0])<page.indexOf('id="road-editor-map"'),'Toolbar precedes the map');
const style=css.match(/\.dispersed-road-toolbar\s*\{([^}]+)\}/);
assert.ok(style&&/position:\s*static/.test(style[1])&&/flex-wrap:\s*wrap/.test(style[1]),'Toolbar stays in normal flow and wraps');
assert.ok(!page.includes('class="mapped-area-map-toolbar"'),'Road editor does not use the absolute polygon toolbar');
console.log('Road editor visible toolbar layout contract passed');

assert.equal(road.name({label:'East spur',road_name:'Reference'},0),'East spur');
assert.deepEqual(road.access({clearance:'required',drive:'recommended'}),['High clearance required','4WD recommended']);
assert.deepEqual(road.access({}),[]);
assert.match(road.description({...s,label:'East spur',clearance:'required'},0,date),/East spur.*High clearance required/);

const linked={...s,closed_season_ids:[42,73]};
assert.equal(road.status(linked,date,false,42),'closed');
assert.equal(road.status(linked,date,false,73),'closed');
assert.equal(road.status(linked,date,false,41),'scouted');
assert.equal(road.status(linked,date,false,0),'scouted');
assert.equal(road.status(linked,date,true,41),'closed');
assert.match(road.label(linked,date,false,42),/current Place season/);
assert.equal(road.status({...linked,land:'private_unknown'},date,false,41),'unknown');

const center=[{x:0,y:0},{x:100,y:0}];
assert.deepEqual(road.corridorEdges(center,8),[[{x:0,y:8},{x:100,y:8}],[{x:0,y:-8},{x:100,y:-8}]]);
const bent=road.corridorEdges([{x:0,y:0},{x:100,y:0},{x:100,y:100}],8);
assert.deepEqual(bent[0],[{x:0,y:8},{x:92,y:8},{x:92,y:100}]);
assert.deepEqual(road.corridorEdges([{x:0,y:0},{x:0,y:0}],8),[[],[]]);
const sharp=road.corridorEdges([{x:0,y:0},{x:100,y:0},{x:0,y:1}],8);
for(const edge of sharp)for(const p of edge)assert.ok(Number.isFinite(p.x)&&Number.isFinite(p.y)&&p.x<=116);
assert.deepEqual(center,[{x:0,y:0},{x:100,y:0}],'Renderer never modifies centerline');
const made=[],listeners=new Set();
let zoom=15;
const fakeMap={getZoom:()=>zoom,project:p=>({x:p[1]*zoom,y:p[0]*zoom}),unproject:p=>[p.y/zoom,p.x/zoom],on:(name,fn)=>listeners.add(fn),off:(name,fn)=>listeners.delete(fn)};
const fakeL={latLng:p=>p,point:(x,y)=>({x,y}),polyline:(coords,options)=>{const line={coords,options,setLatLngs(p){this.coords=p;}};made.push(line);return line;},layerGroup:()=>{const hooks={};return {addLayer(){},on(event,fn){hooks[event]=fn;},addTo(parent){parent.group=this;hooks.add();},remove(){hooks.remove();}};}};
const target={};
const hit=road.addCorridor(fakeL,fakeMap,target,[[0,0],[0,10]],'closed');
assert.equal(made.length,7);
assert.equal(hit.options.opacity,0);
assert.equal(hit.options.interactive,true);
assert.ok(made.slice(0,6).every(line=>!line.options.interactive&&line.options.color===road.colors.closed));
assert.ok(made.slice(0,6).every(line=>line.coords.length===2&&line.coords.every(p=>p[0]!==0)));
assert.equal(listeners.size,1);
const previous=made[0].coords[0][0];zoom=17;for(const fn of listeners)fn();
assert.notEqual(made[0].coords[0][0],previous);
target.group.remove();assert.equal(listeners.size,0);
for(const file of ['js/place-road-editor.js','js/place-dispersed-roads.js','js/admin/place-map.js'])assert.match(fs.readFileSync(path.join(root,file),'utf8'),/roadUI\.addCorridor\(/);
console.log('PASS: hollow road corridor, bounded corner offsets, transparent click target and zoom lifecycle');

const durfield={status:'scouted',land:'blm',closed_season_ids:[102]};
assert.equal(road.status(durfield,'2026-12-14',true,0),'closed');
assert.equal(road.status(durfield,'2026-12-14',false,101),'scouted');
assert.equal(road.status({...durfield,land:'unverified'},'2026-12-14',false,101),'unknown');
assert.equal(road.status(durfield,'2026-12-14',false,102),'closed');
assert.equal(road.status({...durfield,closure:{status:'temporary'}},'2026-12-14',false,101),'closed');
const mapPartial=fs.readFileSync(path.join(root,'partials/place/map.php'),'utf8');
assert.match(mapPartial,/llama_road_map_season_preview\(/);
assert.match(mapPartial,/'place_closed'=>\$dispersedRoadView\['place_closed'\]/);
assert.match(mapPartial,/'current_season_id'=>\$dispersedRoadView\['season_id'\]/);

const local={status:'scouted',land:'unverified',reported_land:'blm'};
assert.equal(road.status(local,'2026-06-01'),'scouted');
assert.equal(road.landLabel(local),'BLM');
assert.equal(road.landLabel({...local,land:'blm'}),'BLM');
assert.equal(road.landLabel({land:'usfs'}),'USFS');
assert.equal(road.status({...local,land:'private_unknown'},'2026-06-01'),'unknown');
assert.equal(road.status({...local,land:'usfs'},'2026-06-01'),'unknown');
assert.equal(road.status({...local,reported_land:'private_unknown',land:'blm'},'2026-06-01'),'unknown');
assert.equal(road.status(local,'2026-12-14',true),'closed');
assert.match(page,/data-road-land-all/);
assert.match(page,/data-road-land-apply/);

function popupElement(tag){
    return {tag,className:'',textContent:'',children:[],append(...nodes){this.children.push(...nodes);}};
}
const popupDoc={createElement:popupElement};
const cardText=node=>[node.textContent,...node.children.flatMap(cardText)].filter(Boolean);
const roadCard=road.popupCard(popupDoc,{label:'Silver Hills Rd.',status:'scouted',land:'unverified',reported_land:'blm',clearance:'standard',drive:'two_wheel'},0,'2026-07-01');
assert.deepEqual(cardText(roadCard),['Dispersed camping road','Silver Hills Rd.','Reported open camping','Land management','BLM','Clearance','Standard clearance','Drive type','2WD suitable','Check current camping rules.']);
assert.equal(roadCard.children[2].className,'road-map-popup-status is-scouted');
const closedCard=road.popupCard(popupDoc,{...local,label:'<b>Road</b>',closure:{status:'permanent',reason:'<img src=x>'},clearance:'required'},0,'2026-07-01');
assert.equal(closedCard.children[2].className,'road-map-popup-status is-closed');
assert.ok(cardText(closedCard).includes('Closed: <img src=x>'));
assert.ok(cardText(closedCard).includes('<b>Road</b>'));
assert.ok(cardText(closedCard).includes('High clearance required'));
assert.ok(!cardText(closedCard).includes('Check current camping rules.'));
assert.equal(road.popupOptions(true).className,'road-map-popup-shell');
assert.ok(road.popupOptions(true).autoPanPaddingTopLeft[1]>road.popupOptions().autoPanPaddingTopLeft[1]);
for(const file of ['js/place-dispersed-roads.js','js/admin/place-map.js'])assert.match(fs.readFileSync(path.join(root,file),'utf8'),/roadUI\.popupCard\(/);
console.log('Road popup cards use structured, safely rendered status and access details');
