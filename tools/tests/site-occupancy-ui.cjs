'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {JSDOM}=require('jsdom');
const read=file=>fs.readFileSync(path.join(__dirname,'../..',file),'utf8');
const src=read('js/place-campsites.js');
const start=src.indexOf('    const closureStatus =');
const end=src.indexOf('    const siteMatchesFilter =',start);
assert.ok(start>=0 && end>start);
const dom=new JSDOM('<main></main>',{runScripts:'outside-only'});
const w=dom.window;
w.eval("const escapeHtml=v=>String(v); const clean=v=>String(v??''); const smartCase=v=>v;"+src.slice(start,end)+'window.render=renderSiteDetail;window.pill=occupancyPill;');
const main=w.document.querySelector('main');
const occupied={feature_id:55,occupancy_status:'possibly_occupied',occupancy_checkin:true,user_id:123,expires_at:'private'};
main.innerHTML=w.render({...occupied,is_closed:true,operating_status:'temporary',closure_reason:'maintenance',expected_reopening:'2027-03-01'});
assert.ok(main.querySelector('.place-campsite-closure-notice'));
assert.match(main.textContent,/Temporarily closed/);
assert.match(main.textContent,/maintenance/);
assert.match(main.textContent,/2027-03-01/);
assert.ok(!main.querySelector('.place-campsite-detail').classList.contains('is-closed'));
assert.equal(main.querySelector('.place-campsite-occupancy'),null);
assert.equal(main.querySelector('a'),null);
assert.doesNotMatch(main.textContent,/Checked in|Occupancy unknown|Possibly occupied/);
main.innerHTML=w.pill(occupied);
assert.equal(main.textContent,'Checked in');
assert.ok(main.querySelector('.is-possibly-occupied'));
assert.match(main.querySelector('span').getAttribute('aria-label'),/may be occupied/);
assert.doesNotMatch(main.innerHTML,/123|private/);
for (const site of [{occupancy_status:'unknown'},{occupancy_status:null},{}]) {
    assert.equal(w.pill(site),'');
    main.innerHTML=w.render({feature_id:56,...site});
    assert.equal(main.textContent.trim(),'');
}
// Selected Site details show an anonymous active check-in only when not closed.
main.innerHTML=w.render(occupied);
assert.match(main.textContent,/Checked in/);
assert.doesNotMatch(main.innerHTML,/123|private/);
for (const closure of [{place_verified_closed:true},{seasonal_operating_status:'closed'}]) {
    main.innerHTML=w.render({...occupied,...closure});
    assert.doesNotMatch(main.textContent,/Checked in/);
}
const resolved={reservation_requirements:[{name:'Weekend',scope:'Site-specific',description:'Minimum 2 nights',seasons:[],replaces:[]}]};
main.innerHTML=w.render(occupied,resolved);
assert.doesNotMatch(main.textContent,/Minimum 2 nights/);
main.innerHTML=w.render(occupied,resolved,true);
assert.match(main.textContent,/Minimum 2 nights/);
const feeResolved={fee_details:{fees:[{name:'Extra vehicle',amount_label:'$8 per night',scope:'Site-specific',status:'Conditional',details:['1 vehicle included']}],discounts:[{name:'Senior discount',amount_label:'50%',scope:'Place-wide',status:'Conditional'}]}};
main.innerHTML=w.render(occupied,feeResolved);
assert.doesNotMatch(main.textContent,/Extra vehicle|Senior discount/);
main.innerHTML=w.render(occupied,feeResolved,true);
assert.match(main.textContent,/Extra vehicle/);
assert.match(main.textContent,/Potential discounts/);
assert.match(main.textContent,/Senior discount/);

assert.match(main.textContent,/Checked in/);
// The list still uses the original anonymous occupancy pill.
assert.match(src,/\$\{occupancyPill\(site\)\}/);
const css=read('css/site/features/place-campsites.css');
assert.doesNotMatch(css,/\.place-campsite-detail\.is-closed|\.place-campsite-occupancy/);
assert.match(css,/\.place-campsite-closure-notice\s*\{/);
dom.window.close();
console.log('PASS: closure notice retained without outer border; anonymous active check-in pill only');
