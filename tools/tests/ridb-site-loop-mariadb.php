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
    site_code VARCHAR(80), site_name VARCHAR(160), raw_site_type VARCHAR(80), site_type ENUM(\'rv_site\',\'tent_site\',\'mixed_site\',\'vehicle_site\',\'group_site\',\'other\') NULL,
    parking_style VARCHAR(64), hookup_status VARCHAR(64), accessible_status VARCHAR(64),
    latitude DECIMAL(10,7), longitude DECIMAL(10,7), source_provider VARCHAR(32),
    source_external_id VARCHAR(64), is_active TINYINT NOT NULL DEFAULT 1,
    UNIQUE KEY source_id (source_provider, source_external_id)
) ENGINE=InnoDB');
// Production Site columns can use ENUM rather than the permissive VARCHAR
// used in the old fixture. Reproduce error 1265 before applying the migration.
$db->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
$db->exec("CREATE TABLE place_map_camping_sites (
    feature_id BIGINT UNSIGNED PRIMARY KEY,
    site_type ENUM('rv_site','tent_site','mixed_site','vehicle_site','group_site','other','legacy_custom') NOT NULL DEFAULT 'other' COMMENT 'Site classification'
) ENGINE=InnoDB");
$db->exec("INSERT INTO place_map_camping_sites(feature_id,site_type) VALUES (1,'legacy_custom')");
$refused = false;
try { $db->exec("INSERT INTO place_map_camping_sites(feature_id,site_type) VALUES (2,'equestrian_site')"); }
catch (PDOException $e) { $refused = (int)($e->errorInfo[1] ?? 0) === 1265; }
check($refused,'Old ENUM reproduces production truncation error');
$typeMigration = file_get_contents(__DIR__ . '/../migrations/20261205_equestrian_site_type.sql');
foreach ([1,2] as $_) {
    foreach (explode(';',$typeMigration) as $statement) {
        if (trim($statement)!=='') $db->exec($statement);
    }
}
$db->exec("INSERT INTO place_map_camping_sites(feature_id,site_type) VALUES (2,'equestrian_site')");
$db->exec("INSERT INTO place_map_camping_sites(feature_id) VALUES (3)");
check($db->query("SELECT site_type FROM place_map_camping_sites WHERE feature_id=1")->fetchColumn()==='legacy_custom',
    'Existing enum member and value preserved');
check($db->query("SELECT site_type FROM place_map_camping_sites WHERE feature_id=3")->fetchColumn()==='other',
    'Existing default preserved');
check($db->query("SELECT COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='place_map_camping_sites' AND COLUMN_NAME='site_type'")->fetchColumn()==='Site classification',
    'Existing comment preserved');
$picnicMigration = file_get_contents(__DIR__ . '/../migrations/20261205_picnic_site_type.sql');
foreach ([1,2] as $_) {
    foreach (explode(';',$picnicMigration) as $statement) {
        if (trim($statement)!=='') $db->exec($statement);
    }
}
$db->exec("INSERT INTO place_map_camping_sites(feature_id,site_type) VALUES (4,'picnic_site')");
check($db->query("SELECT site_type FROM place_map_camping_sites WHERE feature_id=4")->fetchColumn()==='picnic_site',
    'Picnic map Site persists in strict enum');
check($db->query("SELECT site_type FROM place_map_camping_sites WHERE feature_id=2")->fetchColumn()==='equestrian_site',
    'Picnic migration preserves existing Equestrian enum');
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
check($db->query("SELECT site_type FROM place_campsites WHERE source_external_id='73593'")->fetchColumn()==='equestrian_site',
    'Equestrian RIDB Site persists as its own canonical type');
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


require_once __DIR__ . '/../../app/ridb-site-source-review.php';

$db->exec("CREATE TABLE places (id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB");
$db->exec("INSERT INTO places VALUES (1),(2),(3),(4)");
$db->exec("CREATE TABLE place_external_sources (place_id BIGINT UNSIGNED, source_provider VARCHAR(32), source_external_id VARCHAR(64)) ENGINE=InnoDB");
$db->exec("INSERT INTO place_external_sources VALUES (3,'ridb','123'),(4,'ridb','124')");
$db->exec("CREATE TABLE ridb_campsites (ridb_campsite_id VARCHAR(64) PRIMARY KEY, ridb_facility_id VARCHAR(64), source_json LONGTEXT) ENGINE=InnoDB");
$db->exec("CREATE TABLE ridb_campsite_attributes (id INT AUTO_INCREMENT PRIMARY KEY, ridb_campsite_id VARCHAR(64), source_record_id VARCHAR(64), attribute_name VARCHAR(100), attribute_value VARCHAR(100), source_json LONGTEXT) ENGINE=InnoDB");
$sample = llama_ridb_import_site_payload([],[]);
$columns = [];
foreach (array_keys($sample['facts']) as $field) $columns[] = $field . ' VARCHAR(255) NULL';
$db->exec('CREATE TABLE place_campsite_facts (campsite_id BIGINT UNSIGNED PRIMARY KEY, source_provider VARCHAR(64), source_external_id VARCHAR(64), ' . implode(',',$columns) . ') ENGINE=InnoDB');
check(!llama_ridb_site_links_ready($db),'Missing links migration must not break ordinary imports');
$sql = file_get_contents(__DIR__ . '/../migrations/20261205_ridb_site_source_links.sql');
$db->exec($sql);
$db->exec($sql);
$db = loop_test_db();
check(llama_ridb_site_links_ready($db),'Source association migration is idempotent');
$insert = $db->prepare('INSERT INTO ridb_campsites VALUES (?,?,?)');
$a = ['CampsiteID'=>'2001','CampsiteName'=>'024','Loop'=>'PINE','CampsiteType'=>'STANDARD NONELECTRIC',
    'ATTRIBUTES'=>[['AttributeName'=>'Max Vehicle Length','AttributeValue'=>'45'],['AttributeName'=>'Max Num of People','AttributeValue'=>'4']]];
$b = ['CampsiteID'=>'2002','CampsiteName'=>'24','Loop'=>'PINE','CampsiteType'=>'STANDARD NONELECTRIC',
    'ATTRIBUTES'=>[['AttributeName'=>'Max Num of People','AttributeValue'=>'6'],['AttributeName'=>'Max Num of Vehicles','AttributeValue'=>'2']]];
$c = ['CampsiteID'=>'2003','CampsiteName'=>'24','Loop'=>'ELK','CampsiteType'=>'STANDARD NONELECTRIC'];
foreach ([$a,$b,$c] as $raw) $insert->execute([$raw['CampsiteID'],'123',json_encode($raw)]);
$plan = llama_ridb_site_source_plan($db,$db,'123','2001');
check(count($plan['group'])===2 && $plan['target']===null,'Review group excludes different loop');
check(isset($plan['conflicts']['facts.max_people']),'Conflicting people limits must be visible');
check((int)$plan['payload']['facts']['max_vehicle_length_ft']===45 && (int)$plan['payload']['facts']['max_vehicles']===2,
    'Complementary normalized values collected');
$stale = false;
try { llama_ridb_site_source_confirm($db,$db,'123','2001',str_repeat('0',64),1); } catch (RuntimeException) { $stale=true; }
check($stale && (int)$db->query('SELECT COUNT(*) FROM place_campsites WHERE place_id=3')->fetchColumn()===0,'Stale review writes nothing');
$new = llama_ridb_site_source_confirm($db,$db,'123','2001',$plan['fingerprint'],1);
check((int)$db->query('SELECT COUNT(*) FROM place_campsites WHERE place_id=3')->fetchColumn()===1,'Two sources create exactly one Site');
$fact = $db->query('SELECT * FROM place_campsite_facts WHERE campsite_id=' . $new)->fetch(PDO::FETCH_ASSOC);
check((int)$fact['max_vehicle_length_ft']===45 && (int)$fact['max_vehicles']===2 && $fact['max_people']===null,
    'Complementary facts saved and contradictory values withheld');
