<?php

declare(strict_types=1);

/**
 * Real MariaDB 10.11 integration for the proposed Resource Scout Report ledger.
 * It refuses ANY non-disposable database. This test never touches production.
 */
$dsn = (string) getenv('LLAMA_RESOURCE_LEDGER_TEST_DSN');
if (!preg_match('/(?:^|;)dbname=llama_resource_ledger_test(?:;|$)/', $dsn)) {
    throw new RuntimeException('Disposable llama_resource_ledger_test DSN required.');
}
$db = new PDO(
    $dsn,
    (string) getenv('LLAMA_RESOURCE_LEDGER_TEST_USER'),
    (string) getenv('LLAMA_RESOURCE_LEDGER_TEST_PASSWORD'),
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);
require_once dirname(__DIR__, 2) . '/app/resource-report-history-candidate.php';
require_once dirname(__DIR__, 2) . '/app/resource-report-history-writer.php';

$check = static function (bool $condition, string $why): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $why);
    }
};
$reject = static function (callable $operation, string $why) use ($check): void {
    try {
        $operation();
    } catch (PDOException) {
        return;
    }
    $check(false, $why);
};
$apply = static function (string $path) use ($db): void {
    $sql = (string) file_get_contents($path);
    // Single-statement triggers in this proposed schema intentionally avoid
    // DELIMITER and BEGIN/END, which also makes phpMyAdmin paste straightforward.
    foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [] as $statement) {
        if (trim($statement) !== '') {
            $db->exec($statement);
        }
    }
};

