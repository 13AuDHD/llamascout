<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/research-scout-direct-save.php';
$assert = static function(bool $ok,string $msg): void {
    if (!$ok) throw new RuntimeException($msg);
};
$sample = static fn(string $scope,string $key,string $label,string $answer): array =>
    ['scope'=>$scope,'key'=>$key,'label'=>$label,'value'=>$answer,'answer_label'=>$answer,
     'evidence'=>'Official source excerpt','source_label'=>'RIDB record','source_url'=>'','external'=>false];
$result = ['proposals'=>[
    $sample('place','address','Official address','26701 East Hwy 40'),
    $sample('place','showers','Showers','Yes'),
    $sample('all_sites','fire_ring','Fire ring','Yes'),
    $sample('all_sites','picnic_table','Picnic table','Yes'),
    $sample('site','site_length','Usable length','35') + ['site_id'=>41,'site_label'=>'Site 12','ridb_site_id'=>'11','ridb_facility_id'=>'22'],
]];
$proposals = llama_research_review_proposals($result);
$hashes = array_keys($proposals);
$states = [$hashes[1]=>['applied_at'=>'2026-12-04'], $hashes[3]=>['decision'=>'rejected']];
$assert(llama_research_direct_selection($proposals,$states,[],true,'place')===[$hashes[0]],'Place group includes only remaining Place answers.');
$assert(llama_research_direct_selection($proposals,$states,[],true,'all_sites')===[$hashes[2]],'All Sites group excludes rejected and individual answers.');
$assert(llama_research_direct_selection($proposals,$states,[],true,'site')===[$hashes[4]],'Individual group cannot include universal facts.');
$assert(llama_research_direct_selection($proposals,$states,[],true)===[$hashes[0],$hashes[2],$hashes[4]],'Save all excludes saved and rejected.');
$assert(llama_research_direct_selection($proposals,$states,[$hashes[2]],false)===[$hashes[2]],'Selection is exact.');
try { llama_research_direct_selection($proposals,$states,[],true,'resource'); throw new RuntimeException('Invalid scope accepted.'); }
catch (InvalidArgumentException $e) {}
if (!function_exists('moderation_e')) {
    function moderation_e(string $s): string { return htmlspecialchars($s,ENT_QUOTES,'UTF-8'); }
}
if (!function_exists('moderation_csrf_token')) {
    function moderation_csrf_token(): string { return 'fixture-token'; }
}
$placeId=23;
$researchResult=$result;
$researchRun=['run_id'=>str_repeat('a',32),'created_at'=>'2026-12-04','site_count'=>79];
$researchProposals=$proposals;
$researchStates=$states;
$researchReviewReady=true;
$researchReviewError='';
$researchReturnToPlace=true;
ob_start();
require dirname(__DIR__,2).'/admin/partials/research-answer-results.php';
$html=ob_get_clean();
$assert(str_contains($html,'5 answers found') && str_contains($html,'3 available to save'), 'Counts distinguish all findings and remaining.');
$assert(str_contains($html,'79 Sites at research time'), 'Universal target size is visible.');
$assert(str_contains($html,'value="save_place"') && str_contains($html,'value="save_all_sites"') && str_contains($html,'value="save_individual_sites"'), 'Scoped save actions visible.');
$assert(substr_count($html,'data-research-choice')===3,'Only available answers selectable in main results.');
$assert(str_contains($html,'value="save_all">Save all 3 answers'), 'Save all count is truthful.');
$assert(str_contains($html,'name="return_to" value="place"'), 'Direct save returns to results.');
$assert(!preg_match('/<details[^>]*\\sopen(?:\\s|>)/',$html),'Evidence and history closed by default.');
if (isset($argv[1])) {
    $css = file_get_contents(dirname(__DIR__,2).'/css/admin/pages/research-results.css');
    $js = file_get_contents(dirname(__DIR__,2).'/js/admin/research-results.js');
    $html = preg_replace('/<script defer[^>]*><\\/script>/','',$html);
    file_put_contents($argv[1],'<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"><style>:root{--background:#141714;--surface:#202320;--text:#f3f4f3;--text-muted:#b8bcb8;--border:#494d49;--place-accent:#70a77b}body{font:16px system-ui;background:var(--background);color:var(--text);margin:16px}a{color:var(--text)}.admin-button{display:inline-flex;align-items:center;padding:8px 12px;background:#355d3b;color:white;border:1px solid #657967;border-radius:8px;box-sizing:border-box;font:inherit;cursor:pointer}.admin-button.is-muted{background:var(--surface)}'.$css.'</style></head><body><main class="research-workspace">'.$html.'</main><script>'.$js.'</script></body></html>');
}
// Render the actual compact rate review both before and after the operating
// season is saved. The fixture includes supplied descriptions plus provider
// rows, duplicate evidence, and an unreported water hookup.
require_once dirname(__DIR__,2).'/app/research-scout-rates-ai.php';
$baseRate=['kind'=>'rate','target'=>'Standard Electric','capacity'=>'unspecified','capacity_source'=>'unresolved',
    'capacity_reason'=>'No explicit capacity','season_name'=>'Peak Season','date_kind'=>'dated','start'=>'2027-05-01','end'=>'2027-09-14',
    'unit'=>'night','weekday_total'=>'23.00','weekend_total'=>null,'holiday_total'=>null,'weekend'=>'','weekend_mode'=>'unspecified',
    'holiday'=>'','holiday_mode'=>'unspecified','effective_from'=>'','effective_through'=>'','source_label'=>'Provider table',
    'evidence'=>'Standard Electric $23','notes'=>'','maximum_nights'=>null,'maximum_reservations'=>null,'weekdays'=>[],
    'holiday_events'=>[],'holiday_block'=>'unspecified'];
