<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/place-pricing.php';
require_once dirname(__DIR__, 2) . '/app/place-report.php';
set_error_handler(static function (int $level, string $message, string $file, int $line): never { throw new ErrorException($message, 0, $level, $file, $line); });
function check(bool $ok, string $why): void { if (!$ok) throw new RuntimeException($why); }
function bad(callable $fn, string $why): void { try { $fn(); } catch (InvalidArgumentException) { return; } throw new RuntimeException($why); }
$doc = llama_pricing_empty();
$doc['holidays'][] = ['name' => 'Holiday', 'start' => '2027-07-02', 'end' => '2027-07-05'];
$doc['rows'][] = ['name' => 'Single pull-through', 'match' => ['category' => 'single', 'layout' => 'pull_through'], 'price' => 24, 'weekend_price' => 28, 'holiday_price' => 32, 'seasons' => [['name' => 'Summer', 'start' => '06-01', 'end' => '08-31', 'recurring' => true, 'price' => 30, 'weekend_price' => 34, 'holiday_price' => 38]]];
$doc = llama_pricing_validate($doc);
$site = ['id' => 2, 'raw_site_type' => 'STANDARD NONELECTRIC', 'parking_style' => 'pull_through', 'features' => [['feature_key' => 'capacity_size_rating', 'feature_value' => 'Single']]];
check(llama_pricing_for_site($doc, $site, '2027-07-03')['amount'] === 38.0, 'Holiday must replace weekend, never add');
check(llama_pricing_for_site($doc, $site, '2027-06-04')['amount'] === 34.0, 'Seasonal weekend');
check(llama_pricing_for_site($doc, $site, '2027-05-04')['amount'] === 24.0, 'Base schedule');
check(llama_pricing_for_site($doc, $site)['label'] === '$24 to $38 / night', 'Published range');
check(llama_pricing_place_summary($doc) === 'From: $24 / night', 'Place card shows the lowest rate');
check(llama_pricing_money(59.8) === '$59.80', 'Prices with cents keep both digits');
check(count(array_filter(llama_calendar_events(),static fn($e)=>$e['kind']==='federal'))===11,'All nationwide federal holidays');
foreach ([
    ['memorial_day',2027,false,'2027-05-31'],
    ['memorial_day',2028,false,'2028-05-29'],
    ['labor_day',2027,false,'2027-09-06'],
    ['thanksgiving',2027,false,'2027-11-25'],
    ['thanksgiving',2028,false,'2028-11-23'],
    ['independence_day',2027,false,'2027-07-04'],
    ['independence_day',2027,true,'2027-07-05'],
    ['new_years_day',2028,true,'2027-12-31'],
    ['national_llama_day',2027,false,'2027-12-09'],
] as [$id,$year,$observed,$expected]) {
    check(llama_calendar_event_date($id,$year,$observed)===$expected,'Calendar event date '.$id.' '.$year);
}
$named=$doc;
$named['holidays']=[
    ['id'=>'thanksgiving','calendar_event'=>'thanksgiving'],
    ['id'=>'observed-new-year','calendar_event'=>'new_years_day','calendar_observed'=>true],
];
$named=llama_pricing_validate($named);
check(llama_pricing_validate($named)===$named,'Named holiday validation and revision hashes are stable');
check(llama_pricing_in_period($named['holidays'][1],'2027-12-31'),'Observed New Year crosses years');
check(!llama_pricing_in_period($named['holidays'][1],'2028-01-01'),'Observed is distinct from actual date');
$named['rows'][0]['holiday_price']=45.0;
check(llama_pricing_for_site($named,$site,'2027-11-25')['amount']===45.0,'Named holiday drives actual price');
check(llama_pricing_for_site($named,$site,'2028-11-23')['amount']===45.0,'Same saved event drives next year price');
check(llama_pricing_for_site($named,$site,'2028-11-24')['amount']===28.0,'Do not charge holiday rate on an ordinary Friday');
$named['reservation_rules']=[['id'=>'thanksgiving-min','name'=>'Thanksgiving minimum','when'=>'holiday','holiday_ids'=>['thanksgiving'],'minimum_nights'=>3]];
$named=llama_pricing_validate($named);
check(llama_reservation_rules_for_night($named,2,null,'2028-11-23','2028-11-23')['minimum_nights']===3,'Named holiday triggers existing reservation rule');
bad(static fn()=>llama_calendar_named_period(['calendar_event'=>'unknown']),'Reject nonexistent events');
bad(static fn()=>llama_calendar_named_period(['calendar_event'=>'halloween','calendar_observed'=>true]),'Observed mode only for federal holidays');
check(llama_calendar_picker_events(2027)['thanksgiving']['actual'][1]==='2027-11-25','Admin date previews share server calendar');

