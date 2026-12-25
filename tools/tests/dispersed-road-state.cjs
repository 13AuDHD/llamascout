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
const shown=(section,today=date,placeClosed=false,seasonId=0,placeOpen=true)=>road.status(section,today,placeClosed,seasonId,placeOpen);
// Camping reports and land management never establish a road schedule.
assert.equal(road.status(s,date),'unknown');
assert.equal(road.status({...s,status:'excluded'},date),'unknown');
for(const land of ['usfs','blm','unverified','private_unknown']){
    for(const status of ['scouted','unknown','excluded']){
        assert.equal(shown({status,land}),'open');
        assert.equal(shown({status,land},date,false,0,false),'unknown');
        assert.equal(shown({status,land},date,true),'closed');
    }
}
assert.equal(road.campingLabel({...s,land:'private_unknown'}),'Private or unsuitable land; do not camp here');
assert.equal(road.campingLabel({...s,status:'excluded'}),'Not a camping section');
assert.match(road.campingLabel({...s,land:'unverified'}),/Camping permission unverified/);
const closed={...s,closure:{status:'temporary',closure_began:'2027-01-01',expected_reopening:'2027-02-01'}};
assert.equal(shown(closed,'2026-12-31'),'open');
assert.equal(shown(closed,date),'closed');
assert.equal(shown(closed,'2027-02-01'),'open');
assert.equal(shown(closed,'2027-02-01',false,0,false),'unknown');
assert.equal(shown({...closed,land:'private_unknown'},date),'closed');
assert.equal(shown({...s,closure:{status:'permanent'}},date),'closed');
console.log('Road split and three-color scheduled-access semantics passed');

