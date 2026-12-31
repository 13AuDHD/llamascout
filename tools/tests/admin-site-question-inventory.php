<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/admin-place-sites.php';

$assert = static function (bool $ok, string $why): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $why);
    }
};

$scopedSite = llama_report_questions_for_scope('site', true);
$adminSite = array_fill_keys(admin_place_campsite_field_keys(), true);
$siteShared = admin_place_site_shared_question_keys();
$gap = admin_place_site_inventory_gap();

$assert($scopedSite !== [], 'Canonical Site registry is missing.');
$assert(count($siteShared) === 29,
    'Expected the 29 audited shared Site policy questions to have independent controls.');
$assert($gap === [], 'All canonical Site questions eligible for this Admin editor must be available.');
$assert(isset($adminSite['pets_allowed']) && isset($adminSite['overnight_camping_allowed'])
    && isset($adminSite['generator_prohibited']),
    'Inherited rules must now be editable on the individual Site without changing Place data.');

foreach ($siteShared as $key) {
    $assert(isset($adminSite[$key]) && isset($scopedSite[$key]),
        'Shared Site key is missing from the allowed canonical Site writer: ' . $key);
    $assert(($scopedSite[$key]['layout_section'] ?? '') !== 'site',
        'A Site-section question was incorrectly duplicated in the shared policy panel.');
}
foreach (['site_number','visited_at','visit_length_of_stay','visit_setup_types'] as $key) {
    $assert(!isset($adminSite[$key]), 'Identity or personal visit metadata must not be written as a Site fact: '.$key);
}

$valid = admin_place_validate_site_answer_keys([
    'pets_allowed' => '0', 'generator_prohibited' => llama_place_report_unknown_token()
]);
$assert(($valid['pets_allowed'] ?? null) === '0',
    'Explicit No must be allowed as a Site-specific rule.');
$assert(($valid['generator_prohibited'] ?? null) === llama_place_report_unknown_token(),
    'Unknown must remain distinct from unanswered Site rules.');

$rejects = static function (array $answers) use ($assert): void {
    $blocked = false;
    try {
        admin_place_validate_site_answer_keys($answers);
    } catch (InvalidArgumentException) {
        $blocked = true;
    }
    $assert($blocked, 'Admin Site must reject an unsupported question.');
};
$rejects(['not_registered_at_all' => '1']);
$rejects(['site_number' => '12']);
$rejects(['pets_allowed' => '1', 'visited_at' => '2026-11-18']);
$rejects(['visit_length_of_stay'=>'overnight']);
$rejects(['visit_setup_types'=>['tent']]);

echo 'Admin Site canonical=' . count($scopedSite)
    . ', editable=' . count($adminSite)
    . ', dedicated shared policy controls=' . count($siteShared)
    . ', uncovered=' . count($gap) . PHP_EOL;
echo "PASS: Individual Admin Site reports accept all 29 shared policies, without Place identity fields.\n";


$fields = llama_place_report_fields();
foreach (['extra_vehicle_fee','reservation_url'] as $key) {
    $assert(!isset($fields[$key]) && !isset($adminSite[$key]) && !isset($scopedSite[$key]),
        'Retired duplicate must not be an active Site question: '.$key);
    $rejects([$key=>'1']);
}
$assert(isset($fields['contact_reservations_url']), 'Basic reservations link remains active.');
$answer = llama_place_report_submission_answer($fields['discounts_available'],['senior','disability_access']);
$assert($answer['recorded'] && $answer['scoped_value']===['senior','disability_access'],
    'Discounts retain the submitted multiselect values');
$parsed = ['discounts_available'=>$answer['scoped_value']];
$context = ['type'=>'developed-campground'];
$assert(admin_place_plan_bulk_site_answers($context,[],[],$parsed,false,'Site 1')===$parsed,
    'All Sites must plan previously unanswered discounts');
$assert(admin_place_plan_bulk_site_answers($context,['discounts_available'=>['senior']],[],$parsed,false,'Site 2')===[],
    'Fill-only protects existing discounts');