$secondRate=array_replace($baseRate,['weekday_total'=>'25.00','evidence'=>'Standard Electric $25']);
$rateDraft=[$baseRate,$secondRate,array_replace($baseRate,['target'=>'Single, electric','capacity'=>'single','capacity_source'=>'published',
    'date_kind'=>'unspecified','start'=>'','end'=>'','season_name'=>'','source_label'=>'Explanation','evidence'=>'Single, electric $23']),
    array_replace($secondRate,['target'=>'Single, electric + water','capacity'=>'single','capacity_source'=>'published',
    'date_kind'=>'unspecified','start'=>'','end'=>'','season_name'=>'','source_label'=>'Explanation','evidence'=>'Single, electric + water $25'])];
$rateSites=[
    ['id'=>1,'site_code'=>'01','raw_site_type'=>'STANDARD ELECTRIC','pricing_category'=>'single','electric_hookup'=>true,'water_hookup'=>false,'electric_service'=>'30a'],
    ['id'=>2,'site_code'=>'02','raw_site_type'=>'STANDARD ELECTRIC','pricing_category'=>'single','electric_hookup'=>true,'water_hookup'=>true,'electric_service'=>'30a'],
    ['id'=>3,'site_code'=>'03','raw_site_type'=>'STANDARD ELECTRIC','pricing_category'=>'single','electric_hookup'=>true,'water_hookup'=>null,'electric_service'=>'30a'],
];
$rateDoc=llama_pricing_empty();
$rateSeason=[['id'=>27,'name'=>'Peak Season','is_active'=>1,'is_recurring'=>0,'starts_on'=>'2027-05-01','ends_on'=>'2027-09-14']];
$renderRates=static function(array $seasons) use ($rateDraft,$rateSites,$rateDoc,$placeId):array {
    $saved=['result'=>['rate_screenshot_draft'=>$rateDraft,'estimated_microusd'=>5446]];
    $matchPlan=llama_research_screenshot_match_plan($rateDraft,$rateSites,$seasons,$rateDoc);
    $matchPlan['version']=str_repeat('a',64);
    $setupPlan=llama_research_screenshot_setup_plan($rateDraft,$seasons,$rateDoc);
    $setupPlan['version']=str_repeat('b',64);
    $matchError='';$rateReviewAction='/research-place.php?id='.$placeId.'&run='.str_repeat('a',32);
    $label=static fn(string $v):string=>ucfirst(str_replace('_',' ',$v));
    ob_start();require dirname(__DIR__,2).'/admin/partials/research-rate-draft-results.php';
    return [ob_get_clean(),$matchPlan];
};
[$beforeRates,$beforePlan]=$renderRates([]);
$assert(str_contains($beforeRates,'Save season first.')&&str_contains($beforeRates,'Refresh matches · Free'),'Explicit season prerequisite and no-cost refresh.');
$assert(substr_count($beforeRates,'data-research-rate-row')===2,'Two prices appear once each, not four separate evidence cards.');
$assert(!str_contains($beforeRates,'name="choices[0][weekday]"')&&str_contains($beforeRates,'name="confirm_setup"'),'Unsaved season prevents rates from being posted.');
[$rateHtml,$ratePlan]=$renderRates($rateSeason);
$assert(!str_contains($rateHtml,'Save season first.')&&str_contains($rateHtml,'Save selected rates'),'Saved season enables selected rates.');
$assert(substr_count($rateHtml,'data-research-rate-row')===2&&substr_count($rateHtml,'data-research-rate-selected')===2,'One editable row per reconciled rate.');
$assert(str_contains($rateHtml,'name="choices[0][groups][]"')&&str_contains($rateHtml,'name="choices[0][matched]"')&&str_contains($rateHtml,'name="choices[0][include][]"'),'Bulk and individual assignment controls remain in the same rate form.');
$assert(str_contains($rateHtml,'is-electric is-available')&&str_contains($rateHtml,'is-water is-unavailable')&&str_contains($rateHtml,'is-water is-available')&&str_contains($rateHtml,'is-water is-unknown'),'Hookup icons distinguish known yes, known no and unknown.');
$assert(str_contains($rateHtml,'placeholder="N/A"')&&!str_contains($rateHtml,'$Not reported'),'Blank totals compact and not misrepresented as zero.');
$assert(substr_count($rateHtml,'Source evidence')===2&&str_contains($rateHtml,'Single, electric + water $25'),'Supplemental evidence retained in closed disclosures.');
$assert($ratePlan['rows'][0]['summary']['water']===false&&$ratePlan['rows'][1]['summary']['water']===true&&$ratePlan['unmatched']===[3],'Hookup summaries use rate conditions and unknown Sites remain reviewable.');
if (isset($argv[1])) {
    $fixture=file_get_contents($argv[1]);
    file_put_contents($argv[1],str_replace('</main>',$rateHtml.'</main>',$fixture));
}
echo "PASS: compact season and price tables, saved-run refresh, hookup states, and protected rate review forms.\n";

require_once dirname(__DIR__,2).'/app/research-scout-visitor.php';
require_once dirname(__DIR__,2).'/app/research-scout-broad.php';
require_once dirname(__DIR__,2).'/app/research-scout-batch.php';

require_once dirname(__DIR__,2).'/app/research-scout-free.php';
require_once dirname(__DIR__,2).'/app/ridb-canonical.php';

