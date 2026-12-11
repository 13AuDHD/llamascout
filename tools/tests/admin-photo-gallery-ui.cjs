'use strict';

// Use the real Admin photo controller against a simulated report page.
// Test ordering, Hero, captions, selected removal and owner isolation.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {JSDOM} = require('jsdom');

const source = fs.readFileSync(
    path.resolve(__dirname, '../../js/admin/place-report-photos.js'), 'utf8'
);
const sharedGallery = fs.readFileSync(
    path.resolve(__dirname, '../../js/photo-gallery-editor.js'), 'utf8'
);

const photo = (id, owner, alt, featured = false) => ({
    id, src: '/uploads/places/12/' + owner + '-' + id + '.jpg',
    url: 'https://llamascout.com/uploads/places/12/' + owner + '-' + id + '.jpg',
    alt, sort_order: featured ? 0 : id, is_featured: featured ? 1 : 0,
});
const placeKey = 'place:place:12';
const siteKey = 'site:campsite_record:9';
const eightSiteKey = 'site:campsite_record:10';
const config = {
    place_id: 12,
    targets: {
        [placeKey]: {
            label: 'Entire Place', scope: 'place', source: 'place',
            id: 12, supported: true, max: null,
            photos: [
                photo(11, 'place', 'Entrance', true),
                photo(12, 'place', 'Road'),
                photo(13, 'place', 'Forest'),
            ],
        },
        [eightSiteKey]: {
            label:'Site 10', scope:'site', source:'campsite_record', id:10, supported:true,max:null,
            photos:Array.from({length:8},(_,i)=>photo(101+i,'site10','Site 10 photo '+(i+1),i===0)),
        },
        [siteKey]: {
            label: 'Site 9', scope: 'site', source: 'campsite_record',
            id: 9, supported: true, max: null,
            photos: [
                photo(81, 'site', 'Campfire setup', true),
                photo(82, 'site', 'Table'),
            ],
        },
    },
};
const html = `<!doctype html><html><body>
<div data-contribution-tabs>
    <button type="button" data-contribution-mode="place" aria-pressed="true">Place</button>
    <button type="button" data-contribution-mode="site" aria-pressed="false">Site</button>
    <form id="place-report">
        <input name="place_id" value="12">
        <input name="csrf_token" value="test">
        <input name="photo_stage_token">
        <input name="photos_json" value="[]">
        <select data-admin-campsite-selector><option value="">Select Site</option>
            <option value="campsite_record:9">Site 9</option><option value="campsite_record:10">Site 10</option></select>
        <script type="application/json" data-admin-place-photo-targets>${JSON.stringify(config)}</script>
        <details open class="contribution-section" data-contribution-place-photo-panel>
            <div class="contribution-section-body">
                <div class="add-place-existing-photos" data-admin-existing-gallery>
                    <strong>Photos already attached</strong><p data-admin-photo-target-help></p>
                    <div class="add-place-existing-photo-grid admin-photo-gallery" data-admin-existing-photo-grid></div>
                </div>
                <div data-photo-uploader data-photo-context="admin-place"></div>
            </div>
        </details>
        <button type="button" data-place-report-admin-save>Save Place Report</button>
    </form>
</div></body></html>`;
const dom = new JSDOM(html, {
    url: 'https://admin.llamascout.com/place.php?id=12',
    runScripts: 'outside-only',
});
const w = dom.window;
const d = w.document;
const form = d.querySelector('form');
const query = selector => d.querySelector(selector);
const cards = () => Array.from(d.querySelectorAll('[data-admin-photo-id]'));
const ids = () => cards().map(card => Number(card.dataset.adminPhotoId));
const payload = () => JSON.parse(form.querySelector('[name="admin_photo_gallery_json"]').value);
const hero = () => cards().find(card => !card.querySelector('[data-admin-photo-hero]').hidden);
let alerts = [];
w.confirm = () => false;
w.alert = text => alerts.push(text);
w.eval(sharedGallery);
w.eval(source);
assert.equal(query('[name="admin_photo_owner"]').value, placeKey,
    'The Place photo gallery needs a separate, explicit server owner');

assert.deepEqual(ids(), [11, 12, 13], 'Initial Place order must reflect DB order');
assert.equal(hero().dataset.adminPhotoId, '11', 'First Place image must show Hero');
assert.equal(query('.admin-attached-photo-handle').getAttribute('aria-label'), 'Move photo in gallery');

// Keyboard arrows and pointer handles share the same reordering model.
const move = (card, key) => card.querySelector('.admin-attached-photo-handle')
    .dispatchEvent(new w.KeyboardEvent('keydown', {key, bubbles: true}));