$links = llama_ridb_site_links($db,3);
check(count($links)===2 && (int)$links['site:2002']['campsite_id']===$new,'Both raw source IDs retained');
check(isset(json_decode($links['site:2002']['source_snapshot'],true)['conflicts']['facts.max_people']), 'Conflict retained in snapshot');
$screen = llama_ridb_site_import_screen($db,3,[$a,$b,$c],'123');
check(count($screen['retained'])===2 && !$screen['review'],'Reimport retains confirmed sources; distinct loop eligible');
$changed = $b; $changed['Loop']='OTHER';
$screen = llama_ridb_site_import_screen($db,3,[$a,$changed,$c],'123');
check(isset($screen['review']['site:2002']) && !isset($screen['retained']['site:2002']),'Changed source identity held');
$blocked=false;
try { llama_ridb_import_upsert_site($db,4,'2002',llama_ridb_import_site_payload($b,[]),'124',$b); } catch (RuntimeException) {$blocked=true;}
check($blocked,'Alias cannot become a new Site in another Place');
$blocked=false;
try { llama_ridb_site_source_confirm($db,$db,'123','2001',$plan['fingerprint'],1); } catch (RuntimeException) {$blocked=true;}
check($blocked,'Confirmed group cannot be reapplied');

// Existing canonical Site: retain its ID and curated values.
$x = $a; $x['CampsiteID']='3001'; $x['CampsiteName']='10';
$y = $b; $y['CampsiteID']='3002'; $y['CampsiteName']='010';
foreach ([$x,$y] as $raw) $insert->execute([$raw['CampsiteID'],'124',json_encode($raw)]);
$old = llama_ridb_import_upsert_site($db,4,'3001',llama_ridb_import_site_payload($x,[]),'124',$x);
$db->exec("UPDATE place_campsites SET site_name='Curated name' WHERE id=".$old);
llama_ridb_import_upsert_site_facts($db,$old,'3001',['max_people'=>8]);
$plan = llama_ridb_site_source_plan($db,$db,'124','3002');
check($plan['target']===$old && $plan['primary_id']==='3001','Existing primary identity retained even if another source selected');
check(llama_ridb_site_source_confirm($db,$db,'124','3002',$plan['fingerprint'],1)===$old,'Existing canonical Site preserved');
$stored = $db->query('SELECT c.site_name,f.max_people,f.max_vehicle_length_ft FROM place_campsites c JOIN place_campsite_facts f ON f.campsite_id=c.id WHERE c.id='.$old)->fetch(PDO::FETCH_ASSOC);
check($stored['site_name']==='Curated name' && (int)$stored['max_people']===8 && (int)$stored['max_vehicle_length_ft']===45,'Curated answers preserved; absent data filled');
echo "RIDB confirmed source groups MariaDB regression passed\n";


// Already imported duplicates: choose which canonical ID survives.
$db->exec("INSERT INTO places VALUES (5),(6)");
$db->exec("INSERT INTO place_external_sources VALUES (5,'ridb','125'),(6,'ridb','126')");
$db->exec("CREATE TABLE place_campsite_images (id INT PRIMARY KEY, place_id BIGINT UNSIGNED, campsite_id BIGINT UNSIGNED, src VARCHAR(255)) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_campsite_features (id INT PRIMARY KEY, campsite_id BIGINT UNSIGNED, feature_key VARCHAR(80)) ENGINE=InnoDB");
$db->exec("CREATE TABLE scout_reports (id INT PRIMARY KEY, place_id BIGINT UNSIGNED, target_scope VARCHAR(32), target_source VARCHAR(32), target_id BIGINT UNSIGNED) ENGINE=InnoDB");
$m1 = ['CampsiteID'=>'4001','CampsiteName'=>'07','Loop'=>'PINE','CampsiteType'=>'STANDARD NONELECTRIC'];
$m2 = ['CampsiteID'=>'4002','CampsiteName'=>'7','Loop'=>'PINE','CampsiteType'=>'STANDARD NONELECTRIC'];
foreach ([$m1,$m2] as $raw) $insert->execute([$raw['CampsiteID'],'125',json_encode($raw)]);
$first = llama_ridb_import_upsert_site($db,5,'4001',llama_ridb_import_site_payload($m1,[]),'125',$m1);
$second = llama_ridb_import_upsert_site($db,5,'4002',llama_ridb_import_site_payload($m2,[]),'125',$m2);
llama_ridb_import_upsert_site_facts($db,$first,'4001',['max_people'=>4]);
llama_ridb_import_upsert_site_facts($db,$second,'4002',['max_vehicle_length_ft'=>45]);
$db->exec("INSERT INTO place_campsite_images VALUES (1,5,$first,'/photo.jpg')");
$db->exec("INSERT INTO place_campsite_features VALUES (1,$first,'picnic_table')");
$db->exec("INSERT INTO scout_reports VALUES (1,5,'site','campsite_record',$first)");
$blocked = false;
try { llama_ridb_site_source_plan($db,$db,'125','4002'); } catch (RuntimeException $e) { $blocked = str_contains($e->getMessage(),'scout_reports'); }
check($blocked,'Immutable donor reports block the merge instead of being deleted');
$db->exec("DELETE FROM scout_reports WHERE id=1");
$db->exec("UPDATE place_campsite_facts SET max_people='6' WHERE campsite_id=$second");
$blocked = false;
try { llama_ridb_site_source_plan($db,$db,'125','4002'); } catch (RuntimeException $e) { $blocked = str_contains($e->getMessage(),'max people'); }
check($blocked,'Conflicting stored facts block merge');
$db->exec("UPDATE place_campsite_facts SET max_people=NULL WHERE campsite_id=$second");
$plan = llama_ridb_site_source_plan($db,$db,'125','4002');
check($plan['target']===$second && $plan['merge']['donors']===[$first],'Selected source determines survivor');
check(llama_ridb_site_source_confirm($db,$db,'125','4002',$plan['fingerprint'],1)===$second,'Existing Sites consolidated');
check((int)$db->query('SELECT COUNT(*) FROM place_campsites WHERE place_id=5')->fetchColumn()===1,'Exactly one canonical Site remains');
$fact = $db->query("SELECT * FROM place_campsite_facts WHERE campsite_id=$second")->fetch(PDO::FETCH_ASSOC);
check((int)$fact['max_people']===4 && (int)$fact['max_vehicle_length_ft']===45,'Both existing facts preserved');
check((int)$db->query('SELECT campsite_id FROM place_campsite_images WHERE id=1')->fetchColumn()===$second,'Photo moved intact');
check((int)$db->query('SELECT campsite_id FROM place_campsite_features WHERE id=1')->fetchColumn()===$second,'Feature moved intact');
$links = llama_ridb_site_links($db,5);
check(count($links)===2 && (int)$links['site:4001']['campsite_id']===$second,'Both sources now resolve to retained Site');
check((int)json_decode($links['site:4001']['source_snapshot'],true)['previous_site']['id']===$first,'Original canonical Site snapshot retained');
$screen = llama_ridb_site_import_screen($db,5,[$m1,$m2],'125');
check(count($screen['retained'])===2 && !$screen['review'],'Reimport cannot recreate the removed duplicate');
echo "Existing RIDB duplicate merge regression passed\n";


require_once __DIR__ . '/../../app/research-scout-individual-sites.php';
$siteStmt = $db->prepare('SELECT ridb_campsite_id,ridb_facility_id,source_json FROM ridb_campsites WHERE ridb_campsite_id=? LIMIT 2');
$attrStmt = $db->prepare('SELECT attribute_name,attribute_value FROM ridb_campsite_attributes WHERE ridb_campsite_id=? ORDER BY id LIMIT 1001');
$model = ['ridb_site_id'=>'2001','ridb_source_group'=>llama_ridb_site_links($db,3)];
$records = llama_research_individual_source_records($siteStmt,$attrStmt,$model,['123']);
check(count($records)===2 && isset($records[2001],$records[2002]),'Only confirmed records read, not neighboring Site in another loop');
$facts = llama_ridb_site_answer_extract($records);
check(isset($facts['blocked']['max_people']) && $facts['facts']['max_combined_length_feet']['value']==='45'
    && $facts['facts']['vehicle_capacity']['value']==='2','Embedded evidence from all confirmed aliases reconciled');
$db->exec("UPDATE ridb_campsites SET source_json=JSON_SET(source_json,'$.Loop','OTHER') WHERE ridb_campsite_id='2002'");
$blocked = false;
try { llama_research_individual_source_records($siteStmt,$attrStmt,$model,['123']); }
catch (InvalidArgumentException $e) { $blocked = str_contains($e->getMessage(),'identity changed'); }
check($blocked,'Changed alias blocks research instead of silently using partial group');
echo "Confirmed RIDB group research cache regression passed\n";