// The imported description is already visible on the Place. Deduplication
// must retain its official provenance for a free scan of the same passage.
$bluffHtml='<p>The campground offers 77 sites with electric and water hookups. Amenities include flush toilets, showers, drinking water, a dump station and fish cleaning station. A group picnic shelter is available on a first come, first served basis.</p><h2>Natural Features</h2><p>Walter F. George Lake is nearby.</p>';
$structuredAmenities=llama_ridb_canonical_shared_values(
    ['ATTRIBUTES'=>[
        ['AttributeName'=>'Accessible Restrooms','AttributeValue'=>'Accessible Restrooms'],
        ['AttributeName'=>'Showers','AttributeValue'=>'Yes'],
        ['AttributeName'=>'Drinking Water (Peak Season)','AttributeValue'=>'Drinking Water (Peak Season)'],
    ],'FacilityDescription'=>$bluffHtml],
    ['site:10'=>['CampsiteType'=>'STANDARD ELECTRIC','ATTRIBUTES'=>[
        ['AttributeName'=>'DUMP STATIONS','AttributeValue'=>'Dump Station'],
        ['AttributeName'=>'PICNIC SHELTERS','AttributeValue'=>'Picnic Shelters'],
        ['AttributeName'=>'POTABLE WATER','AttributeValue'=>'Potable Water'],
        ['AttributeName'=>'Playground','AttributeValue'=>'No'],
        ['AttributeName'=>'Water Hookup','AttributeValue'=>'Yes'],
    ]],'site:11'=>['CampsiteType'=>'CABIN ELECTRIC','ATTRIBUTES'=>[
        ['AttributeName'=>'Laundry','AttributeValue'=>'Yes'],
    ]]],
    [['ridb_campsite_id'=>'10','attribute_name'=>'TRASH COLLECTION','attribute_value'=>'Trash Collection']]
);
$assert($structuredAmenities['accessible_restrooms']===1 && $structuredAmenities['toilet_type']==='flush'
    && $structuredAmenities['showers']===1 && $structuredAmenities['potable_water']===2
    && $structuredAmenities['dump_station']===1 && $structuredAmenities['picnic_shelter']===1
    && $structuredAmenities['trash']===1 && !isset($structuredAmenities['playground'],$structuredAmenities['laundry'],$structuredAmenities['water_hookup']),
    'Facility and repeated campground attributes fill shared fields automatically; preserve qualifiers, exclude private lodging, negative Site entries and individual hookups.');
$assert(llama_ridb_canonical_shared_missing(['showers'=>1,'dump_station'=>1,'accessible_restrooms'=>1],
    ['showers'=>0],['amenity_accessible_restrooms'=>['state'=>'answered','value'=>0]])===['dump_station'=>1],
    'Repeat imports preserve both legacy and current canonical explicit No answers and fill only unanswered values.');
$assert(llama_ridb_canonical_shared_missing(['toilets'=>1,'toilet_type'=>'flush','accessible_restrooms'=>1],
    ['toilets'=>0,'toilet_type'=>'no'],[])===[],
    'An existing No toilets answer also protects the shared accessibility dependency.');
$expectedAmenities=['amenity_toilets'=>'flush','amenity_showers'=>'1','amenity_potable_water'=>'1',
    'amenity_dump_station'=>'1','amenity_picnic_shelter'=>'1'];
$assert(llama_ridb_place_amenity_columns($bluffHtml)===['toilets'=>1,'toilet_type'=>'flush','showers'=>1,
    'potable_water'=>1,'dump_station'=>1,'picnic_shelter'=>1],
    'New RIDB Place imports persist explicit shared amenities from their official description.');
$linkedSources=llama_research_pilot_linked_sources(['description'=>$bluffHtml],
    ['source_provider'=>'Recreation.gov / RIDB','source_external_id'=>'12345'],
    ['12345'=>['cached'=>['FacilityDescription'=>$bluffHtml]]]);
$assert(count($linkedSources['sources'])===1
    && str_starts_with($linkedSources['sources'][0]['label'],'Cached RIDB ')
    && str_contains($linkedSources['sources'][0]['label'],'Existing Place description'),
    'An identical Place description and official source retain both labels, with official provenance first.');
$amenityBase=['name'=>'Bluff Creek','type'=>'developed-campground','_answer_state'=>[]];
$amenityFields=llama_research_pilot_fields($amenityBase,[],true);
$amenityCtx=['ridb_ids'=>['12345'],'cached_sources'=>$linkedSources['sources'],
    'place_fields'=>$amenityFields,'site_fields'=>[],'targets'=>[]];
$freeAmenities=llama_research_free_result($amenityCtx);
$assert(array_column($freeAmenities['proposals'],'value','key')===$expectedAmenities,
    'The free Research Scout extracts and validates all five documented Place amenities, not inferred Site hookups.');
$assert(array_column(llama_research_broad_cached_rows($amenityCtx),'value','key')===$expectedAmenities,
    'The deterministic cached-facility enrichment uses the same parser.');
$assert($freeAmenities['estimated_microusd']===0,'The extraction does not spend AI credits.');
$amenityPlan=llama_research_apply_place_plan($amenityBase,
    ['amenity_showers'=>['recorded'=>true,'state'=>'answered','value'=>0]],
    ['showers'=>$freeAmenities['proposals'][1]], ['showers'=>['decision'=>'approved']]);
$assert($amenityPlan['rows']['showers']['status']==='already_recorded' && !$amenityPlan['input'],
    'An explicitly recorded No is not overwritten by a sourced Yes.');
$assert(llama_ridb_place_amenity_columns('<p>Nearby attractions include showers, playgrounds and a picnic pavilion.</p><p>Each campsite has water hookups and a picnic table.</p><p>Fish cleaning station available. No drinking water is available. Showers may be available.</p>')===[],
    'Do not equate individual hookups with potable water, fish cleaning with dishwashing, or nearby/conditional amenities with shared facilities.');
$assert(llama_ridb_place_amenity_columns('<p>Amenities include showers and drinking water.</p><p>Showers are closed. Drinking water is seasonal.</p>')===[],
    'Explicit contradictory or seasonal text prevents unconditional positives.');
$assert(llama_ridb_place_amenity_columns('<p>Amenities include vault toilets and flush toilets.</p>')===[],
    'Conflicting toilet types are not silently chosen.');
$assert(llama_ridb_place_amenity_columns('<p>Flush toilets, hot showers and potable water are provided at the campground.</p><p>Amenities include trash bins, a covered picnic pavilion, Wi-Fi, a playground and laundry facilities.</p>')===
    ['toilets'=>1,'toilet_type'=>'flush','showers'=>1,'potable_water'=>1,'trash'=>1,'picnic_shelter'=>1,'wifi'=>1,'playground'=>1,'laundry'=>1],
    'Supported synonyms and explicit availability sentences map to canonical columns.');