$zero = $doc; $zero['rows'][0]['price'] = 0.0;
check(llama_pricing_for_site($zero, $site, '2027-05-04')['label'] === 'Free', 'Explicit zero');
$inherit = $doc; $inherit['rows'][0]['seasons'][0]['weekend_price'] = null;
check(llama_pricing_for_site($inherit, $site, '2027-06-04')['amount'] === 28.0, 'Blank cell inherits same base-schedule cell');
$pullIn = $doc; $pullIn['rows'][0]['match']['layout'] = 'back_pull_in';
$front = $site; $front['parking_style'] = ''; $front['features'][] = ['feature_key' => 'parking_type', 'feature_value' => 'Front-In'];
check(llama_pricing_for_site($pullIn, $front, '2027-05-04')['amount'] === 24.0, 'RIDB Front-In matches back/pull-in rate');
$missing = $site; $missing['features'] = []; $missing['double_driveway'] = true;
check(llama_pricing_for_site($doc, $missing)['state'] === 'needs_review', 'Unknown size is not Single or Double');
$conflict = $doc; $conflict['rows'][] = $doc['rows'][0];
check(llama_pricing_for_site($conflict, $site)['state'] === 'conflict', 'Overlapping matching rows');
$conflict = $doc; $conflict['rows'][0]['seasons'][] = $doc['rows'][0]['seasons'][0];
check(llama_pricing_for_site($conflict, $site, '2027-06-04')['state'] === 'conflict', 'Overlapping dates');
$specific = $doc; $specific['rows'][] = ['name' => 'Site override', 'match' => ['site_ids' => [2]], 'unit' => 'night', 'price' => 99];
check(llama_pricing_for_site($specific, $site, '2027-07-03')['amount'] === 99, 'Explicit Site overrides category schedule');
check(llama_pricing_place_summary($specific) === llama_pricing_place_summary($doc), 'Do not leak individual prices into Place summaries');
$scoped = llama_pricing_empty();
$scoped['rows'] = [
    ['match' => ['site_ids' => [2]], 'seasons' => [['name' => 'Winter', 'start' => '11-16', 'end' => '03-20', 'recurring' => true, 'price' => 15]]],
    ['match' => ['site_ids' => [3]], 'price' => 1],
];
$scoped = llama_pricing_validate($scoped);
check(llama_pricing_place_overview($scoped) === ['label' => '', 'status' => 'unknown'], 'Site prices require public Site matches');
check(llama_pricing_place_overview($scoped, [llama_pricing_for_site($scoped, $site)]) === ['label' => 'From: $15 / night', 'status' => 'paid'], 'Public seasonal Site rates drive the starting price and Paid status');
check(llama_pricing_place_overview($zero) === ['label' => 'From: $0 / night', 'status' => 'mixed'], 'Free and paid nights are mixed');
check(llama_pricing_place_overview(['rows' => [['price' => 0]]]) === ['label' => 'Free', 'status' => 'free'], 'Only zero-price nights are Free');
$weekly = $doc; $weekly['rows'][0]['unit'] = 'week';
check(llama_pricing_for_site($weekly, $site)['state'] === 'unknown', 'Weekly price never divided into nightly');
check(llama_pricing_for_site($weekly, $site, null, 'week')['label'] === '$24 to $38 / week', 'Published weekly unit');
$wrap = ['start' => '11-01', 'end' => '02-28', 'recurring' => true];
check(llama_pricing_in_period($wrap, '2027-01-01') && !llama_pricing_in_period($wrap, '2027-06-01'), 'Recurring season across New Year');
bad(fn() => llama_pricing_amount('garbage'), 'Bad amount must not become zero');
bad(fn() => llama_pricing_amount(-1), 'Negative amount');
bad(fn() => llama_pricing_amount(INF), 'Infinite amount');
bad(fn() => llama_pricing_validate('{broken'), 'Malformed JSON');
bad(fn() => llama_pricing_period(['start' => '2027-02-30', 'end' => '2027-03-01']), 'Invalid dates');
$bad = $doc; $bad['rows'][0]['source_url'] = 'javascript:alert(1)'; bad(fn() => llama_pricing_validate($bad), 'Unsafe source URL');
$bad = $doc; $bad['rows'][0]['match']['site_selection'] = true; $bad['rows'][0]['match']['site_ids'] = []; bad(fn() => llama_pricing_validate($bad), 'An empty explicit Site selection must not apply to all Sites');
$bad = $doc; $bad['rows'][0]['match']['site_ids'] = ['not-a-site']; bad(fn() => llama_pricing_validate($bad), 'Invalid ID');
check(llama_pricing_decode('{broken')['invalid'] === true, 'Persisted invalid data fails closed');
bad(fn() => llama_pricing_validate([['name' => 'Summer', 'price' => 10, 'season' => 'peak']]),
    'Unversioned legacy rate lists must not be accepted as current price documents');
$event = $doc; $event['rows'][0]['holiday_prices'] = ['holiday-0' => 80];
$event = llama_pricing_validate($event);
check(llama_pricing_for_site($event, $site, '2027-07-03')['amount'] === 80.0, 'Specific event overrides generic summer holiday');
$winter = $event;
$winter['rows'][0]['seasons'][] = ['season_id' => 7, 'price' => 0, 'holiday_price' => null];
$winter = llama_pricing_validate($winter);
$winter['_season_id'] = 7;
check(llama_pricing_for_site($winter, $site, '2027-07-03')['amount'] === 0.0, 'Linked season replaces legacy rates including holiday and weekend prices');
$winter['_season_id'] = 8;
check(llama_pricing_for_site($winter, $site, '2027-07-03')['amount'] === 80.0, 'Another season retains the legacy date schedule');
$winter['rows'][] = [
    'id' => 'another-season', 'name' => 'Another season', 'unit' => 'night',
    'match' => ['site_ids' => [$site['id']]],
    'seasons' => [['season_id' => 9, 'price' => 25]],
];
check(llama_pricing_for_site($winter, $site, '2027-07-03')['amount'] === 80.0, 'Out-of-season rows cannot mask an active price');
$fields = llama_place_report_fields();
check(!isset($fields['place_rate_cards_json']), 'Legacy pricing JSON must not be a Scout Report answer');
check(!$fields['fee']['approved_question'], 'No competing base-fee editor');
check(llama_pricing_validate(json_encode($doc)) === $doc, 'Dedicated pricing validator preserves valid data');
bad(fn() => llama_pricing_validate('{broken'), 'Invalid pricing documents must be rejected');
$pricingController = file_get_contents(dirname(__DIR__, 2) . '/admin/campsite-pricing.php');
check(is_string($pricingController) && str_contains($pricingController, 'admin_cpr_save(')
    && str_contains($pricingController, 'admin_cpr_save_season('),
    'Campsite Pricing must own rate and season writes');

// Real SQLite integration checks document persistence reads and batched Site
// attributes without mutating the public official Site facts.
$db = new PDO('sqlite::memory:'); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE place_rules (place_id INTEGER PRIMARY KEY, rate_cards_json TEXT, fee REAL)');
$db->exec('CREATE TABLE place_report_current_answers (place_id INT, target_scope TEXT, target_source TEXT, target_id INT, question_key TEXT, answer_state TEXT, value_json TEXT)');
$q = $db->prepare('INSERT INTO place_rules VALUES (1, ?, 500)'); $q->execute([json_encode($doc)]);
$loaded = llama_pricing_document($db, ['id' => 1]);
check($loaded === $doc, 'Saved document supersedes obsolete scalar');
$db->exec("INSERT INTO place_report_current_answers VALUES (1, 'site', 'campsite_record', 2, 'capacity_size_rating', 'answered', '\"Single\"')");
$public = ['id' => 2, 'raw_site_type' => 'STANDARD', 'parking_style' => 'pull_through'];
$result = llama_pricing_enrich_sites($db, ['id' => 1], [$public], $loaded, '2027-07-03')[0];
check($result['pricing']['amount'] === 38.0, 'Approved Site attribute selects rate');
check(!isset($result['pricing_category']), 'No raw community attributes in public output');
$db->exec("UPDATE place_report_current_answers SET answer_state = 'unknown', value_json = 'null'");
check(llama_pricing_enrich_sites($db, ['id' => 1], [$site], $loaded)[0]['pricing']['state'] === 'needs_review', 'Explicit Unknown blocks stale imported category');
// Non-electric is the pricing fallback, not a published utility answer.
$utilityDoc = llama_pricing_validate(['version'=>2,'holidays'=>[],'rows'=>[
    ['match'=>['hookups'=>'none'],'price'=>18],
    ['match'=>['hookups'=>'electric'],'price'=>24],
]]);
foreach ([
    ['electric_hookup'=>null],
    ['electric_hookup'=>''],
    ['electric_hookup'=>'Select'],
    ['electric_hookup'=>'unknown'],
    ['electric_hookup'=>'__LLAMA_UNKNOWN__'],
    ['electric_hookup'=>false,'water_hookup'=>true],
    ['raw_site_type'=>'STANDARD NONELECTRIC'],
] as $fixture) {
    check(llama_pricing_match(['hookups'=>'none'],$fixture) === 1, 'Non-electric pricing accepts absence of known power');
    check(llama_pricing_match(['hookups'=>'electric'],$fixture) === null, 'No accidental electric match');
    check(llama_pricing_for_site($utilityDoc,$fixture,'2027-05-04')['amount'] === 18.0, 'Non-electric pricing resolves consistently');
    check(llama_pricing_for_site($utilityDoc,$fixture)['label'] === '$18 / night', 'Undated non-electric pricing displays its published range');
}
foreach ([
    ['electric_hookup'=>true],
    ['electric_service'=>'30a'],
    ['electric_service'=>'50 AMP'],
    ['raw_site_type'=>'STANDARD ELECTRIC'],
    ['hookup_status'=>'full'],
] as $fixture) {
    check(llama_pricing_match(['hookups'=>'none'],$fixture) === null, 'Known power excluded from Non-electric');
    check(llama_pricing_match(['hookups'=>'electric'],$fixture) === 1, 'Known electric match');
}
$fullUtilityDoc = $utilityDoc;
$fullUtilityDoc['rows'][] = ['match'=>['hookups'=>'full'],'price'=>30,'unit'=>'night'];
$fullUtilityDoc = llama_pricing_validate($fullUtilityDoc);
check(llama_pricing_for_site($fullUtilityDoc,['electric_hookup'=>true,'water_hookup'=>true,'sewer_hookup'=>true],'2027-05-04')['amount'] === 30.0, 'Full hookups retain higher specificity');
$powerAnswer = $db->prepare("INSERT INTO place_report_current_answers VALUES (1,'site','campsite_record',?,?,?,?)");
$powerAnswer->execute([10,'hookup_electric_service','answered',json_encode('30a')]);
$powerAnswer->execute([11,'hookup_electric_service','unknown','null']);
$powerAnswer->execute([12,'hookup_electric_service','unknown','null']);
$powerAnswer->execute([13,'hookup_electric_service','answered',json_encode('none')]);
$utilitySites = [['id'=>10],['id'=>11],['id'=>12,'electric_hookup'=>true],['id'=>13,'electric_hookup'=>true]];
$resolvedUtilities = llama_pricing_enrich_sites($db,['id'=>1],$utilitySites,$utilityDoc,'2027-05-04');
check(array_column(array_column($resolvedUtilities,'pricing'),'amount') === [24.0,18.0,24.0,18.0],
    'Canonical override, unknown fallback, known imported power and explicit None resolve correctly');