/** Named picnic unit: ordinary exact-ID path, no invented coordinates. */
$picnic = ['CampsiteID'=>'90001','CampsiteName'=>'Picnic A','CampsiteType'=>'PICNIC','FacilityID'=>'126'];
check(llama_ridb_site_collision_review([$picnic], [], '126')===[], 'Named picnic is eligible');
$picnicId = llama_ridb_import_upsert_site($db,6,'90001',llama_ridb_import_site_payload($picnic,[]),'126',$picnic);
$picnicSaved = $db->query("SELECT site_type,latitude,longitude FROM place_campsites WHERE id=".(int)$picnicId)->fetch(PDO::FETCH_ASSOC);
check($picnicSaved['site_type']==='picnic_site' && $picnicSaved['latitude']===null && $picnicSaved['longitude']===null,
    'Named picnic writes canonical enum without invented point');
$db->exec("UPDATE place_campsites SET site_name='Curated picnic',is_active=0 WHERE id=".(int)$picnicId);
check(llama_ridb_import_upsert_site($db,6,'90001',llama_ridb_import_site_payload($picnic,[]),'126',$picnic)===$picnicId,
    'Picnic repeat import retains exact physical ID');
$picnicSaved = $db->query("SELECT site_name,is_active FROM place_campsites WHERE id=".(int)$picnicId)->fetch(PDO::FETCH_ASSOC);
check($picnicSaved['site_name']==='Curated picnic' && (int)$picnicSaved['is_active']===0,'Curated picnic and archive state preserved');
echo "Picnic Site MariaDB regression passed\n";


// Upper Tonto Creek: source IDs are real; named campsite labels are fixture values.
// Explicit confirmation, not a provider ID or matching count alone, resolves each blank record.
$db->exec("INSERT INTO places VALUES (7)");
$db->exec("INSERT INTO place_external_sources VALUES (7,'ridb','10215934')");
$tonto = [];
foreach (['10240759','10240760','10240758','10240766','10240765','10240761'] as $i=>$id)
    $tonto['site:'.$id] = ['CampsiteID'=>$id,'CampsiteName'=>(string)($i+1),'CampsiteType'=>'STANDARD NONELECTRIC','FacilityID'=>'10215934'];
foreach (['10240757','10240762','10240763'] as $id)
    $tonto['site:'.$id] = ['CampsiteID'=>$id,'CampsiteName'=>'','CampsiteType'=>'PICNIC','FacilityID'=>'10215934'];
foreach (['10215935','10215936','10215937','10215938'] as $i=>$id)
    $tonto['site:'.$id] = ['CampsiteID'=>$id,'CampsiteName'=>'Scanpay '.($i+1),'CampsiteType'=>'MANAGEMENT','Loop'=>'Scan and Pay','FacilityID'=>'10215934'];
foreach ($tonto as $raw) $insert->execute([$raw['CampsiteID'],'10215934',json_encode($raw)]);
$screen = llama_ridb_site_import_screen($db,7,$tonto,'10215934');
check(count($screen['review'])===7,'Uncorroborated picnic and payment records held');
foreach ($tonto as $key=>$raw) if (!isset($screen['review'][$key]))
    llama_ridb_import_upsert_site($db,7,$raw['CampsiteID'],llama_ridb_import_site_payload($raw,[]),'10215934',$raw);
check((int)$db->query('SELECT COUNT(*) FROM place_campsites WHERE place_id=7')->fetchColumn()===6,'Six overnight Sites before explicit review');
$plan = llama_ridb_unnamed_picnic_plan($db,$db,'10215934','10240757');
$blocked = false;
try { llama_ridb_unnamed_picnic_confirm($db,$db,'10215934','10240757',$plan['fingerprint'],'',1); }
catch (InvalidArgumentException) {$blocked=true;}
check($blocked,'No confirmation without supporting evidence');
$blocked = false;
try { llama_ridb_unnamed_picnic_confirm($db,$db,'10215934','10240757',str_repeat('0',64),'Fixture: distinct picnic unit corroborated by field observation.',1); }
catch (RuntimeException) {$blocked=true;}
check($blocked,'Stale confirmation rejected');
$picnicIds = [];
foreach (['10240757','10240762','10240763'] as $id) {
    $plan = llama_ridb_unnamed_picnic_plan($db,$db,'10215934',$id);
    $picnicIds[$id] = llama_ridb_unnamed_picnic_confirm($db,$db,'10215934',$id,$plan['fingerprint'],
        'Fixture: distinct picnic unit corroborated by field observation.',1);
}
check(count(array_unique($picnicIds))===3,'Three independently confirmed picnic identities');
check((int)$db->query('SELECT COUNT(*) FROM place_campsites WHERE place_id=7')->fetchColumn()===9,'Exactly six overnight and three day-use Sites');
check((int)$db->query("SELECT COUNT(*) FROM place_campsites WHERE place_id=7 AND site_type='picnic_site' AND site_code IS NULL AND latitude IS NULL AND longitude IS NULL")->fetchColumn()===3,
    'No fabricated official number or coordinates');
$screen = llama_ridb_site_import_screen($db,7,$tonto,'10215934');
check(count($screen['retained'])===3 && count($screen['review'])===4,'Repeat import retains three picnic Sites; payments still unresolved');
$firstId = $picnicIds['10240757'];
$db->exec("UPDATE place_campsites SET site_name='Owner picnic name',is_active=0 WHERE id=".$firstId);
$screen = llama_ridb_site_import_screen($db,7,$tonto,'10215934');
check($screen['retained']['site:10240757']===$firstId,'Archived confirmed Site remains linked without recreation');
$stored = $db->query('SELECT site_name,is_active FROM place_campsites WHERE id='.$firstId)->fetch(PDO::FETCH_ASSOC);
check($stored['site_name']==='Owner picnic name' && (int)$stored['is_active']===0,'Curated name and archive preserved');
$links = llama_ridb_site_links($db,7);
$snapshot = json_decode($links['site:10240757']['source_snapshot'],true);
check($snapshot['review_kind']==='distinct_unnamed_picnic' && $snapshot['corroboration']!=='','Evidence retained in source snapshot');
$changedPicnic = $tonto['site:10240762']; $changedPicnic['CampsiteType']='MANAGEMENT';
$screen = llama_ridb_site_import_screen($db,7,['site:10240762'=>$changedPicnic],'10215934');
check(isset($screen['review']['site:10240762']) && !$screen['retained'],'Changed identity held');
$blocked = false;
try { llama_ridb_unnamed_picnic_plan($db,$db,'10215934','10215935'); } catch (RuntimeException) {$blocked=true;}
check($blocked,'Payment evidence cannot use picnic review');
$blocked = false;
try { llama_ridb_unnamed_picnic_plan($db,$db,'10215934','10240757'); } catch (RuntimeException) {$blocked=true;}
check($blocked,'Confirmed source cannot be imported twice');
$records = llama_research_individual_source_records($siteStmt,$attrStmt,
    ['ridb_site_id'=>'10240762','ridb_source_group'=>['site:10240762'=>$links['site:10240762']]],['10215934']);
check(count($records)===1 && isset($records['10240762']),'Research reads confirmed unnamed picnic exact source');
echo "Unnamed picnic identity MariaDB regression passed\n";


