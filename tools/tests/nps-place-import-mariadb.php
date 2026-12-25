<?php
declare(strict_types=1);
// All provider responses in this disposable integration suite are fixtures.
define('LLAMA_OSM_PLACE_LOOKUP_OFFLINE',true);
require_once dirname(__DIR__,2).'/app/nps-place-import.php';
$dsn=(string)getenv('LLAMA_NPS_IMPORT_TEST_DSN');
if (!str_contains($dsn,'dbname=llama_nps_import_test')) throw new RuntimeException('Dedicated test database required.');
$db=new PDO($dsn,'root',(string)getenv('LLAMA_NPS_IMPORT_TEST_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
function verify(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
$db->exec("CREATE TABLE places (id INT AUTO_INCREMENT PRIMARY KEY,slug VARCHAR(255) UNIQUE,name VARCHAR(255),type VARCHAR(60),status VARCHAR(30),status_changed_at DATETIME,status_changed_by INT,source_type VARCHAR(30),created_by INT,description TEXT,public_latitude DOUBLE,public_longitude DOUBLE,latitude DOUBLE,longitude DOUBLE,city VARCHAR(100),state VARCHAR(20),published_at DATETIME) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_external_sources (place_id INT,source_provider VARCHAR(20),source_type VARCHAR(30),source_external_id VARCHAR(128),source_url VARCHAR(1024),synced_at DATETIME,UNIQUE(source_provider,source_external_id)) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_status_history (place_id INT,old_status VARCHAR(30),new_status VARCHAR(30),reason TEXT,changed_by INT) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_facility_facts (place_id INT PRIMARY KEY,official_address_1 VARCHAR(255),official_address_2 VARCHAR(255),official_city VARCHAR(100),official_state VARCHAR(20),official_postal_code VARCHAR(20),official_phone VARCHAR(100),official_email VARCHAR(255),reservation_url VARCHAR(1024),source_provider VARCHAR(100),source_external_id VARCHAR(128)) ENGINE=InnoDB");
$db->exec("CREATE TABLE nps_raw_records (resource_type VARCHAR(30),park_code VARCHAR(4),record_id VARCHAR(128),record_name VARCHAR(255),source_json LONGTEXT,source_hash VARCHAR(64),source_url VARCHAR(1024),PRIMARY KEY(resource_type,park_code,record_id)) ENGINE=InnoDB");
$db->exec("CREATE TABLE nps_ridb_review_events (id INT AUTO_INCREMENT PRIMARY KEY,nps_record_id VARCHAR(128),nps_park_code VARCHAR(4),decision VARCHAR(30),ridb_facility_id VARCHAR(30),nps_source_hash VARCHAR(64)) ENGINE=InnoDB");
// Minimal real MariaDB canonical schema, generated from the shared storage definitions.
$db->exec("ALTER TABLE places ADD place_report_answer_state TEXT NULL");
$tables=[];
foreach (llama_place_report_published_definitions() as $def) $tables[$def['table']][$def['column']]=true;
$tables['place_amenities']['toilets']=true; // compatibility mirror
$existing=array_column($db->query('SHOW COLUMNS FROM places')->fetchAll(PDO::FETCH_ASSOC),'Field');
foreach ($tables as $table=>$columns) {
    if ($table==='places') {
        foreach (array_keys($columns) as $column) if (!in_array($column,$existing,true))
            $db->exec("ALTER TABLE places ADD `$column` TEXT NULL");
        continue;
    }
    $defs=['id INT AUTO_INCREMENT PRIMARY KEY','place_id INT NULL'];
    if ($table==='place_sensory') $defs[]='period VARCHAR(20)';
    foreach (array_keys($columns) as $column) if (!in_array($column,['id','place_id','period'],true)) $defs[]="`$column` TEXT NULL";
    $db->exec("CREATE TABLE `$table` (".implode(',',$defs).") ENGINE=InnoDB");
}
if (!in_array('rate_cards_json',array_column($db->query('SHOW COLUMNS FROM place_rules')->fetchAll(PDO::FETCH_ASSOC),'Field'),true))
    $db->exec("ALTER TABLE place_rules ADD rate_cards_json LONGTEXT NULL");
$db->exec("CREATE TABLE place_seasons (id INT AUTO_INCREMENT PRIMARY KEY,place_id INT,name VARCHAR(100),start_mmdd VARCHAR(5),end_mmdd VARCHAR(5),is_default TINYINT,is_active TINYINT,sort_order INT,notes TEXT,source_url VARCHAR(2048),updated_by INT,created_by INT,is_recurring TINYINT,starts_on DATE,ends_on DATE)");
$db->exec("CREATE TABLE place_report_current_answers (place_id INT,target_scope VARCHAR(16),target_source VARCHAR(64),target_id INT,question_key VARCHAR(191),answer_state VARCHAR(16),value_json JSON,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(place_id,target_scope,target_source,target_id,question_key)) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_campsites (id INT PRIMARY KEY,place_id INT,is_active TINYINT,map_feature_id INT,site_code VARCHAR(64),site_name VARCHAR(100))");
$db->exec("CREATE TABLE place_map_features (id INT PRIMARY KEY,place_id INT,is_active TINYINT,feature_type VARCHAR(50),label VARCHAR(100),metadata_json TEXT,geometry_type VARCHAR(30),geometry GEOMETRY NULL)");
$db->exec("CREATE TABLE place_campsite_area_links (place_id INT,campsite_id INT,area_feature_id INT)");
$db->exec("CREATE TABLE place_map_camping_sites (feature_id INT,camping_area_feature_id INT,site_code VARCHAR(64))");
$db->exec("CREATE TABLE admin_audit_log (actor_user_id INT,target_user_id INT,action VARCHAR(100),summary TEXT,metadata JSON,ip_address VARCHAR(64))");
$db->exec("CREATE TABLE place_images (id INT AUTO_INCREMENT PRIMARY KEY,place_id INT,src VARCHAR(2048),alt_text VARCHAR(255),is_featured TINYINT,sort_order INT,uploaded_by INT) ENGINE=InnoDB");
$db->exec(file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261205_nps_photo_attribution.sql'));
foreach (['20261101_v3_003_resources.sql','20261101_v3_004_resource_pages.sql','20261101_v3_005_resource_marker_service.sql','20261101_v3_006_resource_hours.sql','20261115_facility_parent_place.sql','20261115_facility_names_per_place.sql','20261128_resource_unmapped_pins.sql','20261128_resource_access_policy.sql'] as $migration)
    $db->exec(file_get_contents(dirname(__DIR__,2).'/tools/migrations/'.$migration));
$db->exec("INSERT INTO resources (resource_type,name,slug,latitude,longitude,source_provider,source_external_id) VALUES ('dump_station','Nearby dump station','nearby-dump',35.8701,-114.6601,'OpenStreetMap','node/123')");
$db->exec("INSERT INTO resource_services (resource_id,service_type) VALUES (1,'dump_station')");
$raw=['id'=>'nps-willow-fixture','name'=>'Willow Beach fixture','description'=>'Example official campground','latitude'=>'35.87','longitude'=>'-114.66','reservationUrl'=>'https://example.org/reserve','addresses'=>[['type'=>'Physical','city'=>'Willow Beach','stateCode'=>'AZ','postalCode'=>'86445','line1'=>'Example road']],'campsites'=>['totalSites'=>'37']];
$raw['url']='https://www.nps.gov/fixture';
$raw['fees']=[
    ['title'=>'RV Sites','cost'=>'70.00','description'=>'$70 per night.'],
    ['title'=>'Tent Sites','cost'=>'35.00','description'=>'$35 per night.'],
    ['title'=>'RV Sites','cost'=>'420.00','description'=>'$420 per week.'],
];
$raw['amenities']=['toilets'=>['Flush Toilets - year round'],'potableWater'=>['Water Spigots - seasonal'],
    'showers'=>['Hot - year round'],'laundry'=>'No','dumpStation'=>'Yes - year round','campStore'=>'Yes - seasonal',
    'trashRecyclingCollection'=>'Yes - year round','staffOrVolunteerHostOnsite'=>'Yes - seasonal','internetConnectivity'=>'Yes - year round'];
$raw['operatingHours']=[['description'=>'The campground is open annually from May 1 through October 31. Closed the rest of the year.','standardHours'=>array_fill_keys(['monday','tuesday','wednesday','thursday','friday','saturday','sunday'],'All Day')]];
$raw['accessibility']=['rvMaxLength'=>'45','wheelchairAccess'=>'Yes'];
$raw['images']=[
    ['url'=>'https://www.nps.gov/common/uploads/fixture-a.jpg','credit'=>'NPS','caption'=>'Campground','altText'=>'Tents'],
    ['url'=>'https://www.nps.gov/common/uploads/fixture-b.jpg','credit'=>'NPS / Jane Doe','caption'=>'Road'],
    ['url'=>'https://www.nps.gov/common/uploads/private.jpg','credit'=>'Willow Beach concessionaire'],
    ['url'=>'https://www.nps.gov/common/uploads/unclear.jpg','credit'=>''],
    ['url'=>'https://www.nps.gov/common/uploads/copyright.jpg','credit'=>'NPS','caption'=>'© private photographer'],
    ['url'=>'https://external.example/photo.jpg','credit'=>'NPS'],
];
$insert=$db->prepare("INSERT INTO nps_raw_records VALUES ('campgrounds',?,?,?,?,?,?)");
$encode=static fn(array $r):string=>json_encode($r,JSON_THROW_ON_ERROR);
$json=$encode($raw); $insert->execute(['lake',$raw['id'],$raw['name'],$json,hash('sha256',$json),'https://www.nps.gov/fixture']);
$plan=llama_nps_import_plan($db,$db,'lake',$raw['id']);
verify(!$plan['blockers'] && !$plan['linked'],'Independent NPS candidate');
$blocked=false;
try { llama_nps_import_create($db,$db,'lake',$raw['id'],1,str_repeat('0',64),true); } catch(RuntimeException) { $blocked=true; }
verify($blocked,'Stale preview rejected');
$result=llama_nps_import_create($db,$db,'lake',$raw['id'],1,$plan['signature'],true);
verify($result['created'],'Place created');
$id=$result['place_id'];
verify($result['resources_added']===4 && $result['resources_held']===1,'Four linked Resources; nearby dump station held');
verify((int)$db->query("SELECT COUNT(*) FROM resources WHERE parent_place_id=".$id." AND latitude IS NULL AND longitude IS NULL")->fetchColumn()===4,'No invented GPS pins');
verify((int)$db->query("SELECT COUNT(*) FROM resources WHERE source_provider='National Park Service' AND access_policy='unknown' AND hours_mode='unknown' AND verified_at IS NULL")->fetchColumn()===4,'No invented access hours or verification');
verify((int)$db->query("SELECT COUNT(*) FROM resource_services s JOIN resources r ON r.id=s.resource_id WHERE r.parent_place_id=".$id." AND s.fee_status='unknown'")->fetchColumn()===4,'Unknown fees retained');
verify($db->query("SELECT status FROM resources WHERE parent_place_id=".$id." AND marker_service_type='potable_water'")->fetchColumn()==='seasonal','Seasonal water Resource');
verify($db->query("SELECT parent_place_id FROM resources WHERE id=1")->fetchColumn()===null,'Nearby OSM Resource not automatically attached');
$db->exec("UPDATE resources SET is_active=0 WHERE parent_place_id=".$id." AND marker_service_type='toilet'");

verify($result['rates_added']===3,'Explicit RV and tent duration rates imported');
$rates=llama_pricing_document($db,['id'=>$id]);
verify(count($rates['rows'])===3 && $rates['rows'][0]['match']['site_type']==='rv_site','Canonical category rate row');
verify($rates['rows'][1]['price']===35.0 && $rates['rows'][2]['unit']==='week','Different stay units stay distinct');
verify(llama_pricing_place_overview($rates)['label']==='From: $35 / night','Published overview without individual Site records');
verify($result['seasons_added']===1,'Explicit recurring operating season imported');
$seasons=llama_seasons_for_place($db,$id,true);
verify(count($seasons)===1 && $seasons[0]['start_mmdd']==='05-01' && $seasons[0]['end_mmdd']==='10-31','Inclusive published operating interval');
verify(llama_nps_rate_plan(['fees'=>[['title'=>'Camping fee','cost'=>'0','description'=>'']]])['rows']===[],'Unspecified zero not free');
verify(llama_nps_rate_plan(['fees'=>[['title'=>'Camping fee','cost'=>'20','description'=>'per night'],['title'=>'Camping fee','cost'=>'30','description'=>'per night']]])['held'],'Conflicting price withheld');
verify(llama_nps_rate_plan(['fees'=>[['title'=>'Camping fee','cost'=>'20','description'=>'per night'],['title'=>'Entrance fee','cost'=>'10','description'=>'per vehicle']]])['held'],'Incomplete price schedule withheld');
verify(llama_nps_season_candidate(['operatingHours'=>[['description'=>'Open May through October']]])===null,'Vague season does not imply dates');
verify(llama_nps_season_candidate(['operatingHours'=>[['description'=>$raw['operatingHours'][0]['description'],'exceptions'=>[['name'=>'Temporary closure']]]]])===null,'Exceptions not turned into recurring schedules');
verify($result['answers_added']>=7,'Structured facts published through canonical writer');
verify($db->query("SELECT state FROM places WHERE id=".$id)->fetchColumn()==='Arizona','NPS state code normalized on import');
verify($db->query("SELECT official_state FROM place_facility_facts WHERE place_id=".$id)->fetchColumn()==='AZ','Original official state code retained');
$db->exec("UPDATE places SET state='AZ' WHERE id=".$id);
$current=llama_place_report_current_place_answers($db,$id);
verify($current['state']['value']==='Arizona','Previously imported abbreviation does not break report reads');
verify(llama_place_report_values_equal('AZ','Arizona',llama_report_question('state')),'State comparisons normalize codes');
verify((string)$current['campsite_count']['value']==='0','Live Site count is zero when no Sites are attached');
verify((string)llama_place_report_current_place_answers($db,$id,false)['campsite_count']['value']==='37','Source-reported Site total retained');
verify($current['amenity_toilets']['value']==='flush','Official toilet type');
verify((string)$current['amenity_potable_water']['value']==='2','Seasonal potable water preserved');
verify($current['amenity_laundry']['recorded'] && (string)(int)$current['amenity_laundry']['value']==='0','Explicit No published');
verify(empty($current['amenity_wifi']['recorded']),'Internet Yes not assumed to be WiFi');
verify((int)$db->query('SELECT COUNT(*) FROM place_campsites')->fetchColumn()===0,'Aggregate count does not create individual Sites');
verify((int)$db->query("SELECT COUNT(*) FROM admin_audit_log WHERE action='nps.place_answers_applied'")->fetchColumn()===1,'Per-field source audit recorded');
$db->beginTransaction();
llama_report_current_store_save($db,$id,'place','place',$id,'amenity_laundry','1');
$db->commit();
$plan2=llama_nps_import_plan($db,$db,'lake',$raw['id']);
$enriched=llama_nps_import_linked_photos($db,$db,'lake',$raw['id'],1,$plan2['signature'],true);
verify($enriched['answers_added']===0,'Repeat enrichment does not rewrite recorded answers');
verify($enriched['resources_added']===0 && $enriched['resources_held']===1,'Repeat import and archived Resource do not duplicate');
verify((int)$db->query("SELECT COUNT(*) FROM resources WHERE parent_place_id=".$id." AND marker_service_type='toilet' AND is_active=0")->fetchColumn()===1,'Archived restroom preserved');
verify((int)$db->query("SELECT COUNT(*) FROM resources WHERE parent_place_id=".$id." AND marker_service_type='laundry'")->fetchColumn()===0,'Curated Yes cannot create a Resource when NPS says No');
verify($enriched['rates_added']===0 && $enriched['seasons_added']===0,'Repeat import preserves existing pricing and season');
verify(llama_pricing_document($db,['id'=>$id])===$rates,'Rate document preserved exactly');
verify((bool)llama_place_report_current_place_answers($db,$id)['amenity_laundry']['value'],'Curated canonical answer preserved');

verify($result['photos_added']===2,'Only credited eligible NPS images imported');
verify((int)$db->query('SELECT COUNT(*) FROM place_images')->fetchColumn()===2,'Two images stored');
verify($db->query('SELECT photo_credit FROM place_images WHERE is_featured=1')->fetchColumn()==='NPS','Initial hero credited');
verify($db->query('SELECT photo_caption FROM place_images WHERE is_featured=1')->fetchColumn()==='Campground','Caption preserved');
verify($db->query('SELECT photo_source_url FROM place_images WHERE is_featured=1')->fetchColumn()==='https://www.nps.gov/fixture','Source URL preserved');
$linkedPlan=llama_nps_import_plan($db,$db,'lake',$raw['id']);
verify(llama_nps_import_linked_photos($db,$db,'lake',$raw['id'],1,$linkedPlan['signature'])['photos_added']===0,'No duplicate photo URLs');
$raw['images'][]=['url'=>'https://www.nps.gov/common/uploads/fixture-c.jpg','credit'=>'NPS Photo / John Doe'];
$updated=$encode($raw);
$db->prepare('UPDATE nps_raw_records SET source_json=?,source_hash=? WHERE record_id=?')->execute([$updated,hash('sha256',$updated),$raw['id']]);
$linkedPlan=llama_nps_import_plan($db,$db,'lake',$raw['id']);
verify(llama_nps_import_linked_photos($db,$db,'lake',$raw['id'],1,$linkedPlan['signature'])['photos_added']===1,'Linked Place can append photo');
verify((int)$db->query('SELECT COUNT(*) FROM place_images WHERE is_featured=1')->fetchColumn()===1,'Existing hero preserved');
verify(!llama_nps_photo_eligible(['url'=>'https://www.nps.gov/a.jpg','credit'=>'NPS / Private Foundation']),'Ambiguous third party withheld');
verify(!llama_nps_photo_eligible(['url'=>'https://nps.gov.attacker.example/a.jpg','credit'=>'NPS']),'Host boundary enforced');

verify((int)$db->query("SELECT COUNT(*) FROM places")->fetchColumn()===1,'One canonical Place');
verify($db->query("SELECT source_external_id FROM place_external_sources")->fetchColumn()===$raw['id'],'Exact NPS link');
verify($db->query("SELECT official_city FROM place_facility_facts")->fetchColumn()==='Willow Beach','Mapped physical address');
verify($db->query("SELECT new_status FROM place_status_history")->fetchColumn()==='active','Publication history');
$db->exec("UPDATE places SET name='Curated',status='archived' WHERE id=".$id);
$again=llama_nps_import_create($db,$db,'lake',$raw['id'],1,$plan['signature'],true);
verify(!$again['created'] && $again['place_id']===$id,'Repeat import retains identity');
verify($db->query("SELECT CONCAT(name,':',status) FROM places")->fetchColumn()==='Curated:archived','No overwrite or reactivation');
$insert->execute(['yose',$raw['id'],$raw['name'],$json,hash('sha256',$json),'https://www.nps.gov/fixture']);
verify(llama_nps_import_plan($db,$db,'yose',$raw['id'])['linked']['id']===$id || (int)llama_nps_import_plan($db,$db,'yose',$raw['id'])['linked']['id']===$id,'Same record across park contexts');
$other=$raw; $other['id']='other'; $other['name']='Different campground';
$other['reservationUrl']='https://www.recreation.gov/camping/campgrounds/12345';
$j=$encode($other);$insert->execute(['lake','other',$other['name'],$j,hash('sha256',$j),'https://www.nps.gov/fixture']);
$plan=llama_nps_import_plan($db,$db,'lake','other');
verify(count($plan['candidates'])===1 && (int)$plan['candidates'][0]['id']===$id,'Nearby archived Place shown');
verify((bool)$plan['blockers'],'Direct RIDB reservation reference blocks standalone creation');
$other['id']='reviewed';$other['reservationUrl']='https://example.org';
$j=$encode($other);$insert->execute(['lake','reviewed',$other['name'],$j,hash('sha256',$j),'https://www.nps.gov/fixture']);
$db->exec("INSERT INTO nps_ridb_review_events (nps_record_id,nps_park_code,decision,ridb_facility_id,nps_source_hash) VALUES ('reviewed','yose','confirmed_match','12345','old-hash')");
verify((bool)llama_nps_import_plan($db,$db,'lake','reviewed')['blockers'],'Reviewed match in another park context blocks import');
verify((int)$db->query("SELECT COUNT(*) FROM places")->fetchColumn()===1,'No duplicate created');
require_once dirname(__DIR__,2).'/app/nps-place-bulk.php';
$make=static function(string $id,string $name,float $lat,float $lon) use($insert,$encode):array {
    $record=['id'=>$id,'name'=>$name,'latitude'=>(string)$lat,'longitude'=>(string)$lon,'description'=>'Official campground'];
    $json=$encode($record);$hash=hash('sha256',$json);
    $insert->execute(['lake',$id,$name,$json,$hash,'https://www.nps.gov/fixture']);
    return ['lake',$id,$hash,$name];
};
$new=$make('batch-new','Remote NPS campground',43,-111);
$near=$make('batch-near','Potential duplicate',35.8701,-114.6601);
$attach=$make('attach-existing','Manual campground',40,-105);
$db->exec("INSERT INTO places (slug,name,type,status,description,latitude,longitude) VALUES ('manual','Manual campground','developed-campground','active','Curated description',40,-105)");
$manual=(int)$db->lastInsertId();
$job=llama_nps_bulk_new([$encode($new),$encode($near),$encode($attach),$encode($new)],1);
verify(count($job['items'])===3,'Selection bounded and source contexts deduplicated');
$token=$job['token'];
$beforeBudget=$db->query('SELECT @@SESSION.max_statement_time')->fetchColumn();
llama_nps_bulk_step($db,$db,$job,1,$token,0);
verify($job['next']===1 && $job['items'][0]['status']==='created' && $job['items'][1]['status']==='pending','One campground per step');
verify($db->query('SELECT @@SESSION.max_statement_time')->fetchColumn()===$beforeBudget,'Statement budget restored');
$blocked=false;try { llama_nps_bulk_step($db,$db,$job,1,$token,0); } catch(InvalidArgumentException) { $blocked=true; }
verify($blocked,'Stale cursor cannot run again');
$job['last_step']=0;llama_nps_bulk_step($db,$db,$job,1,$token,1);
verify($job['items'][1]['status']==='review','Archived nearby Place held, not duplicated');
$job['last_step']=0;llama_nps_bulk_step($db,$db,$job,1,$token,2);
verify($job['items'][2]['status']==='review','Active existing Place held');
$plan=llama_nps_import_plan($db,$db,'lake','attach-existing');
$r=llama_nps_import_attach($db,$db,'lake','attach-existing',$manual,1,$plan['signature'],true);
verify($r['attached'] && $r['place_id']===$manual,'Explicit existing Place attachment');
verify($db->query("SELECT description FROM places WHERE id=".$manual)->fetchColumn()==='Curated description','Existing Place data retained');
verify((int)llama_nps_import_existing_link($db,'nps','attach-existing')['id']===$manual,'Canonical exact NPS link');
verify((int)$db->query("SELECT COUNT(*) FROM places")->fetchColumn()===3,'No duplicate Places created');
$stale=$make('stale-batch','Stale record',45,-112);$stale[2]=str_repeat('0',64);
$j=llama_nps_bulk_new([$encode($stale)],1);
llama_nps_bulk_step($db,$db,$j,1,$j['token'],0);
verify($j['items'][0]['status']==='review','Changed cached source held');
$blocked=false;try { llama_nps_bulk_new(array_fill(0,31,$encode($new)),1); } catch(InvalidArgumentException) { $blocked=true; }
verify($blocked,'Hard cap of 30 selected campgrounds');
require_once dirname(__DIR__,2).'/app/nps-place-combine.php';
$groupRaw=[
    ['id'=>'group-tent','name'=>'Example Campground','description'=>'Tent section description','latitude'=>'47','longitude'=>'-113','campsites'=>['totalSites'=>'9'],'fees'=>[['title'=>'Camping fee','cost'=>'35','description'=>'$35 per night.']],'amenities'=>['toilets'=>['Flush Toilets - year round'],'laundry'=>'No']],
    ['id'=>'group-rv','name'=>'Example RV Park','description'=>'RV section description','addresses'=>[['type'=>'Physical','city'=>'Example City','stateCode'=>'MT']],'latitude'=>'47.0001','longitude'=>'-113.0001','campsites'=>['totalSites'=>'28'],'fees'=>[['title'=>'Camping fee','cost'=>'70','description'=>'$70 per night.']],'amenities'=>['toilets'=>['Flush Toilets - year round'],'laundry'=>'Yes - year round']],
];
$selection=[];
foreach ($groupRaw as $r) {
    $j=$encode($r);$hash=hash('sha256',$j);
    $insert->execute(['lake',$r['id'],$r['name'],$j,$hash,'https://www.nps.gov/fixture']);
    $selection[]=$encode(['lake',$r['id'],$hash,$r['name']]);
}
$plan=llama_nps_combine_plan($db,$db,$selection,1);
verify(!$plan['blockers'],'Distinct sections eligible for comparison');
$merged=llama_nps_combine_reconcile($plan['plans'],['tent_site','rv_site']);
verify((int)$merged['answers']['campsite_count']['value']===37,'Nonoverlapping totals summed');
verify(!isset($merged['answers']['amenity_laundry']),'Conflicting shared fact withheld');
$dup=llama_nps_combine_reconcile($plan['plans'],['duplicate','duplicate']);
verify(!isset($dup['answers']['campsite_count']),'Conflicting overlapping counts not summed');
$r=llama_nps_combine_create($db,$db,$selection,1,$plan['signature'],'Example Campground & RV Park',0,['tent_site','rv_site'],true);
$combined=$r['place_id'];
$combinedDescription=$db->query("SELECT description FROM places WHERE id=".$combined)->fetchColumn();
verify(str_contains($combinedDescription,"Example Campground:\nTent section description") && str_contains($combinedDescription,"Example RV Park:\nRV section description"),'Both attributed section descriptions retained');
verify($db->query("SELECT city FROM places WHERE id=".$combined)->fetchColumn()==='Example City','Secondary source fills missing city');
verify((int)$db->query("SELECT COUNT(*) FROM place_campsites WHERE place_id=".$combined)->fetchColumn()===0,'Aggregate source totals do not fabricate Sites');
$db->exec("UPDATE places SET description=NULL,city=NULL WHERE id=".$combined);
$db->exec("UPDATE place_facility_facts SET official_city=NULL WHERE place_id=".$combined);
$repairPlan=llama_nps_combine_plan($db,$db,$selection,1);
$repair=llama_nps_combine_create($db,$db,$selection,1,$repairPlan['signature'],'',0,['tent_site','rv_site'],true,$combined);
verify(!$repair['created'] && $repair['place_id']===$combined && $repair['core_fields_added']>=3,'Repeat combine repairs blank existing Place in place');
verify($db->query("SELECT description FROM places WHERE id=".$combined)->fetchColumn()===$combinedDescription,'Repair restores source descriptions');
verify(llama_nps_place_source_count($db,$combined)===2,'Both official NPS records linked to one Place');
verify((int)llama_nps_import_existing_link($db,'nps','group-rv')['id']===$combined,'Secondary exact identity preserved');
verify((int)llama_place_report_current_place_answers($db,$combined,false)['campsite_count']['value']===37,'Combined total stored in canonical report');
$doc=llama_pricing_document($db,['id'=>$combined]);
verify(count($doc['rows'])===2 && $doc['rows'][0]['match']['site_type']==='tent_site' && $doc['rows'][1]['match']['site_type']==='rv_site','Section rates kept separate');
verify((int)$db->query("SELECT COUNT(*) FROM resources WHERE parent_place_id=".$combined)->fetchColumn()===1,'Shared restroom not duplicated');
$linked=llama_nps_import_plan($db,$db,'lake','group-rv');
$blocked=false;try { llama_nps_import_linked_photos($db,$db,'lake','group-rv',1,$linked['signature'],true); } catch(RuntimeException) { $blocked=true; }
verify($blocked,'Partial source cannot fill combined report');
verify((int)$db->query("SELECT COUNT(*) FROM places")->fetchColumn()===4,'One combined Place created');
// Existing Place with one imported section and a second independent section.
$existingRaw=$groupRaw;
$existingRaw[0]['id']='existing-tent';$existingRaw[0]['name']='Existing Campground';$existingRaw[0]['latitude']='46';$existingRaw[0]['longitude']='-115';
$existingRaw[1]['id']='existing-rv';$existingRaw[1]['name']='Existing RV Park';$existingRaw[1]['latitude']='46.0001';$existingRaw[1]['longitude']='-115.0001';
$selected=[];
foreach ($existingRaw as $row) {
    $j=$encode($row);$hash=hash('sha256',$j);$insert->execute(['lake',$row['id'],$row['name'],$j,$hash,'https://www.nps.gov/fixture']);
    $selected[]=$encode(['lake',$row['id'],$hash,$row['name']]);
}
$first=llama_nps_import_plan($db,$db,'lake','existing-tent');
$r=llama_nps_import_create($db,$db,'lake','existing-tent',1,$first['signature'],true);
$existingId=$r['place_id'];
$db->exec("UPDATE places SET name='Curated campground',description='Curated description' WHERE id=".$existingId);
$oldRates=llama_pricing_document($db,['id'=>$existingId]);
$plan=llama_nps_combine_plan($db,$db,$selected,1);
verify(!$plan['blockers'] && isset($plan['targets'][$existingId]),'Existing source owner recognized as destination');
verify((int)$plan['targets'][$existingId]['site_total']===9,'Current count exposed in preview');
$r=llama_nps_combine_create($db,$db,$selected,1,$plan['signature'],'',0,['tent_site','rv_site'],true,$existingId);
verify(!$r['created'] && $r['place_id']===$existingId && !$r['count_updated'],'Existing Place retained');
verify((int)llama_place_report_current_place_answers($db,$existingId,false)['campsite_count']['value']===9,'Existing Site total protected by default');
verify(llama_pricing_document($db,['id'=>$existingId])===$oldRates,'Existing rates protected');
verify($db->query("SELECT description FROM places WHERE id=".$existingId)->fetchColumn()==='Curated description','Curated details preserved');
verify(llama_nps_place_source_count($db,$existingId)===2,'Second exact source attached');
$plan=llama_nps_combine_plan($db,$db,$selected,1);
$r=llama_nps_combine_create($db,$db,$selected,1,$plan['signature'],'',0,['tent_site','rv_site'],true,$existingId,true);
verify($r['count_updated'] && (int)llama_place_report_current_place_answers($db,$existingId,false)['campsite_count']['value']===37,'Explicit combined count update');
verify(llama_nps_place_source_count($db,$existingId)===2,'Repeat combine idempotent source links');
$third=$make('existing-third','Third record',46,-115);
$partial=llama_nps_combine_plan($db,$db,[$selected[0],$encode($third)],1);
verify((bool)$partial['blockers'],'Partial selection cannot expand combined Place');
$cross=llama_nps_combine_plan($db,$db,[$selected[0],$selection[0]],1);
verify((bool)$cross['blockers'],'Separate existing Places cannot be merged');
verify((int)$db->query("SELECT COUNT(*) FROM places")->fetchColumn()===5,'No extra Place created by attachment');
$emptySelection=[];
foreach ([['id'=>'empty-tent','name'=>'Empty Tent','latitude'=>'44','longitude'=>'-111'],['id'=>'empty-rv','name'=>'Empty RV','latitude'=>'44','longitude'=>'-111']] as $row) {
    $j=$encode($row);$hash=hash('sha256',$j);
    $insert->execute(['lake',$row['id'],$row['name'],$j,$hash,'https://www.nps.gov/fixture']);
    $emptySelection[]=$encode(['lake',$row['id'],$hash,$row['name']]);
}
$empty=llama_nps_combine_plan($db,$db,$emptySelection,1);
$blocked=false;
try { llama_nps_combine_create($db,$db,$emptySelection,1,$empty['signature'],'Empty combined',0,['tent_site','rv_site'],true); }
catch (RuntimeException $e) { $blocked=str_contains($e->getMessage(),'No usable details'); }
verify($blocked && (int)$db->query("SELECT COUNT(*) FROM places")->fetchColumn()===5,'Coordinates-only combined import rolls back');
verify(llama_nps_import_existing_link($db,'nps','empty-tent')===null,'Empty import leaves no source link');
echo "PASS: bounded NPS import, source combination, existing Place reconciliation and safe refresh\n";


// Camp Host imports share the canonical Resource writer and exact RIDB identity.
require_once dirname(__DIR__,2).'/app/ridb-camp-hosts.php';
$db->exec("ALTER TABLE place_campsites ADD source_provider VARCHAR(64), ADD source_external_id VARCHAR(128)");
$db->exec("CREATE TABLE ridb_campsites (ridb_campsite_id VARCHAR(64) PRIMARY KEY,ridb_facility_id VARCHAR(64),source_json LONGTEXT) ENGINE=InnoDB");
$db->exec("INSERT INTO place_external_sources (place_id,source_provider,source_type,source_external_id) VALUES (".$combined.",'ridb','facility','10101'),(".$existingId.",'ridb','facility','10102')");
$hostRows=[
    ['CampsiteID'=>'10001','FacilityID'=>'10101','CampsiteName'=>'HOST','CampsiteType'=>'MANAGEMENT','CampsiteLatitude'=>47.001,'CampsiteLongitude'=>-113.001],
    ['CampsiteID'=>'10002','FacilityID'=>'10101','CampsiteName'=>'01','CampsiteType'=>'STANDARD'],
    ['CampsiteID'=>'10003','FacilityID'=>'10101','CampsiteName'=>'Host 2','CampsiteType'=>'MANAGEMENT','CampsiteLatitude'=>47.002,'CampsiteLongitude'=>-113.002],
    ['CampsiteID'=>'10004','FacilityID'=>'10102','CampsiteName'=>'Campground Host','CampsiteType'=>'MANAGEMENT'],
    ['CampsiteID'=>'10005','FacilityID'=>'10101','CampsiteName'=>'Host 3','CampsiteType'=>'MANAGEMENT','CampsiteLatitude'=>47.003,'CampsiteLongitude'=>-113.003],
    ['CampsiteID'=>'10006','FacilityID'=>'10101','CampsiteName'=>'Scan and Pay','CampsiteType'=>'MANAGEMENT'],
    ['CampsiteID'=>'10007','FacilityID'=>'10101','CampsiteName'=>'HOST VIEW','CampsiteType'=>'STANDARD'],
];
$q=$db->prepare('INSERT INTO ridb_campsites VALUES (?,?,?)');
foreach ($hostRows as $row) $q->execute([$row['CampsiteID'],$row['FacilityID'],$encode($row)]);
$db->exec("INSERT INTO place_campsites (id,place_id,is_active,site_code,site_name,source_provider,source_external_id) VALUES (9901,".$combined.",1,'HOST 3','Curated Site','ridb','10005')");
verify(llama_ridb_site_management_record($hostRows[0]),'Host is excluded from guest Site creation');
verify(llama_ridb_site_record_kind($hostRows[5])==='payment' && llama_ridb_site_record_kind($hostRows[6])==='site','Payment and ordinary Site labels not misclassified');
verify(isset(llama_resource_types()['camp_host'],llama_resource_service_types()['camp_host']),'Camp Host is a canonical Resource type and service');
$result=llama_ridb_camp_hosts_import($db,$db,$combined,1,'10101');
verify($result===['added'=>2,'existing'=>0,'held'=>1],'Two explicit mapped Hosts imported, existing Site identity held');
$result=llama_ridb_camp_hosts_import($db,$db,$existingId,1,'10102');
verify($result['added']===1,'Explicit Host without coordinates imported unmapped');
verify((int)$db->query("SELECT COUNT(*) FROM resources WHERE resource_type='camp_host' AND latitude IS NULL AND longitude IS NULL")->fetchColumn()===1,'No invented Host coordinates');
verify((int)$db->query("SELECT COUNT(*) FROM resources WHERE resource_type='camp_host' AND ABS(latitude-47.001)<0.00001 AND ABS(longitude+113.001)<0.00001")->fetchColumn()===1,'Exact published Host point retained');
verify((int)$db->query("SELECT COUNT(*) FROM resources r JOIN resource_services s ON s.resource_id=r.id WHERE r.resource_type='camp_host' AND s.service_type='camp_host'")->fetchColumn()===3,'Canonical Host services saved');
verify((int)$db->query("SELECT COUNT(*) FROM resources r JOIN resource_services s ON s.resource_id=r.id WHERE r.resource_type='camp_host' AND s.service_type='firewood'")->fetchColumn()===0,'Firewood not inferred');
verify(llama_ridb_camp_hosts_import($db,$db,$combined,1,'10101')===['added'=>0,'existing'=>2,'held'=>1],'Repeated Host import does not duplicate Resources');
verify($db->query("SELECT site_name FROM place_campsites WHERE id=9901")->fetchColumn()==='Curated Site','Existing Site preserved for review');
echo "PASS: canonical RIDB Camp Host Resources, coordinates and idempotence\n";


require_once dirname(__DIR__,2).'/app/public-lands-import.php';
$db->exec(file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261206_public_lands_reference.sql'));
$usfsFixture=['attributes'=>['site_cn'=>'test-usfs-1','site_name'=>'USFS Fixture Campground','site_type'=>'CAMPGROUND',
    'recarea_name'=>'USFS Fixture Campground','recarea_description'=>'Official fixture description','states_spanned'=>'AZ',
    'usda_portal_url'=>'https://www.fs.usda.gov/example','fee_description'=>'$20 nightly'],
    'geometry'=>['x'=>-110.555,'y'=>34.555]];
verify(llama_public_lands_cache_usfs($db,[$usfsFixture])===1,'USFS exact source cached');
$usfsPlan=llama_public_lands_usfs_plan($db,$db,'test-usfs-1');
verify(!$usfsPlan['linked'] && !$usfsPlan['blockers'],'USFS fixture ready for review');
$usfsResult=llama_public_lands_usfs_publish($db,$db,'test-usfs-1',1,$usfsPlan['signature'],true);
$usfsPlace=$usfsResult['place_id'];
verify($usfsResult['created'] && $usfsPlace>0,'Reviewed USFS campground creates one Place');
verify($db->query("SELECT description FROM places WHERE id=".$usfsPlace)->fetchColumn()==='Official fixture description','Official campground description retained');
verify((int)llama_nps_import_existing_link($db,'usfs','test-usfs-1')['id']===$usfsPlace,'USFS source identity kept separately');
verify(!llama_public_lands_usfs_publish($db,$db,'test-usfs-1',1,$usfsPlan['signature'],true)['created'],'USFS repeated import idempotent');
$trailhead=$usfsFixture;$trailhead['attributes']['site_cn']='trailhead';$trailhead['attributes']['site_type']='TRAILHEAD';
verify(llama_public_lands_cache_usfs($db,[$trailhead])===0,'Trailhead never imported as campground');
$other=$usfsFixture;$other['attributes']['site_cn']='test-usfs-2';$other['attributes']['recarea_name']='Unrelated parent';
verify(llama_public_lands_cache_usfs($db,[$other])===1,'Second official source cached');
$otherPlan=llama_public_lands_usfs_plan($db,$db,'test-usfs-2');
verify($otherPlan['fields']['places']['description']===null,'Parent recreation area description is not mistaken for campground description');
$held=false;
try { llama_public_lands_usfs_publish($db,$db,'test-usfs-2',1,$otherPlan['signature'],true,$usfsPlace); }
catch (RuntimeException $e) { $held=true; }
verify($held,'A different USFS identity needs manual review before attaching');
echo "PASS: bounded USFS campground cache, publication and source identity\n";


require_once dirname(__DIR__,2).'/app/public-lands-blm.php';
$blmFixture=['attributes'=>['GlobalID'=>'{11111111-2222-3333-4444-555555555555}','FET_TYPE'=>1,
    'FET_SUBTYPE'=>'Campground','FET_NAME'=>'BLM Fixture Campground','ADMIN_ST'=>'AZ',
    'DESCRIPTION'=>'Official BLM fixture','WEB_LINK'=>'https://www.blm.gov/visit/example'],
    'geometry'=>['rings'=>[[[-112.1,32.1],[-112.1,32.2],[-112.0,32.2],[-112.0,32.1],[-112.1,32.1]]]]];
$blmId='11111111-2222-3333-4444-555555555555';
verify(llama_public_lands_cache_blm($db,[$blmFixture])===1,'Official BLM polygon cached by stable GlobalID');
$blmPlan=llama_public_lands_blm_plan($db,$db,$blmId);
verify($blmPlan['geometry']['polygon']!==null && $blmPlan['placeType']==='developed-campground','Simple BLM campground polygon compatible');
verify($blmPlan['fields']['places']['state']===null,'Administrative state is not treated as a physical address');
$db->exec("ALTER TABLE place_map_features MODIFY id INT AUTO_INCREMENT, ADD source_type VARCHAR(30), ADD accuracy_m DOUBLE, ADD created_by INT, ADD updated_by INT, ADD verified_at DATETIME, ADD sort_order INT, ADD created_at DATETIME, ADD updated_at DATETIME");
$db->exec("CREATE TABLE IF NOT EXISTS place_map_area_details (feature_id INT PRIMARY KEY)");
$db->exec("CREATE TABLE IF NOT EXISTS place_map_feature_rates (feature_id INT)");
$blmResult=llama_public_lands_publish($db,$db,$blmId,1,$blmPlan['signature'],true,0,'blm',true);
verify($blmResult['created'] && $blmResult['boundary_id']>0,'One BLM Place and explicit boundary published');
verify((int)$db->query("SELECT COUNT(*) FROM place_map_features WHERE place_id=".(int)$blmResult['place_id']." AND feature_type='place_boundary' AND ST_SRID(geometry)=4326")->fetchColumn()===1,'Official boundary saved by canonical map writer');
verify(llama_nps_import_existing_link($db,'blm',$blmId)['name']==='BLM Fixture Campground','BLM source link preserved');
verify(!llama_public_lands_publish($db,$db,$blmId,1,$blmPlan['signature'],true,0,'blm',true)['created'],'Repeat BLM import creates no duplicate');
$general=$blmFixture;$general['attributes']['FET_TYPE']=4;$general['attributes']['FET_SUBTYPE']='SRMA';$general['attributes']['FET_NAME']='Generic Recreation Management Area';
verify(llama_public_lands_cache_blm($db,[$general])===0,'General BLM management area never becomes a camping Place');
$ltva=$blmFixture;$ltva['attributes']['GlobalID']='{22222222-2222-3333-4444-555555555555}';$ltva['attributes']['FET_NAME']='Example Long Term Visitor Area';$ltva['attributes']['FET_TYPE']=4;
$ltva['geometry']['rings'][]=[[-112.08,32.12],[-112.02,32.12],[-112.02,32.18],[-112.08,32.18],[-112.08,32.12]];
verify(llama_public_lands_cache_blm($db,[$ltva])===1,'Named LTVA accepted');
$ltvaPlan=llama_public_lands_blm_plan($db,$db,'22222222-2222-3333-4444-555555555555');
verify($ltvaPlan['placeType']==='dispersed-camping' && $ltvaPlan['geometry']['polygon']===null && $ltvaPlan['geometry']['rings']===2,'LTVA classified, hole retained without lossy boundary publication');
[$px,$py]=$ltvaPlan['geometry']['point'];
verify(!($px>-112.08 && $px<-112.02 && $py>32.12 && $py<32.18),'Derived reference point does not fall inside the excluded hole');
$held=false;
try {llama_public_lands_publish($db,$db,'22222222-2222-3333-4444-555555555555',1,$ltvaPlan['signature'],true,0,'blm',true);}
catch (RuntimeException $e) {$held=str_contains($e->getMessage(),'geometry review');}
verify($held && llama_nps_import_existing_link($db,'blm','22222222-2222-3333-4444-555555555555')===null,'Unsupported boundary request rolls back entire publication');
echo "PASS: BLM camping catalog, canonical boundary, complex geometry protection\n";

// Exact OSM geometry, source attribution, and protection of existing hand-drawn boundaries.
require_once dirname(__DIR__,2).'/app/osm-place-boundary.php';
$ring=[[-107.01,37.0],[-106.99,37.0],[-106.99,37.02],[-107.01,37.02],[-107.01,37.0]];
$geom=static fn($points)=>array_map(static fn($p)=>['lon'=>$p[0],'lat'=>$p[1]],$points);
$element=['type'=>'way','id'=>12345,'tags'=>['tourism'=>'camp_site','name'=>'OSM Fixture Campground'],'geometry'=>$geom($ring)];
$point=['name'=>'OSM Fixture Campground','latitude'=>37.01,'longitude'=>-107.0];

$boundaryTarget=$point+['type'=>'developed-campground','site_points'=>[
    ['latitude'=>37.01,'longitude'=>-107.0],['latitude'=>37.0106,'longitude'=>-107.0],
    ['latitude'=>37.0103,'longitude'=>-106.9993]]];
$agencyFeature=['type'=>'Feature','properties'=>['FET_NAME'=>'OSM Fixture Campground','FET_SUBTYPE'=>'Campground','OBJECTID'=>7],
    'geometry'=>['type'=>'Polygon','coordinates'=>[$ring]]];
$agency=llama_boundary_agency_lookup($boundaryTarget,static fn($url,$params)=>['type'=>'FeatureCollection',
    'features'=>str_contains($url,'gis.blm.gov')?[$agencyFeature]:[]]);
verify($agency['state']==='matched'&&$agency['boundary_source']['provider']==='BLM'&&$agency['geometry']['coordinates'][0]===$ring,'Exact federal camping polygon matched');
// MariaDB DECIMAL values arrive as strings, even in a strictly typed PHP file.
$decimalTarget=array_replace($boundaryTarget,['latitude'=>'37.0100000','longitude'=>'-107.0000000']);
verify(llama_osm_boundary_centers($decimalTarget)===llama_osm_boundary_centers($boundaryTarget),'Database decimal strings normalize to numeric search centers');
$decimalAgency=llama_boundary_agency_lookup($decimalTarget,static fn($url,$params)=>['type'=>'FeatureCollection',
    'features'=>str_contains($url,'gis.blm.gov')?[$agencyFeature]:[]]);
verify($decimalAgency===$agency,'Database decimal coordinates work through federal boundary fallback');
$decimalMiss=llama_boundary_agency_lookup(array_replace($decimalTarget,['site_points'=>[]]),
    static fn()=>['type'=>'FeatureCollection','features'=>[]]);
verify($decimalMiss['reason']==='no_agency_outline','Database decimal coordinates with no Site points produce a normal fallback miss');

$miss=['state'=>'manual_required','reason'=>'no_named_outline'];
$noAgency=llama_boundary_agency_lookup($boundaryTarget,static fn()=>['type'=>'FeatureCollection','features'=>[]]);
verify($noAgency['reason']==='no_agency_outline','All successful agency searches must miss');
$estimate=llama_boundary_choose_fallback($boundaryTarget,$miss,$noAgency,['elements'=>[]]);
verify($estimate['fallback_origin']==='site_estimate'&&$estimate['boundary_source']['site_count']===3,'Complete search miss creates an estimated boundary');
foreach ($boundaryTarget['site_points'] as $site) verify(llama_research_resource_strict_interior($estimate['geometry']['coordinates'][0],$site['latitude'],$site['longitude']),'Buffered estimate includes every Site');
$unavailable=llama_boundary_agency_lookup($boundaryTarget,static fn()=>null);
verify(llama_boundary_choose_fallback($boundaryTarget,$miss,$unavailable,['elements'=>[]])['state']==='unavailable','Agency failure never authorizes estimate');
verify(llama_boundary_choose_fallback($boundaryTarget,$miss,$noAgency,null)['state']!=='matched','OSM failure never authorizes estimate');
verify(llama_boundary_choose_fallback($boundaryTarget,$miss,$agency,['elements'=>[]])['fallback_origin']==='agency_gis','Published geometry wins over estimate');
verify(llama_boundary_estimate(array_replace($boundaryTarget,['site_points'=>array_fill(0,3,$boundaryTarget['site_points'][0])]))===null,'Duplicate pins cannot generate estimate');
$outliers=$boundaryTarget;$outliers['site_points'][]=['latitude'=>37.02,'longitude'=>-107];
verify(llama_boundary_estimate($outliers)===null,'Disconnected Site clusters cannot generate estimate');
verify(llama_place_map_feature_validate_metadata(['boundary_source'=>$estimate['boundary_source']],5)['boundary_source']['provider']==='Site GPS estimate','Estimate provenance retained');

$cpwFixtures=[];
foreach ($boundaryTarget['site_points'] as $i=>$site) $cpwFixtures[]=[
    'properties'=>['FAC_TYPE'=>1072,'FAC_NAME'=>'OSM Fixture Campground Site '.($i+1),'SOURCE'=>'GPS','PARK_ID'=>'test'],
    'geometry'=>['type'=>'Point','coordinates'=>[$site['longitude'],$site['latitude']]]];
$cpwTarget=array_replace($boundaryTarget,['site_points'=>[]]);
$cpw=llama_boundary_cpw_estimate($cpwTarget,static fn()=>['type'=>'FeatureCollection','features'=>$cpwFixtures]);
verify($cpw['boundary_source']['provider']==='CPW Site estimate','CPW explicitly named individual campsite points support an estimate');
$cpwFixtures[0]['properties']['FAC_NAME']='Different Campground Site 1';
verify(llama_boundary_cpw_estimate($cpwTarget,static fn()=>['type'=>'FeatureCollection','features'=>$cpwFixtures])===null,'CPW does not group different campground names');
$matched=llama_osm_boundary_match($point,['elements'=>[$element]]);
verify(llama_osm_boundary_endpoints($point)===['https://ovp.dresel.systems/api-na/interpreter','https://overpass.private.coffee/api/interpreter'],'US lookup uses commercial-permitted North America provider first');
verify(llama_osm_boundary_endpoints(['latitude'=>48.85,'longitude'=>2.35])===['https://overpass.private.coffee/api/interpreter'],'Outside US coverage avoids regional false empty results');
verify(llama_osm_boundary_endpoints(['latitude'=>0,'longitude'=>0,'site_points'=>[$point]])===llama_osm_boundary_endpoints($point),'Site locations route lookup even when Place coordinates are missing');
$providerCalls=[];$diagnostics=[];
$failover=llama_osm_boundary_lookup($point,static function($url,$query,$timeout) use (&$providerCalls,$element) {
    $providerCalls[]=[$url,$query];
    verify($timeout===12,'Each lookup has a bounded timeout');
    return count($providerCalls)===1?llama_osm_boundary_http_result(0,200,'{"remark":"runtime error: timeout","elements":[]}'):llama_osm_boundary_http_result(0,200,json_encode(['elements'=>[$element]]));
},$diagnostics);
verify($failover===json_decode(json_encode(['elements'=>[$element]],JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR) && count($providerCalls)===2,'Incomplete primary response falls back to another Overpass server');
verify(llama_osm_boundary_match($point,$failover)['geometry']['coordinates'][0]===$ring,'Decoded provider coordinates retain exact boundary geometry');
verify($providerCalls[0][0]==='https://ovp.dresel.systems/api-na/interpreter' && $providerCalls[1][0]==='https://overpass.private.coffee/api/interpreter','Only fixed approved Overpass endpoints used');
verify($providerCalls[0][1]===$providerCalls[1][1] && str_starts_with($providerCalls[0][1],'data='),'Both providers receive identical form-encoded POST query');
verify($diagnostics===['ovp.dresel.systems: Overpass query timed out'],'Incomplete primary response is diagnosed');
$emptyCalls=0;
$empty=llama_osm_boundary_lookup($point,static function() use (&$emptyCalls) {++$emptyCalls;return llama_osm_boundary_http_result(0,200,'{"elements":[]}');});
verify($empty===['elements'=>[]] && $emptyCalls===1,'Complete empty response does not trigger fallback');
$failedCalls=0;
$failed=llama_osm_boundary_lookup($point,static function() use (&$failedCalls) {++$failedCalls;return $failedCalls===1?llama_osm_boundary_http_result(6,0,false):llama_osm_boundary_http_result(0,403,'Forbidden');},$diagnostics);
verify($failed===null && $failedCalls===2,'Two failed requests stop without further retries');
verify($diagnostics===['ovp.dresel.systems: DNS lookup failed','overpass.private.coffee: HTTP 403'],'Actual failure categories preserved for both endpoints');
verify(llama_osm_boundary_http_result(60,0,false)['detail']==='TLS/certificate error (cURL 60)','TLS errors not disguised as missing outline');
verify(llama_osm_boundary_http_result(0,200,'<html>blocked</html>')['detail']==='invalid JSON (HTTP 200)','Unexpected HTML response diagnosed');
verify($matched['state']==='matched' && $matched['geometry']['coordinates'][0]===$ring,'Exact mapped boundary retained without loss');
$outside=array_replace($point,['latitude'=>37.04]);
verify(llama_osm_boundary_match($outside,['elements'=>[$element]])['state']==='matched','Unique local named boundary does not require Place pin containment');
$far=array_replace($point,['latitude'=>37.12,'longitude'=>-107.15,'site_points'=>[
    ['latitude'=>37.005,'longitude'=>-107.005],
    ['latitude'=>37.010,'longitude'=>-107.000],
    ['latitude'=>37.015,'longitude'=>-106.995],
]]);
$bearLake=$element;
$bearLake['tags']['name']='Bear Lake Campground';
$bearPlace=array_replace($far,['name'=>'Bear Lake Campground (Co)']);
$bearMatch=llama_osm_boundary_match($bearPlace,['elements'=>[$bearLake]]);
verify($bearMatch['state']==='matched' && $bearMatch['match_method']==='state_qualified_name' && $bearMatch['site_matches']===3 && $bearMatch['geometry']['coordinates'][0]===$ring,'RIDB 254080 style state suffix with offset pin and containing Sites retains exact outline');
$bearWrongState=$bearLake;$bearWrongState['tags']['name']='Bear Lake Campground (NM)';
verify(llama_osm_boundary_match($bearPlace,['elements'=>[$bearWrongState]])['reason']==='no_named_outline','Conflicting state suffixes are not matched');
verify(llama_osm_boundary_match(array_replace($bearPlace,['name'=>'Bear Lake Campground (North)']),['elements'=>[$bearLake]])['reason']==='no_named_outline','Arbitrary qualifiers are not removed');
verify(llama_osm_boundary_match(array_replace($bearPlace,['site_points'=>[]]),['elements'=>[$bearLake]])['reason']==='site_conflict','State-qualified match without Sites needs pin containment');
verify(llama_osm_boundary_match(array_replace($point,['name'=>'Bear Lake Campground (CO)']),['elements'=>[$bearLake]])['state']==='matched','Containing Place pin corroborates state-qualified match');
$bearSecond=$bearLake;$bearSecond['id']=54321;
verify(llama_osm_boundary_match($bearPlace,['elements'=>[$bearLake,$bearSecond]])['state']==='ambiguous','Multiple state-qualified outlines remain ambiguous');
$siteMatch=llama_osm_boundary_match($far,['elements'=>[$element]]);
verify($siteMatch['state']==='matched' && $siteMatch['site_matches']===3,'Campsite locations identify exact outline when agency pin is miles away');
$unnamed=$element;unset($unnamed['tags']['name']);
$unnamedMatch=llama_osm_boundary_unnamed_site_match($far,['elements'=>[$unnamed]]);
verify($unnamedMatch['state']==='matched'&&$unnamedMatch['geometry']['coordinates'][0]===$ring&&$unnamedMatch['match_method']==='unnamed_site_cluster','Unique unnamed OSM outline can be identified by all three saved Sites');
verify(llama_osm_boundary_unnamed_site_match($point,['elements'=>[$unnamed]])['state']==='manual_required','Unnamed outline cannot be imported by agency pin alone');
$duplicateSites=array_replace($far,['site_points'=>array_fill(0,3,$far['site_points'][0])]);
verify(llama_osm_boundary_unnamed_site_match($duplicateSites,['elements'=>[$unnamed]])['state']==='manual_required','Repeated Site pins are not independent evidence');
$closeSites=array_replace($far,['site_points'=>[['latitude'=>37.01,'longitude'=>-107],['latitude'=>37.010001,'longitude'=>-107],['latitude'=>37.010002,'longitude'=>-107]]]);
verify(llama_osm_boundary_unnamed_site_match($closeSites,['elements'=>[$unnamed]])['state']==='manual_required','Near-identical entrance pins cannot establish an unnamed match');
$competing=$unnamed;$competing['id']=12348;
verify(llama_osm_boundary_unnamed_site_match($far,['elements'=>[$unnamed,$competing]])['state']==='ambiguous','Competing unnamed outlines are not guessed');
$otherNamed=$element;$otherNamed['id']=12349;$otherNamed['tags']['name']='Different campground';
verify(llama_osm_boundary_unnamed_site_match($far,['elements'=>[$unnamed,$otherNamed]])['state']==='manual_required','Named competing campground blocks fallback');
$outsideSite=$far;$outsideSite['site_points'][]=['latitude'=>37.04,'longitude'=>-107];
verify(llama_osm_boundary_unnamed_site_match($outsideSite,['elements'=>[$unnamed]])['state']==='manual_required','Every saved Site must be inside an unnamed outline');
$query=llama_osm_boundary_query($far);
verify(str_contains($query,'around:3000,37.0100000,-107.0000000') && str_contains($query,'around:3000,37.1200000,-107.1500000'),'Actual Overpass search includes the site cluster independently of agency pin');
$short=$element;$short['tags']['name']='OSM Fixture';
verify(llama_osm_boundary_match($far,['elements'=>[$short]])['state']==='matched','Campground suffix is optional in mapped name');
$conflict=array_replace($far,['site_points'=>[['latitude'=>38.0,'longitude'=>-107.0],['latitude'=>38.1,'longitude'=>-107.1]]]);
verify(llama_osm_boundary_match($conflict,['elements'=>[$element]])['state']==='manual_required','Contradictory Site evidence prevents automatic match');
$nearbySameName=$element;$nearbySameName['id']=12347;$nearbySameName['geometry']=$geom(array_map(static fn($p)=>[$p[0]+0.04,$p[1]],$ring));
verify(llama_osm_boundary_match($far,['elements'=>[$nearbySameName,$element]])['identity']==='way/12345','Site coordinates disambiguate same-name campground polygons');
verify(llama_osm_boundary_match($outside,['elements'=>[$nearbySameName,$element]])['state']==='ambiguous','No Site evidence means no guessing between same-name outlines');
$wrong=$element;$wrong['tags']['name']='Another Campground';
verify(llama_osm_boundary_match($point,['elements'=>[$wrong]])['state']==='manual_required','Different name not guessed');
verify(llama_osm_boundary_match($point,['elements'=>[$wrong]])['reason']==='no_named_outline','Missing name match is explained');
verify(llama_osm_boundary_match($conflict,['elements'=>[$element]])['reason']==='site_conflict','Contradictory Site evidence is explained');
verify(llama_osm_boundary_match($point,['elements'=>[]])['reason']==='no_named_outline','Empty successful response is distinguished from unavailable provider');
$duplicate=$element;$duplicate['id']=12346;
verify(llama_osm_boundary_match($point,['elements'=>[$element,$duplicate]])['state']==='ambiguous','Multiple containing matches not guessed');
$open=$element;array_pop($open['geometry']);
verify(llama_osm_boundary_ring($open)===null,'Open way not artificially closed');
$cross=$element;$cross['geometry']=$geom([$ring[0],$ring[2],$ring[1],$ring[3],$ring[0]]);
verify(llama_osm_boundary_ring($cross)===null,'Self-intersection rejected');
$relation=['type'=>'relation','id'=>999,'tags'=>['tourism'=>'camp_site','name'=>$point['name'],'type'=>'multipolygon'],'members'=>[
    ['type'=>'way','role'=>'outer','geometry'=>$geom(array_slice($ring,0,3))],
    ['type'=>'way','role'=>'outer','geometry'=>$geom(array_reverse(array_slice($ring,2)))],
]];
verify(llama_osm_boundary_ring($relation)===$ring,'Outer member ways joined in correct direction without simplification');
$relation['members'][]=['type'=>'way','role'=>'inner','geometry'=>$geom($ring)];
verify(llama_osm_boundary_ring($relation)===null,'Inner ring cannot be dropped to fit existing editor');
$db->exec("INSERT INTO places (slug,name,type,status,latitude,longitude) VALUES ('osm-boundary-fixture','OSM Fixture Campground','developed-campground','active',37.01,-107)");
$boundaryPlace=(int)$db->lastInsertId();
$lookupCalls=0;
$lookup=static function($place) use (&$lookupCalls,$element) {++$lookupCalls;return ['elements'=>[$element]];};
$db->exec(file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261213_osm_boundary_source_baselines.sql'));
$skipped=llama_osm_boundary_after_import($db,$boundaryPlace,1,false,$lookup);
verify($skipped['state']==='existing_place' && $lookupCalls===0,'Existing Places are not looked up');
$saved=llama_osm_boundary_after_import($db,$boundaryPlace,1,true,$lookup);
verify($saved['state']==='imported' && $lookupCalls===1,'New Place imports polygon through canonical map writer');
$feature=$db->query('SELECT metadata_json,ST_AsGeoJSON(geometry,7) AS shape FROM place_map_features WHERE id='.(int)$saved['feature_id'])->fetch(PDO::FETCH_ASSOC);
verify(json_decode($feature['metadata_json'],true)['osm_source']['identity']==='way/12345','OSM source persisted');
verify(json_decode($feature['shape'],true)['coordinates'][0]==$ring,'Exact geographic coordinates actually saved');
$before=$db->query('SELECT ST_AsText(geometry) FROM place_map_features WHERE id='.(int)$saved['feature_id'])->fetchColumn();
$again=llama_osm_boundary_after_import($db,$boundaryPlace,1,true,$lookup);
verify($again['state']==='existing_boundary' && $lookupCalls===1,'Existing boundary protected even if called again as new');
verify($before===$db->query('SELECT ST_AsText(geometry) FROM place_map_features WHERE id='.(int)$saved['feature_id'])->fetchColumn(),'Saved boundary unchanged');
$handDrawn=llama_osm_boundary_after_import($db,(int)$blmResult['place_id'],1,true,$lookup);
verify($handDrawn['state']==='existing_boundary' && $lookupCalls===1,'Previously saved non-OSM boundary never replaced');
$db->exec('DELETE FROM place_map_features WHERE place_id='.$boundaryPlace);
$cached=llama_osm_boundary_baseline_lookup($db,[[37.01,-107]]);
verify(count($cached['elements'])===1,'Previously imported source is available without a state snapshot');
verify(llama_osm_boundary_baseline_lookup($db,[[40,-105]])['elements']===[],'Distant cached source is not a candidate');
$emptyLive=llama_osm_boundary_import_missing($db,$boundaryPlace,1,static fn()=>['elements'=>[]]);
verify($emptyLive['state']==='manual_required','Valid empty live response is not replaced by stale cache');
$cachedSaved=llama_osm_boundary_import_missing($db,$boundaryPlace,1);
verify($cachedSaved['state']==='imported'&&$cachedSaved['lookup_origin']==='stored_source','Offline import reuses stored source without regional snapshot');
verify($cachedSaved['source']['baseline_hash']===$saved['source']['baseline_hash'],'Cached import preserves original source record');
$db->exec('DELETE FROM place_map_features WHERE place_id='.$boundaryPlace);
$alternate=$cached['elements'][0];$alternate['catalog_geometry']['coordinates'][0][1][0]=-106.989;
$db->beginTransaction();$alternateHash=llama_osm_boundary_baseline_store($db,$alternate);$db->commit();
verify(llama_osm_boundary_baseline_lookup($db,[[37.01,-107]])===null,'Conflicting source versions cannot silently win');
$conflict=llama_osm_boundary_import_missing($db,$boundaryPlace,1);
verify($conflict['state']==='unavailable','Conflicting cached source does not create a polygon');
$db->prepare('DELETE FROM osm_boundary_source_baselines WHERE source_hash=?')->execute([$alternateHash]);
$db->exec('DELETE FROM places WHERE id='.$boundaryPlace);
echo "PASS: automatic OSM campground polygon, source metadata, unsupported geometry and existing-boundary protection\n";



// LTVA gateway fallback uses cached recreation areas, not facility IDs.
$db->exec("CREATE TABLE ridb_raw_records (feed VARCHAR(64),source_record_id VARCHAR(64),source_json LONGTEXT,PRIMARY KEY(feed,source_record_id)) ENGINE=InnoDB");
$gateway=['RecAreaID'=>'596','RecAreaName'=>'La Posa Long Term Visitor Area',
    'RecAreaDescription'=>'Fixture: camping managed by the Bureau of Land Management.',
    'RecAreaLatitude'=>33.6,'RecAreaLongitude'=>-114.2];
$q=$db->prepare('INSERT INTO ridb_raw_records VALUES (?,?,?)');
$q->execute(['recreation_areas','596',$encode($gateway)]);
$q->execute(['facilities','596',$encode($gateway)]);
$q->execute(['recreation_areas','597',$encode(array_replace($gateway,['RecAreaID'=>'597','RecAreaName'=>'La Posa Trailhead']))]);
$r=llama_public_lands_blm_cached_recarea_search($db,'La Posa');
verify($r['returned']===2 && count($r['features'])===1,'Cached search distinguishes matching non-LTVA areas and never reads facility feed');
verify(llama_public_lands_cache_blm($db,$r['features'])===1,'LTVA gateway cached with distinct source identity');
$gatewayPlan=llama_public_lands_blm_plan($db,$db,'ridb-recarea:596');
verify($gatewayPlan['record']['type']==='LTVA' && $gatewayPlan['geometry']['polygon']===null
    && $gatewayPlan['source']['source_url']==='https://www.recreation.gov/gateways/596','Gateway source has no invented boundary');
verify($gatewayPlan['fields']['places']['latitude']===33.6 && $gatewayPlan['fields']['places']['longitude']===-114.2,'Exact gateway coordinates retained');
$gatewayResult=llama_public_lands_publish($db,$db,'ridb-recarea:596',1,$gatewayPlan['signature'],true,0,'blm');
verify($gatewayResult['created'] && $db->query('SELECT type FROM places WHERE id='.(int)$gatewayResult['place_id'])->fetchColumn()==='dispersed-camping','Gateway publishes designated camping Place');
verify(!llama_public_lands_publish($db,$db,'ridb-recarea:596',1,$gatewayPlan['signature'],true,0,'blm')['created'],'Gateway reimport idempotent');
$rejected=false;
try {llama_public_lands_blm_recarea_feature(array_replace($gateway,['RecAreaDescription'=>'Unverified ownership.']));}
catch (InvalidArgumentException $e) {$rejected=true;}
verify($rejected,'Unverified management does not enter BLM catalog');
echo "PASS: cached RIDB recreation-area fallback and independent source identity\n";


// Expected invalid selections must be detected before any database work.
$selectionOne=json_encode(['lame','validation-a',str_repeat('a',64),'Campground A'],JSON_THROW_ON_ERROR);
$selectionTwo=json_encode(['lame','validation-b',str_repeat('b',64),'Campground B'],JSON_THROW_ON_ERROR);
$selectionDuplicate=json_encode(['grca','validation-a',str_repeat('a',64),'Same source in another park'],JSON_THROW_ON_ERROR);
foreach ([[],[$selectionOne],[$selectionOne,$selectionDuplicate],
    [$selectionOne,$selectionTwo,$selectionDuplicate],array_fill(0,4,$selectionOne)] as $invalidSelection) {
    $rejected=false;
    try {llama_nps_combine_selection($invalidSelection,1);}
    catch (InvalidArgumentException $e) {$rejected=true;}
    verify($rejected,'Invalid or repeated source selection rejected before comparison');
}
verify(count(llama_nps_combine_selection([$selectionOne,$selectionTwo],1)['items'])===2,'Two distinct sources accepted');
echo "PASS: NPS comparison selection preflight\n";


// The universal source creates only reviewed identity and provenance through
// the same shared external Place publisher, not an official facility baseline.
require_once dirname(__DIR__,2).'/app/universal-import-place.php';
$universal=llama_import_source_inspect("name,type,latitude,longitude,state\nCypress Universal Camp,camping area,29.1234567,-81.2345678,FL\n",'camp.csv');
$work=llama_import_workspace_add(llama_import_workspace_load(null,1),$universal);
$ref=$work['id'].':0';$work=$work['workspace'];$url='https://example.com/camp-directory';
$plan=llama_import_place_preview($db,$work,$ref,'camping-area',$url);
verify(!$plan['linked'] && !$plan['blockers'] && !$plan['candidates'],'New universal identity is eligible.');
$new=llama_import_place_create($db,$work,1,$ref,'camping-area',$url,$plan['signature'],true,false);
$id=(int)$new['place_id'];
verify($new['created'] && $db->query('SELECT type FROM places WHERE id='.$id)->fetchColumn()==='camping-area','Universal Place published via shared core.');
verify((int)$db->query('SELECT COUNT(*) FROM place_facility_facts WHERE place_id='.$id)->fetchColumn()===0,'Generic source is not official baseline.');
verify($db->query("SELECT source_provider FROM place_external_sources WHERE place_id=".$id)->fetchColumn()==='universal','Durable source identity.');
verify($db->query("SELECT source_type FROM place_external_sources WHERE place_id=".$id)->fetchColumn()==='place','Generic Place source is not falsely labeled campground.');
$retry=llama_import_place_create($db,$work,1,$ref,'camping-area',$url,$plan['signature'],true,false);
verify(!$retry['created'] && $retry['place_id']===$id,'Retry cannot duplicate Place.');
$duplicate=llama_import_place_preview($db,$work,$ref,'camping-area','https://example.com/another-source');
verify($duplicate['blockers']!==[],'Other source describing same name and coordinates blocked.');
echo "PASS: Universal Place creation, source link, replay and duplicate protection on MariaDB.\n";


require_once dirname(__DIR__,2).'/app/universal-import-resource.php';
$rv=llama_import_source_inspect("name,type,latitude,longitude\nUniversal Dump Station,dump station,29.123,-81.234\n",'resources.csv');
$rw=llama_import_workspace_add(llama_import_workspace_load(null,1),$rv);$rr=$rw['id'].':0';$rw=$rw['workspace'];
$rp=llama_import_resource_preview($db,$rw,$rr,0,'dump_station',['dump_station'],'https://example.com/facilities');
verify(!$rp['blockers'] && !$rp['linked'],'Standalone Resource preview.');
$created=llama_import_resource_create($db,$rw,1,$rr,0,'dump_station',['dump_station'],'https://example.com/facilities',$rp['signature'],true,true);
verify($created['created'],'Reviewed Resource created.');
$rid=(int)$created['resource_id'];
verify($db->query('SELECT source_provider FROM resources WHERE id='.$rid)->fetchColumn()==='Universal Importer','Resource provenance persisted.');
verify($db->query('SELECT hours_mode FROM resources WHERE id='.$rid)->fetchColumn()==='unknown','No inferred hours.');
$again=llama_import_resource_create($db,$rw,1,$rr,0,'dump_station',['dump_station'],'https://example.com/facilities',$rp['signature'],true,true);
verify(!$again['created'] && $again['resource_id']===$rid,'Resource retry idempotent.');
$other=llama_import_resource_preview($db,$rw,$rr,0,'dump_station',['dump_station'],'https://example.com/other-map');
verify($other['blockers']!==[],'Duplicate Resource on another source held.');
echo "PASS: Universal Resource creation, provenance, readback and duplicate protection on MariaDB.\n";


require_once dirname(__DIR__,2).'/app/universal-import-pricing.php';
$db->exec("INSERT INTO places (slug,name,type,status,latitude,longitude) VALUES ('universal-rate-fixture','Universal Rate Camp','developed-campground','active',29.1,-81.5)");
$pricePlace=(int)$db->lastInsertId();
$db->exec("INSERT INTO place_campsites (id,place_id,is_active,site_code,site_name) VALUES (9902,".$pricePlace.",1,'01','01'),(9903,".$pricePlace.",1,'02','02')");
$rateSource=llama_import_source_inspect("site number,nightly rate,currency,parent campground\n01,35,USD,Universal Rate Camp\n02,50,USD,Universal Rate Camp\n",'rates.csv');
$rateWork=llama_import_workspace_add(llama_import_workspace_load(null,1),$rateSource)['workspace'];
$ratePlan=llama_import_rate_preview($db,$rateWork,$pricePlace);
verify(count($ratePlan['rates'])===2,'Explicit two Site rates ready.');
$rateBy=array_column($ratePlan['rates'],null,'name');
verify($rateBy['Site 01']['status']==='ready','Initial rate eligible.');
llama_import_rate_publish($db,$rateWork,1,$pricePlace,$rateBy['Site 01']['id'],'https://example.com/rates',$ratePlan['version'],true);
$rateDoc=llama_pricing_document($db,['id'=>$pricePlace]);
verify(llama_pricing_for_site($rateDoc,['id'=>9902],'2026-12-09')['amount']===35.0 && llama_pricing_for_site($rateDoc,['id'=>9903],'2026-12-09')['state']==='unknown','Canonical readback limits rate to selected Site.');
$ratePlan=llama_import_rate_preview($db,$rateWork,$pricePlace);
$rateBy=array_column($ratePlan['rates'],null,'name');
verify($rateBy['Site 01']['status']==='already imported' && $rateBy['Site 02']['status']==='ready','Disjoint price remains eligible.');
llama_import_rate_publish($db,$rateWork,1,$pricePlace,$rateBy['Site 02']['id'],'https://example.com/rates',$ratePlan['version'],true);
verify(count(llama_pricing_document($db,['id'=>$pricePlace])['rows'])===2,'Both distinct Site rates preserved.');
echo "PASS: Universal rate publication, exact Site coverage and disjoint append on MariaDB.\n";


// Exercise the old flat-fee guard as well as the canonical-only schema above.
$db->exec("ALTER TABLE place_rules ADD fee DECIMAL(10,2) NULL");
$db->exec("UPDATE place_rules SET fee=0 WHERE place_id=".$pricePlace);
$legacyPlan=llama_import_rate_preview($db,$rateWork,$pricePlace);
foreach ($legacyPlan['rates'] as $rate) verify($rate['status']==='existing pricing or legacy fee requires manual review','Explicit legacy zero fee blocks import.');
echo "PASS: optional legacy fee column and recorded zero protection on MariaDB.\n";


$db->exec("INSERT INTO places (slug,name,type,status,latitude,longitude) VALUES ('universal-schedule-fixture','Universal Schedule Camp','developed-campground','active',29.2,-81.5)");
$schedulePlace=(int)$db->lastInsertId();
$db->exec("INSERT INTO place_campsites (id,place_id,is_active,site_code,site_name) VALUES (9904,".$schedulePlace.",1,'01','01')");
$scheduleSource=llama_import_source_inspect("site number,weekday rate,weekend rate,currency,parent campground\n01,35,45,USD,Universal Schedule Camp\n",'schedule.csv');
$scheduleWork=llama_import_workspace_add(llama_import_workspace_load(null,1),$scheduleSource)['workspace'];
$sp=llama_import_rate_preview($db,$scheduleWork,$schedulePlace);$scheduleRate=reset($sp['rates']);
verify($scheduleRate['status']==='ready','Combined schedule ready.');
llama_import_rate_publish($db,$scheduleWork,1,$schedulePlace,$scheduleRate['id'],'https://example.com/schedule',$sp['version'],true);
$sd=llama_pricing_document($db,['id'=>$schedulePlace]);
verify(llama_pricing_for_site($sd,['id'=>9904],'2026-12-10')['amount']===35.0 && llama_pricing_for_site($sd,['id'=>9904],'2026-12-11')['amount']===45.0,'Weekday and weekend schedule persisted.');
$ds=llama_import_source_inspect("scope,discount category,discount target,discount percent,condition\nall sites,Senior,lodging,10%,Guests age 65 or older with ID\n",'discount.csv');
$dw=llama_import_workspace_add(llama_import_workspace_load(null,1),$ds)['workspace'];
$dp=llama_import_rate_preview($db,$dw,$schedulePlace);
verify(reset($dp['discounts'])['status']!=='ready','Discount requires approved eligibility.');
$q=$db->prepare("INSERT INTO place_report_current_answers (place_id,target_scope,target_source,target_id,question_key,answer_state,value_json) VALUES (?,'site','campsite_record',?,'discounts_available','answered',?)");
$q->execute([$schedulePlace,9904,json_encode(['senior'],JSON_THROW_ON_ERROR)]);
$dp=llama_import_rate_preview($db,$dw,$schedulePlace);$discount=reset($dp['discounts']);
verify($discount['status']==='ready','Confirmed discount category eligible.');
llama_import_rate_publish($db,$dw,1,$schedulePlace,$discount['id'],'https://example.com/discounts',$dp['version'],true);
$after=llama_pricing_document($db,['id'=>$schedulePlace]);
verify($after['rows']===$sd['rows'] && $after['fee_policies'][0]['amount']===10.0,'Conditional discount stored separately; rates unchanged.');
verify(count(llama_discount_policies_for_target($after,['senior'],9904))===1 && !llama_discount_policies_for_target($after,[],9904),'Discount requires explicit eligibility category.');
echo "PASS: Universal multi-day schedule and reviewed discount policy on MariaDB.\n";


// End-to-end consolidated import using the actual failed Alpen Rose
// source phrases and a small explicit Site map fixture. The production
// schema already has these Site/provenance/scoped-answer columns.
require_once dirname(__DIR__,2).'/app/universal-import-text.php';
require_once dirname(__DIR__,2).'/app/universal-import-focus.php';
$db->exec("ALTER TABLE place_campsites MODIFY id INT AUTO_INCREMENT, ADD raw_site_type VARCHAR(100), ADD site_type VARCHAR(60), ADD latitude DOUBLE NULL, ADD longitude DOUBLE NULL");
$db->exec("INSERT INTO places (slug,name,type,status,latitude,longitude) VALUES ('osm-offset-fixture','OSM Fixture Campground','developed-campground','active',37.12,-107.15)");
$offsetPlace=(int)$db->lastInsertId();
$putSite=$db->prepare('INSERT INTO place_campsites (place_id,is_active,site_code,site_name,latitude,longitude) VALUES (?,1,?,?,?,?)');
foreach ($far['site_points'] as $index=>$coords) $putSite->execute([$offsetPlace,'fixture-'.$index,'Fixture Site '.$index,$coords['latitude'],$coords['longitude']]);

 // Arapaho Bay is one RIDB facility, with three separately named OSM ways.
$loopElements=[];$loopSites=[];
foreach (['Big Rock','Moraine','Roaring Fork'] as $i=>$loopName) {
    $loopRing=array_map(static fn($p)=>[$p[0]+$i*.025,$p[1]],$ring);
    $loopElements[]=['type'=>'way','id'=>889010+$i,'tags'=>['tourism'=>'caravan_site','name'=>'Arapaho Bay-'.$loopName.' Loop'],'geometry'=>$geom($loopRing)];
    foreach ($far['site_points'] as $site) $loopSites[]=['latitude'=>$site['latitude'],'longitude'=>$site['longitude']+$i*.025];
}
$loopTarget=array_replace($point,['name'=>'Arapaho Bay (CO)','site_points'=>$loopSites]);
$loopMatch=llama_osm_boundary_match($loopTarget,['elements'=>$loopElements]);
verify($loopMatch['state']==='matched' && $loopMatch['match_method']==='named_loop_group' && count($loopMatch['parts'])===3 && $loopMatch['site_matches']===9,'Three distinct loop polygons identify one RIDB Place');
verify($loopMatch['parts'][0]['geometry']['coordinates'][0]===$ring,'Exact first loop shape retained');
verify(llama_osm_boundary_match($loopTarget,['elements'=>[$loopElements[0]]])['state']==='manual_required','Partial single-loop result does not masquerade as entire campground');
verify(llama_osm_boundary_match($loopTarget,['elements'=>array_slice($loopElements,0,2)])['state']==='manual_required','Two of three mapped loops cannot silently publish an incomplete campground');
$overlap=$loopElements[0];$overlap['id']=889014;
verify(llama_osm_boundary_match($loopTarget,['elements'=>array_merge($loopElements,[$overlap])])['state']==='ambiguous','Duplicate overlapping loop candidates are not guessed');
$unrelated=$loopElements[1];$unrelated['tags']['name']='Different Campground Loop';
$partial=llama_osm_boundary_match($loopTarget,['elements'=>[$loopElements[0],$unrelated]]);
verify($partial['state']==='manual_required','Unrelated named polygon is not attached using proximity alone');
$db->exec("INSERT INTO places (slug,name,type,status,latitude,longitude) VALUES ('osm-loop-fixture','Arapaho Bay (CO)','developed-campground','active',37.01,-107)");
$loopPlace=(int)$db->lastInsertId();
foreach ($loopSites as $index=>$coords) $putSite->execute([$loopPlace,'loop-'.$index,'Loop Site '.$index,$coords['latitude'],$coords['longitude']]);
$loopSaved=llama_osm_boundary_import_missing($db,$loopPlace,1,static fn()=>['elements'=>$loopElements]);
verify($loopSaved['state']==='imported' && count($loopSaved['feature_ids'])===3,'One Place receives three saved boundary records in one import');
$loopRead=$db->prepare("SELECT label,metadata_json,ST_AsGeoJSON(geometry,7) AS geometry_json FROM place_map_features WHERE place_id=? AND feature_type='place_boundary' AND is_active=1 ORDER BY id");
$loopRead->execute([$loopPlace]);$loopRows=$loopRead->fetchAll(PDO::FETCH_ASSOC);
verify(count($loopRows)===3,'All three boundaries persisted');
foreach ($loopRows as $i=>$row) {
    $source=json_decode($row['metadata_json'],true)['osm_source'];
    verify($source['identity']==='way/'.(889010+$i) && !empty($source['baseline_hash']),'Every loop retains its own source identity and baseline');
    verify(llama_osm_boundary_ring_key(json_decode($row['geometry_json'],true))===llama_osm_boundary_ring_key($loopMatch['parts'][$i]['geometry']),'Saved loop geometry remains exact');
}
verify(llama_osm_boundary_import_missing($db,$loopPlace,1,static fn()=>throw new LogicException('Existing boundaries must not trigger lookup'))['state']==='existing_boundary','All existing boundaries protected on repeat');
echo "PASS: separated campground loop import and exact geometry provenance.\n";
$offsetSaved=llama_osm_boundary_after_import($db,$offsetPlace,1,true,static function($place) use ($element,$far) {
    verify(count($place['site_points'])===3,'Actual stored Site coordinates passed to lookup');
    verify(str_contains(llama_osm_boundary_query($place),'around:3000,37.0100000,-107.0000000'),'Lookup centers on actual stored Site cluster');
    return ['elements'=>[$element]];
});
verify($offsetSaved['state']==='imported','Offset agency pin does not block new campground boundary save');
$baselineHash=$offsetSaved['source']['baseline_hash'];
$baselineQuery=$db->prepare('SELECT source_snapshot FROM osm_boundary_source_baselines WHERE source_hash=?');
$baselineQuery->execute([$baselineHash]);$originalBaseline=json_decode($baselineQuery->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
verify($originalBaseline['catalog_geometry']['coordinates'][0]===$ring,'Original source geometry stored separately');
$sourceDownload=fopen('php://temp','w+');
verify(llama_osm_boundary_baseline_export($db,$sourceDownload)>=1,'Independent baseline export available');
rewind($sourceDownload);$baselineText=stream_get_contents($sourceDownload);fclose($sourceDownload);
verify(str_contains($baselineText,$baselineHash)&&!str_contains($baselineText,'"place_id"')&&!str_contains($baselineText,'"site_points"'),'Export excludes Place and Site identifiers');
$featureId=(int)$offsetSaved['feature_id'];
$metadataQuery=$db->prepare('SELECT metadata_json FROM place_map_features WHERE id=?');
$metadataQuery->execute([$featureId]);$storedMeta=json_decode($metadataQuery->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
verify($storedMeta['osm_source']['baseline_hash']===$baselineHash,'Provenance hash survives canonical save');
$changedRing=$ring;$changedRing[1][0]=-106.989;
llama_place_map_feature_save($db,$offsetPlace,1,'place_boundary','Edited fixture',['type'=>'Polygon','coordinates'=>[$changedRing]],$featureId);
$metadataQuery->execute([$featureId]);$editedMeta=json_decode($metadataQuery->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
verify($editedMeta['osm_source']['baseline_hash']===$baselineHash && $editedMeta['osm_source']['geometry_edited']===true,'Editor preserves source identity and marks changed geometry');
$baselineQuery->execute([$baselineHash]);
verify(json_decode($baselineQuery->fetchColumn(),true,32,JSON_THROW_ON_ERROR)===$originalBaseline,'Editing cannot mutate the source baseline');
llama_place_map_feature_save($db,$offsetPlace,1,'place_boundary','Original fixture',['type'=>'Polygon','coordinates'=>[$ring]],$featureId);
$metadataQuery->execute([$featureId]);$legacyMeta=json_decode($metadataQuery->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
unset($legacyMeta['osm_source']['baseline_hash'],$legacyMeta['osm_source']['geometry_edited']);
$db->prepare('UPDATE place_map_features SET metadata_json=? WHERE id=?')->execute([json_encode($legacyMeta,JSON_THROW_ON_ERROR),$featureId]);
$failedRecovery=false;
try { llama_osm_boundary_recover_baseline($db,$featureId,static fn()=>['elements'=>[]]); }
catch (RuntimeException $error) { $failedRecovery=true; }
verify($failedRecovery,'Missing source cannot be reconstructed from private saved geometry');
$different=$element;$different['geometry']=$geom($changedRing);
$failedRecovery=false;
try { llama_osm_boundary_recover_baseline($db,$featureId,static fn()=>['elements'=>[$different]]); }
catch (RuntimeException $error) { $failedRecovery=true; }
verify($failedRecovery,'Changed external source cannot be substituted for saved geometry');
$rotated=array_slice($ring,1,-1);$rotated[]=$ring[0];$rotated[]=$rotated[0];
verify(llama_osm_boundary_ring_key(['type'=>'Polygon','coordinates'=>[$rotated]])===llama_osm_boundary_ring_key(['type'=>'Polygon','coordinates'=>[$ring]]),'Ring comparison ignores starting vertex');
verify(llama_osm_boundary_ring_key(['type'=>'Polygon','coordinates'=>[array_reverse($ring)]])===llama_osm_boundary_ring_key(['type'=>'Polygon','coordinates'=>[$ring]]),'Ring comparison ignores direction');
$recovery=llama_osm_boundary_recover_baseline($db,$featureId,static function($query) use ($element) {
    verify(str_contains($query,'way(12345)'),'Recovery requests exact public object identity');
    return ['elements'=>[$element]];
});
$metadataQuery->execute([$featureId]);$recoveredMeta=json_decode($metadataQuery->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
verify(str_contains($recovery,'recovered')&&$recoveredMeta['osm_source']['baseline_hash']===$baselineHash,'Exact legacy source recovered without replacing Place geometry');
$manualCalls=0;
$manualLookup=static function($place) use (&$manualCalls,$element) {++$manualCalls;return ['elements'=>[$element]];};
verify(llama_osm_boundary_import_missing($db,$offsetPlace,1,$manualLookup)['state']==='existing_boundary' && $manualCalls===0,'Explicit editor import cannot replace an existing outline');
verify(llama_osm_boundary_import_missing($db,(int)$blmResult['place_id'],1,$manualLookup)['state']==='existing_boundary' && $manualCalls===0,'Manual or official polygons remain protected');
$db->exec('DELETE FROM place_map_features WHERE place_id='.$offsetPlace);
$db->exec("UPDATE places SET status='unlisted' WHERE id=".$offsetPlace);
verify(llama_osm_boundary_import_missing($db,$offsetPlace,1,$manualLookup)['state']==='not_applicable' && $manualCalls===0,'Automatic import does not operate on unlisted Places');
$manualSaved=llama_osm_boundary_import_missing($db,$offsetPlace,1,$manualLookup,allowUnlisted:true);
verify($db->query('SELECT status FROM places WHERE id='.$offsetPlace)->fetchColumn()==='unlisted','Explicit admin boundary operation does not publish the Place');
$db->exec("UPDATE places SET status='active' WHERE id=".$offsetPlace);
verify($manualSaved['state']==='imported' && $manualCalls===1,'Explicit editor import recovers an existing Place with no polygon');
verify(llama_osm_boundary_import_missing($db,$offsetPlace,1,$manualLookup)['state']==='existing_boundary' && $manualCalls===1,'Repeated editor action does not purchase or replace another polygon');
verify((int)$db->query("SELECT COUNT(*) FROM place_map_features WHERE place_id=".$offsetPlace." AND feature_type='place_boundary'")->fetchColumn()===1,'Real green Place polygon saved');
verify((float)$db->query("SELECT latitude FROM places WHERE id=".$offsetPlace)->fetchColumn()===37.12,'Agency Place coordinates unchanged');
foreach (explode(';',file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261213_osm_campground_boundaries.sql')) as $statement) if (trim($statement)!=='') $db->exec($statement);
$catalogElement=['type'=>'way','id'=>12345,'tags'=>$element['tags'],'catalog_geometry'=>['type'=>'MultiPolygon','coordinates'=>[[$ring]]]];
$catalogHeader=['format'=>'llama-osm-campground-boundaries-v1','region'=>'colorado','snapshot_date'=>'2026-12-12','license'=>'ODbL-1.0'];
$catalogStream=static function(array $rows) {
    $stream=fopen('php://temp','w+');
    foreach ($rows as $row) fwrite($stream,json_encode($row,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION)."\n");
    rewind($stream);return $stream;
};
$stream=$catalogStream([$catalogHeader,$catalogElement,['end'=>true,'count'=>1]]);
verify(llama_osm_campground_catalog_import($db,$stream)===1,'Full state campground catalog committed');fclose($stream);
$download=fopen('php://temp','w+');
verify(llama_osm_campground_catalog_export($db,'colorado',$download)===1,'Committed catalog available as a source-only export');
rewind($download);
$exportHeader=json_decode(fgets($download),true,32,JSON_THROW_ON_ERROR);
$exportElement=json_decode(fgets($download),true,32,JSON_THROW_ON_ERROR);
$exportTrailer=json_decode(fgets($download),true,32,JSON_THROW_ON_ERROR);
verify($exportHeader['license']==='ODbL-1.0' && $exportHeader['snapshot_date']==='2026-12-12','Download preserves attribution and snapshot');
verify($exportElement===$catalogElement && $exportTrailer===['end'=>true,'count'=>1],'Download retains exact geometry, identity and tags');
verify(llama_osm_campground_catalog_export_row($catalogElement+['place_id'=>123,'private_notes'=>'not source'])===$catalogElement,'Non-source fields excluded');
rewind($download);
verify(llama_osm_campground_catalog_import($db,$download)===1,'Export can be imported without losing geometry');
fclose($download);
$emptyStream=$catalogStream([array_replace($catalogHeader,['region'=>'delaware']),['end'=>true,'count'=>0]]);
verify(llama_osm_campground_catalog_import($db,$emptyStream)===0,'Completed empty region recorded');fclose($emptyStream);
$download=fopen('php://temp','w+');
verify(llama_osm_campground_catalog_export($db,'delaware',$download)===0,'Empty committed region exportable');
verify(llama_osm_campground_catalog_export($db,'oregon',$download)===null,'Unimported region is not an empty snapshot');
fclose($download);
$local=llama_osm_campground_catalog_lookup($db,llama_osm_boundary_centers($far));
verify(llama_osm_boundary_match($far,$local)['geometry']['coordinates'][0]===$ring,'Local catalog retains exact vertices and matches offset Site cluster');
$complex=$catalogElement;$complex['type']='relation';$complex['id']=12346;
$complex['tags']['name']='Complex Camp';
$complex['catalog_geometry']['coordinates'][0][]=[[-107.002,37.005],[-106.998,37.005],[-106.998,37.015],[-107.002,37.015],[-107.002,37.005]];
verify(llama_osm_campground_catalog_bounds($complex)===llama_osm_campground_catalog_bounds($catalogElement),'Complex source polygon bounds preserve interior rings');
$complexMatch=llama_osm_boundary_match(array_replace($far,['name'=>'Complex Camp']),['elements'=>[$complex]]);
verify($complexMatch['reason']==='unsupported_geometry','Complex catalog outline is not simplified for publication');
$incomplete=$catalogStream([$catalogHeader]);
try {llama_osm_campground_catalog_import($db,$incomplete);$rolledBack=false;} catch (RuntimeException $e) {$rolledBack=true;} finally {fclose($incomplete);}
verify($rolledBack && (int)$db->query('SELECT COUNT(*) FROM osm_campground_boundaries')->fetchColumn()===1,'Incomplete state refresh preserves previous catalog');
verify(llama_osm_boundary_import_missing($db,$offsetPlace,1)['state']==='existing_boundary','Catalog cannot replace a saved polygon');
$db->exec('DELETE FROM place_map_features WHERE place_id='.$offsetPlace);
$offline=llama_osm_boundary_import_missing($db,$offsetPlace,1);
verify($offline['state']==='imported' && $offline['source']['snapshot_date']==='2026-12-12','Catalog publishes a missing boundary with live API disabled');
verify((float)$db->query("SELECT latitude FROM places WHERE id=".$offsetPlace)->fetchColumn()===37.12,'Local publication preserves agency coordinates');
$db->exec('DELETE FROM place_map_features WHERE place_id='.$offsetPlace);
$db->exec('DELETE FROM place_campsites WHERE place_id='.$offsetPlace);
$db->exec('DELETE FROM places WHERE id='.$offsetPlace);

$db->exec("CREATE TABLE place_campsite_facts (campsite_id INT PRIMARY KEY,source_provider VARCHAR(100),source_external_id VARCHAR(128),source_url VARCHAR(2048)) ENGINE=InnoDB");
$db->exec("CREATE TABLE place_report_scoped_answers (place_id INT,scope_type VARCHAR(16),scope_source VARCHAR(64),scope_id INT,field_key VARCHAR(191),value_json JSON,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(place_id,scope_type,scope_source,scope_id,field_key)) ENGINE=InnoDB");
$rose='Alpen Rose RV Park';
$sourceText="Alpen Rose RV Park is located in Colorado near Durango\nCoordinates 37.35059632 N107.855453 W\nShowers Drinking Water Electric Hookups Toilets\nOn-site amenities include laundry, a convenience store, a trout pond, and a restaurant\nopen April through October with nightly rates typically running \$65 and up";
$record=['kind'=>'place','name'=>$rose,'name_evidence'=>$rose,'parent'=>'','parent_evidence'=>'','facts'=>[
    ['key'=>'latitude','value'=>'37.35059632','answer'=>'37.35059632','evidence'=>'Coordinates 37.35059632 N107.855453 W'],
    ['key'=>'longitude','value'=>'107.855453','answer'=>'-107.855453','evidence'=>'Coordinates 37.35059632 N107.855453 W'],
    ['key'=>'city','value'=>'Durango','answer'=>'Durango','evidence'=>'Alpen Rose RV Park is located in Colorado near Durango'],
    ['key'=>'state','value'=>'Colorado','answer'=>'Colorado','evidence'=>'Alpen Rose RV Park is located in Colorado near Durango'],
    ['key'=>'amenity_showers','value'=>'Showers','answer'=>'1','evidence'=>'Showers Drinking Water Electric Hookups Toilets'],
    ['key'=>'amenity_potable_water','value'=>'Drinking Water','answer'=>'1','evidence'=>'Showers Drinking Water Electric Hookups Toilets'],
    ['key'=>'amenity_laundry','value'=>'laundry','answer'=>'1','evidence'=>'On-site amenities include laundry, a convenience store, a trout pond, and a restaurant'],
    ['key'=>'place_open_year_round','value'=>'open April through October','answer'=>'0','evidence'=>'open April through October with nightly rates typically running $65 and up'],
]];
$preview=llama_import_source_inspect($sourceText,'https://example.com/alpen-rose-source');
$preview['rows']=llama_import_text_rows($sourceText,[$record],'AI text')['rows'];
$rw=llama_import_workspace_add(llama_import_workspace_load(null,1),$preview)['workspace'];
$map=llama_import_source_inspect("name,type,parent campground,site number,electrical hookup\n1,campsite,Alpen Rose RV Park,1,30 AMP\n2,campsite,Alpen Rose RV Park,2,50 AMP\n1,campsite,Nearby Camp,1,50 AMP\n",'https://example.com/alpen-rose-map.csv');
$rw=llama_import_workspace_add($rw,$map)['workspace'];
$url='https://example.com/alpen-rose-source';
$rp=llama_import_focus_preview($db,$rw,$rose,'rv-park-resort',0,$url);
verify(!$rp['blockers'] && count($rp['new_sites'])===2,'Consolidated new Place and exact Site inventory ready.');
verify(isset($rp['place_answers']['input']['amenity_showers'],$rp['place_answers']['input']['amenity_potable_water'],$rp['place_answers']['input']['amenity_laundry'],$rp['place_answers']['input']['place_open_year_round']),'Previously rejected source facts are ready to write.');
$keys=array_keys($rp['place_answers']['input']);
$siteCodes=array_map('strval',array_keys($rp['new_sites']));
$groups=array_keys(array_filter($rp['new_groups'],static fn($g)=>$g['ready']>0));
// Deliberately omit the hookup prerequisite: the entire import must roll
// back, including the newly created Place and both Site identities.
$incomplete=array_keys(array_filter($rp['new_groups'],static fn($g)=>$g['key']==='hookup_electric_service' && $g['ready']>0));
try {
    llama_import_focus_publish($db,$rw,1,$rose,'rv-park-resort',0,$url,$rp['version'],$keys,$siteCodes,$incomplete,[],true,true);
    throw new LogicException('Incomplete dependent group unexpectedly committed.');
} catch (InvalidArgumentException $e) {}
verify((int)$db->query("SELECT COUNT(*) FROM places WHERE name='Alpen Rose RV Park'")->fetchColumn()===0,'Failed review rolled back new Place.');
$published=llama_import_focus_publish($db,$rw,1,$rose,'rv-park-resort',0,$url,$rp['version'],$keys,$siteCodes,$groups,[],true,true);
verify($published['created'] && $published['sites']===2 && $published['site_answers']===4,'One confirmation creates Place, both Sites and utility facts.');
$roseId=$published['place_id'];
$stored=$db->query('SELECT longitude FROM places WHERE id='.$roseId)->fetchColumn();
verify(abs((float)$stored+107.855453)<.0000001,'Stored longitude is negative.');
$actual=llama_place_report_current_place_answers($db,$roseId);
verify((int)$actual['campsite_count']['value']===2,'Live Place count follows attached Site inventory');
verify($actual['amenity_showers']['value']===true && $actual['amenity_laundry']['value']===true && $actual['place_open_year_round']['value']===false,'Canonical saved Place facts read back.');
$siteRows=$db->query('SELECT id,site_code FROM place_campsites WHERE place_id='.$roseId.' ORDER BY site_code')->fetchAll(PDO::FETCH_ASSOC);
$siteAnswers=llama_report_current_store_scoped_for_place($db,$roseId)['site']['campsite_record'];
verify($siteAnswers[(int)$siteRows[0]['id']]['hookup_electric_service']['value']==='30a' && $siteAnswers[(int)$siteRows[1]['id']]['hookup_electric_service']['value']==='50a','Correct canonical electrical service stored per individual Site.');
verify(!isset($siteAnswers[(int)$siteRows[0]['id']]['hookup_water'],$siteAnswers[(int)$siteRows[1]['id']]['hookup_sewer']),'No guessed water or sewer hookups.');
$again=llama_import_focus_preview($db,$rw,$rose,'rv-park-resort',0,$url);
verify((bool)$again['blockers'],'Replayed new Place cannot duplicate the import.');
echo "PASS: Alpen Rose consolidated Place and Site publication, correct signed coordinates, canonical readback, prerequisite rollback and duplicate protection on MariaDB.\n";


// Exercise actual promotion and capacity on the imported Alpen Rose fixture.
require_once dirname(__DIR__,2).'/app/admin-place-report.php';
$db->exec("CREATE TABLE place_campsite_images (id INT AUTO_INCREMENT PRIMARY KEY,place_id INT,campsite_id INT,src VARCHAR(2048),alt_text VARCHAR(255),caption TEXT,is_featured TINYINT,sort_order INT,uploaded_by INT,source_provider VARCHAR(100),source_external_id VARCHAR(128),source_url VARCHAR(2048),source_credit VARCHAR(255),source_updated_at DATETIME NULL) ENGINE=InnoDB");
$siteA=(int)$siteRows[0]['id'];$siteB=(int)$siteRows[1]['id'];
$add=$db->prepare('INSERT INTO place_images (place_id,src,alt_text,is_featured,sort_order,uploaded_by) VALUES (?,?,?,?,?,?)');
for($i=0;$i<20;$i++) $add->execute([$roseId,'/uploads/places/'.$roseId.'/fixture-'.$i.'.jpg','Existing',$i===0?1:0,$i,1]);
$add=$db->prepare('INSERT INTO place_campsite_images (place_id,campsite_id,src,alt_text,caption,is_featured,sort_order,uploaded_by,source_credit,source_url) VALUES (?,?,?,?,?,?,?,?,?,?)');
$path='/uploads/places/'.$roseId.'/sites/'.$siteA.'/contributor.jpg';
$add->execute([$roseId,$siteA,$path,'Mountain view','Evening light',1,0,42,'Example photographer','https://example.com/credit']);
$photoId=(int)$db->lastInsertId();
$add->execute([$roseId,$siteA,'/uploads/places/other-site-photo.jpg','Site view',null,0,1,43,null,null]);
$add->execute([$roseId,$siteB,'/uploads/places/sibling.jpg','Sibling',null,1,0,44,null,null]);
verify(llama_location_gallery_room($db,$roseId,'place','place',$roseId)===0,'Imported galleries over 15 have no contributor capacity.');
$rejected=false;try { admin_place_promote_site_photo($db,1,$roseId,$siteB,$photoId); } catch(InvalidArgumentException $e) { $rejected=true; }
verify($rejected,'Foreign Site photo rejected.');
$promotion=admin_place_promote_site_photo($db,1,$roseId,$siteA,$photoId);
verify($promotion['uploaded_by']===42,'Original uploader retained.');
$hero=$db->query('SELECT * FROM place_images WHERE place_id='.$roseId.' AND is_featured=1')->fetchAll(PDO::FETCH_ASSOC);
verify(count($hero)===1 && $hero[0]['src']===$path && (int)$hero[0]['uploaded_by']===42 && $hero[0]['photo_credit']==='Example photographer' && $hero[0]['photo_caption']==='Evening light','Promoted hero preserves path and attribution.');
verify((int)$db->query('SELECT COUNT(*) FROM place_images WHERE place_id='.$roseId)->fetchColumn()===21,'Admin promotion can exceed contributor cap.');
verify((int)$db->query('SELECT COUNT(*) FROM place_campsite_images WHERE id='.$photoId)->fetchColumn()===0,'Original Site gallery row moved.');
verify((int)$db->query('SELECT COUNT(*) FROM place_campsite_images WHERE campsite_id='.$siteA.' AND is_featured=1')->fetchColumn()===1,'Remaining Site has a hero.');
verify((int)$db->query('SELECT COUNT(*) FROM place_campsite_images WHERE campsite_id='.$siteB.' AND is_featured=1')->fetchColumn()===1,'Sibling gallery untouched.');
verify((int)$db->query("SELECT COUNT(*) FROM admin_audit_log WHERE action='place.site_photo_promoted'")->fetchColumn()===1,'Promotion audited.');
echo "PASS: Site photo promotion above cap, ownership, attribution and hero ordering.\n";
