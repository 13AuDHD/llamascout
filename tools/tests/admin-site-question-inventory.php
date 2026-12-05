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
$parsed = [];
foreach (['extra_vehicle_fee'=>'8.00','discounts_available'=>['senior','disability_access']] as $key=>$raw) {
    $assert(isset($adminSite[$key]) && ($fields[$key]['report_scopes'] ?? []) === ['site'],
        'Site-only pricing answer must be editable: '.$key);
    $answer = llama_place_report_submission_answer($fields[$key],$raw);
    $assert($answer['recorded'], 'Site fee/discount value must parse: '.$key);
    $parsed[$key] = $answer['scoped_value'];
}
$assert((float)$parsed['extra_vehicle_fee']===8.0 && $parsed['discounts_available']===['senior','disability_access'],
    'Currency and multiselect retain the actual submitted values');
$context = ['type'=>'developed-campground'];
$assert(admin_place_plan_bulk_site_answers($context,[],[],$parsed,false,'Site 1')===$parsed,
    'All Sites must plan both previously unanswered values');
$assert(admin_place_plan_bulk_site_answers($context,['extra_vehicle_fee'=>5],[],$parsed,false,'Site 2')
    === ['discounts_available'=>$parsed['discounts_available']], 'Fill-only protects different existing fee');
$assert(admin_place_plan_bulk_site_answers($context,['extra_vehicle_fee'=>5],[],$parsed,true,'Site 2')===$parsed,
    'Explicit overwrite updates both fields');
$zero = llama_place_report_submission_answer($fields['extra_vehicle_fee'],'0.00');
$assert($zero['recorded'] && (float)$zero['scoped_value']===0.0,'No additional vehicle fee can be recorded as zero');
echo "PASS: Site-only vehicle fee and discount bulk planning.\n";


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
