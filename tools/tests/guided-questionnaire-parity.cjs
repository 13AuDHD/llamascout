'use strict';

// Test actual PHP markup, actual schema and actual visibility engine together.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const {JSDOM} = require('jsdom');
const root = path.resolve(__dirname,'../..');
const source = fs.readFileSync(path.join(root,'js/precise-input.js'),'utf8') + '\n' + fs.readFileSync(path.join(root,'js/place-report-form.js'),'utf8');
const hazards = fs.readFileSync(path.join(root,'js/place-report-road-hazards.js'),'utf8');
const renderFixture = scope => execFileSync('php',[
    path.join(__dirname,'guided-questionnaire-render-fixture.php'),scope
],{encoding:'utf8',maxBuffer:16*1024*1024});
const fixtures = {place:renderFixture('place'),site:renderFixture('site')};
// Verify the new native controls, special values, and exact precision.
{
    const dom = new JSDOM(fixtures.site,{runScripts:'outside-only'});
    dom.window.eval(fs.readFileSync(path.join(root,'js/precise-input.js'),'utf8'));
    const doc = dom.window.document;
    for (const key of ['site_length_feet','site_width_feet','parking_length_feet','tent_pad_length_feet','tent_pad_width_feet','overhead_clearance_feet','parking_clearance_feet']) {
        const input = doc.querySelector('input[name="'+key+'"]');
        assert.ok(input,key);
        input.value='27.54';
        assert.equal(input.type,'number');
        assert.equal(input.getAttribute('inputmode'),'decimal');
        assert.ok(input.checkValidity());
        input.value='27.543';
        assert.ok(input.validity.stepMismatch);
    }
    const precise = key => doc.querySelector('input[name="'+key+'"]').closest('[data-precise-control]');
    const clearance = precise('parking_clearance_feet');
    assert.equal(clearance.querySelector('[data-precise-mode]').options[0].textContent,'Feet');
    assert.equal(clearance.querySelector('[data-precise-mode]').options[1].textContent,'Unlimited');
    assert.equal(clearance.querySelector('small'),null,'No redundant unit below the controls');
    const driveway = precise('parking_length_feet');
    assert.equal(driveway.querySelector('[data-precise-mode]').hidden,true,'Numeric-only feet already in the label');
    assert.equal(driveway.querySelector('small'),null);
    const count = doc.querySelector('input[name="vehicle_capacity"]');
    count.value='17'; assert.equal(count.value,'17'); assert.ok(count.checkValidity());
    count.value='10+'; assert.equal(count.value,'10+');
    count.value='11'; assert.equal(count.type,'number'); assert.equal(count.value,'11');
    dom.window.close();
}
{
    const dom = new JSDOM(fixtures.place,{runScripts:'outside-only'});
    dom.window.eval(fs.readFileSync(path.join(root,'js/precise-input.js'),'utf8'));
    const siteDom = new JSDOM(fixtures.site,{runScripts:'outside-only'});
    siteDom.window.eval(fs.readFileSync(path.join(root,'js/precise-input.js'),'utf8'));
    const doc = dom.window.document;
    for (const key of ['nearest_town','nearest_fuel','nearest_ev_charging','nearest_propane','nearest_alcohol_sales','nearest_grocery','nearest_water','nearest_toilet','nearest_hospital','stay_limit_days','check_in_begins','checkout_ends']) {
        const root = doc.querySelector('[data-precise-key="'+key+'"]') || siteDom.window.document.querySelector('[data-precise-key="'+key+'"]');
        const w = root?.ownerDocument.defaultView;
        assert.ok(root,key);
        const mode = root.querySelector('[data-precise-mode]');
        const input = root.querySelector('[data-precise-value]');
        assert.equal(mode.options[0].textContent,key.startsWith('nearest_')?'Miles':key==='stay_limit_days'?'Days':'Time');
        if (key==='stay_limit_days') {
            const number=root.querySelector('[data-precise-number]');
            assert.equal(number.nextElementSibling,mode);
            input.value='14';assert.equal(number.value,'14');assert.equal(mode.value,'');
            mode.value='__nights_unit__';mode.dispatchEvent(new w.Event('change',{bubbles:true}));
            assert.equal(input.value,'14 nights');assert.equal(number.value,'14');assert.equal(number.type,'number');
            number.value='21';number.dispatchEvent(new w.Event('input',{bubbles:true}));
            assert.equal(input.value,'21 nights');
            assert.equal(new w.FormData(input.closest('form')).get('stay_limit_days'),'21 nights');
            input.value='permit-limit';assert.ok(number.hidden);assert.equal(input.value,'permit-limit');
            input.value='7 nights';assert.equal(number.value,'7');assert.equal(mode.value,'__nights_unit__');
            mode.value='';mode.dispatchEvent(new w.Event('change',{bubbles:true}));assert.equal(input.value,'7');
            continue;
        }
        assert.equal(input.nextElementSibling,mode,'Input is first, dropdown immediately to its right');
        assert.equal(root.querySelector('small'),null);
        if (mode.options.length>1) {
            const value=mode.options[1].value;
            mode.value=value; mode.dispatchEvent(new w.Event('change',{bubbles:true}));
            assert.equal(input.value,value);
            assert.equal(input.hidden,true,'Special choice retains its canonical value');
            mode.value='';mode.dispatchEvent(new w.Event('change',{bubbles:true}));
            assert.equal(input.hidden,false);
            assert.equal(input.type,key.startsWith('check')?'time':'number');
        }
    }
    dom.window.close();
    siteDom.window.close();
}
{
    const css=fs.readFileSync(path.join(root,'css/site/features/precise-input.css'),'utf8');
    assert.match(css,/flex-wrap:\s*nowrap/);
    assert.match(css,/flex:\s*0 1 8rem/);
    assert.match(css,/\[data-precise-value\]\[hidden\]/);
}
// Full and guided layouts share the same native controls. Verify the rendered
// Site inputs request a decimal keypad while preserving numeric validation.
{
    const doc = new JSDOM(fixtures.site).window.document;
    for (const key of ['max_combined_length_feet','max_motorhome_length_feet','max_trailer_length_feet']) {
        const input = doc.querySelector('input[name="'+key+'"]');
        assert.ok(input, 'Missing length input '+key);
        assert.equal(input.type,'number');
        assert.equal(input.getAttribute('inputmode'),'decimal');
        assert.equal(input.getAttribute('step'),'0.01');
        input.value='27.5';
        assert.equal(input.valueAsNumber,27.5);
        assert.ok(input.checkValidity(), 'Decimal length must remain valid');
        input.value='27.54';
        assert.ok(input.checkValidity(), 'Two decimals accepted');
        input.value='27.54321987654321';
        assert.equal(input.validity.stepMismatch,true,'Excess decimal precision rejected');
        input.value='1000.01';
        assert.equal(input.validity.rangeOverflow,true,'Maximum length enforced');
    }
}

