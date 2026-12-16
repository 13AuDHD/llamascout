<?php

declare(strict_types=1);

// Separate process from the Site publication fixture, which stubs auth helpers.
$dsn = (string) getenv('LLAMA_SITE_SUBMISSION_TEST_DSN');
if (!preg_match('/(?:^|;)dbname=llama_site_submission_test(?:;|$)/', $dsn)) {
    throw new RuntimeException('Disposable llama_site_submission_test DSN required.');
}
$db = new PDO(
    $dsn,
    (string) getenv('LLAMA_SITE_SUBMISSION_TEST_USER'),
    (string) getenv('LLAMA_SITE_SUBMISSION_TEST_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$check = static function (bool $okay, string $message): void {
    if (!$okay) {
        throw new RuntimeException('FAIL: ' . $message);
    }
};

// Temporary tables shadow the disposable Site test database's existing tables.
require_once dirname(__DIR__, 2) . '/app/moderation.php';
$db->exec('CREATE TEMPORARY TABLE place_submissions (status VARCHAR(30))');
$db->exec('CREATE TEMPORARY TABLE place_site_submissions (status VARCHAR(30))');
$db->exec('CREATE TEMPORARY TABLE resource_submissions (status VARCHAR(30), target_resource_id BIGINT NULL)');
$db->exec("INSERT INTO place_submissions VALUES ('pending'), ('needs-changes'), ('approved'), ('rejected')");
$db->exec("INSERT INTO place_site_submissions VALUES ('pending'), ('pending'), ('pending'), ('needs-changes'), ('approved'), ('rejected')");
$db->exec("INSERT INTO resource_submissions VALUES ('pending',NULL), ('needs-changes',NULL), ('pending',99), ('needs-changes',99), ('approved',NULL)");
$submissionCounts = moderation_new_submission_counts($db);
$check($submissionCounts === ['places' => 2, 'sites' => 3, 'resources' => 2], 'Three queue counts match reviewable status and exclude Resource updates.');
$check(array_sum($submissionCounts) === 7, 'Combined submission badge includes all three queues.');
$db->exec("UPDATE place_site_submissions SET status = 'approved' WHERE status = 'pending' LIMIT 1");
$check(moderation_new_submission_counts($db)['sites'] === 2, 'Approving a Site removes it from its queue count.');
echo "PASS: Admin submission counts are separated and reflect moderation decisions.\n";

// Existing Site updates are stored in the same table as Place updates.
$db->exec('CREATE TEMPORARY TABLE places (id BIGINT PRIMARY KEY, name VARCHAR(100), slug VARCHAR(100), status VARCHAR(30))');
$db->exec('CREATE TEMPORARY TABLE users (id BIGINT PRIMARY KEY, username VARCHAR(100), display_name VARCHAR(100))');
$db->exec('CREATE TEMPORARY TABLE place_update_submissions (
    id BIGINT PRIMARY KEY, place_id BIGINT, user_id BIGINT, status VARCHAR(30),
    proposed_changes LONGTEXT, submitted_at DATETIME
)');
$db->exec("INSERT INTO places VALUES (1,'Campground','campground','active')");
$db->exec("INSERT INTO users VALUES (1,'scout','Scout')");
$site = ['__scoped_report__' => [
    'scope' => 'site', 'source' => 'campsite_record', 'id' => 51,
    'target_label' => 'Site 51', 'answers' => ['picnic_table' => true],
    'site_identity' => ['name' => 'Site 51A'],
]];
$oldSite = ['__scoped_report__' => ['scope' => 'site', 'source' => 'map_feature',
    'id' => 42, 'field_key' => 'shade', 'value' => true]];
$area = ['__scoped_report__' => ['scope' => 'area', 'source' => 'map_feature',
    'id' => 21, 'target_label' => 'Legacy Area', 'answers' => ['example' => true]]];
$insert = $db->prepare("INSERT INTO place_update_submissions VALUES (?,1,1,?,?, '2026-12-16 12:00:00')");
foreach ([
    [1,'pending',['name'=>'New campground name']],
    [2,'needs-changes',['description'=>'New description']],
    [3,'pending',$site],
    [4,'needs-changes',$oldSite],
    [5,'pending',$area],
    [6,'pending','invalid JSON'],
    [7,'approved',$site],
    [8,'rejected',['name'=>'Rejected']],
    [9,'pending',['__scoped_report__'=>['scope'=>'SITE']]],
] as [$id,$status,$payload]) {
    $insert->execute([$id,$status,is_array($payload) ? json_encode($payload, JSON_THROW_ON_ERROR) : $payload]);
}
$counts = moderation_update_counts($db);
$check($counts === ['places' => 5, 'sites' => 2, 'resources' => 2],
    'Updates count scopes, excludes reviewed records and counts only Resource updates.');
$placeRows = moderation_update_queue($db, 'places');
$siteRows = moderation_update_queue($db, 'sites');
$check(array_map('intval', array_column($placeRows, 'id')) === [1,2,5,6,9], 'Place tab retains ordinary, malformed and legacy Area rows.');
$check(array_map('intval', array_column($siteRows, 'id')) === [3,4], 'Site tab selects both canonical Site and legacy single-answer Site payloads.');
$check(moderation_update_queue_details($siteRows[0]) === [
    'tab'=>'sites','type'=>'Site Update','target_label'=>'Site 51','change_count'=>2
], 'Site card shows saved target label and counts answers plus identity corrections.');
$check(moderation_update_queue_details($siteRows[1])['change_count'] === 1
    && moderation_update_queue_details($siteRows[1])['target_label'] === 'Site #42',
    'Legacy Site update shows one field and a target fallback.');
$check(moderation_update_queue_details($placeRows[2])['type'] === 'Legacy Area Update'
    && moderation_update_queue_details($placeRows[2])['tab'] === 'places', 'Legacy Area remains visible and accurately labelled.');
$check(moderation_update_queue_details(['is_resource'=>1])['tab'] === 'resources', 'Resource returns to its separate tab.');
$db->exec("UPDATE place_update_submissions SET status='approved' WHERE id=3");
$check(moderation_update_counts($db)['sites'] === 1
    && count(moderation_update_queue($db, 'sites')) === 1, 'Reviewed Site update disappears from count and tab.');
// Render the actual shared tab partial and verify counts and active navigation.
$adminUser = ['id'=>1];
$tabs = ['places'=>'Places','sites'=>'Sites','resources'=>'Resources'];
$tab = 'sites';
$queuePath = '/updates.php';
$queueLabel = 'Update queues';
ob_start();
require dirname(__DIR__, 2) . '/admin/_moderation-queue-tabs.php';
$html = ob_get_clean();
$check(str_contains($html, '/updates.php?tab=sites') && str_contains($html, 'data-submission-tab="sites"')
    && substr_count($html, 'aria-current="page"') === 1 && substr_count($html, '<strong>') === 3,
    'Shared tabs render all counts and exactly one active tab.');
echo "PASS: Existing Site updates are separated into the proper queue with matching counts and review links.\n";