$url='https://www.recreation.gov/camping/campgrounds/233250';
$assert(llama_research_visitor_source_url($url),'Old visitor history stays readable.');
$blog='https://camping-guide.org/colorado/fixture-campground';
$assert(llama_research_broad_source_url($blog) && !llama_research_broad_source_url('https://www.recreation.gov/api/reviews')
    && !llama_research_broad_source_url('https://127.0.0.1/reviews') && !llama_research_broad_source_url($url.'?token=secret')
    && !llama_research_broad_source_url('https://www.campendium.com/campground'),
    'General public web research accepts broader sources but excludes private URLs and known restricted platforms.');
$siteFields=llama_research_individual_site_fields(true);
$assert(isset($siteFields['environment_notes']) && !isset($siteFields['environment_shade']),
    'Qualitative environmental notes are allowed; invented scores remain excluded.');
$official=['phone'=>'(360) 854-7200','address'=>'810 State Route 20','reservation_url'=>'https://www.recreation.gov/camping/campgrounds/234060',
    'links'=>[['title'=>'Official website','url'=>'https://www.nps.gov/noca/']]];
$base=['name'=>'Fixture','type'=>'developed-campground','_answer_state'=>[]];
$known=llama_research_official_known_fields($official);
$assert(isset($known['contact_phone'],$known['contact_mailing_address'],$known['contact_reservations_url'],$known['contact_website_url']),
    'Imported contact baselines are recognized without a canonical Scout answer.');
$before=llama_research_pilot_fields($base,[],true);
$after=llama_research_pilot_fields($base,[],true,$official);
$assert(isset($before['contact_phone']) && !isset($after['contact_phone'],$after['contact_mailing_address'],$after['contact_reservations_url'],$after['contact_website_url']),
    'Research must not spend a request on already visible imported contact information.');
$old=['scope'=>'place','key'=>'contact_phone','label'=>'Phone Number','value'=>'(360) 854-7200','answer_label'=>'(360) 854-7200','broad_research'=>true];
$oldPlan=llama_research_apply_place_plan($base,[],['old'=>$old],['old'=>['decision'=>'approved']],$official);
$assert($oldPlan['rows']['old']['status']==='already_recorded' && !$oldPlan['input'],
    'Previously saved duplicate contact proposals cannot overwrite or promote imported defaults.');
$assert(!llama_research_broad_map_url('https://www.recreation.gov/camping/campgrounds/234060')
    && llama_research_broad_map_url('https://www.nps.gov/noca/campground-map.pdf'),
    'Generic reservation listing is not a facility map.');
$siteQuestion=$siteFields['amenity_picnic_table'];
$model=['label'=>'Site 3','values'=>[],'ridb_site_id'=>'','place_type'=>'developed-campground','overrides'=>[],'baseline'=>[],'imported'=>[]];
$identity=llama_research_broad_site_identity(17,$model);
$ctx=['name'=>'Fixture campground','locality'=>'Colorado','place_fields'=>[],
    'site_fields'=>['amenity_picnic_table'=>$siteQuestion,'environment_notes'=>$siteFields['environment_notes']],
    'targets'=>[17=>['site_id'=>17,'site_label'=>'Site 3','reference'=>'Site 3','site_identity'=>$identity,'missing'=>['amenity_picnic_table','environment_notes']],
        18=>['site_id'=>18,'site_label'=>'Site 4','reference'=>'Site 4','site_identity'=>str_repeat('b',64),'missing'=>['amenity_picnic_table']]]];
$payload=llama_research_broad_payload($ctx);
$assert($payload['tools']===[['type'=>'web_search']] && $payload['max_tool_calls']===3
    && str_contains($payload['instructions'],'Start with cached official excerpts')
    && str_contains($payload['instructions'],'target the remaining Place questions')
    && str_contains($payload['instructions'],'no artificial quota for Site findings'),
    'One broad request targets the missing fields, using cached evidence and Place facts before remaining Site research, without a government-domain allowlist.');
$large=$ctx;
$large['site_fields']=llama_research_individual_site_fields(true);
$keys=array_keys($large['site_fields']);
$large['targets']=[];
for ($i=1;$i<=108;$i++) {
    $missing=array_values(array_filter($keys,static fn(string $key,int $j):bool=>($j+$i)%17!==0 && ($j*$i)%23!==1,ARRAY_FILTER_USE_BOTH));
    $large['targets'][$i]=['site_id'=>$i,'reference'=>'Site '.$i,'missing'=>$missing];
}
$largePayload=llama_research_broad_payload($large);
$largeInput=json_decode($largePayload['input'],true,512,JSON_THROW_ON_ERROR);
$assert(count($largeInput['targets'])===108 && strlen(json_encode($largePayload,JSON_THROW_ON_ERROR))<400000,
    '108 heterogeneous Site inventories fit in one bounded request.');
foreach ($largeInput['targets'] as $t) {
    $decodedKeys=array_map(static fn(int $index):string=>$largeInput['site_questions'][$index-1]['key'],$largeInput['missing_sets'][$t['missing_set']]);
    $expected=$large['targets'][$t['id']]['missing'];
    sort($decodedKeys);sort($expected);
    $assert($decodedKeys===$expected,'Compact Site question inventory preserves exact missing keys.');
}
$assert($largePayload['max_output_tokens']===16384 && $largePayload['reasoning']['effort']==='low'
    && str_contains($largePayload['instructions'],'up to 80 total'),'Broad pass requests more supported answers within its existing output ceiling.');
$assert(llama_research_pilot_web_cost(4200000,16384,3,true)<=llama_research_pilot_reservation(true),
    'Expanded broad output ceiling remains inside existing conservative hold.');
$assert(str_contains((new LlamaResearchRequestException('provider HTTP 400',true,false))->getMessage(),'provider HTTP 400'),
    'Safe failure stage exposed without provider response contents.');
