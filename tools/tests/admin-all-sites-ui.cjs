'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {JSDOM} = require('jsdom');

const script = fs.readFileSync(
    path.resolve(__dirname, '../../js/admin/place-report-save.js'), 'utf8'
);
const unknown = '__LLAMA_UNKNOWN__';
const unanswered = '__LLAMA_UNANSWERED__';
const keys = [
    'amenity_fire_ring',
    'amenity_grill',
    'amenity_picnic_table',
    'amenity_bear_box',
    'site_potable_water',
    'amenity_lantern_post',
    'extra_vehicle_fee', 'discounts_available', 'max_motorhome_length_feet', 'max_trailer_length_feet',
    'membership_required', 'parking_entrance_required',
];
const source = {
    amenity_fire_ring: '1',
    amenity_grill: '1',
    amenity_picnic_table: '1',
    amenity_bear_box: '0',
};
const sites = [
    {id: 'campsite_record:1', label: 'Site 1', imported_values: {...source, site_potable_water: '1'}, override_values: {}},
    {id: 'campsite_record:2', label: 'Site 2', imported_values: {...source, site_potable_water: '0'}, override_values: {}},
    {id: 'campsite_record:3', label: 'Site 3', imported_values: {...source, amenity_grill: '0'}, override_values: {amenity_grill: '1', amenity_lantern_post: unknown}},
];
const config = {
    sites,
    site_field_keys: keys,
    place_field_keys: [],
    unknown_token: unknown,
    unanswered_token: unanswered,
};
const field = (key) => (
    '<label class="contribution-field" data-report-field="' + key + '">'
    + '<span>' + key + '</span>'
    + '<input type="hidden" name="' + key + '" value="' + unanswered + '">'
    + '<input type="radio" name="' + key + '" value="' + unknown + '">'
    + '<input type="radio" name="' + key + '" value="1">'
    + '<input type="radio" name="' + key + '" value="0">'
    + '</label>'
);
const html = '<!doctype html><html><body>'
    + '<form id="place-report" method="post">'
    + '<input type="hidden" name="place_id" value="42">'
    + '<input type="hidden" name="csrf_token" value="csrf">'
    + '<input type="hidden" name="place_admin_action" value="save-report">'
    + '<input type="hidden" name="photos_json" value="[]">'
    + '<script type="application/json" data-admin-place-campsites>'
    + JSON.stringify(config) + '</script>'
    + '<details data-report-main-section="site">'
    + '<label data-admin-site-picker>'
    + '<select name="selected_campsite_id" data-admin-campsite-selector>'
    + '<option value="" selected>Select a Site</option>'
    + '<option value="all-sites">All Sites</option>'
    + '<option value="multiple-sites">Multiple sites</option>'
    + sites.map(s => '<option value="' + s.id + '">' + s.label + '</option>').join('')
    + '</select></label>'
    + '<details data-admin-multiple-sites hidden open><summary data-admin-multiple-count></summary>'
    + sites.map(s => '<button type="button" data-admin-multiple-site="' + s.id + '" aria-pressed="false">' + s.label + '</button>').join('')
    + '<button type="button" data-admin-multiple-all>Select all</button>'
    + '<button type="button" data-admin-multiple-clear>Clear</button></details>'
    + '<label data-admin-overwrite-site-panel hidden>'
    + '<input type="checkbox" data-admin-overwrite-site-answers>'
    + 'Overwrite existing Site answers</label>'
    + keys.filter(key => !['extra_vehicle_fee','discounts_available','max_motorhome_length_feet','max_trailer_length_feet'].includes(key)).map(field).join('')
    + '<label data-report-field="extra_vehicle_fee"><input type="number" step=".01" name="extra_vehicle_fee"></label>'
    + '<label data-report-field="max_motorhome_length_feet"><input type="number" name="max_motorhome_length_feet"></label>'
    + '<label data-report-field="max_trailer_length_feet"><input type="number" name="max_trailer_length_feet"></label>'
    + '<div data-report-field="discounts_available"><input type="checkbox" name="discounts_available[]" value="senior">'
    + '<input type="checkbox" name="discounts_available[]" value="disability_access"></div>'
    + '</details>'
    + '<div class="admin-place-report-savebar">'
    + '<button type="button" data-place-report-admin-save>Save Place Report</button>'
    + '</div></form></body></html>';

