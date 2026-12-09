<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/tools/migrations/rating-scale/rating-scale-history-migration.php';
require_once dirname(__DIR__,2).'/app/resource-report-history-writer.php';

$dsn=getenv('LLAMA_RATING_MIGRATION_TEST_DSN') ?: '';
if (!str_contains($dsn,'dbname=llama_rating_migration_test;')) throw new RuntimeException('Disposable test DB required.');
$db=new PDO($dsn,getenv('LLAMA_RATING_MIGRATION_TEST_USER') ?: 'root',getenv('LLAMA_RATING_MIGRATION_TEST_PASSWORD') ?: '',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,
]);
$db->exec('CREATE DATABASE llama_rating_history_test CHARACTER SET utf8mb4');
$db->exec('USE llama_rating_history_test');
$assert=static function(bool $ok,string $message):void {if(!$ok) throw new RuntimeException($message);};
$scalar=static fn(string $sql)=>$db->query($sql)->fetchColumn();
$row=static fn(string $sql)=>$db->query($sql)->fetch(PDO::FETCH_ASSOC);
$root=dirname(__DIR__,2);
$apply=static function(string $name) use($db,$root):void {
    $sql=file_get_contents($root.'/tools/migrations/'.$name);
    $parts=explode('DELIMITER $$',$sql,2);
    foreach(preg_split('/;\s*(?:\r?\n|$)/',$parts[0]) as $statement) {
        if(trim($statement)!=='') $db->exec($statement);
    }
    if(isset($parts[1])) {
        $triggers=str_replace('DELIMITER ;','',$parts[1]);
        foreach(explode('$$',$triggers) as $statement) if(trim($statement)!=='') $db->exec($statement);
    }
};
$apply('20261030_m2_006_scout_report_history.sql');
$apply('20261101_v3_003_resources.sql');
$apply('20261108_resource_submissions.sql');
$apply('20261115_facility_parent_place.sql');
$apply('20261115_resource_facility_experience.sql');
$apply('20261118_resource_scout_report_ledger.sql');
$db->exec('CREATE TABLE places (id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
$db->exec('INSERT INTO places VALUES (42)');
$db->exec('CREATE TABLE site_settings (setting_key VARCHAR(191) PRIMARY KEY,setting_value VARCHAR(255)) ENGINE=InnoDB');
$unknown=llama_place_report_unknown_token();
$identity=['place_id'=>42,'contributor_id'=>7,'role_at_submission'=>'user','visit_date'=>'2026-11-01',
    'submitted_at'=>'2026-11-02 12:34:56','logical_report_key'=>'test:site','submission_bundle_key'=>'test:bundle',
    'client_submission_key'=>'test:site','source_channel'=>'web'];
$target=['scope'=>'site','source'=>'campsite_record','id'=>5,'label'=>'Site 5'];
$answers=['site_wifi_rating'=>'1','site_potable_water'=>false,'max_people'=>'1','daytime_noise'=>$unknown,'nighttime_privacy'=>'4'];
$photo='/uploads/places/42/rating-history-fixture.png';
$absolute=$root.$photo;
if(!is_dir(dirname($absolute))) mkdir(dirname($absolute),0755,true);
file_put_contents($absolute,'disposable photo evidence');
$db->beginTransaction();
$place=llama_scout_report_record_approved($db,$identity,$target,$answers,8,'Review notes',
    [['path'=>'/submitted/test.png','alt'=>'test']],[$photo],['site_identity_changes'=>['site_number'=>'1']]);
$db->commit();
unlink($absolute);

$db->exec("CREATE TABLE place_report_current_answers (place_id INT,target_scope VARCHAR(16),target_source VARCHAR(64),target_id INT,question_key VARCHAR(191),answer_state VARCHAR(16),value_json JSON,PRIMARY KEY(place_id,target_scope,target_source,target_id,question_key)) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_report_scoped_answers (place_id INT,scope_type VARCHAR(16),scope_source VARCHAR(64),scope_id INT,field_key VARCHAR(191),value_json JSON,PRIMARY KEY(place_id,scope_type,scope_source,scope_id,field_key)) ENGINE=InnoDB");
require_once $root.'/app/place-report/site-booking.php';

// Read real MariaDB history with the production ranking query, but roll back
// these extra fixture observations before testing the scale migration.
$db->beginTransaction();
try {
    $addObservation=static function(int $user,string $key,array $values,array $reportTarget,string $channel='web') use($db,$identity): void {
        $reportIdentity=array_replace($identity,['contributor_id'=>$user,'logical_report_key'=>'agg:'.$key,
            'submission_bundle_key'=>'agg:'.$key,'client_submission_key'=>'agg:'.$key,'source_channel'=>$channel]);
        llama_scout_report_record_approved($db,$reportIdentity,$reportTarget,$values,8,'Aggregation fixture',[],[]);
    };
    $addObservation(7,'old',['connectivity_att'=>5],$target);
    $addObservation(7,'latest',['connectivity_att'=>1,'connectivity_t_mobile'=>1],$target);
    $addObservation(9,'second',['connectivity_att'=>3,'connectivity_verizon'=>2],$target);
    $addObservation(10,'other-site',['connectivity_att'=>5],array_replace($target,['id'=>6]));
    $addObservation(11,'other-place',['connectivity_att'=>5],array_replace($target,['id'=>7]),'import');
    $addObservation(12,'non-web',['connectivity_att'=>5],$target,'import');
    $ratings=llama_report_community_ratings_for_verified_target($db,42,$target,1);
    $assert($ratings['connectivity_att']['value']==2 && $ratings['connectivity_att']['user_count']===2,'Exact Site, latest distinct web users.');
    $assert(abs($ratings['connectivity_overall']['value']-5/3)<0.000001
        && $ratings['connectivity_overall']['user_count']===2,'Three carriers equally weighted, unique people across carriers.');
    $assert(llama_report_community_ratings_for_verified_target($db,42,$target,2)===[],'Different schema scale cannot be mixed.');
    $catalog = llama_report_site_carrier_history($db,42,[5,6,7],1);
    $assert($catalog[5]['connectivity_overall']===$ratings['connectivity_overall']
        && $catalog[6]['connectivity_overall']['value']==5 && !isset($catalog[7]),
        'Catalog batch agrees with detail, isolates Sites and excludes non-web history.');
    $assert(llama_report_site_carrier_history($db,42,[5],2)===[]
        && array_keys(llama_report_site_carrier_history($db,42,[6],1))===[6],
        'Catalog history excludes incompatible scales and nonrequested Sites.');
    $db->exec("INSERT INTO place_report_scoped_answers VALUES
        (42,'site','campsite_record',8,'connectivity_att','4'),
        (42,'site','campsite_record',8,'connectivity_t_mobile','5'),
        (42,'site','campsite_record',8,'connectivity_verizon','3'),
        (42,'site','campsite_record',9,'connectivity_att','5'),
        (42,'site','campsite_record',99,'connectivity_att','5')");
    $db->exec("INSERT INTO place_report_current_answers VALUES
        (42,'site','campsite_record',8,'connectivity_t_mobile','answered','2'),
        (42,'site','campsite_record',9,'connectivity_att','unknown','null'),
        (42,'site','campsite_record',10,'connectivity_overall','answered','5')");
    $scores=llama_authorized_site_cell_ratings($db,42,[5,6,8,9,10],'developed-campground');
    $assert(array_keys($scores)===[5,6,8] && abs($scores[5]-5/3)<0.000001
        && $scores[6]===5.0 && $scores[8]===3.0,
        'Real catalog reads combine exact-target history, legacy and canonical answers; Unknown suppresses stale fallback.');

} finally { $db->rollBack(); }
$db->prepare("INSERT INTO resources (id,resource_type,name,latitude,longitude,status,parent_place_id,created_by,experience_json)
    VALUES (1,'restroom_facility','Facility',37.4,-107.5,'available',42,7,?)")->execute([llama_scout_report_json([
        'toilet'=>['men'=>['facility_cleanliness'=>'1','facility_toilet_paper'=>'unknown','facility_toilet_count'=>'1'],
            'women'=>['facility_cleanliness'=>'5']],
        'shower'=>['general'=>['service_access_notes'=>'unknown']],
    ])]);