// Oregon Inlet-style naming variants: numeric, service suffix and loop-prefixed.
// Synthetic coordinates exercise the distance boundary; not live campground data.
$db->exec("INSERT INTO places VALUES (8),(9)");
$db->exec("INSERT INTO place_external_sources VALUES (8,'ridb','251431'),(9,'ridb','251432')");
$aliasA=['CampsiteID'=>'9001','CampsiteName'=>'035','Loop'=>'B','CampsiteType'=>'STANDARD ELECTRIC','CampsiteLatitude'=>35.8000000,'CampsiteLongitude'=>-75.5400000];
$aliasB=array_replace($aliasA,['CampsiteID'=>'9002','CampsiteName'=>'035 - Electric','CampsiteLatitude'=>35.8000040]);
$aliasC=array_replace($aliasA,['CampsiteID'=>'9003','CampsiteName'=>'B035','Loop'=>'B - RV or Tent']);
$other=array_replace($aliasA,['CampsiteID'=>'9004','CampsiteName'=>'C035','Loop'=>'C - RV or Tent','CampsiteLatitude'=>35.8002]);
$aliases=[$aliasA,$aliasB,$aliasC,$other];
$screen=llama_ridb_site_collision_review($aliases,[],'251431');
check(array_keys($screen)===['site:9001','site:9002','site:9003'],'Three same-loop aliases held; different loop eligible');
$ambiguous=array_replace($aliasC,['CampsiteID'=>'9005','Loop'=>'C']);
check(isset(llama_ridb_site_collision_review([$ambiguous],[],'251431')['site:9005']),'Contradictory prefix and loop held');
foreach($aliases as $raw) $insert->execute([$raw['CampsiteID'],'251431',json_encode($raw)]);
$kept=llama_ridb_import_upsert_site($db,8,'9003',llama_ridb_import_site_payload($aliasC,[]),'251431',$aliasC);
$donor=llama_ridb_import_upsert_site($db,8,'9002',llama_ridb_import_site_payload($aliasB,[]),'251431',$aliasB);
$distinct=llama_ridb_import_upsert_site($db,8,'9004',llama_ridb_import_site_payload($other,[]),'251431',$other);
$db->exec("ALTER TABLE place_campsite_images ADD is_featured TINYINT NOT NULL DEFAULT 0, ADD sort_order INT NOT NULL DEFAULT 0");
$db->exec("INSERT INTO place_campsite_images (id,place_id,campsite_id,src,is_featured,sort_order) VALUES (81,8,$kept,'/keep.jpg',1,0),(82,8,$donor,'/donor.jpg',1,0)");
$plan=llama_ridb_site_source_plan($db,$db,'251431','9003');
check($plan['number_alias'] && count($plan['group'])===3 && $plan['target']===$kept && $plan['max_distance_m']<1,'Near-coordinate alias group and selected survivor');
$recommendation=llama_ridb_reconciliation_recommend([
    ['id'=>'9002','owner'=>$donor,'photos'=>0,'name'=>'035 - Electric'],
    ['id'=>'9003','owner'=>$kept,'photos'=>2,'name'=>'B035'],
    ['id'=>'9001','owner'=>null,'photos'=>null,'name'=>'035'],
]);
check($recommendation['id']==='9003','Reconciliation recommends existing photo-rich Site');
$ready=llama_ridb_reconciliation_ready($plan);
check($ready['donors']===1 && $ready['photos']===2 && $ready['distance_m']<1,'Batch preview reports verified merge and retained photos');
$conflicted=$plan;
$conflicted['conflicts']['facts.max_people']=['site:9001'=>4,'site:9003'=>8];
$blocked=false;
try { llama_ridb_reconciliation_ready($conflicted); } catch(RuntimeException $e) { $blocked=str_contains($e->getMessage(),'max people'); }
check($blocked,'Unresolved source conflict cannot enter batch');
$blocked=false;
try { llama_ridb_site_source_confirm($db,$db,'251431','9003',str_repeat('0',64),1,true); } catch(RuntimeException $e) { $blocked=true; }
check($blocked,'Stale batch fingerprint rejected');
check(llama_ridb_site_source_confirm($db,$db,'251431','9003',$plan['fingerprint'],1,true)===$kept,'Alias consolidation confirmed through batch guard');
check((int)$db->query('SELECT COUNT(*) FROM place_campsites WHERE place_id=8')->fetchColumn()===2,'Only B alias merged; C Site preserved');
check((int)$db->query("SELECT COUNT(*) FROM place_campsite_images WHERE campsite_id=$kept")->fetchColumn()===2,'Both photo rows retained');
check((int)$db->query("SELECT COUNT(*) FROM place_campsite_images WHERE campsite_id=$kept AND is_featured=1")->fetchColumn()===1,'One hero retained');
check((int)$db->query("SELECT id FROM place_campsite_images WHERE campsite_id=$kept AND is_featured=1")->fetchColumn()===81,'Original survivor hero retained');
$screen=llama_ridb_site_import_screen($db,8,$aliases,'251431');
check(count($screen['retained'])===3 && !$screen['review'],'Reviewed aliases cannot recreate duplicates');
$relocated=array_replace($aliasB,['CampsiteLatitude'=>35.801]);
$screen=llama_ridb_site_import_screen($db,8,[$aliasA,$relocated,$aliasC,$other],'251431');
check(isset($screen['review']['site:9002'])&&!isset($screen['retained']['site:9002']),'Relocated alias is held');
$farA=array_replace($aliasA,['CampsiteID'=>'9101']);
$farB=array_replace($aliasC,['CampsiteID'=>'9102','CampsiteLatitude'=>35.801]);
foreach([$farA,$farB] as $raw) $insert->execute([$raw['CampsiteID'],'251432',json_encode($raw)]);
$blocked=false;
try { llama_ridb_site_source_plan($db,$db,'251432','9101'); } catch(RuntimeException $e) { $blocked=str_contains($e->getMessage(),'3 metres'); }
check($blocked,'Distant aliases never merged merely because names agree');
echo "Numbered Site aliases and photo-preserving merge regression passed\n";


// Admin verifies the current listing: old coordinates and classifications
// are historical rather than reasons to keep a duplicate public Site.
$old=llama_ridb_import_upsert_site($db,9,'9101',llama_ridb_import_site_payload($farA,[]),'251432',$farA);
$modern=llama_ridb_import_upsert_site($db,9,'9102',llama_ridb_import_site_payload($farB,[]),'251432',$farB);
$db->exec("UPDATE place_campsites SET raw_site_type='RV NONELECTRIC',site_type='rv_site' WHERE id=$old");
llama_ridb_import_upsert_site_facts($db,$old,'9101',['max_people'=>4]);
llama_ridb_import_upsert_site_facts($db,$modern,'9102',['max_people'=>8]);
$db->exec("INSERT INTO place_campsite_images (id,place_id,campsite_id,src,is_featured,sort_order) VALUES (91,9,$old,'/old.jpg',1,0),(92,9,$modern,'/current.jpg',1,0)");
$before=$db->query("SELECT * FROM place_campsites WHERE id=$modern")->fetch(PDO::FETCH_ASSOC);
$blocked=false;
try { llama_ridb_site_source_plan($db,$db,'251432','9101',true); } catch(RuntimeException $e) { $blocked=true; }
check($blocked,'Current-inventory policy cannot select a legacy numeric Site');
$db->exec("INSERT INTO scout_reports VALUES (91,9,'site','campsite_record',$old)");
$blocked=false;
try { llama_ridb_site_source_plan($db,$db,'251432','9102',true); } catch(RuntimeException $e) { $blocked=str_contains($e->getMessage(),'scout_reports'); }
check($blocked,'Current-inventory policy still protects contributed reports');
$db->exec("DELETE FROM scout_reports WHERE id=91");
$plan=llama_ridb_site_source_plan($db,$db,'251432','9102',true);
$ready=llama_ridb_reconciliation_ready($plan);
check($ready['current_inventory'] && $ready['donors']===1 && $ready['photos']===2,'Current listing authority handles old GPS and raw-type conflicts');
check(llama_ridb_site_source_confirm($db,$db,'251432','9102',$plan['fingerprint'],1,true,true)===$modern,'Current Site survives');
check($db->query("SELECT * FROM place_campsites WHERE id=$modern")->fetch(PDO::FETCH_ASSOC)===$before,'Current identity and coordinates remain unchanged');
check((int)$db->query("SELECT max_people FROM place_campsite_facts WHERE campsite_id=$modern")->fetchColumn()===8,'Current facts remain unchanged');
check((int)$db->query("SELECT COUNT(*) FROM place_campsite_images WHERE campsite_id=$modern")->fetchColumn()===2,'Old and current photos preserved');
check((int)$db->query("SELECT COUNT(*) FROM place_campsites WHERE place_id=9")->fetchColumn()===1,'Old Site removed from inventory');
$links=llama_ridb_site_links($db,9);
$historical=json_decode($links['site:9101']['source_snapshot'],true);
check($historical['review_kind']==='current_inventory_authority' && (int)$historical['previous_facts']['max_people']===4,'Old conflicting answers kept in history');
$screen=llama_ridb_site_import_screen($db,9,[$farA,$farB],'251432');
check(count($screen['retained'])===2 && !$screen['review'],'Old aliases cannot reappear on refresh');
$records=llama_research_individual_source_records($siteStmt,$attrStmt,['ridb_site_id'=>'9102','ridb_source_group'=>$links],['251432']);
check(array_keys($records)===[9102],'Only current source contributes new research facts');
echo "Verified current inventory reconciliation regression passed\n";