$fixture=['target_id'=>17,'reference'=>'Site 3','key'=>'amenity_picnic_table','value'=>'1','evidence'=>'Picnic table reported at Site 3.','source_url'=>$blog];
$shade=array_replace($fixture,['key'=>'environment_notes','value'=>'Camping guide reports substantial afternoon shade.','evidence'=>'Substantial afternoon shade reported for Site 3.']);
$findings=llama_research_broad_validate($ctx,['proposals'=>[$fixture,$shade]],[$blog]);
$assert(count($findings['proposals'])===2 && $findings['proposals'][0]['site_id']===17
    && count(llama_research_review_proposals($findings))===2 && !llama_research_auto_eligible($findings['proposals'][0],[]),
    'Useful Site facts and shade notes from a non-government source are reviewable; no automatic application.');
$proposals=llama_research_review_proposals($findings);
$states=array_fill_keys(array_keys($proposals),['decision'=>'approved']);
$plan=llama_research_apply_site_plan([17=>$model],$proposals,$states);
$assert($plan['write_count']===2,'Reviewed broad proposals can fill a local Site without RIDB identity.');
$model['label']='Site 5';
$assert(llama_research_apply_site_plan([17=>$model],$proposals,$states)['write_count']===0,'Renamed Site identity rejects stale findings.');
$bad=array_replace($fixture,['reference'=>'Site 4']);
$assert(!llama_research_broad_validate($ctx,['proposals'=>[$bad]],[$blog])['proposals'],'Wrong Site reference rejected.');
$conflict=array_replace($fixture,['value'=>'0']);
$assert(!llama_research_broad_validate($ctx,['proposals'=>[$fixture,$conflict]],[$blog])['proposals'],'Conflicting values rejected.');
$assert(!llama_research_broad_validate($ctx,['proposals'=>[$fixture]],[])['proposals'],'Invented/unreturned source rejected.');
echo "PASS: Research results render grouped available answers, exact scoped selections, saved/rejected separation, and collapsed evidence; broad public web source, target, notes and review protections.\n";


require_once dirname(__DIR__,2).'/app/research-scout-site-ai.php';
$records = [
    '101'=>['raw'=>['CampsiteAccessible'=>false,'CampsiteNotes'=>'First source note.'],'attrs'=>[
        ['attribute_name'=>'Max Num of People','attribute_value'=>'4']], 'label'=>'RIDB 101','facility'=>'55'],
    '102'=>['raw'=>['CampsiteAccessible'=>true,'CampsiteNotes'=>'Second source note.'],'attrs'=>[
        ['attribute_name'=>'Max Num of People','attribute_value'=>'6'],
        ['attribute_name'=>'Max Vehicle Length','attribute_value'=>'45']], 'label'=>'RIDB 102','facility'=>'55']
];
$group = llama_ridb_site_answer_extract($records);
$assert($group['facts']['max_combined_length_feet']['value']==='45' && $group['facts']['max_combined_length_feet']['source_label']==='RIDB 102',
    'Complementary alias fact and actual provenance retained.');
$assert(isset($group['blocked']['max_people'],$group['blocked']['site_accessible']) && !isset($group['facts']['max_people']),
    'Cross-source disagreements withheld.');
$identity = ['ridb_site_id'=>'101','ridb_site_ids'=>['101','102'],'ridb_facility_id'=>'55'];
$fields = array_fill_keys(['max_people','site_accessible','max_combined_length_feet','environment_notes'],[]);
$evidence = llama_research_site_ai_group_evidence($records,$fields,$identity);
$assert(!array_intersect_key($evidence['fields'],array_fill_keys(['max_people','site_accessible','max_combined_length_feet'],true))
    && count($evidence['sources'])===2,'One AI context uses both sources and excludes known or disputed structured facts.');
$assert(llama_research_site_web_url('https://www.recreation.gov/camping/campsites/102',$identity)
    && !llama_research_site_web_url('https://www.recreation.gov/camping/campsites/103',$identity),'Only confirmed exact Site pages accepted.');
echo "PASS: linked RIDB Site research evidence and conflict protection.\n";

require_once dirname(__DIR__,2).'/app/research-scout-append.php';
$rate=['kind'=>'rate','target'=>'Standard Electric','capacity'=>'unspecified','date_kind'=>'dated',
    'start'=>'2027-05-01','end'=>'2027-09-14','unit'=>'night','weekday_total'=>'23.00','source_index'=>0,'evidence'=>'$23'];
$weekend=['kind'=>'weekend_block','target'=>'All Sites','weekdays'=>[5,6],'source_index'=>0,'evidence'=>'Friday and Saturday together'];
$holiday=['kind'=>'holiday_block','target'=>'All Sites','holiday_events'=>['memorial_day'],'holiday_block'=>'three_night_weekend','source_index'=>0,'evidence'=>'Memorial Day weekend'];
$old=['proposals'=>[$sample('place','showers','Showers','Yes')],'rate_screenshot_draft'=>[$rate],
    'unified_import'=>true,'diagnostics'=>['questions'=>[]]];
$new=['proposals'=>[array_replace($old['proposals'][0],['evidence'=>'Another source'])],
    'rate_screenshot_draft'=>[array_replace($rate,['evidence'=>'Duplicate rate','source_index'=>1]),$weekend,$holiday],
    'diagnostics'=>['questions'=>[]],'estimated_microusd'=>5000];
$merged=llama_research_append_result($old,$new);
$assert(count($merged['rate_screenshot_draft'])===3,'Rates stay in the review when supplemental calendar evidence is uploaded.');
$assert($merged['rate_screenshot_draft'][0]===$rate && $merged['rate_screenshot_draft'][1]['source_index']===1,
    'Original rate untouched; each upload has unique source indices.');
$assert($merged['proposals']===$old['proposals'],'Identical questionnaire answer retains original review hash.');
$assert($merged['estimated_microusd']===5000,'Latest extraction cost is not cumulative.');
$again=llama_research_append_result($merged,['proposals'=>[],'rate_screenshot_draft'=>[$weekend,$holiday],'diagnostics'=>['questions'=>[]]]);
$assert(count($again['rate_screenshot_draft'])===3,'Repeat uploads deduplicate calendar rows.');
$conflicting=llama_research_append_result($old,['proposals'=>[array_replace($old['proposals'][0],['value'=>'No'])],'diagnostics'=>['questions'=>[]]]);
$assert(!$conflicting['proposals']&&count($conflicting['append_conflicts'])===2,'Conflicting evidence is retained outside auto-save.');
$assert(llama_research_appendable(['status'=>'completed','result'=>$old])&&!llama_research_appendable(['status'=>'failed','result'=>$old]),'Only a reviewable unified run can be continued.');
echo "PASS: cumulative Research Scout uploads preserve prices, keep exact answer decisions, deduplicate and withhold conflicts.\n";