async function boot(scope, mobile = true) {
    const dom = new JSDOM(fixtures[scope],{runScripts:'outside-only',
        url:'https://llamascout.com/add-'+scope+'.php'});
    const w = dom.window, d = w.document;
    w.CSS = w.CSS || {};
    w.CSS.escape = value => String(value).replace(/[^a-zA-Z0-9_-]/g,'\\$&');
    let viewportChange;
    const media = {matches:mobile,addEventListener(type,callback){if(type==='change') viewportChange=callback;}};
    w.matchMedia = () => media;
    const resize = phone => {media.matches=phone; viewportChange?.();};
    if (!mobile) d.cookie = 'llama_questionnaire_view=cards; Path=/';
    w.LlamaPlaceReportForm = {setupRecovery(){}};
    const errors = [];
    w.addEventListener('error',event=>errors.push(event.message));
    w.eval(source);
    w.eval(hazards);
    await new Promise(resolve=>d.addEventListener('DOMContentLoaded',resolve,{once:true}));
    const form = d.querySelector('form');
    const q = selector => form.querySelector(selector);
    const field = key => q('[data-report-field="'+key+'"]');
    const next = q('[data-scout-card-next]');
    const back = q('[data-scout-card-back]');
    const heading = q('[data-scout-card-heading]');
    const toggle = q('[data-scout-card-toggle]');
    const settle = () => new Promise(resolve=>setImmediate(resolve));
    const eligible = (node, guided) => {
        for (let el=node;el&&el!==form;el=el.parentElement) {
            if (el.hidden || el.classList.contains('is-applicability-hidden')
                || el.classList.contains('is-force-hidden')
                || (guided && el.classList.contains('is-scout-card-offstage'))) return false;
        }
        return true;
    };
    const visibleKeys = guided => [...new Set([...form.querySelectorAll('[data-report-field]')]
        .filter(node=>eligible(node,guided)).map(node=>node.dataset.reportField))];
    const change = (key,value) => {
        const controls = [...form.querySelectorAll('[name="'+key+'"]')];
        const input = controls.find(el=>el.type==='radio' && el.value===value)
            || controls.find(el=>el.type!=='hidden');
        assert.ok(input,'Missing native control '+key);
        if (input.type==='radio') input.checked=true;
        else input.value=value;
        input.dispatchEvent(new w.Event('input',{bubbles:true}));
        input.dispatchEvent(new w.Event('change',{bubbles:true}));
    };
    const goTo = async key => {
        let count=0;
        while (!visibleKeys(true).includes(key) && !next.disabled && count++<450) {
            next.click(); await settle();
        }
        assert.ok(visibleKeys(true).includes(key),'Card never reached '+key+' ('+heading.textContent+')');
    };
    const chooseCard = (key,value) => {
        const native = q('select[name="'+key+'"]');
        const option = [...native.options].find(opt=>opt.value===value);
        assert.ok(option,'Missing native option '+value);
        const button = [...field(key).querySelectorAll('.scout-card-choice')]
            .find(el=>el.textContent.trim()===option.textContent.trim());
        assert.ok(button,'Missing card option '+value);
        button.click();
        assert.equal(native.value,value,'Card choice must update the original select');
    };
    const compareWalk = async label => {
        // Compare full questionnaire eligibility with actual Back/Next
        // traversal. Ignore closed accordion state, not eligibility.
        if (form.classList.contains('is-scout-card-view')) toggle.click();
        await settle();
        const fullOrder = visibleKeys(false);
        const expected = [...fullOrder].sort();
        toggle.click();
        await settle();
        let count=0;
        while (!back.disabled && count++<450) {back.click(); await settle();}
        assert.ok(back.disabled,'Reached first card');
        const visited = new Set();
        const ordered = [];
        count=0;
        while (true) {
            for (const key of visibleKeys(true)) {
                if (!visited.has(key)) ordered.push(key);
                visited.add(key);
            }
            if (next.disabled) break;
            assert.ok(count++<450,'Guided navigation got stuck');
            next.click(); await settle();
        }
        assert.equal(heading.textContent,'Review and submit');
        assert.deepEqual([...visited].sort(),expected,label+' missing or extra question(s)');
        if (scope === 'place') {
            assert.deepEqual(ordered,fullOrder,label+' must preserve the exact full form question order');
            const road = [...form.querySelectorAll('[data-report-main-section="getting_there"] [data-report-field]')]
                .filter(node=>eligible(node,false)).map(node=>node.dataset.reportField);
            assert.ok(road.length>0,label+' must include Getting There');
            assert.equal(ordered[0],road[0]);
            for (const key of road) {
                assert.ok(ordered.indexOf(key)<ordered.indexOf('type'),
                    label+' Getting There field '+key+' must precede Place Type');
            }
            assert.ok(ordered.indexOf('type')<ordered.indexOf('name'));
            assert.ok(ordered.indexOf('visited_at')>ordered.indexOf('description'),'Visit details stay after ordinary facts');
            assert.equal(ordered.indexOf('visit_length_of_stay'),ordered.indexOf('visited_at')+1);
        }
        assert.equal(form.querySelector('[data-scout-card-progress]'),null,'Guided forms must not show a completion score');
        toggle.click();
        await settle();
        assert.deepEqual(visibleKeys(false).sort(),expected,'Full view restored without changing applicability');
        assert.deepEqual(errors,[],'No browser errors');
        console.log(label+': '+expected.length+' applicable fields reached in both views');
        return expected;
    };
    return {dom,w,form,q,field,next,toggle,settle,eligible,visibleKeys,change,goTo,chooseCard,compareWalk,resize};
}