check(!array_key_exists('electric_hookup',$resolvedUtilities[1]), 'Pricing does not manufacture a verified hookup answer');
$powerAnswer->execute([14,'hookup_electric_service','answered',json_encode('20-50a')]);
$powerAnswer->execute([15,'hookup_electric_service','answered',json_encode('unspecified')]);
$powerAnswer->execute([16,'site_hookups_available','answered','false']);
$powerAnswer->execute([17,'hookup_electric_service','answered',json_encode('none')]);
$powerAnswer->execute([17,'hookup_water','answered','true']);
$powerAnswer->execute([17,'hookup_sewer','answered','false']);
$contexts=llama_pricing_effective_site_contexts($db,1,[
    ['id'=>14,'electric_hookup'=>false,'electric_service'=>'','hookup_status'=>'none'],
    ['id'=>15],['id'=>16,'electric_hookup'=>true,'electric_service'=>'30 amp','hookup_status'=>'full'],
    ['id'=>17,'electric_hookup'=>true,'electric_service'=>'50 amp','hookup_status'=>'full'],
],$fullUtilityDoc);
check($contexts[14]['electric_hookup']===true && $contexts[14]['electric_service']==='20/50 amp','Picker reads updated canonical amperage');
check($contexts[15]['electric_hookup']===true && $contexts[15]['electric_service']==='','Unknown amperage still establishes electricity');
check($contexts[16]['hookup_status']==='none' && $contexts[16]['electric_hookup']===false,'No hookups supersedes stale raw utilities');
check($contexts[17]['hookup_status']==='water_only' && $contexts[17]['electric_service']==='','Water-only summary follows canonical answers');

// Exercise a campground-sized hot path with unrelated imported amenities.
$feature=static fn($key,$name,$value)=>['feature_key'=>$key,'qualifier'=>$name,'feature_value'=>$value,'source_provider'=>'Recreation.gov / RIDB','is_active'=>1];
$fixture=['source_provider'=>'ridb','raw_site_type'=>'STANDARD ELECTRIC','accessible_status'=>'yes','features'=>[
    $feature('electric_hookup','Electric Hookup','Yes'),
    $feature('electric_amperage','Amperage','30/50 amps'),
    $feature('water_hookup','Water Hookup','Yes'),
    $feature('sewer_hookup','Sewer Hookup','No'),
    $feature('picnic_table','Picnic Tables','Yes'),
    $feature('fire_ring','Campfire Rings','Yes'),
    $feature('source_attribute','Unmapped attribute','Some source text'),
]];
$fixture['features']=array_merge($fixture['features'],array_fill(0,20,$feature('source_attribute','Unrelated attribute','Unrelated value')));
$utilityKeys=array_flip(['hookup_electric','hookup_water','hookup_sewer','hookup_electric_service','site_hookups_available']);
$full=llama_place_report_campsite_imported_form_values($fixture);
$only=llama_place_report_campsite_utility_values($fixture);
check($only===array_intersect_key($full,$utilityKeys),'Utility-only projection preserves full questionnaire values');
check($only['hookup_electric_service']==='30-50a' && $only['site_hookups_available']==='1','Preserve actual amperage and parent answer');
$context=llama_pricing_site_utility_context($fixture,['hookup_electric_service'=>'20a']);
check($context['electric_service']==='15/20 amp' && $context['electric_hookup']===true,'Preserve manual overrides in optimized path');
$start=hrtime(true);
for($i=0;$i<400;$i++) llama_place_report_campsite_imported_form_values($fixture);
$fullMs=(hrtime(true)-$start)/1e6;
$start=hrtime(true);
for($i=0;$i<400;$i++) llama_place_report_campsite_utility_values($fixture);
$utilityMs=(hrtime(true)-$start)/1e6;
printf("400 Site fixture projections: full %.2f ms; utilities only %.2f ms\n",$fullMs,$utilityMs);
// Compare the fixed dictionary against the original rebuilding algorithm,
// without a machine-dependent absolute runtime threshold.
$definitions=llama_ridb_normalization_definitions();
$start=hrtime(true);
for($i=0;$i<1000;$i++) {
    $legacy=[];
    foreach($definitions as $canonical=>$definition)
        foreach($definition['aliases']??[] as $alias) $legacy[llama_ridb_normalization_key($alias)]=$canonical;
    $legacyMatch=$legacy['ELECTRIC HOOKUP']??null;
}
$legacyMs=(hrtime(true)-$start)/1e6;
$start=hrtime(true);
for($i=0;$i<1000;$i++) $cachedMatch=llama_ridb_normalization_match('Electric Hookup')['canonical']??null;
$cachedMs=(hrtime(true)-$start)/1e6;
check($cachedMatch==='electric_hookup' && $cachedMatch===$legacyMatch && $legacy===llama_ridb_normalization_alias_index(),'Cached catalog preserves all aliases');
printf("1000 normalization lookups: rebuilding %.2f ms; cached %.2f ms\n",$legacyMs,$cachedMs);
$many = array_map(static fn($i) => array_merge($site, ['id' => $i]), range(3, 402));
check(count(llama_pricing_enrich_sites($db, ['id' => 1], $many, $loaded)) === 400, '400 Sites share one rate card');
$unresolved = llama_pricing_enrich_sites($db, ['id' => 1], [$site], $loaded)[0];
check($unresolved['pricing_summary'] === '', 'Public Site summary omits the internal pricing review message');
require_once dirname(__DIR__,2).'/app/place-report/site-booking.php';
// The former manual-overall badge fixture is now covered by the real
// MariaDB carrier-history/current-answer integration (including scope isolation).
check(llama_report_catalog_cell_rating(['connectivity_att'=>4,'connectivity_verizon'=>3],[],'developed-campground')===3.5,
    'Signal score uses both available carriers, including fractional averages');