$fullOld=array_replace($old,['rate_screenshot_draft'=>$rateDraft]);
$fullNew=['proposals'=>[],'diagnostics'=>['questions'=>[]],'rate_screenshot_draft'=>[
    array_replace($baseRate,$weekend,['weekday_total'=>null,'weekend_total'=>null,'holiday_total'=>null]),
    array_replace($baseRate,$holiday,['weekday_total'=>null,'weekend_total'=>null,'holiday_total'=>null]),
]];
$full=llama_research_append_result($fullOld,$fullNew);
$setup=llama_research_screenshot_setup_plan($full['rate_screenshot_draft'],$rateSeason,$rateDoc);
$matches=llama_research_screenshot_match_plan($full['rate_screenshot_draft'],$rateSites,$rateSeason,$rateDoc);
$assert(count($setup['rules'])===2 && count($setup['seasons'])===1,'Supplemental weekend and holiday rules appear with the original season.');
$assert($matches['rows'][0]['matched']===$ratePlan['rows'][0]['matched'] && $matches['rows'][1]['matched']===$ratePlan['rows'][1]['matched'],
    'Adding rules does not disturb the original rate matches.');

/** Aunts Creek live-shaped fixture: 48 candidates, four published prices,
 * no price labels beyond Standard Electric, and four observed Site groups. */
$ambiguousRates=[];
foreach (['23.00','25.00','36.00','38.00'] as $amount) $ambiguousRates[]=array_replace($baseRate,[
    'weekday_total'=>$amount,'evidence'=>'Standard Electric $'.$amount]);
$ambiguousSites=[];
$id=1;
foreach ([['single','30a',null,26],['single','50a',true,18],['double','30a',null,3],['double','50a',true,1]] as [$size,$amps,$water,$count]) {
    for ($i=0;$i<$count;$i++) {
        $ambiguousSites[]=['id'=>$id,'site_code'=>(string)$id,'raw_site_type'=>'STANDARD ELECTRIC','pricing_category'=>$size,
            'electric_hookup'=>true,'water_hookup'=>$water,'electric_service'=>$amps];
        $id++;
    }
}
$suggestPlan=llama_research_screenshot_match_plan($ambiguousRates,$ambiguousSites,$rateSeason,$rateDoc);
$expected=[26,18,3,1];
$assigned=[];$choices=[];
foreach ($expected as $i=>$count) {
    $m=$suggestPlan['rows'][$i];
    $s=$m['suggestion']??null;
    $assert($s!==null&&count($s['site_ids'])===$count,'Ambiguous priced group must suggest the right number of Sites for rate '.$i);
    $assert($s['summary']['capacity']===($i<2?'Single':'Double')&&$s['summary']['water']===($i%2===0?null:true),
        'Suggestion displays real capacity and preserves missing water; no factual No is inferred.');
    $assert(!$m['ready']&&!$m['matched']&&isset($m['groups'][$s['group']]),'Suggestions require explicit review and use existing eligible groups.');
    $assigned=array_merge($assigned,$s['site_ids']);
    $choices[$i]=['groups'=>[$s['group']],'weekday'=>$ambiguousRates[$i]['weekday_total'],'weekend'=>'','holiday'=>''];
}
$assert(count(array_unique($assigned))===48&&count($suggestPlan['suggested_sites'])===48&&count($suggestPlan['unmatched'])===48
    &&!$suggestPlan['ready_rows'],'Suggested groups cover all 48 without treating them as confirmed.');
$batch=llama_research_screenshot_rate_batch($rateDoc,$ambiguousRates,$suggestPlan,[0,1,2,3],$choices,str_repeat('c',32));
$assert($batch['added_rows']===4&&array_map(static fn($r)=>count($r['site_ids']),$batch['applied'])===$expected,
    'Explicit approval uses the existing protected group save path, one pricing row per group.');
$assert($ambiguousSites[0]['water_hookup']===null,'Suggestion does not change Site amenities.');
$savedPlan=llama_research_screenshot_match_plan($ambiguousRates,$ambiguousSites,$rateSeason,$batch['document']);
$assert(!$savedPlan['suggested_sites']&&!$savedPlan['unmatched']&&count($savedPlan['saved_sites'])===48
    &&!$savedPlan['protected_sites'],'Published prices remain protected and are individually recognized on refresh.');
foreach ($expected as $i=>$count) {
    $m=$savedPlan['rows'][$i];
    $assert($m['fully_saved']&&!$m['saveable']&&!$m['review_ids']&&count($m['saved_ids'])===$count,
        'Each saved tier is separately recognized with zero pending review.');
}
// Reproduce the live report: only the 18 Site $25 group has been saved.
$firstBatch=llama_research_screenshot_rate_batch($rateDoc,$ambiguousRates,$suggestPlan,[1],$choices,str_repeat('d',32));
$partialDoc=$firstBatch['document'];
$partialPlan=llama_research_screenshot_match_plan($ambiguousRates,$ambiguousSites,$rateSeason,$partialDoc);
$assert(count($partialPlan['saved_sites'])===18&&count($partialPlan['suggested_sites'])===30
    &&count($partialPlan['unmatched'])===30&&!$partialPlan['protected_sites'],'Partial save must retain the remaining suggestions.');
$assert($partialPlan['rows'][1]['fully_saved']&&!$partialPlan['rows'][1]['saveable']&&!$partialPlan['rows'][1]['review_ids']
    &&count($partialPlan['rows'][1]['saved_ids'])===18,'Only the saved $25 row has 18 confirmed stored rates.');
