<?php
declare(strict_types=1);
$dsn=(string)getenv('LLAMA_OSM_TEST_DSN');
if (!preg_match('/(?:^|;)dbname=llama_osm_import_test(?:;|$)/',$dsn)) throw new RuntimeException('Disposable test database required.');
require_once dirname(__DIR__,2).'/app/osm-resource-publication.php';
$db=new PDO($dsn,(string)getenv('LLAMA_OSM_TEST_USER'),(string)getenv('LLAMA_OSM_TEST_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
$assert=static function(bool $ok,string $message):void { if (!$ok) throw new RuntimeException('FAIL: '.$message); };
$root=dirname(__DIR__,2);
foreach (['20261101_v3_003_resources.sql','20261101_v3_004_resource_pages.sql','20261101_v3_005_resource_marker_service.sql','20261101_v3_006_resource_hours.sql','20261109_resource_county.sql','20261127_osm_nearest_services.sql','20261127_osm_resource_publication.sql','20261127_osm_resource_import.sql','20261213_osm_address_tags.sql'] as $migration) {
    $db->exec(file_get_contents($root.'/tools/migrations/'.$migration));
}
$db->exec('ALTER TABLE resources ADD COLUMN IF NOT EXISTS experience_json JSON NULL, ADD COLUMN IF NOT EXISTS access_policy VARCHAR(32) NOT NULL DEFAULT \'unknown\'');
$db->exec('CREATE TABLE IF NOT EXISTS places (id BIGINT PRIMARY KEY,latitude DECIMAL(10,7),longitude DECIMAL(11,7),KEY(latitude,longitude))');
$db->exec('DELETE FROM osm_nearest_services; DELETE FROM osm_resource_publications; DELETE FROM resource_services; DELETE FROM resources; DELETE FROM places');
$db->exec("INSERT INTO places VALUES (1,38,-108)");
$date=gmdate('Y-m-d');
$add=$db->prepare('INSERT INTO osm_nearest_services (region,osm_type,osm_id,service_type,name,latitude,longitude,snapshot_date) VALUES (?,?,?,?,?,?,?,?)');
foreach ([
    ['colorado','node',10,'potable_water','Water',37,-107],
    ['colorado','node',10,'dump_station','RV dump station',37,-107],
    ['colorado','node',11,'potable_water','Water',37.2,-107],
    ['colorado','node',12,'toilet','Camp toilet',38,-108],
    ['colorado','node',13,'public_trash','Public waste disposal',39,-109],
    ['colorado','node',19,'trash','Unspecified dumpster',39.1,-109],
    ['colorado','node',14,'fuel','Fuel',40,-110],
    ['colorado','node',15,'potable_water','Second fountain',37.0001,-107],
    ['colorado','node',16,'toilet','Restroom',37.00005,-107],
    ['colorado','node',17,'potable_water','Drinking water',37.0002,-107],
    ['colorado','node',17,'toilet','Public toilet',37.0002,-107],
    ['colorado','node',18,'potable_water','Coincident duplicate',37,-107],
    ['utah','node',10,'potable_water','Water',37,-107],
] as $row) $add->execute([...$row,$date]);
$add->execute(['colorado','node',987654335,'town','Durango',37.01,-107,$date]);
$db->prepare("UPDATE osm_nearest_services SET address_tags=? WHERE region='colorado' AND osm_id=12")->execute([json_encode(['addr:housenumber'=>'42','addr:street'=>'Main St','addr:city'=>'Durango','addr:county'=>'La Plata County','addr:postcode'=>'81301','addr:state'=>'CO','addr:country'=>'US','contact:phone'=>'555-0100','website'=>'https://example.com','opening_hours'=>'24/7'])]);
$rows=llama_osm_publication_candidates($db,'colorado','');
$assert(count($rows)===5,'Standalone drinking water remains reference-only, other services grouped');
$assert(array_keys(llama_osm_publication_categories())===['dump_station','toilet','laundry','shower','propane','water_fill','bottle_refill','potable_water','public_trash'],'Approved primary service priority');
$assert((int)$rows[0]['osm_id']===10 && $rows[0]['services']===['dump_station','potable_water'] && $rows[0]['name']==='RV dump station','Dump station with water takes priority in candidate order and naming');
$result=llama_osm_publication_publish($db,'colorado','',array_map(static fn($r)=>$r['osm_type'].'/'.$r['osm_id'],$rows),42);
$assert($result===['published'=>5,'review'=>0],'Eligible distinct fixtures and nearby Places allowed');
$assert(llama_osm_publication_counts($db)===['published'=>5,'review'=>0],'Reference-only water creates no publication decisions');
$assert((int)$db->query("SELECT COUNT(*) FROM osm_nearest_services WHERE region='colorado' AND service_type='potable_water'")->fetchColumn()===5,'Reference water retained');
$assert(llama_osm_publication_candidates($db,'colorado','potable_water')===[],'Explicit water filter cannot publish standalone drinking water');
$combined=$db->query("SELECT resource_type,marker_service_type,name FROM resources WHERE source_external_id='node/17'")->fetch();
$assert($combined===['resource_type'=>'restroom_facility','marker_service_type'=>'toilet','name'=>'Public toilet'],'Restroom with documented water uses restroom identity');
$full=$db->query("SELECT street_address,city,county,state_region,postal_code,country_code FROM resources WHERE source_external_id='node/12'")->fetch();
$assert($full===['street_address'=>'42 Main St','city'=>'Durango','county'=>'La Plata County','state_region'=>'Colorado','postal_code'=>'81301','country_code'=>'US'],'Publication saves every explicit location field');
$contact=$db->query("SELECT phone,website_url,hours_mode FROM resources WHERE source_external_id='node/12'")->fetch();
$assert($contact===['phone'=>'555-0100','website_url'=>'https://example.com','hours_mode'=>'24_hours'],'First publication fills source contact and hours');
$assert(llama_osm_publication_context_review(['services'=>['toilet'],'address_tags'=>['indoor'=>'yes']])!==null,'Indoor fixtures held for review');
$assert(llama_osm_publication_context_review(['services'=>['water_fill','potable_water'],'address_tags'=>['fountain'=>'bubbler']])!==null,'Bubbler not published as fill');
$assert(llama_osm_publication_context_review(['services'=>['bottle_refill','potable_water'],'address_tags'=>['fountain'=>'bottle_refill','indoor'=>'no']])===null,'Outdoor refill remains eligible');
$assert(llama_osm_publication_candidates($db,'utah','')===[],'Cross-state OSM identity cannot duplicate');
$assert(llama_osm_publication_candidates($db,'colorado','')===[],'Repeated publish cannot duplicate');
$resource=$db->query("SELECT * FROM resources WHERE source_external_id='node/10'")->fetch(PDO::FETCH_ASSOC);
$assert($resource['resource_type']==='dump_station' && $resource['marker_service_type']==='dump_station' && $resource['name']==='RV dump station','Dump station with water uses dump station identity');
$assert($resource['status']==='unknown' && $resource['hours_mode']==='unknown' && $resource['verified_at']===null && $resource['created_by']===null,'No invented verification or hours');
$assert($resource['city']==='Durango' && trim((string)$resource['postal_code'])==='','New imports use local city resolver without inventing ZIP');
$services=$db->prepare('SELECT service_type,status,fee_status FROM resource_services WHERE resource_id=? ORDER BY sort_order');
$services->execute([$resource['id']]);
$assert($services->fetchAll(PDO::FETCH_ASSOC)===[
    ['service_type'=>'dump_station','status'=>'unknown','fee_status'=>'unknown'],
    ['service_type'=>'potable_water','status'=>'unknown','fee_status'=>'unknown'],
],'Native services and unknown fees');
$assert((int)$db->query("SELECT COUNT(*) FROM resources WHERE resource_type='waste_disposal'")->fetchColumn()===1,'Waste disposal type');
$assert((int)$db->query('SELECT COUNT(DISTINCT slug) FROM resources')->fetchColumn()===5,'Published Resources have unique URLs');
$baseline=json_decode($db->query("SELECT source_snapshot FROM osm_resource_publications WHERE osm_id=10")->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
$db->exec("DELETE FROM osm_nearest_services WHERE osm_id=10");
$assert($baseline['name']==='RV dump station' && $baseline['services']===['dump_station','potable_water'],'Retained source baseline independent of refresh');
// Simulate a database that has already reached the former nationwide cap.
$ledger=$db->prepare("INSERT INTO osm_resource_publications (osm_type,osm_id,region,source_snapshot,disposition) VALUES ('node',?,'utah','{}','published')");
for ($i=1000;$i<1250;$i++) $ledger->execute([$i]);
$add->execute(['colorado','node',20,'shower','Example Shower',41,-105,$date]);
$add->execute(['colorado','node',21,'potable_water','Another Water',42,-105,$date]);
$showerRows=llama_osm_publication_candidates($db,'colorado','shower');
$assert(count($showerRows)===1 && $showerRows[0]['services']===['shower'],'Selected shower filter retained beyond old cap');
$assert(llama_osm_publication_publish($db,'colorado','shower',[],42,true)===['published'=>1,'review'=>0],'Scoped bulk publication continues beyond old cap');
$assert(llama_osm_publication_publish($db,'colorado','shower',[],42,true)===['published'=>0,'review'=>0],'Bulk resume is idempotent');
$assert(llama_osm_publication_candidates($db,'colorado','potable_water')===[],'Standalone water still reference-only after bulk shower publication');
$assert(llama_osm_publication_counts($db)['published']===256,'Global count may exceed former pilot cap');
// Reevaluate legacy proximity holds nationwide, preserving prior decisions and archives.
$old=$db->prepare("INSERT INTO osm_resource_publications (osm_type,osm_id,region,source_snapshot,disposition,reason) VALUES ('node',?,?, '{}','review',?)");
$old->execute([30,'colorado','Nearby Resource or Facility; review possible duplicate.']);
$old->execute([31,'utah','Nearby Place; review whether this belongs to a Facility.']);
$old->execute([32,'colorado','Nearby Resource or Facility; review possible duplicate.']);
$old->execute([33,'colorado','Nearby Place; review whether this belongs to a Facility.']);
$add->execute(['colorado','node',30,'toilet','Recovered restroom',37.0003,-107,$date]);
$add->execute(['utah','node',31,'potable_water','Recovered water',40,-111,$date]);
$add->execute(['colorado','node',32,'potable_water','Archived water duplicate',37.2,-107,$date]);
// Preserve an existing archived multi-service Resource; its identity is not recoverable.
$db->exec("UPDATE resources SET is_active=0 WHERE source_external_id='node/12'");
$add->execute(['colorado','node',32,'toilet','Archived restroom duplicate',38,-108,$date]);
// Correct the water row's coordinates so both rows describe the same source.
$db->exec("UPDATE osm_nearest_services SET latitude=38,longitude=-108 WHERE osm_id=32");
$assert(llama_osm_publication_publish($db,'held','',[],42,true)===['published'=>1,'review'=>1],'Recover eligible old holds but not standalone water or archived conflicts');
$assert(llama_osm_publication_publish($db,'held','',[],42,true)===['published'=>0,'review'=>0],'Recovery is resumable and never loops on new holds or absent source');
$assert((int)$db->query("SELECT is_active FROM resources WHERE source_external_id='node/12'")->fetchColumn()===0,'Archived record unchanged');
$assert($db->query("SELECT disposition FROM osm_resource_publications WHERE osm_id=33")->fetchColumn()==='review','Missing current source remains held');
$assert($db->query("SELECT disposition FROM osm_resource_publications WHERE osm_id=31")->fetchColumn()==='review','Standalone water old hold retained without publication');
// Verify every combination's classification against the approved priority order.
$priority=['dump_station','toilet','laundry','shower','propane','potable_water','public_trash'];
$id=2000;
foreach ($priority as $index=>$primary) {
    foreach (array_slice($priority,$index+1) as $secondary) {
        ++$id;
        $lat=35+($id-2000)*0.01;
        $add->execute(['arizona','node',$id,$secondary,$secondary.' '.$id,$lat,-112,$date]);
        $add->execute(['arizona','node',$id,$primary,$primary.' '.$id,$lat,-112,$date]);
    }
}
$rows=llama_osm_publication_candidates($db,'arizona','');
$assert(count($rows)===21,'All 21 two-service combinations included, including explicitly attached water');
$expectedOrder=[];
foreach ($priority as $index=>$primary) {
    foreach (array_slice($priority,$index+1) as $secondary) $expectedOrder[]=[$primary,$secondary];
}
$assert(array_column($rows,'services')===$expectedOrder,'Every pair ordered by the approved priority');
$assert(llama_osm_publication_publish($db,'arizona','',[],42,true)===['published'=>21,'review'=>0],'All distinct pairs published');
foreach ($rows as $row) {
    $primary=$row['services'][0];
    $stmt=$db->prepare("SELECT resource_type,marker_service_type,name,id FROM resources WHERE source_external_id=?");
    $stmt->execute(['node/'.$row['osm_id']]);
    $record=$stmt->fetch();
    $assert($record['resource_type']===llama_osm_publication_categories()[$primary] && $record['marker_service_type']===($primary==='public_trash'?'trash':$primary) && $record['name']===$primary.' '.$row['osm_id'],'Primary type, marker and name: '.$row['osm_id']);
    $services->execute([$record['id']]);
    $assert(array_column($services->fetchAll(PDO::FETCH_ASSOC),'service_type')===array_map(static fn($key)=>$key==='public_trash'?'trash':$key,$row['services']),'Both services retained: '.$row['osm_id']);
}
$add->execute(['arizona','node',3001,'water_fill','Fill tap',34,-112,$date]);
$add->execute(['arizona','node',3002,'bottle_refill','Bottle refill',34,-112,$date]);
$add->execute(['arizona','node',3002,'potable_water','Drinking water',34,-112,$date]);
$add->execute(['arizona','node',3003,'trash','Legacy dumpster',34.1,-112,$date]);
$assert(llama_osm_publication_publish($db,'arizona','',[],42,true)===['published'=>2,'review'=>0],'Distinct water fill and bottle refill publish, legacy trash excluded');
$assert((int)$db->query("SELECT COUNT(*) FROM resources WHERE marker_service_type IN ('water_fill','bottle_refill')")->fetchColumn()===2,'Distinct native water markers');
// Review actions: explicit override for distinct adjacent facilities, not
// exact source identities; archive is durable without touching a Resource.
$db->exec(file_get_contents($root.'/tools/migrations/20261213_osm_review_archive.sql'));
$assert(llama_osm_publication_review_ready($db),'Review archive migration detected');
$add->execute(['arizona','node',3101,'toilet','Men’s Restroom',33,-111,$date]);
$add->execute(['arizona','node',3102,'toilet','Women’s Restroom',33,-111,$date]);
$add->execute(['arizona','node',3103,'toilet','Unwanted restroom',33,-111,$date]);
$out=llama_osm_publication_publish($db,'arizona','toilet',[],42,true);
$assert($out===['published'=>1,'review'=>2],'Coincident separate toilets held for explicit decision: '.json_encode($out));
$added=llama_osm_publication_review_decide($db,'node/3102','publish',42);
$assert($added['disposition']==='published' && $added['resource_id']>0,'Explicit approval adds distinct women’s restroom despite proximity');
$assert((int)$db->query("SELECT COUNT(*) FROM resources WHERE source_external_id IN ('node/3101','node/3102') AND is_active=1")->fetchColumn()===2,'Both adjacent restrooms stay active');
$archived=llama_osm_publication_review_decide($db,'node/3103','archive',42);
$assert($archived===['resource_id'=>null,'disposition'=>'archived'],'Archive is durable source dismissal, not a new native Resource');
$assert($db->query("SELECT disposition FROM osm_resource_publications WHERE osm_id=3103")->fetchColumn()==='archived','Archive ledger persisted');
$assert((int)$db->query("SELECT COUNT(*) FROM resources WHERE source_external_id='node/3103'")->fetchColumn()===0,'Archive creates no public record');
$assert(llama_osm_publication_publish($db,'arizona','toilet',[],42,true)===['published'=>0,'review'=>0],'Reimport cannot republish archived source');
try {llama_osm_publication_review_decide($db,'node/3103','publish',42);throw new LogicException('Archived source was republished');}
catch (RuntimeException $e) {$assert(str_contains($e->getMessage(),'no longer held'),'Archived review action cannot be replayed');}
// A legacy native row can exist without its corresponding publication ledger.
$add->execute(['arizona','node',3104,'toilet','Existing identity',33,-111,$date]);
$db->exec("UPDATE resources SET source_external_id='node/3104' WHERE source_external_id='node/3101'");
$assert(llama_osm_publication_publish($db,'arizona','toilet',[],42,true)===['published'=>0,'review'=>1],'Exact existing native identity held');
try {llama_osm_publication_review_decide($db,'node/3104','publish',42);throw new LogicException('Duplicate identity published');}
catch (RuntimeException $e) {$assert(str_contains($e->getMessage(),'exact OSM identity'),'Explicit approval cannot duplicate exact identity');}
$db->exec("UPDATE resources SET source_external_id='node/3101' WHERE source_external_id='node/3104'");
$assert((int)$db->query("SELECT COUNT(*) FROM resources WHERE source_external_id IN ('node/3101','node/3102') AND is_active=1")->fetchColumn()===2,'No existing resource archived or overwritten by review decisions');
// Source facts survive the actual publication and subsequent exact-source enrichment.
$add->execute(['colorado','node',13148274376,'bottle_refill','Bubbler fixture',37.2620186,-107.8798121,$date]);
$add->execute(['colorado','node',13148274376,'potable_water','Bubbler fixture',37.2620186,-107.8798121,$date]);
$tags=['amenity'=>'drinking_water','fountain'=>'bubbler','bottle'=>'yes','fee'=>'no','access'=>'yes','indoor'=>'no','lit'=>'yes','operator'=>'City of Durango'];
$db->prepare("UPDATE osm_nearest_services SET address_tags=? WHERE osm_id=13148274376")->execute([json_encode($tags)]);
$add->execute(['colorado','way',1199490926,'toilet','Pit toilet fixture',40.35,-105.85,$date]);
$db->prepare("UPDATE osm_nearest_services SET address_tags=? WHERE osm_id=1199490926")->execute([json_encode(['amenity'=>'toilets','toilets:disposal'=>'pitlatrine','building'=>'yes'])]);
$assert(llama_osm_publication_publish($db,'colorado','',[],42,true)===['published'=>2,'review'=>0],'Publish source fact fixtures');
$bubbler=$db->query("SELECT id,experience_json,access_policy FROM resources WHERE source_external_id='node/13148274376'")->fetch();
$water=json_decode($bubbler['experience_json'],true);
$assert($water['bottle_refill']['general']['service_water_source_type']==='bubbler' && $water['bottle_refill']['general']['service_water_type']==='potable','Bubbler hardware and water classification saved');
$assert($bubbler['access_policy']==='public','Explicit public access saved');
$assert($db->query("SELECT fee_status FROM resource_services WHERE resource_id=".$bubbler['id']." AND service_type='bottle_refill'")->fetchColumn()==='free','Free refill saved');
$pit=$db->query("SELECT id,experience_json FROM resources WHERE source_external_id='way/1199490926'")->fetch();
$assert(json_decode($pit['experience_json'],true)['toilet']['general']['facility_toilet_type']==='vault','Pit toilet stored in unspecified Restroom group');
$assert(llama_osm_fact_answers(['amenity'=>'toilets','toilets:disposal'=>'flush','female'=>'yes'],['toilet'])===['toilet'=>['women'=>['facility_toilet_type'=>'flush']]],'Explicit women’s room maps to the correct group');
$assert(llama_osm_fact_answers(['amenity'=>'toilets','toilets:disposal'=>'flush','male'=>'yes','female'=>'yes'],['toilet'])===['toilet'=>['general'=>['facility_toilet_type'=>'flush']]],'Both genders without unisex tag do not imply room layout');
$assert(llama_osm_fact_answers(['amenity'=>'toilets','toilets:disposal'=>'flush','unisex'=>'yes'],['toilet'])===['toilet'=>['all_gender'=>['facility_toilet_type'=>'flush']]],'Explicit shared restroom retained');
$assert(llama_osm_fact_answers(['man_made'=>'water_tap'],['water_fill'])===['water_fill'=>['general'=>['service_water_source_type'=>'spigot']]],'Unknown potability is not guessed');
$db->beginTransaction();
llama_osm_facts_apply($db,(int)$pit['id'],['amenity'=>'toilets','toilets:disposal'=>'flush','fee'=>'no']);
$db->commit();
$assert(json_decode($db->query("SELECT experience_json FROM resources WHERE id=".$pit['id'])->fetchColumn(),true)['toilet']['general']['facility_toilet_type']==='vault','Existing answers protected');
echo "PASS: priority publication, native services, unknown facts, duplicate review, explicit add/archive, source identity and provenance.\n";

 // Institution groups archive only pending source decisions, never existing Resources.
$context=['llama:context:id'=>'way/987600','llama:context:kind'=>'campus','llama:context:name'=>'Example University'];
$assert(llama_osm_source_tags($context)===$context && llama_osm_source_tags($context,false)===[],'Derived property context preserved only when allowed');
$assert(llama_osm_publication_context_review(['services'=>['toilet'],'address_tags'=>$context])===LLAMA_OSM_PROPERTY_REVIEW_REASON,'Institution fixture held');
$assert(llama_osm_publication_context_review(['services'=>['toilet'],'address_tags'=>array_replace($context,['llama:context:kind'=>'campground'])])!==null,'Campground fixture requires a parent, not standalone publication');
foreach ([987601,987602] as $id) {
    $add->execute(['arizona','node',$id,'toilet','Campus fixture '.$id,32+($id-987600)*0.01,-111,$date]);
    $db->prepare('UPDATE osm_nearest_services SET address_tags=? WHERE osm_id=?')->execute([json_encode($context),$id]);
}
$assert(llama_osm_publication_publish($db,'arizona','toilet',[],42,true)===['published'=>0,'review'=>2],'Two property fixtures held');
$groups=llama_osm_property_review_groups($db,'arizona');
$assert(count($groups)===1 && $groups[0]['property_id']==='way/987600' && (int)$groups[0]['total']===2,'Group counts by property identity');
try {llama_osm_property_review_archive($db,'arizona','way/987600',1,42);throw new LogicException('Stale group accepted');}
catch (RuntimeException $e) {$assert(str_contains($e->getMessage(),'changed'),'Changed count rejected');}
$before=(int)$db->query('SELECT COUNT(*) FROM resources WHERE is_active=1')->fetchColumn();
$assert(llama_osm_property_review_archive($db,'arizona','way/987600',2,42)===2,'Explicit group archived');
$assert(llama_osm_property_review_groups($db,'arizona')===[],'Archived group leaves review');
$assert((int)$db->query('SELECT COUNT(*) FROM resources WHERE is_active=1')->fetchColumn()===$before,'Published Resources untouched');
$assert(llama_osm_publication_publish($db,'arizona','toilet',[],42,true)===['published'=>0,'review'=>0],'Archived group cannot republish');
echo "PASS: institutional group review and durable non-destructive archive.\n";

$restricted=['amenity'=>'drinking_water','access'=>'students;employees','fee'=>'no','fountain'=>'bubbler','bottle'=>'yes'];
$assert(llama_osm_access_restricted($restricted),'Miami Dade College combined access restriction recognized');
$assert(llama_osm_publication_context_review(['services'=>['bottle_refill','potable_water'],'address_tags'=>$restricted])!==null,'Free restricted bottle refill held');
$assert(llama_osm_publication_context_review(['services'=>['toilet'],'address_tags'=>$context+['access'=>'yes']])!==null,'Explicitly public fixture inside a campus remains held');
$assert(llama_osm_publication_context_review(['services'=>['toilet'],'address_tags'=>['llama:context:kind'=>'theme_park']])!==null,'Admission property held');
$add->execute(['florida','node',987701,'toilet','Loop A comfort station',28.4,-81.56,$date]);
$add->execute(['florida','way',987702,'toilet','Loop B comfort station',28.40005,-81.56,$date]);
$add->execute(['florida','node',987703,'toilet','Loop C comfort station',28.4001,-81.56,$date]);
$add->execute(['florida','node',987704,'bottle_refill','Restricted college refill',25.6752494,-80.3724533,$date]);
$db->prepare('UPDATE osm_nearest_services SET address_tags=? WHERE osm_id=?')->execute([json_encode($restricted),987704]);
$assert(llama_osm_publication_publish($db,'florida','',[],42,true)===['published'=>3,'review'=>1],'Distinct mixed OSM representations within 15m published, restricted refill held');
$approved=llama_osm_publication_review_decide($db,'node/987704','publish',42);
$assert($approved['disposition']==='published','Admin can deliberately add a held restricted source');
$q=$db->prepare('SELECT created_by,verified_at FROM resources WHERE id=?');
$q->execute([$approved['resource_id']]); $manual=$q->fetch();
$assert((int)$manual['created_by']===42 && $manual['verified_at']===null,'Review is recorded without invented verification');
$db->prepare('DELETE FROM resource_services WHERE resource_id=?')->execute([$approved['resource_id']]);
$db->prepare('DELETE FROM osm_resource_publications WHERE osm_id=987704')->execute();
$db->prepare('DELETE FROM resources WHERE id=?')->execute([$approved['resource_id']]);
$db->exec("DELETE FROM osm_nearest_services WHERE osm_id=987704");
echo "PASS: access tokens, public visitor exceptions and distinct adjacent facilities.\n";

$assert(llama_osm_access_archive_evidence($restricted),'Student and employee restriction is positive cleanup evidence');
$assert(!llama_osm_access_archive_evidence(['access'=>'customers']),'Unknown guest-only location is not automatically archived');
$assert(!llama_osm_access_archive_evidence(array_replace($restricted,['llama:context:kind'=>'campground'])),'Campground context protected during standalone cleanup');

require_once $root.'/app/osm-property-lookup.php';
$marker=static fn(int $id,string $phase):array=>['type'=>'lookup_marker','id'=>$id,'tags'=>['phase'=>$phase]];
$propertyResponse=['elements'=>[
    $marker(1,'start'),
    ['type'=>'relation','id'=>987711,'tags'=>['tourism'=>'theme_park','name'=>'Admission park','fee'=>'yes']],
    ['type'=>'way','id'=>987712,'tags'=>['tourism'=>'camp_site','name'=>'Campground']],
    $marker(1,'end'),
    $marker(2,'start'),
    ['type'=>'way','id'=>987713,'tags'=>['amenity'=>'college','name'=>'College']],
    $marker(2,'end'),
    $marker(3,'start'),$marker(3,'end'),
    $marker(4,'start'),
    ['type'=>'relation','id'=>987711,'tags'=>['tourism'=>'theme_park','name'=>'Admission park','fee'=>'yes']],
    $marker(4,'end'),
]];
$parsed=llama_osm_property_lookup_parse($propertyResponse,4);
$assert($parsed[0]['llama:context:kind']==='campground' && $parsed[0]['llama:context:id']==='way/987712','Nested campground overrides theme park');
$assert($parsed[1]['llama:context:kind']==='campus' && $parsed[2]===[],'Adjacent property results remain separate; no match is not public access');
$assert($parsed[3]['llama:context:fee']==='yes' && llama_osm_access_archive_evidence($parsed[3]),'Mapped admission fee retained as property-level access evidence');
$assert(llama_osm_access_archive_evidence($parsed[3]+['access'=>'yes']),'Fixture access yes does not prove entry through a paid gate');
try {llama_osm_property_lookup_parse(['elements'=>array_slice($propertyResponse['elements'],0,-1)],4);throw new LogicException('Incomplete response accepted');}
catch (RuntimeException $e) {$assert(str_contains($e->getMessage(),'early'),'Incomplete property results rejected');}
$assert(str_contains(llama_osm_property_lookup_query([['latitude'=>28.4,'longitude'=>-81.56]]),'is_in(28.4000000,-81.5600000)'),'Exact point containment query, not radius');
$db->exec(file_get_contents($root.'/tools/migrations/20261127_osm_browser_import.sql'));
$db->prepare("INSERT INTO osm_resource_import_jobs(region,batch_id,status,snapshot_date,import_mode) VALUES ('vermont',?,'complete',?,'browser') ON DUPLICATE KEY UPDATE batch_id=VALUES(batch_id),status='complete',snapshot_date=VALUES(snapshot_date),import_mode='browser'")->execute([str_repeat('f',32),$date]);
$add->execute(['vermont','node',987721,'toilet','Inside college',44,-72,$date]);
$add->execute(['vermont','node',987722,'toilet','Outside college',44.001,-72,$date]);
$add->execute(['vermont','node',987721,'shower','Inside college',44,-72,$date]);
$calls=0;
$fake=static function(array $points) use (&$calls,$assert,$parsed):array {
    $calls++;
    $assert(count($points)===2,'Distinct service rows at same coordinates checked once');
    return [$parsed[1],[]];
};
$batch=llama_osm_property_lookup_step($db,'vermont',false,$fake);
$assert($batch===['done'=>false,'checked'=>2,'matched'=>1],'Property checks saved in one bounded step');
$assert(llama_osm_property_lookup_step($db,'vermont',false,$fake)['done'] && $calls===1,'Resume does not repeat completed checks');
$tags=$db->query("SELECT address_tags FROM osm_nearest_services WHERE osm_id=987721")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tags as $json) $assert(json_decode($json,true)['llama:context:id']==='way/987713','Every service retains the same source context');
$assert(llama_osm_publication_publish($db,'vermont','',[],42,true)===['published'=>1,'review'=>1],'Saved property evidence affects publication without downloading state again');
$db->exec("DELETE FROM resource_services WHERE resource_id IN (SELECT id FROM resources WHERE source_external_id IN ('node/987721','node/987722')); DELETE FROM resources WHERE source_external_id IN ('node/987721','node/987722'); DELETE FROM osm_resource_publications WHERE region='vermont'; DELETE FROM osm_nearest_services WHERE region='vermont'; DELETE FROM osm_resource_import_jobs WHERE region='vermont'");
echo "PASS: bounded browser property lookup, nested campground exception, explicit access evidence, durable cache and publication.\n";

$singleQuery=llama_osm_property_lookup_query([['latitude'=>28.4,'longitude'=>-81.56]]);
$assert(!str_contains($singleQuery,'make lookup_marker'),'Fallback uses ordinary single-point Overpass query');
$single=llama_osm_property_lookup_parse(['elements'=>[['type'=>'way','id'=>987799,'tags'=>['tourism'=>'camp_site','name'=>'Campground']]]],1);
$assert($single[0]['llama:context:id']==='way/987799','Ordinary single-point response is recognized');
$assert(llama_osm_property_lookup_parse(['elements'=>[]],1)===[[]],'Complete empty single-point response is valid');
echo "PASS: single-point property fallback parsing.\n";

foreach ([
    ['operator'=>'Example Hotel'],
    ['llama:context:kind'=>'airport'],
    ['llama:context:kind'=>'theme_park','access'=>'yes'],
    ['operator'=>'Epcot'],
    ['llama:context:kind'=>'campus'],
    ['llama:context:kind'=>'campus','access'=>'yes'],
    ['llama:context:kind'=>'stadium','access'=>'yes'],
    ['llama:context:kind'=>'airport','location'=>'landside','access'=>'yes'],
    ['operator'=>'Example University','access'=>'yes'],
    ['leisure'=>'stadium','access'=>'yes'],
    ['operator'=>'SeaWorld','access'=>'yes'],
    ['name'=>'Disney Springs public restroom','access'=>'yes'],
] as $tags) {
    $assert(llama_osm_access_archive_evidence($tags),'Unconfirmed venue fixture qualifies for reversible cleanup');
    $assert(llama_osm_publication_context_review(['services'=>['toilet'],'address_tags'=>$tags])!==null,'Same policy withholds new venue fixtures');
}
foreach ([
    ['name'=>'Airport Road public restroom','access'=>'yes'],
    ['name'=>'University Road public restroom','access'=>'yes'],
    ['name'=>'Public park restroom','access'=>'yes'],
    ['llama:context:kind'=>'mall','access'=>'yes'],
    ['llama:context:kind'=>'campground','operator'=>'Walt Disney World'],
] as $tags) $assert(!llama_osm_access_archive_evidence($tags),'Public or campground exception remains available');
$assert(llama_osm_publication_context_review(['services'=>['toilet','fuel'],'address_tags'=>['llama:context:kind'=>'campus','access'=>'yes']])!==null,'Mixed services cannot bypass restricted venue policy');
$assert(llama_osm_property_lookup_kind(['tourism'=>'hotel'])==='hotel','Hotel property recognized');
$assert(llama_osm_property_lookup_kind(['aeroway'=>'aerodrome'])==='airport','Airport property recognized');
echo "PASS: hotel, airport, theme park and campus policy with public and campground exceptions.\n";

// Reproduce the Ouray cluster: each OSM object is a separate non-drinking
// water tap, not a usable filling station. Keep actual water points and refills.
$waterCases=[
    [9879001,'water_fill',['man_made'=>'water_tap','drinking_water'=>'no'],false],
    [9879002,'water_fill',['man_made'=>'water_tap'],false],
    [9879003,'water_fill',['man_made'=>'water_tap','drinking_water'=>'yes'],false],
    [9879004,'water_fill',['man_made'=>'water_tap','drinking_water'=>'yes','access'=>'yes'],true],
    [9879005,'water_fill',['amenity'=>'water_point','drinking_water'=>'no','fee'=>'yes'],true],
    [9879006,'bottle_refill',['amenity'=>'drinking_water','fountain'=>'bottle_refill','fee'=>'yes'],true],
    [9879007,'water_fill',['man_made'=>'water_tap','fountain'=>'bubbler'],false],
    [9879008,'water_fill',['man_made'=>'water_tap','drinking_water'=>'no','llama:context:kind'=>'campground'],false],
    [9879009,'toilet',['operator'=>'Universal Studios Florida','access'=>'yes'],false],
    [9879010,'toilet',['operator'=>'Example Zoo','access'=>'yes'],false],
    [9879011,'toilet',['name'=>'Zoo Road public restroom','access'=>'yes'],true],
    [9879012,'shower',['amenity'=>'shower','access'=>'yes','fee'=>'yes'],true],
    [9879013,'water_fill',['man_made'=>'water_tap','llama:context:kind'=>'campus'],false],
    [9879014,'water_fill',['man_made'=>'water_tap','access'=>'private'],false],
    [9879020,'toilet',['amenity'=>'toilets','access'=>'customers','operator'=>'Sonic'],false],
    [9879021,'toilet',['amenity'=>'toilets','toilets:access'=>'customers','llama:context:kind'=>'park'],false],
    [9879022,'toilet',['amenity'=>'toilets','access'=>'customers;private'],false],
    [9879023,'toilet',['amenity'=>'toilets','access'=>'customers','llama:context:kind'=>'airport'],false],
    [9879024,'toilet',['amenity'=>'toilets','access'=>'customers','access:conditional'=>'no @ (22:00-06:00)'],false],
    [9879025,'toilet',['amenity'=>'toilets','access'=>'customers','fee'=>'yes'],false],
];
foreach ($waterCases as $i=>[$id,$service,$tags,$eligible]) {
    $add->execute(['hawaii','node',$id,$service,'Import fixture '.$id,38.02+$i*0.0001,-107.67,$date]);
    $db->prepare('UPDATE osm_nearest_services SET address_tags=? WHERE osm_id=?')->execute([json_encode($tags),$id]);
    $assert((llama_osm_publication_context_review(['services'=>[$service],'address_tags'=>$tags])===null)===$eligible,'Traveller eligibility: '.$id);
}
$assert(llama_osm_publication_publish($db,'hawaii','',[],42,true)===['published'=>5,'review'=>15],'Water equipment and restricted venues held; real services published');
foreach ($waterCases as [$id,$service,$tags,$eligible]) {
    $q=$db->prepare('SELECT disposition FROM osm_resource_publications WHERE osm_id=?');
    $q->execute([$id]);
    $assert($q->fetchColumn()===($eligible?'published':'review'),'Publication disposition: '.$id);
    if (in_array($id,[9879002,9879003],true)) {
        $decision=llama_osm_publication_review_decide($db,'node/'.$id,'publish',42);
        $assert($decision['disposition']==='published','Reviewed mapped tap can become a Resource');
        $q=$db->prepare('SELECT status,verified_at,access_policy,experience_json FROM resources WHERE id=?');
        $q->execute([$decision['resource_id']]); $tap=$q->fetch();
        $assert($tap['status']==='unknown' && $tap['verified_at']===null && $tap['access_policy']==='unknown','Reviewed mapped tap retains unknown status and access');
        $answers=json_decode((string)$tap['experience_json'],true);
        if ($id===9879002) {
            $assert(!isset($answers['water_fill']['general']['service_water_type']),'Unconfirmed tap does not claim water quality');
            $q=$db->prepare('SELECT service_type FROM resource_services WHERE resource_id=?');
            $q->execute([$decision['resource_id']]);
            $assert($q->fetchAll(PDO::FETCH_COLUMN)===['water_fill'],'Unconfirmed tap is a water fill, not potable water');
        }
    } elseif (!$eligible) {
        $decision=llama_osm_publication_review_decide($db,'node/'.$id,'publish',42);
        $assert($decision['disposition']==='published','Explicit Admin approval overrides hold: '.$id);
        $q=$db->prepare('SELECT status,verified_at,created_by FROM resources WHERE id=?');
        $q->execute([$decision['resource_id']]); $resource=$q->fetch();
        $assert($resource['status']==='unknown' && $resource['verified_at']===null && (int)$resource['created_by']===42,'Review retains unverified status and records reviewer');
        $q=$db->prepare('SELECT source_snapshot FROM osm_resource_publications WHERE osm_id=?');
        $q->execute([$id]); $source=json_decode($q->fetchColumn(),true);
        foreach (llama_osm_source_tags($tags) as $key=>$value)
            $assert(($source['source_tags'][$key]??null)===$value,'Original source preserved: '.$id.' '.$key);
    }
}
// The CI workflow shares its disposable database with subsequent tests.
foreach ($waterCases as [$id]) {
    $q=$db->prepare("SELECT resource_id FROM osm_resource_publications WHERE region='hawaii' AND osm_type='node' AND osm_id=?");
    $q->execute([$id]);
    $resourceId=$q->fetchColumn();
    $db->prepare("DELETE FROM osm_resource_publications WHERE region='hawaii' AND osm_type='node' AND osm_id=?")->execute([$id]);
    if ($resourceId) {
        $db->prepare('DELETE FROM resource_services WHERE resource_id=?')->execute([$resourceId]);
        $db->prepare('DELETE FROM resources WHERE id=?')->execute([$resourceId]);
    }
    $db->prepare("DELETE FROM osm_nearest_services WHERE region='hawaii' AND osm_type='node' AND osm_id=?")->execute([$id]);
}
echo "PASS: Ouray maintenance taps, venue gates, paid services and explicit water fills.\n";

// Campground guests' fixtures can exist before the actual Place is imported.
// They remain one OSM identity and are not public standalone services.
$db->exec('ALTER TABLE resources ADD COLUMN IF NOT EXISTS parent_place_id BIGINT UNSIGNED NULL');
$campCases=[
    [9879015,'shower',['amenity'=>'shower','access'=>'customers','llama:context:kind'=>'campground']],
    [9879016,'laundry',['shop'=>'laundry','llama:context:kind'=>'campground']],
    [9879017,'toilet',['amenity'=>'toilets','access'=>'private','llama:context:kind'=>'campground']],
    [9879018,'water_fill',['man_made'=>'water_tap','llama:context:kind'=>'campground','llama:context:name'=>'Ditto Landing']],
    [9879019,'water_fill',['man_made'=>'water_tap','access'=>'private','llama:context:kind'=>'campground']],
];
foreach ($campCases as $i=>[$id,$type,$tags]) {
    $add->execute(['hawaii','node',$id,$type,'Camp fixture '.$id,38.04+$i*0.0001,-107.67,$date]);
    $db->prepare('UPDATE osm_nearest_services SET address_tags=? WHERE osm_id=?')->execute([json_encode($tags),$id]);
}
$old->execute([9879015,'hawaii','Restricted source access; not a public standalone Resource.']);
$assert(llama_osm_publication_publish($db,'hawaii','',[],42,true)===['published'=>1,'review'=>3],'New campground facility published without its parent; private and unconfirmed water fixtures stay held');
$review=llama_osm_publication_review_decide($db,'node/9879015','publish',42);
$assert($review['disposition']==='published','Existing held campground guest facility can be added');
$water=llama_osm_publication_review_decide($db,'node/9879018','publish',42);
$assert($water['disposition']==='published','Reviewed campground water tap can be added');
$q=$db->prepare('SELECT experience_json FROM resources WHERE id=?'); $q->execute([$water['resource_id']]);
$answers=json_decode((string)$q->fetchColumn(),true);
$assert(!isset($answers['water_fill']['general']['service_water_type']),'Campground tap remains unknown drinking-water status');
$q=$db->prepare('SELECT service_type FROM resource_services WHERE resource_id=?'); $q->execute([$water['resource_id']]);
$assert($q->fetchAll(PDO::FETCH_COLUMN)===['water_fill'],'Reviewed campground tap has just water fill service');
$privateTap=llama_osm_publication_review_decide($db,'node/9879019','publish',42);
$assert($privateTap['disposition']==='published','Admin can add a held private campground tap');

foreach ([9879015,9879016,9879018] as $osmId) {
    $q=$db->prepare('SELECT parent_place_id,access_policy,verified_at FROM resources WHERE source_external_id=?');
    $q->execute(['node/'.$osmId]); $r=$q->fetch();
    $assert($r && $r['parent_place_id']===null && $r['access_policy']==='registered_guests' && $r['verified_at']===null,'Pending campground fixture retains guest access and unverified status');
}
$privateToilet=llama_osm_publication_review_decide($db,'node/9879017','publish',42);
$assert($privateToilet['disposition']==='published','Admin can add a held private campground toilet');
foreach ([$privateTap['resource_id'],$privateToilet['resource_id']] as $rid) {
    $q=$db->prepare('SELECT parent_place_id,access_policy,created_by,verified_at FROM resources WHERE id=?');
    $q->execute([$rid]); $r=$q->fetch();
    $assert($r['parent_place_id']===null && $r['access_policy']==='restricted' && (int)$r['created_by']===42 && $r['verified_at']===null,'Manual campground override retains source restriction without requiring or creating a Place');
}
$assert(llama_osm_publication_candidates($db,'hawaii','')===[],'Pending campground fixture not duplicated on repeat');
foreach ($campCases as [$id]) {
    $q=$db->prepare("SELECT resource_id FROM osm_resource_publications WHERE region='hawaii' AND osm_type='node' AND osm_id=?");
    $q->execute([$id]); $rid=$q->fetchColumn();
    $db->prepare("DELETE FROM osm_resource_publications WHERE region='hawaii' AND osm_type='node' AND osm_id=?")->execute([$id]);
    if ($rid) {
        $db->prepare('DELETE FROM resource_services WHERE resource_id=?')->execute([$rid]);
        $db->prepare('DELETE FROM resources WHERE id=?')->execute([$rid]);
    }
    $db->prepare("DELETE FROM osm_nearest_services WHERE region='hawaii' AND osm_type='node' AND osm_id=?")->execute([$id]);
}
echo "PASS: one unlinked campground facility pin; guest-only access; manual approval retained.\n";
// Verified campground geometry permits real taps without inferring potability.
$db->exec("CREATE TEMPORARY TABLE places (id BIGINT PRIMARY KEY,latitude DECIMAL(10,7),longitude DECIMAL(11,7),status VARCHAR(32));");
$db->exec("INSERT INTO places VALUES (9879199,38.5,-107.5,'active')");
$db->exec("CREATE TEMPORARY TABLE place_map_features (place_id BIGINT,feature_type VARCHAR(32),geometry_type VARCHAR(32),is_active TINYINT,geometry POLYGON)");
$db->exec("INSERT INTO place_map_features VALUES (9879199,'place_boundary','polygon',1,ST_GeomFromText('POLYGON((-107.51 38.49,-107.49 38.49,-107.49 38.51,-107.51 38.51,-107.51 38.49))'))");
$matchedTags=['man_made'=>'water_tap','llama:context:kind'=>'campground','llama:context:id'=>'way/9879199'];
foreach ([9879201=>[],9879202=>['drinking_water'=>'no'],9879203=>['access'=>'private']] as $id=>$extra) {
    $add->execute(['hawaii','node',$id,'water_fill','Matched water '.$id,38.5+($id-9879201)*0.001,-107.5,$date]);
    $db->prepare('UPDATE osm_nearest_services SET address_tags=? WHERE osm_id=?')->execute([json_encode(array_replace($matchedTags,$extra)),$id]);
}
$old->execute([9879202,'hawaii','Non-drinking-water tap; no evidence of a traveller fill station.']);
$assert(llama_osm_publication_publish($db,'hawaii','',[],42,true)===['published'=>1,'review'=>1],'Unique campground tap publishes; private tap stays held');
$resolved=llama_osm_publication_review_decide($db,'node/9879202','campground_tap',42,'hawaii');
$assert($resolved['disposition']==='published','Confirmed non-potable held campground tap safely resolved');
$skipped=llama_osm_publication_review_decide($db,'node/9879203','campground_tap',42,'hawaii');
$assert($skipped['disposition']==='review','Restricted tap remains held');
foreach ([9879201,9879202] as $osmId) {
    $q=$db->prepare('SELECT id,parent_place_id,access_policy,verified_at,experience_json FROM resources WHERE source_external_id=?');
    $q->execute(['node/'.$osmId]);$r=$q->fetch();
    $assert($r && (int)$r['parent_place_id']===9879199 && $r['access_policy']==='registered_guests' && $r['verified_at']===null,'Matched tap attached with unverified guest access');
    $q=$db->prepare('SELECT service_type FROM resource_services WHERE resource_id=? ORDER BY id');
    $q->execute([$r['id']]);$assert($q->fetchAll(PDO::FETCH_COLUMN)===['water_fill'],'Matched tap does not advertise potable service');
}
$db->exec("DROP TEMPORARY TABLE place_map_features; DROP TEMPORARY TABLE places");
foreach ([9879201,9879202,9879203] as $id) {
    $q=$db->prepare("SELECT resource_id FROM osm_resource_publications WHERE region='hawaii' AND osm_type='node' AND osm_id=?");
    $q->execute([$id]);$rid=$q->fetchColumn();
    $db->prepare("DELETE FROM osm_resource_publications WHERE region='hawaii' AND osm_type='node' AND osm_id=?")->execute([$id]);
    if ($rid) {
        $db->prepare('DELETE FROM resource_services WHERE resource_id=?')->execute([$rid]);
        $db->prepare('DELETE FROM resources WHERE id=?')->execute([$rid]);
    }
    $db->prepare("DELETE FROM osm_nearest_services WHERE region='hawaii' AND osm_type='node' AND osm_id=?")->execute([$id]);
}
echo "PASS: verified campground water fills, tap recovery and restricted-access hold.\n";
// Restore the publication fixture's schema before the next CI suite.
$db->exec('ALTER TABLE resources DROP COLUMN parent_place_id');
