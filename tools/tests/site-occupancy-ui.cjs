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
w.eval("const escapeHtml=v=>{const node=document.createElement('div');node.textContent=v??'';return node.innerHTML;}; const clean=v=>String(v??''); const smartCase=v=>v;"+src.slice(start,end)+'window.render=renderSiteDetail;window.pill=occupancyPill;window.bindEstimate=bindStayEstimate;window.estimateResult=renderStayEstimateResult;');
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
const resolved={reservation_requirements:[{name:'Weekend',scope:'Site-specific',description:'Minimum 2 nights',seasons:[],replaces:[],notes:'Screenshot 1: private evidence',verified_on:'2026-12-12',holidays:['Memorial Day'],effective_through:'2050-12-31'}]};
main.innerHTML=w.render(occupied,resolved);
assert.doesNotMatch(main.textContent,/Minimum 2 nights/);
main.innerHTML=w.render(occupied,resolved,true);
assert.match(main.textContent,/Minimum 2 nights/);
assert.doesNotMatch(main.textContent,/Screenshot 1|private evidence|Verified 2026/);
assert.match(main.textContent,/Applicable holidays and details/);
assert.match(main.textContent,/Memorial Day/);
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

// Signal warning is reserved for reported ratings 0–1, not missing data.
const signalStart=src.indexOf('    const cellSignal = ');
const signalEnd=src.indexOf('    const clean = ',signalStart);
assert.ok(signalStart>=0&&signalEnd>signalStart);
w.eval("(()=>{let hasCompleteAccess=true;const escapeHtml=v=>{const node=document.createElement('div');node.textContent=v??'';return node.innerHTML;};"+src.slice(signalStart,signalEnd)+"window.signal=cellSignal;window.signalAccess=v=>hasCompleteAccess=v;})()");
for(const [value,warning,label] of [
    [0,true,/No cell service/],[0.5,true,/Limited or unreliable/],[1,true,/Limited or unreliable/],
    [1.1,false,/Overall cell service/],[2,false,/Overall cell service/],[5,false,/Overall cell service/],
    [null,false,/not reported/],['',false,/not reported/],['unknown',false,/not reported/]
]){
    main.innerHTML=w.signal(value);
    const icon=main.querySelector('.place-campsite-cell-signal');
    assert.equal(icon.classList.contains('is-none'),warning);
    assert.equal(icon.querySelectorAll('.cell-bar').length,5);
    assert.match(icon.getAttribute('aria-label'),label);
    assert.equal(icon.getAttribute('title'),icon.getAttribute('aria-label'));
}
w.signalAccess(false);assert.equal(w.signal(0),'','Keep existing Complete Access boundary');
assert.match(css,/\.place-campsite-cell-signal\.is-none\s*\{[^}]*color:#ef4444/);
assert.match(css,/\.place-campsite-cell-signal\.is-none::after\s*\{[^}]*rotate\(-38deg\)/,'Only no/limited service gets the diagonal strike');

// Compact utility indicators remain tri-state and do not replace badges.
const utilityStart=src.indexOf('    const yesNo = ');
const utilityEnd=src.indexOf('    const smartCase = ',utilityStart);
assert.ok(utilityStart>=0 && utilityEnd>utilityStart);
w.eval("(()=>{const clean=v=>String(v??'').trim();"+src.slice(utilityStart,utilityEnd)+"window.utilities=siteUtilityIcons;})()");
for (const [site,power,water] of [
    [{electric_hookup:true,water_hookup:'1'},'available','available'],
    [{electric_hookup:0,water_hookup:false},'unavailable','unavailable'],
    [{electric_hookup:null,water_hookup:'Unknown'},'unknown','unknown'],
    [{electric_hookup:'Yes',water_hookup:'No'},'available','unavailable'],
    [{hookup_status:'full',site_potable_water:true},'unknown','unknown'],
]) {
    main.innerHTML=w.utilities(site);
    const icons=main.querySelectorAll('.place-campsite-utility');
    assert.equal(icons.length,2);
    for (const [icon,kind,state] of [[icons[0],'electric',power],[icons[1],'water',water]]) {
        assert.ok(icon.classList.contains('is-'+kind));
        assert.ok(icon.classList.contains('is-'+state));
        assert.equal(Boolean(icon.querySelector('.place-campsite-utility-strike')),state==='unavailable');
        assert.equal(icon.getAttribute('title'),icon.getAttribute('aria-label'));
        assert.match(icon.getAttribute('title'),/Available|Not available|Not reported/);
    }
}
assert.match(src,/\$\{cellSignal\(site.cell_rating\)\}[\s\S]*?place-campsite-row-badges[\s\S]*?\$\{occupancyPill\(site\)\}[\s\S]*?\$\{siteUtilityIcons\(site\)\}[\s\S]*?place-campsite-row-summary/);
assert.match(css,/\.place-campsite-utilities\s*\{[^}]*margin-inline-start:\s*auto/);
assert.match(css,/button\.place-campsite-row\[data-campsite-id\]\s*\{[^}]*flex-basis:\s*280px;[^}]*min-width:\s*280px/,'Only Site cards get a wider desktop basis');
assert.match(css,/@media \(max-width: 760px\)[\s\S]*?button\.place-campsite-row\[data-campsite-id\]\s*\{[^}]*flex-basis:\s*270px;[^}]*min-width:\s*270px/,'Mobile Site cards have room for the utility pair');
assert.match(css,/\.place-campsite-row-badges\s*\{[^}]*display:\s*grid;[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\)\s+auto/,'Reserve a dedicated utility column');
assert.match(css,/\.place-campsite-status-pills\s*\{[^}]*flex-wrap:\s*wrap/,'Only the status group may wrap');
assert.match(src,/place-campsite-row-badges">\s*<span class="place-campsite-status-pills">[\s\S]*?occupancyPill\(site\)[\s\S]*?<\/span>\s*\$\{siteUtilityIcons\(site\)\}/,'Utility pair remains beside, not inside, the wrapping status group');
const api=read('api/place-campsites.php');
assert.ok(api.includes("'water_hookup' => $utilitySite['water_hookup'] ?? null"),'Members use the existing effective utility context');
assert.match(api,/'water_hookup'\s*=>\s*isset\(\$officialDetailKeys\['water_hookup'\]\)\s*\?\s*\(\$utilitySite\['water_hookup'\]\s*\?\?\s*null\)/,'Public water remains behind official detail whitelist');
const estimateSite={stay_estimate_available:true};
main.innerHTML=w.render(occupied,estimateSite);
assert.equal(main.querySelector('[data-stay-estimate-form]'),null,'No estimator for viewers without Complete Access');
main.innerHTML=w.render(occupied,{stay_estimate_available:false},true);
assert.equal(main.querySelector('[data-stay-estimate-form]'),null,'No estimator for day-use Site');
main.innerHTML=w.render(occupied,estimateSite,true);
assert.match(main.textContent,/Checked in/);
assert.ok(main.querySelector('[data-stay-estimate-form]'));
main.innerHTML=w.render({...occupied,is_closed:true,operating_status:'temporary'},estimateSite,true);
assert.ok(main.querySelector('[data-stay-estimate-form]'),'Future estimates remain possible for currently closed Sites');
const estimate={nights:2,known_subtotal:80,lodging_complete:false,
    lines:[{name:'Documented lodging',amount:80}],
    deposits:[{name:'Security deposit',amount:100,refundability:'refundable'}],
    unresolved:[{name:'Tax <img src=x onerror=alert(1)>',reason:'Unknown'}],
    potential_discounts:[{name:'Senior',amount:50,basis:'percent',condition:'Eligible pass'}],
    restrictions:['Published closure'],warnings:['Not a reservation or live availability check.']};
main.innerHTML=w.estimateResult(estimate);
assert.match(main.textContent,/Known subtotal \(not a final total\)/);
assert.match(main.textContent,/\$80\.00/);
assert.match(main.textContent,/\$100\.00/);
assert.match(main.textContent,/50%/);
assert.match(main.textContent,/Reported restrictions/);
assert.match(main.textContent,/Camping cost is not fully known/);
assert.equal(main.querySelector('img'),null,'Server-provided text must be escaped');
main.innerHTML=w.estimateResult({...estimate,known_subtotal:0,lines:[]});
assert.match(main.textContent,/does not mean the stay is free/);
assert.doesNotMatch(main.textContent,/Known subtotal/);
main.innerHTML=w.estimateResult({...estimate,known_subtotal:0,lines:[{name:'Explicit zero rate',amount:0}]});
assert.match(main.textContent,/\$0\.00/,'Explicit zero can be reported');

(async () => {
    const pending=[];
    w.fetch=(url,options)=>new Promise(resolve=>pending.push({url,options,resolve}));
    main.innerHTML=w.render(occupied,estimateSite,true);
    const stop=w.bindEstimate(main,'sample-place',55);
    const form=main.querySelector('form');
    const result=main.querySelector('[data-stay-estimate-result]');
    const button=form.querySelector('button');
    const submit=()=>form.dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));
    const flush=()=>new Promise(resolve=>setImmediate(resolve));
    form.elements.arrival.value='2027-06-02';
    form.elements.departure.value='2027-06-01';
    submit();
    assert.equal(pending.length,0);
    assert.match(result.textContent,/1 to 366 nights/);
    form.elements.departure.value='2027-06-04';
    submit();
    assert.equal(pending.length,1);
    assert.equal(button.disabled,true);
    const params=new URL(pending[0].url,'https://example.test').searchParams;
    assert.equal(params.get('mode'),'estimate');
    assert.equal(params.get('site'),'55');
    assert.equal(params.get('slug'),'sample-place');
    assert.equal(params.get('arrival'),'2027-06-02');
    assert.equal(params.get('departure'),'2027-06-04');
    assert.equal(params.has('season'),false);
    assert.equal(pending[0].options.credentials,'same-origin');
    form.elements.people.value='3';
    form.elements.people.dispatchEvent(new w.Event('input',{bubbles:true}));
    assert.equal(pending[0].options.signal.aborted,true);
    assert.equal(result.textContent,'');
    submit();
    pending[0].resolve({ok:true,json:async()=>({ok:true,estimate})});
    await flush();
    assert.match(result.textContent,/Calculating/,'Stale request must not replace the current result');
    pending[1].resolve({ok:true,json:async()=>({ok:true,estimate})});
    await flush();
    assert.match(result.textContent,/Known subtotal/);
    assert.equal(button.disabled,false);
    submit();
    pending[2].resolve({ok:false,json:async()=>({ok:false,error:'Complete Place access is required.'})});
    await flush();
    assert.match(result.textContent,/Complete Place access is required/);
    assert.equal(button.disabled,false);
    submit();
    stop();
    main.innerHTML=w.render({feature_id:56},estimateSite,true);
    pending[3].resolve({ok:true,json:async()=>({ok:true,estimate})});
    await flush();
    assert.equal(pending[3].options.signal.aborted,true);
    assert.equal(main.querySelector('[data-stay-estimate-result]').textContent,'');
    assert.match(css,/\.site-stay-estimate-fields\s*\{/);
    dom.window.close();
    console.log('PASS: Site closure, check-in, estimate access, pricing uncertainty and stale request isolation');
})().catch(error=>{console.error(error);dom.window.close();process.exitCode=1;});