check(llama_authorized_site_cell_ratings($db,1,[],'developed-campground')===[],'Empty Site scope returns no ratings');
echo "PASS: shared pricing rules, canonical validation, storage reads, public projection, and 400-Site matching\n";

$old = $doc; unset($old['profile']);
check(llama_pricing_validate($old) === $doc, 'Existing v2 documents gain a default profile without losing rows');
$estimated = $doc;
$estimated['profile'] = ['mode' => 'estimated', 'ranges' => ['night' => ['min' => 24, 'max' => 100], 'month' => ['min' => 400, 'max' => 1200]]];
$estimated = llama_pricing_validate($estimated);
check($estimated['rows'] === $doc['rows'], 'Mode changes preserve exact rows');
check(llama_pricing_place_overview($estimated) === ['label' => 'Estimated: $24 to $100 / night', 'status' => 'paid'], 'Estimated range classifies paid without a fake exact price');
check(llama_pricing_enrich_sites($db, ['id' => 1], [$site], $estimated)[0]['pricing_summary'] === '', 'Dormant detailed rates are not published as Site prices');
$contact = $estimated;
$contact['profile']['mode'] = 'contact';
$contact['profile']['fee_status'] = 'paid';
$contact = llama_pricing_validate($contact);
check(llama_pricing_place_overview($contact) === ['label' => 'Contact for pricing', 'status' => 'paid'], 'Known paid with no published amount');
$contact['profile']['fee_status'] = 'unknown';
check(llama_pricing_place_overview($contact)['status'] === 'unknown', 'Explicit unknown does not imply free or paid');
$estimateZero = llama_pricing_empty();
$estimateZero['profile'] = ['mode' => 'estimated', 'ranges' => ['night' => ['min' => 0]]];
$estimateZero = llama_pricing_validate($estimateZero);
check(llama_pricing_place_overview($estimateZero)['status'] === 'unknown', 'Incomplete zero estimate does not establish free camping');
$seasonOnly = llama_pricing_empty();
$seasonOnly['rows'][] = ['unit' => 'night', 'seasons' => [['season_id' => 1, 'weekend_price' => 25]]];
$seasonOnly = llama_pricing_validate($seasonOnly);
check(llama_pricing_place_overview($seasonOnly)['status'] === 'paid', 'Seasonal weekend rate establishes paid');
$vehicleOnly = llama_pricing_empty();
$vehicleOnly['rows'][] = ['unit' => 'vehicle_night', 'price' => 8];
check(llama_pricing_place_overview(llama_pricing_validate($vehicleOnly))['status'] === 'unknown', 'Additional vehicle fee is not a camping rate');
bad(fn() => llama_pricing_profile(['mode' => 'managed']), 'Transactional mode must not be accepted as informational pricing');
bad(fn() => llama_pricing_profile(['fee_status' => 'invalid']), 'Reject invalid fee state');
bad(fn() => llama_pricing_profile(['ranges' => ['night' => ['min' => 100, 'max' => 24]]]), 'Reject inverted range');
bad(fn() => llama_pricing_profile(['ranges' => ['night' => ['min' => -1]]]), 'Reject negative estimate');
bad(fn() => llama_pricing_profile(['source_url' => 'javascript:alert(1)']), 'Reject unsafe URL');
bad(fn() => llama_pricing_profile(['verified_on' => '2026-02-30']), 'Reject invalid verification date');
echo "PASS: backward-compatible informational pricing profiles, paid classification and dormant Site rates\n";

// Exercise actual map output against a small database. These are Place-wide
// rows, so no Site identities are required or exposed by this classifier.
require_once dirname(__DIR__, 2) . '/app/camping-fee-map.php';
$mapDb = new PDO('sqlite::memory:');
$mapDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$mapDb->exec('CREATE TABLE place_rules (place_id INTEGER PRIMARY KEY, rate_cards_json TEXT, fee REAL)');
$mapDb->exec('CREATE TABLE place_camping_fee_evidence (id INTEGER PRIMARY KEY, place_id INTEGER, place_campsite_id INTEGER, status TEXT, verified_on TEXT)');
$mapDb->exec('CREATE TABLE place_usfs_enrichment (place_id INTEGER, fee_charged TEXT, fee_description TEXT, camping_fee_candidate TEXT, camping_rate_candidate REAL)');
$mapDb->exec('CREATE TABLE place_facility_facts (place_id INTEGER, fee_description TEXT, source_provider TEXT)');
$mapDb->exec('CREATE TABLE place_operating_seasons (id INTEGER PRIMARY KEY)');
$mapInsert = $mapDb->prepare('INSERT INTO place_rules VALUES (?, ?, ?)');
$paidContact = $contact; $paidContact['profile']['fee_status'] = 'paid';
$mapInsert->execute([1, json_encode($paidContact), 0]);
$mapInsert->execute([2, json_encode($contact), 20]);
$mapInsert->execute([3, json_encode($estimated), 0]);
$mapInsert->execute([4, json_encode(llama_pricing_empty()), null]);
$weekendOnly = llama_pricing_empty();
$weekendOnly['rows'][] = ['unit' => 'night', 'weekend_price' => 30];
$mapInsert->execute([5, json_encode(llama_pricing_validate($weekendOnly)), null]);
$mapInsert->execute([6, json_encode(llama_pricing_validate($vehicleOnly)), null]);
$mapDb->exec("INSERT INTO place_camping_fee_evidence VALUES (1, 2, NULL, 'paid', '2026-11-30'), (2, 4, NULL, 'paid', '2026-11-30')");
$mapResult = llama_camping_fee_enrich_map_places($mapDb, array_map(static fn ($id) => ['id' => $id], range(1, 6)));
$mapStatuses = array_column($mapResult, 'camping_fee_status', 'id');
check($mapStatuses === [1 => 'paid', 2 => 'unknown', 3 => 'paid', 4 => 'paid', 5 => 'paid', 6 => 'unknown'], 'Map classification respects explicit choices, estimates, external evidence, weekend rates and excludes vehicle surcharges');
check($mapResult[0]['pricing_summary'] === 'Contact for pricing', 'Map contact pricing contains no invented amount');
check($mapResult[2]['pricing_summary'] === 'Estimated: $24 to $100 / night', 'Map clearly labels estimates');
echo "PASS: map fee classification integration\n";


