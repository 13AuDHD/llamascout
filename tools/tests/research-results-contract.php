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
require_once dirname(__DIR__,2).'/app/research-scout-batch.php';
$url='https://www.recreation.gov/camping/campgrounds/233250';
$assert(llama_research_visitor_source_url($url) && !llama_research_visitor_source_url('https://www.recreation.gov/api/reviews')
    && !llama_research_visitor_source_url('https://127.0.0.1/reviews') && !llama_research_visitor_source_url($url.'?token=secret'),
    'Visitor research only accepts public HTTPS page identities, not internal APIs or secrets.');
$assert(llama_research_visitor_page_consulted($url,[$url]) && !llama_research_visitor_page_consulted($url,['https://www.recreation.gov/camping/campgrounds/1']),
    'Visitor web evidence must be from the selected page.');
$siteQuestion=llama_research_individual_site_fields()['amenity_picnic_table'];
$ctx=['name'=>'Fixture campground','locality'=>'Colorado','source'=>'Site 17 has a picnic table. Site 18 has no picnic table.',
    'visitor_source_url'=>$url,'visitor_place_fields'=>[],'visitor_site_fields'=>['amenity_picnic_table'=>$siteQuestion],
    'visitor_targets'=>[17=>['site_id'=>17,'site_label'=>'Site 17','reference'=>'Site 17','ridb_site_id'=>'11','ridb_facility_id'=>'22','missing'=>['amenity_picnic_table']],
        18=>['site_id'=>18,'site_label'=>'Site 18','reference'=>'Site 18','ridb_site_id'=>'12','ridb_facility_id'=>'22','missing'=>['amenity_picnic_table']]]];
$fixture=['target_id'=>17,'reference'=>'Site 17','key'=>'amenity_picnic_table','value'=>'1','evidence'=>'Picnic table reported at Site 17.',
    'anchor'=>'Site 17 has a picnic table','observation_date'=>''];
$second=array_replace($fixture,['target_id'=>18,'reference'=>'Site 18','value'=>'0','evidence'=>'Site 18 reportedly lacks a picnic table.','anchor'=>'Site 18 has no picnic table']);
$findings=llama_research_visitor_validate($ctx,['coverage'=>'review_text_read','proposals'=>[$fixture,$second]],false,[]);
$assert(count($findings['proposals'])===2 && $findings['proposals'][0]['site_id']===17 && $findings['proposals'][1]['value']==='0',
    'Separate numbered Site observations from one comment page become distinct canonical proposals.');
$assert(!isset($findings['proposals'][0]['anchor']) && count(llama_research_review_proposals($findings))===2
    && !llama_research_auto_eligible($findings['proposals'][0],['22']),'No stored quote anchor; manual review only.');
$bad=array_replace($fixture,['reference'=>'Site 18']);
$assert(!llama_research_visitor_validate($ctx,['coverage'=>'review_text_read','proposals'=>[$bad]],false,[])['proposals'],
    'Do not redirect an observation to a different target.');
$conflict=array_replace($fixture,['value'=>'0']);
$assert(!llama_research_visitor_validate($ctx,['coverage'=>'review_text_read','proposals'=>[$fixture,$conflict]],false,[])['proposals'],
    'Conflicting claims cannot silently win.');
$web=array_replace($fixture,['anchor'=>'']);
$assert(!llama_research_visitor_validate($ctx,['coverage'=>'review_text_read','proposals'=>[$web]],true,[])['proposals'],
    'No provider-confirmed exact page, no web findings.');
$assert(!llama_research_visitor_validate($ctx,['coverage'=>'unavailable','proposals'=>[$web]],true,[$url])['proposals'],
    'Unavailable comment bodies never become facts.');
echo "PASS: Research results render grouped available answers, exact scoped selections, saved/rejected separation, and collapsed evidence; visitor source, target and review protections.\n";
