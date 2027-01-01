<?php

declare(strict_types=1);

// This test must NEVER run against a live or remotely named database.
$dsn = (string) getenv('LLAMA_SITE_SUBMISSION_TEST_DSN');
if (!preg_match('/(?:^|;)dbname=llama_site_submission_test(?:;|$)/', $dsn)) {
    throw new RuntimeException('Disposable llama_site_submission_test DSN required.');
}
function llama_contributor_can(PDO $db, int $userId, string $capability): bool
{
    return $userId === 7 && $capability === 'submit_place';
}
function community_role_at_submission(int $userId): string
{
    return $userId === 7 ? 'scout' : 'user';
}
// Isolated authentication fixture for the real Admin/Owner bulk endpoint.
function db(): PDO { return $GLOBALS['db']; }
function user_has_role(string $role, ?int $userId = null): bool
{
    return ($userId === 9 && $role === 'admin') || ($userId === 10 && $role === 'owner')
        || ($userId === 7 && $role === 'scout');
}
require_once dirname(__DIR__, 2) . '/app/site-submissions.php';

$db = new PDO(
    $dsn,
    (string) getenv('LLAMA_SITE_SUBMISSION_TEST_USER'),
    (string) getenv('LLAMA_SITE_SUBMISSION_TEST_PASSWORD'),
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);
$check = static function (bool $okay, string $message): void {
    if (!$okay) {
        throw new RuntimeException('FAIL: ' . $message);
    }
};
$failure = static function (callable $run, string $message) use ($check): void {
    $failed = false;
    try {
        $run();
    } catch (InvalidArgumentException | RuntimeException $e) {
        $failed = true;
    }
    $check($failed, $message);
};