// Public schedule is a read-only projection, not a transactional quote.
$matrixDoc = llama_pricing_empty();
$matrixDoc['holidays'][] = ['id'=>'event','name'=>'Holiday weekend','start'=>'2027-07-02','end'=>'2027-07-05'];
$matrixDoc['rows'] = [
    ['name'=>'Single','price'=>0,'weekend_price'=>24,'holiday_prices'=>['event'=>35],
        'seasons'=>[['season_id'=>7,'price'=>30],['season_id'=>8,'price'=>99]]],
    ['name'=>'Public Site rate','match'=>['site_ids'=>[2]],'price'=>42],
    ['name'=>'Restricted Site rate','match'=>['site_ids'=>[3]],'price'=>123],
    ['name'=>'Mixed visibility rate','match'=>['site_ids'=>[2,3]],'price'=>124],
    ['name'=>'Legacy feature','match'=>['feature_ids'=>[2]],'price'=>125],
    ['name'=>'Unreviewed','price'=>126,'needs_review'=>true],
    ['name'=>'Extra vehicle','unit'=>'vehicle_night','price'=>8],
    ['name'=>'Monthly','unit'=>'month','price'=>400],
];
$matrixDoc = llama_pricing_validate($matrixDoc);
$activeSeasons = [['id'=>7,'name'=>'Summer','is_recurring'=>1,'start_mmdd'=>'06-01','end_mmdd'=>'08-31']];
$matrix = llama_pricing_public_matrix($matrixDoc,$activeSeasons,[2=>'Site 2']);
check(array_keys($matrix) === ['base','season:7'], 'Only active named seasons and base schedule are published');
check(count($matrix['base']['rows']) === 4, 'Exclude private/mixed visibility, unresolved selectors and unreviewed rows');
check($matrix['base']['rows'][0]['amounts'] === ['price'=>0.0,'weekend_price'=>24.0,'holiday_price'=>null], 'Preserve zero and unpublished cells distinctly');
check($matrix['base']['rows'][0]['events'][0]['amount'] === 35.0, 'Event override is separately labeled');
check($matrix['base']['rows'][1]['scope'] === 'Site 2', 'Only public Site names appear');
check($matrix['base']['rows'][2]['unit'] === 'vehicle_night', 'Extra vehicle charge retains independent unit');
check(llama_pricing_public_vehicle_fee_label($matrix)==='$8 / extra vehicle / night','Public fee summary reads canonical vehicle rates');
$vehicleDoc=llama_pricing_empty();
$vehicleDoc['rows']=[
    ['name'=>'Extra vehicle','unit'=>'vehicle_night','match'=>['site_ids'=>[2]],'seasons'=>[['season_id'=>7,'price'=>0,'weekend_price'=>10],['season_id'=>8,'price'=>100]]],
    ['name'=>'Private extra vehicle','unit'=>'vehicle_night','match'=>['site_ids'=>[3]],'price'=>999],
];
$vehicleDoc=llama_pricing_validate($vehicleDoc);
check(llama_pricing_public_vehicle_fee_label(llama_pricing_public_matrix($vehicleDoc,$activeSeasons,[2=>'Site 2']))==='$0 to $10 / extra vehicle / night','Range includes zero, excludes inactive seasons and restricted Sites');
check(llama_pricing_public_vehicle_fee_label(llama_pricing_public_matrix($vehicleDoc,$activeSeasons,[]))==='', 'No fee summary for unauthorized Site rates');
check(llama_pricing_public_vehicle_fee_label([])==='', 'Unreported fee is not free');
check($matrix['base']['rows'][3]['unit'] === 'month', 'Monthly prices retain actual stay unit');
check($matrix['season:7']['dates'] === '06-01 to 08-31', 'Season dates are preserved');
check(llama_pricing_public_matrix($estimated,$activeSeasons,[2=>'Site 2']) === [], 'Estimates do not publish dormant exact rows');
check(llama_pricing_public_matrix($contact,$activeSeasons,[2=>'Site 2']) === [], 'Contact does not publish dormant exact rows');
check(llama_pricing_range_label(['min'=>24,'max'=>100]) === '$24 to $100', 'Estimated range');
check(llama_pricing_range_label(['min'=>24,'max'=>null]) === 'From $24', 'Minimum only');
check(llama_pricing_range_label(['min'=>null,'max'=>100]) === 'Up to $100', 'Maximum only');
check(llama_pricing_range_label(['min'=>null,'max'=>null]) === '', 'No invented estimated amount');
echo "PASS: public schedule matrix, privacy, seasonal dates, units and estimated range labels\n";


// Exact extended-stay amounts must not disappear from discovery or be
// compared with nightly amounts without respecting their stay units.
$extended = llama_pricing_empty();
$extended['rows'] = [['unit'=>'week','price'=>175], ['unit'=>'month','price'=>500]];
$extended = llama_pricing_validate($extended);
check(llama_pricing_place_overview($extended) === ['label'=>'From: $175 / week','status'=>'paid'], 'Weekly rate establishes paid without inventing nightly prices');
$extended['rows'][] = ['unit'=>'night','price'=>35];
$extended = llama_pricing_validate($extended);
check(llama_pricing_place_overview($extended) === ['label'=>'From: $35 / night','status'=>'paid'], 'Nightly label has priority, never compare unrelated stay units');
$extended['rows'][0]['price'] = 0.0;
check(llama_pricing_place_overview($extended)['status'] === 'mixed', 'Free and paid lodging options can occur in different stay units');
$scopedWeekly = llama_pricing_empty();
$scopedWeekly['rows'][] = ['unit'=>'week','match'=>['site_ids'=>[2]],'price'=>150];
$scopedWeekly = llama_pricing_validate($scopedWeekly);
check(llama_pricing_place_overview($scopedWeekly)['status'] === 'unknown', 'Scoped weekly rates require an authorized Site');
check(llama_pricing_place_overview($scopedWeekly,[llama_pricing_for_site($scopedWeekly,$site,null,'week')]) === ['label'=>'From: $150 / week','status'=>'paid'], 'Authorized Site weekly price retains its unit');
$weeklyOnly = llama_pricing_empty();
$weeklyOnly['rows'][] = ['unit'=>'week','weekend_price'=>175];
$mapInsert->execute([7,json_encode(llama_pricing_validate($weeklyOnly)),null]);
$weeklyMap = llama_camping_fee_enrich_map_places($mapDb,[['id'=>7]])[0];
check($weeklyMap['camping_fee_status'] === 'paid' && $weeklyMap['pricing_summary'] === 'From: $175 / week', 'Map uses exact extended-stay prices');
check($mapResult[3]['camping_fee_status'] === 'paid' && $mapResult[3]['pricing_summary'] === 'Paid camping · Rates not published', 'Imported evidence is retained without inventing a price');
echo "PASS: all lodging units and shared fee status consistency\n";