foreach ([0,2,3] as $i) {
    $m=$partialPlan['rows'][$i];
    $assert(count($m['review_ids'])===$expected[$i]&&count($m['suggestion']['site_ids'])===$expected[$i]
        &&!array_intersect($m['suggestion']['site_ids'],$partialPlan['saved_sites']),'Other tiers contain only unsaved Sites.');
}
$remainder=llama_research_screenshot_rate_batch($partialDoc,$ambiguousRates,$partialPlan,[0,2,3],$choices,str_repeat('e',32));
$assert($remainder['added_rows']===3&&count($remainder['document']['rows'])===4,'Saving remaining tiers leaves the protected group intact.');
foreach ($ambiguousSites as $site) {
    $i=$site['id']<=26?0:($site['id']<=44?1:($site['id']<=47?2:3));
    $resolved=llama_pricing_for_site($remainder['document']+['_season_id'=>27],$site,'2027-06-01');
    $assert($resolved['state']==='priced'&&$resolved['amount']===(float)$ambiguousRates[$i]['weekday_total'],
        'Canonical public price resolution returns the stored seasonal amount for Site '.$site['id']);
}
// A protection flag or mismatched price must never be shown as a successful save.
$wrongDoc=$partialDoc;$wrongDoc['rows'][0]['seasons'][0]['price']=99.0;
$wrongPlan=llama_research_screenshot_match_plan($ambiguousRates,$ambiguousSites,$rateSeason,$wrongDoc);
$assert(!$wrongPlan['saved_sites']&&count($wrongPlan['protected_sites'])===18&&!$wrongPlan['suggested_sites']
    &&count($wrongPlan['rows'][1]['review_ids'])===30,'An incompatible existing price is protected, not called Saved or used to infer a tier.');
$assert($wrongPlan['rows'][1]['stored'][27]['price']===99.0,'Show the actual stored amount rather than the draft price.');
$splitChoices=$choices;$splitChoices[1]['groups']=[];$splitChoices[1]['include']=[27,28];
$splitDoc=llama_research_screenshot_rate_batch($rateDoc,$ambiguousRates,$suggestPlan,[1],$splitChoices,str_repeat('f',32))['document'];
$splitPlan=llama_research_screenshot_match_plan($ambiguousRates,$ambiguousSites,$rateSeason,$splitDoc);
$assert(count($splitPlan['rows'][1]['review_ids'])===16&&count($splitPlan['rows'][1]['saved_ids'])===2
    &&count($splitPlan['suggested_sites'])===46,'Partial Site group save suggests only the unsaved remainder.');
$renderSuggested=static function(array $suggestPlan,array $rateDoc) use ($ambiguousRates,$rateSeason,$placeId):string {
    $saved=['result'=>['rate_screenshot_draft'=>$ambiguousRates,'estimated_microusd'=>0]];
    $matchPlan=$suggestPlan;$matchPlan['version']=str_repeat('a',64);
    $setupPlan=llama_research_screenshot_setup_plan($ambiguousRates,$rateSeason,$rateDoc);
    $setupPlan['version']=str_repeat('b',64);
    $matchError='';$rateReviewAction='/research-place.php?id='.$placeId.'&run='.str_repeat('a',32);
    $label=static fn(string $v):string=>ucfirst(str_replace('_',' ',$v));
    ob_start();require dirname(__DIR__,2).'/admin/partials/research-rate-draft-results.php';
    return ob_get_clean();
};
$suggestHtml=$renderSuggested($suggestPlan,$rateDoc);
$assert(substr_count($suggestHtml,'checked data-research-suggested-group')===4&&str_contains($suggestHtml,'48 suggested Sites'),'Suggested groups preselected visibly.');
$assert(preg_match_all('/checked[^>]*data-research-rate-selected/',$suggestHtml)===4,'Suggested price rows and groups are selected together.');
$assert(!preg_match('/<input[^>]*name="confirm_apply"[^>]*checked[^>]*>/',$suggestHtml),'Explicit rate approval remains unchecked.');
$assert(str_contains($suggestHtml,'Water hookup not reported.')&&str_contains($suggestHtml,'is-water is-unknown'),'Unknown water information remains visible.');
$partialHtml=$renderSuggested($partialPlan,$partialDoc);
$assert(str_contains($partialHtml,'30 suggested Sites')&&str_contains($partialHtml,'Saved match 18')
    &&str_contains($partialHtml,'Stored: $25.00 / N/A / N/A')&&substr_count($partialHtml,'checked data-research-suggested-group')===3,
    'Partial save displays the true saved price and remaining suggestions.');
$finalHtml=$renderSuggested($savedPlan,$batch['document']);
$assert(!str_contains($finalHtml,'Save selected rates')&&substr_count($finalHtml,'>Saved</span>')>=4,
    'All saved rows are visibly complete with no unnecessary save controls.');
$badPrices=$ambiguousRates;$badPrices[3]['weekday_total']='39.00';
$assert(!llama_research_screenshot_match_plan($badPrices,$ambiguousSites,$rateSeason,$rateDoc)['suggested_sites'],'Unequal upgrade steps are ambiguous.');
$badEvidence=$ambiguousRates;$badEvidence[3]['notes']='Prime waterfront rate';
$assert(!llama_research_screenshot_match_plan($badEvidence,$ambiguousSites,$rateSeason,$rateDoc)['suggested_sites'],'Prime site evidence cannot be replaced by a hookup suggestion.');
$badSites=$ambiguousSites;$badSites[0]['electric_service']='20a';
$assert(!llama_research_screenshot_match_plan($ambiguousRates,$badSites,$rateSeason,$rateDoc)['suggested_sites'],'Extra utility group requires review.');
$badSites=$ambiguousSites;
foreach ($badSites as &$ambiguousSite) if ($ambiguousSite['water_hookup']===null) $ambiguousSite['electric_service']='50a';
unset($ambiguousSite);
$assert(!llama_research_screenshot_match_plan($ambiguousRates,$badSites,$rateSeason,$rateDoc)['suggested_sites'],'Unknown water without independent hookup difference must not be inferred.');
$badRates=$ambiguousRates;$badRates[]=array_replace($baseRate,['weekday_total'=>'42.00','start'=>'2027-05-02']);
$assert(!llama_research_screenshot_match_plan($badRates,$ambiguousSites,$rateSeason,$rateDoc)['suggested_sites'],'Overlapping price windows require review.');
$assert(!llama_research_screenshot_match_plan($ambiguousRates,$ambiguousSites,[],$rateDoc)['suggested_sites'],'No eligible season, no publishable group suggestion.');
$twoRows=array_slice($ambiguousRates,0,2);
$twoSites=array_slice($ambiguousSites,0,44);
$assert(count(llama_research_screenshot_match_plan($twoRows,$twoSites,$rateSeason,$rateDoc)['suggested_sites'])===44,'Two unclassified prices and two utility groups can be suggested.');
echo "PASS: feature-based group suggestions, explicit approval, unknown hookups, and ambiguous-price protections.\n";