$db->exec('CREATE TABLE points_ledger (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
    points INT NOT NULL, source_type VARCHAR(50) NOT NULL, source_id BIGINT UNSIGNED NULL,
    contribution_id BIGINT UNSIGNED NULL, reason VARCHAR(500) NOT NULL, awarded_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB');

// Apply the real site migration to test the actual schema.
$sql = (string) file_get_contents(dirname(__DIR__, 2)
    . '/tools/migrations/20261118_standalone_site_submissions.sql');
$db->exec($sql);
$db->exec((string) file_get_contents(dirname(__DIR__, 2) . '/tools/migrations/20261127_site_pending_parent.sql'));
$db->exec('CREATE TABLE place_submissions (
    id BIGINT UNSIGNED PRIMARY KEY, user_id BIGINT UNSIGNED, place_id BIGINT UNSIGNED NULL,
    place_name VARCHAR(150), status VARCHAR(30), submission_data LONGTEXT
) ENGINE=InnoDB');
$db->exec('CREATE TABLE places (
    id BIGINT UNSIGNED PRIMARY KEY, name VARCHAR(150), status VARCHAR(30),
    type VARCHAR(60), state VARCHAR(60), place_report_answer_state LONGTEXT NULL
) ENGINE=InnoDB');
// Parent context now reads canonical published Place answers. Build the
// legacy read fixture from the actual storage adapter (nullable columns),
// not a second manually maintained list of legacy answer fields.
$legacyTables = [];
foreach (llama_place_report_published_definitions() as $definition) {
    $table = $definition['table'];
    $column = $definition['column'];
    if (!llama_place_report_valid_storage_identifier($table)
        || !llama_place_report_valid_storage_identifier($column)) {
        throw new RuntimeException('Invalid legacy fixture identifier');
    }
    $legacyTables[$table][$column] = true;
}
foreach ($legacyTables as $table => $columns) {
    if ($table === 'places') {
        foreach (array_diff_key($columns, array_fill_keys(['id', 'name', 'type', 'status', 'state', 'place_report_answer_state'], true)) as $column => $_) {
            $db->exec("ALTER TABLE places ADD COLUMN `$column` TEXT NULL");
        }
        continue;
    }
    $definitions = ['place_id BIGINT UNSIGNED NOT NULL'];
    if ($table === 'place_sensory') {
        $definitions[] = 'period VARCHAR(30)';
    }
    foreach (array_diff_key($columns, array_fill_keys(['place_id', 'period'], true)) as $column => $_) {
        $definitions[] = "`$column` TEXT NULL";
    }
    $db->exec("CREATE TABLE `$table` (" . implode(', ', $definitions) . ') ENGINE=InnoDB');
}
$db->exec('CREATE TABLE users (
    id BIGINT UNSIGNED PRIMARY KEY, display_name VARCHAR(150), username VARCHAR(100)
) ENGINE=InnoDB');
$db->exec('CREATE TABLE place_campsites (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    place_id BIGINT UNSIGNED NOT NULL,
    site_code VARCHAR(100) NULL, site_name VARCHAR(120),
    latitude DECIMAL(10,7) NULL, longitude DECIMAL(11,7) NULL,
    map_feature_id BIGINT UNSIGNED NULL,
    raw_site_type VARCHAR(150), source_provider VARCHAR(80),
    source_external_id VARCHAR(160), is_active TINYINT DEFAULT 1,
    site_type VARCHAR(64), parking_style VARCHAR(64), hookup_status VARCHAR(64), accessible_status VARCHAR(64)
) ENGINE=InnoDB');
// The scoped Update reader joins real campsite facts and features. Use the
// read columns as fixture schema, leaving imported facts absent by default.
$factColumns = ['site_length_ft','site_width_ft','driveway_length_ft','driveway_grade','driveway_surface',
    'overhead_clearance_ft','max_vehicle_length_ft','max_people','max_vehicles','min_people','min_vehicles',
    'tent_pad','tent_pad_length_ft','tent_pad_width_ft','electric_hookup','electric_service','water_hookup',
    'sewer_hookup','checkin_time','checkout_time','proximity_to_water','shade_source_value','privacy_source_value',
    'quiet_area_source_value','max_horses','bed_type','bed_count','bedroom_count','room_count','shower_bath_type',
    'internal_map_x','internal_map_y','internal_map_placed','source_provider','source_external_id','source_updated_at','source_url'];
$db->exec('CREATE TABLE place_campsite_facts (campsite_id BIGINT UNSIGNED PRIMARY KEY, '
    .implode(',',array_map(static fn(string $key):string=>"`$key` TEXT NULL",$factColumns)).') ENGINE=InnoDB');
$db->exec('CREATE TABLE place_campsite_features (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, campsite_id BIGINT UNSIGNED,
    feature_key VARCHAR(100), feature_value TEXT, qualifier VARCHAR(100),
    source_provider VARCHAR(100), source_external_id VARCHAR(100), source_updated_at DATETIME NULL,
    is_active TINYINT DEFAULT 1, sort_order INT DEFAULT 0
) ENGINE=InnoDB');
$db->exec('CREATE TABLE roles (id INT PRIMARY KEY, slug VARCHAR(30)) ENGINE=InnoDB');
$db->exec('CREATE TABLE user_roles (user_id BIGINT, role_id INT) ENGINE=InnoDB');
$db->exec("INSERT INTO roles VALUES (1,'admin'),(2,'owner')");
$db->exec('INSERT INTO user_roles VALUES (9,1),(10,2)');
$db->exec('CREATE TABLE admin_audit_log (
    id BIGINT AUTO_INCREMENT PRIMARY KEY, actor_user_id BIGINT, target_user_id BIGINT NULL,
    action VARCHAR(100), summary TEXT, metadata LONGTEXT, ip_address VARCHAR(100) NULL
) ENGINE=InnoDB');
$db->exec('CREATE TABLE place_campsite_area_links (
    place_id BIGINT UNSIGNED, campsite_id BIGINT UNSIGNED, area_feature_id BIGINT UNSIGNED
) ENGINE=InnoDB');
$db->exec('CREATE TABLE place_map_features (
    id BIGINT UNSIGNED PRIMARY KEY, place_id BIGINT UNSIGNED,
    feature_type VARCHAR(40), label VARCHAR(150),
    metadata_json LONGTEXT, is_active TINYINT DEFAULT 1
) ENGINE=InnoDB');
$db->exec('CREATE TABLE place_map_camping_sites (
    feature_id BIGINT UNSIGNED, camping_area_feature_id BIGINT UNSIGNED,
    site_code VARCHAR(100)
) ENGINE=InnoDB');
$db->exec('CREATE TABLE place_report_scoped_answers (
    place_id BIGINT UNSIGNED, scope_type VARCHAR(16), scope_source VARCHAR(40),
    scope_id BIGINT UNSIGNED, field_key VARCHAR(150), value_json LONGTEXT,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_scoped (place_id,scope_type,scope_source,scope_id,field_key)
) ENGINE=InnoDB');
$db->exec('CREATE TABLE place_report_current_answers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    place_id BIGINT UNSIGNED, target_scope VARCHAR(16), target_source VARCHAR(40),
    target_id BIGINT UNSIGNED, question_key VARCHAR(150), answer_state VARCHAR(24),
    value_json LONGTEXT, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_current (place_id,target_scope,target_source,target_id,question_key)
) ENGINE=InnoDB');
$db->exec('CREATE TABLE scout_report_schemas (
    schema_version CHAR(64) PRIMARY KEY, definition_json LONGTEXT NOT NULL,
    created_at DATETIME
) ENGINE=InnoDB');
$db->exec('CREATE TABLE scout_reports (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    logical_report_key VARCHAR(180), revision_number INT,
    prior_revision_id BIGINT NULL, amends_report_id BIGINT NULL,
    submission_bundle_key VARCHAR(180), place_id BIGINT UNSIGNED,
    target_scope VARCHAR(16), target_source VARCHAR(40),
    target_id BIGINT UNSIGNED, target_label VARCHAR(200),
    contributor_id BIGINT UNSIGNED, role_at_submission VARCHAR(50),
    visit_date DATE, submitted_at DATETIME,
    schema_version CHAR(64), source_channel VARCHAR(32),
    client_submission_key VARCHAR(220), content_sha256 CHAR(64),
    UNIQUE KEY uniq_client (contributor_id,client_submission_key)
) ENGINE=InnoDB');
$db->exec('CREATE TABLE scout_report_answers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    report_id BIGINT UNSIGNED, question_key VARCHAR(150),
    answer_state VARCHAR(24), value_json LONGTEXT, created_at DATETIME
) ENGINE=InnoDB');
$db->exec('CREATE TABLE scout_report_photos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    report_id BIGINT UNSIGNED, photo_path VARCHAR(512),
    photo_path_sha256 CHAR(64), sort_order INT,
    photo_snapshot_json LONGTEXT, created_at DATETIME
) ENGINE=InnoDB');
$db->exec('CREATE TABLE scout_report_moderation_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    report_id BIGINT UNSIGNED, event_type VARCHAR(32),
    actor_user_id BIGINT UNSIGNED, reason TEXT,
    metadata_json LONGTEXT, created_at DATETIME
) ENGINE=InnoDB');
$db->exec("INSERT INTO places (id,name,status,type) VALUES (1, 'Parent Place', 'active', 'developed-campground'),
    (2, 'Unrelated Place', 'active', 'public-parking')");
$db->exec("INSERT INTO place_amenities (place_id,wifi,toilet_type,accessible_restrooms) VALUES (1,1,'flush',1)");
$db->exec("INSERT INTO users VALUES (7, 'Scout', 'scout'), (8, 'Another Member', 'guest')");
$db->exec("INSERT INTO place_campsites (id,place_id,site_code,site_name,raw_site_type)
    VALUES (55,1,'5','Existing Site','Llama Scout Site')");
$db->exec("INSERT INTO place_report_current_answers
    (place_id,target_scope,target_source,target_id,question_key,answer_state,value_json)
    VALUES (1,'place','place',1,'description','answered','\"Original Place answer\"'),
           (1,'site','campsite_record',55,'site_number','answered','\"5\"')");

$context = llama_site_parent_report_context($db, 1);
$check(($context['type'] ?? '') === 'developed-campground'
    && ($context['amenity_wifi'] ?? '') === '1'
    && ($context['amenity_toilets'] ?? '') === 'flush',
    'Site context must include real parent type and published amenity values.');
$db->exec("INSERT INTO place_report_current_answers
    (place_id,target_scope,target_source,target_id,question_key,answer_state,value_json)
    VALUES (1,'place','place',1,'amenity_wifi','unknown',NULL)");
$context = llama_site_parent_report_context($db, 1);
$check(($context['amenity_wifi'] ?? '') === llama_place_report_unknown_token(),
    'Explicit current Unknown must override legacy shared WiFi Yes.');
$db->exec("DELETE FROM place_report_current_answers WHERE place_id=1 AND target_scope='place'
    AND question_key='amenity_wifi'");

$payload = [
    'site_place_id' => 1,
    'site_name' => 'North Campsite',
    'site_coordinates' => '37.2522200, -107.2192000',
    'visited_at' => '2026-11-17',
    'site_answers' => [
        'site_number' => '12',
        'site_wifi_rating' => '4',
        'amenity_picnic_table' => '1',
        'accessible_picnic_table' => '1',
        'visited_at' => '2026-11-17',
        'visit_length_of_stay' => 'overnight',
        'visit_setup_types' => ['tent'],
    ],
];
$missingVisit = $payload;
unset($missingVisit['site_answers']['visit_length_of_stay']);
$failure(static fn()=>llama_site_submission_submit($db,7,$missingVisit),'Missing visit length must block new submissions.');
$siteSubmission = llama_site_submission_submit($db, 7, $payload);
$check($siteSubmission > 0, 'Site pending submission must be created.');
$newSiteData=json_decode((string)$db->query('SELECT submission_data FROM place_site_submissions WHERE id='.(int)$siteSubmission)->fetchColumn(),true);
$check(!isset($newSiteData['answers']['visit_setup_types']),'Retired setup input must not be recorded on a new visit.');
$check(count(llama_site_submission_queue($db)) === 1, 'Site queue should contain a pending submission.');
$check((int) $db->query('SELECT COUNT(*) FROM place_campsites')->fetchColumn() === 1,
    'Submitting a Site must not publish a Site until approval.');

$failure(static fn () => llama_site_submission_moderate(
    $db, $siteSubmission, 9, 'needs-changes'
), 'Requesting changes without notes must fail.');
llama_site_submission_moderate($db, $siteSubmission, 9, 'needs-changes', 'Verify Site number.');
$check(count(llama_site_submission_queue($db)) === 0,
    'A needs-changes Site must leave the moderator approval queue until resubmitted.');
$check((int) $db->query('SELECT COUNT(*) FROM place_campsites')->fetchColumn() === 1,
    'Requesting changes must not publish a Site.');

$revision = llama_site_submission_for_user($db, 7, $siteSubmission);
$check((string) $revision['status'] === 'needs-changes',
    'Original contributor must be able to reopen requested changes.');
$check(llama_site_submission_for_user($db, 8, $siteSubmission) === null,
    'Other members must never read this Site submission.');
$failure(static fn () => llama_site_submission_resubmit(
    $db, 8, $siteSubmission, $payload
), 'Other members must never resubmit an owned Site.');
$failure(static fn () => llama_site_submission_resubmit(
    $db, 7, $siteSubmission, array_replace($payload, ['site_place_id' => 2])
), 'A Site revision must not change the parent Place.');
$revisionPayload = array_replace($payload, ['site_name' => 'North Campsite revised']);
$check(llama_site_submission_resubmit($db, 7, $siteSubmission, $revisionPayload)
    === $siteSubmission, 'A revision must preserve its original submission ID.');
$check(count(llama_site_submission_queue($db)) === 1,
    'A resubmitted Site should return to the pending moderator queue.');

$siteId = llama_site_submission_moderate($db, $siteSubmission, 9, 'approved', 'Verified.');
$check($siteId > 55, 'Approved Site must have its own new identity.');
$sitePoints = $db->query("SELECT COUNT(*) AS entries, COALESCE(SUM(points),0) AS points FROM points_ledger WHERE source_type='site_submission' AND source_id=" . (int) $siteSubmission . " AND user_id=7")->fetch();
$check((int) $sitePoints['entries'] === 1 && (int) $sitePoints['points'] > 0,
    'Approved direct Site answers must award points exactly once.');
$check((int) $db->query('SELECT COUNT(*) FROM place_campsites')->fetchColumn() === 2,
    'Exactly one additional Site should exist after approval.');

$stmt = $db->prepare('SELECT place_id,site_code,site_name,latitude,longitude
    FROM place_campsites WHERE id = ?');
$stmt->execute([$siteId]);
$site = $stmt->fetch(PDO::FETCH_ASSOC);
$check((int) $site['place_id'] === 1 && $site['site_code'] === '12'
    && $site['site_name'] === 'North Campsite revised',
    'Approval must persist a single Site under the correct parent.');
$check(round((float) $site['latitude'], 7) === 37.25222
    && round((float) $site['longitude'], 7) === -107.2192,
    'Approved child coordinates must stay independent.');

$scoped = llama_scoped_report_load($db, 1, 'site', $siteId, 'campsite_record');
foreach (llama_site_submission_visit_keys() as $visitKey) {
    $check(!array_key_exists($visitKey,$scoped),'Personal visit data must not become Site facts: '.$visitKey);
}
$check(($scoped['site_number'] ?? '') === '12',
    'The approved Site number was not published in current answers.');
$check((string) ($scoped['site_wifi_rating'] ?? '') === '4'
    && (string) ($scoped['accessible_picnic_table'] ?? '') === '1',
    'Applicable inherited-service child observations must survive approval.');
$other = llama_site_submission_prepare($db, array_replace($payload, ['site_place_id' => 2]));
$check(!isset($other['answers']['site_wifi_rating']) && !isset($other['answers']['accessible_picnic_table'])
    && !isset($other['answers']['site_number']),
    'Changing parent type must exclude inapplicable Site observations.');
$check((int) $db->query(
    'SELECT COUNT(*) FROM scout_reports WHERE target_scope = "site"'
)->fetchColumn() === 1, 'One Site approval must record one immutable Site report.');
$check((int) $db->query(
    'SELECT COUNT(*) FROM place_report_current_answers WHERE target_scope = "place"'
)->fetchColumn() === 1, 'The parent Place report must remain untouched.');
$check((string) $db->query(
    'SELECT value_json FROM place_report_current_answers
     WHERE target_scope = "site" AND target_id = 55 AND question_key = "site_number"'
)->fetchColumn() === '"5"', 'Sibling Site answers must remain untouched.');

// Submit directly to the actual scoped Update payload builder. Browser
// filtering is not the security boundary and a fresh matching observation
// must remain independent of prefilled physical facts.
require_once dirname(__DIR__, 2) . '/app/place-report/scoped-update-review.php';
require_once dirname(__DIR__, 2) . '/app/geography.php';
$updateInput = ['report_target_scope'=>'site','report_target_source'=>'campsite_record',
    'report_target_id'=>$siteId,'visited_at'=>'2026-11-18',
    'scoped_answers_json'=>json_encode([
        ['key'=>'amenity_picnic_table','value'=>'1'],
        ['key'=>'site_wifi_rating','value'=>'4'],
        ['key'=>'accessible_picnic_table','value'=>'1'],
    ], JSON_THROW_ON_ERROR)];
$updateProposal = llama_scoped_update_build_payload($db,1,$updateInput);
$check(!isset($updateProposal['payload']['answers']['amenity_picnic_table'])
    && (string)$updateProposal['payload']['answers']['site_wifi_rating']==='4'
    && (string)$updateProposal['payload']['answers']['accessible_picnic_table']==='1'
    && !isset($updateProposal['original']['answers']['amenity_picnic_table']),
    'Scoped server skips unchanged facts but retains fresh matching observations.');
$factOnly = array_replace($updateInput,['scoped_answers_json'=>'[{"key":"amenity_picnic_table","value":"1"}]']);
$failure(static fn()=>llama_scoped_update_build_payload($db,1,$factOnly),
    'A request containing only unchanged Site facts must not become a report.');
$failure(static fn()=>llama_scoped_update_build_payload($db,2,$updateInput),
    'A Site correction must not be moved to a different parent Place.');
$check(llama_scoped_report_load($db,1,'site',$siteId,'campsite_record')===$scoped,
    'Building a sparse proposal must not write published answers.');

// All Sites is a privileged administrative operation on exact child targets.
require_once dirname(__DIR__, 2) . '/app/place-report/update-all-sites.php';
$check(!llama_update_all_sites_allowed(7) && !llama_update_all_sites_allowed(8)
    && llama_update_all_sites_allowed(9) && llama_update_all_sites_allowed(10),
    'Only Admin and Owner may bulk edit Sites.');
$bulkContext=llama_update_all_sites_context($db,1);
$check($bulkContext['site_count']===2 && !isset($bulkContext['direct']['site_number']),
    'Bulk context must omit differing Site numbers.');
$bulk=['report_target_scope'=>'site','report_target_source'=>'all_sites','report_target_id'=>1,
    'confirm_all_sites'=>'1','all_sites_count'=>2,'all_sites_targets'=>json_encode($bulkContext['site_targets']),
    'scoped_answers_json'=>'[{"key":"amenity_picnic_table","value":"1"},{"key":"amenity_grill","value":"0"}]'];
$failure(static fn()=>llama_update_all_sites_save($db,7,1,$bulk), 'Reject a forged Scout bulk save.');
$failure(static fn()=>llama_update_all_sites_save($db,9,1,array_replace($bulk,['confirm_all_sites'=>''])),
    'Reject an unconfirmed administrative bulk edit.');
$failure(static fn()=>llama_update_all_sites_save($db,9,1,array_replace($bulk,['all_sites_targets'=>'["campsite_record:55","campsite_record:999"]'])),
    'Reject a changed target list, even with the same count.');
$failure(static fn()=>llama_update_all_sites_save($db,9,1,array_replace($bulk,
    ['scoped_answers_json'=>'[{"key":"name","value":"Wrong"}]'])),
    'Reject a parent Place field in a bulk Site edit.');
$result=llama_update_all_sites_save($db,9,1,$bulk);
$check($result['sites']===2 && $result['answers']===3, 'Only differing explicitly supplied Site answers should be saved.');
foreach ([55,$siteId] as $bulkSiteId) {
    $published=llama_scoped_report_load($db,1,'site',$bulkSiteId,'campsite_record');
    $check((string)$published['amenity_picnic_table']==='1'
        && $published['amenity_grill']===false, 'Every intended Site receives explicit Yes and No.');
}
$check((string)$db->query('SELECT name FROM places WHERE id=1')->fetchColumn()==='Parent Place',
    'Bulk editing must not alter the parent Place.');
$check((int)$db->query('SELECT COUNT(*) FROM admin_audit_log')->fetchColumn()===1,
    'Bulk editing records an audit entry.');

$failure(static fn () => llama_site_submission_moderate(
    $db, $siteSubmission, 9, 'approved'
), 'The same approved Site must not be approved twice.');

$duplicate = llama_site_submission_submit($db, 7, $payload);
$failure(static fn () => llama_site_submission_moderate(
    $db, $duplicate, 9, 'approved'
), 'Duplicate Site number must block approval.');
$check((int) $db->query('SELECT COUNT(*) FROM place_campsites')->fetchColumn() === 2,
    'Duplicate approval must roll back the attempted child Site.');
$stmt = $db->prepare('SELECT status FROM place_site_submissions WHERE id = ?');
$stmt->execute([$duplicate]);
$check($stmt->fetchColumn() === 'pending', 'Failed approval must leave submission pending.');

$rejected = llama_site_submission_submit($db, 7, array_replace($payload, [
    'site_name' => 'Not published',
    'site_answers' => ['site_number' => '99','visit_length_of_stay'=>'overnight'],
]));
llama_site_submission_moderate($db, $rejected, 9, 'rejected', 'Wrong Site.');
$check((int) $db->query('SELECT COUNT(*) FROM place_campsites')->fetchColumn() === 2,
    'Reject must not publish any Site.');
$check((int) $db->query('SELECT COUNT(*) FROM scout_reports')->fetchColumn() === 1,
    'Only approved Sites may create immutable Scout Reports.');

// Published Place ID 1 and pending submission ID 1 intentionally collide.
$pendingInsert = $db->prepare('INSERT INTO place_submissions
    (id,user_id,place_id,place_name,status,submission_data) VALUES (?,?,NULL,?,?,?)');
$pendingData = json_encode(llama_place_report_build_data([
    'name'=>'Pending campground','type'=>'developed-campground','state'=>'Colorado',
    'amenity_wifi'=>'1','amenity_toilets'=>'flush',
]), JSON_THROW_ON_ERROR);
$pendingInsert->execute([1,7,'Pending campground','pending',$pendingData]);
$pendingInsert->execute([2,8,'Pending private campground','pending',$pendingData]);
$pendingInsert->execute([3,7,'Pending rejected campground','rejected',$pendingData]);
$pendingInsert->execute([4,7,'Pending revise campground','needs-changes',$pendingData]);
$choices = llama_site_parent_place_choices($db, 'Pending', 7);
$ids = array_column($choices, 'id');
$check($ids === ['pending:1','pending:4'], 'Search includes owned pending and needs-changes parents only.');
$check(($choices[0]['context']['type'] ?? '') === 'developed-campground', 'Pending selection has applicability context without a second request.');
$check(count(llama_site_parent_place_choices($db, 'Parent Place', 7)) === 1,
    'Published parent remains searchable.');
$failure(static fn () => llama_site_parent_reference($db, 'pending:2', 7), 'Other member pending parent must be private.');
$failure(static fn () => llama_site_parent_reference($db, 'pending:3', 7), 'Rejected parent must be unavailable.');
$pendingContext = llama_site_parent_reference($db, 'pending:1', 7)['context'];
$check($pendingContext['type'] === 'developed-campground'
    && ($pendingContext['amenity_wifi'] ?? '') === '1'
    && ($pendingContext['amenity_toilets'] ?? '') === 'flush',
    'Pending parent context derives from the canonical stored submission.');
// Incomplete Site drafts must persist without publishing or validating required answers.
require_once dirname(__DIR__, 2) . '/app/place-drafts.php';
$db->exec('CREATE TABLE place_drafts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
    draft_name VARCHAR(200) NOT NULL, form_data LONGTEXT NOT NULL, photos_json LONGTEXT,
    created_at DATETIME, updated_at DATETIME
) ENGINE=InnoDB');
$draftInput = ['_draft_kind'=>'site','draft_save_token'=>str_repeat('a',64),
    'site_place_id'=>'pending:1','site_parent_name'=>'Pending campground','site_name'=>'Site 20'];
$draftId = llama_place_draft_save($db,7,0,$draftInput);
$draft = llama_place_draft_for_user($db,7,$draftId);
$check($draft['draft_name'] === 'Site 20' && $draft['form_data']['site_place_id'] === 'pending:1',
    'Incomplete Site draft retains typed parent and Site name.');
$check(llama_place_draft_for_user($db,8,$draftId) === null,'Site drafts are private.');
$draftInput['site_number']='20';
$check(llama_place_draft_save($db,7,0,$draftInput)===$draftId,'Repeat save reuses the same draft.');
$check(llama_place_draft_for_user($db,7,$draftId)['form_data']['site_number']==='20','Saved answers persist.');
$failure(static fn()=>llama_place_draft_save($db,7,$draftId,
    ['draft_save_token'=>str_repeat('b',64),'name'=>'Different kind']),
    'A Place save must not overwrite a Site draft.');
$check(llama_place_draft_delete($db,7,$draftId),'Site draft can be removed after submission.');
$pendingPayload = array_replace($payload, ['site_place_id'=>'pending:1','site_name'=>'Waiting Site',
    'site_answers'=>['site_number'=>'21','visit_length_of_stay'=>'overnight']]);
$waiting = llama_site_submission_submit($db, 7, $pendingPayload);
$row = llama_site_submission_for_user($db, 7, $waiting);
$check($row['place_id'] === null && (int) $row['parent_submission_id'] === 1,
    'Pending parent is not confused with a published Place of the same ID.');
$check(in_array($waiting, array_map('intval',array_column(llama_site_submission_queue($db),'id')),true),
    'Waiting Site remains visible to moderators.');
$failure(static fn () => llama_site_submission_moderate($db, $waiting, 9, 'approved'),
    'Site cannot publish before parent approval.');
llama_site_submission_moderate($db, $waiting, 9, 'needs-changes', 'Verify the Site name.');
$check(llama_site_submission_resubmit($db, 7, $waiting, $pendingPayload) === $waiting,
    'Owned Site can be revised while parent is pending.');
$db->beginTransaction();
$db->exec("INSERT INTO places (id,name,status,type) VALUES (3,'Pending campground','active','developed-campground')");
$db->exec("UPDATE place_submissions SET place_id=3,status='approved' WHERE id=1");
llama_site_link_approved_parent($db,1,7,3);
$db->commit();
$row = llama_site_submission_for_user($db, 7, $waiting);
$check((int) $row['place_id'] === 3 && $row['status'] === 'pending',
    'Parent approval attaches the correct Place without approving the child.');
$check(llama_site_parent_reference($db, 'pending:1', 7)['place_id'] === 3,
    'Stale owned pending reference follows approval.');
$waitingSite = llama_site_submission_moderate($db, $waiting, 9, 'approved');
$stmt = $db->prepare('SELECT place_id FROM place_campsites WHERE id=?');
$stmt->execute([$waitingSite]);
$check((int) $stmt->fetchColumn() === 3, 'Site publishes only under the newly approved Parent Place.');

// Exercise the real nearest-service query against disposable fixtures.
require_once dirname(__DIR__, 2) . '/app/nearest-services.php';
$db->exec('CREATE TABLE resources (
    id BIGINT UNSIGNED PRIMARY KEY, parent_place_id BIGINT UNSIGNED NULL,
    name VARCHAR(150), latitude DECIMAL(10,7), longitude DECIMAL(11,7),
    status VARCHAR(30), is_active TINYINT
) ENGINE=InnoDB');
$db->exec('CREATE TABLE resource_services (
    resource_id BIGINT UNSIGNED, service_type VARCHAR(30),
    status VARCHAR(30), is_active TINYINT
) ENGINE=InnoDB');
$db->exec("INSERT INTO resources VALUES
    (1,NULL,'Known fuel',37.26,-107.12,'available',1),
    (2,NULL,'Closed fuel',37.25,-107.12,'closed',1),
    (3,2,'Other Place facility',37.25,-107.12,'available',1),
    (4,1,'Own Place facility',37.251,-107.12,'available',1),
    (5,NULL,'Inactive fuel',37.25,-107.12,'available',0),
    (6,NULL,'Unavailable fuel',37.25,-107.12,'available',1)");
$db->exec("INSERT INTO resource_services VALUES
    (1,'fuel','available',1),(2,'fuel','available',1),
    (3,'toilet','available',1),(4,'toilet','seasonal',1),
    (5,'fuel','available',1),(6,'fuel','temporarily_unavailable',1)");
$nearest = llama_nearest_services($db,37.25,-107.12,1);
$nearestRows = array_column($nearest['services'],null,'key');
$check($nearest['state'] === 'ready' && $nearestRows['nearest_fuel']['match']['resource_id'] === 1,
    'Nearest query excludes closed, inactive and unavailable services.');
$check($nearestRows['nearest_toilet']['match']['resource_id'] === 4
    && $nearestRows['nearest_toilet']['match']['status'] === 'seasonal',
    'Only the selected Parent Place facilities are eligible; seasonal status remains visible.');
$db->exec("ALTER TABLE resources ADD COLUMN access_policy VARCHAR(32) NOT NULL DEFAULT 'unknown'");
$db->exec("INSERT INTO resources VALUES (7,NULL,'Pending campground toilet',37.25,-107.12,'unknown',1,'registered_guests')");
$db->exec("INSERT INTO resource_services VALUES (7,'toilet','unknown',1)");
$standalone = array_column(llama_nearest_services($db,37.25,-107.12)['services'],null,'key');
$check($standalone['nearest_toilet']['match'] === null,
    'An unassociated/pending Site cannot discover another Place facility or guest-only standalone pin.');
$db->exec('DELETE FROM resource_services WHERE resource_id=7; DELETE FROM resources WHERE id=7');
$check(llama_nearest_services($db,null,null)['state'] === 'no_coordinates',
    'Missing Site coordinates are never replaced with Parent Place GPS.');

// Separate OSM snapshot import and mixed-source nearest ranking.
$db->exec((string) file_get_contents(dirname(__DIR__, 2) . '/tools/migrations/20261127_osm_nearest_services.sql'));
$db->exec('ALTER TABLE osm_nearest_services ADD COLUMN IF NOT EXISTS address_tags JSON NULL');
$check(!llama_osm_nearest_ready($db), 'Empty OSM layer must not claim coverage.');
$snapshot = static function (array $rows, bool $complete = true, string $date = '2026-11-20', string $region = 'colorado') {
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, json_encode(llama_osm_nearest_header($region,$date)) . "\n");
    foreach ($rows as $row) fwrite($stream, json_encode($row) . "\n");
    if ($complete) fwrite($stream, json_encode(['end'=>true,'count'=>count($rows)]) . "\n");
    rewind($stream);
    return $stream;
};
$osmRow = static fn ($id,$type,$name,$lat,$lon) => ['osm_type'=>'node','osm_id'=>$id,
    'service_type'=>$type,'name'=>$name,'latitude'=>$lat,'longitude'=>$lon];
$osmRows = [
    $osmRow(1,'fuel','Closer OSM fuel',37.255,-107.12),
    $osmRow(2,'hospital','Mapped hospital',37.3,-107.12),
    $osmRow(3,'town','Mapped town',37.29,-107.12),
    $osmRow(4,'alcohol_sales','Mapped store',37.28,-107.12),
    $osmRow(5,'toilet','Tied OSM toilet',37.251,-107.12),
];
$check(llama_osm_nearest_import($db,$snapshot($osmRows)) === 5,'Complete OSM snapshot imports.');
$mixed = llama_nearest_services($db,37.25,-107.12,1);
$byKey = array_column($mixed['services'],null,'key');
$check($mixed['osm_data_loaded'] && $byKey['nearest_fuel']['match']['source'] === 'OpenStreetMap'
    && $byKey['nearest_fuel']['match']['osm_id'] === 1
    && $byKey['nearest_fuel']['match']['resource_id'] === null,
    'Closer OSM result retains distinct source identity.');
$check($byKey['nearest_toilet']['match']['source'] === 'Llama Scout',
    'Exact tie prefers original Scout resource.');
$check($byKey['nearest_hospital']['match']['name'] === 'Mapped hospital'
    && $byKey['nearest_town']['supported'] && $byKey['nearest_alcohol_sales']['supported'],
    'Imported reference layer supplies previously unsupported categories.');
$failure(static fn () => llama_osm_nearest_import($db,$snapshot([$osmRows[0]],false)),
    'Truncated snapshot must roll back.');
$check((int)$db->query('SELECT COUNT(*) FROM osm_nearest_services')->fetchColumn() === 5,
    'Failed import preserves old snapshot.');
$failure(static fn () => llama_osm_nearest_import($db,$snapshot([$osmRows[0]],true,'2026-11-19')),
    'Older regional snapshot cannot overwrite newer data.');
llama_osm_nearest_import($db,$snapshot([$osmRows[0]],true,'2026-11-21'));
$check((int)$db->query('SELECT COUNT(*) FROM osm_nearest_services')->fetchColumn() === 1,
    'Refresh removes stale regional POIs.');
$check((int)$db->query('SELECT COUNT(*) FROM resources')->fetchColumn() === 6,
    'OSM import never mutates Scout resources.');
$check(llama_osm_nearest_regions($db)[0]['snapshot_date'] === '2026-11-21',
    'Public download index lists current regional snapshot.');
echo "PASS: Site submit, revision, rejection, one-target approval, immutable/current answers, duplicates and rollback in MariaDB.\n";


 // #386: compare the same 79-Site, four-answer workload with and without
 // transaction-scoped target verification. All writes use real services.
 $db->exec("INSERT INTO places (id,name,status,type) VALUES (400,'Bulk fixture','active','developed-campground')");
 $insert = $db->prepare("INSERT INTO place_campsites (id,place_id,site_code,site_name,is_active) VALUES (?,?,?,?,?)");
 for ($id=10000; $id<10079; $id++) $insert->execute([$id,400,(string)$id,'Bulk Site',1]);
 $insert->execute([10079,2,'Foreign','Foreign Site',1]);
 $insert->execute([10080,400,'Inactive','Inactive Site',0]);
 $keys = ['amenity_fire_ring'=>'1','amenity_grill'=>'0','amenity_picnic_table'=>'1','amenity_lantern_post'=>'0'];
 $selectCount = static fn(): int => (int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
 $write = static function ($proof=null) use ($db,$keys): void {
     for ($id=10000; $id<10079; $id++) {
         foreach ($keys as $key=>$value) {
             llama_scoped_report_save($db,400,'site',$id,'campsite_record',$key,$value,$proof);
         }
     }
 };
 $db->beginTransaction();
 $before = $selectCount();
 $write();
 $ordinary = $selectCount()-$before;
 $db->rollBack();
 $check((int)$db->query("SELECT COUNT(*) FROM place_report_scoped_answers WHERE place_id=400")->fetchColumn()===0,'Baseline writes roll back.');
 $failure(static fn()=>LlamaLockedReportSites::with($db,400,static fn()=>null),'Batch requires transaction.');
 $db->beginTransaction();
 $before = $selectCount();
 $escaped = LlamaLockedReportSites::with($db,400,static function ($proof) use ($write) {
     $write($proof);
     return $proof;
 });
 $batched = $selectCount()-$before;
 $failure(static fn()=>$escaped->assertTarget($db,400,'site','campsite_record',10000),'Expired proof cannot be reused.');
 LlamaLockedReportSites::with($db,400,static function ($proof) use ($db,$failure): void {
     $failure(static fn()=>$proof->assertTarget($db,400,'site','campsite_record',10079),'Foreign Site rejected.');
     $failure(static fn()=>$proof->assertTarget($db,400,'site','campsite_record',10080),'Inactive Site rejected.');
     $failure(static fn()=>$proof->assertTarget($db,400,'site','map_feature',10000),'Wrong target source rejected.');
     $failure(static fn()=>$proof->assertTarget($db,2,'site','campsite_record',10000),'Wrong Place rejected.');
 });
 $db->commit();
 $check($batched < $ordinary*0.65,"Batch reduces SELECT workload: $ordinary -> $batched.");
 $check((int)$db->query("SELECT COUNT(*) FROM place_report_scoped_answers WHERE place_id=400")->fetchColumn()===316,'All 316 scoped writes committed.');
 $check((int)$db->query("SELECT COUNT(*) FROM place_report_current_answers WHERE place_id=400")->fetchColumn()===316,'All 316 canonical mirrors committed.');
 echo "PASS: 79 Sites / 316 answers; SELECT workload $ordinary -> $batched.\n";


// Manual publication checks the normalized identifier even if the original
// submission was entered with another spelling or before the Site existed.
$duplicatePayload = array_replace($payload, ['site_name'=>'Another name',
    'site_answers'=>array_replace($payload['site_answers'],['site_number'=>'012'])]);
$duplicate = llama_site_submission_submit($db,7,$duplicatePayload);
$failure(static fn()=>llama_site_submission_moderate($db,$duplicate,9,'approved'),
    'Leading zero must not bypass Site duplicate protection.');
$db->exec("INSERT INTO place_campsites (place_id,site_name,is_active) VALUES (2,'Roadside Site',0)");
$check(count(llama_site_creation_candidates($db,2,'','roadside site'))===1,
    'Archived named Site remains protected');
$check(!llama_site_creation_candidates($db,1,'','roadside site'),
    'Names at another Place are independent');
$db->exec("INSERT INTO place_campsites (place_id,site_code,site_name) VALUES (2,'024','24 (Elk)')");
$loopSite = (int)$db->lastInsertId();
$db->exec("INSERT INTO place_report_current_answers
    (place_id,target_scope,target_source,target_id,question_key,answer_state,value_json)
    VALUES (2,'site','campsite_record',$loopSite,'site_loop','answered','\"ELK\"')");
$check(count(llama_site_creation_candidates($db,2,'24','Site 24','Elk Loop'))===1,
    'Same loop aliases are duplicate candidates');
$check(!llama_site_creation_candidates($db,2,'24','Site 24','MULE'),
    'Explicit distinct loops are allowed');
$check(count(llama_site_creation_candidates($db,2,'24','Site 24'))===1,
    'Unknown loop does not bypass protection');
echo "PASS: normalized manual Site duplicate protection.\n";


// Exercise the real profile save transaction on the disposable database.
require_once dirname(__DIR__,2).'/app/community-profiles.php';
$db->exec('CREATE TABLE community_profiles (
    user_id BIGINT UNSIGNED PRIMARY KEY, is_public TINYINT DEFAULT 0,
    bio TEXT, location TEXT, squad TEXT, website_url TEXT, instagram_url TEXT,
    facebook_url TEXT, bluesky_url TEXT, youtube_url TEXT, tiktok_url TEXT,
    other_social_url TEXT, camping_style TEXT, favorite_places TEXT,
    favorite_camping_music TEXT, primary_image_id BIGINT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB');
$db->exec('ALTER TABLE users ADD COLUMN timezone VARCHAR(100) NULL');
$db->exec((string)file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261205_profile_camping_setups.sql'));
$db->exec((string)file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261205_profile_camping_setups.sql'));
$profileInput=['timezone'=>'America/Denver','camping_style'=>'Overlanding','is_public'=>'1',
    'camping_setups_present'=>'1','camping_setups'=>['tent','car_camping']];
llama_profile_save($db,7,$profileInput);
$profile=llama_community_profile($db,7);
$check(llama_public_camping_setup_labels($profile)===['Tent','Car Camping']
    && $profile['camping_style']==='Overlanding','Multiple setups and existing style save independently.');
$legacyInput=$profileInput;
unset($legacyInput['camping_setups_present'],$legacyInput['camping_setups']);
llama_profile_save($db,7,$legacyInput);
$check(llama_camping_setup_decode(llama_community_profile($db,7)['camping_setups'])===['tent','car_camping'],
    'Old profile form cannot clear new preferences.');
$failure(static fn()=>llama_profile_save($db,7,array_replace($profileInput,['camping_setups'=>['bogus']])),
    'Invalid setup rejected before update.');
llama_profile_save($db,7,array_replace($profileInput,['is_public'=>'0']));
$private=llama_community_profile($db,7);
$check(llama_public_camping_setup_labels($private)===[] && llama_camping_setup_decode($private['camping_setups'])===['tent','car_camping'],
    'Private profile retains selections without sharing.');
unset($profileInput['camping_setups']);
llama_profile_save($db,7,$profileInput);
$check(llama_community_profile($db,7)['camping_setups']===null,'All choices can be cleared.');
echo "PASS: Profile setup migration, persistence, privacy and clear behavior.\n";


// Real Site activity comes from the approved immutable report, not mutable
// current answers, pending submissions, or any check-in table.
require_once dirname(__DIR__,2).'/app/community-activity.php';
$db->exec("ALTER TABLE users ADD COLUMN status VARCHAR(30) NOT NULL DEFAULT 'active'");
llama_profile_save($db,7,array_replace($profileInput,['camping_setups'=>['tent','car_camping']]));
$activitySiteId=(int)$db->query("SELECT target_id FROM scout_reports WHERE place_id=1 AND target_scope='site' ORDER BY id LIMIT 1")->fetchColumn();
$activity=llama_community_activity($db,1,$activitySiteId,7,true);
$check(count($activity)===1 && $activity[0]['action']==='Added Site'
    && $activity[0]['stay']==='Overnight' && $activity[0]['setups']===['Tent','Car Camping'],
    'Exact approved Site activity includes actual stay and shared profile preferences.');
$check(llama_community_activity($db,1,$activitySiteId,7,false)===[],'No Complete Access, no Site feed.');
$check(llama_community_activity($db,1,$activitySiteId,0,true)===[],'Guest cannot read Site history.');
$check(llama_community_activity($db,1,null,7)===[],'Parent Place activity cannot contain child Site reports.');
$failure(static fn()=>llama_community_activity($db,2,$activitySiteId,7,true),'Reject unrelated Site target.');
echo "PASS: Community Activity exact target, approved history and Complete Access.\n";


// Exercise actual active stay storage, expiry, moves, privacy and owner checkout.
require_once dirname(__DIR__,2).'/app/site-occupancy.php';
$db->exec((string)file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261205_site_occupancy.sql'));
$db->exec((string)file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261205_site_occupancy.sql'));
llama_site_occupancy_store($db,7,1,55,3);
$check(llama_site_occupancy_ids($db,1,[55,56])===[55=>true],'Anonymous occupied ID only, no identity or timestamp');
$check(llama_site_occupancy_ids($db,1,[56])===[] && llama_site_occupancy_ids($db,2,[55])===[],'Exact authorized visible IDs only');
$check(llama_site_occupancy_own($db,8,1,55)===null,'Other accounts cannot read private expiry');
$rows=[['id'=>55,'latitude'=>37.25,'longitude'=>-107.87],['id'=>56,'latitude'=>37.26,'longitude'=>-107.88]];
$catalog=llama_site_occupancy_catalog($db,1,$rows,true);
$check($catalog[0]['occupancy_status']==='possibly_occupied' && $catalog[1]['occupancy_status']==='unknown'
    && !isset($catalog[0]['user_id'],$catalog[0]['expires_at']), 'Boolean-style status only');
$check(llama_site_occupancy_catalog($db,1,$rows,false)===$rows,'No public/member-only data bypass');
llama_site_occupancy_checkout($db,8,1,55);
$check(llama_site_occupancy_ids($db,1,[55])===[55=>true],'Cannot check out another account');
llama_site_occupancy_store($db,7,1,56,1);
$check(llama_site_occupancy_ids($db,1,[55,56])===[56=>true],'Moving replaces previous stay');
llama_site_occupancy_store($db,7,1,56,5);
$check((int)$db->query('SELECT TIMESTAMPDIFF(DAY,UTC_TIMESTAMP(),expires_at) FROM site_occupancy_stays WHERE user_id=7')->fetchColumn()>=4,'Update remaining nights');
$db->exec('UPDATE site_occupancy_stays SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE user_id=7');
$check(llama_site_occupancy_ids($db,1,[56])===[] && llama_site_occupancy_own($db,7,1,56)===null,'Expires without cron');
llama_site_occupancy_store($db,7,1,56,2);
llama_site_occupancy_checkout($db,7,1,56);
$check(llama_site_occupancy_ids($db,1,[56])===[],'Early checkout');
echo "PASS: anonymous Site occupancy MariaDB migration, storage, scope, expiry and checkout.\n";


// Official inventory: canonical Sites, no GPS, no duplicates, no inferred ranges from counts.
require_once dirname(__DIR__,2).'/app/site-inventory-import.php';
$db->exec("INSERT INTO places (id,name,status,type) VALUES (901,'Inventory fixture','active','developed-campground')");
$db->exec("INSERT INTO place_campsites (place_id,site_code,site_name,is_active) VALUES (901,'A1','Curated archived',0)");
$url='https://example.org/official-map.pdf';
$rv='A01,A02,B03';$tent='E01,F01';
$plan=llama_site_inventory_plan($db,901,$rv,$tent,$url);
$check(count($plan['rows'])===5 && count($plan['rows'][0]['matches'])===1,'Archived A1 collides with A01.');
$failure(static fn()=>llama_site_inventory_import($db,901,9,$rv,$tent,$url,$plan['signature'],false),'Unconfirmed inventory rejected.');
$failure(static fn()=>llama_site_inventory_parse('A01-A07','',$url),'Ranges cannot generate Sites.');
$failure(static fn()=>llama_site_inventory_parse('A01','A1',$url),'Duplicate identifiers rejected.');
$failure(static fn()=>llama_site_inventory_parse('A02','','http://example.org/map'),'Insecure source URL rejected.');
$result=llama_site_inventory_import($db,901,9,$rv,$tent,$url,$plan['signature'],true);
$check($result===['added'=>4,'held'=>1],'Four exact identifiers created, archived match held.');
$check((int)$db->query("SELECT COUNT(*) FROM place_campsites WHERE place_id=901 AND latitude IS NULL AND longitude IS NULL AND map_feature_id IS NULL AND is_active=1")->fetchColumn()===4,'Unmapped canonical Sites.');
$check((int)$db->query("SELECT COUNT(*) FROM place_campsites WHERE place_id=901 AND site_type='rv_site'")->fetchColumn()===2,'RV Site type saved.');
$check((int)$db->query("SELECT COUNT(*) FROM place_campsites WHERE place_id=901 AND site_type='tent_site'")->fetchColumn()===2,'Tent Site type saved.');
$check((int)$db->query("SELECT COUNT(*) FROM place_campsite_facts f JOIN place_campsites s ON s.id=f.campsite_id WHERE s.place_id=901 AND f.source_url='https://example.org/official-map.pdf'")->fetchColumn()===4,'Source map provenance on every Site.');
$failure(static fn()=>llama_site_inventory_import($db,901,9,$rv,$tent,$url,$plan['signature'],true),'Stale review rejected.');
$again=llama_site_inventory_plan($db,901,$rv,$tent,$url);
$check(llama_site_inventory_import($db,901,9,$rv,$tent,$url,$again['signature'],true)===['added'=>0,'held'=>5],'Repeated review creates no duplicates.');
$check($db->query("SELECT site_name FROM place_campsites WHERE place_id=901 AND site_code='A1'")->fetchColumn()==='Curated archived','Archived curated record unchanged.');
$db->exec("INSERT INTO places (id,name,status,type) VALUES (902,'Sinkhole-style inventory fixture','active','developed-campground')");
$db->exec("INSERT INTO place_campsites (place_id,site_code,site_name,is_active) VALUES (902,'001','Curated archived',0)");
$range='001-013';
$rangePlan=llama_site_inventory_plan($db,902,'','',$url,$range);
$check(count($rangePlan['rows'])===13 && $rangePlan['rows'][12]['code']==='013' && $rangePlan['rows'][0]['type']===null,'Explicit numeric range preserves identifiers and unspecified type.');
$failure(static fn()=>llama_site_inventory_parse('001','',$url,'1-13'),'Overlapping numeric identifiers rejected.');
$failure(static fn()=>llama_site_inventory_parse('','',$url,'1-101'),'Oversized range rejected.');
$failure(static fn()=>llama_site_inventory_parse('','',$url,'013-001'),'Descending range rejected.');
$failure(static fn()=>llama_site_inventory_parse('','',$url,'001-13'),'Inconsistent padding rejected.');
$check(llama_site_inventory_import($db,902,9,'','',$url,$rangePlan['signature'],true,$range)===['added'=>12,'held'=>1],'Missing range adds only absent identities.');
$check((int)$db->query("SELECT COUNT(*) FROM place_campsites WHERE place_id=902 AND is_active=1 AND site_type IS NULL AND raw_site_type IS NULL AND latitude IS NULL AND longitude IS NULL")->fetchColumn()===12,'No guessed accommodation type or GPS.');
$againRange=llama_site_inventory_plan($db,902,'','',$url,$range);
$check(llama_site_inventory_import($db,902,9,'','',$url,$againRange['signature'],true,$range)===['added'=>0,'held'=>13],'Repeat range import creates no duplicates.');
echo "PASS: reviewed official Site inventory import and duplicate protection.\n";

$mappedPlan=llama_site_inventory_plan($db,901,'','',$url,'GIS-001');
$db->beginTransaction();
try {
    $mapped=llama_site_inventory_apply($db,901,9,$mappedPlan,'Universal Importer',['GIS-001'=>['latitude'=>30.0024,'longitude'=>-84.4772]]);
    $db->commit();
} catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
$check(count($mapped['added'])===1,'Mapped new Site created');
$mappedId=(int)$mapped['added'][0]['id'];
$pin=$db->query('SELECT latitude,longitude FROM place_campsites WHERE id='.$mappedId)->fetch(PDO::FETCH_ASSOC);
$check(abs((float)$pin['latitude']-30.0024)<0.00001 && abs((float)$pin['longitude']+84.4772)<0.00001,'Reviewed coordinates stored in canonical Site');
$mappedAgain=llama_site_inventory_plan($db,901,'','',$url,'GIS-001');
$db->beginTransaction();
try {
    $repeat=llama_site_inventory_apply($db,901,9,$mappedAgain,'Universal Importer',['GIS-001'=>['latitude'=>31,'longitude'=>-85]]);
    $db->commit();
} catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
$check(!$repeat['added'] && count($repeat['held'])===1,'Existing mapped Site not duplicated or overwritten');
$pin=$db->query('SELECT latitude,longitude FROM place_campsites WHERE id='.$mappedId)->fetch(PDO::FETCH_ASSOC);
$check(abs((float)$pin['latitude']-30.0024)<0.00001,'Existing Site pin preserved');
echo "PASS: reviewed Site coordinates applied only to new identities.\n";



// Provider draft import must use real transactional writes without publishing.
require_once dirname(__DIR__,2).'/app/shop-provider-import.php';
$db->exec("CREATE TABLE shop_products (id BIGINT AUTO_INCREMENT PRIMARY KEY,slug VARCHAR(200) UNIQUE,name VARCHAR(200),status VARCHAR(30),product_type VARCHAR(100),requires_shipping TINYINT,sort_order INT,description TEXT,primary_image_url VARCHAR(255))");
$db->exec("CREATE TABLE shop_product_options (id BIGINT AUTO_INCREMENT PRIMARY KEY,product_id BIGINT,option_position INT,option_name VARCHAR(100))");
$db->exec("CREATE TABLE shop_product_option_values (id BIGINT AUTO_INCREMENT PRIMARY KEY,option_id BIGINT,option_value VARCHAR(150),sort_order INT)");
$db->exec("CREATE TABLE shop_product_variants (id BIGINT AUTO_INCREMENT PRIMARY KEY,product_id BIGINT,sku VARCHAR(120) UNIQUE,name VARCHAR(200),option_one_name VARCHAR(100),option_one_value VARCHAR(150),option_two_name VARCHAR(100),option_two_value VARCHAR(150),option_three_name VARCHAR(100),option_three_value VARCHAR(150),price_cents INT,currency VARCHAR(10),track_inventory TINYINT,inventory_quantity INT,allow_backorder TINYINT,fulfillment_type VARCHAR(30),fulfillment_provider VARCHAR(30),fulfillment_product_id VARCHAR(100),fulfillment_variant_id VARCHAR(100),fulfillment_data TEXT,is_active TINYINT,sort_order INT)");
$db->exec("CREATE TABLE shop_product_variant_values (variant_id BIGINT,option_id BIGINT,option_value_id BIGINT,sort_order INT)");
$db->exec("CREATE TABLE shop_product_images (id BIGINT AUTO_INCREMENT PRIMARY KEY,product_id BIGINT,image_url VARCHAR(255),alt_text VARCHAR(255),is_primary TINYINT,sort_order INT)");
$source=['sync_product'=>['id'=>12345,'name'=>'Embroidered Scout Jacket','thumbnail_url'=>'https://files.cdn.printful.com/mockup/jacket.jpg'],
    'sync_variants'=>[
        ['id'=>12346,'sync_product_id'=>12345,'variant_id'=>10,'name'=>'Black S','sku'=>'PROVIDER-J-B-S','retail_price'=>'39.95','currency'=>'USD','synced'=>true,'availability_status'=>'active'],
        ['id'=>12347,'sync_product_id'=>12345,'variant_id'=>11,'name'=>'Navy M','sku'=>'PROVIDER-J-N-M','retail_price'=>'42.00','currency'=>'USD','synced'=>true,'availability_status'=>'out_of_stock'],
    ]];
$plan=llama_shop_import_plan('printful','12345',$source,[12346=>['Color'=>'Black','Size'=>'S'],12347=>['Color'=>'Navy','Size'=>'M']]);
$import=llama_shop_import_create($db,9,$plan,'Outerwear',false);
$draft=admin_shop_product($db,$import);
$variants=admin_shop_product_variants($db,$import);
$check($draft['status']==='draft'&&(int)$draft['requires_shipping']===1&&$draft['primary_image_url']===$plan['thumbnail'],'Product draft stays private with its provider mockup');
$check(count($variants)===2&&(int)$variants[0]['price_cents']===3995&&$variants[0]['fulfillment_product_id']==='12345'&&$variants[1]['fulfillment_variant_id']==='12347','Exact prices and fulfillment identities persisted, no cartesian variants');
$check((int)$variants[0]['is_active']===1&&(int)$variants[1]['is_active']===0,'Unavailable provider variant is not active');
$check((int)$db->query('SELECT COUNT(*) FROM shop_product_variant_values')->fetchColumn()===4,'Exact option links persisted');
$failure(static fn()=>llama_shop_import_create($db,9,$plan,'Outerwear',false),'Duplicate provider product blocked');
$check((int)$db->query('SELECT COUNT(*) FROM shop_products')->fetchColumn()===1,'Second import creates no duplicate');
echo "PASS: provider draft transaction, exact variant mapping and duplicate protection.\n";

 
// Catalog ordering uses the complete active/draft order, protects archived
// products, and cannot be overwritten by a regular product-detail save.
$db->exec("ALTER TABLE shop_products ADD short_description VARCHAR(500) NULL, ADD is_featured TINYINT DEFAULT 0");
$second = admin_shop_create_product($db, 9, ['name' => 'Second product']);
$archived = admin_shop_create_product($db, 9, ['name' => 'Retired product']);
$db->exec("UPDATE shop_products SET status='archived',sort_order=40 WHERE id=" . $archived);
$third = admin_shop_create_product($db, 9, ['name' => 'Third product']);
$check((int) admin_shop_product($db, $third)['sort_order'] === 41, 'New draft appends to existing catalog');
$initialOrder = admin_shop_catalog_order_ids($db);
$check($initialOrder === [$import, $second, $third], 'Current order contains active and draft products, not archived products');
$token = admin_shop_catalog_order_token($initialOrder);
$failure(static fn() => admin_shop_reorder_products($db, 9, [$import, $second, $second], $token), 'Duplicate or missing product rejected');
$failure(static fn() => admin_shop_reorder_products($db, 9, [$import, $second, $archived], $token), 'Archived product rejected');
$check(admin_shop_catalog_order_ids($db) === $initialOrder, 'Invalid reorder never modifies catalog');
admin_shop_reorder_products($db, 9, [$third, $import, $second], $token);
$check(admin_shop_catalog_order_ids($db) === [$third, $import, $second], 'Reviewed order saved');
$check((int) admin_shop_product($db, $archived)['sort_order'] === 40, 'Archived product remains untouched');
$failure(static fn() => admin_shop_reorder_products($db, 9, $initialOrder, $token), 'Stale reorder rejected');
admin_shop_save_product($db, 9, $import, ['name' => 'Edited jacket', 'status' => 'draft', 'product_type' => 'Outerwear', 'requires_shipping' => 1, 'sort_order' => 999]);
$check(admin_shop_catalog_order_ids($db) === [$third, $import, $second], 'Product details cannot reset catalog order');
echo "PASS: catalog ordering, append, stale and duplicate protection.\n";

$db->exec("UPDATE shop_products SET is_featured=1 WHERE id=" . $second);
$featuredOrder = admin_shop_catalog_order_ids($db);
$check($featuredOrder === [$second, $third, $import], 'Featured precedence matches public storefront');
$featuredToken = admin_shop_catalog_order_token($featuredOrder);
$failure(static fn() => admin_shop_reorder_products($db, 9, [$third, $second, $import], $featuredToken), 'Cannot move regular product ahead of featured product');
admin_shop_reorder_products($db, 9, [$second, $import, $third], $featuredToken);
$check(admin_shop_catalog_order_ids($db) === [$second, $import, $third], 'Can reorder within featured and regular groups');


// The Shop card must always use the first gallery image, even when a
// provider mockup remains in the legacy product-level cover field.
require_once dirname(__DIR__,2).'/app/public-shop.php';
require_once dirname(__DIR__,2).'/app/admin-shop-image-order.php';
$db->exec("UPDATE shop_products SET status='active' WHERE id=" . $import);
$photoInsert = $db->prepare("INSERT INTO shop_product_images (product_id,image_url,alt_text,is_primary,sort_order) VALUES (?,?,NULL,?,?)");
$photoInsert->execute([$import,'/uploads/shop-products/model.jpg',0,2]);
$modelPhoto = (int) $db->lastInsertId();
$photoInsert->execute([$import,'/uploads/shop-products/outdoors.jpg',0,3]);
$outdoorPhoto = (int) $db->lastInsertId();
$cover = static function () use ($db,$import): string {
    foreach (public_shop_products($db) as $product) {
        if ((int) $product['id'] === $import) return (string) $product['display_image'];
    }
    throw new RuntimeException('Published product not found.');
};
admin_shop_swap_product_photo_position($db,9,$import,$modelPhoto,1);
$check($cover()==='/uploads/shop-products/model.jpg' && admin_shop_product($db,$import)['primary_image_url']===$cover(), 'Reorder synchronizes the catalog card and gallery hero');
$db->prepare("UPDATE shop_products SET primary_image_url=? WHERE id=?")->execute([$plan['thumbnail'],$import]);
$check($cover()==='/uploads/shop-products/model.jpg', 'Stale provider mockup cannot override actual primary gallery image');
admin_shop_swap_product_photo_position($db,9,$import,$outdoorPhoto,3);
$check(admin_shop_product($db,$import)['primary_image_url']===$cover(), 'No-op gallery save repairs stale cover');
admin_shop_swap_product_photo_position($db,9,$import,$outdoorPhoto,1);
$check($cover()==='/uploads/shop-products/outdoors.jpg' && admin_shop_product($db,$import)['primary_image_url']===$cover(), 'Another photo becomes the primary in both places');
$db->prepare("UPDATE shop_products SET status='active',primary_image_url=? WHERE id=?")->execute(['https://example.com/legacy.jpg',$second]);
$legacy = array_values(array_filter(public_shop_products($db), static fn(array $product): bool => (int) $product['id'] === $second));
$check($legacy[0]['display_image']==='https://example.com/legacy.jpg', 'Products with no gallery retain their existing cover');
echo "PASS: gallery primary positions and Shop cover stay in sync.\n";
