<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/ridb-import.php';

$dsn = (string)getenv('LLAMA_RIDB_LOOP_TEST_DSN');
if (!str_contains($dsn, 'dbname=llama_ridb_loop_test')) throw new RuntimeException('Dedicated test schema required.');
function loop_test_db(): PDO {
    return new PDO((string)getenv('LLAMA_RIDB_LOOP_TEST_DSN'), 'root',
        (string)getenv('LLAMA_RIDB_LOOP_TEST_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
}
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$db = loop_test_db();
$db->exec('CREATE TABLE place_campsites (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, place_id BIGINT UNSIGNED NOT NULL,
    site_code VARCHAR(80), site_name VARCHAR(160), raw_site_type VARCHAR(80), site_type VARCHAR(64),
    parking_style VARCHAR(64), hookup_status VARCHAR(64), accessible_status VARCHAR(64),
    latitude DECIMAL(10,7), longitude DECIMAL(10,7), source_provider VARCHAR(32),
    source_external_id VARCHAR(64), is_active TINYINT NOT NULL DEFAULT 1,
    UNIQUE KEY source_id (source_provider, source_external_id)
) ENGINE=InnoDB');
check(!llama_ridb_site_loop_storage_ready($db), 'Old schema must remain conservative');
$migration = file_get_contents(__DIR__ . '/../migrations/20261205_ridb_site_loop_identity.sql');
$db->exec($migration);
$db->exec($migration);
$db = loop_test_db();
check(llama_ridb_site_loop_storage_ready($db), 'Idempotent migration installs loop storage');

$facility = '232355';
$elk = ['CampsiteID'=>'10055842','CampsiteName'=>'027','Loop'=>'ELK','CampsiteType'=>'STANDARD NONELECTRIC'];
$mule = ['CampsiteID'=>'73593','CampsiteName'=>'027','Loop'=>'MULE','CampsiteType'=>'EQUESTRIAN NONELECTRIC'];
$management = ['CampsiteID'=>'73115','CampsiteName'=>'027','Loop'=>'MANAGEMENT SITES 2','CampsiteType'=>'MANAGEMENT'];
$rows = [$elk,$mule,$management];
$review = llama_ridb_site_collision_review($rows,llama_ridb_site_existing_rows($db,1),$facility);
check(array_keys($review) === ['site:73115'], 'Only management held in Houston Mesa fixture');
$ids = [];
foreach ($rows as $row) {
    if (isset($review['site:' . $row['CampsiteID']])) continue;
    $ids[] = llama_ridb_import_upsert_site($db,1,$row['CampsiteID'],
        llama_ridb_import_site_payload($row,[]),$facility,$row);
}
check(count($ids) === 2 && $ids[0] !== $ids[1], 'Different physical loops must have distinct IDs');
$sites = llama_ridb_site_existing_rows($db,1);
check(count($sites) === 2, 'Exactly two Sites created');
foreach ($sites as $site) {
    check($site['site_code'] === '027' && $site['ridb_source_site_label'] === '027'
        && $site['ridb_source_facility_id'] === $facility
        && $site['site_name'] === '027 (' . $site['ridb_source_loop'] . ')', 'Qualified label and original source identity persisted');
}
$db->exec("UPDATE place_campsites SET site_name='Owner corrected name', is_active=0 WHERE id=" . (int)$ids[0]);
check(array_keys(llama_ridb_site_collision_review(array_reverse($rows),llama_ridb_site_existing_rows($db,1),$facility))
    === ['site:73115'], 'Same source batch remains eligible on repeat');
$id = llama_ridb_import_upsert_site($db,1,$elk['CampsiteID'],llama_ridb_import_site_payload($elk,[]),$facility,$elk);
check($id === $ids[0], 'Exact source upserts original row');
$saved = $db->query('SELECT site_name,is_active FROM place_campsites WHERE id=' . (int)$id)->fetch(PDO::FETCH_ASSOC);
check($saved['site_name'] === 'Owner corrected name' && (int)$saved['is_active'] === 0, 'Manual changes and archive state preserved');
$duplicate = $elk; $duplicate['CampsiteID'] = '999';
check(isset(llama_ridb_site_collision_review([$elk,$mule,$duplicate],llama_ridb_site_existing_rows($db,1),$facility)['site:999']),
    'Same-loop candidate must not be inserted');
$blocked = false;
try {
    llama_ridb_import_upsert_site($db,2,$elk['CampsiteID'],llama_ridb_import_site_payload($elk,[]),$facility,$elk);
} catch (RuntimeException) { $blocked = true; }
check($blocked && (int)$db->query('SELECT COUNT(*) FROM place_campsites')->fetchColumn() === 2,
    'External source cannot be moved across Places');
echo "RIDB loop identity MariaDB regression passed\n";