// Count only explicitly supplied Site IDs, never hidden inventory or live
// availability. Approved normal methods and positive RIDB facts may carry forward.
require_once dirname(__DIR__, 2) . '/app/place-report/season-public.php';
$availabilityDb = new PDO('sqlite::memory:');
$availabilityDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$availabilityDb->exec('CREATE TABLE place_seasons (id INTEGER, place_id INTEGER, name TEXT, source_url TEXT, is_active INTEGER)');
$availabilityDb->exec("INSERT INTO place_seasons VALUES (2,1,'Peak Season',NULL,1)");
$availabilityDb->exec('CREATE TABLE place_campsite_features (campsite_id INTEGER, feature_key TEXT, source_provider TEXT, is_active INTEGER, feature_value TEXT)');
$availabilityDb->exec('CREATE TABLE place_report_current_answers (place_id INTEGER, target_scope TEXT, target_source TEXT, target_id INTEGER, question_key TEXT, answer_state TEXT, value_json TEXT)');
$putNormal=$availabilityDb->prepare("INSERT INTO place_report_current_answers VALUES (1,'site','campsite_record',?,'site_reservation_method','answered',?)");
foreach ([2=>'first_come',5=>'reservable',7=>'first_come',10=>'reservation_required',11=>'reservation_optional'] as $id=>$method) $putNormal->execute([$id,json_encode($method)]);
$availabilityDb->exec("INSERT INTO place_campsite_features VALUES (8,'ridb_reservable','Recreation.gov / RIDB',1,'Yes'), (9,'ridb_reservable','Recreation.gov / RIDB',1,'No')");
$availabilityDb->exec('CREATE TABLE place_season_site_status (place_id INTEGER, season_id INTEGER, target_source TEXT, target_id INTEGER, operating_status TEXT)');
$availabilityDb->exec('CREATE TABLE place_season_answers (place_id INTEGER, season_id INTEGER, target_scope TEXT, target_source TEXT, target_id INTEGER, question_key TEXT, answer_state TEXT, value_json TEXT)');
$putMethod = $availabilityDb->prepare("INSERT INTO place_season_answers VALUES (1, 2, 'site', 'campsite_record', ?, 'site_reservation_method', ?, ?)");
foreach ([[2,'answered','reservable'],[3,'answered','first_come'],[4,'answered','first_come'],[5,'unknown',null],[12,'answered','reservation_required'],[13,'answered','reservation_optional'],[99,'answered','reservable']] as [$id,$answerState,$value]) {
    $putMethod->execute([$id,$answerState,json_encode($value)]);
}
$availabilityDb->exec("INSERT INTO place_season_site_status VALUES (1,2,'campsite_record',4,'closed')");
$availabilityDb->exec("INSERT INTO place_season_site_status VALUES (1,3,'campsite_record',2,'closed')");
$snapshot = llama_season_site_reservation_snapshot($availabilityDb,1,2,[2,3,4,5,6]);
check(array_column($snapshot,'status') === ['reservable','fcfs','unavailable','unknown','unknown'], 'Read reservation methods, seasonal closure and unknown without guessing');
check(!isset($snapshot[99]), 'Omit any Site not supplied by authorized caller');
$inherited=llama_season_site_reservation_snapshot($availabilityDb,1,2,[7,8,9]);
check(array_column($inherited,'status')===['fcfs','reservable','unknown'],'Inherit approved normal method and positive RIDB flag without guessing from negative flag');
check($inherited[7]['answer']===null && $inherited[7]['normal_method']==='first_come','Inherited booking facts do not invent seasonal answer rows');
check($snapshot[2]['normal_method']==='first_come' && $snapshot[2]['status']==='reservable','Seasonal Site override wins over normal method');
check($snapshot[5]['normal_method']==='reservable' && $snapshot[5]['status']==='unknown','Explicit unknown blocks fallback');
$explicit=llama_season_site_reservation_snapshot($availabilityDb,1,2,[10,11,12,13]);
check(array_column($explicit,'status')===['reservation_required','reservation_optional','reservation_required','reservation_optional'],'Normal and seasonal explicit reservation requirements survive projection');
check($snapshot[4]['answer']['value'] === 'first_come', 'Operating closure wins for display without changing the stored method');
check(llama_season_site_reservation_snapshot($availabilityDb,1,2,[]) === [], 'No authorized Sites produces no counts');
echo "PASS: seasonal reservation-method snapshot, restricted ID exclusion and unknown state\n";


require_once dirname(__DIR__, 2) . '/app/admin-campsite-pricing.php';
check(admin_cpr_bulk_rate_patch(['weekday'=>'','weekend'=>'0','holiday'=>null,'vehicle'=>'5.25'])
    === ['weekend'=>0.0,'vehicle'=>5.25], 'Bulk patch distinguishes blanks and explicit zero');
bad(fn() => admin_cpr_bulk_rate_patch(['weekday'=>'-1']), 'Bulk negative rates rejected');
bad(fn() => admin_cpr_bulk_rate_patch(['unexpected'=>15]), 'Unknown bulk price keys rejected');
check(admin_cpr_bulk_nightly_rates(['weekday'=>15.0,'weekend'=>20.0,'holiday'=>25.0],['weekend'=>23.0])
    === ['weekday'=>15.0,'weekend'=>23.0,'holiday'=>25.0], 'Only edited field changes');
check(admin_cpr_bulk_nightly_rates(['weekday'=>18.0,'weekend'=>null,'holiday'=>null],['weekday'=>23.0])
    === ['weekday'=>23.0,'weekend'=>18.0,'holiday'=>18.0], 'Preserve original weekday fallback for untouched rates');
check(admin_cpr_bulk_nightly_rates([],['weekday'=>23.0])
    === ['weekday'=>23.0,'weekend'=>null,'holiday'=>null], 'New nightly rate retains unknown optional day overrides');
$bulkDoc = llama_pricing_validate(['version'=>2,'holidays'=>[],'rows'=>[
    ['id'=>'general','name'=>'General','price'=>15,'weekend_price'=>18,'holiday_price'=>20],
    ['id'=>'other-site','name'=>'Other Site','match'=>['site_ids'=>[5]],'seasons'=>[['season_id'=>7,'price'=>30]]],
]]);
$untouched = $bulkDoc['rows'];
$siteTwo = ['id'=>2,'site_name'=>'Site 02'];
$siteThree = ['id'=>3,'site_name'=>'Site 03'];
$bulkDoc = admin_cpr_merge_rates($bulkDoc,2,$siteTwo,[['season_id'=>7,'rates'=>admin_cpr_bulk_nightly_rates(
    ['weekday'=>15.0,'weekend'=>18.0,'holiday'=>20.0],['weekday'=>23.0])]]);
$bulkDoc = admin_cpr_merge_rates($bulkDoc,3,$siteThree,[['season_id'=>7,'rates'=>admin_cpr_bulk_nightly_rates(
    ['weekday'=>12.0,'weekend'=>14.0,'holiday'=>16.0],['weekday'=>23.0])]]);
check(array_slice($bulkDoc['rows'],0,2) === $untouched, 'Shared rates and nonselected Site rows remain unchanged');
check($bulkDoc['rows'][2]['seasons'][0]['weekend_price'] === 18.0
    && $bulkDoc['rows'][3]['seasons'][0]['weekend_price'] === 14.0,
    'Selected Sites keep different unedited prices');
