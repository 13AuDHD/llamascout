<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/ridb-facility-inspector.php';
$dsn=(string)getenv('LLAMA_RIDB_LOOP_TEST_DSN');
if (!str_contains($dsn,'dbname=llama_ridb_loop_test')) throw new RuntimeException('Dedicated test schema required.');
$db=new PDO($dsn,'root',(string)getenv('LLAMA_RIDB_LOOP_TEST_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
function inspect_check(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$db->exec("CREATE TEMPORARY TABLE ridb_campsites (ridb_campsite_id VARCHAR(64) PRIMARY KEY,ridb_facility_id VARCHAR(64),source_json LONGTEXT)");
$db->exec("CREATE TEMPORARY TABLE ridb_facilities (ridb_facility_id VARCHAR(64) PRIMARY KEY,facility_name VARCHAR(100),facility_type_description VARCHAR(100))");
$db->exec("CREATE TEMPORARY TABLE ridb_campsite_attributes (id INT PRIMARY KEY,ridb_campsite_id VARCHAR(64),source_record_id VARCHAR(64),attribute_name VARCHAR(100),attribute_value VARCHAR(100),source_json LONGTEXT,synced_at DATETIME)");
$db->exec("CREATE TABLE ridb_raw_records (id BIGINT AUTO_INCREMENT PRIMARY KEY,
    feed VARCHAR(64),source_record_id VARCHAR(64),source_endpoint VARCHAR(255),
    entity_id VARCHAR(64),entity_type VARCHAR(64),parent_id VARCHAR(64),parent_type VARCHAR(64),
    source_json LONGTEXT,first_seen_at DATETIME,last_seen_at DATETIME) ENGINE=InnoDB");
$migration=file_get_contents(__DIR__.'/../migrations/20261205_ridb_inspector_lookup_indexes.sql');
// Strip whole-line SQL comments before splitting statements: comments may
// themselves contain semicolons. The migration contains only plain DDL.
$migration = preg_replace('/^\h*--[^\r\n]*/m', '', $migration);
foreach ([1,2] as $_) foreach (explode(';',$migration) as $sql) if (trim($sql)!=='') $db->exec($sql);
$raw=['CampsiteID'=>'18','CampsiteName'=>'Scanpay 1','CampsiteType'=>'MANAGEMENT',
    'ENTITYMEDIA'=>[['URL'=>'https://example.com/site18.jpg']],
    'ATTRIBUTES'=>[['AttributeName'=>'Max Num of People','AttributeValue'=>'6']]];
$stmt=$db->prepare('INSERT INTO ridb_campsites VALUES (?,?,?)');
$stmt->execute(['18','100',json_encode($raw)]);
$db->exec("INSERT INTO ridb_facilities VALUES ('100','Fixture','Campground')");
$db->exec("INSERT INTO ridb_campsite_attributes VALUES (1,'18','a1','Max Num of People','6','{}',NOW())");
$insert=$db->prepare('INSERT INTO ridb_raw_records (feed,source_record_id,entity_id,entity_type,parent_id,parent_type,source_json) VALUES (?,?,?,?,?,?,?)');
foreach ([
    ['campsites','18','18','Campsite','100','Facility',$raw],
    ['media','m1','18','Campsite','18','Campsite',['URL'=>'https://example.com/one.jpg']],
    ['media','m2','18','Campsite','','',['URL'=>'https://example.com/two.jpg']],
    ['media','m3','','','18','CAMPSITE',['URL'=>'https://example.com/three.jpg']],
    ['media','wrong','18','Facility','18','Facility',['URL'=>'https://example.com/wrong.jpg']],
    ['media','other','19','Campsite','19','Campsite',['URL'=>'https://example.com/other.jpg']],
    ['campsite_attributes','a1','','','18','Campsite',['AttributeName'=>'Max Num of People']],
    ['campsite_permitted_equipment','e1','','','18','campsite',['EquipmentName'=>'Tent']],
] as $row) {
    $row[6]=json_encode($row[6],JSON_THROW_ON_ERROR);
    $insert->execute($row);
}
$before=(int)$db->query('SELECT COUNT(*) FROM ridb_raw_records')->fetchColumn();
$detail=llama_ridb_inspector_load_campsite($db,'100','18');
inspect_check($detail['raw_record']['CampsiteType']==='MANAGEMENT','Held record stays inspectable');
inspect_check(count($detail['embedded_media'])===1 && count($detail['normalized_attributes'])===1,'Cached evidence retained');
inspect_check(count($detail['mirrored_media'])===3 && count($detail['mirrored_attributes'])===1 &&
    count($detail['mirrored_equipment'])===1,'Exact paths exclude unrelated records and deduplicate media');
inspect_check(!$detail['mirror_warnings'],'Indexed fixture completes without warnings');
$readable=llama_ridb_inspector_readable_site($detail);
inspect_check($readable['facts']['Site']==='Scanpay 1' && $readable['facts']['RIDB Site ID']==='18','Readable facts retain exact Site identity.');
inspect_check(count($readable['attributes'])===1 && array_values($readable['attributes'][0]['values'])===['6'],
    'Identical cached attributes are shown once and missing mirror values do not create false conflicts.');
inspect_check($readable['equipment'][0]['name']==='Tent','Supplementary equipment is readable.');
$bad=$raw;$bad['CampsiteID']='19';$bad['CampsiteName']='Wrong Site';
$update=$db->prepare("UPDATE ridb_raw_records SET source_json=? WHERE feed='campsites' AND source_record_id='18'");
$update->execute([json_encode($bad,JSON_THROW_ON_ERROR)]);
$guarded=llama_ridb_inspector_load_campsite($db,'100','18');
inspect_check($guarded['raw_record']['CampsiteID']==='18' && count($guarded['mirror_warnings'])===1,
    'Wrong mirror Site payload is rejected in favor of the exact local cache.');
$update->execute([json_encode($raw,JSON_THROW_ON_ERROR)]);
inspect_check((int)$db->query('SELECT COUNT(*) FROM ridb_raw_records')->fetchColumn()===$before,'Inspect is read-only');
$rejected=false;
try { llama_ridb_inspector_load_campsite($db,'999','18'); } catch (RuntimeException) {$rejected=true;}
inspect_check($rejected,'Wrong facility rejected before mirror queries');
$db->exec('SET SESSION max_statement_time = 0.05');
$warnings=[];
$rows=llama_ridb_inspector_mirror_query($db,'SELECT SLEEP(0.4) AS slow',[],$warnings,'Timeout fixture');
inspect_check($rows===[] && count($warnings)===1,'Statement timeout returns warning instead of failing page');
inspect_check(abs((float)$db->query('SELECT @@SESSION.max_statement_time')->fetchColumn()-0.05)<0.0001,'Original stricter limit restored');
$db->exec('SET SESSION max_statement_time = 0');
$db->exec("DELETE FROM ridb_raw_records WHERE feed='campsites'");
$detail=llama_ridb_inspector_load_campsite($db,'100','18');
inspect_check($detail['raw_record']['CampsiteType']==='MANAGEMENT' && count($detail['embedded_media'])===1,
    'Normalized raw record remains available if the optional mirror record is absent');
echo "RIDB Inspector indexed lookup and timeout regression passed\n";

// State index must recover from a facility-specific address or a linked
// normalized Place, not silently hide a facility such as Seawall in Maine.
$db->exec("ALTER TABLE ridb_facilities ADD COLUMN state_code VARCHAR(120) NULL, ADD COLUMN city VARCHAR(120) NULL");
$db->exec("INSERT INTO ridb_facilities (ridb_facility_id,facility_name,facility_type_description,state_code,city) VALUES
 ('234674','Seawall','Campground',NULL,NULL),
 ('200','Linked','Campground',NULL,'Existing City'),
 ('201','Conflict','Campground',NULL,NULL),
 ('202','Known','Campground','CO','Existing'),
 ('203','Conflicting address','Campground',NULL,NULL)");
inspect_check(llama_ridb_catalog_fill_address_location($db,'234674',[['AddressStateCode'=>'ME','City'=>'Southwest Harbor']])===1,
    'Direct facility addresses populate the normalized RIDB catalogue.');
$row=$db->query("SELECT state_code,city FROM ridb_facilities WHERE ridb_facility_id='234674'")->fetch(PDO::FETCH_ASSOC);
inspect_check($row['state_code']==='ME' && $row['city']==='Southwest Harbor','Seawall can be found by Maine.');
inspect_check(llama_ridb_catalog_fill_address_location($db,'203',[
    ['AddressStateCode'=>'CO'],['AddressStateCode'=>'NM']])===0,'Conflicting authoritative addresses are not guessed.');
inspect_check(llama_ridb_catalog_fill_linked_locations($db,[
    ['source_external_id'=>'200','place_state'=>'Maine','place_city'=>'New City'],
    ['source_external_id'=>'201','place_state'=>'Colorado','place_city'=>''],
    ['source_external_id'=>'201','place_state'=>'New Mexico','place_city'=>''],
    ['source_external_id'=>'202','place_state'=>'Maine','place_city'=>'New City'],
])===1,'Only unambiguous missing linked states repaired.');
$row=$db->query("SELECT state_code,city FROM ridb_facilities WHERE ridb_facility_id='200'")->fetch(PDO::FETCH_ASSOC);
inspect_check($row['state_code']==='ME' && $row['city']==='Existing City','Preserve existing city and fill state from exact link.');
inspect_check($db->query("SELECT state_code FROM ridb_facilities WHERE ridb_facility_id='201'")->fetchColumn()===null,'Conflicting linked states remain unresolved.');
inspect_check($db->query("SELECT state_code FROM ridb_facilities WHERE ridb_facility_id='202'")->fetchColumn()==='CO','Known state never overwritten.');
inspect_check(llama_ridb_catalog_filter(['state'=>'missing'])['state']==='missing','Missing-state filter survives normalization.');
echo "PASS: Seawall direct address, linked Place location backfill, conflicts and preservation.\n";


// The two GET filters must route to the right visible tab.
$ridbPage=file_get_contents(__DIR__.'/../../admin/ridb.php');
inspect_check(is_string($ridbPage) && preg_match('~<form\s+class="admin-user-action-box ridb-catalog-filters"\s+method="get"\s+action="/ridb\.php"\s*>\s*<input type="hidden" name="letter"~',$ridbPage)===1
    && str_contains($ridbPage, "? 'feed' : 'facilities'"),
    'Facility filters explicitly return to the default catalog, even after visiting the source feed.');
inspect_check(preg_match('~<form class="admin-user-action-box ridb-feed-filters" method="get" action="/ridb\.php">\s*<input type="hidden" name="tab" value="feed">\s*<div class="admin-integration-summary">\s*<label><span>Source change~',$ridbPage)===1,
    'Source-change filters retain the feed tab.');
echo "PASS: RIDB catalog and source refresh forms have independent tab destinations.\n";
