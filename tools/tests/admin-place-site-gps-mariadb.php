<?php

declare(strict_types=1);

// This test refuses all non-disposable databases.
$dsn = (string) getenv('LLAMA_ADMIN_SITE_TEST_DSN');
if (!str_contains($dsn, 'dbname=llama_admin_site_test')) {
    throw new RuntimeException('A dedicated llama_admin_site_test database is required.');
}

require_once dirname(__DIR__, 2) . '/app/admin-place-sites.php';

$db = new PDO(
    $dsn, (string) getenv('LLAMA_ADMIN_SITE_TEST_USER'),
    (string) getenv('LLAMA_ADMIN_SITE_TEST_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
     PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$check = static function (bool $pass, string $message): void {
    if (!$pass) throw new RuntimeException('FAIL: ' . $message);
};

$db->exec('CREATE TABLE place_campsites (
    id BIGINT PRIMARY KEY,
    place_id BIGINT NOT NULL,
    site_name VARCHAR(120),
    latitude DECIMAL(10,7) NULL,
    longitude DECIMAL(11,7) NULL,
    map_feature_id BIGINT NULL,
    is_active TINYINT NOT NULL DEFAULT 1
) ENGINE=InnoDB');
$db->exec('CREATE TABLE admin_audit_log (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    actor_user_id BIGINT,
    target_user_id BIGINT NULL,
    action VARCHAR(120),
    summary VARCHAR(255),
    metadata LONGTEXT NULL,
    ip_address VARCHAR(64) NULL
) ENGINE=InnoDB');
$db->exec("INSERT INTO place_campsites
    (id,place_id,site_name,latitude,longitude,map_feature_id)
    VALUES
    (12,1,'Unmapped site',37.2500000,-107.2200000,NULL),
    (13,1,'Mapped site',37.2800000,-107.2900000,77),
    (14,2,'Wrong Place',NULL,NULL,NULL)");

$location = static function (int $id) use ($db): array {
    $stmt = $db->prepare('SELECT latitude, longitude FROM place_campsites WHERE id = ?');
    $stmt->execute([$id]);
    return (array) $stmt->fetch(PDO::FETCH_ASSOC);
};

$first = $location(12);
$db->beginTransaction();
$changed = admin_place_save_selected_site_coordinates($db, 9, 1, 12, [
    'admin_site_coordinates_changed' => '0',
    'site_coordinates' => '38.0000, -108.0000',
]);
$db->commit();
$check($changed === false && $location(12) === $first,
    'Untouched coordinates must not be rewritten.');

$db->beginTransaction();
$changed = admin_place_save_selected_site_coordinates($db, 9, 1, 12, [
    'admin_site_coordinates_changed' => '1',
    'site_coordinates' => '37.2522200, -107.2192000',
]);
$db->commit();
$check($changed === true, 'Unmapped Site coordinate save did not report a change.');
$saved = $location(12);
$check(round((float) $saved['latitude'], 7) === 37.25222
    && round((float) $saved['longitude'], 7) === -107.2192,
    'MariaDB did not save child Site coordinates.');

$invalid = false;
$db->beginTransaction();
try {
    admin_place_save_selected_site_coordinates($db, 9, 1, 12, [
        'admin_site_coordinates_changed' => '1',
        'site_coordinates' => '95, -107',
    ]);
} catch (InvalidArgumentException) {
    $invalid = true;
}
$db->rollBack();
$check($invalid && $location(12) === $saved,
    'Invalid GPS must be rejected without corrupting existing Site location.');

$mappedDenied = false;
$db->beginTransaction();
try {
    admin_place_save_selected_site_coordinates($db, 9, 1, 13, [
        'admin_site_coordinates_changed' => '1',
        'site_coordinates' => '37.30000, -107.30000',
    ]);
} catch (InvalidArgumentException) {
    $mappedDenied = true;
}
$db->rollBack();
$check($mappedDenied && round((float) $location(13)['latitude'], 7) === 37.28,
    'Mapped Site GPS must not bypass the map editor.');

$otherPlaceDenied = false;
$db->beginTransaction();
try {
    admin_place_save_selected_site_coordinates($db, 9, 1, 14, [
        'admin_site_coordinates_changed' => '1',
        'site_coordinates' => '37.30000, -107.30000',
    ]);
} catch (InvalidArgumentException) {
    $otherPlaceDenied = true;
}
$db->rollBack();
$check($otherPlaceDenied && $location(14)['latitude'] === null,
    'Site coordinates must not save to another Place.');

$db->beginTransaction();
admin_place_save_selected_site_coordinates($db, 9, 1, 12, [
    'admin_site_coordinates_changed' => '1',
    'site_coordinates' => '37.3500000, -107.3500000',
]);
$db->rollBack();
$check($location(12) === $saved,
    'Database rollback must reverse Site coordinates and audit entries.');

$db->beginTransaction();
admin_place_save_selected_site_coordinates($db, 9, 1, 12, [
    'admin_site_coordinates_changed' => '1',
    'site_coordinates' => '',
]);
$db->commit();
$check($location(12)['latitude'] === null && $location(12)['longitude'] === null,
    'Clearing an unmapped Site location must preserve a valid NULL/NULL pair.');
$check((int) $db->query(
    "SELECT COUNT(*) FROM admin_audit_log WHERE action = 'place.site_location_updated'"
)->fetchColumn() === 2, 'Committed Site coordinate changes must be audited once each.');

echo "PASS: MariaDB Site GPS save, parent isolation, mapped pin guard, clear, audit and rollback.\n";

 
// #335: bounded read cost, canonical precedence, zero/No, owner isolation,
// empty galleries and deterministic image ordering on actual MariaDB.
require_once dirname(__DIR__, 2) . '/app/place-campsite-media.php';
$db->exec("CREATE TABLE place_report_scoped_answers (
    place_id BIGINT, scope_type VARCHAR(20), scope_source VARCHAR(40),
    scope_id BIGINT, field_key VARCHAR(100), value_json LONGTEXT
) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_report_current_answers (
    place_id BIGINT, target_scope VARCHAR(20), target_source VARCHAR(40),
    target_id BIGINT, question_key VARCHAR(100), answer_state VARCHAR(20), value_json LONGTEXT
) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_campsite_images (
    id BIGINT PRIMARY KEY, place_id BIGINT, campsite_id BIGINT,
    src VARCHAR(255), alt_text VARCHAR(255), is_featured TINYINT, sort_order INT
) ENGINE=InnoDB");
$siteInsert = $db->prepare('INSERT INTO place_campsites (id,place_id,site_name,is_active) VALUES (?,1,?,1)');
$legacyInsert = $db->prepare("INSERT INTO place_report_scoped_answers VALUES
    (1,'site','campsite_record',?,'connectivity_att','5')");
$currentInsert = $db->prepare("INSERT INTO place_report_current_answers VALUES
    (1,'site','campsite_record',?,'connectivity_att','answered','0')");
for ($id=100; $id<220; $id++) {
    $siteInsert->execute([$id,'Site '.$id]);
    $legacyInsert->execute([$id]);
    $currentInsert->execute([$id]);
}
$db->exec("INSERT INTO place_report_scoped_answers VALUES
    (2,'site','campsite_record',100,'connectivity_att','4'),
    (1,'site','campsite_record',14,'connectivity_att','3'),
    (1,'site','campsite_record',100,'pets_allowed','false')");
$db->exec("INSERT INTO place_campsite_images VALUES
    (1,1,100,'/second.jpg','',0,0), (2,1,100,'/first.jpg','',1,1),
    (3,2,100,'/wrong-place.jpg','',1,0), (4,1,14,'/wrong-owner.jpg','',1,0)");
$db->exec("UPDATE place_campsites SET is_active=0 WHERE id=13");
$db->exec("INSERT INTO place_campsite_images VALUES (5,1,13,'/inactive.jpg','',1,0)");
$selects = static fn(): int => (int) $db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
// Warm the existing current-store availability check before measuring.
$check(llama_report_current_store_available($db), 'Current store fixture must be visible.');
foreach ([1,33,120] as $count) {
    $ids = range(100, 99+$count);
    $before = $selects();
    $answers = admin_place_campsite_override_catalog($db, 1, $ids);
    $after = $selects();
    $check($after-$before === 2, 'Answer reads must remain two for '.$count.' Sites.');
    $check(count($answers)===$count, 'Only requested Site targets are returned.');
    $expected = llama_place_report_answer_form_value(llama_report_question('connectivity_att'), 0);
    $check($answers[100]['connectivity_att']===$expected, 'Canonical zero must override legacy five.');
    $check($answers[100]['pets_allowed']===llama_place_report_answer_form_value(llama_report_question('pets_allowed'), false),
        'Legacy explicit No must remain recorded.');
}
// Explicit false and zero must be distinguished from missing answers.
$db->beginTransaction();
$receipt = admin_place_bulk_site_receipt($db, 1, [100=>[]],
    ['connectivity_att'=>0, 'pets_allowed'=>false], true);
$check($receipt['answers']===0 && $receipt['already_matching']===2
    && $receipt['site_results'][0]['overrides']->pets_allowed==='0',
    'Repeated explicit No and zero are verified as already matching.');
$rejected = false;
try {
    admin_place_bulk_site_receipt($db, 1, [100=>['amenity_fire_ring'=>false]],
        ['amenity_fire_ring'=>false], true);
} catch (RuntimeException $exception) {
    $rejected = str_contains($exception->getMessage(), 'amenity_fire_ring');
}
$check($rejected, 'Missing explicit No must never be reported as saved.');
$db->rollBack();

$before = $selects();
$galleries = llama_place_campsite_images_for_place($db, 1);
$check($selects()-$before===1, 'All Site photo galleries use one SELECT.');
$check(count($galleries)===1 && array_column($galleries[100],'id')===[2,1],
    'Photos must retain order and exclude foreign/inactive owners.');
$db->exec('DROP TABLE place_campsite_images, place_report_current_answers, place_report_scoped_answers');
$db->exec('DELETE FROM place_campsites WHERE id BETWEEN 100 AND 219');
$db->exec('UPDATE place_campsites SET is_active=1 WHERE id=13');
echo "PASS: 1/33/120 Site answer reads use two SELECTs; galleries use one SELECT.\n";