(async()=>{
    const p=await boot('place',false);
    try {
        assert.ok(!p.form.classList.contains('is-scout-card-view'),'Tablet starts full even with saved Card Style');
        assert.equal(p.q('[data-scout-card-navigation]').hidden,true,'Tablet has no card toggle');
        p.toggle.click();
        assert.ok(!p.form.classList.contains('is-scout-card-view'),'Tablet cannot enable Card Style');
        p.resize(true);
        assert.ok(p.form.classList.contains('is-scout-card-view'),'Phone restores saved Card Style');
        p.resize(false);
        assert.ok(!p.form.classList.contains('is-scout-card-view'),'Wider viewport always restores full layout');
        assert.equal(p.q('[data-scout-card-controls]').hidden,true);
        p.resize(true);
        assert.ok(p.form.classList.contains('is-scout-card-view'),'Returning to phone restores Card Style');
        p.toggle.click();
        p.resize(false);
        p.resize(true);
        assert.ok(!p.form.classList.contains('is-scout-card-view'),'Explicit phone Full Questionnaire preference survives resize');
        p.toggle.click();
        assert.ok(p.form.classList.contains('is-scout-card-view'),'Phone can switch back to cards');
        assert.match(p.q('[data-scout-card-context]').textContent,/^Getting There.*Road Conditions/,'Getting There starts before Place Type even for a new Place');
        const firstPass = new Set();
        let guard=0;
        while (!p.visibleKeys(true).includes('type') && !p.next.disabled && guard++<450) {
            for (const key of p.visibleKeys(true)) firstPass.add(key);
            if (p.visibleKeys(true).includes('sedan_accessible')) p.change('sedan_accessible','0');
            p.next.click();
            await p.settle();
        }
        assert.ok(p.visibleKeys(true).includes('type'),'Place Type remains in Basic');
        assert.match(p.q('[data-scout-card-context]').textContent,/^Place.*Basic/);
        assert.ok(firstPass.size>0);
        assert.ok(!firstPass.has('name'));
        assert.equal(p.next.disabled,true,'Existing required Place Type must be answered here');
        p.chooseCard('type','developed-campground');
        await p.settle();
        assert.equal(p.next.disabled,false);
        const newlyEligible = [...p.form.querySelectorAll('[data-report-main-section="getting_there"] [data-report-field]')]
            .filter(node=>p.eligible(node,false)&&!firstPass.has(node.dataset.reportField))
            .map(node=>node.dataset.reportField);
        assert.ok(newlyEligible.includes('approach_road_hazards'),'Road hazards become applicable after type selection');
        const returned = new Set();
        guard=0;
        p.next.click();
        await p.settle();
        while (!p.visibleKeys(true).includes('name') && !p.next.disabled && guard++<450) {
            for (const key of p.visibleKeys(true)) {
                assert.ok(!firstPass.has(key),'Earlier visited question should not be repeated: '+key);
                returned.add(key);
            }
            if (p.visibleKeys(true).includes('approach_road_hazards')) {
                const rocks=p.q('[name="approach_road_hazards[]"][value="rocks"]');
                assert.ok(rocks && p.eligible(rocks,true),'Road Hazards shows the actual options');
                rocks.click();
                await p.settle();
            }
            if (p.visibleKeys(true).includes('sedan_accessible')) p.change('sedan_accessible','0');
            p.next.click();
            await p.settle();
        }
        assert.ok(p.visibleKeys(true).includes('name'),'Resume at Place Name after newly applicable Getting There cards');
        for (const key of newlyEligible) assert.ok(returned.has(key),'Newly applicable question was skipped: '+key);
        assert.ok(returned.has('rocks'),'Selecting rocks reveals its severity question during the return pass');
        const camp=await p.compareWalk('Developed campground with hazards and restricted vehicle access');
        p.toggle.click();
        await p.settle();
        const visitDate = p.q('[name="visited_at"]');
        const visitStay = p.q('[name="visit_length_of_stay"]');
        assert.ok(visitDate.required && visitStay.required);
        p.q('[name="submit_for_review"]').click();
        await p.settle();
        assert.ok(p.form.classList.contains('is-scout-card-view'));
        assert.ok(p.visibleKeys(true).includes('visited_at') && p.visibleKeys(true).includes('visit_length_of_stay'));
        p.toggle.click();
        await p.settle();
        assert.ok(camp.includes('road_surface')&&camp.includes('rocks')&&camp.includes('high_clearance_recommended'));
        // Same native Place type controls, different approved eligibility.
        p.change('type','retail-parking');
        await p.settle();
        const retail=await p.compareWalk('Retail parking');
        assert.notDeepEqual(retail,camp,'Place type must actually change the eligible inventory');
        assert.ok(!retail.includes('rocks'),'Parking type does not retain campground hazards');
        p.change('type','dispersed-camping');
        p.change('sedan_accessible','1');
        await p.settle();
        const dispersed=await p.compareWalk('Dispersed camping with sedan access');
        assert.ok(dispersed.includes('road_surface')&&!dispersed.includes('high_clearance_recommended'));
        assert.ok(dispersed.includes('dispersed_road_length') && dispersed.includes('dispersed_road_seasonal_restrictions'));
        assert.ok(!camp.includes('dispersed_road_length') && !retail.includes('dispersed_road_length'));
    } finally {p.dom.window.close();}
    // Actual shared PHP fields in the update presentation, not a second
    // question inventory. A section jump must work in both view modes.
    for (const mobile of [true,false]) {
        const markup = fixtures.place
            .replace('id="add-place-main-form"', 'id="update-place-main-form" data-scout-start-fields=\'["name"]\'')
            .replace('<div data-scout-card-step="Review and submit">','<div data-contribution-actions>');
        const dom = new JSDOM(markup,{runScripts:'outside-only',url:'https://account.llamascout.com/update-place.php?section=basic'});
        const w = dom.window, d = w.document;
        w.CSS = w.CSS || {};
        w.CSS.escape = value => String(value).replace(/[^a-zA-Z0-9_-]/g,'\\$&');
        w.matchMedia = () => ({matches:mobile,addEventListener(){}});
        if (!mobile) d.cookie = 'llama_questionnaire_view=cards; Path=/';
        w.LlamaPlaceReportForm = {setupRecovery(){}};
        let scrolled = null;
        w.HTMLElement.prototype.scrollIntoView = function(){scrolled=this;};
        const scopeInput = d.createElement('input');
        scopeInput.type='hidden'; scopeInput.value='place'; scopeInput.dataset.reportTargetScope='';
        d.querySelector('form').append(scopeInput);
        w.eval(source);
        await new Promise(resolve=>d.addEventListener('DOMContentLoaded',resolve,{once:true}));
        const name = d.querySelector('[data-report-field="name"]');
        assert.ok(name,'Shared name field exists');
        assert.equal(d.querySelector('form').classList.contains('is-scout-card-view'),mobile);
        assert.equal(d.querySelector('[data-scout-card-navigation]').hidden,!mobile,'Update navigation respects phone-only breakpoint');
        assert.equal(name.classList.contains('is-scout-card-offstage'),false,'Section link opens requested field');
        if (mobile) {
            d.querySelector('[data-scout-card-next]').click();
            assert.ok(name.classList.contains('is-scout-card-offstage'),'Next does not rewind unrelated cards');
            assert.ok(!d.querySelector('[data-contribution-actions]').classList.contains('is-scout-card-offstage'),'Submit remains available');
        } else {
            assert.ok(scrolled === name || scrolled?.contains(name),'Full view scrolls to requested field');
            assert.ok(name.closest('details').open,'Full view expands requested group');
        }
        dom.window.close();
    }
    // Render the production Update Visit Details partial, not a duplicate form.
    const visitMarkup = execFileSync('php', ['-r', `
        require 'app/icons.php'; require 'app/place-report.php';
        $e = static fn($v) => htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
        $visitedAtValue=''; $visitLengthValue=''; $contributorNotesValue='';
        require 'partials/place-report/update-visit-details.php';
    `], {cwd:root,encoding:'utf8'});
    const updateMarkup = fixtures.place.replace('id="add-place-main-form"', 'id="update-place-main-form"')
        .replace(/<details class="contribution-section" data-report-subsection="history_public">[\s\S]*?<\/details>/, visitMarkup)
        .replace('<button type="submit" name="submit_for_review" value="1">Submit</button>',
            '<button type="submit" data-update-visit-submit>Submit Update</button>');
    const updateDom=new JSDOM(updateMarkup,{runScripts:'outside-only',url:'https://account.llamascout.com/update-place.php'});
    const uw=updateDom.window, ud=uw.document;
    uw.CSS=uw.CSS||{}; uw.CSS.escape=value=>String(value);
    uw.matchMedia=()=>({matches:true,addEventListener(){}});
    uw.LlamaPlaceReportForm={setupRecovery(){}};
    uw.eval(source);
    await new Promise(resolve=>ud.addEventListener('DOMContentLoaded',resolve,{once:true}));
    const uf=ud.querySelector('form'), uv=ud.querySelector('.place-update-observation-section');
    const udt=uv.querySelector('[name="visited_at"]'), ul=uv.querySelector('[name="visit_length_of_stay"]');
    assert.ok(udt.required && ul.required);
    ud.querySelector('[data-update-visit-submit]').click();
    assert.ok(uf.classList.contains('is-scout-card-view'));
    assert.equal(ud.querySelector('[data-scout-card-heading]').textContent,'Visit Details');
    assert.equal(uv.classList.contains('is-scout-card-offstage'),false);
    udt.value='2026-11-18'; ul.value='overnight';
    assert.ok(udt.checkValidity() && ul.checkValidity());
    // The existing All Sites switch hides and disables the observation panel.
    uv.hidden=true; for (const control of uv.querySelectorAll('input,select,textarea')) control.disabled=true;
    assert.ok(udt.disabled && ul.disabled && uf.classList.contains('is-scout-card-view'));
    updateDom.window.close();
    const s=await boot('site');
    try {
        const developed=await s.compareWalk('Site under developed campground');
        assert.equal(s.q('[name="visit_setup_types[]"]'),null,'Setup preferences belong to profiles, not new Site reports');
        assert.ok(!developed.includes('visit_setup_types'));
        assert.ok(developed.includes('visited_at') && developed.includes('visit_length_of_stay'));
        s.toggle.click();
        await s.settle();
        const date = s.q('[name="visited_at"]');
        const length = s.q('[name="visit_length_of_stay"]');
        assert.equal(date.required,true);
        assert.equal(length.required,true);
        date.value='';
        length.value='';
        date.dispatchEvent(new s.w.Event('invalid',{cancelable:true}));
        await s.settle();
        assert.ok(s.form.classList.contains('is-scout-card-view'),'Missing visit date must not exit card mode');
        assert.ok(s.visibleKeys(true).includes('visited_at') && s.visibleKeys(true).includes('visit_length_of_stay'),
            'Both required visit questions must appear together');
        assert.equal(s.q('[data-scout-card-heading]').textContent,'Visit Details');
        date.value='2026-11-18';
        length.dispatchEvent(new s.w.Event('invalid',{cancelable:true}));
        await s.settle();
        assert.ok(s.visibleKeys(true).includes('visited_at') && s.visibleKeys(true).includes('visit_length_of_stay'));
        length.value='overnight';
        assert.equal(date.checkValidity() && length.checkValidity(),true);
        s.toggle.click();
        await s.settle();
        s.form.dataset.reportContext=JSON.stringify({type:'retail-parking',amenity_wifi:'0'});
        s.form.dispatchEvent(new s.w.Event('change',{bubbles:true}));
        await s.settle();
        const parking=await s.compareWalk('Site under retail parking');
        assert.notDeepEqual(parking,developed,'Parent Place type changes Site eligibility');
    } finally {s.dom.window.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