$db->exec("INSERT INTO resource_services (resource_id,service_type,status) VALUES (1,'toilet','available'),(1,'shower','available')");
$db->exec("INSERT INTO resource_submissions (id,submitted_by,name,target_resource_id,form_data,status)
    VALUES (1,7,'Facility',1,'{}','pending')");
putenv('LLAMA_RESOURCE_HISTORY_WRITES_ENABLED=1');
$db->beginTransaction();
$resource=llama_resource_ledger_record_approved($db,1,1,8,'Resource notes');
$db->commit();
$placeBefore=$row('SELECT * FROM scout_reports WHERE id='.$place);
$resourceBefore=$row('SELECT * FROM resource_scout_reports WHERE id='.$resource);
$placePhoto=$row('SELECT * FROM scout_report_photos WHERE report_id='.$place);
$placeEvent=$row("SELECT * FROM scout_report_moderation_events WHERE report_id=$place AND event_type='approved'");
$resourceEvent=$row("SELECT * FROM resource_scout_report_events WHERE report_id=$resource AND event_type='approved'");
$ratingId=(int)$scalar("SELECT id FROM scout_report_answers WHERE report_id=$place AND question_key='site_wifi_rating'");
$originalCount=$scalar("SELECT value_json FROM scout_report_answers WHERE report_id=$place AND question_key='max_people'");
$assert(in_array(llama_rating_history_decode($originalCount),[1,'1',1.0],true),'Fixture starts with explicit count 1.');
$guardNames=llama_rating_history_guard_names();
$db->beginTransaction();
$blocked=false;
try {llama_rating_scale_migrate_immutable_history($db);} catch(LogicException $e) {$blocked=str_contains($e->getMessage(),'guard still installed');}
$db->rollBack();
$assert($blocked,'Live immutability guards must block migration.');
$definitions=[];
foreach($guardNames as $name) {
    $definition=$row("SHOW CREATE TRIGGER `$name`");
    $definitions[$name]=$definition['SQL Original Statement'];
    $db->exec("DROP TRIGGER `$name`");
}
try {
    $db->beginTransaction();
    $result=llama_rating_scale_migrate_immutable_history($db);
    $assert($result['place']['reports']===1 && $result['place']['answers_changed']===1 && $result['place']['answers_removed']===1,'Place ledger conversions.');
    $assert($result['resource']['reports']===1 && $result['resource']['answers_changed']===2 && $result['resource']['answers_removed']===1,'Resource ledger conversions including legacy text.');
    $after=$row('SELECT * FROM scout_reports WHERE id='.$place);
    $newResource=$row('SELECT * FROM resource_scout_reports WHERE id='.$resource);
    foreach([$after,$newResource] as $i=>$report) {
        $before=[$placeBefore,$resourceBefore][$i];
        $assert($report['schema_version']!==$before['schema_version'] && $report['content_sha256']!==$before['content_sha256'],'New schema and content hash.');
        unset($report['schema_version'],$report['content_sha256'],$before['schema_version'],$before['content_sha256']);
        $assert($report===$before,'Report identity and provenance unchanged.');
    }
    $assert((int)$scalar("SELECT id FROM scout_report_answers WHERE report_id=$place AND question_key='site_wifi_rating'")===$ratingId,'Answer identity preserved.');
    $assert(llama_rating_history_decode($scalar("SELECT value_json FROM scout_report_answers WHERE id=$ratingId"))===0,'Place rating becomes 0.');
    $assert((int)$scalar("SELECT COUNT(*) FROM scout_report_answers WHERE report_id=$place AND answer_state='unknown'")===0,'Place Unknown removed.');
    $assert(llama_rating_history_decode($scalar("SELECT value_json FROM scout_report_answers WHERE report_id=$place AND question_key='site_potable_water'"))===false,'Place No preserved.');
    $assert($scalar("SELECT value_json FROM scout_report_answers WHERE report_id=$place AND question_key='max_people'")===$originalCount,'Place count preserved.');
    $assert($row('SELECT * FROM scout_report_photos WHERE report_id='.$place)===$placePhoto,'Photo evidence untouched.');
    $assert($row("SELECT * FROM scout_report_moderation_events WHERE report_id=$place AND event_type='approved'")===$placeEvent
        && $row("SELECT * FROM resource_scout_report_events WHERE report_id=$resource AND event_type='approved'")===$resourceEvent,'Approval events unchanged.');
    $assert(llama_rating_history_decode($scalar("SELECT legacy_value_json FROM resource_scout_report_answers WHERE report_id=$resource AND group_key='men' AND question_key='facility_cleanliness'"))==='0','Resource legacy rating changes too.');
    $assert(llama_rating_history_decode($scalar("SELECT value_json FROM resource_scout_report_answers WHERE report_id=$resource AND question_key='service_access_notes'"))==='unknown'
        && $scalar("SELECT answer_state FROM resource_scout_report_answers WHERE report_id=$resource AND question_key='service_access_notes'")==='answered','Literal note is not an Unknown choice.');
    $assert((int)$scalar("SELECT COUNT(*) FROM resource_scout_report_answers WHERE report_id=$resource AND answer_state='unknown'")===0,'Resource Unknown removed.');
    $assert((int)$scalar('SELECT COUNT(*) FROM scout_report_schemas')===2 && (int)$scalar('SELECT COUNT(*) FROM resource_scout_report_schemas')===2,'Original schema retained; converted schema added.');
    $schema=llama_rating_history_decode($scalar("SELECT definition_json FROM scout_report_schemas WHERE schema_version='".$after['schema_version']."'"));
    $assert($schema['rating_scale_version']===2 && $schema['fields']['site_wifi_rating']['rating_min']===0,'Historical schema scale matches converted answers.');
    $repeat=llama_rating_scale_migrate_immutable_history($db);
    $assert(array_sum($repeat['place'])===0 && array_sum($repeat['resource'])===0,'Second run verifies hashes without converting again.');
    $assert((int)$scalar("SELECT COUNT(*) FROM scout_report_moderation_events WHERE event_type='rating_scale_migrated'")===1,'One conversion audit event.');
    $db->rollBack();
    $assert($row('SELECT * FROM scout_reports WHERE id='.$place)===$placeBefore && $row('SELECT * FROM resource_scout_reports WHERE id='.$resource)===$resourceBefore,'Rollback restores exact historical identities and hashes.');
    $db->beginTransaction();
    $db->exec("UPDATE scout_reports SET content_sha256=REPEAT('f',64) WHERE id=$place");
    $blocked=false;
    try {llama_rating_scale_migrate_immutable_history($db);} catch(RuntimeException $e) {$blocked=str_contains($e->getMessage(),'digest mismatch');}
    $db->rollBack();
    $assert($blocked,'Corrupt source digest fails closed.');
} finally {
    if($db->inTransaction()) $db->rollBack();
    foreach($definitions as $sql) $db->exec($sql);
}
foreach($guardNames as $name) {
    $assert($row("SHOW CREATE TRIGGER `$name`")['SQL Original Statement']===$definitions[$name],'Exact immutability guard restored.');
}
$blocked=false;
try {$db->exec("UPDATE scout_reports SET content_sha256=REPEAT('f',64) WHERE id=$place");} catch(PDOException) {$blocked=true;}
$assert($blocked,'Normal historical edits remain forbidden after migration.');
$assert((int)$scalar('SELECT COUNT(*) FROM site_settings')===0,'Historical worker never activates rating marker.');
echo "PASS: original and converted immutable report digests, schemas, preserved provenance, rollback, repeat safety, corruption refusal and restored guards.\n";

// Exercise both typed workers in a single disposable database transaction.
// Trigger manipulation below is exclusively a test fixture, not live instructions.
$db->exec('ALTER TABLE places ADD COLUMN place_report_answer_state JSON NULL');
// Independent production-derived physical column fixture, not generated
// from the migration inventory (which previously hid absent columns).
// Only rating candidates, relevant boolean mirrors and unrelated controls.
$tables=[
    'place_details'=>'levelness site_open_sky tree_cover site_shade site_access_difficulty road_overall_difficulty road_difficulty road_stress rocks washboards potholes mud_risk steep_grades drop_off_exposure wind_exposure sun_exposure environment_shade environment_open_sky road_exposure critter_activity approach_width_restricted approach_turnaround_available approach_overhead_obstacles approach_road_condition approach_deep_ruts approach_permit_required approach_fee_required approach_gate_present approach_year_round approach_seasonal_closure site_wifi_rating sand_depth water_crossing_depth downed_tree_severity wildlife bugs trailer_suitable',
    'place_connectivity'=>'overall t_mobile verizon att other_cell starlink satellite starlink_tested amazon_leo_tested',
    'place_sensory'=>'noise traffic crowds privacy light_pollution sensory_comfort social_interaction_likelihood felt_safe_rating',
    'place_sensory_details'=>'dust_from_traffic generator_noise aircraft_noise road_noise human_activity wildlife_noise wind_noise smoke_risk strong_odors visual_exposure predictability train_noise dog_barking',
    'place_experience'=>'sunrise_view sunset_view mountain_view forest_view night_sky stargazing quiet_evening overnight_comfort extended_stay_comfort sensory_retreat remote_work overall_scenery recommended_overnight_stop recommended_quiet_evening recommended_extended_stay recommended_sensory_retreat recommended_stargazing recommended_remote_work',
    'place_rules'=>'snow_risk mud_season_risk monsoon_risk tornado_risk hurricane_risk heat_season_risk',
];
foreach($tables as $table=>$columns) {
    $defs=['id INT NOT NULL AUTO_INCREMENT PRIMARY KEY','place_id INT NULL'];
    if($table==='place_sensory') $defs[]='period VARCHAR(16) NULL';
    foreach(explode(' ',$columns) as $column) $defs[]="`$column` TINYINT NULL";
    if($table==='place_connectivity') $defs[]='unrelated_count INT NULL';
    if($table==='place_details') $defs[]='max_rv_length_feet SMALLINT UNSIGNED NULL';
    $db->exec("CREATE TABLE `$table` (".implode(',',$defs).") ENGINE=InnoDB");
}
$inventory=llama_rating_scale_migration_inventory();
$allOps=llama_rating_migration_legacy_column_operations($inventory);
$actualOps=llama_rating_migration_legacy_column_operations($inventory,$db);
$missing=array_keys(array_diff_key($allOps,$actualOps));
sort($missing,SORT_STRING);
$assert($missing===['place_details.bug_nuisance:','place_details.wildlife_activity:'],
    'Only the two audited absent Site mirrors may be omitted.');
// A physical mirror, if present on another installation, is not skipped.
$db->exec('ALTER TABLE place_details ADD COLUMN wildlife_activity TINYINT NULL');
$assert(count(llama_rating_migration_legacy_column_operations($inventory,$db))===count($actualOps)+1,
    'Present optional mirror remains a conversion destination.');
$db->exec('ALTER TABLE place_details DROP COLUMN wildlife_activity');
$db->exec("CREATE TABLE place_season_answers (id INT PRIMARY KEY,question_key VARCHAR(191),answer_state VARCHAR(16),value_json JSON,target_scope VARCHAR(16)) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_drafts (id INT PRIMARY KEY,form_data JSON) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_submissions (id INT PRIMARY KEY,submission_data JSON,revision_history JSON) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_site_submissions (id INT PRIMARY KEY,submission_data JSON) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_area_submissions (id INT PRIMARY KEY,answers_json JSON) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_update_submissions (id INT PRIMARY KEY,proposed_changes JSON,original_values JSON,revision_history JSON) ENGINE=InnoDB");
$db->exec('INSERT INTO place_connectivity (id,place_id,overall,att,unrelated_count) VALUES (1,42,1,2,1)');
$db->exec('INSERT INTO place_details (id,place_id,wildlife,bugs,max_rv_length_feet,road_stress,trailer_suitable) VALUES (1,42,1,1,1,1,1)');
$db->exec("INSERT INTO place_report_scoped_answers VALUES (42,'site','campsite_record',5,'environment_wildlife_activity','1'),(42,'site','campsite_record',5,'environment_bug_nuisance','1')");
$db->exec("UPDATE places SET place_report_answer_state='[\"environment_wildlife_activity\",\"environment_bug_nuisance\",\"max_rv_length_feet\",\"amenity_none\"]' WHERE id=42");
$db->exec("INSERT INTO place_report_current_answers VALUES (42,'place','place',42,'max_rv_length_feet','unknown',NULL)");
$db->exec("INSERT INTO place_report_scoped_answers VALUES (42,'site','campsite_record',5,'road_stress','1'),(42,'site','campsite_record',5,'max_rv_length_feet','1'),(42,'site','campsite_record',5,'trailer_suitable','true')");
$draft=['max_rv_length_feet'=>'1','road_stress'=>'1','_report_unknown'=>['amenity_none'=>'1'],'_report_present'=>['amenity_none'=>'1']];
$db->prepare('INSERT INTO place_drafts VALUES (1,?)')->execute([llama_rating_migration_json($draft)]);
$nested=['details'=>['max_rv_length_feet'=>1,'road_stress'=>1,'trailer_suitable'=>true],'_answer_state'=>['amenity_none']];
$db->prepare('INSERT INTO place_submissions VALUES (1,?,?)')->execute([llama_rating_migration_json($nested),'[]']);
$assert(count(llama_rating_migration_retired_fields())===count(llama_place_report_retired_question_keys())
    && !isset(llama_place_report_fields()['max_rv_length_feet'],llama_place_report_fields()['max_vehicle_length_feet'])
    && isset(llama_place_report_fields()['max_trailer_length_feet']),'Retired inventory is complete; the explicit trailer limit is active.');

$load=static function(PDO $db,int $id):array {
    $q=$db->prepare('SELECT experience_json FROM resources WHERE id=?'); $q->execute([$id]);
    $v=$q->fetchColumn(); return $v===false?[]:['experience'=>json_decode($v,true,512,JSON_THROW_ON_ERROR)];
};
$hash=static fn(array $v):string=>hash('sha256',llama_rating_migration_json($v));
$reject=static function(callable $action,string $message) use($assert):void {
    $blocked=false; try {$action();} catch(Throwable $e) {$blocked=true;}
    $assert($blocked,$message);
};
// Unexpected missing physical rating destinations must still fail closed.
$db->exec('ALTER TABLE place_connectivity DROP COLUMN att');
$db->beginTransaction();
try {
    $reject(static fn()=>llama_rating_scale_migrate_mutable_and_submissions($db,$load,$hash),'Missing real rating column blocks conversion.');
} finally { $db->rollBack(); }
$db->exec('ALTER TABLE place_connectivity ADD COLUMN att TINYINT NULL');
$db->exec('UPDATE place_connectivity SET att=2 WHERE id=1');
foreach($guardNames as $name) $db->exec("DROP TRIGGER `$name`");
try {
    // Deliberate corruption proves the combined data transaction rolls back.
    $db->beginTransaction();
    $db->exec("UPDATE scout_reports SET content_sha256=REPEAT('f',64) WHERE id=$place");
    llama_rating_scale_migrate_mutable_and_submissions($db,$load,$hash);
    $reject(static fn()=>llama_rating_scale_migrate_immutable_history($db),'Corrupt source aborts whole transaction.');
    $db->rollBack();
    $assert((int)$scalar('SELECT overall FROM place_connectivity WHERE id=1')===1
        && (int)$scalar('SELECT COUNT(*) FROM site_settings')===0,'Failure rolls back mutable values without activation.');
    $db->beginTransaction();
    $mutable=llama_rating_scale_migrate_mutable_and_submissions($db,$load,$hash);
    $historical=llama_rating_scale_migrate_immutable_history($db);
    $assert($historical['place']['reports']===1 && $historical['resource']['reports']===1
        && (int)$scalar('SELECT overall FROM place_connectivity WHERE id=1')===0
        && (int)$scalar('SELECT unrelated_count FROM place_connectivity WHERE id=1')===1,
        'Both workers convert only typed answers.');
$assert((int)$scalar("SELECT COUNT(*) FROM place_report_scoped_answers WHERE value_json='0' AND field_key IN ('environment_wildlife_activity','environment_bug_nuisance')")===2
    && (int)$scalar('SELECT wildlife FROM place_details WHERE id=1')===1
    && (int)$scalar('SELECT bugs FROM place_details WHERE id=1')===1
    && $scalar('SELECT place_report_answer_state FROM places WHERE id=42')==='[]',
    'Scoped ratings convert, obsolete Unknown flags clear, legacy wildlife and bugs booleans stay unchanged.');
$assert($scalar('SELECT max_rv_length_feet FROM place_details WHERE id=1')===null
    && (int)$scalar('SELECT road_stress FROM place_details WHERE id=1')===0
    && (int)$scalar('SELECT trailer_suitable FROM place_details WHERE id=1')===1
    && (int)$scalar("SELECT COUNT(*) FROM place_report_current_answers WHERE question_key='max_rv_length_feet'")===0
    && $scalar("SELECT value_json FROM place_report_scoped_answers WHERE field_key='max_rv_length_feet'")==='1'
    && $scalar("SELECT value_json FROM place_report_scoped_answers WHERE field_key='road_stress'")==='0',
    'Retired Unknown clears only its masked column; retired rating migrates; count and Yes survive.');
$draftAfter=llama_rating_history_decode($scalar('SELECT form_data FROM place_drafts WHERE id=1'));
$nestedAfter=llama_rating_history_decode($scalar('SELECT submission_data FROM place_submissions WHERE id=1'));
$assert($draftAfter['road_stress']==='0' && $draftAfter['max_rv_length_feet']==='1'
    && !isset($draftAfter['_report_present']['amenity_none'],$draftAfter['_report_unknown'])
    && $nestedAfter['details']['road_stress']===0 && $nestedAfter['details']['max_rv_length_feet']===1
    && $nestedAfter['details']['trailer_suitable']===true && !isset($nestedAfter['_answer_state']),
    'Retired definitions also resolve drafts and nested submission data.');
$assert($scalar("SELECT answer_state FROM resource_scout_current_answers WHERE question_key='service_access_notes'")==='answered'
    && llama_rating_history_decode($scalar("SELECT value_json FROM resource_scout_current_answers WHERE question_key='service_access_notes'"))==='unknown',
    'Resource note retained in current ledger as literal text.');
    $assert(array_sum(llama_rating_scale_migrate_mutable_and_submissions($db,$load,$hash))===0,'Mutable conversion reaches fixed point.');
    $repeat=llama_rating_scale_migrate_immutable_history($db);
    $assert(array_sum($repeat['place'])===0 && array_sum($repeat['resource'])===0,'History reaches fixed point.');
    $db->exec("INSERT INTO site_settings VALUES ('place_report_rating_scale_version','2')");
    $db->commit();
    $db->beginTransaction();
    $reject(static fn()=>llama_rating_scale_migrate_mutable_and_submissions($db,$load,$hash),'Legacy worker refuses active new scale.');
    $reject(static fn()=>llama_rating_scale_migrate_immutable_history($db),'History worker refuses active new scale.');
    $db->rollBack();
} finally {
    if($db->inTransaction()) $db->rollBack();
    foreach($definitions as $sql) $db->exec($sql);
}
foreach($guardNames as $name) {
    $assert($row("SHOW CREATE TRIGGER `$name`")['SQL Original Statement']===$definitions[$name],'Disposable fixture restored guard.');
}
echo "PASS: production-derived fixture, retired answers, combined rollback, exact typed conversion and repeat safety.\n";