$root = dirname(__DIR__, 2);
$db->exec('CREATE TABLE points_ledger (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
    points INT NOT NULL, source_type VARCHAR(50) NOT NULL, source_id BIGINT UNSIGNED NULL,
    contribution_id BIGINT UNSIGNED NULL, reason VARCHAR(500) NOT NULL, awarded_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB');

$apply($root . '/tools/migrations/20261101_v3_003_resources.sql');
$apply($root . '/tools/migrations/20261108_resource_submissions.sql');
$apply($root . '/tools/migrations/20261115_facility_parent_place.sql');
$apply($root . '/tools/migrations/20261115_resource_facility_experience.sql');
$db->exec('CREATE TABLE places (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
$db->exec('INSERT INTO places (id) VALUES (42)');
// A sentinel in the old Place/Site/Area ledger verifies the new migration
// and test never mutate the existing reporting subsystem.
$db->exec('CREATE TABLE scout_reports (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
$db->exec('INSERT INTO scout_reports (id) VALUES (1)');
$migration = $root . '/tools/migrations/20261118_resource_scout_report_ledger.sql';
$apply($migration);
$apply($migration); // No duplicate tables/triggers on rerun.

require_once $root . '/app/resource-ledger-readiness.php';
$beforeReadyCounts = (int) $db->query('SELECT COUNT(*) FROM resource_scout_reports')->fetchColumn();
$installation = llama_resource_ledger_readiness($db);
$check($installation['schema_ready']
    && $installation['status'] === 'schema_verified'
    && count($installation['checks']) === 10
    && $installation['activation_approved'] === false
    && $installation['flags']['history_writes_enabled'] === false
    && $installation['flags']['current_reads_enabled'] === false,
    'Read-only readiness must verify all six tables, triggers, keys, indexes '
    . 'and constraints without claiming activation or enabling flags.');
$check($installation['counts']['resource_scout_reports'] === 0
    && $installation['integrity']['current_answer_foreign_target'] === 0
    && $installation['integrity']['current_answer_wrong_kind'] === 0
    && (int) $db->query('SELECT COUNT(*) FROM resource_scout_reports')->fetchColumn()
        === $beforeReadyCounts,
    'Inspecting a new installed schema must be read-only and have zero history.');
$adminReadiness = (string) file_get_contents($root . '/admin/resource-ledger-readiness.php');
$resourcesAdmin = (string) file_get_contents($root . '/admin/resources.php');
$check(str_contains($adminReadiness, 'moderation_require_admin()')
    && str_contains($adminReadiness, 'llama_resource_ledger_readiness(db())')
    && !str_contains($adminReadiness, 'LLAMA_RESOURCE_HISTORY_WRITES_ENABLED=1'),
    'Only authenticated Admins can inspect the schema, and no UI path enables history.');
$check(!str_contains($resourcesAdmin, 'resource-ledger-readiness.php'),
    'The retired readiness link must not appear in the Resource inventory or editor.');

$tables = [
    'resource_scout_report_schemas', 'resource_scout_reports',
    'resource_scout_report_answers', 'resource_scout_report_events',
    'resource_scout_report_photos', 'resource_scout_current_answers',
];
$existingTables = $db->query(
    "SELECT table_name FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_name LIKE 'resource_scout_%'"
)->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $name) {
    $check(in_array($name, $existingTables, true),
        'Proposed Resource ledger table is missing: ' . $name);
}
$triggerCount = (int) $db->query(
    "SELECT COUNT(*) FROM information_schema.triggers
     WHERE trigger_schema = DATABASE()
       AND trigger_name LIKE 'rs_%_immutable_%'"
)->fetchColumn();
$check($triggerCount === 10,
    'Exactly ten immutable UPDATE/DELETE triggers are required, not duplicates.');

$db->exec(
    "INSERT INTO resources
        (resource_type,name,latitude,longitude,status)
     VALUES ('restroom_facility','Standalone Resource',37.1,-107.2,'available'),
            ('restroom_facility','Linked Facility',37.2,-107.3,'available')"
);
$db->exec(
    "INSERT INTO resource_submissions
        (submitted_by,name,form_data,status)
     VALUES (7,'Standalone Resource','{}','approved'),
            (7,'Linked Facility','{}','approved')"
);

$schema = llama_resource_history_candidate_schema();
$insertSchema = $db->prepare(
    'INSERT INTO resource_scout_report_schemas (schema_version, definition_json) VALUES (?, ?)'
);
$insertSchema->execute([$schema['schema_version'], $schema['definition_json']]);

$insertReport = $db->prepare(
    'INSERT INTO resource_scout_reports
        (resource_id,target_kind,parent_place_id,submission_id,logical_report_key,
         contributor_id,role_at_submission,submitted_at,reviewed_by,reviewed_at,
         schema_version,client_submission_key,content_sha256)
     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)'
);
$writeReport = static function (
    int $resourceId,
    string $kind,
    ?int $parentId,
    int $submissionId
) use ($insertReport, $db, $schema): int {
    $client = 'submission:' . $submissionId . ':' . $kind . ':resource_record:' . $resourceId;
    $insertReport->execute([
        $resourceId, $kind, $parentId, $submissionId,
        'resource-submission:' . $submissionId . ':' . $kind . ':resource_record:' . $resourceId,
        7, 'scout', '2026-11-18 11:00:00', 8, '2026-11-18 12:00:00',
        $schema['schema_version'], $client, hash('sha256', $client),
    ]);
    return (int) $db->lastInsertId();
};

$resourceReport = $writeReport(1, 'resource', null, 1);
$facilityReport = $writeReport(2, 'facility', 42, 2);
$check($resourceReport > 0 && $facilityReport > $resourceReport,
    'Both standalone Resource and linked Facility must have distinct report identities.');

$reject(static fn () => $writeReport(1, 'facility', null, 1),
    'A Facility must require a parent Place snapshot.');
$reject(static fn () => $writeReport(1, 'resource', 42, 1),
    'A standalone Resource cannot pretend to have a parent Place.');
$reject(static fn () => $writeReport(1, 'area', null, 1),
    'Mapped Area cannot enter Resource-backed Facility history.');
$reject(static fn () => $writeReport(1, 'resource', null, 1),
    'The same Resource submission must never be recorded twice.');
$reject(static fn () => $writeReport(999, 'resource', null, 1),
    'A Resource report must point at an existing Resource record.');

$insertAnswer = $db->prepare(
    'INSERT INTO resource_scout_report_answers
        (report_id,service_type,group_key,question_key,canonical_question_key,
         answer_state,value_json,legacy_value_json)
     VALUES (?,?,?,?,?,?,?,?)'
);
$insertAnswer->execute([
    $resourceReport,'toilet','men','facility_cleanliness','facility_cleanliness',
    'answered','"3"','"3"',
]);
$insertAnswer->execute([
    $resourceReport,'toilet','women','facility_cleanliness','facility_cleanliness',
    'answered','"5"','"5"',
]);
$insertAnswer->execute([
    $resourceReport,'toilet','all_gender','facility_cleanliness','facility_cleanliness',
    'unknown','null','"unknown"',
]);
$insertAnswer->execute([
    $resourceReport,'fuel','general','service_fuel_grades',null,
    'answered','["diesel","85"]','["diesel","85"]',
]);
$insertAnswer->execute([
    $facilityReport,'toilet','men','facility_cleanliness','facility_cleanliness',
    'answered','"2"','"2"',
]);
$check((int) $db->query('SELECT COUNT(*) FROM resource_scout_report_answers')->fetchColumn() === 5,
    'Repeat question IDs across restroom groups and Resource/Facility must remain separate.');

$reject(static fn () => $insertAnswer->execute([
    $resourceReport,'toilet','men','facility_cleanliness','facility_cleanliness',
    'answered','"4"','"4"',
]), 'The exact same answer occurrence cannot be inserted twice.');
$reject(static fn () => $insertAnswer->execute([
    $resourceReport,'toilet','men','facility_soap','facility_soap',
    'unanswered','null','null',
]), 'Unanswered belongs to the mutable current view, not immutable history.');

$read = $db->query(
    "SELECT group_key,value_json FROM resource_scout_report_answers
     WHERE report_id = $resourceReport
       AND service_type = 'toilet' AND question_key = 'facility_cleanliness'
     ORDER BY group_key"
)->fetchAll(PDO::FETCH_ASSOC);
$found = [];
foreach ($read as $record) {
    $found[$record['group_key']] = json_decode((string) $record['value_json'], true);
}
$check($found === ['all_gender' => null, 'men' => '3', 'women' => '5'],
    'Repeated restroom observations and Unknown must be preserved separately.');

$db->prepare(
    'INSERT INTO resource_scout_report_events
        (report_id,event_type,actor_user_id,reason,metadata_json)
     VALUES (?, ?, ?, ?, ?)'
)->execute([$resourceReport,'approved',8,'Verified','{}']);
$db->prepare(
    'INSERT INTO resource_scout_report_photos
        (report_id,photo_path,photo_path_sha256,sort_order,photo_snapshot_json)
     VALUES (?,?,?,?,?)'
)->execute([$resourceReport,'/uploads/resources/1/photos/test.jpg',str_repeat('f', 64),0,'{}']);

$immutables = [
    ['resource_scout_report_schemas', 'schema_version'],
    ['resource_scout_reports', 'id'],
    ['resource_scout_report_answers', 'id'],
    ['resource_scout_report_events', 'id'],
    ['resource_scout_report_photos', 'id'],
];
foreach ($immutables as [$table, $key]) {
    $reject(
        static fn () => $db->exec("UPDATE $table SET $key = $key LIMIT 1"),
        'Immutable UPDATE trigger must prevent editing ' . $table
    );
    $reject(
        static fn () => $db->exec("DELETE FROM $table LIMIT 1"),
        'Immutable DELETE trigger must prevent deleting ' . $table
    );
}

$upsert = $db->prepare(
    'INSERT INTO resource_scout_current_answers
        (resource_id,target_kind,service_type,group_key,question_key,
         answer_state,value_json,source_report_id)
     VALUES (?,?,?,?,?,?,?,?)'
);
$upsert->execute([
    1,'resource','toilet','men','facility_cleanliness','answered','"3"',$resourceReport,
]);
$upsert->execute([
    2,'facility','toilet','men','facility_cleanliness','answered','"2"',$facilityReport,
]);
$upsert->execute([
    1,'resource','toilet','all_gender','facility_cleanliness','unknown','null',$resourceReport,
]);
$db->exec(
    "UPDATE resource_scout_current_answers
     SET answer_state='unanswered',value_json='null',row_version=row_version + 1
     WHERE resource_id=1 AND group_key='men'"
);
$check(
    (int) $db->query(
        "SELECT row_version FROM resource_scout_current_answers
         WHERE resource_id=1 AND group_key='men'"
    )->fetchColumn() === 2,
    'Mutable Resource current answer must support versioned edits and tombstones.'
);
$check(
    (string) $db->query(
        "SELECT answer_state FROM resource_scout_current_answers
         WHERE resource_id=2 AND group_key='men'"
    )->fetchColumn() === 'answered',
    'Changing Resource current answers must not change linked Facility answers.'
);
$reject(static fn () => $upsert->execute([
    1,'resource','toilet','men','facility_cleanliness','answered','"4"',$resourceReport,
]), 'A current answer occurrence must be unique by Resource/Service/group/question.');

$check((int) $db->query('SELECT COUNT(*) FROM scout_reports')->fetchColumn() === 1,
    'Existing Place/Site/Area report ledger must never be touched by this test.');

echo "PASS: MariaDB Resource/Facility schema, one-target identity, composite answers, immutability, idempotency and current states.\n";

// ---- The guarded production-shaped history writer stays DISCONNECTED from
// llama_resource_review() until the migration is manually installed and
// deployed. Exercise it here against this disposable MariaDB only.
$db->exec(
    "INSERT INTO resources
        (resource_type,name,latitude,longitude,status,parent_place_id,
         created_by,experience_json)
     VALUES ('restroom_facility','Reviewed Rest Stop',37.4,-107.5,'available',
             NULL,7,
             '{\"toilet\":{\"men\":{\"facility_cleanliness\":\"3\"},
                          \"women\":{\"facility_cleanliness\":\"5\"}},
               \"fuel\":{\"general\":{\"service_fuel_grades\":[\"diesel\"],
                                    \"service_fuel_pumps\":\"0\"}}}'),
            ('restroom_facility','Reviewed Camp Facility',37.5,-107.6,'available',
             42,7,
             '{\"toilet\":{\"men\":{\"facility_cleanliness\":\"2\"},
                          \"women\":{\"facility_cleanliness\":\"4\"}}}')"
);
$db->exec(
    "INSERT INTO resource_services (resource_id,service_type,status)
     VALUES (3,'toilet','available'),(3,'fuel','available'),(4,'toilet','available')"
);
$db->exec(
    "INSERT INTO resource_submissions
        (submitted_by,name,target_resource_id,form_data,status)
     VALUES (7,'Reviewed Rest Stop',NULL,'{}','pending'),
            (7,'Reviewed Camp Facility',NULL,'{}','pending')"
);

$writerFile = $root . '/app/resource-report-history-writer.php';
$writerSource = (string) file_get_contents($writerFile);
$reviewSource = (string) file_get_contents($root . '/app/resource-submissions.php');
$check(str_contains($reviewSource, 'if (llama_resource_ledger_writer_enabled())')
    && str_contains($reviewSource, 'llama_resource_ledger_record_approved(')
    && str_contains($reviewSource, '$selectedPhotos,')
    && str_contains($reviewSource, '$copiedPhotoPaths')
    && strpos($reviewSource, 'llama_resource_ledger_record_approved(')
        < strpos($reviewSource, '$db->commit();', strpos($reviewSource, 'function llama_resource_review(')),
    'History must run only when enabled, after trusted photos and before moderation commit.');

$photoDir = $root . '/uploads/resources/3';
if (!is_dir($photoDir) && !mkdir($photoDir, 0755, true) && !is_dir($photoDir)) {
    throw new RuntimeException('Could not create disposable photo evidence directory.');
}
$path = '/uploads/resources/3/history-writer-test.png';
$absolute = $root . $path;
file_put_contents($absolute, base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9boWfrAAAAAASUVORK5CYII='
));
$submittedPhoto = [
    'path' => '/uploads/resource-submissions/3/historical-evidence.png',
    'alt' => 'Reviewed restroom',
];

$disabled = false;
try {
    llama_resource_ledger_record_approved($db, 3, 3, 8, 'Verified');
} catch (RuntimeException $error) {
    $disabled = str_contains($error->getMessage(), 'disabled');
}
$check($disabled, 'Without the explicit release flag, production-shaped writes must fail closed.');

putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED=1');
$noTransaction = false;
try {
    llama_resource_ledger_record_approved($db, 3, 3, 8, 'Verified');
} catch (RuntimeException $error) {
    $noTransaction = str_contains($error->getMessage(), 'transaction');
}
$check($noTransaction, 'Writer must require caller-owned Resource moderation transaction.');

$db->beginTransaction();
$rolledBack = llama_resource_ledger_record_approved(
    $db, 3, 3, 8, 'Verified', [$submittedPhoto], [$path]
);
$check($rolledBack > 0, 'Writer must stage history in the current transaction.');
$db->rollBack();
$check((int) $db->query(
    'SELECT COUNT(*) FROM resource_scout_reports WHERE resource_id=3'
)->fetchColumn() === 0, 'Rolling back moderation must also remove the immutable report.');

$db->beginTransaction();
$reportOne = llama_resource_ledger_record_approved(
    $db, 3, 3, 8, 'Verified', [$submittedPhoto], [$path]
);
$retry = llama_resource_ledger_record_approved(
    $db, 3, 3, 8, 'Verified', [$submittedPhoto], [$path]
);
$check($retry === $reportOne, 'Same submission and content must return the same report.');
$reportTwo = llama_resource_ledger_record_approved(
    $db, 4, 4, 8, 'Verified Facility'
);
$db->commit();

// Every direct-writer approval stages current answers in the very same
// transaction. A retry of the same submission must not advance row versions.
$currentGet = static function (
    int $resourceId, string $service, string $group, string $key
) use ($db): ?array {
    $stmt = $db->prepare(
        'SELECT target_kind, answer_state, value_json, source_report_id,
                row_version
         FROM resource_scout_current_answers
         WHERE resource_id = ? AND service_type = ?
           AND group_key = ? AND question_key = ?'
    );
    $stmt->execute([$resourceId, $service, $group, $key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
};
$menCurrent = $currentGet(3, 'toilet', 'men', 'facility_cleanliness');
$womenCurrent = $currentGet(3, 'toilet', 'women', 'facility_cleanliness');
$facilityCurrent = $currentGet(4, 'toilet', 'men', 'facility_cleanliness');
$fuelCurrent = $currentGet(3, 'fuel', 'general', 'service_fuel_pumps');
$check($menCurrent !== null
    && $menCurrent['answer_state'] === 'answered'
    && $menCurrent['value_json'] === '"3"'
    && (int) $menCurrent['source_report_id'] === $reportOne
    && (int) $menCurrent['row_version'] === 1
    && $womenCurrent['value_json'] === '"5"'
    && $facilityCurrent['target_kind'] === 'facility'
    && (int) $facilityCurrent['source_report_id'] === $reportTwo
    && $fuelCurrent['value_json'] === '"0"',
    'Initial current projection must preserve No/zero/restroom groups and separate Facility provenance.');
$check((int) $db->query(
    'SELECT COUNT(*) FROM resource_scout_current_answers WHERE resource_id=3'
)->fetchColumn() === 4,
    'Resource 3 must have exactly four current answers after first approval.');
$check($reportTwo > $reportOne, 'Facility report must have a distinct identity.');

$rows = $db->query(
    'SELECT id,resource_id,target_kind,parent_place_id,revision_number,
            prior_report_id,visit_date,role_at_submission
     FROM resource_scout_reports WHERE resource_id IN (3,4) ORDER BY id'
)->fetchAll(PDO::FETCH_ASSOC);
$check(count($rows) === 2
    && $rows[0]['target_kind'] === 'resource'
    && $rows[0]['parent_place_id'] === null
    && $rows[1]['target_kind'] === 'facility'
    && (int) $rows[1]['parent_place_id'] === 42
    && $rows[0]['visit_date'] === null
    && $rows[0]['role_at_submission'] === 'not_recorded',
    'Standalone Resource and linked Facility identities/provenance must remain accurate.');
$check((int) $db->query(
    'SELECT COUNT(*) FROM resource_scout_report_answers
     WHERE report_id IN (' . $reportOne . ',' . $reportTwo . ')'
)->fetchColumn() === 6,
    'Writer must preserve four Resource and two Facility compound question instances.');
$check((int) $db->query(
    'SELECT COUNT(*) FROM resource_scout_report_photos WHERE report_id = ' . $reportOne
)->fetchColumn() === 1, 'Reviewed permanent photo must become immutable hash evidence.');
$fileHash = (string) $db->query(
    'SELECT JSON_UNQUOTE(JSON_EXTRACT(photo_snapshot_json,"$.file_sha256"))
     FROM resource_scout_report_photos WHERE report_id = ' . $reportOne
)->fetchColumn();
$check($fileHash === hash_file('sha256', $absolute),
    'Immutable photo evidence must hash the actual permanent file.');

$db->exec(
    "INSERT INTO resource_submissions
        (submitted_by,name,target_resource_id,form_data,status)
     VALUES (7,'Review Updated Rest Stop',3,'{}','pending'),
            (7,'Wrong Target Test',4,'{}','pending'),
            (7,'Retired Service Test',3,'{}','pending')"
);
$db->beginTransaction();
$wrongTarget = false;
try {
    llama_resource_ledger_record_approved($db, 3, 6, 8, 'Wrong Resource');
} catch (InvalidArgumentException) {
    $wrongTarget = true;
}
$check($wrongTarget,
    'An update to Facility 4 must not publish into Resource 3 even with the same contributor.');
$db->commit();

$db->exec(
    "UPDATE resources SET experience_json =
     '{\"toilet\":{\"men\":{\"facility_cleanliness\":\"4\"},
                  \"women\":{\"facility_cleanliness\":\"5\"}},
       \"fuel\":{\"general\":{\"service_fuel_grades\":[\"diesel\"],
                            \"service_fuel_pumps\":\"0\"}}}'
     WHERE id = 3"
);
$db->beginTransaction();
$revisionTwo = llama_resource_ledger_record_approved($db, 3, 5, 8, 'Updated');
$db->commit();
$chain = $db->query(
    'SELECT revision_number,prior_report_id FROM resource_scout_reports
     WHERE id=' . $revisionTwo
)->fetch(PDO::FETCH_ASSOC);
$check((int) $chain['revision_number'] === 2
    && (int) $chain['prior_report_id'] === $reportOne,
    'New Resource approvals must append revision 2 with a link to revision 1.');
$check((string) $db->query(
    'SELECT value_json FROM resource_scout_report_answers
     WHERE report_id=' . $reportOne . "
       AND service_type='toilet' AND group_key='men' AND question_key='facility_cleanliness'"
)->fetchColumn() === '"3"',
    'A later update must not rewrite the original Resource evidence.');
$changedCurrent = $currentGet(3, 'toilet', 'men', 'facility_cleanliness');
$unchangedCurrent = $currentGet(3, 'toilet', 'women', 'facility_cleanliness');
$unchangedFuel = $currentGet(3, 'fuel', 'general', 'service_fuel_pumps');
$check($changedCurrent['value_json'] === '"4"'
    && $changedCurrent['answer_state'] === 'answered'
    && (int) $changedCurrent['row_version'] === 2
    && (int) $changedCurrent['source_report_id'] === $revisionTwo,
    'Changed answers advance only their own current-answer version and provenance.');
$check((int) $unchangedCurrent['row_version'] === 1
    && (int) $unchangedCurrent['source_report_id'] === $reportOne
    && (int) $unchangedFuel['source_report_id'] === $reportOne,
    'Unchanged answers retain their original approved evidence and version.');

$db->exec(
    "UPDATE resources SET experience_json =
     '{\"toilet\":{\"men\":{\"facility_cleanliness\":\"4\"}},
       \"ice\":{\"general\":{\"service_ice_types\":[\"cubed\"]}}}'
     WHERE id = 3"
);
$db->beginTransaction();
$unmappedRejected = false;
try {
    llama_resource_ledger_record_approved($db, 3, 7, 8, 'Retired ice');
} catch (InvalidArgumentException) {
    $unmappedRejected = true;
}
$check($unmappedRejected,
    'Inactive or unexpected Service observations must not enter immutable history.');
$db->RollBack();

$check((int) $db->query(
    'SELECT COUNT(*) FROM resource_scout_current_answers'
)->fetchColumn() === 9,
    'Approved Resource and Facility history must synchronize six target-local current answers.');

// Clearing a whole Service or individual question must create Unanswered
// tombstones, never Unknown or No. New explicit No/zero/Unknown values remain
// real answers. This fourth (third Resource) report leaves history untouched.
$db->exec(
    "UPDATE resource_services SET is_active=0
     WHERE resource_id=3 AND service_type='fuel'"
);
$db->exec(
    "UPDATE resources SET experience_json =
     '{\"toilet\":{\"men\":{\"facility_cleanliness\":\"unknown\",
                           \"facility_soap\":\"no\"},
                   \"all_gender\":{\"facility_cleanliness\":\"0\"}}}'
     WHERE id=3"
);
$db->exec(
    "INSERT INTO resource_submissions
        (submitted_by,name,target_resource_id,form_data,status)
     VALUES (7,'Clear fuel and update restroom',3,'{}','pending')"
);
$clearSubmissionId = (int) $db->lastInsertId();
$db->beginTransaction();
$clearedReport = llama_resource_ledger_record_approved(
    $db, 3, $clearSubmissionId, 8, 'Cleared Fuel and updated restroom'
);
$db->commit();
$clearedMen = $currentGet(3, 'toilet', 'men', 'facility_cleanliness');
$clearedWomen = $currentGet(3, 'toilet', 'women', 'facility_cleanliness');
$clearedFuel = $currentGet(3, 'fuel', 'general', 'service_fuel_grades');
$clearedPumps = $currentGet(3, 'fuel', 'general', 'service_fuel_pumps');
$explicitNo = $currentGet(3, 'toilet', 'men', 'facility_soap');
$explicitZero = $currentGet(3, 'toilet', 'all_gender', 'facility_cleanliness');
$check($clearedMen['answer_state'] === 'unknown'
    && $clearedMen['value_json'] === 'null'
    && (int) $clearedMen['row_version'] === 3
    && (int) $clearedMen['source_report_id'] === $clearedReport,
    'An explicit Unknown must become a distinct current state, not unanswered.');
$check($explicitNo['answer_state'] === 'answered'
    && $explicitNo['value_json'] === '"no"'
    && $explicitZero['answer_state'] === 'answered'
    && $explicitZero['value_json'] === '"0"',
    'Explicit No and zero must remain answered, not cleared.');
foreach ([$clearedWomen, $clearedFuel, $clearedPumps] as $cleared) {
    $check($cleared['answer_state'] === 'unanswered'
        && $cleared['value_json'] === 'null'
        && (int) $cleared['row_version'] === 2
        && (int) $cleared['source_report_id'] === $clearedReport,
        'Removed Service/question answers must have source-linked Unanswered tombstones.');
}
$check((int) $db->query(
    'SELECT COUNT(*) FROM resource_scout_current_answers WHERE resource_id=3'
)->fetchColumn() === 6,
    'Existing answer identities must survive clears and two new observations.');
$check((int) $db->query(
    'SELECT COUNT(*) FROM resource_scout_current_answers'
)->fetchColumn() === 11,
    'Current projection must retain cross-target evidence, tombstones, and new observations.');
$check($currentGet(4, 'toilet', 'men', 'facility_cleanliness')['value_json'] === '"2"'
    && (int) $currentGet(4, 'toilet', 'men', 'facility_cleanliness')['row_version'] === 1,
    'Updating Resource 3 must not change Resource-backed Facility 4.');

// Simulate a corrupt current-answer provenance row in the *same* transaction
// as a new report. Projection must reject the wrong target and the caller
// must be able to roll back both report and current-answer changes.
$db->exec(
    "INSERT INTO resource_submissions
        (submitted_by,name,target_resource_id,form_data,status)
     VALUES (7,'Corrupt evidence test',3,'{}','pending')"
);
$badSubmission = (int) $db->lastInsertId();
$db->beginTransaction();
$db->prepare(
    'UPDATE resource_scout_current_answers SET source_report_id = ?
     WHERE resource_id=3 AND service_type = ? AND group_key = ?
       AND question_key = ?'
)->execute([$reportTwo, 'toilet', 'men', 'facility_cleanliness']);
$badEvidenceRejected = false;
try {
    llama_resource_ledger_record_approved($db, 3, $badSubmission, 8, 'Not acceptable');
} catch (RuntimeException $error) {
    $badEvidenceRejected = str_contains(
        $error->getMessage(), 'history from another target'
    );
}
$check($badEvidenceRejected,
    'Current projection must reject provenance belonging to another Resource/Facility.');
$db->rollBack();
$check($currentGet(3, 'toilet', 'men', 'facility_cleanliness')['source_report_id']
    == $clearedReport,
    'A failed projection must roll back its own attempted current-answer changes.');
$stmt = $db->prepare(
    'SELECT COUNT(*) FROM resource_scout_reports WHERE submission_id = ?'
);
$stmt->execute([$badSubmission]);
$check((int) $stmt->fetchColumn() === 0,
    'A failed current-answer projection must roll back the new immutable report.');


putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED');
@unlink($absolute);
@rmdir($photoDir);

echo "PASS: Guarded Resource and linked-Facility writer, transaction rollback, repeat submission, photos, revision chain and target isolation.\n";



// --- Exercise the ACTUAL moderator approval method with and without history.
require_once $root . '/app/resource-submissions.php';

// Older standalone Resource test migrations are upgraded only here, after
// the intentionally minimal ledger-schema smoke tests above.
$apply($root . '/tools/migrations/20261101_v3_004_resource_pages.sql');
$apply($root . '/tools/migrations/20261101_v3_005_resource_marker_service.sql');
$apply($root . '/tools/migrations/20261101_v3_006_resource_hours.sql');
$apply($root . '/tools/migrations/20261109_resource_county.sql');
$apply($root . '/tools/migrations/20261109_resource_moderation.sql');
$apply($root . '/tools/migrations/20261128_resource_access_policy.sql');
$db->exec("ALTER TABLE places ADD COLUMN status VARCHAR(32) NOT NULL DEFAULT 'active'");
// The production Place visibility rule reads type during Facility submissions.
// Only this disposable database receives the extra public campground fixture column.
$db->exec("ALTER TABLE places ADD COLUMN type VARCHAR(64) NOT NULL DEFAULT 'campground'");

$moderatedForm = static function (string $name, int $parentId = 0): array {
    return [
        'name' => $name,
        'resource_type' => 'restroom_facility',
        'parent_place_id' => $parentId ? (string) $parentId : '',
        'marker_service_type' => 'toilet',
        'coordinates' => '37.6123456, -107.7123456',
        'status' => 'available',
        'hours_mode' => '24_hours',
        'services' => [
            'toilet' => ['enabled' => '1', 'status' => 'available', 'fee_status' => 'free'],
        ],
        'experience_present' => '1',
        'experience' => ['toilet' => [
            'men' => ['facility_cleanliness' => '3', 'facility_soap' => 'no'],
            'women' => ['facility_cleanliness' => '5'],
        ]],
    ];
};
// Pending fixtures must identify their target kind before moderation,
// just as the real contributor workflow does.
$newSubmission = static function (string $name, int $parentId = 0) use ($db, $moderatedForm): int {
    $stmt = $db->prepare(
        "INSERT INTO resource_submissions
            (submitted_by,name,form_data,status)
         VALUES (7,?,?,'pending')"
    );
    $stmt->execute([$name, json_encode($moderatedForm($name, $parentId), JSON_THROW_ON_ERROR)]);
    return (int) $db->lastInsertId();
};
$findSubmittedReport = static function (int $id) use ($db): ?array {
    $stmt = $db->prepare(
        'SELECT * FROM resource_scout_reports WHERE submission_id = ?'
    );
    $stmt->execute([$id]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($result) ? $result : null;
};

$beforeResourceBadgeCount = llama_badge_user_metric_value($db, 7, 'new_resources');
$offId = $newSubmission('Legacy Approval With Feature Off');
$legacyId = llama_resource_review(
    $db, 8, $offId, $moderatedForm('Legacy Approval With Feature Off')
);
$check($legacyId > 0 && $findSubmittedReport($offId) === null,
    'Default-off must retain successful legacy moderation without writing history.');
$check((string) $db->query(
    'SELECT status FROM resource_submissions WHERE id=' . $offId
)->fetchColumn() === 'approved',
    'Default-off path must preserve existing approval status.');
$check(llama_badge_user_metric_value($db, 7, 'new_resources') === $beforeResourceBadgeCount + 1, 'An approved new Resource increments the open-to-all badge metric exactly once.');
$creditRow = $db->query("SELECT COUNT(*) AS entries, COALESCE(SUM(points),0) AS points FROM points_ledger WHERE source_type='resource_submission' AND source_id=" . (int) $offId . " AND user_id=7")->fetch();
$check((int) $creditRow['entries'] === 1 && (int) $creditRow['points'] > 0, 'Approved Resource answers receive internal points even with history disabled.');

putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED=1');
$onId = $newSubmission('Moderated Resource With History');
$onResourceId = llama_resource_review(
    $db, 8, $onId, $moderatedForm('Moderated Resource With History'), 'Approved Resource'
);
$onReport = $findSubmittedReport($onId);
$check($onResourceId > 0
    && is_array($onReport)
    && (int) $onReport['resource_id'] === $onResourceId
    && $onReport['target_kind'] === 'resource'
    && $onReport['parent_place_id'] === null,
    'Opt-in must write exactly one immutable history record for the approved Resource.');
$check((int) $db->query(
    'SELECT COUNT(*) FROM resource_scout_report_answers WHERE report_id = '
    . (int) $onReport['id']
)->fetchColumn() === 3,
    'Actual Resource approval must preserve independent restroom answers and No.');

$facilitySubmission = $newSubmission('Moderated Linked Facility With History', 42);
// The pending Facility's identity must survive attempted invalid approval.
$beforeRejectedFacility = (int) $db->query('SELECT COUNT(*) FROM resources')->fetchColumn();
$missingParentRejected = false;
try {
    llama_resource_review($db, 8, $facilitySubmission,
        $moderatedForm('Moderated Linked Facility With History'));
} catch (InvalidArgumentException $error) {
    $missingParentRejected = str_contains($error->getMessage(), 'Parent Place');
}
$check($missingParentRejected
    && (int) $db->query('SELECT COUNT(*) FROM resources')->fetchColumn() === $beforeRejectedFacility
    && $findSubmittedReport($facilitySubmission) === null
    && (string) $db->query('SELECT status FROM resource_submissions WHERE id=' . $facilitySubmission)->fetchColumn() === 'pending',
    'Facility approval without a parent must preserve pending identity and make no writes.');
$db->exec("UPDATE places SET status='archived' WHERE id=42");
$inactiveParentRejected = false;
try {
    llama_resource_review($db, 8, $facilitySubmission,
        $moderatedForm('Moderated Linked Facility With History', 42));
} catch (InvalidArgumentException $error) {
    $inactiveParentRejected = str_contains($error->getMessage(), 'Parent Place');
} finally {
    $db->exec("UPDATE places SET status='active' WHERE id=42");
}
$check($inactiveParentRejected
    && (int) $db->query('SELECT COUNT(*) FROM resources')->fetchColumn() === $beforeRejectedFacility
    && $findSubmittedReport($facilitySubmission) === null,
    'Approval must reject an archived Facility parent before publication.');
$facilityId = llama_resource_review(
    $db, 8, $facilitySubmission,
    $moderatedForm('Moderated Linked Facility With History', 42), 'Approved Facility'
);
$facilityRecord = $findSubmittedReport($facilitySubmission);
$check($facilityId > 0 && is_array($facilityRecord)
    && $facilityRecord['target_kind'] === 'facility'
    && (int) $facilityRecord['parent_place_id'] === 42
    && (int) $facilityRecord['resource_id'] === $facilityId
    && (int) $facilityRecord['resource_id'] !== $onResourceId,
    'Actual linked-Facility approval must use its own Resource ID and stored Place parent.');

$photoSubmission = $newSubmission('Moderated Photo Evidence');
$sourceDirectory = $root . '/uploads/resource-submissions/' . $photoSubmission;
if (!is_dir($sourceDirectory)
    && !mkdir($sourceDirectory, 0755, true)
    && !is_dir($sourceDirectory)) {
    throw new RuntimeException('Could not create disposable submission photo.');
}
$sourceRelative = '/uploads/resource-submissions/' . $photoSubmission . '/approved.png';
$sourceAbsolute = $root . $sourceRelative;
file_put_contents($sourceAbsolute, base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9boWfrAAAAAASUVORK5CYII='
));
$db->prepare('UPDATE resource_submissions SET form_data = ? WHERE id = ?')
    ->execute([json_encode(array_replace($moderatedForm('Moderated Photo Evidence'), ['_photos' => [
        ['path' => $sourceRelative, 'alt' => 'Moderated photo'],
    ]]), JSON_THROW_ON_ERROR), $photoSubmission]);
$photoResourceId = llama_resource_review(
    $db, 8, $photoSubmission, $moderatedForm('Moderated Photo Evidence')
);
$photoReport = $findSubmittedReport($photoSubmission);
$check($photoResourceId > 0 && is_array($photoReport),
    'Actual moderator must successfully approve a Resource with photo evidence.');
$photoQuery = $db->prepare(
    'SELECT photo_path,photo_snapshot_json
     FROM resource_scout_report_photos WHERE report_id = ?'
);
$photoQuery->execute([(int) $photoReport['id']]);
$photoRecord = $photoQuery->fetch(PDO::FETCH_ASSOC);
$check(is_array($photoRecord)
    && str_starts_with($photoRecord['photo_path'], '/uploads/resources/' . $photoResourceId . '/')
    && is_file($root . $photoRecord['photo_path']),
    'Published photo evidence must use the moderator-verified permanent Resource path.');
$photoSnapshot = json_decode((string) $photoRecord['photo_snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
$check(($photoSnapshot['file_sha256'] ?? '') === hash_file('sha256', $root . $photoRecord['photo_path'])
    && !is_file($sourceAbsolute),
    'History must hash approved gallery photo and preserve existing submission cleanup.');

$collisionId = $newSubmission('Moderation Must Roll Back');
$resourceNamesBefore = (int) $db->query(
    "SELECT COUNT(*) FROM resources WHERE name = 'Moderation Must Roll Back'"
)->fetchColumn();
$photosBefore = glob($root . '/uploads/resources/*/collision.png') ?: [];
$db->prepare(
    'INSERT INTO resource_scout_reports
        (resource_id,target_kind,parent_place_id,submission_id,logical_report_key,
         contributor_id,submitted_at,reviewed_by,reviewed_at,schema_version,
         client_submission_key,content_sha256)
     VALUES (1, "resource", NULL, ?, ?, 7, CURRENT_TIMESTAMP, 8,
             CURRENT_TIMESTAMP, ?, ?, ?)'
)->execute([
    $collisionId,
    'collision:resource-submission:' . $collisionId,
    $schema['schema_version'],
    'collision-review:' . $collisionId,
    hash('sha256', 'unrelated historical content ' . $collisionId),
]);
$failed = false;
try {
    llama_resource_review(
        $db, 8, $collisionId, $moderatedForm('Moderation Must Roll Back')
    );
} catch (RuntimeException $error) {
    $failed = str_contains($error->getMessage(), 'another Resource report');
}
$check($failed,
    'An immutable submission collision must abort the entire Resource moderation approval.');
$check((int) $db->query(
    "SELECT COUNT(*) FROM resources WHERE name = 'Moderation Must Roll Back'"
)->fetchColumn() === $resourceNamesBefore
    && (string) $db->query(
        'SELECT status FROM resource_submissions WHERE id = ' . $collisionId
    )->fetchColumn() === 'pending',
    'A ledger error must roll back the Resource record and leave the submission pending.');

$check((int) $db->query('SELECT COUNT(*) FROM scout_reports')->fetchColumn() === 1,
    'Resource moderation must never modify the legacy Place/Site/Area report ledger.');
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED');
@unlink($root . $photoRecord['photo_path']);
@rmdir(dirname($root . $photoRecord['photo_path']));

echo "PASS: Real Resource moderator respects default-off, stages opted-in Resource/Facility reports and photos atomically, and rolls back on history collision.\n";


// The isolated integration fixture has no membership/auth tables. Use the real
// Place visibility SQL as a non-member, with no contributed Place exceptions.
if (!function_exists('user_has_member_access')) {
    function user_has_member_access(?int $userId = null): bool
    {
        return false;
    }
}
if (!function_exists('user_original_contributed_place_ids')) {
    function user_original_contributed_place_ids(int $userId): array
    {
        return [];
    }
}
require_once $root . '/app/site-visibility.php';

// --- Exercise the actual contributor Add and Update submission paths.
// These tests run ONLY against the disposable llama_resource_ledger_test DB.
// Neither submission should mutate a Resource or history before moderation.
$contributorForm = $moderatedForm('Contributor Add End To End');
$resourcesBeforeSubmit = (int) $db->query('SELECT COUNT(*) FROM resources')->fetchColumn();
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED');
llama_resource_submit($db, 7, $contributorForm);
$pendingAdd = $db->prepare(
    "SELECT id, status, target_resource_id, form_data
     FROM resource_submissions WHERE name = ? ORDER BY id DESC LIMIT 1"
);
$pendingAdd->execute([$contributorForm['name']]);
$addRow = $pendingAdd->fetch(PDO::FETCH_ASSOC);
$check(is_array($addRow)
    && $addRow['status'] === 'pending'
    && $addRow['target_resource_id'] === null
    && (int) $db->query('SELECT COUNT(*) FROM resources')->fetchColumn()
        === $resourcesBeforeSubmit,
    'Real contributor Add must create only a pending submission, not an approved Resource.');
$addSubmission = (int) $addRow['id'];
$addSavedForm = json_decode((string) $addRow['form_data'], true, 512, JSON_THROW_ON_ERROR);
$check(($addSavedForm['experience']['toilet']['men']['facility_soap'] ?? null) === 'no'
    && ($addSavedForm['experience']['toilet']['women']['facility_cleanliness'] ?? null) === '5',
    'Contributor Add must persist approved scoped Experience fields, including explicit No.');

putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED=1');
$contributorResourceId = llama_resource_review(
    $db, 8, $addSubmission, $contributorForm, 'Approved contributor Add'
);
$addReport = $findSubmittedReport($addSubmission);
$check($contributorResourceId > 0 && is_array($addReport)
    && (int) $addReport['resource_id'] === $contributorResourceId
    && $addReport['target_kind'] === 'resource'
    && (int) $db->query('SELECT COUNT(*) FROM resource_scout_reports WHERE resource_id='
        . $contributorResourceId)->fetchColumn() === 1,
    'Moderating the real contributor Add must publish exactly one target and immutable report.');
$priorMen = $currentGet(
    $contributorResourceId, 'toilet', 'men', 'facility_cleanliness'
);
$priorSoap = $currentGet(
    $contributorResourceId, 'toilet', 'men', 'facility_soap'
);
$check($priorMen !== null && $priorSoap !== null
    && $priorMen['value_json'] === '"3"'
    && $priorSoap['value_json'] === '"no"',
    'Approved contributor Add must publish both initial values in typed current answers.');

$originalResource = llama_resource_active_record($db, $contributorResourceId);
$beforeUpdate = llama_resource_snapshot($originalResource);
$check($originalResource['access_policy'] === 'unknown', 'Existing Resource defaults to Unknown.');
$legacySnapshot = $originalResource;
unset($legacySnapshot['access_policy']);
$check(llama_resource_snapshot($legacySnapshot) === $beforeUpdate, 'Unknown default preserves pre-migration pending update hashes.');

$updateForm = $moderatedForm('Contributor Add End To End');
$updateForm['experience']['toilet']['men']['facility_cleanliness'] = '4';
$updateForm['access_policy'] = 'customers';
$originalSavedExperience = (string) $db->query(
    'SELECT experience_json FROM resources WHERE id=' . $contributorResourceId
)->fetchColumn();
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED');
llama_resource_submit($db, 7, $updateForm, $contributorResourceId, $beforeUpdate);
$pendingUpdate = $db->prepare(
    "SELECT id, status, target_resource_id, base_snapshot FROM resource_submissions
     WHERE target_resource_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1"
);
$pendingUpdate->execute([$contributorResourceId]);
$updateRow = $pendingUpdate->fetch(PDO::FETCH_ASSOC);
$check(is_array($updateRow)
    && (int) $updateRow['target_resource_id'] === $contributorResourceId
    && hash_equals($beforeUpdate, (string) $updateRow['base_snapshot'])
    && (string) $db->query(
        'SELECT experience_json FROM resources WHERE id=' . $contributorResourceId
    )->fetchColumn() === $originalSavedExperience,
    'Real contributor Update must remain pending and not change published answers.');
$updateSubmission = (int) $updateRow['id'];
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED=1');
$updatedId = llama_resource_review(
    $db, 8, $updateSubmission, $updateForm, 'Approved contributor Update'
);
$updateReport = $findSubmittedReport($updateSubmission);
$check(llama_resource_active_record($db, $contributorResourceId)['access_policy'] === 'customers',
    'Approved Scout update persists the Resource access policy.');
$check(llama_resource_public_view(llama_resource_active_record($db, $contributorResourceId))['access_policy'] === 'customers',
    'Public Resource projection includes approved access policy.');
$check(llama_resource_snapshot(llama_resource_active_record($db, $contributorResourceId)) !== $beforeUpdate,
    'Known access policy participates in stale update detection.');

$updatedMen = $currentGet($contributorResourceId, 'toilet', 'men', 'facility_cleanliness');
$unchangedSoap = $currentGet($contributorResourceId, 'toilet', 'men', 'facility_soap');
$unchangedWomen = $currentGet($contributorResourceId, 'toilet', 'women', 'facility_cleanliness');
$check($updatedId === $contributorResourceId
    && is_array($updateReport)
    && (int) $updateReport['revision_number'] === 2
    && (int) $updateReport['prior_report_id'] === (int) $addReport['id']
    && (int) $db->query('SELECT COUNT(*) FROM resource_scout_reports WHERE resource_id='
        . $contributorResourceId)->fetchColumn() === 2,
    'Real contributor Update must retain its exact Resource identity and immutable revision chain.');
$check($updatedMen !== null && $unchangedSoap !== null && $unchangedWomen !== null
    && $updatedMen['value_json'] === '"4"'
    && (int) $updatedMen['row_version'] === 2
    && (int) $updatedMen['source_report_id'] === (int) $updateReport['id']
    && $unchangedSoap['value_json'] === '"no"'
    && (int) $unchangedSoap['row_version'] === 1
    && (int) $unchangedSoap['source_report_id'] === (int) $addReport['id']
    && $unchangedWomen['value_json'] === '"5"'
    && (int) $unchangedWomen['row_version'] === 1,
    'Changed-only contributor revisions must preserve unchanged No, provenance and answer versions.');
$check((int) $db->query('SELECT COUNT(*) FROM scout_reports')->fetchColumn() === 1,
    'Contributor Resource Add/Update must never modify Place/Site/Area history.');
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED');
echo "PASS: Actual contributor Resource Add/Update submissions remain pending until moderation, then publish exactly one target, changed-only versions and immutable provenance.\n";

// --- Exercise real linked-Facility contributor Add/Update through moderation.
// A Facility is a Resource with a verified parent Place; it must never be
// confused with historical mapped Area/Facility targets.
$linkedPlaceBefore = $db->query(
    'SELECT id, status, type FROM places WHERE id=42'
)->fetch(PDO::FETCH_ASSOC);
$mappedReportsBefore = (int) $db->query('SELECT COUNT(*) FROM scout_reports')->fetchColumn();
$siblingExperienceBefore = (string) $db->query(
    'SELECT experience_json FROM resources WHERE id=' . $facilityId
)->fetchColumn();
$linkedAdd = $moderatedForm('Contributor Linked Facility End To End', 42);
$beforeLinkedCount = (int) $db->query('SELECT COUNT(*) FROM resources')->fetchColumn();
llama_resource_submit($db, 7, $linkedAdd);
$linkedPendingQuery = $db->prepare(
    "SELECT id,status,target_resource_id,form_data
     FROM resource_submissions WHERE name=? ORDER BY id DESC LIMIT 1"
);
$linkedPendingQuery->execute([$linkedAdd['name']]);
$linkedPending = $linkedPendingQuery->fetch(PDO::FETCH_ASSOC);
$check(is_array($linkedPending)
    && $linkedPending['status'] === 'pending'
    && $linkedPending['target_resource_id'] === null
    && (int) $db->query('SELECT COUNT(*) FROM resources')->fetchColumn()
        === $beforeLinkedCount,
    'Contributor Facility Add must create only a pending contribution, not modify Place/Resource.');
$linkedAddId = (int) $linkedPending['id'];
$linkedSubmitted = json_decode((string) $linkedPending['form_data'], true, 512, JSON_THROW_ON_ERROR);
$check((string) ($linkedSubmitted['parent_place_id'] ?? '') === '42'
    && ($linkedSubmitted['experience']['toilet']['men']['facility_soap'] ?? null) === 'no',
    'Contributor Facility Add must retain parent ID and independent Experience answers.');

putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED=1');
$linkedResourceId = llama_resource_review(
    $db, 8, $linkedAddId, $linkedAdd, 'Approved linked Facility Add'
);
$linkedReport1 = $findSubmittedReport($linkedAddId);
$linkedRecord = llama_resource_active_record($db, $linkedResourceId);
$check($linkedResourceId > 0
    && is_array($linkedReport1)
    && $linkedReport1['target_kind'] === 'facility'
    && (int) $linkedReport1['resource_id'] === $linkedResourceId
    && (int) $linkedReport1['parent_place_id'] === 42
    && (int) ($linkedRecord['parent_place_id'] ?? 0) === 42
    && $linkedResourceId !== $facilityId,
    'Moderated linked Facility Add must publish exactly one distinct Resource-backed Facility.');
$linkedMen1 = $currentGet($linkedResourceId, 'toilet', 'men', 'facility_cleanliness');
$linkedSoap1 = $currentGet($linkedResourceId, 'toilet', 'men', 'facility_soap');
$check($linkedMen1 !== null && $linkedSoap1 !== null
    && $linkedMen1['value_json'] === '"3"'
    && $linkedSoap1['value_json'] === '"no"'
    && (int) $linkedSoap1['source_report_id'] === (int) $linkedReport1['id'],
    'Linked Facility approval must preserve typed original Experience and No provenance.');

$linkedBase = llama_resource_snapshot($linkedRecord);
$linkedUpdate = $moderatedForm('Contributor Linked Facility End To End', 42);
$linkedUpdate['experience']['toilet']['men']['facility_cleanliness'] = '4';
$linkedExperienceBefore = (string) $db->query(
    'SELECT experience_json FROM resources WHERE id=' . $linkedResourceId
)->fetchColumn();
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED');
llama_resource_submit($db, 7, $linkedUpdate, $linkedResourceId, $linkedBase);
$linkedUpdateQuery = $db->prepare(
    "SELECT id, status, target_resource_id, base_snapshot
     FROM resource_submissions
     WHERE target_resource_id = ? AND status = 'pending'
     ORDER BY id DESC LIMIT 1"
);
$linkedUpdateQuery->execute([$linkedResourceId]);
$linkedPendingUpdate = $linkedUpdateQuery->fetch(PDO::FETCH_ASSOC);
$check(is_array($linkedPendingUpdate)
    && (int) $linkedPendingUpdate['target_resource_id'] === $linkedResourceId
    && hash_equals($linkedBase, (string) $linkedPendingUpdate['base_snapshot'])
    && (string) $db->query(
        'SELECT experience_json FROM resources WHERE id=' . $linkedResourceId
    )->fetchColumn() === $linkedExperienceBefore,
    'Facility Update must target the existing linked Facility and not publish before approval.');
$linkedUpdateId = (int) $linkedPendingUpdate['id'];
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED=1');
$linkedUpdatedId = llama_resource_review(
    $db, 8, $linkedUpdateId, $linkedUpdate, 'Approved linked Facility Update'
);
$linkedReport2 = $findSubmittedReport($linkedUpdateId);
$linkedChanged = $currentGet($linkedResourceId, 'toilet', 'men', 'facility_cleanliness');
$linkedUnchanged = $currentGet($linkedResourceId, 'toilet', 'men', 'facility_soap');
$linkedOtherGroup = $currentGet($linkedResourceId, 'toilet', 'women', 'facility_cleanliness');
$check($linkedUpdatedId === $linkedResourceId
    && is_array($linkedReport2)
    && $linkedReport2['target_kind'] === 'facility'
    && (int) $linkedReport2['parent_place_id'] === 42
    && (int) $linkedReport2['revision_number'] === 2
    && (int) $linkedReport2['prior_report_id'] === (int) $linkedReport1['id']
    && (int) $db->query(
        'SELECT COUNT(*) FROM resource_scout_reports WHERE resource_id=' . $linkedResourceId
    )->fetchColumn() === 2,
    'Approved Facility Update must preserve parent, target and immutable history chain.');
$check($linkedChanged !== null && $linkedUnchanged !== null && $linkedOtherGroup !== null
    && $linkedChanged['value_json'] === '"4"'
    && (int) $linkedChanged['row_version'] === 2
    && (int) $linkedChanged['source_report_id'] === (int) $linkedReport2['id']
    && $linkedUnchanged['value_json'] === '"no"'
    && (int) $linkedUnchanged['row_version'] === 1
    && (int) $linkedUnchanged['source_report_id'] === (int) $linkedReport1['id']
    && $linkedOtherGroup['value_json'] === '"5"'
    && (int) $linkedOtherGroup['row_version'] === 1,
    'Changed-only Facility Update must preserve No, separate groups and unchanged provenance.');

$staleRejected = false;
try {
    llama_resource_submit($db, 7, $linkedUpdate, $linkedResourceId, $linkedBase);
} catch (InvalidArgumentException $e) {
    $staleRejected = str_contains($e->getMessage(), 'changed');
}
$check($staleRejected,
    'An outdated contributor Facility snapshot must not overwrite an approved revision.');
$badParent = $moderatedForm('Contributor Facility Invalid Parent', 99999);
$invalidParentRejected = false;
try {
    llama_resource_submit($db, 7, $badParent);
} catch (InvalidArgumentException $e) {
    $invalidParentRejected = str_contains($e->getMessage(), 'Parent Place');
}
$check($invalidParentRejected,
    'Contributor Facility Add must reject a nonexistent parent Place.');
$check((int) $db->query('SELECT COUNT(*) FROM scout_reports')->fetchColumn()
    === $mappedReportsBefore
    && $db->query('SELECT id, status, type FROM places WHERE id=42')->fetch(PDO::FETCH_ASSOC)
        === $linkedPlaceBefore
    && (string) $db->query(
        'SELECT experience_json FROM resources WHERE id=' . $facilityId
    )->fetchColumn() === $siblingExperienceBefore,
    'Facility Add/Update must not mutate parent Place, mapped legacy reports or sibling Facility.');
$check((int) $db->query('SELECT COUNT(*) FROM resources')->fetchColumn()
    === $beforeLinkedCount + 1,
    'Linked Facility Add/Update must create exactly one additional Resource record.');

require_once $root . '/app/resource-report-current-read.php';
putenv('LLAMA_RESOURCE_CURRENT_READS_ENABLED=1');
$linkedVerifiedRead = llama_resource_report_read(
    $db, llama_resource($db, $linkedResourceId)
);
$check($linkedVerifiedRead['source'] === 'current_verified'
    && ($linkedVerifiedRead['experience']['toilet']['men']['facility_cleanliness'] ?? null) === '4'
    && ($linkedVerifiedRead['experience']['toilet']['men']['facility_soap'] ?? null) === 'no',
    'Guarded Resource/Facility read bridge must show approved contributor Facility updates.');
putenv('LLAMA_RESOURCE_CURRENT_READS_ENABLED');
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED');
echo "PASS: Real linked-Facility contributor Add/Update, verified parent, immutable revisions, current read, conflict protection and sibling isolation.\n";

// --- Linked-Facility photo ownership and rollback on a history collision.
// These exercise the real moderator with only disposable fixtures and files.
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED=1');
$photoFixturePng = base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9boWfrAAAAAASUVORK5CYII='
);
$makeFacilitySubmissionPhoto = static function (
    int $submissionId, string $name, string $alt
) use ($db, $root, $photoFixturePng): string {
    $folder = $root . '/uploads/resource-submissions/' . $submissionId;
    if (!is_dir($folder) && !mkdir($folder, 0755, true) && !is_dir($folder)) {
        throw new RuntimeException('Could not create disposable linked-Facility photo directory.');
    }
    $path = '/uploads/resource-submissions/' . $submissionId . '/' . $name;
    if (file_put_contents($root . $path, $photoFixturePng) === false) {
        throw new RuntimeException('Could not create disposable linked-Facility photo evidence.');
    }
    $pending = $db->prepare('SELECT form_data FROM resource_submissions WHERE id = ?');
    $pending->execute([$submissionId]);
    $payload = json_decode((string) $pending->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
    $payload['_photos'] = [['path' => $path, 'alt' => $alt]];
    $db->prepare('UPDATE resource_submissions SET form_data = ? WHERE id = ?')
        ->execute([json_encode($payload, JSON_THROW_ON_ERROR), $submissionId]);
    return $path;
};

$linkedPhotoSubmissionId = $newSubmission('Linked Facility Approved Photo', 42);
$linkedPhotoSource = $makeFacilitySubmissionPhoto(
    $linkedPhotoSubmissionId, 'facility-approved.png', 'Approved Facility evidence'
);
$linkedSiblingGalleryBefore = (int) $db->query(
    'SELECT COUNT(*) FROM resource_images WHERE resource_id=' . $facilityId
)->fetchColumn();
$linkedPhotoResourceId = llama_resource_review(
    $db, 8, $linkedPhotoSubmissionId,
    $moderatedForm('Linked Facility Approved Photo', 42), 'Approved linked Facility photo'
);
$linkedPhotoReport = $findSubmittedReport($linkedPhotoSubmissionId);
$check($linkedPhotoResourceId > 0 && is_array($linkedPhotoReport)
    && $linkedPhotoReport['target_kind'] === 'facility'
    && (int) $linkedPhotoReport['parent_place_id'] === 42
    && (int) $linkedPhotoReport['resource_id'] === $linkedPhotoResourceId,
    'Photo approval must publish the selected linked Facility, not its parent or sibling.');
$linkedPhotoQuery = $db->prepare(
    'SELECT photo_path, photo_snapshot_json FROM resource_scout_report_photos
     WHERE report_id = ?'
);
$linkedPhotoQuery->execute([(int) $linkedPhotoReport['id']]);
$linkedPublishedPhoto = $linkedPhotoQuery->fetch(PDO::FETCH_ASSOC);
$linkedGalleryQuery = $db->prepare(
    'SELECT src FROM resource_images WHERE resource_id = ?'
);
$linkedGalleryQuery->execute([$linkedPhotoResourceId]);
$linkedGalleryPhotos = $linkedGalleryQuery->fetchAll(PDO::FETCH_COLUMN);
$check(is_array($linkedPublishedPhoto)
    && count($linkedGalleryPhotos) === 1
    && $linkedGalleryPhotos[0] === $linkedPublishedPhoto['photo_path']
    && str_starts_with(
        (string) $linkedPublishedPhoto['photo_path'],
        '/uploads/resources/' . $linkedPhotoResourceId . '/'
    )
    && is_file($root . $linkedPublishedPhoto['photo_path'])
    && !is_file($root . $linkedPhotoSource),
    'Moderated Facility photo must be published to exactly its own gallery and cleanup the submission.');
$linkedPhotoSnapshot = json_decode(
    (string) $linkedPublishedPhoto['photo_snapshot_json'], true, 512, JSON_THROW_ON_ERROR
);
$check(($linkedPhotoSnapshot['file_sha256'] ?? null)
        === hash_file('sha256', $root . $linkedPublishedPhoto['photo_path'])
    && (int) $db->query(
        'SELECT COUNT(*) FROM resource_images WHERE resource_id=' . $facilityId
    )->fetchColumn() === $linkedSiblingGalleryBefore,
    'Facility photo ledger must hash real permanent evidence and not copy photos to siblings.');

$collisionFacilitySubmission = $newSubmission('Linked Facility Photo Collision Rollback', 42);
$collisionFacilitySource = $makeFacilitySubmissionPhoto(
    $collisionFacilitySubmission, 'collision.png', 'Rollback Facility evidence'
);
$db->prepare(
    'INSERT INTO resource_scout_reports
        (resource_id,target_kind,parent_place_id,submission_id,logical_report_key,
         contributor_id,submitted_at,reviewed_by,reviewed_at,schema_version,
         client_submission_key,content_sha256)
     VALUES (1, "resource", NULL, ?, ?, 7, CURRENT_TIMESTAMP, 8,
             CURRENT_TIMESTAMP, ?, ?, ?)'
)->execute([
    $collisionFacilitySubmission,
    'collision:linked-facility-submission:' . $collisionFacilitySubmission,
    $schema['schema_version'],
    'collision:linked-facility-client:' . $collisionFacilitySubmission,
    hash('sha256', 'unrelated linked-Facility history ' . $collisionFacilitySubmission),
]);
$beforeCollisionResourceCount = (int) $db->query(
    'SELECT COUNT(*) FROM resources'
)->fetchColumn();
$beforeCollisionGalleryCount = (int) $db->query(
    'SELECT COUNT(*) FROM resource_images'
)->fetchColumn();
$beforeCollisionCurrentCount = (int) $db->query(
    'SELECT COUNT(*) FROM resource_scout_current_answers'
)->fetchColumn();
$collisionFilesBefore = glob($root . '/uploads/resources/*/*-collision.png') ?: [];
sort($collisionFilesBefore);
$linkedPhotoCollisionRejected = false;
try {
    llama_resource_review(
        $db, 8, $collisionFacilitySubmission,
        $moderatedForm('Linked Facility Photo Collision Rollback', 42)
    );
} catch (RuntimeException $e) {
    $linkedPhotoCollisionRejected = str_contains($e->getMessage(), 'another Resource report');
}
$check($linkedPhotoCollisionRejected,
    'Wrong-target immutable history must prevent linked-Facility approval after photo copying.');
$collisionFilesAfter = glob($root . '/uploads/resources/*/*-collision.png') ?: [];
sort($collisionFilesAfter);
$check($collisionFilesAfter === $collisionFilesBefore
    && is_file($root . $collisionFacilitySource)
    && (string) $db->query(
        'SELECT status FROM resource_submissions WHERE id=' . $collisionFacilitySubmission
    )->fetchColumn() === 'pending',
    'Failed Facility photo approval must delete only copied photos, preserve submitted evidence and leave pending.');
$check((int) $db->query('SELECT COUNT(*) FROM resources')->fetchColumn()
        === $beforeCollisionResourceCount
    && (int) $db->query('SELECT COUNT(*) FROM resource_images')->fetchColumn()
        === $beforeCollisionGalleryCount
    && (int) $db->query('SELECT COUNT(*) FROM resource_scout_current_answers')->fetchColumn()
        === $beforeCollisionCurrentCount
    && (int) $db->query('SELECT COUNT(*) FROM scout_reports')->fetchColumn() === 1
    && (int) $db->query(
        'SELECT COUNT(*) FROM resource_scout_reports WHERE submission_id='
        . $collisionFacilitySubmission . ' AND resource_id=1'
    )->fetchColumn() === 1,
    'Facility collision rollback must preserve other targets, original history and existing current rows.');
@unlink($root . $collisionFacilitySource);
@rmdir(dirname($root . $collisionFacilitySource));
@unlink($root . $linkedPublishedPhoto['photo_path']);
@rmdir(dirname($root . $linkedPublishedPhoto['photo_path']));
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED');
echo "PASS: Linked-Facility photo ownership, immutable SHA-256, submission cleanup, photo rollback, pending state and cross-target isolation.\n";

// --- Resource/linked-Facility current read bridge remains separately gated.
// Resource pages and Admin must fall back to legacy Experience on old,
// incomplete, stale, cross-target or uninstalled current-answer data.
require_once $root . '/app/resource-report-current-read.php';
$readResource = llama_resource($db, $onResourceId);
$readFacility = llama_resource($db, $facilityId);
$readLegacyOnly = llama_resource($db, $legacyId);
$check($readResource !== [] && $readFacility !== [] && $readLegacyOnly !== [],
    'The read bridge tests must use real stored Resource and Facility records.');

putenv('LLAMA_RESOURCE_CURRENT_READS_ENABLED');
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED');
$disabledRead = llama_resource_report_read($db, $readResource);
$check($disabledRead['source'] === 'legacy'
    && $disabledRead['reason'] === 'read_switch_off',
    'Public/Admin must continue legacy reading by default.');
putenv('LLAMA_RESOURCE_CURRENT_READS_ENABLED=1');
$missingHistoryFlag = llama_resource_report_read($db, $readResource);
$check($missingHistoryFlag['source'] === 'legacy',
    'Enabling only the read switch must not bypass the history-writer gate.');

putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED=1');
$readCurrent = llama_resource_report_read($db, $readResource);
$facilityCurrentRead = llama_resource_report_read($db, $readFacility);
$check($readCurrent['source'] === 'current_verified'
    && $readCurrent['reason'] === 'matching_approved_history'
    && $facilityCurrentRead['source'] === 'current_verified',
    'Verified recent Resource and Facility must qualify for current reads: '
    . $readCurrent['reason'] . ' / ' . $facilityCurrentRead['reason']);
$check(($readCurrent['experience']['toilet']['men']['facility_soap'] ?? null) === 'no'
    && ($readCurrent['experience']['toilet']['women']['facility_cleanliness'] ?? null) === '5',
    'Read bridge must keep existing No and independent restroom answers.');
$readSource = static function (array $result, string $wanted): ?array {
    foreach ($result['projection']['groups'] as $group) {
        foreach ($group['answers'] as $answer) {
            if ($answer['answer_key'] === $wanted) {
                return $answer;
            }
        }
    }
    return null;
};
$men = $readSource($readCurrent, 'toilet/men/facility_cleanliness');
$check($men['origin'] === 'resource_scout_current_answers'
    && (int) $men['source_report_id'] === (int) $onReport['id']
    && (int) $men['row_version'] === 1,
    'Current reads must preserve actual immutable provenance metadata.');
$check($readSource($facilityCurrentRead, 'toilet/men/facility_cleanliness')['value'] === '3'
    && $facilityCurrentRead['projection']['target']['parent_place_id'] === 42,
    'Linked Facility must keep its own parent and original observations.');

$oldRecordRead = llama_resource_report_read($db, $readLegacyOnly);
$check($oldRecordRead['source'] === 'legacy'
    && $oldRecordRead['reason'] === 'no_approved_history',
    'An older approved Resource without ledger history must use the legacy store.');

$adminCurrent = admin_resource_get($db, $onResourceId);
$check(($adminCurrent['experience']['toilet']['men']['facility_soap'] ?? null) === 'no',
    'Admin Resource reader must continue to preselect saved Experience answers.');

$db->beginTransaction();
$db->prepare('UPDATE resources SET experience_json = ? WHERE id = ?')
    ->execute([json_encode(['toilet' => [
        'men' => ['facility_cleanliness' => '4'],
        'women' => ['facility_cleanliness' => '5'],
    ]], JSON_THROW_ON_ERROR), $onResourceId]);
$drifted = llama_resource_report_read($db, llama_resource($db, $onResourceId));
$check($drifted['source'] === 'legacy'
    && in_array($drifted['reason'], [
        'record_newer_than_approval', 'current_legacy_mismatch',
    ], true),
    'Newer or mismatched legacy Experience cannot be replaced with old current answers.');
$db->rollBack();

$db->beginTransaction();
$db->prepare(
    'UPDATE resource_scout_current_answers
     SET source_report_id = ?
     WHERE resource_id = ? AND service_type = ?
       AND group_key = ? AND question_key = ?'
)->execute([(int) $facilityRecord['id'], $onResourceId,
            'toilet', 'men', 'facility_cleanliness']);
$crossTarget = llama_resource_report_read($db, $readResource);
$check($crossTarget['source'] === 'legacy'
    && $crossTarget['reason'] === 'current_integrity_error',
    'A current row citing another Facility report must never be displayed.');
$db->rollBack();

$db->beginTransaction();
$db->prepare(
    'DELETE FROM resource_scout_current_answers
     WHERE resource_id = ? AND service_type = ?
       AND group_key = ? AND question_key = ?'
)->execute([$onResourceId, 'toilet', 'women', 'facility_cleanliness']);
$incomplete = llama_resource_report_read($db, $readResource);
$check($incomplete['source'] === 'legacy'
    && $incomplete['reason'] === 'current_legacy_mismatch',
    'An incomplete current-answer projection must fall back to saved Experience.');
$db->rollBack();

$public = (string) file_get_contents($root . '/resource.php');
$admin = (string) file_get_contents($root . '/app/admin-resources.php');
$check(str_contains($public, 'llama_resource_report_read(db(), $resource)')
    && str_contains($admin, 'llama_resource_report_read($db, $resource)'),
    'Public and Admin Resource readers must share the same guarded contract.');

// Simulate PR #192 tables not installed. Only this disposable test database
// is modified, and no production database is ever accessed by the suite.
$db->exec('DROP TABLE resource_scout_current_answers');
$brokenReadiness = llama_resource_ledger_readiness($db);
$check(!$brokenReadiness['schema_ready']
    && $brokenReadiness['status'] === 'schema_incomplete'
    && $brokenReadiness['activation_approved'] === false,
    'Missing current-answer sidecar table must never be marked installed or ready.');
$withoutMigration = llama_resource_report_read($db, $readResource);
$check($withoutMigration['source'] === 'legacy'
    && $withoutMigration['reason'] === 'schema_unavailable',
    'Absent sidecar tables must never break public or Admin legacy reading.');
putenv('LLAMA_RESOURCE_CURRENT_READS_ENABLED');
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED');

echo "PASS: Resource/Facility public+Admin read bridge chooses verified current data and safely falls back for disabled, legacy, drifted, corrupt, incomplete or missing schema.\n";

// Resource accessibility is independent of ownership and legacy imports.
$accessInput = $moderatedForm('Accessibility regression');
$accessInput['access_policy'] = 'public';
$accessId = admin_resource_save($db, 8, 0, $accessInput);
$check(llama_resource_active_record($db, $accessId)['access_policy'] === 'public', 'Admin saves public access.');
unset($accessInput['access_policy']);
admin_resource_save($db, 8, $accessId, $accessInput);
$check(llama_resource_active_record($db, $accessId)['access_policy'] === 'public', 'Omitted access policy preserves existing answer.');
foreach (array_keys(llama_resource_access_options()) as $policy) {
    $accessInput['access_policy'] = $policy;
    admin_resource_save($db, 8, $accessId, $accessInput);
    $check(llama_resource_active_record($db, $accessId)['access_policy'] === $policy, 'Save and read access policy ' . $policy);
}
$accessInput['access_policy'] = 'invalid';
$rejected = false;
try { admin_resource_save($db, 8, $accessId, $accessInput); }
catch (InvalidArgumentException $e) { $rejected = true; }
$check($rejected, 'Reject invalid access policy.');
$check(llama_resource_active_record($db, $accessId)['access_policy'] === 'unknown', 'Rejected edit does not change access policy.');
$check(llama_resource_access_label('registered_guests') === 'Registered guests only', 'Public access label matches questionnaire.');
echo "PASS: Resource access policy defaults, moderation, public projection, legacy saves and validation.\n";

// Pending Place IDs have their own namespace and resolve only at approval.
$db->exec('CREATE TABLE IF NOT EXISTS place_submissions (
    id BIGINT UNSIGNED PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
    place_id BIGINT UNSIGNED NULL, place_name VARCHAR(160), status VARCHAR(32)
) ENGINE=InnoDB');
$db->exec("INSERT INTO place_submissions (id,user_id,place_id,place_name,status) VALUES
    (901,7,NULL,'Owned pending campground','pending'),
    (902,99,NULL,'Other Scout campground','pending')");
$pendingResourceForm = $moderatedForm('Pending parent resource');
$pendingResourceForm['parent_place_id'] = 'pending:901';
$check(llama_resource_pending_parent_id('pending:901') === 901
    && llama_resource_pending_parent_id('901') === 0
    && llama_resource_pending_parent_id('pending:0') === 0, 'Typed pending Place references remain separate from published IDs.');
$foreignForm = $pendingResourceForm;
$foreignForm['parent_place_id'] = 'pending:902';
$failed = false;
try { llama_resource_submit($db, 7, $foreignForm); } catch (InvalidArgumentException $e) { $failed = true; }
$check($failed, 'A Scout cannot attach to another Scout’s pending Place.');
llama_resource_submit($db, 7, $pendingResourceForm);
$pendingRow = $db->query("SELECT id, form_data FROM resource_submissions WHERE name='Pending parent resource' AND status='pending'")->fetch(PDO::FETCH_ASSOC);
$check(is_array($pendingRow) && json_decode($pendingRow['form_data'],true)['parent_place_id'] === 'pending:901',
    'Pending Resource submission preserves the typed parent reference.');
$pendingResourceSubmissionId = (int) $pendingRow['id'];
$failed = false;
try { llama_resource_review($db, 8, $pendingResourceSubmissionId, $pendingResourceForm); }
catch (InvalidArgumentException $e) { $failed = true; }
$check($failed && (int) $db->query("SELECT COUNT(*) FROM resources WHERE name='Pending parent resource'")->fetchColumn() === 0,
    'Resource cannot publish before its Parent Place.');
$check($db->query('SELECT status FROM resource_submissions WHERE id='.$pendingResourceSubmissionId)->fetchColumn() === 'pending',
    'Blocked approval retains pending submission.');
$db->exec("UPDATE place_submissions SET status='approved',place_id=42 WHERE id=901");
$publishedPendingResource = llama_resource_review($db, 8, $pendingResourceSubmissionId, $pendingResourceForm);
$check((int) llama_resource_active_record($db,$publishedPendingResource)['parent_place_id'] === 42,
    'Approval resolves the original Place submission to its published Place ID.');
echo "PASS: Pending Resource Parent Place ownership and approval dependency.\n";

// Moderation dashboard uses the same primary profile photo for every
// contribution made by the same account, including Resource updates.
$db->exec('CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED PRIMARY KEY, display_name VARCHAR(160), username VARCHAR(160)
) ENGINE=InnoDB');
$db->exec('CREATE TABLE IF NOT EXISTS community_profile_images (
    id BIGINT UNSIGNED PRIMARY KEY, user_id BIGINT UNSIGNED, image_src VARCHAR(500), sort_order INT
) ENGINE=InnoDB');
$db->exec("INSERT INTO users (id,display_name,username) VALUES (7,'Scout Seven','scout-seven'),(99,'','scout-ninety-nine')");
$db->exec("INSERT INTO community_profile_images (id,user_id,image_src,sort_order) VALUES
    (1,7,'/uploads/profiles/secondary.jpg',2),
    (2,7,'/uploads/profiles/primary.jpg',0),
    (3,7,'/uploads/profiles/tied.jpg',0)");
$db->exec("ALTER TABLE place_submissions ADD COLUMN role_at_submission VARCHAR(32) DEFAULT 'user',
    ADD COLUMN submitted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    ADD COLUMN updated_at DATETIME NULL, ADD COLUMN reviewed_at DATETIME NULL, ADD COLUMN review_notes TEXT NULL");
$db->exec("INSERT INTO place_submissions (id,user_id,place_name,status) VALUES (903,7,'Avatar Place','pending')");
llama_resource_submit($db,7,$moderatedForm('Avatar Resource'));
llama_resource_submit($db,99,$moderatedForm('Default Avatar Resource'));
$avatarUpdateForm = $moderatedForm('Accessibility regression');
llama_resource_submit($db,7,$avatarUpdateForm,$accessId,llama_resource_snapshot(llama_resource_active_record($db,$accessId)));
$placeAvatarRow = array_values(array_filter(admin_moderation_new_places($db),static fn($row)=>$row['place_name']==='Avatar Place'))[0];
$newAvatarRows = array_column(llama_resource_submission_queue($db,false),null,'place_name');
$updateAvatarRows = array_column(llama_resource_submission_queue($db,true),null,'place_name');
$check($placeAvatarRow['profile_image_src']==='/uploads/profiles/primary.jpg'
    && $newAvatarRows['Avatar Resource']['profile_image_src']===$placeAvatarRow['profile_image_src']
    && $updateAvatarRows['Accessibility regression']['profile_image_src']===$placeAvatarRow['profile_image_src'],
    'Place, new Resource and Resource update select the same primary profile photo.');
$check($newAvatarRows['Default Avatar Resource']['profile_image_src']===null,
    'A Scout without a profile photo retains the existing default avatar fallback.');
$db->exec('CREATE TABLE place_site_submissions (id INT PRIMARY KEY,status VARCHAR(32),created_at DATETIME)');
$db->exec("INSERT INTO place_site_submissions VALUES
    (1,'pending','2026-11-27 10:00:00'),(2,'pending','2026-11-28 10:00:00'),(3,'approved','2026-11-26 10:00:00')");
$db->exec('CREATE TABLE place_area_submissions (id INT PRIMARY KEY,status VARCHAR(32),created_at DATETIME)');
$db->exec("INSERT INTO place_area_submissions VALUES (1,'needs-changes','2026-11-25 10:00:00'),(2,'approved','2026-11-24 10:00:00')");
$moderationStats=admin_moderation_stats($db);
$check($moderationStats['new_sites']===2 && $moderationStats['oldest_site']==='2026-11-27 10:00:00'
    && $moderationStats['legacy_areas']===1 && $moderationStats['oldest_legacy_area']==='2026-11-25 10:00:00',
    'Moderation cards count real outstanding Site and legacy Area submissions and show their oldest dates.');
$db->exec("UPDATE place_area_submissions SET status='approved'");
$check(admin_moderation_stats($db)['legacy_areas']===0,'Completed legacy Areas no longer require a moderation card.');
echo "PASS: Shared moderation avatars, Site counts and conditional legacy Area backlog.\n";

// Real linked Resources are mapped directly, never through legacy Area rows.
require_once $root . '/app/place-map-resources.php';
$apply($root . '/tools/migrations/20261128_resource_unmapped_pins.sql');
$resourcePinId = llama_place_map_resource_pin($db,42,8,[
    'resource_id'=>0,'name'=>'Map editor bathhouse','resource_type'=>'restroom_facility',
    'service_type'=>'toilet','latitude'=>'37.6','longitude'=>'-107.7'
]);
$pinBefore = llama_resource_active_record($db,$resourcePinId);
$check((int)$pinBefore['parent_place_id']===42 && $pinBefore['services'][0]['service_type']==='toilet',
    'New purple pin creates canonical Resource and chosen Service under the Place.');
$check($pinBefore['access_policy']==='unknown','Map creation does not assume public access.');
$pinInput=['resource_id'=>$resourcePinId,'expected_latitude'=>37.6,'expected_longitude'=>-107.7,
    'latitude'=>37.61,'longitude'=>-107.71];
$blocked=false;
try { llama_place_map_resource_pin($db,999,8,$pinInput); } catch (InvalidArgumentException $e) { $blocked=true; }
$check($blocked,'Resource pin changes cannot cross Place ownership.');
llama_place_map_resource_pin($db,42,8,$pinInput);
$blocked=false;
try { llama_place_map_resource_pin($db,42,8,$pinInput,true); } catch (InvalidArgumentException $e) { $blocked=true; }
$check($blocked,'Stale Resource location cannot be removed.');
$pinInput['expected_latitude']=37.61;
$pinInput['expected_longitude']=-107.71;
llama_place_map_resource_pin($db,42,8,$pinInput,true);
$unmapped=llama_resource_active_record($db,$resourcePinId);
$check($unmapped['latitude']===null && $unmapped['longitude']===null && !$unmapped['has_coordinates']
    && (int)$unmapped['parent_place_id']===42 && $unmapped['services']===$pinBefore['services'],
    'Remove pin clears only coordinates and keeps the active Resource and Services.');
$inventory=array_column(llama_place_map_resource_points($db,42),null,'id');
$check(isset($inventory[$resourcePinId]) && !$inventory[$resourcePinId]['has_coordinates'],
    'Unmapped Resource remains selectable in map editor.');
$check(!isset(array_column(llama_place_map_resource_points($db,999),null,'id')[$resourcePinId]),
    'Resource inventory is scoped to Parent Place.');
$editUnmapped=$moderatedForm('Map editor bathhouse',42);
$editUnmapped['coordinates']='';
admin_resource_save($db,8,$resourcePinId,$editUnmapped);
$check(llama_resource_active_record($db,$resourcePinId)['latitude']===null,'Other details can be edited without restoring the pin.');
$pinInput['expected_latitude']=$pinInput['expected_longitude']=null;
llama_place_map_resource_pin($db,42,8,$pinInput);
$restoredPin=llama_resource_active_record($db,$resourcePinId);
$check($restoredPin['has_coordinates'] && abs($restoredPin['latitude']-37.61)<0.0000001,
    'Unmapped Resource can be mapped again using the same record.');
echo "PASS: Canonical Resource map creation, scoped movement, stale guard, pin removal and remapping.\n";


// --- Resource reconciliation uses real MariaDB spatial geometry and preserves
// every original Service, GPS coordinate and source identity.
require_once $root.'/app/research-scout-resource-matching.php';
$db->exec("ALTER TABLE places ADD COLUMN IF NOT EXISTS name VARCHAR(160) NOT NULL DEFAULT 'Fixture Campground',
    ADD COLUMN IF NOT EXISTS latitude DECIMAL(10,7) NULL,
    ADD COLUMN IF NOT EXISTS longitude DECIMAL(10,7) NULL");
$db->exec("UPDATE places SET name='Fixture Campground',latitude=34.005,longitude=-112.005 WHERE id=42");
$db->exec("CREATE TABLE IF NOT EXISTS place_map_features (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,place_id BIGINT UNSIGNED NOT NULL,
    feature_type VARCHAR(40) NOT NULL,geometry_type VARCHAR(20) NOT NULL,geometry GEOMETRY,
    is_active TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB");
$db->exec("INSERT INTO place_map_features(place_id,feature_type,geometry_type,geometry)
    VALUES (42,'place_boundary','polygon',ST_GeomFromText('POLYGON((-112.01 34,-112 34,-112 34.01,-112.01 34.01,-112.01 34))',4326))");
$makeMapped=static function(string $id,string $lat,string $lon) use($db): int {
    return admin_resource_save($db,8,0,[
        'name'=>'RV dump station (Arizona node '.$id.')','resource_type'=>'dump_station',
        'marker_service_type'=>'dump_station','coordinates'=>$lat.', '.$lon,'hours_mode'=>'unknown',
        'status'=>'unknown','source_provider'=>'OpenStreetMap','source_external_id'=>'node/'.$id,
        'source_url'=>'https://www.openstreetmap.org/node/'.$id,
        'services'=>['dump_station'=>['enabled'=>'1','status'=>'unknown','fee_status'=>'unknown'],
            'water_fill'=>['enabled'=>'1','status'=>'unknown','fee_status'=>'unknown']]
    ]);
};
$mapped1=$makeMapped('910001','34.004','-112.004');
$mapped2=$makeMapped('910002','34.006','-112.006');
$edge=$makeMapped('910003','34.005','-112.000');
$outside=$makeMapped('910004','34.005','-111.999');
$map=llama_research_resource_map_candidates($db,42);
$findings=llama_research_resource_match_findings(['dump'=>['service'=>'dump_station']],$map)['dump']['mapped_matches'];
$check($findings[$mapped1]['decision']==='link' && $findings[$mapped2]['decision']==='link'
    && $findings[$edge]['decision']==='review' && $findings[$outside]['decision']==='review',
    'Actual stored polygon distinguishes interior points from boundary and nearby points: '.json_encode($findings,JSON_THROW_ON_ERROR));
$beforeMapped=llama_resource_active_record($db,$mapped1);
$db->beginTransaction();
$db->query('SELECT id FROM places WHERE id=42 FOR UPDATE')->fetchColumn();
$linked=llama_research_resource_link_mapped($db,42,8,$findings[$mapped1],$map['place_name'],['service'=>'dump_station']);
$linked2=llama_research_resource_link_mapped($db,42,8,$findings[$mapped2],$map['place_name'],['service'=>'dump_station']);
$db->commit();
$afterMapped=llama_resource_active_record($db,$mapped1);
$afterMapped2=llama_resource_active_record($db,$mapped2);
$check($linked===$mapped1 && $linked2===$mapped2 && (int)$afterMapped['parent_place_id']===42
    && (int)$afterMapped2['parent_place_id']===42
    && $afterMapped['name']!==$afterMapped2['name']
    && str_starts_with($afterMapped['name'],'Fixture Campground')
    && $afterMapped['latitude']===$beforeMapped['latitude'] && $afterMapped['longitude']===$beforeMapped['longitude']
    && $afterMapped['services']===$beforeMapped['services']
    && $afterMapped['source_external_id']===$beforeMapped['source_external_id'],
    'Reconciliation changes only ownership and display identity, retaining all original mapped points and Services.');
echo "PASS: Existing mapped Resource reconciliation with MariaDB spatial boundaries.\n";


// Blank contributor observations retain all unrelated published values.
$partialFixture=$moderatedForm('Partial observation fixture');
$partialFixture['experience']['toilet']['men']['facility_toilet_count']='2';
$partialFixture['experience']['toilet']['women']['facility_toilet_count']='3';
$partialResourceId=admin_resource_save($db,8,0,$partialFixture);
$partialBefore=llama_resource_active_record($db,$partialResourceId);
$partialBlank=llama_resource_observation_form($partialBefore);
$check($partialBlank['name']===$partialBefore['name'] && !isset($partialBlank['status'])
    && $partialBlank['coordinates']!=='' && $partialBlank['hours_mode']==='24_hours'
    && $partialBlank['experience']===['toilet'=>['men'=>['facility_toilet_count'=>'2'],'women'=>['facility_toilet_count'=>'3']]] && $partialBlank['services']['toilet']['fee_status']==='free'
    && !isset($partialBlank['services']['toilet']['status']),
    'Initial observation carries factual context but leaves visit-specific answers blank.');
$unchangedInput=['name'=>$partialBlank['name'],'coordinates'=>$partialBlank['coordinates'],
    'hours_mode'=>$partialBlank['hours_mode'],'services'=>['toilet'=>['enabled'=>'1','fee_status'=>'free']]];
$check(llama_resource_observation_merge($partialBefore,$unchangedInput)['patch']===[],
    'Unchanged prefilled facts are not new observations.');
$sameExperience=$unchangedInput+['experience'=>$partialBlank['experience']];
$check(llama_resource_observation_merge($partialBefore,$sameExperience)['patch']===[],
    'Unchanged prefilled Experience facts do not become observations.');
$correctExperience=$sameExperience;
$correctExperience['experience']['toilet']['men']['facility_toilet_count']='4';
$correctExperience['experience']['toilet']['men']['facility_cleanliness']='3';
$check(llama_resource_observation_merge($partialBefore,$correctExperience)['patch']
    ===['experience'=>['toilet'=>['men'=>['facility_toilet_count'=>'4','facility_cleanliness'=>'3']]]],
    'A corrected fact and fresh matching rating both enter the proposal independently.');
$changedInput=array_replace($unchangedInput,['name'=>'Corrected Resource name','hours_mode'=>'fixed_hours',
    'fixed_open_hour'=>'8','fixed_close_hour'=>'17']);
$changedPatch=llama_resource_observation_merge($partialBefore,$changedInput)['patch'];
$check($changedPatch===['name'=>'Corrected Resource name','hours_mode'=>'fixed_hours','fixed_open_hour'=>'8','fixed_close_hour'=>'17'],
    'Changed published facts and complete schedules are proposed together.');
$partialInput=['name'=>'','status'=>'','hours_mode'=>'','coordinates'=>'',
    'services'=>['toilet'=>['enabled'=>'1','status'=>'','fee_status'=>'']],
    'experience_present'=>'1','experience'=>['toilet'=>['men'=>['facility_cleanliness'=>'2','facility_soap'=>'']]]];
$partialMerged=llama_resource_observation_merge($partialBefore,$partialInput);
$check($partialMerged['patch']===['experience'=>['toilet'=>['men'=>['facility_cleanliness'=>'2']]]]
    && $partialMerged['full']['experience']['toilet']['men']['facility_soap']==='no'
    && $partialMerged['full']['experience']['toilet']['women']['facility_cleanliness']==='5',
    'Only deliberate Experience answers are proposed; other answers and service details survive.');
$empty=llama_resource_observation_merge($partialBefore,['services'=>['toilet'=>['enabled'=>'1','status'=>'']],'experience_present'=>'1']);
$check($empty['patch']===[],'Existing Service scope and blank controls are not observations.');
$blocked=false;
try { llama_resource_submit($db,7,[], $partialResourceId,llama_resource_snapshot($partialBefore),0,'',[],[],[],true); }
catch(InvalidArgumentException $e) { $blocked=true; }
$check($blocked,'Empty observation without photos must not create a submission.');
llama_resource_submit($db,7,$partialInput,$partialResourceId,llama_resource_snapshot($partialBefore),0,'',[],[],[],true);
$partialQuery=$db->prepare("SELECT id,form_data FROM resource_submissions WHERE target_resource_id=? AND status='pending'");
$partialQuery->execute([$partialResourceId]);
$partialRow=$partialQuery->fetch(PDO::FETCH_ASSOC);
$partialPending=json_decode($partialRow['form_data'],true,512,JSON_THROW_ON_ERROR);
$check($partialPending['_resource_observation']===$partialMerged['patch']
    && llama_resource_snapshot(llama_resource_active_record($db,$partialResourceId))===llama_resource_snapshot($partialBefore),
    'Save exact observation separately from the complete moderation baseline without modifying live data.');
$partialRevision=llama_resource_observation_form($partialBefore,$partialPending['_resource_observation']);
$check($partialRevision['experience']===['toilet'=>['men'=>['facility_toilet_count'=>'2','facility_cleanliness'=>'2'],'women'=>['facility_toilet_count'=>'3']]]
    && $partialRevision['name']===$partialBefore['name'], 'Revisions restore contributor answers over factual context.');
llama_resource_review($db,8,(int)$partialRow['id'],$partialPending,'Approved partial observation');
$partialAfter=llama_resource_active_record($db,$partialResourceId);
$check($partialAfter['name']===$partialBefore['name']
    && $partialAfter['latitude']===$partialBefore['latitude']
    && $partialAfter['experience']['toilet']['men']['facility_cleanliness']==='2'
    && $partialAfter['experience']['toilet']['men']['facility_soap']==='no'
    && $partialAfter['experience']['toilet']['women']['facility_cleanliness']==='5',
    'Approval writes the intended observation and preserves other published facts.');
echo "PASS: Resource factual context, sparse observations, revision restore and safe approval.\n";


// A linked Pool uses the same contribution, ledger, and approval path.
$poolForm=$moderatedForm('Swimming pool regression',42);
$poolForm['resource_type']='pool';
$poolForm['marker_service_type']='pool';
$poolForm['services']['pool']=['enabled'=>'1','status'=>'available','fee_status'=>'free'];
$poolForm['experience']['pool']['general']=[
    'facility_pool_heated'=>'yes','facility_pool_lifeguard'=>'yes','facility_pool_depth'=>'3 to 6 ft',
];
$poolId=admin_resource_save($db,8,0,$poolForm);
$poolBefore=llama_resource_active_record($db,$poolId);
$poolBlank=llama_resource_observation_form($poolBefore);
$check($poolBlank['experience']['pool']['general']===[
    'facility_pool_heated'=>'yes','facility_pool_depth'=>'3 to 6 ft',
], 'Pool facts carry forward while lifeguard observation starts blank.');
$poolInput=['services'=>['pool'=>['enabled'=>'1']],
    'experience'=>['pool'=>['general'=>[
        'facility_pool_heated'=>'yes','facility_pool_depth'=>'3 to 6 ft','facility_pool_lifeguard'=>'no',
    ]]]];
$poolPatch=llama_resource_observation_merge($poolBefore,$poolInput)['patch'];
$check($poolPatch===['experience'=>['pool'=>['general'=>['facility_pool_lifeguard'=>'no']]]],
    'Only the fresh Pool observation enters the proposal.');
llama_resource_submit($db,7,$poolInput,$poolId,llama_resource_snapshot($poolBefore),0,'',[],[],[],true);
$partialQuery->execute([$poolId]);
$poolRow=$partialQuery->fetch(PDO::FETCH_ASSOC);
$poolPending=json_decode($poolRow['form_data'],true,512,JSON_THROW_ON_ERROR);
llama_resource_review($db,8,(int)$poolRow['id'],$poolPending,'Approved Pool observation');
$poolAfter=llama_resource_active_record($db,$poolId);
$check($poolAfter['experience']['pool']['general']['facility_pool_lifeguard']==='no'
    && $poolAfter['experience']['pool']['general']['facility_pool_depth']==='3 to 6 ft'
    && $poolAfter['experience']['toilet']===$poolBefore['experience']['toilet']
    && (int)$poolAfter['parent_place_id']===42,
    'Pool approval preserves other Service observations and linked ownership.');
echo "PASS: Pool mixed-Service observation and approval.\n";

/* Verify the new automatic metrics against committed activity, not point sums. */
$db->exec("ALTER TABLE place_site_submissions ADD COLUMN submitted_by BIGINT NULL, ADD COLUMN published_site_id BIGINT NULL, ADD COLUMN role_at_submission VARCHAR(48) NULL");
$db->exec("UPDATE place_site_submissions SET submitted_by=7, role_at_submission='user' WHERE id IN (1,2,3)");
$db->exec("UPDATE place_site_submissions SET published_site_id=987 WHERE id=3");
$check(llama_badge_user_metric_value($db,7,'new_sites')===1
    && llama_badge_user_metric_value($db,7,'new_sites',LLAMA_BADGE_SCOPE_SCOUT)===0,
    'One approved Community Site contributes to the open milestone; pending Sites do not count.');
$db->exec('CREATE TABLE IF NOT EXISTS place_contributions (id INT AUTO_INCREMENT PRIMARY KEY,user_id BIGINT,status VARCHAR(30),contribution_type VARCHAR(50),place_id BIGINT,role_at_time VARCHAR(50))');
$placeCount = (int)$db->query("SELECT COUNT(*) FROM place_contributions WHERE user_id=7 AND status='approved'")->fetchColumn();
$resourceCount = (int)$db->query("SELECT COUNT(*) FROM resource_submissions WHERE submitted_by=7 AND status='approved' AND resource_id IS NOT NULL")->fetchColumn();
$check(llama_badge_user_metric_value($db,7,'approved_contributions')===$placeCount+$resourceCount+1,
    'First Contribution and open contribution milestones count independent Site and Resource approvals.');
$db->exec('CREATE TABLE IF NOT EXISTS place_checkins (id INT AUTO_INCREMENT PRIMARY KEY,user_id BIGINT,contribution_level VARCHAR(30),pin_confirmed TINYINT,place_exists_confirmed TINYINT,no_major_issue TINYINT)');
$db->exec("INSERT INTO place_checkins (user_id,contribution_level,pin_confirmed,place_exists_confirmed,no_major_issue) VALUES (7,'community',1,1,1),(7,'community',1,1,0),(99,'community',1,1,1)");
$check(llama_badge_user_metric_value($db,7,'place_checkins')===1, 'Only successful verified check-ins count.');
$db->exec('CREATE TABLE IF NOT EXISTS admin_audit_log (id INT AUTO_INCREMENT PRIMARY KEY,actor_user_id BIGINT,target_user_id BIGINT,action VARCHAR(100),summary VARCHAR(500),metadata LONGTEXT,created_at DATETIME)');
$db->exec("INSERT INTO admin_audit_log (actor_user_id,target_user_id,action,summary,metadata,created_at) VALUES (7,99,'master_scout.place_submission_approved','Accepted','{}',UTC_TIMESTAMP()),(7,99,'master_scout.place_update_approved','Accepted','{}',UTC_TIMESTAMP()),(7,99,'master_scout.place_update_rejected','Rejected','{}',UTC_TIMESTAMP()),(7,7,'master_scout.place_submission_approved','Self','{}',UTC_TIMESTAMP())");
$check(llama_badge_user_metric_value($db,7,'master_reviews',LLAMA_BADGE_SCOPE_MASTER_SCOUT)===2
    && llama_badge_user_metric_value($db,7,'master_reviews')===0,
    'Master Review milestones count verified approvals of another contributor, excluding rejected and self reviews.');
echo "PASS: Contribution badge metrics count verified activity without relying on scores.\n";
