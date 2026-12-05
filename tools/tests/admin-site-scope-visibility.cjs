'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {JSDOM} = require('jsdom');
// Exercise the actual visibility function in isolation, with the same
// server writer inventory used by the bulk editor. No hand-written copy.
const script = fs.readFileSync(path.resolve(__dirname,'../../js/place-report-form.js'),'utf8');
const begin = script.indexOf('const syncApplicabilityVisibility =');
const end = script.indexOf('const setupNarrativeCounters =',begin);
assert.ok(begin>=0 && end>begin);
const dom = new JSDOM('<form><select data-admin-campsite-selector><option value="">Place</option><option value="all-sites">All Sites</option><option value="multiple-sites">Multiple Sites</option><option value="campsite_record:1">Site</option></select><div data-report-main-section="site"><div data-report-field="membership_required"></div><div data-report-field="visited_at"></div><div data-report-field="visit_length_of_stay"></div><div data-report-field="visit_setup_types"></div><div data-report-field="place_only"></div><div data-report-compound-question><input name="place_only"></div></div><div data-report-main-section="place"><div data-report-field="place_only"></div></div><fieldset data-admin-site-shared-questions><div data-report-field="pets_allowed"></div></fieldset></form>',{runScripts:'outside-only'});
const w=dom.window;
w.eval('const fieldContextuallyApplicable = () => true;'+script.slice(begin,end)+'window.syncScope = syncApplicabilityVisibility;');
const form=w.document.querySelector('form');
const config={mode:'moderator',fields:['membership_required','visited_at','visit_length_of_stay','visit_setup_types','place_only','pets_allowed'].map(key=>({key}))};
const writable=new Set(['membership_required','pets_allowed']);
for (const target of ['all-sites','multiple-sites','campsite_record:1']) {
    form.querySelector('select').value=target;
    w.syncScope(form,config,new Set(['membership_required']),writable);
    const site=form.querySelector('[data-report-main-section="site"]');
    assert.equal(site.querySelector('[data-report-field="membership_required"]').hidden,false);
    for (const key of ['visited_at','visit_length_of_stay','visit_setup_types','place_only']) {
        const wrapper=site.querySelector('[data-report-field="'+key+'"]');
        assert.ok(wrapper.hidden && wrapper.classList.contains('is-force-hidden'),key+' cannot masquerade as a writable Site question');
    }
    assert.equal(site.querySelector('[data-report-compound-question]').hidden,true);
    assert.equal(form.querySelector('[data-report-main-section="place"] [data-report-field="place_only"]').hidden,false);
    assert.equal(form.querySelector('[data-admin-site-shared-questions] [data-report-field="pets_allowed"]').hidden,false);
}
form.querySelector('select').value='';
w.syncScope(form,config,new Set(['membership_required']),writable);
assert.equal(form.querySelector('[data-report-main-section="site"] [data-report-field="place_only"]').hidden,false);
dom.window.close();
console.log('PASS: selected, multiple and all Site controls follow actual writer eligibility; Place controls unaffected.');
