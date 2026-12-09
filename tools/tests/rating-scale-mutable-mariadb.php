<?php
declare(strict_types=1);

require_once dirname(__DIR__,2) . '/tools/migrations/rating-scale/rating-scale-submission-migration.php';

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
$db->exec("CREATE TABLE place_season_answers (id INT PRIMARY KEY,question_key VARCHAR(191),answer_state VARCHAR(16),value_json JSON,target_scope VARCHAR(16)) ENGINE=InnoDB");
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
$db->exec("INSERT INTO place_season_answers VALUES (1,'site_potable_water','answered','false','site'),(2,'amenity_wifi','unknown','null','place'),(3,'seasonal_place_closed','answered','false','place'),(4,'seasonal_sites_closed','unknown','null','place'),(5,'seasonal_booking_method','answered','\"reservable\"','place')");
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
$assert($json("SELECT value_json FROM place_season_answers WHERE id=3")===false
    && $json("SELECT value_json FROM place_season_answers WHERE id=5")==='reservable',
    'Legacy seasonal operating overrides are typed separately and preserved.');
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
// Exercise every mutable submission shape in the same transaction.
$db->exec("CREATE TABLE IF NOT EXISTS places (id INT PRIMARY KEY) ENGINE=InnoDB");
$db->exec("ALTER TABLE places ADD COLUMN place_report_answer_state JSON NULL");
$db->exec("CREATE TABLE IF NOT EXISTS place_amenities (id INT PRIMARY KEY,place_id INT) ENGINE=InnoDB");
$db->exec("ALTER TABLE place_amenities ADD COLUMN picnic_table TINYINT NULL");
$db->exec("INSERT INTO places (id,place_report_answer_state) VALUES (1,'[\"amenity_picnic_table\"]')");
$db->exec("INSERT INTO place_amenities (id,place_id,picnic_table) VALUES (1,1,1)");
$db->exec("CREATE TABLE place_submissions (id INT PRIMARY KEY,submission_data JSON,revision_history JSON) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_site_submissions (id INT PRIMARY KEY,submission_data JSON) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_area_submissions (id INT PRIMARY KEY,answers_json JSON) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_update_submissions (id INT PRIMARY KEY,proposed_changes JSON,original_values JSON,revision_history JSON) ENGINE=InnoDB");
$db->exec("CREATE TABLE resource_submissions (id INT PRIMARY KEY,target_resource_id INT,base_snapshot CHAR(64),status VARCHAR(24),form_data JSON) ENGINE=InnoDB");
$nested=['connectivity'=>['overall'=>1,'att'=>3],'amenities'=>['picnic_table'=>1,'wifi'=>false],
    '_answer_state'=>['amenity_picnic_table'],'photos'=>[['path'=>'/test/1.jpg']],'description'=>'Unknown road; 1 mile'];
$history=[['type'=>'needs-changes','review_notes'=>'Keep 1 mile','snapshot'=>['data'=>$nested,'photos'=>['/test/1.jpg']]],
    ['type'=>'resubmitted','changes'=>[
        ['field'=>'connectivity_overall','before_state'=>'answered','before_value'=>1,'after_state'=>'answered','after_value'=>4],
        ['field'=>'amenity_picnic_table','before_state'=>'unknown','before_value'=>1,'after_state'=>'answered','after_value'=>false],
    ]]];
$encode=static fn($v)=>llama_rating_migration_json($v);
$db->prepare('INSERT INTO place_submissions VALUES (1,?,?)')->execute([$encode($nested),$encode($history)]);
$site=['answers'=>['site_wifi_rating'=>'1','site_potable_water'=>false,'max_people'=>1,'daytime_noise'=>$unknown],
    'site_name'=>'1','photos'=>[['path'=>'/site/1.jpg']]];
