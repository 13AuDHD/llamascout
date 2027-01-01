'use strict';

// Contract smoke test for the active Admin > Campsite Pricing workflow.
// Legacy Place Scout Report pricing and seasonal builder UI tests do not
// represent the current production editor.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const has = (source, text, message) =>
    assert.ok(source.includes(text), message);
const controller = read('admin/campsite-pricing.php');
const service = read('app/admin-campsite-pricing.php');
const browser = read('js/admin/campsite-pricing.js');
has(controller, '<select id="cpr-season-name" required>', 'Season type is a fixed dropdown');
has(controller, 'llama_season_type_names(true)','Use canonical season choices including road access');
has(service, "llama_season_editor_name($rawSeason['name'] ?? null,$placeType==='dispersed-camping')", 'Validate season types and restrict Road Access to dispersed Places');
has(browser, "season.name + ' · ' + formatRange(season) + (season.active", 'Existing seasons are distinguishable by dates');
has(browser, "Classify existing season: ", 'Preserve and explicitly classify legacy season names');
has(browser, "seasonTypeNames.includes(name)", 'Reject missing or invalid editor choices');
const summary = read('admin/partials/place-summary-report.php');
const actions = read('app/admin-place-actions.php');
const approved = read('app/place-report/approved-questions.php');

const authAt = controller.indexOf('moderation_require_admin()');
const postAt = controller.indexOf("if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST')");
assert.ok(authAt >= 0 && postAt > authAt,
    'Admin authentication must happen before pricing reads and writes');
has(controller, "moderation_verify_csrf(", 'Every write must verify Admin CSRF');
has(controller, 'id="cpr-csrf"', 'Pricing page must render a CSRF token');
has(browser, "csrf_token: $('csrf').value", 'Pricing JS must submit CSRF');
has(controller, 'https://llamascout.com/js/admin/campsite-pricing.js?v=',
    'Active pricing JavaScript must be versioned on the website asset host');
has(summary, '/campsite-pricing.php?place_id=',
    'Place Admin report must link to Campsite Pricing');
assert.ok(!summary.includes('place-report-seasons.php'),
    'Retired seasonal controls must not be embedded in the Place Report');

for (const action of ['save', 'save-group', 'save-season', 'save-holidays']) {
    has(browser, "action: '" + action + "'", 'Missing browser save action: ' + action);
    has(controller, "'" + action + "'", 'Missing controller save action: ' + action);
}
for (const control of ['cpr-season-form', 'cpr-season-save', 'cpr-seasons-list',
                       'cpr-site', 'cpr-availability', 'cpr-save']) {
    has(controller, 'id="' + control + '"', 'Missing active editor control ' + control);
}
for (const value of ['available', 'reservable', 'reservation_required', 'reservation_optional', 'fcfs', 'unavailable']) {
    has(controller, 'data-availability="' + value + '"',
        'Missing Site availability button: ' + value);
    has(service, "'" + value + "'", 'Missing backend availability: ' + value);
}
for (const functionName of ['admin_cpr_save(', 'admin_cpr_save_rate_group(',
                            'admin_cpr_save_season(', 'admin_cpr_save_holidays(']) {
    has(controller, functionName, 'Controller is not wired to ' + functionName);
}
has(service, "hash_equals($before['version'], $expectedVersion)",
    'Site pricing must reject stale saves');
has(service, 'hash_equals(admin_cpr_season_version(', 'Season edit must reject stale saves');
has(service, 'SELECT id FROM places WHERE id = ? FOR UPDATE',
    'Pricing updates must lock the Place');
has(service, 'beginTransaction()', 'Pricing saves must use a transaction');
has(service, 'rollBack()', 'Failed pricing saves must roll back');
has(service, 'llama_season_save_target_answers(',
    'Site seasonal status must use canonical seasonal persistence');
has(service, 'llama_season_save(', 'Place seasons must use validated season definitions');
has(service, 'UPDATE place_rules SET rate_cards_json = ?',
    'Existing Place pricing document remains the single price store');
has(actions, 'Site availability is now managed in Campsite Pricing.',
    'Stale Site bulk availability editor must be blocked');
has(actions, 'Season definitions are now edited under Admin',
    'Stale Place Report season writer must be blocked');
assert.ok(!approved.includes("'pricing' => ['Campsite Rates', ['place_rate_cards_json']]"),
    'Retired pricing JSON must not appear as an approved Scout Report question');

console.log('PASS: dedicated Campsite Pricing controller, assets, authorization, canonical storage, and seasonal controls');

assert.doesNotMatch(controller, /class="cpr-card cpr-site-banner"/);
assert.doesNotMatch(controller, /data-cpr-view=/);
assert.doesNotMatch(browser, /\$\('site-title'\)|\$\('site-subtitle'\)|\$\('max-people'\)|\$\('max-vehicles'\)/);
has(browser, "$('rates-title').textContent = isMatching()", 'Selected Site rates heading remains dynamic');
has(controller, 'id="cpr-matching-count"', 'Matching Site count remains in the selection panel');