$prior = $bulkDoc;
$bulkDoc = admin_cpr_merge_rates($bulkDoc,2,$siteTwo,[['season_id'=>8,'rates'=>['weekday'=>0.0,'weekend'=>null,'holiday'=>null]]]);
check($bulkDoc['rows'][2]['seasons'][0] === $prior['rows'][2]['seasons'][0], 'Other seasons unchanged');
check($bulkDoc['rows'][2]['seasons'][1]['price'] === 0.0, 'Explicit free rate preserved');
check($bulkDoc['rows'][3] === $prior['rows'][3], 'Other selected Site remains unchanged in later single-Site edit');
echo "PASS: selected Site partial bulk rate patch, explicit zero, preserved individual baselines and seasons\n";

// Reproduce the owner's 132-Site save, plus the advertised 500-Site limit.
foreach ([132,275,500] as $siteCount) {
    $large=llama_pricing_empty();
    $otherId=$siteCount+2;
    $large=admin_cpr_merge_rates($large,$otherId,['id'=>$otherId,'site_name'=>'Other Site'],
        [['season_id'=>7,'rates'=>['weekday'=>19.0,'weekend'=>19.0,'holiday'=>19.0]]]);
    for ($id=1;$id<=$siteCount;$id++) {
        $site=['id'=>$id,'site_name'=>'Site '.$id];
        $large=admin_cpr_merge_rates($large,$id,$site,
            [['season_id'=>7,'rates'=>['weekday'=>37.0,'weekend'=>37.0,'holiday'=>37.0]]],true);
        $match=['category'=>'','layout'=>'','hookups'=>'','raw_type'=>'','legacy_category'=>'','legacy_site'=>'','loop'=>'',
            'site_ids'=>[$id],'feature_ids'=>[],'area_ids'=>[],'site_selection'=>true];
        $large=admin_cpr_merge_vehicle($large,'cpr-vehicle-site-'.$id,$match,'Site '.$id,
            [['season_id'=>7,'vehicle'=>8.0]],true);
    }
    $compact=admin_cpr_compact_site_rates($large);
    check(count($compact['rows'])===3 && strlen(json_encode($compact))<10000,'Large identical rate and surcharge schedules compact while retaining an existing unrelated rule');
    check(llama_pricing_validate(json_encode($compact))===$compact,'Compact document survives canonical roundtrip');
    $dateDoc=$compact;$dateDoc['_season_id']=7;
    check(llama_pricing_for_site($dateDoc,['id'=>$otherId],'2027-05-01')['amount']===19.0,'Existing nonselected rate survives large batch');
    foreach ([1,15,$siteCount] as $id) {
        $site=['id'=>$id];
        check(llama_pricing_for_site($dateDoc,$site,'2027-05-01')['amount']===37.0,'Selected Site resolves its seasonal amount');
        check(admin_cpr_vehicle_amounts($compact,$site,[['id'=>7]])['7']===8.0,'Selected Site resolves its extra vehicle fee');
    }
    $edited=admin_cpr_merge_rates($compact,15,['id'=>15,'site_name'=>'Site 15'],
        [['season_id'=>8,'rates'=>['weekday'=>45.0,'weekend'=>45.0,'holiday'=>45.0]]]);
    [$rates,$conflict]=admin_cpr_resolve_season_rates($edited,['id'=>15],'night',[['id'=>7],['id'=>8]]);
    check(!$conflict && $rates['7']['weekday']===37.0 && $rates['8']['weekday']===45.0,'Individual edit retains other season on same Site');
    [$rates,$conflict]=admin_cpr_resolve_season_rates($edited,['id'=>16],'night',[['id'=>7],['id'=>8]]);
    check(!$conflict && $rates['7']['weekday']===37.0 && $rates['8']['weekday']===null,'Individual edit does not change another Site');
    $edited=admin_cpr_merge_rates($edited,15,['id'=>15,'site_name'=>'Site 15'],
        [['season_id'=>7,'rates'=>['weekday'=>45.0,'weekend'=>45.0,'holiday'=>45.0]]]);
    $edited['_season_id']=7;
    check(llama_pricing_for_site($edited,['id'=>15],'2027-05-01')['amount']===45.0
        && llama_pricing_for_site($edited,['id'=>16],'2027-05-01')['amount']===37.0,'Individual rate overrides split cleanly');
    check(llama_pricing_for_site($dateDoc,['id'=>$siteCount+1],'2027-05-01')['state']==='unknown','Nonselected Site receives no new rate');
}
echo "PASS: 132, 275 and 500 selected Sites save compact rates and preserve individual overrides\n";



// A reservable picnic pavilion and a group campsite have different rate units.
$pavilion=['id'=>79,'site_name'=>'Pavilion','raw_site_type'=>'GROUP PICNIC AREA','site_type'=>'group_site'];
$overnight=['id'=>78,'site_name'=>'Group Camp','raw_site_type'=>'GROUP STANDARD ELECTRIC','site_type'=>'group_site'];
check(llama_pricing_site_unit($pavilion)==='day' && llama_pricing_site_unit($overnight)==='night'
    && llama_pricing_site_unit(['place_type'=>'day-use'])==='day'
    && llama_pricing_site_unit(['site_type'=>'picnic_site'])==='day','Use actual day-use classification, not group capacity');
$daily=llama_pricing_validate(['version'=>2,'holidays'=>[],'rows'=>[
    ['id'=>'camping','price'=>38],
]]);
$previous=$daily['rows'][0];
$daily=admin_cpr_merge_rates($daily,79,$pavilion,[['season_id'=>7,'rates'=>['weekday'=>60,'weekend'=>75,'holiday'=>90]]]);
check($daily['rows'][0]===$previous && $daily['rows'][1]['unit']==='day'
    && $daily['rows'][1]['match']['site_ids']===[79],'Daily Site rates preserve the existing overnight schedule');
check(llama_pricing_for_site($daily,$pavilion,null,'day')['label']==='$60 to $90 / day','Published pavilion rate uses day');
check(llama_pricing_for_site($daily,$pavilion)['state']==='unknown'
    && llama_pricing_for_site($daily,$overnight,null,'day')['state']==='unknown'
    && llama_pricing_for_site($daily,$overnight)['label']==='$38 / night','Daily and overnight prices cannot cross Site types');
$dailyOnly=llama_pricing_place_overview($daily,[llama_pricing_for_site($daily,$pavilion,null,'day')]);
check($dailyOnly===['label'=>'From: $60 / day','status'=>'paid'],'Day-use-only public overview reports daily price and paid status');
check(llama_pricing_place_overview($daily,[llama_pricing_for_site($daily,$pavilion,null,'day'),llama_pricing_for_site($daily,$overnight)])['label']==='From: $38 / night','Mixed campground overview retains overnight priority');
echo "PASS: separate day-use Site pricing, overnight isolation and public daily price labels\n";