$db->prepare('INSERT INTO place_site_submissions VALUES (1,?)')->execute([$encode($site)]);
$area=['answers'=>['facility_cleanliness'=>'1','facility_toilet_count'=>1,'facility_toilet_paper'=>$unknown],'coordinates'=>'1, 2'];
$db->prepare('INSERT INTO place_area_submissions VALUES (1,?),(2,?)')->execute([$encode($area),$encode($area['answers'])]);
$proposed=['connectivity.overall'=>1,'amenities.wifi'=>false,'amenities.picnic_table'=>null];
$original=['connectivity.overall'=>2,'amenities.wifi'=>1,'amenities.picnic_table'=>1];
$updateHistory=[['type'=>'submitted','proposed'=>$proposed,'original'=>$original,'unknown_fields'=>['amenity_picnic_table'],
    'original_unknown_fields'=>['amenity_wifi'],'contributor_notes'=>'unknown location, 1 mile']];
$db->prepare('INSERT INTO place_update_submissions VALUES (1,?,?,?)')->execute([$encode($proposed),$encode($original),$encode($updateHistory)]);
$scoped=['__scoped_report__'=>['scope'=>'site','source'=>'campsite_record','id'=>2,'answers'=>['site_wifi_rating'=>'1','site_potable_water'=>false,'daytime_noise'=>$unknown],
    'site_identity'=>['site_number'=>'1']]];
$scopedOriginal=['__scoped_report__'=>['answers'=>[
    'site_wifi_rating'=>['recorded'=>true,'value'=>'1','effective_recorded'=>true,'effective_value'=>'1'],
    'site_potable_water'=>['recorded'=>true,'value'=>$unknown,'effective_recorded'=>true,'effective_value'=>$unknown],
    'daytime_noise'=>['recorded'=>true,'value'=>2],
    ],'site_identity'=>['site_number'=>'2']]];
$db->prepare('INSERT INTO place_update_submissions VALUES (2,?,?,?)')->execute([$encode($scoped),$encode($scopedOriginal),$encode([])]);
$oldScoped=['__scoped_report__'=>['scope'=>'site','id'=>2,'field_key'=>'site_wifi_rating','value'=>'1']];
$oldPrior=['__scoped_report__'=>['recorded'=>true,'value'=>'1']];
$db->prepare('INSERT INTO place_update_submissions VALUES (3,?,?,?)')->execute([$encode($oldScoped),$encode($oldPrior),$encode([])]);
$load=static function(PDO $db,int $id):array {
    $q=$db->prepare('SELECT experience_json FROM resources WHERE id=?'); $q->execute([$id]);
    $v=$q->fetchColumn(); return $v===false ? [] : ['experience'=>json_decode($v,true,512,JSON_THROW_ON_ERROR)];
};
$hash=static fn(array $v):string=>hash('sha256',llama_rating_migration_json($v));
$oldHash=$hash($load($db,1)); $staleHash=str_repeat('f',64);
$resourceSubmission=['experience'=>$resource,'_resource_observation'=>['experience'=>$resource,'notes'=>'unknown'],
    '_photos'=>[['path'=>'/resource/1.jpg']],'parent_place_id'=>1];
$db->prepare("INSERT INTO resource_submissions VALUES (1,1,?,'pending',?),(2,1,?,'needs-changes',?),(3,1,?,'approved',?)")
    ->execute([$oldHash,$encode($resourceSubmission),$staleHash,$encode($resourceSubmission),$oldHash,$encode($resourceSubmission)]);
$db->beginTransaction();
$all=llama_rating_scale_migrate_mutable_and_submissions($db,$load,$hash);
$assert($all['published_unknown']===1 && $json('SELECT place_report_answer_state FROM places WHERE id=1')===[],
    'Remove published Unknown metadata.');
$assert($scalar('SELECT picnic_table FROM place_amenities WHERE id=1')===null,'Clear masked legacy value rather than expose default.');
$next=$json('SELECT submission_data FROM place_submissions WHERE id=1');
$assert($next['connectivity']===['overall'=>0,'att'=>3] && $next['amenities']===['picnic_table'=>null,'wifi'=>false]
    && !isset($next['_answer_state']) && $next['description']===$nested['description'] && $next['photos']===$nested['photos'],
    'Nested Place submission preserves facts and photos, clears Unknown.');
