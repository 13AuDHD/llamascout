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