const annual={...s,closure:{status:'seasonal',repeat_annually:true,start_mmdd:'11-01',reopen_mmdd:'05-15'}};
for(const year of ['2026','2027','2028','2030']){
    assert.equal(shown(annual,year+'-10-31'),'open');
    assert.equal(shown(annual,year+'-11-01'),'closed');
    assert.equal(shown(annual,year+'-01-01'),'closed');
    assert.equal(shown(annual,year+'-05-14'),'closed');
    assert.equal(shown(annual,year+'-05-15'),'open');
}
const summer={...annual,closure:{...annual.closure,start_mmdd:'06-01',reopen_mmdd:'09-01'}};
assert.equal(shown(summer,'2028-01-01'),'open');
assert.equal(shown(summer,'2028-06-01'),'closed');
assert.equal(shown(summer,'2028-09-01'),'open');
const leap={...annual,closure:{...annual.closure,start_mmdd:'02-29',reopen_mmdd:'04-01'}};
assert.equal(shown(leap,'2027-02-28'),'open');
assert.equal(shown(leap,'2027-03-01'),'closed');
assert.equal(shown(leap,'2028-02-29'),'closed');
assert.equal(shown({...annual,land:'private_unknown'},'2027-05-15'),'open');
assert.equal(shown(annual,'2027-05-15',true),'closed');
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
assert.equal(shown(linked,date,false,42),'closed');
assert.equal(shown(linked,date,false,73),'closed');
assert.equal(shown(linked,date,false,41),'open');
assert.equal(shown(linked,date,false,[41,42]),'closed');
assert.equal(shown(linked,date,false,0),'open');
assert.equal(shown(linked,date,true,41),'closed');
assert.match(road.label(linked,date,false,42),/current Place season/);
assert.equal(shown({...linked,land:'private_unknown'},date,false,41),'open');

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
assert.equal(shown(durfield,'2026-12-14',true,0),'closed');
assert.equal(shown(durfield,'2026-12-14',false,101),'open');
assert.equal(shown({...durfield,land:'unverified'},'2026-12-14',false,101),'open');
assert.equal(shown(durfield,'2026-12-14',false,102),'closed');
assert.equal(shown({...durfield,closure:{status:'temporary'}},'2026-12-14',false,101),'closed');
const mapPartial=fs.readFileSync(path.join(root,'partials/place/map.php'),'utf8');
assert.match(mapPartial,/llama_road_map_season_preview\(/);
assert.match(mapPartial,/'place_closed'=>\$dispersedRoadView\['place_closed'\]/);
assert.match(mapPartial,/'current_season_id'=>\$dispersedRoadView\['season_id'\]/);

const local={status:'scouted',land:'unverified',reported_land:'blm'};
assert.equal(road.status(local,'2026-06-01'),'unknown');
assert.equal(shown(local,'2026-06-01'),'open');
assert.equal(road.landLabel(local),'BLM');
assert.equal(road.landLabel({...local,land:'blm'}),'BLM');
assert.equal(road.landLabel({land:'usfs'}),'USFS');
assert.equal(shown({...local,land:'private_unknown'},'2026-06-01'),'open');
assert.equal(shown({...local,land:'usfs'},'2026-06-01'),'open');
assert.equal(shown({...local,reported_land:'private_unknown',land:'blm'},'2026-06-01'),'open');
assert.equal(road.status(local,'2026-12-14',true),'closed');
assert.match(page,/data-road-land-all/);
assert.match(page,/data-road-land-apply/);

function popupElement(tag){
    return {tag,className:'',textContent:'',children:[],append(...nodes){this.children.push(...nodes);}};
}
const popupDoc={createElement:popupElement};
const cardText=node=>[node.textContent,...node.children.flatMap(cardText)].filter(Boolean);
const roadCard=road.popupCard(popupDoc,{label:'Mount Elbert FR 125.B',status:'unknown',land:'unverified'},0,'2026-12-22',false,101,null,true);
assert.deepEqual(cardText(roadCard),['Mount Elbert FR 125.B','Road scheduled open','Land manager','Land unverified','Camping','Unverified','Vehicle access','Not recorded','Check current conditions and rules.']);
assert.equal(roadCard.children[1].className,'road-map-popup-status is-open');
const placeFacts={land_manager:'U.S. Forest Service',clearance:'required',drive:'recommended'};
const inheritedCard=road.popupCard(popupDoc,{status:'unknown',land:'unverified',label:'Mount Elbert'},0,date,false,101,null,true,placeFacts);
assert.ok(cardText(inheritedCard).includes('U.S. Forest Service*'));
assert.ok(cardText(inheritedCard).includes('Required*'));
assert.ok(cardText(inheritedCard).includes('Recommended*'));
assert.ok(cardText(inheritedCard).includes('Unverified'));
assert.ok(!cardText(inheritedCard).includes('Not recorded'));
assert.equal(cardText(inheritedCard).filter(t=>t==='* Place report; verify locally.').length,1);
const overrideCard=road.popupCard(popupDoc,{status:'excluded',land:'private_unknown',clearance:'standard',drive:'required'},0,date,false,101,null,true,placeFacts);
assert.ok(cardText(overrideCard).includes('Private or unsuitable land; do not camp here'));
assert.ok(cardText(overrideCard).includes('Not required'));
assert.ok(cardText(overrideCard).includes('Required'));
assert.ok(!cardText(overrideCard).some(t=>t.includes('(Place report)')||t.includes('(Place manager')));
assert.equal(road.landLabel({land:'usfs',reported_land:'blm'},placeFacts),'Conflicting land information');
assert.equal(road.landLabel({land:'blm'},placeFacts),'BLM');
assert.deepEqual(road.accessRows({clearance:'required'},placeFacts),[
    {title:'Clearance',value:'High clearance required',restricted:true,inherited:false,compact:'High clearance required',compactTitle:'High clearance',compactAdvice:'Required'},
    {title:'Drive type',value:'4WD recommended (Place report)',restricted:true,inherited:true,compact:'4WD recommended',compactTitle:'4WD',compactAdvice:'Recommended'}
]);

const privateCard=road.popupCard(popupDoc,{...local,land:'private_unknown'},0,date,false,101,null,true);
assert.ok(cardText(privateCard).includes('Road scheduled open'));
assert.ok(cardText(privateCard).includes('Private or unsuitable land; do not camp here'));
const unknownCard=road.popupCard(popupDoc,local,0,date);
assert.ok(cardText(unknownCard).includes('Road status unknown'));
assert.ok(cardText(unknownCard).includes('Reported open'));
const closedCard=road.popupCard(popupDoc,{...local,label:'<b>Road</b>',closure:{status:'permanent',reason:'<img src=x>'},clearance:'required'},0,'2026-07-01',false,101,null,true);
assert.equal(closedCard.children[1].className,'road-map-popup-status is-closed');
assert.ok(cardText(closedCard).includes('Closed: <img src=x>'));
assert.ok(cardText(closedCard).includes('<b>Road</b>'));
assert.ok(cardText(closedCard).includes('Required'));
assert.equal(road.popupOptions(true).className,'road-map-popup-shell');
assert.equal(road.popupOptions(true,{getSize:()=>({x:280,y:300})}).maxWidth,244);
assert.equal(road.popupOptions(true,{getSize:()=>({x:340,y:300})}).maxWidth,300);
assert.ok(road.popupOptions(true).autoPanPaddingTopLeft[1]>road.popupOptions().autoPanPaddingTopLeft[1]);
for(const file of ['js/place-dispersed-roads.js','js/admin/place-map.js'])assert.match(fs.readFileSync(path.join(root,file),'utf8'),/roadUI\.popupCard\(/);
console.log('Road popup cards use structured, safely rendered status and access details');


// The ordinary pin editor's line is a non-interactive reference that survives
// partial pin mutations and contributes to the normal Fit all viewport.
const mapEditor=fs.readFileSync(path.join(root,'js/place-map-editor.js'),'utf8');
const api=fs.readFileSync(path.join(root,'app/place-map-features-endpoint.php'),'utf8');
const block=mapEditor.match(/    let roadReferenceLayer = null;[\s\S]*?(?=    \/\/ Place pin edits)/)?.[0];
assert.ok(block,'Saved road reference renderer exists');
const events=[];
const bounds={isValid:()=>true,getSouthWest:()=>[37,-107.1],getNorthEast:()=>[37.1,-107]};
const map={removeLayer:layer=>events.push(['remove',layer])};
const L={geoJSON:(lines,options)=>{events.push(['create',lines,options]);return {addTo:target=>{assert.equal(target,map);return {getBounds:()=>bounds};}};}};
const reference=new Function('map','L',block+'return {setRoadReference,roadReferenceBounds};')(map,L);
const lines=[{type:'LineString',coordinates:coords}];
reference.setRoadReference(lines);
assert.equal(events[0][2].interactive,false);
assert.equal(events[0][2].style.interactive,false);
assert.deepEqual(reference.roadReferenceBounds(),[[37,-107.1],[37.1,-107]]);
reference.setRoadReference([]);
assert.equal(events[1][0],'remove');
assert.deepEqual(reference.roadReferenceBounds(),[]);
assert.match(mapEditor,/if \(Array\.isArray\(data\.road_reference\)\) setRoadReference\(data\.road_reference\);/);
assert.match(mapEditor,/getAdditionalPoints: \(\) => \[\.\.\.resourcePoints,\.\.\.campsites\].*\.concat\(roadReferenceBounds\(\)\)/);
assert.match(api,/if \(\$canEdit && \(\$place\['type'\] \?\? ''\) === 'dispersed-camping'\)/);
assert.match(api,/'road_reference' => \$roadReference/);
console.log('Regular map road reference is visible, tap-through and included in Fit all');