// Equipment-specific prices are independent of capacity and hookups.
$tent=['id'=>91,'site_type'=>'tent_site','raw_site_type'=>'TENT ONLY NONELECTRIC'];
$rv=['id'=>92,'site_type'=>'rv_site','raw_site_type'=>'RV NONELECTRIC'];
$mixed=['id'=>93,'site_type'=>'mixed_site','raw_site_type'=>'STANDARD NONELECTRIC'];
$equipmentRates=llama_pricing_validate(['version'=>2,'holidays'=>[],'rows'=>[
    ['id'=>admin_cpr_group_key('','none','','tent_site'),'name'=>'Tent only','match'=>['site_type'=>'tent_site','hookups'=>'none'],'seasons'=>[
        ['name'=>'Peak 2026','start'=>'2026-08-15','end'=>'2026-12-31','recurring'=>false,'price'=>24],
        ['name'=>'Peak 2027','start'=>'2027-01-01','end'=>'2027-04-15','recurring'=>false,'price'=>24]]],
    ['id'=>admin_cpr_group_key('','none','','rv_site'),'name'=>'RV','match'=>['site_type'=>'rv_site','hookups'=>'none'],'seasons'=>[
        ['name'=>'Peak 2026','start'=>'2026-08-15','end'=>'2026-12-31','recurring'=>false,'price'=>28],
        ['name'=>'Peak 2027','start'=>'2027-01-01','end'=>'2027-04-15','recurring'=>false,'price'=>28]]],
]]);
foreach (['2026-12-31','2027-01-01','2027-04-15'] as $date) {
    check(llama_pricing_for_site($equipmentRates,$tent,$date)['label']==='$24 / night','Tent only receives its published rate');
    check(llama_pricing_for_site($equipmentRates,$rv,$date)['label']==='$28 / night','RV receives its published rate');
    check(llama_pricing_for_site($equipmentRates,$mixed,$date)['state']==='unknown','Mixed Site does not inherit either restricted rate');
}
check(llama_pricing_for_site($equipmentRates,['raw_site_type'=>'UNKNOWN'],'2027-01-01')['state']==='needs_review','Unknown equipment type must not receive an arbitrary rate');
check(llama_pricing_for_site($equipmentRates,array_replace($rv,['electric_hookup'=>true]),'2027-01-01')['state']==='unknown','Equipment and hookup selectors combine');
check(admin_cpr_group_key('','none','')==='cpr-group--none-any','Old rate group identifiers stay unchanged');
check($equipmentRates['rows'][0]['match']['site_type']==='tent_site' && $equipmentRates['rows'][1]['match']['site_type']==='rv_site','Validated rows retain independent Site type selectors');
echo "PASS: Tent-only, RV and mixed Site pricing, cross-year seasons and legacy group identity\n";


$horseSite = ['id'=>94,'site_type'=>'equestrian_site','raw_site_type'=>'EQUESTRIAN NONELECTRIC'];
$horseRates = llama_pricing_validate(['version'=>2,'holidays'=>[],'rows'=>[
    ['id'=>'horse','name'=>'Equestrian','match'=>['site_type'=>'equestrian_site'],'unit'=>'night','price'=>32]
]]);
check(llama_pricing_for_site($horseRates,$horseSite)['label']==='$32 / night','Equestrian-specific rate supported');
check(llama_pricing_for_site($horseRates,$tent)['state']==='unknown','Equestrian rate does not apply to ordinary tent Site');

$baseDoc=llama_pricing_validate(['version'=>2,'holidays'=>[],'rows'=>[
    ['id'=>'general-base','name'=>'General','price'=>32,'seasons'=>[['season_id'=>7,'price'=>40]]],
]]);
$baseSite=['id'=>95,'site_name'=>'Standard 95','site_type'=>'mixed_site'];
[$baseRates,$conflict,$overrides]=admin_cpr_resolve_season_rates($baseDoc,llama_pricing_site_context($baseSite),'night',[['id'=>0],['id'=>7],['id'=>8]]);
check(!$conflict && $baseRates[0]['weekday']===32.0 && $baseRates[7]['weekday']===40.0 && isset($overrides[7]) && !isset($overrides[8]),'Base rates distinct from explicit seasonal overrides');
$baseEdits=[['season_id'=>0,'rates'=>['weekday'=>45,'weekend'=>null,'holiday'=>null]]];
foreach ($overrides as $sid=>$period) $baseEdits[]=['season_id'=>(int)$sid,'rates'=>['weekday'=>$period['price'],'weekend'=>$period['weekend_price'],'holiday'=>$period['holiday_price']]];
$baseDoc=admin_cpr_merge_rates($baseDoc,95,$baseSite,$baseEdits);
check($baseDoc['rows'][1]['price']===45.0 && count($baseDoc['rows'][1]['seasons'])===1 && $baseDoc['rows'][1]['seasons'][0]['season_id']===7,'Base price stored without a synthetic season');
check(llama_pricing_for_site($baseDoc,$baseSite,'2027-05-01')['amount']===45.0,'Base price resolves without an operating season');
check(llama_pricing_for_site(array_replace($baseDoc,['_season_id'=>7]),$baseSite,'2027-06-01')['amount']===40.0,'Existing explicit season price remains in effect');
check(llama_pricing_for_site(array_replace($baseDoc,['_season_id'=>8]),$baseSite,'2027-09-01')['amount']===45.0,'Other season inherits base price');
$baseVehicleMatch=['category'=>'','layout'=>'','hookups'=>'','raw_type'=>'','legacy_category'=>'','legacy_site'=>'','loop'=>'','site_ids'=>[95],'feature_ids'=>[],'area_ids'=>[],'site_selection'=>true];
$baseDoc=admin_cpr_merge_vehicle($baseDoc,'cpr-vehicle-site-95',$baseVehicleMatch,'Standard 95',[['season_id'=>0,'vehicle'=>8],['season_id'=>7,'vehicle'=>10]]);
check(llama_pricing_for_site($baseDoc,$baseSite,'2027-05-01','vehicle_night')['amount']===8.0,'Undated extra vehicle fee');
check(llama_pricing_for_site(array_replace($baseDoc,['_season_id'=>7]),$baseSite,'2027-06-01','vehicle_night')['amount']===10.0,'Seasonal extra vehicle override');
echo "PASS: undated base Site rates and vehicle fees with seasonal inheritance.\n";

$undatedDay=llama_pricing_validate(['version'=>2,'holidays'=>[],'rows'=>[
    ['id'=>'camping-base','price'=>32],
]]);
$undatedDay=admin_cpr_merge_rates($undatedDay,79,$pavilion,[['season_id'=>0,'rates'=>['weekday'=>150,'weekend'=>null,'holiday'=>null]]]);
check($undatedDay['rows'][1]['unit']==='day' && $undatedDay['rows'][1]['seasons']===[],'Pavilion base price has a daily unit and no artificial season');
check(llama_pricing_for_site($undatedDay,$pavilion,null,'day')['label']==='$150 / day','Undated pavilion rate resolves to $150 per day');
check(llama_pricing_for_site($undatedDay,$overnight)['label']==='$32 / night','Pavilion base price cannot alter campground nightly rates');
echo "PASS: undated day-use Site pricing and overnight isolation.\n";
