'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');
const js = fs.readFileSync(path.join(__dirname, '../../js/contribution-tabs.js'), 'utf8');

function mount(initial) {
    const dom = new JSDOM(`<!doctype html><body>
        <div data-contribution-tabs data-contribution-split data-contribution-initial="${initial}">
            <nav data-contribution-picker hidden>
                <button data-contribution-mode="place" aria-pressed="true">Place</button>
                <button data-contribution-mode="site" aria-pressed="false">Site</button>
                <a href="/resource-contribution.php" data-contribution-resource-link>Resource</a>
            </nav>
            <section data-contribution-intro-mode="place">Place</section>
            <section data-contribution-intro-mode="site">Site</section>
            <form data-contribution-report>
                <details data-report-main-section="place"></details>
                <details data-report-main-section="site"></details>
            </form>
        </div>
    </body>`, { runScripts: 'outside-only', url: 'https://llamascout.com/add-place.php' });
    dom.window.eval(js);
    dom.window.document.dispatchEvent(new dom.window.Event('DOMContentLoaded'));
    const q = selector => dom.window.document.querySelector(selector);
    return { dom, q };
}
for (const initial of ['place', 'site']) {
    const {dom, q} = mount(initial);
    const buttons = [...dom.window.document.querySelectorAll('[data-contribution-mode]')];
    assert.equal(buttons.length, 2, 'Resource navigates to independent form');
    assert.equal(q('[data-contribution-picker]').hidden, false);
    for (const button of buttons) {
        assert.equal(button.getAttribute('aria-pressed') === 'true',
            button.dataset.contributionMode === initial);
    }
    assert.equal(q('[data-contribution-report]').hidden, false);
    assert.equal(q('[data-contribution-intro-mode="' + initial + '"]').hidden, false);
    assert.equal(q('[data-contribution-facility-link]'), null);
    assert.equal(q('[data-contribution-resource-link]').getAttribute('href'), '/resource-contribution.php');
    dom.window.close();
}
const {dom, q} = mount('place');
q('[data-contribution-mode="site"]').click();
assert.equal(q('[data-contribution-mode="site"]').getAttribute('aria-pressed'), 'true');
assert.equal(q('[data-contribution-intro-mode="site"]').hidden, false);
q('[data-contribution-mode="place"]').click();
assert.equal(q('[data-contribution-mode="place"]').getAttribute('aria-pressed'), 'true');
assert.equal(q('[data-contribution-report]').hidden, false);
dom.window.close();
console.log('PASS: local Place/Site tabs and unified Resource link');


// A single new Resource form changes ownership without losing other answers.
const linked = new JSDOM(`<div data-contribution-resource>
<form>
<input name="name" value="Water spigot">
<input type="radio" name="resource_parent_choice" value="no" checked>
<input type="radio" name="resource_parent_choice" value="yes">
<div data-facility-parent-picker data-search-url="/api/facility-parent-places.php">
<input data-facility-parent-query value="Mather Campground">
<input type="hidden" name="parent_place_id" data-facility-parent-id value="17">
<div data-facility-parent-results hidden></div>
<p data-facility-parent-selected><strong>Mather Campground</strong></p>
</div>
</form></div>`, {runScripts:'outside-only',url:'https://llamascout.com/resource-contribution.php'});
const lw=linked.window, ld=lw.document, lq=s=>ld.querySelector(s);
lw.eval(fs.readFileSync(path.join(__dirname,'../../js/facility-parent-search.js'),'utf8'));
ld.dispatchEvent(new lw.Event('DOMContentLoaded'));
const lf=lq('form');
assert.equal(lq('[data-facility-parent-picker]').hidden,true);
assert.equal(new lw.FormData(lf).has('parent_place_id'),false);
lq('[value="yes"]').click();
assert.equal(lq('[data-facility-parent-picker]').hidden,false);
assert.equal(new lw.FormData(lf).get('parent_place_id'),'17');
lq('[data-facility-parent-id]').value='pending:901';
const pendingSubmit=new lw.Event('submit',{bubbles:true,cancelable:true});
lf.dispatchEvent(pendingSubmit);
assert.equal(pendingSubmit.defaultPrevented,false,'Owned pending Parent Place reference is accepted by client validation');
assert.equal(new lw.FormData(lf).get('parent_place_id'),'pending:901');
assert.equal(lq('[data-contribution-resource]').classList.contains('resource-facility-theme'),true);
lq('[data-facility-parent-id]').value='';
const missing=new lw.Event('submit',{bubbles:true,cancelable:true});
lf.dispatchEvent(missing);
assert.equal(missing.defaultPrevented,true,'Linked Resource needs confirmed Parent Place');
lq('[value="no"]').click();
const standalone=new lw.Event('submit',{bubbles:true,cancelable:true});
lf.dispatchEvent(standalone);
assert.equal(standalone.defaultPrevented,false,'Standalone Resource needs no Parent Place');
assert.equal(new lw.FormData(lf).get('name'),'Water spigot');
assert.equal(new lw.FormData(lf).has('parent_place_id'),false);
assert.equal(lq('[data-contribution-resource]').classList.contains('resource-facility-theme'),false);
lw.close();
console.log('PASS: Resource relationship toggle, validation and color');