move(cards()[1], 'ArrowLeft');
assert.deepEqual(ids(), [12, 11, 13]);
assert.equal(hero().dataset.adminPhotoId, '12', 'Reordering should move the Hero label');
assert.deepEqual(payload(), {
    target: placeKey,
    items: [
        {id: 12, alt: 'Road'},
        {id: 11, alt: 'Entrance'},
        {id: 13, alt: 'Forest'},
    ],
}, 'Only photo IDs and captions can enter the save payload');
let caption = cards()[0].querySelector('[data-admin-photo-caption]');
caption.value = 'Updated site road';
caption.dispatchEvent(new w.Event('input', {bubbles: true}));
assert.equal(payload().items[0].alt, 'Updated site road');
assert.equal(cards()[1].querySelector('img').getAttribute('alt'), 'Entrance',
    'Untouched image alt remains tied to its photo ID');

const checkbox = cards()[1].querySelector('[name="remove_existing_photo_ids[]"]');
checkbox.checked = true;
checkbox.dispatchEvent(new w.Event('change', {bubbles: true}));
assert.deepEqual(payload().items.map(item => item.id), [12, 13],
    'Checked removal must exclude the photo from the reordered survivors');
assert.deepEqual(Array.from(new w.FormData(form).getAll('remove_existing_photo_ids[]')),
    ['11'],
    'Photo removal must identify exactly one target-owned image ID, even when paths repeat');

// Saving the report serializes gallery edits without updating the original
// catalog until the server has confirmed its database transaction.
form.dispatchEvent(new w.CustomEvent('llama:admin-place-report-save-starting'));
assert.equal(payload().target, placeKey);
form.dispatchEvent(new w.CustomEvent('llama:photo-gallery-saved', {
    detail: {
        target: placeKey,
        gallery: [
            {...photo(12, 'place', 'Updated site road', true), sort_order: 0},
            {...photo(13, 'place', 'Forest'), sort_order: 1},
        ],
    },
}));
assert.deepEqual(ids(), [12, 13], 'Committed gallery replaces checked removals');
assert.equal(hero().dataset.adminPhotoId, '12');
assert.equal(query('[name="admin_photo_gallery_json"]').value, '',
    'Saved gallery must not be written again on an unrelated form save');

// A hidden Site selector may still contain a value while the Place tab is
// active. Saving Place photos must use the visible photo owner instead.
query('[data-admin-campsite-selector]').value = 'campsite_record:9';
form.dispatchEvent(new w.CustomEvent('llama:admin-place-report-save-starting'));
assert.equal(query('[name="admin_photo_owner"]').value, placeKey,
    'Stale Site selection cannot redirect Place photo edits');

// Simulate a continuous iPad pointer drag via window-level tracking, with
// a floating clone and destination hit-test rather than pointer capture.
const touchCard = cards()[1];
const touchHandle = touchCard.querySelector('.admin-attached-photo-handle');
 const topCard = cards()[0];
topCard.getBoundingClientRect = () => ({
    top: 60, bottom: 160, left: 0, right: 100, height: 100, width: 100,
});
d.elementFromPoint = () => topCard.querySelector('img');
const pointer = (type, x, y) => {
    const event = new w.MouseEvent(type, {
        bubbles: true, cancelable: true, button: 0, clientX: x, clientY: y,
    });
    Object.defineProperty(event, 'pointerId', {value: 7});
    (type === 'pointerdown' ? touchHandle : w).dispatchEvent(event);
};
pointer('pointerdown', 80, 135);
pointer('pointermove', 20, 70);
assert.equal(d.querySelectorAll('.admin-photo-drag-ghost').length, 1,
    'Touch dragging should show a floating image preview');
pointer('pointerup', 20, 70);
assert.equal(d.querySelectorAll('.admin-photo-drag-ghost').length, 0,
    'Floating image preview must be cleaned up on drop');
assert.deepEqual(ids(), [13, 12], 'Touch drag must move the card under the pointer');
assert.equal(hero().dataset.adminPhotoId, '13', 'Touch drag to first must set the Hero pill');
move(cards()[0], 'ArrowRight');
assert.deepEqual(ids(), [12, 13], 'Keyboard can restore the original saved order');
assert.equal(query('[name="admin_photo_gallery_json"]').value, '',
    'Restoring the saved order should not generate a false edit');