// Place-level evidence uses the same verified physical inventory after merge.
require_once __DIR__.'/../../app/ridb-canonical.php';
$inventoryFor=static function(int $place,string $facility,array $raws) use ($db):array {
    $raws=array_column($raws,null,'CampsiteID');
    $records=[];$rows=[];
    foreach ($raws as $id=>$raw) {
        $key='site:'.$id;
        $records[$key]=$raw;
        $rows[$key]=['ridb_campsite_id'=>(string)$id,'campsite_type'=>$raw['CampsiteType']];
    }
    $active=[];
    $stmt=$db->prepare("SELECT id,source_external_id FROM place_campsites WHERE place_id=? AND source_provider='ridb' AND is_active=1");
    $stmt->execute([$place]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $active['site:'.$row['source_external_id']]=(int)$row['id'];
    $screen=llama_ridb_site_import_screen($db,$place,$records,$facility);
    return llama_ridb_canonical_inventory($records,$rows,$active,llama_ridb_site_links($db,$place),$facility,$screen['review']);
};
$inv=$inventoryFor(8,'251431',$aliases);
check($inv['reason']===null && count($inv['sites'])===2 && count($inv['groups'][$kept])===3,'Verified aliases contribute one physical Site with three sources');
$row=static fn(string $id,string $value):array=>['site_id'=>$id,'name'=>'Test','value'=>$value];
$evidence=llama_ridb_canonical_group_evidence([
    'picnic_table'=>[$row('9001','Yes'),$row('9002','No')],
    'grill'=>[$row('9001','Yes'),$row('9004','No')],
    'pets_allowed'=>[$row('9001','Yes'),$row('9003','Yes'),$row('9004','No')],
    'campfire_allowed'=>[$row('9001','Yes')],
    'checkin_time'=>[$row('9002','2 PM'),$row('9004','14:00')],
],$inv['groups']);
check(!isset($evidence['picnic_table']),'Contradictory aliases do not establish an amenity');
check(llama_ridb_canonical_any_positive($evidence['grill']),'Amenity on one physical Site establishes availability');
check(llama_ridb_canonical_consensus_bool($evidence['pets_allowed'])===null,'Mixed Site pet rules cannot become a uniform Place rule');
check(!isset($evidence['campfire_allowed']),'Incomplete rule coverage cannot become a uniform Place rule');
check(llama_ridb_canonical_consistent_time($evidence['checkin_time'])==='14:00','Equivalent clocks across physical Sites agree');
check($inventoryFor(8,'251431',[$aliasA,$aliasC,$other])['reason']!==null,'Missing reviewed alias holds incomplete inventory');
check($inventoryFor(8,'251431',[$aliasA,$relocated,$aliasC,$other])['reason']!==null,'Changed alias holds incomplete inventory');
$inv=$inventoryFor(9,'251432',[$farA,$farB]);
check($inv['reason']===null && count($inv['sites'])===1 && array_keys($inv['groups'][$modern])===['site:9102'],'Retired record cannot contribute current evidence');
$evidence=llama_ridb_canonical_group_evidence([
    'grill'=>[$row('9101','Yes')],
    'pets_allowed'=>[$row('9101','No'),$row('9102','Yes')],
],$inv['groups']);
check(!isset($evidence['grill']) && llama_ridb_canonical_consensus_bool($evidence['pets_allowed'])===true,'Retired attributes excluded, current rule preserved');
check($inventoryFor(9,'251432',[$farB])['reason']===null,'Retired source may disappear from cache');
check($inventoryFor(9,'251432',[$farA])['reason']!==null,'Missing current primary holds inventory');
echo "Reconciled Place physical inventory and current evidence regression passed\n";


// Reproduce the production feature_value overflow, then verify full text
// round-trips through the actual RIDB writers after the schema migration.
$db->exec("ALTER TABLE place_campsite_features MODIFY id INT NOT NULL AUTO_INCREMENT,
    ADD feature_value VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL COMMENT 'Source value',
    ADD qualifier VARCHAR(255), ADD source_provider VARCHAR(80), ADD source_external_id VARCHAR(80),
    ADD sort_order INT, ADD is_active TINYINT NOT NULL DEFAULT 1");
$db->exec("CREATE TABLE place_facility_features (
    id INT AUTO_INCREMENT PRIMARY KEY, place_id BIGINT UNSIGNED, feature_key VARCHAR(80),
    feature_value VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
    qualifier VARCHAR(255),source_provider VARCHAR(80),source_external_id VARCHAR(80),
    sort_order INT,is_active TINYINT NOT NULL DEFAULT 1
) ENGINE=InnoDB");
$long=trim(str_repeat('Campsite source description — café. ', 120));
$features=llama_ridb_import_site_payload(['CampsiteName'=>'Long text'],[
    ['AttributeName'=>'Additional Site Notes','AttributeValue'=>$long]
])['features'];
$overflow=false;
try { llama_ridb_import_replace_site_features($db,999,'long-test',$features); }
catch(PDOException $e) { $overflow=(int)($e->errorInfo[1]??0)===1406; }
check($overflow,'Old feature schema reproduces overflow');
$db->exec("INSERT INTO place_facility_features(place_id,feature_key,feature_value) VALUES (999,'activity','Existing')");
$migration=file_get_contents(__DIR__.'/../migrations/20261211_ridb_long_feature_values.sql');
foreach ([1,2] as $_) foreach(explode(';',$migration) as $statement) {
    if(trim($statement)!=='') $db->exec($statement);
}
llama_ridb_import_replace_site_features($db,999,'long-test',$features);
llama_ridb_import_replace_facility_features($db,1000,'long-facility',[['ActivityName'=>$long]]);
check($db->query("SELECT feature_value FROM place_campsite_features WHERE campsite_id=999")->fetchColumn()===$long,'Long Site attribute stored intact');
check($db->query("SELECT feature_value FROM place_facility_features WHERE place_id=1000")->fetchColumn()===$long,'Long facility value stored intact');
check($db->query("SELECT feature_value FROM place_facility_features WHERE place_id=999")->fetchColumn()==='Existing','Existing feature preserved');
check($db->query("SELECT COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='place_campsite_features' AND COLUMN_NAME='feature_value'")->fetchColumn()==='Source value','Column comment preserved');
$db->exec("INSERT INTO place_facility_features(place_id,feature_key) VALUES (1001,'activity')");
check($db->query("SELECT feature_value FROM place_facility_features WHERE place_id=1001")->fetchColumn()==='','Existing default preserved');
echo "Long RIDB feature values migration regression passed\n";


// RIDB can also provide long attribute labels and facility link titles.
require_once __DIR__.'/../../app/ridb-safe-sync.php';
$label=trim(str_repeat('Provider note: campsite access details. ',100));
$payload=llama_ridb_import_site_payload(['CampsiteName'=>'Long label'],[
    ['AttributeName'=>$label,'AttributeValue'=>$long]
]);
$overflow=false;
try { llama_ridb_import_replace_site_features($db,999,'long-test',$payload['features']); }
catch(PDOException $e) { $overflow=(int)($e->errorInfo[1]??0)===1406 && str_contains($e->getMessage(),"'qualifier'"); }
check($overflow,'Old qualifier schema reproduces reported error');
$db->exec("UPDATE place_facility_features SET qualifier='Original title' WHERE place_id=999");
$migration=file_get_contents(__DIR__.'/../migrations/20261211_ridb_long_feature_qualifiers.sql');
foreach ([1,2] as $_) foreach(explode(';',$migration) as $statement) {
    if(trim($statement)!=='') $db->exec($statement);
}
llama_ridb_import_replace_site_features($db,999,'long-test',$payload['features']);
$stored=$db->query("SELECT qualifier,feature_value FROM place_campsite_features WHERE campsite_id=999")->fetch(PDO::FETCH_ASSOC);
check($stored['qualifier']===$label && $stored['feature_value']===$long,'Full attribute name and value stored together');
llama_ridb_safe_replace_links($db,1002,'long-link',[['URL'=>'https://example.com/','Title'=>$label]]);
check($db->query("SELECT qualifier FROM place_facility_features WHERE place_id=1002")->fetchColumn()===$label,'Long facility link title retained');
check($db->query("SELECT qualifier FROM place_facility_features WHERE place_id=999")->fetchColumn()==='Original title','Existing title preserved');
echo "Long RIDB qualifier migration regression passed\n";


// Exercise the real normal import writer and hydrated Site reader, not only
// the in-memory translator. The cache record is deliberately partial.
require_once __DIR__.'/../../app/place-report/campsite-baseline.php';
require_once __DIR__.'/../../app/place-campsites.php';
require_once __DIR__.'/../../app/admin-place-sites.php';
$db->exec("ALTER TABLE place_campsites ADD COLUMN IF NOT EXISTS map_feature_id BIGINT UNSIGNED NULL");
$db->exec("ALTER TABLE place_campsite_facts ADD COLUMN IF NOT EXISTS source_updated_at DATETIME NULL, ADD COLUMN IF NOT EXISTS source_url VARCHAR(255) NULL");
$db->exec("ALTER TABLE place_campsite_features ADD COLUMN IF NOT EXISTS source_updated_at DATETIME NULL");
$raw=['CampsiteID'=>'1006026301','CampsiteName'=>'1','CampsiteType'=>'STANDARD ELECTRIC',
    'CampsiteAccessible'=>true,'PERMITTEDEQUIPMENT'=>array_map(static fn($name)=>['EquipmentName'=>$name,'MaxLength'=>30],['Trailer','Van','Pop up','RV/Motorhome','Tent']),'ATTRIBUTES'=>[
        ['AttributeName'=>'Picnic Tables','AttributeValue'=>2],
        ['AttributeName'=>'Fire Pit','AttributeValue'=>'Yes'],
        ['AttributeName'=>'Water Hookup','AttributeValue'=>false],
        ['AttributeName'=>'Electric Hookup','AttributeValue'=>'Yes'],
        ['AttributeName'=>'Electrical Amperage','AttributeValue'=>'30 amp / 50 amp'],
        ['AttributeName'=>'Sewer Hookup','AttributeValue'=>'No'],
        ['AttributeName'=>'Potable Water','AttributeValue'=>'Yes'],
        ['AttributeName'=>'Tent Platform','AttributeValue'=>'Yes'],
        ['AttributeName'=>'Trail Access','AttributeValue'=>'Yes'],
    ]];
$cacheAttr=$db->prepare('INSERT INTO ridb_campsite_attributes(ridb_campsite_id,source_record_id,attribute_name,attribute_value,source_json) VALUES (?,?,?,?,?)');
$cacheAttr->execute(['1006026301','amenity-1','Grills','Yes',json_encode(['AttributeID'=>'amenity-1'])]);
$cacheAttr->execute(['1006026301','amenity-2','Lantern Posts','Yes',json_encode(['AttributeName'=>'Lantern Posts','AttributeValue'=>'Yes'])]);
$cacheAttr->execute(['1006026301','amenity-3','Food Locker','No',json_encode(['AttributeName'=>'Food Locker','AttributeValue'=>false])]);
$attrs=llama_ridb_safe_cached_attributes($db,'1006026301');
$payload=llama_ridb_import_site_payload($raw,$attrs);
$id=llama_ridb_import_upsert_site($db,9,'1006026301',$payload);
llama_ridb_import_upsert_site_facts($db,$id,'1006026301',$payload['facts']);
llama_ridb_import_replace_site_features($db,$id,'1006026301',$payload['features']);
$loaded=llama_place_campsite($db,9,$id);
check($loaded['source_provider']==='Recreation.gov / RIDB' && $loaded['identity_source_provider']==='ridb','Read both actual source labels');
$values=admin_place_campsite_imported_form_values($loaded);
foreach (['amenity_picnic_table'=>'1','accessible_picnic_table'=>'1','amenity_fire_ring'=>'1',
    'amenity_grill'=>'1','amenity_lantern_post'=>'1','amenity_bear_box'=>'0',
    'wheelchair_friendly'=>'1','step_free_access'=>'1','site_accessible'=>'1',
    'hookup_water'=>'0','hookup_sewer'=>'0','hookup_electric_service'=>'30-50a','site_hookups_available'=>'1',
    'site_potable_water'=>'1','tent_pad'=>'1','site_trail_access'=>'1'] as $key=>$value) {
    check(($values[$key]??null)===$value,'Real stored Site amenity missing: '.$key);
}
check(($values['site_allowed_setups']??[])===['campervan','ground_tent','motorhome','pop_up_camper','travel_trailer'],'All actual imported equipment choices survive storage');
check(count(array_filter($loaded['features'],static fn($f)=>$f['feature_key']==='permitted_equipment'))===5,'Normal writer stores each equipment row once');
llama_ridb_complete_site_metadata($db,$id,'1006026301',$raw);
$loaded=llama_place_campsite($db,9,$id);
check(count(array_filter($loaded['features'],static fn($f)=>$f['feature_key']==='permitted_equipment'))===5,'Supplemental metadata does not duplicate equipment');
echo "Normal RIDB Site amenity and equipment database round-trip regression passed\n";

// Check the paired-import orchestration contract; full boundary geometry and
// no-overwrite behavior are exercised by the NPS MariaDB integration suite.
$importSource=file_get_contents(__DIR__.'/../../app/ridb-import.php');
$controllerSource=file_get_contents(__DIR__.'/../../admin/ridb-import.php');
check((new ReflectionFunction('llama_ridb_import_facility'))->getParameters()[4]->getDefaultValue()===false,'Single-facility import still attempts its boundary normally');
check(str_contains($importSource,'$created && $deferBoundary')&&str_contains($importSource,"['state'=>'deferred_pair']"),'Only new paired imports defer the lookup');
check(str_contains($controllerSource,'deferBoundary: $pair !== null'),'Paired controller opts into deferral');
$pairStart=strpos($controllerSource,'$linked = llama_ridb_pair_finish_import(');
check($pairStart!==false,'Paired import links the secondary source');
$boundaryStart=strpos($controllerSource,'$boundary=llama_osm_boundary_after_import(', $pairStart);
$pairCatch=strpos($controllerSource,'} catch (Throwable $linkError)', $pairStart);
check($boundaryStart!==false&&$pairCatch!==false&&$pairStart<$boundaryStart&&$boundaryStart<$pairCatch,'Boundary is attempted only after successful paired linking');
echo "Paired RIDB boundary timing contract passed\n";

 // Reproduce the facility contact overflow under the installed column limits.
$db->exec("CREATE TABLE place_facility_facts (
 place_id BIGINT UNSIGNED PRIMARY KEY, official_address_1 VARCHAR(255), official_address_2 VARCHAR(255),
 official_city VARCHAR(100), official_state VARCHAR(20), official_postal_code VARCHAR(20),
 official_phone VARCHAR(100), official_email VARCHAR(255), reservation_url VARCHAR(1024),
 fee_description TEXT, source_provider VARCHAR(100), source_external_id VARCHAR(128), source_updated_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
$overflowPhone=str_repeat('For information about camping and reservations, contact the office. ',4).'970-555-0101 or (970) 555-0102 ext 7';
$facilityFacts=['FacilityPhone'=>$overflowPhone,'FacilityEmail'=>str_repeat('a',300).'@example.org',
    'FacilityReservationURL'=>'https://example.org/'.str_repeat('a',1100),'FacilityUseFeeDescription'=>'Camping fee applies.'];
llama_ridb_import_facility_facts($db,1,'254080',$facilityFacts,['city'=>'Durango','state'=>'CO','postal_code'=>str_repeat('1',25)]);
$facts=$db->query("SELECT * FROM place_facility_facts WHERE place_id=1")->fetch(PDO::FETCH_ASSOC);
check($facts['official_phone']==='970-555-0101; (970) 555-0102 ext 7','Recover complete phone numbers from oversized RIDB field');
check($facts['official_email']===null && $facts['reservation_url']==='https://www.recreation.gov/camping/campgrounds/254080' && $facts['official_postal_code']===null,'Oversized optional values omitted and reservation URL recovered from facility ID');
check($facts['official_city']==='Durango' && $facts['fee_description']==='Camping fee applies.','Other facility facts still imported');
$db->exec("UPDATE place_facility_facts SET official_phone='970-555-0199' WHERE place_id=1");
llama_ridb_import_facility_facts($db,1,'254080',$facilityFacts,[]);
check($db->query("SELECT official_phone FROM place_facility_facts WHERE place_id=1")->fetchColumn()==='970-555-0199','Existing phone preserved on sync');
llama_ridb_import_facility_facts($db,2,'254081',['FacilityPhone'=>str_repeat('No telephone information available. ',8)],[]);
check($db->query("SELECT official_phone FROM place_facility_facts WHERE place_id=2")->fetchColumn()===null,'Unparseable oversized phone does not abort import');
echo "PASS: strict-schema RIDB facility facts overflow, complete phone recovery and existing contact protection.\n";

require_once __DIR__.'/../../app/ridb-answer-coverage.php';
$parkingAttributes=[
 ['AttributeName'=>'Double Driveway','AttributeValue'=>'Y'],
 ['AttributeName'=>'Driveway Entry','AttributeValue'=>'Back-In'],
 ['AttributeName'=>'Capacity/Size Rating','AttributeValue'=>'Double'],
];
$parkingPayload=llama_ridb_import_site_payload(['CampsiteName'=>'Parking fixture','CampsiteType'=>'STANDARD NONELECTRIC'],$parkingAttributes);
$parkingId=llama_ridb_import_upsert_site($db,9,'1006026399',$parkingPayload);
llama_ridb_import_upsert_site_facts($db,$parkingId,'1006026399',$parkingPayload['facts']);
llama_ridb_import_replace_site_features($db,$parkingId,'1006026399',$parkingPayload['features']);
$parkingSite=llama_place_campsite($db,9,$parkingId);
$parkingValues=admin_place_campsite_imported_form_values($parkingSite);
$parkingExtract=llama_ridb_site_answer_extract([['attrs'=>$parkingAttributes]]);
$parkingOutcomes=[];
foreach (['parking_size'=>'double','capacity_size_rating'=>'Double','back_in'=>'1','pull_through'=>'0','parallel'=>'0'] as $key=>$expected) {
    check(($parkingValues[$key]??null)===$expected,'Parking answer from stored Site: '.$key);
    $parkingOutcomes[$key]=llama_ridb_coverage_compare(llama_report_question($key),$parkingExtract['facts'],$parkingExtract['blocked'],$parkingValues,[],$key);
    check($parkingOutcomes[$key]==='matched','Active parking question compared: '.$key);
}
foreach ($parkingAttributes as $attr) {
    $coverage=llama_ridb_coverage_attribute($attr['AttributeName'],$attr['AttributeValue'],$parkingOutcomes);
    check($coverage['status']==='matched' && count($coverage['destinations'])>0,'Raw parking attribute has verified destination');
}
check(llama_ridb_site_answer_entries('Driveway Entry','Pull-Through')===['back_in'=>'0','pull_through'=>'1','parallel'=>'0'],'Pull-through recognized');
check(llama_ridb_site_answer_entries('Driveway Entry','Parallel')===['back_in'=>'0','pull_through'=>'0','parallel'=>'1'],'Parallel recognized');
check(llama_ridb_site_answer_entries('Driveway Entry','Back-in')===llama_ridb_site_answer_entries('Driveway Entry','Back-In'),'Capitalization does not create conflict');
check(llama_ridb_site_answer_entries('Double Driveway','N')===['parking_size'=>null],'Negative double driveway does not infer single');
check(llama_ridb_site_answer_entries('Capacity/Size Rating','Single')===['capacity_size_rating'=>'Single'],'Campsite capacity is distinct from parking size');
$conflicting=llama_ridb_site_answer_extract([['attrs'=>array_merge($parkingAttributes,[['AttributeName'=>'Double Driveway','AttributeValue'=>'N'],['AttributeName'=>'Driveway Entry','AttributeValue'=>'Parallel']])]]);
check(isset($conflicting['blocked']['parking_size'],$conflicting['blocked']['back_in'],$conflicting['blocked']['parallel']),'Conflicting source parking facts are held');
check(llama_place_report_campsite_answers($parkingSite,['parking_size'=>'triple','parallel'=>'1'])['parking_size']==='triple','Manual parking answer overrides RIDB');
echo "PASS: RIDB parking import, active questionnaire coverage, parallel and conflict protection.\n";


check(llama_ridb_campground_url('231860')==='https://www.recreation.gov/camping/campgrounds/231860','Canonical campground URL from facility ID');
check(llama_ridb_campground_url('231860/anything')===null,'Reject non-facility identifier');
llama_ridb_import_facility_facts($db,3,'231860',[],[]);
check($db->query("SELECT reservation_url FROM place_facility_facts WHERE place_id=3")->fetchColumn()==='https://www.recreation.gov/camping/campgrounds/231860','Missing reservation field populated during new import');
$db->exec("UPDATE place_facility_facts SET reservation_url='https://example.org/reservations' WHERE place_id=3");
llama_ridb_import_facility_facts($db,3,'231860',[],[]);
check($db->query("SELECT reservation_url FROM place_facility_facts WHERE place_id=3")->fetchColumn()==='https://example.org/reservations','Existing official reservation link not replaced');
echo "PASS: RIDB reservation URL fallback and correction protection.\n";


// The normal and safe RIDB import paths both use this blank-only writer.
$db->exec("CREATE TABLE place_amenities (place_id BIGINT UNSIGNED PRIMARY KEY,
    toilets TINYINT NULL, toilet_type VARCHAR(32) NULL, accessible_restrooms TINYINT NULL,
    showers TINYINT NULL, potable_water TINYINT NULL, dump_station TINYINT NULL,
    picnic_shelter TINYINT NULL, trash TINYINT NULL) ENGINE=InnoDB");
$values=llama_ridb_canonical_shared_values(['FacilityDescription'=>'Amenities include flush toilets, showers, drinking water, a dump station and a picnic pavilion.',
    'ATTRIBUTES'=>[['AttributeName'=>'Accessible Restrooms','AttributeValue'=>'Accessible Restrooms']]],
    ['site:50'=>['CampsiteType'=>'STANDARD ELECTRIC','ATTRIBUTES'=>[
        ['AttributeName'=>'TRASH COLLECTION','AttributeValue'=>'Trash Collection']]]],[]);
check(llama_ridb_canonical_fill_shared_amenities($db,1,$values)===8,'Fresh import fills all supported shared columns');
$stored=$db->query("SELECT * FROM place_amenities WHERE place_id=1")->fetch(PDO::FETCH_ASSOC);
check((int)$stored['accessible_restrooms']===1 && (int)$stored['dump_station']===1 && (int)$stored['showers']===1
    && $stored['toilet_type']==='flush' && (int)$stored['potable_water']===1,'These are the actual persisted Place amenity columns');
$db->exec("INSERT INTO place_amenities(place_id,showers,accessible_restrooms) VALUES (2,0,0)");
check(llama_ridb_canonical_fill_shared_amenities($db,2,$values)===6,'Safe repeat fills only the previously unanswered columns');
$stored=$db->query("SELECT * FROM place_amenities WHERE place_id=2")->fetch(PDO::FETCH_ASSOC);
check((int)$stored['showers']===0 && (int)$stored['accessible_restrooms']===0 && (int)$stored['dump_station']===1,
    'Explicit No values survive while other amenities fill');
check(llama_ridb_canonical_fill_shared_amenities($db,2,$values)===0,'Repeat import is idempotent');
echo "PASS: Structured shared Place amenities are saved on import and unanswered-only sync.\n";

   
// RIDB reports midnight with a redundant AM suffix. Verify the same value
// survives the import payload, persisted features, read model and audit.
$midnightAttrs=[
    ['AttributeName'=>'Checkin Time','AttributeValue'=>'0:00 AM'],
    ['AttributeName'=>'Checkout Time','AttributeValue'=>'6:00 PM'],
    ['AttributeName'=>'Shade','AttributeValue'=>'Full'],
    ['AttributeName'=>'Max Num of People','AttributeValue'=>'8'],
    ['AttributeName'=>'Driveway Grade','AttributeValue'=>'Slight'],
    ['AttributeName'=>'Accessible Picnic Table','AttributeValue'=>'Accessible Picnic Table'],
];
$midnightRaw=['CampsiteName'=>'Clock fixture','CampsiteType'=>'STANDARD NONELECTRIC','CampsiteAccessible'=>'No'];
$midnight=llama_ridb_import_site_payload($midnightRaw,$midnightAttrs);
check($midnight['facts']['checkin_time']==='00:00:00' && $midnight['facts']['checkout_time']==='18:00:00','Normalize redundant AM without changing PM');
check($midnight['identity']['accessible_status']==='no','Text No remains false');
$id=llama_ridb_import_upsert_site($db,9,'1006026398',$midnight);
llama_ridb_import_upsert_site_facts($db,$id,'1006026398',$midnight['facts']);
llama_ridb_import_replace_site_features($db,$id,'1006026398',$midnight['features']);
$site=llama_place_campsite($db,9,$id);
$answers=admin_place_campsite_imported_form_values($site);
$extracted=llama_ridb_site_answer_extract([['raw'=>$midnightRaw,'attrs'=>$midnightAttrs]]);
foreach (['check_in_begins'=>'00:00','checkout_ends'=>'18:00','environment_shade'=>'5','max_people'=>'8','parking_grade'=>'slight','accessible_picnic_table'=>'1'] as $key=>$value) {
    check(($answers[$key]??null)===$value,'Stored source value: '.$key);
    check(llama_ridb_coverage_compare(llama_report_question($key),$extracted['facts'],$extracted['blocked'],$answers,[],$key)==='matched','Coverage matches active destination: '.$key);
}
check(llama_ridb_exact_bool('false')===false && llama_ridb_exact_bool('unknown')===null,'Strict mirror flags');
check(llama_ridb_site_answer_entries('Shade','Yes')===['environment_shade'=>null],'Generic shade is not a measured rating');
// Refreshing previously imported structured facts uses new source evidence,
// even if a legacy fill-only summary is still present.
$updatedAttrs=[['AttributeName'=>'Max Num of People','AttributeValue'=>'6']];
$updated=llama_ridb_import_site_payload($midnightRaw,$updatedAttrs);
llama_ridb_import_upsert_site_facts($db,$id,'1006026398',$updated['facts']);
llama_ridb_import_replace_site_features($db,$id,'1006026398',$updated['features']);
$site=llama_place_campsite($db,9,$id);
check(llama_place_report_campsite_answers($site)['max_people']==='6','New exact evidence wins over stale summary');
check(llama_place_report_campsite_answers($site,['max_people'=>'10'])['max_people']==='10','Scout overrides still win');
$conflict=llama_ridb_import_site_payload($midnightRaw,array_merge($updatedAttrs,[['AttributeName'=>'Max Num of People','AttributeValue'=>'8']]));
llama_ridb_import_replace_site_features($db,$id,'1006026398',$conflict['features']);
check(!isset(llama_place_report_campsite_answers(llama_place_campsite($db,9,$id))['max_people']),'Conflicting source does not revive stale summary');
echo "PASS: RIDB midnight, active shade, typed amenities and repeat-import source consistency.\n";

// No network requests: a short source page with an advertised larger total
// must not be treated as complete; an exact cap is not a truncated result.
$pages=[];
$fetch=static function(string $path,array $query) use (&$pages):array {
    $pages[]=$query['offset'];
    $records=array_map(static fn($n)=>['CampsiteID'=>(string)$n],range(1,5));
    return ['data'=>['RECDATA'=>array_slice($records,$query['offset'],min(2,$query['limit'])),
        'METADATA'=>['RESULTS'=>['TOTAL_COUNT'=>5]]]];
};
$all=llama_ridb_fetch_all('/fixture',[],5,$fetch);
check($pages===[0,2,4] && $all['count']===5 && !$all['truncated'],'RIDB pagination follows total across short pages');
$partial=llama_ridb_fetch_all('/fixture',[],3,$fetch);
check($partial['count']===3 && $partial['truncated'],'RIDB cap correctly reports incomplete inventory');
check(llama_ridb_response_records(['data'=>[['CampsiteID'=>'1']]])===[['CampsiteID'=>'1']],'Direct list response survives');
check(llama_ridb_response_records(['data'=>['METADATA'=>[]]])===[],'Metadata is not a Site');
echo "PASS: RIDB pagination and payload shape.\n";

check(llama_ridb_canonical_consistent_number([['value'=>'20 ft'],['value'=>'20']])===20.0,'Uniform exact Place dimensions');
check(llama_ridb_canonical_consistent_number([['value'=>'20-30 ft'],['value'=>'20']])===null,'Place aggregate must not flatten ranges');
check(llama_ridb_canonical_consistent_number([['value'=>'20 m'],['value'=>'20']])===null,'Place aggregate must not reinterpret units');
check(llama_ridb_canonical_consistent_number([['value'=>'6'],['value'=>'6']],'count')===6.0,'Exact Place capacity');
check(llama_ridb_canonical_consistent_number([['value'=>'6 people'],['value'=>'6']],'count')===null,'Untranslatable capacity prevents uniform answer');
check(llama_ridb_site_answer_entries('Driveway Surface','Loose Gravel')===['parking_surface'=>'loose-gravel'],'Loose gravel differs from graded gravel');
check(llama_ridb_canonical_surface_value('Loose Gravel')==='loose-gravel','Site and Place surface use the same parser');
check(llama_ridb_site_consensus([['value'=>'Flat'],['value'=>'Level']],'grade')==='level','Equivalent exact grades agree');
echo "PASS: exact Place and Site dimension and surface parity.\n";

check(llama_ridb_canonical_presence('Grills','GRILLS')===true,'Named grill is affirmative Place evidence');
check(llama_ridb_canonical_presence('unknown','Accessible Restrooms')===null,'Unknown accessibility is not a positive fact');
check(!llama_ridb_canonical_name_contains([['name'=>'Accessible Toilets','value'=>'Unknown']],['accessible toilets']),'Never publish an unknown accessible toilet as present');
check(llama_ridb_canonical_presence('Not working','Water Hookup')===null,'Unrecognized nonempty text is not a positive hookup');
echo "PASS: Place amenity promotion requires affirmative source evidence.\n";

// Florida Campground (CO): generic standard type is not Site size. The
// group's 25-vehicle limit appears on 8/16-person individual records.
foreach ([['Single','8'],['Double','16']] as [$size,$people]) {
    $raw=['CampsiteName'=>'Florida fixture','CampsiteType'=>'STANDARD NONELECTRIC'];
    $attrs=[['AttributeName'=>'Capacity/Size Rating','AttributeValue'=>$size],
        ['AttributeName'=>'Max Num of People','AttributeValue'=>$people],
        ['AttributeName'=>'Max Num of Vehicles','AttributeValue'=>'25']];
    $extracted=llama_ridb_site_answer_extract([['raw'=>$raw,'attrs'=>$attrs]]);
    check(($extracted['facts']['capacity_size_rating']['value']??null)===$size,'Explicit capacity rating outweighs generic standard type');
    check(isset($extracted['blocked']['vehicle_capacity'])&&!isset($extracted['facts']['vehicle_capacity']),'Hold inconsistent source vehicle count');
    $payload=llama_ridb_import_site_payload($raw,$attrs);
    check($payload['facts']['max_vehicles']===null,'No implausible normalized vehicle capacity');
    check(count(array_filter($payload['features'],static fn($row)=>($row['feature_key']??'')==='max_vehicles'&&($row['feature_value']??'')==='25'))===1,'Raw vehicle evidence retained for review');
    $older=['source_provider'=>'Recreation.gov / RIDB','raw_site_type'=>'STANDARD NONELECTRIC','max_people'=>(int)$people,'max_vehicles'=>25];
    check(llama_ridb_site_vehicle_capacity_suspicious($older),'Previously imported official summary is held');
    $values=llama_place_report_campsite_answers($older,['vehicle_capacity'=>'3']);
    check(($values['vehicle_capacity']??null)==='3','Explicit human correction wins');
}
check(!llama_ridb_vehicle_capacity_suspicious(75,25,'Group','GROUP STANDARD NONELECTRIC'),'Keep confirmed group parking');
check(!llama_ridb_vehicle_capacity_suspicious(2,3,'Single','STANDARD NONELECTRIC'),'Modest equipment counts are not held');
check(!llama_ridb_vehicle_capacity_suspicious(6,12,null,'STANDARD ELECTRIC'),'Exact larger counts are not capped.');
check(!llama_ridb_site_vehicle_capacity_suspicious(['source_provider'=>'Llama Scout','raw_site_type'=>'STANDARD NONELECTRIC','max_people'=>8,'max_vehicles'=>25]),'Never suppress a human-verified capacity based on the source heuristic');
echo "PASS: Florida capacity rating and implausible RIDB vehicle counts.\n";