const dom = new JSDOM(html, {
    url: 'https://admin.llamascout.com/place.php?id=42',
    runScripts: 'outside-only',
});
const w = dom.window;
const d = w.document;
const form = d.querySelector('#place-report');
const query = selector => d.querySelector(selector);
const selected = key => {
    const radio = d.querySelector('input[type="radio"][name="' + key + '"]:checked');
    return radio?.value ?? '';
};
const choose = (key, value) => {
    const radio = query('input[type="radio"][name="' + key + '"][value="' + value + '"]');
    assert.ok(radio, 'Missing test control for ' + key);
    radio.checked = true;
    radio.dispatchEvent(new w.Event('change', {bubbles: true}));
};
const changeTarget = value => {
    const select = query('[data-admin-campsite-selector]');
    select.value = value;
    select.dispatchEvent(new w.Event('change', {bubbles: true}));
};
const settled = () => new Promise(resolve => setTimeout(resolve, 70));

const serverSites = JSON.parse(JSON.stringify(sites));
const allIds = sites.map(site => site.id);
let requests = []; 
let omitReceipt = false;
w.confirm = message => {
    assert.ok(!String(message).startsWith('Apply '), 'Bulk review must not depend on native confirmation');
    return true;
};
w.alert = () => { throw new Error('Bulk feedback must not depend on a browser alert'); };
const statusText = () => query('[data-place-report-direct-save-status]').textContent;
const reviewAndApply = () => {
    const count = requests.length;
    query('[data-place-report-admin-save]').click();
    assert.equal(requests.length, count, 'Review alone must not submit');
    const apply = query('[data-admin-bulk-save-confirm]');
    if (apply) apply.click();
};
w.fetch = async (url, {body, method}) => {
    assert.equal(method, 'POST');
    assert.ok(body instanceof w.FormData);
    const payload = JSON.parse(body.get('admin_bulk_site_answers_json') || '{}');
    requests.push({url, payload, siteTarget: body.get('selected_campsite_id')});
    assert.equal(body.get('admin_report_mode'), 'site');
    assert.equal(body.get('amenity_fire_ring'), null, 'Bulk body excludes raw questionnaire fields');
    const receipt = {sites:0, answers:0, already_matching:0, protected:0, site_results:[]};
    for (const id of payload.site_ids) {
        const site = serverSites.find(row => row.id === id);
        let changed = false;
        const overrides = {};
        for (const [key, value] of Object.entries(payload.answers)) {
            const existing = site.override_values[key];
            const imported = site.imported_values[key];
            if (JSON.stringify(existing) === JSON.stringify(value)) {
                receipt.already_matching++;
            } else if (!payload.overwrite && (existing !== undefined || imported !== undefined)) {
                receipt.protected++;
            } else {
                site.override_values[key] = value;
                receipt.answers++;
                changed = true;
            }
            if (Object.hasOwn(site.override_values, key)) overrides[key] = site.override_values[key];
        }
        if (changed) receipt.sites++;
        receipt.site_results.push({id, overrides});
    }
    return {
        ok: true,
        text: async () => JSON.stringify({
            success: true,
            bulk_sites_updated: receipt.sites,
            bulk_answers_saved: receipt.answers,
            bulk_receipt: omitReceipt ? null : receipt,
            photo_total: 0,
        }),
    };
};
w.eval(script);