// A fresh Site selection loads its own photos, not the Place gallery.
const selector = query('[data-admin-campsite-selector]');
selector.value = 'campsite_record:9';
query('[data-contribution-mode="place"]').setAttribute('aria-pressed', 'false');
query('[data-contribution-mode="site"]').setAttribute('aria-pressed', 'true');
query('[data-contribution-tabs]').dispatchEvent(new w.CustomEvent('llama:contribution-mode'));
Promise.resolve().then(async () => {
    assert.deepEqual(ids(), [81, 82], 'Site gallery must load only Site photos');
    assert.equal(hero().dataset.adminPhotoId, '81', 'Site has its own hero');
    assert.ok(query('[data-admin-photo-hero]').textContent.includes('Hero'));

    const siteCaption = cards()[1].querySelector('[data-admin-photo-caption]');
    siteCaption.value = 'New Site caption';
    siteCaption.dispatchEvent(new w.Event('input', {bubbles: true}));
    assert.deepEqual(payload(), {
        target: siteKey,
        items: [
            {id: 81, alt: 'Campfire setup'},
            {id: 82, alt: 'New Site caption'},
        ],
    }, 'Site caption edits cannot be written against the Place gallery');

    // Attempting to switch away with unsaved edits requires confirmation.
    const event = new w.MouseEvent('click', {bubbles: true, cancelable: true});
    const allowed = query('[data-contribution-mode="place"]').dispatchEvent(event);
    assert.equal(allowed, false, 'Unsaved Site photo edits must block unconfirmed tab switches');
    assert.equal(payload().target, siteKey);

    assert.equal(d.querySelectorAll('[data-promote-site-photo]').length,2,'Promotion offered only for saved Site photos');
    // Restore original Site caption so promotion does not discard unsaved edits.
    siteCaption.value = 'Table';
    siteCaption.dispatchEvent(new w.Event('input',{bubbles:true}));
    w.confirm=()=>true;
    w.fetch=async (url,opts)=>{
        assert.equal(opts.body.get('place_admin_action'),'promote-site-photo');
        assert.equal(opts.body.get('site_id'),'9');
        assert.equal(opts.body.get('image_id'),'81');
        return {ok:true,json:async()=>({success:true,message:'Promoted',uploaded_by:42,
            place_gallery:[photo(99,'place','Campfire setup',true),photo(12,'place','Updated site road'),photo(13,'place','Forest')],
            site_gallery:[photo(82,'site','Table',true)]})};
    };
    query('[data-promote-site-photo="81"]').click();
    await new Promise(resolve=>setImmediate(resolve));
    assert.deepEqual(ids(),[82],'Promotion refreshes only the selected Site gallery');
    query('[data-contribution-mode="place"]').setAttribute('aria-pressed','true');
    query('[data-contribution-mode="site"]').setAttribute('aria-pressed','false');
    query('[data-contribution-tabs]').dispatchEvent(new w.CustomEvent('llama:contribution-mode'));
    await Promise.resolve();
    assert.deepEqual(ids(),[99,12,13],'Parent gallery has promoted hero without a reload');
    assert.equal(d.querySelectorAll('[data-promote-site-photo]').length,0,'Place photos have no promotion control');
    // The actual Site selection controller can change the native picker and
    // emit a custom event without an ordinary change event.
    query('[data-contribution-mode="place"]').setAttribute('aria-pressed','false');
    query('[data-contribution-mode="site"]').setAttribute('aria-pressed','true');
    selector.value='campsite_record:10';
    form.dispatchEvent(new w.CustomEvent('llama:campsite-selected'));
    await Promise.resolve();
    assert.deepEqual(ids(),[101,102,103,104,105,106,107,108],'All eight selected Site photos are rendered, not just a count');
    assert.equal(query('[name="admin_photo_owner"]').value,eightSiteKey);
    assert.match(query('[data-admin-existing-gallery] strong').textContent,/\(8\)/);
    assert.equal(query('[data-admin-existing-gallery]').hidden,false);
    assert.equal(query('[data-admin-existing-photo-grid]').hidden,false);
    for(const card of cards()){
        assert.equal(card.querySelector('img').src,card.querySelector('a.admin-attached-photo-link').href);
        assert.equal(card.querySelector('img').loading,'eager','Small Site galleries load immediately');
        assert.ok(card.querySelector('img').src.startsWith('https://llamascout.com/uploads/places/12/site10-'));
        assert.ok(card.querySelector('[data-admin-photo-caption]'));
        assert.ok(card.querySelector('[data-admin-photo-remove]'));
        assert.ok(card.querySelector('[data-promote-site-photo]'));
    }
    const failed=cards()[0].querySelector('img');
    failed.dispatchEvent(new w.Event('error'));
    assert.equal(cards()[0].querySelector('.admin-attached-photo-unavailable').hidden,false,'Unavailable preview is visibly identified');
    const editedCaption=cards()[0].querySelector('[data-admin-photo-caption]');
    editedCaption.value='Keep this unsaved caption';
    editedCaption.dispatchEvent(new w.Event('input',{bubbles:true}));
    form.dispatchEvent(new w.CustomEvent('llama:admin-site-context-changed'));
    await Promise.resolve();
    assert.equal(cards()[0].querySelector('[data-admin-photo-caption]').value,'Keep this unsaved caption','Repeated Site context event preserves edits');
    dom.window.close();
    console.log('PASS: shared inline Place/Site gallery order, Hero, captions, removal, scoped payloads, save confirmation and switch guard');
}).catch(error => {
    dom.window.close();
    console.error(error);
    process.exitCode = 1;
});
