<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/site-submissions.php';

function siteContractAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
}

$fields = llama_site_submission_fields();
siteContractAssert(count($fields) > 0, 'Site inventory is empty.');
siteContractAssert(isset($fields['site_number']), 'Canonical Site number must be present.');
siteContractAssert(isset($fields['visited_at']), 'Site visit date must be present.');

foreach ($fields as $key => $field) {
    siteContractAssert(in_array('site', (array) $field['report_scopes'], true),
        'Site form includes a non-Site question: ' . $key);
    siteContractAssert(empty($field['derived']) && empty($field['pricing_managed'])
        && empty($field['location_field']), 'Site form includes an unwritable question: ' . $key);
}

$answers = llama_site_submission_parse_answers([
    'site_number' => '12',
    'visited_at' => '2026-11-17',
]);
siteContractAssert($answers['site_number'] === '12'
    && $answers['visited_at'] === '2026-11-17',
    'Canonical Site identity and visit date are preserved.');
siteContractAssert(llama_site_submission_parse_answers([
    'site_number' => '__LLAMA_UNANSWERED__',
]) === [], 'Unanswered must not create an authored fact.');

$invalid = static function (callable $f, string $message): void {
    try {
        $f();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('FAIL: accepted ' . $message);
};
$invalid(
    static fn () => llama_site_submission_parse_answers(['name' => 'Do not edit Place']),
    'Place name as a Site answer'
);
$invalid(
    static fn () => llama_site_submission_parse_answers(['site_number' => '1', 'invalid_key' => '2']),
    'mixed target payload'
);
$invalid(
    static fn () => llama_site_submission_photos(
        ['photos' => [['path' => '/uploads/place-submissions/12/site-photos/photo.jpg']]], 7
    ),
    'another workflow photo'
);
$invalid(
    static fn () => llama_site_submission_photos(
        ['photos' => [['path' => '/uploads/site-submissions/8/photos/photo.jpg']]], 7
    ),
    'another Site submission photo'
);
$valid = llama_site_submission_photos(
    ['photos' => [['path' => '/uploads/site-submissions/7/photos/photo.jpg']]], 7
);
siteContractAssert(count($valid) === 1, 'Owned Site photo was rejected.');

$code = (string) file_get_contents(dirname(__DIR__, 2) . '/app/site-submissions.php');
siteContractAssert(str_contains($code, 'llama_scout_report_record_approved(')
    && str_contains($code, "llama_scoped_report_save(")
    && !str_contains($code, 'llama_place_report_publish_data('),
    'Site publisher must create a Site ledger and scoped answers, never Place answers.');
siteContractAssert(str_contains($code, 'FOR UPDATE')
    && str_contains($code, 'UPDATE place_site_submissions')
    && str_contains($code, 'llama_site_creation_lock($db,$placeId)')
    && str_contains($code, 'llama_site_creation_assert_unique($db,$placeId,$siteCode'),
    'Moderation must lock the Place and run the shared Site duplicate guard.');
siteContractAssert(llama_site_creation_labels('024','Site 24') === [24=>true]
    && llama_site_creation_loop('Elk Loop') === llama_site_creation_loop('ELK'),
    'Shared guard must normalize Site number and loop aliases.');
$addPage = (string) file_get_contents(dirname(__DIR__, 2) . '/add-site.php');
$siteForm = (string) file_get_contents(dirname(__DIR__, 2) . '/partials/place-report/form.php');
$identityFields = (string) file_get_contents(dirname(__DIR__, 2)
    . '/partials/place-report/site-identity-fields.php');
$parentJs = (string) file_get_contents(dirname(__DIR__, 2) . '/js/add-site-parent-search.js');
$parentCss = (string) file_get_contents(dirname(__DIR__, 2) . '/css/site/pages/add-place.css');
siteContractAssert(!str_contains($addPage, 'Select the parent Place</h2>')
    && !str_contains($addPage, 'site-place-search')
    && !str_contains($addPage, '<select name="site_place_id"')
    && str_contains($addPage, 'parent_place_suggestions')
    && str_contains($addPage, 'llama_site_parent_place_choices'),
    'Add Site must use only the dynamic parent search, not the old introductory search form.');
siteContractAssert(str_contains($siteForm, 'require $placeReportSiteIdentityPartial')
    && str_contains($siteForm, "\$approvedKey === 'site_info'")
    && str_contains($identityFields, 'name="site_place_id"')
    && str_contains($identityFields, 'name="site_name"'),
    'Parent Place and Site name must be the first Site Info fields.');
siteContractAssert(str_contains($code, 'status IN ("active", "featured")')
    && str_contains($code, 'ORDER BY name ASC, id ASC LIMIT 6')
    && str_contains($parentJs, 'aria-activedescendant')
    && str_contains($parentCss, '.site-parent-place-results[hidden]'),
    'Search must provide alphabetically ordered eligible Places and keyboard-accessible choices.');
echo "PASS: Independent Site submission, Site Info identity fields and live Parent Place selection.\n";

$visitFacts = ['visited_at'=>'2026-11-17','visit_length_of_stay'=>'overnight',
    'visit_setup_types'=>['tent'],'site_number'=>'12'];
siteContractAssert(llama_site_submission_visit_length($visitFacts)==='overnight',
    'Required stay is preserved');
siteContractAssert(llama_site_submission_visit_length(['visit_length_of_stay'=>47])==='47',
    'An arbitrary valid numeric stay survives Site submission validation');
$invalid(static fn()=>llama_site_submission_visit_length([]),'missing visit length');
$invalid(static fn()=>llama_site_submission_visit_length(['visit_length_of_stay'=>'invalid']),'invalid visit length');
siteContractAssert(llama_site_submission_visit_length([],true)===null,'Legacy pending report may have no stay');
siteContractAssert(llama_site_submission_facts($visitFacts)===['site_number'=>'12'],
    'Personal visit metadata never becomes current Site facts');
echo "PASS: required Site visit length, legacy compatibility and visit metadata isolation.\n";

$root = dirname(__DIR__, 2);
$queue = (string) file_get_contents($root . '/admin/submissions.php');
$queueTabs = (string) file_get_contents($root . '/admin/_moderation-queue-tabs.php');
$sitePanel = (string) file_get_contents($root . '/admin/_submission-site-queue.php');
$oldPage = (string) file_get_contents($root . '/admin/site-submissions.php');
$header = (string) file_get_contents($root . '/admin/_header.php');
$overview = (string) file_get_contents($root . '/admin/moderation.php');
$resourceAdmin = (string) file_get_contents($root . '/admin/resources.php');
siteContractAssert(str_contains($queue, "['places' => 'Places', 'sites' => 'Sites', 'resources' => 'Resources']")
    && str_contains($queueTabs, 'number_format($counts[$key])')
    && str_contains($queueTabs, 'aria-current="page"')
    && str_contains($queue, '/_moderation-queue-tabs.php')
    && str_contains($queue, 'moderation_new_place_queue($db)')
    && str_contains($queue, 'llama_resource_submission_queue($db, false)')
    && str_contains($queue, 'llama_site_submission_queue($db, 100)'),
    'New Submissions exposes all three distinct queues and their counts.');
siteContractAssert(str_contains($queue, 'moderation_verify_csrf')
    && str_contains($queue, 'llama_place_report_require_rating_version_page($_POST)')
    && str_contains($queue, 'llama_site_submission_moderate(')
    && str_contains($queue, '/submissions.php?tab=sites&reviewed=1')
    && str_contains($sitePanel, 'action="/submissions.php?tab=sites#site-submission-')
    && str_contains($sitePanel, 'name="_rating_scale_version"')
    && str_contains($sitePanel, 'name="csrf_token"'),
    'Site approval retains the CSRF, rating version and redirect to the active queue.');
siteContractAssert(str_contains($header, '<span>New Submissions</span>')
    && !str_contains($overview, 'href="/site-submissions.php"')
    && str_contains($overview, '/submissions.php?tab=sites#site-submission-')
    && str_contains($oldPage, '/submissions.php?tab=sites')
    && str_contains($resourceAdmin, '/submissions.php?tab=resources&resource_review='),
    'Navigation and review returns use the unified queue.');
echo "PASS: Unified Admin submission queues and review routing.\n";

$updates = (string) file_get_contents($root . '/admin/updates.php');
$updateReview = (string) file_get_contents($root . '/admin/moderate-update.php');
$dashboard = (string) file_get_contents($root . '/admin/_dashboard.php');
siteContractAssert(str_contains($updates, "['places' => 'Places', 'sites' => 'Sites', 'resources' => 'Resources']")
    && str_contains($updates, '/_moderation-queue-tabs.php')
    && str_contains($updates, 'moderation_update_queue($db, $tab)')
    && str_contains($updates, 'llama_resource_submission_queue($db, true)')
    && str_contains($dashboard, "'update_counts' =>")
    && str_contains($header, '<span>Updates</span>'),
    'Updates uses the same three-tab layout with separate filtered queues and counts.');
siteContractAssert(str_contains($updateReview, "moderation_update_queue_details(\$item)")
    && str_contains($updateReview, "'/updates.php?tab=' . \$updateDetails['tab']")
    && str_contains($updateReview, "\$updateQueueUrl . '&approved=1'")
    && str_contains($updateReview, "\$updateQueueUrl . '&updated=1'")
    && str_contains($updateReview, "\$updateQueueUrl . '&deleted=1'")
    && str_contains($resourceAdmin, '/updates.php?tab=resources&resource_review='),
    'Place, Site and Resource review returns use their matching queue.');
echo "PASS: Unified Admin Updates tab and review routing.\n";
