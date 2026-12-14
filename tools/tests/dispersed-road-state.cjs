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