has(controller, "'save-profile'", 'Profile save is routed through authenticated CSRF-checked controller');
has(controller, 'admin_cpr_save_profile(', 'Profile save uses canonical writer');
has(controller, "'pricing_profile' => admin_cpr_profile_snapshot($db, $placeId)", 'Place load includes profile without a Site');
for (const id of ['profile-mode','profile-fee','profile-fields','profile-save','profile-notes','profile-url','profile-verified','profile-ranges','exact-rates']) {
    has(controller, 'id="cpr-' + id + '"', 'Missing pricing profile control ' + id);
}
has(browser, "action: 'save-profile'", 'Browser sends profile save');
has(browser, "profile_version: state.profile.version", 'Profile save sends concurrency token');
has(browser, "$('exact-rates').hidden = !detailed()", 'Non-detailed modes hide exact prices');
has(browser, "if (detailed() && ['weekday', 'weekend', 'holiday'].some(", 'Only Detailed sends edited nightly amounts');
has(service, "$doc['profile'] = $profile", 'Only update the profile on the latest locked rate document');
has(service, "hash_equals(hash('sha256', json_encode($doc['profile'], JSON_THROW_ON_ERROR)), $version)", 'Reject stale profile saves');
has(service, "if ($editRates && ($hasNightRate || $index !== null))", 'Matching availability cannot modify dormant rates');
has(service, "if ($editRates) $doc = admin_cpr_merge_vehicle(", 'Matching availability cannot modify dormant vehicle fees');
console.log('PASS: Place pricing profile, separate revision token, and dormant rate protection');

has(controller, "'save-report-facts'", 'Report facts use the authorized pricing controller');
has(controller, 'admin_cpr_save_report_facts(', 'Shared answer save route');
has(controller, "'report_facts' => admin_cpr_report_snapshot($db, $placeId)", 'Place load includes shared report answers');
has(service, "llama_report_question($key)", 'Read the canonical question catalog');
has(service, "llama_place_report_current_place_answers($db, $placeId)", 'Read canonical current answers');
has(service, "admin_place_save_shared_report($db, $actorId, $placeId, $input)", 'Reuse the existing Admin Place publisher');
has(service, "hash_equals($before['version'], $version)", 'Reject conflicting Scout Report edits');
has(service, "llama_place_report_submission_answer($fields[$key], $raw)", 'Validate approved answers');
has(browser, "action: 'save-report-facts'", 'Browser saves the shared answers');
has(browser, "report_version:state.reportFacts.version", 'Browser supplies stale-write token');
assert.ok(!controller.includes('id="cpr-report-discounts"'), 'Do not present Site-only discounts in the Place writer');
has(controller, 'Edit Site discounts and extra vehicle fee observations, membership and entrance/parking fees in the Site Scout Report', 'Direct editors to the existing Site controls');
has(browser, "String(state.reportPlaceId) === String(placeId) && reportDirty()", 'Same Place reload preserves unsaved report edits');
console.log('PASS: canonical Place discounts and reservation facts, shared writer, and revision protection');

const publicReport = read('partials/place-report/read-only.php');
const publicPricing = read('partials/place/pricing.php');
const mapBrowser = read('js/map.js');
const pricingCss = read('css/site/features/place-report-form.css');
has(publicReport, "$sectionKey === 'fees' && empty($isDemoScoutReport)", 'Use actual canonical Fees and Reservations group');
has(publicReport, "require dirname(__DIR__) . '/place/pricing.php'", 'Include pricing matrix before existing canonical answers');
has(publicPricing, 'llama_site_is_public($ratePlace, $site, $restricted)', 'Keep public Site pricing visibility');
has(publicPricing, 'llama_pricing_public_matrix(', 'Use shared public pricing projection');
has(publicPricing, 'Estimated price (USD)', 'Clearly distinguish estimates');
has(publicPricing, 'Contact the property for current rates.', 'Contact-only presentation');
has(publicPricing, "$value === null ? 'Not published'", 'Missing cells never become zero');
has(publicPricing, 'scope="col">Weekday', 'Detailed schedule uses semantic table');
has(publicPricing, 'Published schedules are not live quotes or availability.', 'Never imply transactional pricing');
has(pricingCss, 'overflow-x:auto', 'Tables can scroll on narrow screens');
has(mapBrowser, 'escapeHtml(place.pricing_summary)', 'Map displays escaped shared price summary');
console.log('PASS: public pricing matrix placement, visibility, accessible tables and map summary');

has(publicPricing, 'llama_camping_fee_enrich_map_places(db(), [$ratePlace])', 'Public fee status uses the same projection as map badges');
console.log('PASS: consistent public and map camping fee status');