// Hunter Cove: the same 80 candidates recur at different prices within each window.
$hcSites=[];
foreach (range(1,128) as $id) {
    $hcSites[]=['id'=>$id,'site_code'=>(string)$id,'raw_site_type'=>$id<=80?'STANDARD ELECTRIC':($id<=108?'STANDARD NONELECTRIC':'TENT ONLY NONELECTRIC'),
        'pricing_category'=>'single','electric_hookup'=>$id<=80,'electric_service'=>$id<=31?'30a':($id<=80?'50a':''),
        'water_hookup'=>$id>73&&$id<=80?true:null,'pricing_loop'=>$id<=31?'North':'Main'];
}
$hcRates=[];$hcSeasons=[];
foreach ([[31,'2027-04-01','2027-04-30',[0,20]],[32,'2027-05-01','2027-09-30',[28,30,32,34]],[33,'2027-10-01','2027-11-30',[0,20]]] as [$sid,$from,$to,$amounts]) {
    $seasonName=$sid===32?'Peak Season':'First-come, First-served Season';
    $hcSeasons[]=array_replace($rateSeason[0],['id'=>$sid,'name'=>$seasonName,'starts_on'=>$from,'ends_on'=>$to]);
    foreach ($amounts as $amount) $hcRates[]=array_replace($baseRate,['start'=>$from,'end'=>$to,'season_name'=>$seasonName,'weekday_total'=>number_format($amount,2),'evidence'=>'Standard Electric '.$amount]);
}
$hcPlan=llama_research_screenshot_match_plan($hcRates,$hcSites,$hcSeasons,$rateDoc);
$assert(count($hcPlan['pickers'])===3&&$hcPlan['inventory_count']===128,'Separate FCFS and Peak choices.');
foreach ($hcPlan['pickers'] as $pool) {
    $ids=array_merge(...array_column($pool['parts'],'site_ids'));
    $assert(count($ids)===80&&count(array_unique($ids))===80&&count($pool['parts'])===3,'80 electric Sites appear once in three distinct groups per window.');
}
$hcChoices=[];
foreach ([0,1,6] as $i) $hcChoices[$i]=['include'=>$i===0?range(1,31):($i===1?range(32,80):range(1,80)),
    'weekday'=>$hcRates[$i]['weekday_total'],'weekend'=>'','holiday'=>''];
$hcBatch=llama_research_screenshot_rate_batch($rateDoc,$hcRates,$hcPlan,[0,1,6],$hcChoices,str_repeat('c',32));
$hcFresh=llama_research_screenshot_match_plan($hcRates,$hcSites,$hcSeasons,$hcBatch['document']);
$assert(count($hcFresh['rows'][0]['saved_ids'])===31&&count($hcFresh['rows'][1]['saved_ids'])===49&&count($hcFresh['rows'][6]['saved_ids'])===80,'Explicit free and paid assignments survive reload independently.');
$hcChoices[1]['include'][]=1;
try { llama_research_screenshot_rate_batch($rateDoc,$hcRates,$hcPlan,[0,1],$hcChoices,str_repeat('c',32)); throw new RuntimeException('Duplicate assignment accepted.'); }
catch (InvalidArgumentException $e) {}
if (isset($argv[1])) {
    $saved=['result'=>['rate_screenshot_draft'=>$hcRates,'estimated_microusd'=>0]];
    $matchPlan=$hcPlan;$matchPlan['version']=str_repeat('a',64);$setupPlan=null;$matchError='';
    $rateReviewAction='/research-place.php?id=23&run='.str_repeat('a',32);
    $label=static fn(string $v):string=>$v;
    ob_start();require dirname(__DIR__,2).'/admin/partials/research-rate-draft-results.php';
    $hcHtml=ob_get_clean();
    $script=<<<'JS'
const pools=document.querySelectorAll('[data-rate-pool]:not([hidden])');
if (pools.length!==3) throw Error('Missing rate pickers');
const form=document.querySelector('[data-research-rate-form]');
const choose=(el,v)=>{el.value=v;el.dispatchEvent(new Event('change',{bubbles:true}));};
const bulk=pools[0].querySelectorAll('[data-rate-bulk]');
bulk.forEach(el=>choose(el,'0'));
choose(pools[0].querySelector('[data-rate-site]'),'1');
const payload=new FormData(form);
if (payload.getAll('choices[0][include][]').length!==79||payload.getAll('choices[1][include][]').length!==1||
    payload.getAll('selected[]').join(',')!=='0,1'||payload.get('choices[0][weekday]')!=='0.00'||
    pools[1].querySelector('[data-rate-remaining]').textContent!=='80 unassigned') throw Error('Invalid assignments');
document.body.setAttribute('data-picker-test','passed');
JS;
    file_put_contents($argv[1].'.picker.html','<!doctype html><meta charset="utf-8"><body>'.$hcHtml.'<script>'.$js."\n".$script.'</script></body>');
}
echo "PASS: 128-Site inventory, competing free and paid rates and independent seasons.\n";