(async () => {
    changeTarget('all-sites');
    assert.equal(query('[data-admin-overwrite-site-panel]').hidden, false,
        'All Sites must expose the overwrite control');
    for (const key of ['amenity_fire_ring', 'amenity_grill', 'amenity_picnic_table']) {
        assert.equal(selected(key), '1', key + ' should prefill Yes on All Sites');
    }
    assert.equal(selected('amenity_bear_box'), '0', 'Shared No must be selected, not blank');
    assert.equal(selected('site_potable_water'), '', 'Mixed Site answers must not claim one answer');
    assert.ok(query('[data-admin-bulk-mixed-note="site_potable_water"]'),
        'Mixed Site answers need a visible explanation');
    assert.equal(selected('amenity_lantern_post'), '', 'Unanswered and Unknown together are mixed');
    assert.ok(query('[data-admin-bulk-mixed-note="amenity_lantern_post"]'));
    assert.ok(query('[data-admin-bulk-summary]').textContent.includes('3 Sites'));

    // Switching to one Site must show its own value, with no leaked mixed label.
    changeTarget('campsite_record:2');
    assert.equal(selected('site_potable_water'), '0');
    assert.equal(query('[data-admin-bulk-mixed-note]'), null);
    changeTarget('all-sites');
    assert.equal(selected('amenity_fire_ring'), '1');

    // Overwrite a shared Yes; submit ONLY that explicitly changed answer.
    choose('amenity_fire_ring', '0');
    assert.equal(query('[data-admin-bulk-mixed-note="amenity_fire_ring"]'), null);
    query('[data-admin-overwrite-site-answers]').checked = true;
    query('[data-place-report-admin-save]').click();
    assert.ok(query('[data-admin-bulk-save-review]'));
    query('[data-admin-bulk-save-cancel]').click();
    assert.equal(requests.length,0,'Cancel must leave all Sites untouched');
    query('[data-place-report-admin-save]').click();
    // Return to the page after editing the numeric field during a review.
    choose('amenity_fire_ring','1');
    assert.equal(query('[data-admin-bulk-save-review]'),null,'Edits invalidate the review');
    // Open again and restore the intended value; only the freshly reviewed
    // selection and values can be submitted.
    choose('amenity_fire_ring','0');
    reviewAndApply();
    await settled();
    assert.equal(requests.length, 1, 'Bulk editor should submit exactly once');
    assert.deepEqual(requests[0].payload, {
        answers: {amenity_fire_ring: '0'},
        overwrite: true, site_ids: allIds,
    }, 'Untouched prefilled answers must never be included in bulk payload');
    assert.equal(requests[0].siteTarget, null, 'All Sites must not be sent as one Site ID');
    assert.equal(query('[data-admin-campsite-selector]').value, 'all-sites',
        'Bulk save must keep the All Sites selection');
    assert.equal(selected('amenity_fire_ring'), '0',
        'Shared No must remain visible immediately after save');
    assert.equal(selected('amenity_grill'), '1', 'Unchanged facts must remain visible');
    changeTarget('campsite_record:1');
    assert.equal(selected('amenity_fire_ring'), '0', 'Saved change must be reflected for individual Sites');
    changeTarget('all-sites');

    // With overwrite off, existing imported/approved values stay protected.
    choose('amenity_fire_ring', '1');
    reviewAndApply();
    await settled();
    assert.equal(requests.length, 2);
    assert.equal(requests[1].payload.overwrite, false);
    assert.deepEqual(requests[1].payload.answers, {amenity_fire_ring: '1'});
    assert.equal(selected('amenity_fire_ring'), '0',
        'Fill-unanswered mode must not silently overwrite known Site answers');

    // Mixed answers can be filled only where no value currently exists.
    choose('site_potable_water', '1');
    assert.equal(query('[data-admin-bulk-mixed-note="site_potable_water"]'), null,
        'Changing a mixed answer should clear its old mixed-state warning');
    reviewAndApply();
    await settled();
    assert.equal(requests.length, 3);
    assert.deepEqual(requests[2].payload, {
        answers: {site_potable_water: '1'},
        overwrite: false, site_ids: allIds,
    });
    assert.equal(selected('site_potable_water'), '',
        'After fill-only save, genuine differences must still appear as mixed');
    assert.ok(query('[data-admin-bulk-mixed-note="site_potable_water"]'));

    // All prefilled inputs now reflect saved values, but none is marked as an edit.
    reviewAndApply();
    await settled();
    assert.equal(requests.length, 3, 'Saving unchanged prefilled answers must not write');
    assert.ok(statusText().includes('No Site answers were changed'));

    // Multiple Sites: an empty selection cannot save; selected consensus and
    // writes must exclude unselected Sites, including the browser snapshot.
    changeTarget('multiple-sites');
    assert.equal(query('[data-admin-multiple-sites]').hidden, false);
    assert.equal(query('[data-admin-multiple-count]').textContent, '0 selected');
    reviewAndApply();
    await settled();
    assert.equal(requests.length, 3);
    const tap = id => query('[data-admin-multiple-site="campsite_record:' + id + '"]').click();
    tap(1);
    tap(3);
    assert.equal(query('[data-admin-multiple-count]').textContent, '2 selected');
    assert.equal(query('[data-admin-multiple-site="campsite_record:2"]').getAttribute('aria-pressed'), 'false');
    assert.equal(selected('amenity_grill'), '1');
    assert.equal(selected('amenity_fire_ring'), '0');
    choose('amenity_fire_ring', '1');
    query('[data-admin-overwrite-site-answers]').checked = true;
    reviewAndApply();
    await settled();
    assert.equal(requests.length, 4);
    assert.deepEqual(requests[3].payload, {
        answers: {amenity_fire_ring: '1'},
        overwrite: true,
        site_ids: ['campsite_record:1', 'campsite_record:3'],
    });
    assert.equal(requests[3].siteTarget, null);
    assert.equal(query('[data-admin-multiple-count]').textContent, '2 selected');
    assert.equal(selected('amenity_fire_ring'), '1');
    changeTarget('campsite_record:2');
    assert.equal(selected('amenity_fire_ring'), '0', 'Unselected Site must retain its answer');
    assert.equal(query('[data-admin-multiple-sites]').hidden, true);
    changeTarget('multiple-sites');
    query('[data-admin-multiple-clear]').click();
    assert.equal(query('[data-admin-multiple-count]').textContent, '0 selected');
    query('[data-admin-multiple-all]').click();
    assert.equal(query('[data-admin-multiple-count]').textContent, '3 selected');
    assert.equal(selected('amenity_fire_ring'), '', 'All three Sites have mixed answers');

    changeTarget('all-sites');
    const fee = query('[name="extra_vehicle_fee"]');
    fee.value = '8.00';
    fee.dispatchEvent(new w.Event('input', {bubbles:true}));
    for (const checkbox of d.querySelectorAll('[name="discounts_available[]"]')) {
        checkbox.checked = true;
        checkbox.dispatchEvent(new w.Event('change',{bubbles:true}));
    }
    reviewAndApply();
    await settled();
    assert.equal(requests.length,5);
    assert.deepEqual(requests[4].payload,{
        answers:{extra_vehicle_fee:'8.00',discounts_available:['senior','disability_access']},
        overwrite:false, site_ids: allIds
    },'Actual changed currency and discount controls must reach bulk save');
    changeTarget('campsite_record:2');
    assert.equal(Number(fee.value),8);
    assert.equal(d.querySelectorAll('[name="discounts_available[]"]:checked').length,2);

    changeTarget('all-sites');
    choose('membership_required','0');
    choose('parking_entrance_required','0');
    reviewAndApply();
    await settled();
    assert.equal(requests.length,6);
    assert.deepEqual(requests[5].payload,{
        answers:{membership_required:'0',parking_entrance_required:'0'},overwrite:false, site_ids: allIds
    },'Membership and parking No are explicit bulk answers');
    changeTarget('campsite_record:2');
    assert.equal(selected('membership_required'),'0');
    assert.equal(selected('parking_entrance_required'),'0');

    changeTarget('all-sites');
    // The browser and database can differ, e.g. after an earlier save.
    for (const site of serverSites) site.override_values.amenity_grill = '0';
    choose('amenity_grill','0');
    query('[data-admin-overwrite-site-answers]').checked = true;
    reviewAndApply();
    await settled();
    assert.ok(statusText().includes('0 answers saved') && statusText().includes('3 already matched'));
    assert.equal(selected('amenity_grill'),'0');
    changeTarget('campsite_record:1');
    assert.equal(selected('amenity_grill'),'0');
    changeTarget('all-sites');
    omitReceipt = true;
    choose('amenity_grill','1');
    query('[data-admin-overwrite-site-answers]').checked = true;
    reviewAndApply();
    await settled();
    changeTarget('campsite_record:1');
    assert.equal(selected('amenity_grill'),'0', 'Missing receipt must not paint unverified values as saved');

    // Repeat the reported sequence: bulk save, navigate away/restore, then
    // edit numeric Site dimensions. No native prompt is required to save again.
    omitReceipt = false;
    changeTarget('all-sites');
    const setNumber = (key,value) => {
        const input = query('[name="' + key + '"]');
        input.value = value;
        input.dispatchEvent(new w.Event('input',{bubbles:true}));
    };
    setNumber('max_motorhome_length_feet','46');
    reviewAndApply();
    await settled();
    const firstLength = requests.length;
    w.dispatchEvent(new w.PageTransitionEvent('pageshow',{persisted:true}));
    setNumber('max_trailer_length_feet','46');
    reviewAndApply();
    await settled();
    assert.equal(requests.length,firstLength+1,'Second bulk numeric save works after page restoration');
    assert.deepEqual(requests.at(-1).payload.answers,{max_trailer_length_feet:'46'});
    assert.ok(statusText().includes('Saved to the database'));
    dom.window.close();
    console.log('PASS: All Sites common Yes/No prefill, mixed/Unknown, per-Site switching, '
        + 'explicit-only bulk writes, overwrite rules and persistence after save');
})().catch(error => {
    dom.window.close();
    console.error(error);
    process.exitCode = 1;
});