$assert(admin_place_plan_bulk_site_answers($context,['discounts_available'=>['senior']],[],$parsed,true,'Site 2')===$parsed,
    'Explicit overwrite updates discounts');
echo "PASS: retired duplicate questions and Site discount bulk planning.\n";


// Audit the entire visible Fees and Reservations group, not just one field.
foreach (llama_place_report_approved_question_groups()['fees'][1] as $key) {
    $assert(isset($adminSite[$key]), 'Visible fee/reservation question must be writable on Site: '.$key);
}
$feeAnswers = [];
foreach (['membership_required'=>'1','membership_fee'=>'20.00','membership_url'=>'https://example.org/membership',
    'parking_entrance_required'=>'1','parking_entrance_fee'=>'5.00'] as $key=>$raw) {
    $assert(($fields[$key]['report_scopes'] ?? []) === ['site'], 'Site-only ownership: '.$key);
    $answer = llama_place_report_submission_answer($fields[$key],$raw);
    $assert($answer['recorded'], 'Must parse: '.$key);
    $feeAnswers[$key] = $answer['scoped_value'];
}
$assert(admin_place_plan_bulk_site_answers($context,[],[],$feeAnswers,false,'Site 1')===$feeAnswers,
    'Bulk save validates parents and children in the same prospective Site');
$no = llama_place_report_submission_answer($fields['membership_required'],'0');
$assert($no['recorded'] && admin_place_plan_bulk_site_answers($context,[],[],
    ['membership_required'=>$no['scoped_value']],false,'Site 2')===['membership_required'=>$no['scoped_value']],
    'Membership No must save rather than be treated as blank');
echo "PASS: all Fees and Reservations questions editable; membership and parking fee bulk planning.\n";


// Reverse audit: the shared renderer contains Site-layout questions that
// may have a different owner or belong to a separate identity/history path.
// Print the full inventory independently of the Site-eligible filter.
$visibleCandidates = [];
$nonwritable = [];
foreach (llama_report_questions() as $key=>$field) {
    if (($field['layout_section'] ?? '') !== 'site' || !empty($field['pricing_managed'])
        || ($field['report_scope_group'] ?? '') === 'area' || $key === 'site_number'
        || ($field['approved_question_group'] ?? '') === 'rules_public') continue;
    $visibleCandidates[$key] = $field;
    if (!isset($adminSite[$key])) $nonwritable[$key] = [
        'label'=>$field['label'], 'owner'=>$field['report_scope_group'] ?? '', 'type'=>$field['type']
    ];
}
$expectedVisitKeys = ['visited_at','visit_length_of_stay','visit_setup_types'];
$actualNonwritable = array_keys($nonwritable);
sort($expectedVisitKeys);
sort($actualNonwritable);
$assert($actualNonwritable === $expectedVisitKeys,
    'Only the three personal visit fields should be excluded from Site-layout editing: '.json_encode($nonwritable));
$history = llama_place_report_approved_question_groups()['history_public'];
$assert($history[0] === 'Visit Details' && $history[1] === ['visited_at','visit_length_of_stay','visit_setup_types'],
    'Keep contributor visit questions intact during admin separation');
echo "ADMIN SITE REVERSE AUDIT ".json_encode([
    'writable'=>count($adminSite),'site_layout_candidates'=>count($visibleCandidates),
    'nonwritable_layout_candidates'=>$nonwritable,
    'missing_writable'=>$gap
],JSON_THROW_ON_ERROR).PHP_EOL;

$parking = llama_place_report_approved_question_groups()['parking'][1];
$position = array_search('back_in',$parking,true);
$assert($position !== false && array_slice($parking,$position,3)===['back_in','pull_through','parallel'],
    'All three parking styles are adjacent in the shared approved report order.');
$keys = array_keys($scopedSite);
$position = array_search('back_in',$keys,true);
$assert($position !== false && array_slice($keys,$position,3)===['back_in','pull_through','parallel'],
    'All three parking styles remain adjacent in the canonical Site editor.');
$assert(($scopedSite['parallel']['approved_visibility']??null)==='community',
    'Parallel parking retains its existing visibility.');
echo "PASS: parking style question order.\n";