$events=$json('SELECT revision_history FROM place_submissions WHERE id=1');
$assert($events[0]['snapshot']['data']===$next && $events[0]['review_notes']===$history[0]['review_notes']
    && $events[1]['changes'][0]['before_value']===0
    && $events[1]['changes'][1]['before_state']==='unanswered' && $events[1]['changes'][1]['before_value']===null
    && $events[1]['changes'][1]['after_value']===false,'Revision snapshots and diffs migrate without removing event identity.');
$next=$json('SELECT submission_data FROM place_site_submissions WHERE id=1');
$assert($next['answers']===['site_wifi_rating'=>'0','site_potable_water'=>false,'max_people'=>1] && $next['site_name']==='1','Standalone Site submission.');
$assert($json('SELECT answers_json FROM place_area_submissions WHERE id=1')===['answers'=>['facility_cleanliness'=>'0','facility_toilet_count'=>1],'coordinates'=>'1, 2']
    && $json('SELECT answers_json FROM place_area_submissions WHERE id=2')===['facility_cleanliness'=>'0','facility_toilet_count'=>1],'Both Area payload layouts.');
$assert($json('SELECT proposed_changes FROM place_update_submissions WHERE id=1')===['connectivity.overall'=>0,'amenities.wifi'=>false]
    && $json('SELECT original_values FROM place_update_submissions WHERE id=1')===['connectivity.overall'=>2,'amenities.wifi'=>null,'amenities.picnic_table'=>1],
    'Update proposed Unknown is omitted; original Unknown becomes missing baseline.');
$events=$json('SELECT revision_history FROM place_update_submissions WHERE id=1');
$assert($events[0]['unknown_fields']===[] && $events[0]['original_unknown_fields']===[]
    && $events[0]['contributor_notes']===$updateHistory[0]['contributor_notes'],'Update event flags and notes.');
$next=$json('SELECT proposed_changes FROM place_update_submissions WHERE id=2')['__scoped_report__'];
$prior=$json('SELECT original_values FROM place_update_submissions WHERE id=2')['__scoped_report__'];
$assert($next['answers']===['site_wifi_rating'=>'0','site_potable_water'=>false] && $next['site_identity']===['site_number'=>'1']
    && $prior['answers']['site_wifi_rating']['effective_value']==='0'
    && $prior['answers']['site_potable_water']===['recorded'=>false,'value'=>null,'effective_recorded'=>false,'effective_value'=>null],
    'Scoped proposal and effective/direct baselines.');
$next=$json('SELECT proposed_changes FROM place_update_submissions WHERE id=3')['__scoped_report__'];
$assert($next['answers']===['site_wifi_rating'=>'0'] && !isset($next['field_key']),'Legacy single-question scoped proposal.');
$next=$json('SELECT form_data FROM resource_submissions WHERE id=1');
$assert($next['experience']['toilet']['men']===['facility_cleanliness'=>'0','facility_toilet_count'=>'1']
    && $next['_resource_observation']['experience']===$next['experience'] && $next['_photos']===$resourceSubmission['_photos'],
    'Resource full and sparse observation payloads.');
$assert($all['resource_baselines']===1 && $scalar('SELECT base_snapshot FROM resource_submissions WHERE id=1')===$hash($load($db,1))
    && $scalar('SELECT base_snapshot FROM resource_submissions WHERE id=2')===$staleHash
    && $scalar('SELECT base_snapshot FROM resource_submissions WHERE id=3')===$oldHash,
    'Only previously matching active Resource update baseline is refreshed.');
$assert(array_sum(llama_rating_scale_migrate_mutable_and_submissions($db,$load,$hash))===0,'Combined migration is repeat-safe before activation.');
$db->rollBack();
$assert($json('SELECT submission_data FROM place_submissions WHERE id=1')===$nested
    && $scalar('SELECT base_snapshot FROM resource_submissions WHERE id=1')===$oldHash
    && (int)$scalar('SELECT picnic_table FROM place_amenities WHERE id=1')===1,'Combined rollback restores payloads, masked value and hash.');
