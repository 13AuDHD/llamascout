<?php
declare(strict_types=1);

require_once dirname(__DIR__,2) . '/app/place-report/rating-scale-mutable-migration.php';

$dsn = getenv('LLAMA_RATING_MIGRATION_TEST_DSN') ?: '';
if (!str_contains($dsn, 'dbname=llama_rating_migration_test;')) {
    throw new RuntimeException('Use only the disposable rating migration test database.');
}
$db = new PDO($dsn, getenv('LLAMA_RATING_MIGRATION_TEST_USER') ?: 'root',
    getenv('LLAMA_RATING_MIGRATION_TEST_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
]);
$assert = static function(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

$inventory = llama_rating_scale_migration_inventory();
$ops = llama_rating_migration_legacy_column_operations($inventory);
$tables=[];
foreach($ops as $id=>$op) {
    $tables[$op['table']][$op['column']]=true;
}
foreach($tables as $table=>$columns) {
    $defs=['id INT NOT NULL AUTO_INCREMENT PRIMARY KEY','place_id INT NULL'];
    if($table==='place_sensory') $defs[]='period VARCHAR(16) NULL';
    foreach($columns as $column=>$_) $defs[]="`$column` TINYINT NULL";
    if($table==='place_details') $defs[]='max_people INT NULL';
    if($table==='place_connectivity') $defs[]='unrelated_count INT NULL';
    $db->exec("CREATE TABLE `$table` (".implode(',',$defs).") ENGINE=InnoDB");
}
$db->exec("CREATE TABLE site_settings (setting_key VARCHAR(191) PRIMARY KEY,setting_value VARCHAR(255)) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_report_current_answers (place_id INT,target_scope VARCHAR(16),target_source VARCHAR(64),target_id INT,question_key VARCHAR(191),answer_state VARCHAR(16),value_json JSON,PRIMARY KEY(place_id,target_scope,target_source,target_id,question_key)) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_report_scoped_answers (place_id INT,scope_type VARCHAR(16),scope_source VARCHAR(64),scope_id INT,field_key VARCHAR(191),value_json JSON,PRIMARY KEY(place_id,scope_type,scope_source,scope_id,field_key)) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_season_answers (id INT PRIMARY KEY,question_key VARCHAR(191),answer_state VARCHAR(16),value_json JSON) ENGINE=InnoDB");
$db->exec("CREATE TABLE resource_scout_current_answers (id INT PRIMARY KEY,service_type VARCHAR(64),group_key VARCHAR(64),question_key VARCHAR(191),answer_state VARCHAR(16),value_json JSON,row_version INT) ENGINE=InnoDB");
$db->exec("CREATE TABLE resources (id INT PRIMARY KEY,experience_json JSON) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_drafts (id INT PRIMARY KEY,form_data JSON) ENGINE=InnoDB");

$db->exec("INSERT INTO place_connectivity (overall,att,unrelated_count) VALUES (1,2,1),(NULL,5,1),(0,1,1)");
$db->exec("INSERT INTO place_sensory (period,noise) VALUES ('daytime',1),('nighttime',1),('unsupported',1)");
$db->exec("INSERT INTO place_details (max_people) VALUES (1)");
$unknown=llama_place_report_unknown_token();
$insert=$db->prepare("INSERT INTO place_report_current_answers VALUES (1,'site','campsite_record',2,?,?,?)");
foreach ([
    ['connectivity_overall','answered',1],['amenity_wifi','answered',true],
    ['daytime_noise','answered',2],['amenity_picnic_table','unknown',null],
] as [$key,$state,$value]) $insert->execute([$key,$state,llama_rating_migration_json($value)]);
$insert=$db->prepare("INSERT INTO place_report_scoped_answers VALUES (1,'site','campsite_record',2,?,?)");
foreach (['site_wifi_rating'=>'1','site_potable_water'=>false,'amenity_picnic_table'=>$unknown] as $key=>$value) {
    $insert->execute([$key,llama_rating_migration_json($value)]);
}
$db->exec("INSERT INTO place_season_answers VALUES (1,'site_potable_water','answered','false'),(2,'amenity_wifi','unknown','null')");
$insert=$db->prepare("INSERT INTO resource_scout_current_answers VALUES (?,?,?,?,?,?,1)");
foreach ([
    [1,'toilet','men','facility_cleanliness','answered','1'],
    [2,'toilet','women','facility_cleanliness','answered','5'],
    [3,'toilet','men','facility_toilet_paper','unknown',null],
    [4,'toilet','men','facility_toilet_count','answered','1'],
    [5,'toilet','women','facility_toilet_paper','unanswered',null],
] as [$id,$service,$group,$key,$state,$value]) $insert->execute([$id,$service,$group,$key,$state,llama_rating_migration_json($value)]);
$resource=['toilet'=>['men'=>['facility_cleanliness'=>'1','facility_toilet_count'=>'1','facility_toilet_paper'=>'unknown']],
    'shower'=>['general'=>['facility_cleanliness'=>'3','service_access_notes'=>'unknown']]];
$db->prepare('INSERT INTO resources VALUES (1,?)')->execute([llama_rating_migration_json($resource)]);
$draft=['name'=>'A site','connectivity_overall'=>'1','amenity_wifi'=>'0','max_people'=>'1','site_wifi_rating'=>'1',
    'amenity_picnic_table'=>$unknown,'_draft_site_photos'=>[['path'=>'/test/1.jpg']]];
$db->prepare('INSERT INTO place_drafts VALUES (1,?)')->execute([llama_rating_migration_json($draft)]);
$scalar=static fn(string $sql)=>$db->query($sql)->fetchColumn();
$json=static fn(string $sql)=>json_decode((string)$scalar($sql),true,512,JSON_THROW_ON_ERROR);
$rejected=false;
try { llama_rating_scale_migrate_mutable_current($db); } catch (LogicException) { $rejected=true; }
$assert($rejected,'Cannot execute outside a transaction.');
$db->beginTransaction();
$counts=llama_rating_scale_migrate_mutable_current($db);
$assert($counts['place_connectivity.overall:']===1,'Exactly one old minimum for overall connectivity.');
$assert((int)$scalar('SELECT overall FROM place_connectivity WHERE id=1')===0,'Legacy rating 1 becomes zero.');
$assert((int)$scalar('SELECT att FROM place_connectivity WHERE id=1')===2,'Other ratings unchanged.');
$assert((int)$scalar('SELECT unrelated_count FROM place_connectivity WHERE id=1')===1,'Unrelated count unchanged.');
$assert((int)$scalar('SELECT max_people FROM place_details WHERE id=1')===1,'Physical count unchanged.');
$assert((int)$scalar("SELECT noise FROM place_sensory WHERE period='unsupported'")===1,'Unregistered period untouched.');
$assert((int)$scalar("SELECT SUM(noise) FROM place_sensory WHERE period IN ('daytime','nighttime')")===0,'Both registered sensory periods migrate.');
$assert($json("SELECT value_json FROM place_report_current_answers WHERE question_key='connectivity_overall'")===0,'Canonical rating converted.');
$assert($json("SELECT value_json FROM place_report_current_answers WHERE question_key='amenity_wifi'")===true,'Yes stays Yes.');
$assert((int)$scalar("SELECT COUNT(*) FROM place_report_current_answers WHERE answer_state='unknown'")===0,'Unknown current answer removed.');
$assert($json("SELECT value_json FROM place_report_scoped_answers WHERE field_key='site_wifi_rating'")==='0','Legacy scoped string stays a string.');
$assert($json("SELECT value_json FROM place_report_scoped_answers WHERE field_key='site_potable_water'")===false,'Scoped No preserved.');
$assert((int)$scalar("SELECT COUNT(*) FROM place_report_scoped_answers WHERE field_key='amenity_picnic_table'")===0,'Scoped Unknown omitted.');
$assert((int)$scalar("SELECT COUNT(*) FROM place_season_answers WHERE answer_state='unknown'")===0,'Seasonal Unknown removed.');
$assert($json("SELECT value_json FROM resource_scout_current_answers WHERE id=1")==='0','Resource group rating converted.');
$assert($json("SELECT value_json FROM resource_scout_current_answers WHERE id=2")==='5','Other Resource group unchanged.');
$assert($scalar("SELECT answer_state FROM resource_scout_current_answers WHERE id=3")==='unanswered','Resource Unknown becomes missing tombstone.');
$assert($json("SELECT value_json FROM resource_scout_current_answers WHERE id=4")==='1','Resource count preserved.');
$assert((int)$scalar("SELECT row_version FROM resource_scout_current_answers WHERE id=5")===1,'Existing tombstone is untouched.');
$converted=$json('SELECT experience_json FROM resources WHERE id=1');
$assert($converted['toilet']['men']===['facility_cleanliness'=>'0','facility_toilet_count'=>'1']
    && $converted['shower']['general']===$resource['shower']['general'],'Resource typed cleanup preserves notes.');
$convertedDraft=$json('SELECT form_data FROM place_drafts WHERE id=1');
$assert($convertedDraft['_rating_scale_version']==='2' && $convertedDraft['connectivity_overall']==='0'
    && $convertedDraft['amenity_wifi']==='0' && $convertedDraft['max_people']==='1'
    && $convertedDraft['_draft_site_photos']===$draft['_draft_site_photos']
    && !isset($convertedDraft['amenity_picnic_table']),'Saved draft version and exact typed conversion.');
$assert(array_sum(llama_rating_scale_migrate_mutable_current($db))===0,'Repeat within legacy transaction changes nothing.');
$assert((int)$scalar('SELECT COUNT(*) FROM site_settings')===0,'Worker never activates marker.');
$db->rollBack();
$assert((int)$scalar('SELECT overall FROM place_connectivity WHERE id=1')===1,'Caller rollback restores legacy facts.');
$assert($json('SELECT form_data FROM place_drafts WHERE id=1')===$draft,'Rollback restores draft.');
$db->exec("INSERT INTO site_settings VALUES ('place_report_rating_scale_version','2')");
$db->beginTransaction();
$rejected=false;
try { llama_rating_scale_migrate_mutable_current($db); } catch (LogicException) { $rejected=true; }
$db->rollBack();
$assert($rejected,'Refuse any conversion after activation.');
echo "PASS: transactional mutable rating conversion, Unknown omission, draft versioning, repeat safety, rollback, marker refusal.\n";
