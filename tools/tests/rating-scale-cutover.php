<?php

declare(strict_types=1);

/* Isolated settings fixture: use the same DB marker lookup as production.
 * No database connection or global configuration is changed. */
final class RatingScaleSettingStatement {
    private array $params = [];
    public function execute(array $params): bool { $this->params = $params; return true; }
    public function fetchColumn(): mixed {
        return $this->params === ['place_report_rating_scale_version'] ? ($GLOBALS['argv'][1] ?? '1') : false;
    }
}
final class RatingScaleSettingDatabase {
    public function prepare(string $sql): RatingScaleSettingStatement { return new RatingScaleSettingStatement(); }
}
function db(): RatingScaleSettingDatabase { return new RatingScaleSettingDatabase(); }

require_once dirname(__DIR__,2) . '/app/place-report.php';
require_once dirname(__DIR__,2) . '/app/resource-experience.php';
require_once dirname(__DIR__,2) . '/app/place-report/scoped-warnings.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$new = ($argv[1] ?? '1') === '2';
$min = $new ? 0 : 1;
$assert(llama_place_report_rating_min() === $min, 'Settings marker selects the intended scale.');
$fields = llama_place_report_fields();
foreach ($fields as $key => $field) {
    if ($field['type'] !== 'rating') continue;
    $assert($field['rating_min'] === $min && $field['rating_max'] === 5, 'Schema must declare rating endpoints: ' . $key);
    foreach (range($min,5) as $rating) {
        $answer = llama_place_report_submission_answer($field,(string)$rating);
        $assert($answer['recorded'] && $answer['value'] === $rating, 'Valid rating: ' . $key);
    }
    $answer = llama_place_report_submission_answer($field,'');
    $assert(!$answer['recorded'] && $answer['value']===null, 'Blank never becomes a rating.');
    foreach ([-1,6,...($new ? [] : [0])] as $invalid) {
        $rejected = false;
        try { llama_place_report_parse_answer($field,(string)$invalid); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Reject out-of-range rating.');
    }
}
$assert(llama_place_report_submission_answer($fields['amenity_wifi'],'1')['value'] === true
    && llama_place_report_submission_answer($fields['amenity_wifi'],'0')['value'] === false,
    'Rating cutover must never change Yes or No.');
foreach ([null,0,0.01,0.5,1,1.01,2,5] as $rating) {
    $data = ['type'=>'developed-campground','connectivity'=>['overall'=>$rating,'satellite'=>5]];
    $assert(!isset(llama_place_report_quick_warnings($data)['warning_no_cell_service']), 'Legacy overall is not warning evidence.');
    $warnings = llama_place_report_quick_warnings($data, $rating === null ? null : (float) $rating);
    $warning = $warnings['warning_no_cell_service'] ?? null;
    $assert(($warning !== null) === ($rating !== null && $rating >= 0 && $rating <= 1), 'Only confirmed ratings from zero through one trigger cellular warning.');
    if ($warning) {
        $assert($warning['label'] === ($rating === 0 ? 'NO cell service' : 'Limited Cell Service'),
            'Only an exact calculated zero displays NO cell service; positive low ratings remain limited.');
    }
}
$scoped=llama_scoped_report_quick_warnings(['type'=>'developed-campground'], null, 0.0);
$assert(($scoped['warning_no_cell_service']['label'] ?? null) === 'NO cell service', 'Scoped zero triggers explicit no-service warning.');
$manifest=llama_resource_experience_manifest();
$question=$manifest['shower']['general']['questions']['facility_cleanliness'];
$assert($question['rating_min']===$min && array_keys(llama_place_report_rating_options($question)) === range($min,5),
    'Resource uses shared range and endpoint labels.');
$raw=['shower'=>['general'=>['facility_shower_stalls'=>'1','facility_cleanliness'=>(string)$min]]];
$assert(llama_resource_experience_clean($raw,['shower'])===$raw,'Resource preserves the lowest explicit rating.');
if ($new) {
    $assert($fields['daytime_noise']['low']==='Silent' && $fields['daytime_privacy']['low']==='None'
        && $fields['site_wifi_rating']['low']==='No signal' && $question['low']==='Extremely dirty',
        'Endpoint labels distinguish absence, silence and poor quality.');
    $assert(llama_report_community_rating_display(['value'=>0])==='0.0/5',
        'Public rating displays zero instead of treating it as missing.');
    $assert(llama_report_catalog_cell_rating(['connectivity_att'=>0],[],'developed-campground')===0.0
        && abs(llama_report_catalog_cell_rating(['connectivity_att'=>0,'connectivity_verizon'=>2,'connectivity_t_mobile'=>1],[],'developed-campground')-1.0)<0.000001,
        'New-scale catalog distinguishes explicit zero from no observation and counts all reported carriers.');

}
// Retired Unknown values must never be recorded after cutover.
$tri = ['key'=>'test_tri','label'=>'Test tri','type'=>'tri','allow_unknown'=>true];
$select = ['key'=>'test_select','label'=>'Test select','type'=>'select','options'=>['unknown'=>'Unknown','no'=>'No','present_unknown_type'=>'Present, type unspecified']];
$list = ['key'=>'test_list','label'=>'Test list','type'=>'multiselect','options'=>['unknown'=>'Unknown','one'=>'One']];
$note = ['key'=>'test_note','label'=>'Test note','type'=>'text'];
$assert(llama_place_report_submission_answer($tri,llama_place_report_unknown_token())['recorded'] === !$new,
    'Legacy Unknown token is omitted after cutover.');
$assert(llama_place_report_submission_answer($select,'unknown')['recorded'] === !$new,
    'Retired categorical Unknown is omitted after cutover.');
$assert(llama_place_report_submission_answer($select,'present_unknown_type')['recorded'],
    'A confirmed fact with an unspecified subtype is still a fact.');
$assert(llama_place_report_submission_answer($list,['unknown'])['recorded'] === !$new,
    'Unknown-only selection never becomes an explicit empty list.');
$assert(llama_place_report_submission_answer($list,['unknown','one'])['value'] === ($new ? ['one'] : ['unknown','one']),
    'Retain known choices in a mixed list.');
$assert(llama_place_report_submission_answer($list,[])['recorded'], 'An explicit empty set still stops inheritance.');
$assert(llama_place_report_submission_answer($note,'unknown')['value'] === 'unknown', 'Do not erase free text.');
$assert(llama_place_report_mirror_value(0,'rating_to_boolean') === ($new ? false : null),
    'Explicit zero projects to No after cutover.');
$assert(llama_place_report_mirror_value(null,'rating_to_boolean') === null, 'Missing remains missing.');
$resourceRaw=['toilet'=>['men'=>['facility_toilet_count'=>'1','facility_cleanliness'=>(string)$min,'facility_toilet_paper'=>'unknown']]];
$expectedResource=$resourceRaw;
if ($new) unset($expectedResource['toilet']['men']['facility_toilet_paper']);
$assert(llama_resource_experience_clean($resourceRaw,['toilet'])===$expectedResource,
    'Resource skips Unknown but retains the explicit count and rating.');
$assert(llama_place_report_submission_answer_contract_issues()===[], 'Shared answer diagnostics agree with the active contract.');
// Completion and research must distinguish unknown choices from literal text.
require_once dirname(__DIR__,2).'/app/place-report/season-builder.php';
require_once dirname(__DIR__,2).'/app/research-scout-pilot.php';
foreach (['place','area','site'] as $scope) {
    foreach (llama_season_builder_questions($scope) as $field) {
        $assert(!array_key_exists('unknown',$field['options']) && !array_key_exists('__UNKNOWN__',$field['options']),
            'Season editor no longer offers Unknown: '.$field['key']);
    }
}
$assert(llama_place_report_is_answered_input(['description'=>'unknown'],'description'),
    'Literal free text is not a retired choice.');
$assert(!llama_place_report_is_answered_input(['amenity_wifi'=>'unknown'],'amenity_wifi')
    && !llama_place_report_is_answered_input(['amenity_wifi'=>llama_place_report_unknown_token()],'amenity_wifi'),
    'Unknown choices never earn credit.');
$assert(llama_place_report_is_answered_input(['connectivity_att'=>'0'],'connectivity_att')
    && llama_place_report_is_answered_input(['amenity_wifi'=>false],'amenity_wifi'),
    'Explicit zero and No remain meaningful.');
$research = llama_research_pilot_question($select,'place');
$assert(!isset($research['options']['unknown']) && isset($research['options']['present_unknown_type']),
    'Research excludes Unknown but retains confirmed presence with unspecified subtype.');
$assert(llama_research_inventory_question($fields['connectivity_overall'],'place')===null,
    'Research never invents firsthand rating values.');
// A missing version denotes a genuinely legacy form/draft, never version 2.
$assert(llama_place_report_rating_scale_version()===($new ? 2 : 1), 'Version matches the configured scale.');
$assert(llama_place_report_rating_version_matches([])===!$new, 'Unversioned form is legacy only.');
foreach (['1','2',1,2] as $version) {
    $assert(llama_place_report_rating_version_matches(['_rating_scale_version'=>$version])
        === ((string)$version===($new ? '2':'1')), 'Only matching version is accepted.');
}
foreach ([null,'',true,false,0,3,'02','2.0',[],['2']] as $version) {
    $assert(!llama_place_report_rating_version_matches(['_rating_scale_version'=>$version]), 'Reject malformed form version.');
}
foreach (['add-place.php','add-site.php','account/update-place.php','resource-contribution.php'] as $file) {
    $source=file_get_contents(dirname(__DIR__,2).'/'.$file);
    $assert(str_contains($source,'llama_place_report_require_rating_version_page($_POST)'), 'POST guard: '.$file);
}
foreach (['add-place.php','add-site.php','account/update-place.php','partials/resources/contribution.php','partials/place-report/add-area-form.php'] as $file) {
    $source=file_get_contents(dirname(__DIR__,2).'/'.$file);
    $assert(str_contains($source,'name="_rating_scale_version"'), 'Hidden rating version: '.$file);
}
$draftSource=file_get_contents(dirname(__DIR__,2).'/app/place-drafts.php');
$assert(str_contains($draftSource,'llama_place_report_rating_version_matches($input)'), 'Server draft save enforces version.');
$recoverySource=file_get_contents(dirname(__DIR__,2).'/js/place-report-form/recovery.js');
$assert(str_contains($recoverySource,"':rating-scale-' + scaleVersion"), 'Local recovery keys cannot cross scales.');
// Admin questionnaire saves and review decisions must also carry the
// version, including the separate linked Facility form and Resource review.
foreach (['app/admin-place-actions.php','admin/resources.php','admin/edit-submission.php',
    'admin/moderate-submission.php','admin/moderate-update.php','admin/submissions.php',
    'admin/area-submissions.php'] as $file) {
    $source=file_get_contents(dirname(__DIR__,2).'/'.$file);
    $assert(str_contains($source,'llama_place_report_require_rating_version_page($_POST)'), 'Admin POST guard: '.$file);
}
foreach (['admin/partials/place-summary-report.php','admin/partials/place-linked-facility-editor.php',
    'admin/resources.php','admin/edit-submission.php','admin/_moderation-submission-decision.php',
    'admin/moderate-update.php','admin/_submission-site-queue.php','admin/area-submissions.php'] as $file) {
    $source=file_get_contents(dirname(__DIR__,2).'/'.$file);
    $assert(str_contains($source,'name="_rating_scale_version"'), 'Admin hidden version: '.$file);
}
$adminSource=file_get_contents(dirname(__DIR__,2).'/app/admin-place-actions.php');
$assert(str_contains($adminSource,"['save-report', 'save-linked-facility']")
    && str_contains($adminSource,'admin_place_background_save_respond(409,'),
    'Admin report and linked Facility reject stale saves, including JSON background response.');
$resourceAdminSource=file_get_contents(dirname(__DIR__,2).'/admin/resources.php');
$assert(str_contains($resourceAdminSource,"['save', 'approve_submission', 'request_changes', 'reject_submission']")
    && substr_count($resourceAdminSource,'name="_rating_scale_version"') === 2,
    'Both Resource edit/approval and review decision forms are protected.');
// Exercise the screenshot-to-Site path using the actual configured rating scale.
require_once dirname(__DIR__,2).'/app/research-scout-unified.php';
$coverageText="Mobile Coverage\nVerizon (214 reviews) 2.5\nT-Mobile (106 reviews) 1.2\nSprint (8 reviews) 0.5\nAT&T (95 reviews) 2.2";
$ctx=['name'=>'Arapaho Bay','locality'=>'Colorado','place_fields'=>[],'site_fields'=>[],'targets'=>[],
    'ridb_ids'=>['231860'],'research_coverage'=>array_keys(llama_research_coverage_carriers()),
    'screenshot_images'=>[['mime'=>'image/png','base64'=>'fixture-image']]];
$out=llama_research_unified_validate($ctx,['table_captures'=>[['source_index'=>0,'text'=>$coverageText]],'proposals'=>[],'rows'=>[]],[]);
$proposals=llama_research_review_proposals($out);
$states=array_fill_keys(array_keys($proposals),['decision'=>'approved']);
$model=['label'=>'Site','values'=>[],'overrides'=>[],'baseline'=>[],'imported'=>[],'place_type'=>'developed-campground','ridb_facility_ids'=>['231860']];
$models=array_fill(1,79,$model);
$plan=llama_research_apply_site_plan($models,$proposals,$states);
$assert(count($proposals)===4 && $plan['write_count']===($new?316:237),'Screenshot carrier values follow the canonical rating scale.');
if ($new) {
    $assert($plan['writes'][1]['connectivity_other_cell']['value']==='0','Published 0/5 remains explicit zero.');
    $models[1]['values']['connectivity_verizon']='5';
    $assert(llama_research_apply_site_plan($models,$proposals,$states)['write_count']===315,'Existing ratings remain protected.');
}
echo "PASS: Arapaho Bay screenshot carrier write plan (".$plan['write_count']." eligible Site answers)\n";

// Render the actual shared Site form under the same settings marker.
$argv[1] = 'site';
ob_start();
require __DIR__ . '/guided-questionnaire-render-fixture.php';
$html = ob_get_clean();
$assert(str_contains($html, 'data-rating-min="' . $min . '"'), 'Actual shared renderer declares the active range.');
preg_match_all('/name="site_wifi_rating"\s+value="([0-5])"/', $html, $rendered);
$assert($rendered[1] === array_map('strval',range($min,5)), 'Actual WiFi rating radios match the active scale.');
echo 'PASS: rating scale version ' . ($new ? '2 (0–5)' : '1 (1–5)') . PHP_EOL;
