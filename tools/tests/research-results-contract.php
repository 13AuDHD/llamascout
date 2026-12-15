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
require_once dirname(__DIR__,2).'/app/research-scout-visitor.php';
require_once dirname(__DIR__,2).'/app/research-scout-broad.php';
require_once dirname(__DIR__,2).'/app/research-scout-batch.php';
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