const reservationMethods = read('partials/place/reservation-methods.php');
const seasonPublic = read('app/place-report/season-public.php');
has(browser, "multiple.value = 'multiple'", 'Manual multi-Site selector');
has(browser, "action: 'save-bulk-availability'", 'Dedicated selected-Sites save');
has(browser, 'site_ids:ids.map(Number)', 'Send only the exact selected Site IDs');
has(browser, 'const ids = rateTargetIds();', 'Save targets are resolved from explicit selection mode');
has(controller, 'admin_cpr_save_bulk_availability(', 'Route batch through authenticated controller');
has(service, 'llama_season_bulk_site_ids($rawIds)', 'Validate explicit Site IDs');
has(service, "array_diff($ids, array_keys((array) $before['statuses']))", 'Reject foreign or ineligible Sites');
const bulkWriter = service.slice(service.indexOf('function admin_cpr_save_bulk_availability('));
has(bulkWriter, "hash_equals($before['version'], $version)", 'Reject stale status changes');
has(bulkWriter, 'llama_season_save_target_answers(', 'Reuse canonical seasonal writer');
const pricingBranch = bulkWriter.slice(bulkWriter.indexOf('if ($patch) {'),bulkWriter.indexOf("if ($status !== '') {"));
const availabilityBranch = bulkWriter.slice(bulkWriter.indexOf("if ($status !== '') {"));
has(pricingBranch, 'admin_cpr_merge_rates(', 'Use canonical Site rate rows only when amounts are entered');
has(pricingBranch, 'admin_cpr_merge_vehicle(', 'Use canonical extra vehicle rate rows');
has(pricingBranch, "hash_equals($before['rate_version'], $rateVersion)", 'Reject stale pricing before bulk edit');
has(pricingBranch, "if ($doc !== $previous)", 'Write pricing document only when changed');
assert.doesNotMatch(availabilityBranch, /(?:UPDATE|INSERT INTO|DELETE FROM)\s+place_rules|admin_cpr_merge_(?:rates|vehicle)/i);
assert.doesNotMatch(pricingBranch, /llama_season_save_target_answers\(/);
has(availabilityBranch, 'llama_season_save_target_answers(', 'Only nonblank availability updates reservation methods');
has(seasonPublic, "'first_come' => 'fcfs'", 'Read canonical reservation method');
has(seasonPublic, 'llama_public_site_booking_methods($db,$placeId,null,$ids)', 'Reuse approved normal Site booking methods');
has(service, 'llama_season_booking_status(', 'Single editor shares booking precedence with bulk picker');
has(publicReport, "'/place/reservation-methods.php'", 'Show breakdown in Fees and Reservations');
has(reservationMethods, 'llama_site_is_public(', 'No restricted Site counts');
has(reservationMethods, 'llama_season_site_reservation_snapshot(', 'Shared seasonal method read model');
has(reservationMethods, 'not live availability', 'Do not imply bookability');
console.log('PASS: explicit multi-Site selection, independent pricing and availability updates, and public reservation-method counts');

has(controller, 'Leave unchanged</option>', 'Availability can remain unchanged during a pricing-only edit');
has(controller, 'Rates for selected Sites', 'Multiple Site pricing is visible in its own editor');
has(controller, 'id="cpr-bulk-rate-<?= $key ?>"', 'Render all four optional rate inputs');
has(browser, ".filter(([,value]) => value !== '')", 'Blank amounts omitted; string zero retained');
has(browser, 'rates,rate_version:state.bulk.rate_version', 'Send sparse rate changes with pricing revision');
has(browser, 'editable && Object.keys(bulkRatePatch()).length', 'Allow pricing without a reservation method');
has(service, 'admin_cpr_bulk_nightly_rates(', 'Preserve separate per-Site baselines');


// Combined chronological calendar: execute the actual pure browser ordering helper.
const vm = require('node:vm');
const calendarStart = browser.indexOf('    const calendarEntries = ');
const calendarEnd = browser.indexOf('    const calendarToday = ', calendarStart);
assert.ok(calendarStart >= 0 && calendarEnd > calendarStart);
const orderCalendar = vm.runInNewContext(browser.slice(calendarStart,calendarEnd) + '; calendarEntries');
const seasons = [
    {id:3,name:'Late',recurring:false,starts_on:'2027-11-03',ends_on:'2027-12-31'},
    {id:1,name:'Peak',recurring:false,starts_on:'2026-01-01',ends_on:'2026-12-31'},
    {id:2,name:'Spring',recurring:false,starts_on:'2027-01-01',ends_on:'2027-04-30'},
];
const holidays = [
    {id:'x',name:'Christmas',recurring:true,start:'12-25',end:'12-25'},
    {id:'y',name:'New Year',recurring:false,start:'2027-01-01',end:'2027-01-01'},
    {id:'z',name:'Winter period',recurring:true,start:'11-30',end:'01-02'},
];
assert.equal(Array.from(orderCalendar(seasons,holidays,'2026-12-05'), e => e.item.id).join(','),'1,z,x,2,y,3',
    'Dates, cross-year recurrence, and same-day season-first order');
assert.equal(Array.from(orderCalendar([], [{id:'a',name:'Passed',recurring:true,start:'01-01',end:'01-01'},
    {id:'b',name:'Upcoming',recurring:true,start:'12-25',end:'12-25'}],'2026-12-05'),e=>e.item.id).join(','),'b,a');
assert.doesNotMatch(controller,/id="cpr-add-season"|id="cpr-preview"|class="cpr-closure-note"|class="cpr-holiday-calendar-action"/);
assert.doesNotMatch(browser,/\$\('add-season'\)|\$\('preview'\)|renderPreview\(/);
assert.ok(controller.indexOf('id="cpr-manage-seasons"') < controller.indexOf('id="cpr-manage-holidays"'));
assert.ok(controller.indexOf('id="cpr-manage-holidays"') < controller.indexOf('id="cpr-seasons-list"'));
has(browser,"$('manage-seasons').disabled = !state.place || !state.seasonVersion", 'Manage seasons works with empty calendar');
has(browser,'site_id: holidaySiteId','Holiday save supports Place scope without selected Site');
has(browser,'openHolidayDialog(holiday.id)','Holiday card opens its edit row');
const namedCalendar = {thanksgiving:{actual:['2027-11-25','2028-11-23'],observed:['2027-11-25','2028-11-23']},
    new_years_day:{actual:['2028-01-01'],observed:['2027-12-31']}};
const namedEntries=orderCalendar([],[
    {id:'thanksgiving',calendar_event:'thanksgiving',recurring:true},
    {id:'new-year',calendar_event:'new_years_day',calendar_observed:true,recurring:true}
],'2027-12-01',namedCalendar);
assert.equal(Array.from(namedEntries,e=>e.date).join(','),'2027-12-31,2028-11-23','Named holidays sort by next actual occurrence, including observed cross-year date');
has(controller,'data-calendar-event=', 'Manage Holidays includes shared named choices');
has(browser,'calendar_event:id,calendar_observed:field', 'Save stable event reference instead of static date');
has(controller,'id="cpr-rule-holiday-block"', 'Conditional holiday block uses existing rule editor');
has(browser,"$('rule-holiday-block').value = rule?.holiday_block || ''", 'Restore selected block on edit');
has(browser,'holiday_block:holidayBlock','Save selected conditional block');
has(browser,'require_together:Boolean(holidayBlock)', 'Conditional block requires all nights');
has(browser,"effective_through:$('rule-effective-through').value",'Save optional expiration');
console.log('PASS: combined chronological seasons and holidays, management controls and removed preview');


// Place pricing compacts only the two requested field pairs.
assert.doesNotMatch(controller,/id="cpr-copy-season"|Existing exact rates are retained when switching methods/);
assert.doesNotMatch(browser,/\$\('copy-season'\)/);
const profileStart = controller.indexOf('id="cpr-profile"');
const profileSection = controller.slice(profileStart, controller.indexOf('</section>',profileStart));
const pairs = Array.from(profileSection.matchAll(/<div class="cpr-profile-pair">([\s\S]*?)<\/div>/g), m=>m[1]);
assert.equal(pairs.length,2);
assert.match(pairs[0],/id="cpr-profile-fee"[\s\S]*id="cpr-profile-mode"/);
assert.match(pairs[1],/id="cpr-profile-url"[\s\S]*id="cpr-profile-verified"/);
assert.match(profileSection,/<label>Pricing notes<textarea id="cpr-profile-notes"/);
assert.match(controller,/id="cpr-matching-count"/);
const compactPricingCSS = read('css/admin/pages/campsite-pricing.css');
assert.match(compactPricingCSS,/\.cpr-profile-pair\s*\{[^}]*grid-template-columns:repeat\(2,minmax\(0,1fr\)\)/);
assert.match(compactPricingCSS,/@media \(max-width: 600px\)\s*\{\s*\.cpr-profile-pair\s*\{\s*grid-template-columns:minmax\(0,1fr\)/);
console.log('PASS: compact Place pricing pairs and retired Copy season action');


// Persistent picker retains existing guarded single and explicit-ID bulk saves.
assert.match(controller,/<select id="cpr-site" hidden tabindex="-1" aria-hidden="true"/);
assert.doesNotMatch(controller,/<label for="cpr-site">Select site/);
assert.match(controller,/id="cpr-site-picker"[\s\S]*id="cpr-bulk-all"[\s\S]*id="cpr-bulk-multiple"[\s\S]*id="cpr-bulk-none"[\s\S]*id="cpr-bulk-sites"/);
assert.match(browser,/\$\('site-picker'\)\.hidden = !state\.place/);
assert.match(browser,/if \(!isMultiple\(\)\) \{ choosePickerSite\(id\); return; \}/,'Clicking a Site never implicitly enables multiple selection');
assert.match(browser,/state\.bulkIds = new Set\(ids\)/);
assert.match(browser,/state\.bulk\?\.picker_statuses/);
assert.match(service,/\$snapshot = array_intersect_key\(\$pickerSnapshot, \$overnight\)/);
assert.match(compactPricingCSS,/\.cpr-bulk-sites \{[^}]*grid-template-columns:minmax\(0,1fr\)/);
has(browser, "$('season-editor').hidden = !isMatching()", 'Exact Site pricing never uses the separate matched-group form');
has(browser, "$('bulk-rate-vehicle').closest('label').hidden=day", 'Day-use pricing hides overnight vehicle charges');
has(service, "$singleDay=count($ids)===1", 'Day-use selection remains individually guarded');
console.log('PASS: persistent Site picker and unified exact Site rate entry');


// Listed is the existing inventory flag, not a seasonal status or deletion.
assert.match(controller,/data-picker-sort="<\?= \$key \?>"/);
assert.match(controller,/'listed'=>'Listed','site'=>'Site','loop'=>'Loop','type'=>'Type','utilities'=>'Utilities','capacity'=>'Capacity','availability'=>'Availability','price'=>'Price'/);
assert.match(browser,/setAttribute\('role','switch'\)/);
assert.match(browser,/action:'save-listing'/);
assert.match(browser,/pickerSites\(\)\.sort\(comparePicker\)/);
assert.match(service,/UPDATE place_campsites SET is_active = \? WHERE place_id = \? AND id = \?/);
assert.match(controller,/llama_place_campsites\(\$db, \$placeId, null, true\)/);
assert.match(read('app/place-campsites.php'),/\$includeInactive \? '' : ' AND cs.is_active = 1'/);
const pickerPriceStart = browser.indexOf('    const pickerPrice = ');
const pickerPriceEnd = browser.indexOf('    const pickerStatus = ',pickerPriceStart);
const pickerPriceFn = vm.runInNewContext(browser.slice(pickerPriceStart,pickerPriceEnd)+'; pickerPrice',
    {money:value=>'$'+value.toFixed(2)});
assert.equal(pickerPriceFn({rate_unit:'night',picker_rates:{1:{weekday:null,weekend:'',holiday:null}}},1).label,'');
assert.equal(pickerPriceFn({rate_unit:'night',picker_rates:{1:{weekday:0}}},1).label,'$0.00/night');
assert.equal(pickerPriceFn({rate_unit:'day',picker_rates:{1:{weekday:5,weekend:10}}},1).label,'$5.00–$10.00/day');
console.log('PASS: Listed switches, sortable Site columns, and exact prices including explicit zero');

const labelsStart = browser.indexOf('    const bulkLabels = ');
const labelsEnd = browser.indexOf('    const bulkRateKeys = ',labelsStart);
const statusStart = browser.indexOf('    const pickerStatus = ');
const statusEnd = browser.indexOf('    const pickerValue = ',statusStart);
const statusState = {bulk:{picker_statuses:{1:'reservable',2:'reservation_required',3:'reservation_optional',4:'available',5:'fcfs',6:'unavailable',7:'unknown'}},seasons:[]};
const pickerBookingStatus = vm.runInNewContext(browser.slice(labelsStart,labelsEnd)+browser.slice(statusStart,statusEnd)+'; pickerStatus',{state:statusState});
assert.deepEqual(Array.from({length:7},(_,i)=>pickerBookingStatus({id:i+1})),['Reservable','Reservable','Reservable','Non-reservable','First-come, first-served','Seasonally unavailable','Not reported']);
console.log('PASS: concise Site picker reservation labels preserve closed and unreported states');



// Remove per-Site review scheduling from Rates & Closures without changing stored review records.
assert.doesNotMatch(controller,/Paid Site review queue|cpr-review-dialog|save-review|admin_cpr_paid_site_queue|review_queue_ready/);
assert.doesNotMatch(browser,/renderReviewQueue|paidSites|reviewReady|save-review/);
assert.doesNotMatch(compactPricingCSS,/\.cpr-review-/);
assert.ok(controller.indexOf('id="cpr-report-facts"') > controller.indexOf('class="cpr-footer"'), 'Reservations is the final page section, below the pricing save controls');
assert.ok(controller.indexOf('id="cpr-report-facts"') < controller.indexOf('id="cpr-season-dialog"'));
console.log('PASS: retired paid Site review queue and bottom Reservations section');

// New season date defaults and native end-picker anchor.
const defaultsStart = browser.indexOf('    const nextSeasonDay = ');
const defaultsEnd = browser.indexOf('    const setSeasonDateMode = ',defaultsStart);
assert.ok(defaultsStart>=0 && defaultsEnd>defaultsStart);
const dateHelpers = vm.runInNewContext(browser.slice(defaultsStart,defaultsEnd)+'; ({nextSeasonDay,newSeasonDefaults,syncSeasonEndDate})');
const {nextSeasonDay,newSeasonDefaults,syncSeasonEndDate}=dateHelpers;
assert.equal(nextSeasonDay('2027-04-30'),'2027-05-01');
assert.equal(nextSeasonDay('2027-12-31'),'2028-01-01');
assert.equal(nextSeasonDay('2028-02-28'),'2028-02-29');
assert.equal(nextSeasonDay('2027-04-31'),'');
assert.equal(newSeasonDefaults([
    {active:true,recurring:false,ends_on:'2027-04-30'},
    {active:false,recurring:false,ends_on:'2028-01-01'},
    {active:true,recurring:false,ends_on:'2027-03-31'},
],true).start,'2027-05-01');
assert.equal(newSeasonDefaults([],true).start,'');
assert.equal(newSeasonDefaults([{active:true,recurring:true,start:'04-01',end:'04-30'}],true).start,'05-01');
assert.equal(newSeasonDefaults([{active:true,recurring:true,start:'01-01',end:'12-31'}],true).start,'');
const startControl={type:'date',value:'2027-03-14'};
const endControl={value:'',min:'',removeAttribute(key){this[key]='';}};
syncSeasonEndDate(startControl,endControl,true);
assert.equal(endControl.min,'2027-03-14');
assert.equal(endControl.value,'2027-03-14');
endControl.value='2027-03-28';
syncSeasonEndDate(startControl,endControl,true);
assert.equal(endControl.value,'2027-03-28');
startControl.value='2027-04-01';
syncSeasonEndDate(startControl,endControl,true);
assert.equal(endControl.value,'2027-04-01');
startControl.type='text';
syncSeasonEndDate(startControl,endControl,true);
assert.equal(endControl.min,'');
has(browser,"newSeasonDefaults(state.allSeasons,state.calendarReady)",'New season uses saved calendar defaults');
has(browser,"$('season-start').addEventListener('change'",'Changing start anchors end picker');
console.log('PASS: next season date defaults and end date picker anchor');

const repeatFields = {
    'season-repeat': {checked:true,addEventListener(type,callback){this.toggle=callback;}},
    'season-start': {type:'date', value:'2027-05-28'},
    'season-end': {type:'date',value:'2027-09-05',removeAttribute(key){this[key]='';}},
    'season-start-label': {}, 'season-end-label': {}
};
const repeatEnd=browser.indexOf("    $('season-start').addEventListener('input'",defaultsEnd);
vm.runInNewContext(browser.slice(defaultsStart,repeatEnd),{$:id=>repeatFields[id]});
repeatFields['season-repeat'].toggle();
assert.equal(repeatFields['season-start'].type,'text');
assert.equal(repeatFields['season-start'].value,'05-28');
assert.equal(repeatFields['season-end'].value,'09-05');
repeatFields['season-repeat'].checked=false;
repeatFields['season-repeat'].toggle();
assert.equal(repeatFields['season-start'].type,'date');
assert.equal(repeatFields['season-start'].value,'2027-05-28');
assert.equal(repeatFields['season-end'].value,'2027-09-05');
const annualToDated=vm.runInNewContext(browser.slice(defaultsStart,repeatEnd)+'; recurringToDated',{$:id=>repeatFields[id]});
assert.deepEqual(Array.from(annualToDated(['11-01','04-30'],[],2027)),['2027-11-01','2028-04-30']);
assert.deepEqual(Array.from(annualToDated(['05-28','09-05'],[],2027)),['2027-05-28','2027-09-05']);
assert.deepEqual(Array.from(annualToDated(['02-29','09-05'],[],2027)),['2028-02-29','2028-09-05']);

assert.match(browser,/\$\('season-default'\)\.checked = data\s*\? Boolean\(data\.default\) : false;/);
console.log('PASS: annual toggle preserves selected month and day; new fallback is opt-in');


// Keep the Select All, manual picker and server validation aligned at 500 Sites.
has(browser, 'eligibleCount > 500', 'Select All must accept a 500-Site campground');
has(browser, 'state.bulkIds.size < 500', 'Manual selection permits 500 Sites');
has(browser, 'ids.length > 500', 'Select All limit matches the picker');
has(read('app/place-report/season-answers.php'), 'count($submitted) > 500', 'Server accepts up to 500 selected Sites');
has(read('js/admin/place-season-bulk-status.js'), 'const limit = 500;', 'Seasonal closure picker matches server limit');

// Loop uses canonical Site context and filters the same eligible ID selection as Select All.
has(controller, "'loop' => trim((string) ($context['pricing_loop'] ?? ''))", 'Use approved Site loop facts and imported evidence');
has(browser, 'const ids = pickerEligibleIds();', 'Select loop must use only visible eligible IDs');
has(browser, 'clearBulkEdits();\n        pickerLoop = next;', 'Changing loops clears hidden selections');
has(browser, "['Site','Loop','Type','Utilities','Capacity','Availability','Price']", 'Loop is immediately after Site');
// The Site column is a short code, not a duplicate of the adjacent Loop.
const labelStart = browser.indexOf('    const sitePickerLabel = ');
const labelEnd = browser.indexOf('    const pickerPrice = ',labelStart);
assert.ok(labelStart>=0 && labelEnd>labelStart);
const pickerLabel = vm.runInNewContext(browser.slice(labelStart,labelEnd)+'; sitePickerLabel');
assert.equal(pickerLabel({number:'008',name:'008 (Oak Loop)',loop:'Oak Loop'}),'008');
assert.equal(pickerLabel({number:'GS-A',name:'Group A (Pine Loop)'}),'GS-A');
assert.equal(pickerLabel({number:0,name:'Zero'}),'0');
assert.equal(pickerLabel({number:'',name:'Group Shelter'}),'Group Shelter');
assert.equal(pickerLabel({label:'Site #123'}),'Site #123');
has(browser,"sitePickerLabel(site), String(site.loop || '').trim()", 'Keep the number and loop in separate columns');
has(browser,"if (index === 0 && site.name) cell.title = site.name;",'Full name remains available on hover');
has(compactPricingCSS,'--cpr-picker-cols:minmax(0,.7fr) minmax(0,.9fr)','Reallocate some Site column width to the other columns');
const loopStart = browser.indexOf('    const loopValue = ');
const loopEnd = browser.indexOf('    const renderLoopFilter = ',loopStart);
const loopContext = {state:{sites:[{id:1,loop:'Pine'},{id:2,loop:' pine '},{id:3,loop:'Oak'},{id:4,loop:'Pine'},{id:5,loop:''}]},pickerLoop:'pine',bulkEligible:id=>id!==4};
const loopIds = vm.runInNewContext(browser.slice(loopStart,loopEnd)+'; pickerEligibleIds()',loopContext);
assert.equal(JSON.stringify(loopIds),'["1","2"]','Only eligible Sites in selected loop');
loopContext.pickerLoop='';
assert.equal(JSON.stringify(vm.runInNewContext(browser.slice(loopStart,loopEnd)+'; pickerEligibleIds()', {...loopContext})),'["1","2","3","5"]','All loops retains normal Select All');


// Run the actual batch save + Place/season reload handlers with a mocked DOM
// and transport. No production requests, DB changes or browser dependency.
async function verifyBulkSaveRetention() {
    const extract=(start,end)=>{
        const a=browser.indexOf(start),b=browser.indexOf(end,a+start.length);
        assert.ok(a>=0 && b>a,start);
        return browser.slice(a,b);
    };
    const nodes=new Map();
    const $=id=>{
        if (!nodes.has(id)) nodes.set(id,{
            value:'',scrollTop:0,options:[],disabled:false,validity:{valid:true},
            replaceChildren(){this.options=[];this.value='';},
            append(o){if(!this.options.length)this.value=o.value;this.options.push(o);},
            addEventListener(event,handler){this[event]=handler;},
        });
        return nodes.get(id);
    };
    const sites=Array.from({length:125},(_,i)=>({id:i+1,label:'Site '+(i+1),listed:true,loop:'Pine'}));
    sites.push({id:126,label:'Other loop',listed:true,loop:'Oak'});
    const fresh=sites.map(s=>s.id===124?{...s,listed:false}:s.id===125?{...s,loop:'Oak'}:s);
    const state={place:{id:7,name:'Test'},reportPlaceId:7,sites,seasons:[{id:1,name:'Peak'},{id:2,name:'Off peak'}],
        bulk:{version:'old',rate_version:'old-rate',rates_editable:true,statuses:{}},
        bulkIds:new Set(sites.slice(0,125).map(s=>String(s.id))),bulkRequest:0,placeRequest:0,siteRequest:0,searchRequest:0,
        seasonId:2,selectedChoice:'multiple'};
    $('site').value='multiple';
    $('bulk-season').value='2';
    $('bulk-sites').scrollTop=700;
    $('bulk-method').value='fcfs';
    $('bulk-rate-weekday').value='30';
    const messages=[],requests=[];
    let sent,failPost=false,failReload=false;
    const noop=()=>{};
    const ctx={$,state,URL,endpoint:'/campsite-pricing.php',
        pickerLoop:'pine',pickerPlaceId:'7',pickerSort:'price',pickerDirection:-1,
        isMultiple:()=>$('site').value==='multiple',detailed:()=>true,profileDirty:()=>false,reportDirty:()=>false,
        pickerBusy:()=>false,changesForSave:()=>[],bulkDirty:()=>false,
        clearBulkEdits:()=>{state.bulkIds.clear();$('bulk-method').value='';for(const k of ['weekday','weekend','holiday','vehicle'])$('bulk-rate-'+k).value='';},
        loadSelectedSite:async()=>{state.site=state.sites.find(s=>String(s.id)===$('site').value)||null;},
        bulkLabels:{fcfs:'First come'},bulkRateKeys:['weekday','weekend','holiday','vehicle'],
        bulkRatePatch:()=>Object.fromEntries(['weekday','weekend','holiday','vehicle'].map(k=>[k,$('bulk-rate-'+k).value]).filter(([,v])=>v!=='')),
        clearBulkRates:()=>{for(const k of ['weekday','weekend','holiday','vehicle'])$('bulk-rate-'+k).value='';},
        bulkMessage:(s,error)=>messages.push({s,error}),status:noop,setEditorEnabled:noop,
        bulkEligible:id=>Object.hasOwn(state.bulk?.statuses||{},String(id)),
        pickerSites:()=>state.sites.filter(s=>s.loop.toLowerCase()==='pine'),
        renderBulkSites:()=>{$('bulk-sites').scrollTop=0;},renderFeePolicies:noop,renderOccupancyPricing:noop,
        renderReservationRules:noop,renderProfile:noop,clearResults:noop,clearReportFacts:noop,
        resetSiteSelection:()=>{throw new Error('A same-Place save must not reset the picker');},
        acceptReportFacts:noop,renderLoopFilter:noop,setSiteSummary:noop,renderSeasons:noop,renderEditor:noop,
        formatRange:()=>'',document:{createElement:()=>({})},
        window:{confirm:()=>true,location:{href:'https://example.com/campsite-pricing.php'},history:{replaceState:noop}},
        fetch:async (url,options)=>{
            sent=JSON.parse(options.body);
            return {ok:!failPost,json:async()=>failPost?{message:'Conflict'}:{success:true,availability:{},updated:125}};
        },
        api:async params=>{
            requests.push(params);
            if(failReload)throw new Error('Network unavailable');
            if(params.ajax==='place')return {place:{id:7,name:'Test'},sites:fresh,seasons:state.seasons};
            return {availability:{version:'fresh-'+params.season_id,rate_version:'fresh-rate',rates_editable:true,
                day_ids:[123],statuses:Object.fromEntries(fresh.filter(s=>s.listed&&s.id!==123).map(s=>[String(s.id),'fcfs']))}};
        },
    };
    vm.runInNewContext(
        extract('    const singleSiteSelected = ','    const bulkDirty = ')+
        extract('    const loadBulk = ','    const choosePickerSite = ')+
        extract('    const choosePickerSite = ',"    $('bulk-season').addEventListener")+
        extract("    $('bulk-multiple').addEventListener","    $('loop-filter').addEventListener")+
        extract('    const loadPlace = ','    const loadSelectedSite = ')+
        extract("    $('bulk-save').addEventListener",'    const matchingId = ')+
        "this.reloadSeason = loadBulk; this.chooseSite = choosePickerSite; this.targets = rateTargetIds;",ctx);
    await $('bulk-save').click();
    assert.equal(sent.site_ids.length,125,'Save exact original batch');
    assert.equal(sent.season_id,2);
    assert.equal(sent.availability_version,'old');
    assert.deepEqual(requests.map(r=>r.ajax),['place','bulk-availability'],'Only one Place and one chosen-season reload');
    assert.equal(requests[1].season_id,'2');
    assert.equal($('site').value,'multiple');
    assert.equal($('bulk-season').value,'2');
    assert.equal($('bulk-sites').scrollTop,700);
    assert.equal(ctx.pickerLoop,'pine');
    assert.equal(ctx.pickerSort,'price');
    assert.equal(ctx.pickerDirection,-1);
    assert.equal(state.bulkIds.size,122,'Retain only original, visible and server-eligible IDs');
    assert.ok(!state.bulkIds.has('123')&&!state.bulkIds.has('124')&&!state.bulkIds.has('125')&&!state.bulkIds.has('126'));
    assert.equal(state.bulk.version,'fresh-2');
    assert.equal($('bulk-method').value,'');
    assert.equal($('bulk-rate-weekday').value,'');
    assert.match(messages.at(-1).s,/122 Sites remain selected/);
    $('bulk-season').value='0';
    await ctx.reloadSeason();
    $('bulk-rate-weekday').value='45';
    $('bulk-method').value='fcfs'; // A base-rate request must never change availability.
    await $('bulk-save').click();
    assert.equal(sent.season_id,0,'Base schedule sent without creating a season');
    assert.equal(sent.availability,'','Base rate save ignores seasonal availability');
    assert.equal(sent.rates.weekday,'45');
    assert.equal($('bulk-season').value,'0','Retain Base Rates selection after save');
    assert.equal(state.bulkIds.size,122,'Retain selected Sites after base rate save');
    await $('bulk-multiple').click();
    assert.equal($('site').value,'1','Turning off multiple selection keeps one Site');
    assert.equal(state.bulkIds.size,0,'Multiple selection is cleared');
    await ctx.chooseSite('2');
    assert.equal($('site').value,'2','Second Site can be selected independently in Base Rates');
    assert.equal(JSON.stringify(ctx.targets()),'["2"]','Base Rate targets only the single selected Site');
    await ctx.chooseSite('123');
    assert.equal($('site').value,'123','Non-batch-eligible Site is still selectable');
    assert.equal(JSON.stringify(ctx.targets()),'["123"]','Day-use Site can receive an individual base rate');
    $('bulk-rate-weekday').value='150';
    $('bulk-rate-vehicle').value='8';
    await $('bulk-save').click();
    assert.deepEqual(sent.site_ids,[123],'Pavilion price saves only to its own Site');
    assert.equal(sent.season_id,0);
    assert.equal(sent.rates.weekday,'150');
    assert.ok(!Object.hasOwn(sent.rates,'vehicle'),'No nightly vehicle fee for day-use Site');
    assert.equal($('site').value,'123','Pavilion selection retained');
    await ctx.chooseSite('2');
    $('bulk-rate-weekday').value='50';
    await $('bulk-save').click();
    assert.equal(JSON.stringify(sent.site_ids),'[2]','Single Base Rates save affects exactly one Site');
    assert.equal($('site').value,'2','Save retains single Site selection');
    assert.equal(state.bulkIds.size,0,'Save does not turn multiple selection back on');
    assert.equal($('bulk-season').value,'0','Save retains base schedule');
    $('bulk-season').value='1';
    await ctx.reloadSeason();
    $('bulk-rate-weekday').value='55';
    await $('bulk-save').click();
    assert.deepEqual(sent.site_ids,[2],'Dated single Site uses the same save action');
    assert.equal(sent.season_id,1);
    assert.equal($('site').value,'2');
    await $('bulk-multiple').click();
    assert.equal($('site').value,'multiple','Multiple mode engages only when requested');
    assert.ok(state.bulkIds.has('2'),'Explicit toggle retains selected Site');
    state.bulkIds=new Set(fresh.filter(s=>s.listed&&s.id!==123&&s.loop==='Pine').map(s=>String(s.id)));
    $('bulk-season').value='1';
    await ctx.reloadSeason();
    assert.equal(state.bulkIds.size,122,'Changing seasons retains the selection');
    assert.equal(state.bulk.version,'fresh-1');
    $('bulk-rate-weekday').value='35';
    failPost=true;
    await $('bulk-save').click();
    assert.equal(state.bulkIds.size,122,'Failed save retains selection');
    assert.equal($('bulk-rate-weekday').value,'35','Failed save retains unsaved edits');
    failPost=false;failReload=true;
    await $('bulk-save').click();
    assert.equal(state.bulkIds.size,122,'Committed save with failed refresh retains selection');
    assert.equal(state.bulk,null,'No subsequent save using stale versions');
    assert.equal($('bulk-rate-weekday').value,'','Committed edits are not accidentally submitted again');
    assert.match(messages.at(-1).s,/Saved, but/);
    console.log('PASS: bulk save retains selection, season, loop, sort and scroll; fresh revisions and failure handling');
}
verifyBulkSaveRetention().catch(error=>{console.error(error);process.exitCode=1;});

// Occupancy preview must show dated prices, even when the base is absent.
{
    const body=browser.slice(browser.indexOf('    const occupancyScheduleSummary ='),browser.indexOf('    const renderOccupancyPricing ='));
    const summarize=new Function('money','dateLabel',body+'return occupancyTierSummary;')(v=>v==null?'Not set':'$'+Number(v).toFixed(2),v=>v);
    const seasons=[{id:1,name:'Peak Season',recurring:false,starts_on:'2027-05-20',ends_on:'2027-10-14'},
        {id:2,name:'Peak Season',recurring:false,starts_on:'2028-05-18',ends_on:'2028-10-13'}];
    assert.equal(summarize({price:null,seasons:[{season_id:1,price:50},{season_id:2,price:50}]},'night',seasons,[]),'Peak Season (2027, 2028): $50.00 / night');
    assert.equal(summarize({price:0},'night',[],[]),'$0.00 / night');
    assert.ok(summarize({seasons:[{season_id:1,price:61,weekend_price:66}]},'night',seasons,[]).includes('Weekend $66.00'));
    assert.equal(summarize({},'night',[],[]),'Not set / night');
    has(browser,'occupancyTierSummary(tier,row.unit,state.allSeasons,state.pricingHolidays)','Render actual group-size seasonal rates');
}