echo "PASS: mutable submission and revision conversion, scoped baselines, published Unknown metadata, Resource conflict hashes.\n";
$db->exec("INSERT INTO site_settings VALUES ('place_report_rating_scale_version','2')");
$db->beginTransaction();
$rejected=false;
try { llama_rating_scale_migrate_mutable_current($db); } catch (LogicException) { $rejected=true; }
$db->rollBack();
$assert($rejected,'Refuse any conversion after activation.');
echo "PASS: transactional mutable rating conversion, Unknown omission, draft versioning, repeat safety, rollback, marker refusal.\n";


// Exercise the actual vehicle recovery SQL against the disposable MariaDB
// database. Match the two production tables and the split campsite identity
// and fact schema, including legacy JSON strings and new JSON integers.
$db->exec("CREATE TABLE place_campsites (id INT PRIMARY KEY,place_id INT NOT NULL,source_provider VARCHAR(60),source_external_id VARCHAR(120)) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_campsite_facts (campsite_id INT PRIMARY KEY,max_vehicles INT UNSIGNED) ENGINE=InnoDB");
$db->exec("INSERT INTO place_campsites VALUES
    (20,1,'Recreation.gov / RIDB','official-20'),
    (21,1,'ridb','official-21'),
    (22,1,'manual',NULL),
    (23,2,'ridb','different-place'),
    (24,1,'ridb','official-24'),
    (25,1,'ridb',NULL)");
$db->exec("INSERT INTO place_campsite_facts VALUES (20,37),(21,11),(22,48),(23,70),(24,10),(25,60)");
$current=$db->prepare("INSERT INTO place_report_current_answers VALUES (1,'site','campsite_record',?,'vehicle_capacity','answered',?)");
$scoped=$db->prepare("INSERT INTO place_report_scoped_answers VALUES (1,'site','campsite_record',?,'vehicle_capacity',?)");
foreach ([20=>'11',21=>'11',22=>'11',23=>'11',24=>'11',25=>'11',26=>'11',27=>11,28=>'9'] as $id=>$capacity) {
    $encoded=json_encode($capacity,JSON_THROW_ON_ERROR);
    $current->execute([$id,$encoded]);
    $scoped->execute([$id,$encoded]);
}
$runVehicleMigration=static function(PDO $db):void {
    $sql=file_get_contents(dirname(__DIR__).'/migrations/20261209_precise_vehicle_capacity.sql');
    if ($sql===false) throw new RuntimeException('Missing vehicle recovery SQL.');
    $sql=preg_replace('/^--[^\r\n]*$/m','',$sql);
    foreach(explode(';',$sql) as $statement) {
        $statement=trim($statement);
        if ($statement==='') continue;
        if (preg_match('/^SELECT\b/i',$statement)) {
            $db->query($statement)->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $db->exec($statement);
        }
    }
};
$expected=[20=>37,21=>11,22=>'10+',23=>'10+',24=>'10+',25=>'10+',26=>'10+',27=>11,28=>'9'];
$readVehicleAnswers=static function(PDO $db,string $table,string $key,string $id):array {
    $rows=$db->query("SELECT $id,value_json FROM $table WHERE $key='vehicle_capacity' ORDER BY $id")->fetchAll(PDO::FETCH_KEY_PAIR);
    return array_map(static fn($value)=>json_decode($value,true,512,JSON_THROW_ON_ERROR),$rows);
};
$runVehicleMigration($db);
foreach ([
    ['place_report_current_answers','question_key','target_id'],
    ['place_report_scoped_answers','field_key','scope_id'],
] as [$table,$key,$id]) {
    $assert($readVehicleAnswers($db,$table,$key,$id)===$expected,
        'Vehicle migration recovers official exact counts and preserves unresolved buckets in '.$table);
}
$runVehicleMigration($db);
foreach ([
    ['place_report_current_answers','question_key','target_id'],
    ['place_report_scoped_answers','field_key','scope_id'],
] as [$table,$key,$id]) {
    $assert($readVehicleAnswers($db,$table,$key,$id)===$expected,
        'Vehicle migration rerun leaves exact numeric eleven and all other answers unchanged in '.$table);
}
echo "PASS: actual vehicle capacity SQL, official identity matching, unresolved buckets, exact integer eleven, repeat safety.\n";
