<?php
declare(strict_types=1);
$dsn=(string)getenv('LLAMA_OSM_TEST_DSN');
if (!preg_match('/(?:^|;)dbname=llama_osm_import_test(?:;|$)/',$dsn)) throw new RuntimeException('Disposable test database required.');
require_once dirname(__DIR__,2).'/app/osm-resource-enrichment.php';
$db=new PDO($dsn,(string)getenv('LLAMA_OSM_TEST_USER'),(string)getenv('LLAMA_OSM_TEST_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
$assert=static function(bool $ok,string $message):void { if (!$ok) throw new RuntimeException('FAIL: '.$message); };
// Run after publication integration, which creates the native Resource schema.
$db->exec(file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261128_osm_resource_enrichment.sql'));
$db->exec('ALTER TABLE resources ADD COLUMN IF NOT EXISTS county VARCHAR(120) NULL');
$db->exec('DELETE FROM osm_resource_enrichment_jobs; DELETE FROM osm_resource_enrichment_facts');
$db->exec("DELETE FROM osm_resource_publications WHERE osm_id=987654321; DELETE FROM resources WHERE source_external_id='node/987654321'");
$db->exec("INSERT INTO resources (resource_type,name,slug,latitude,longitude,city,source_provider,source_external_id,hours_mode)
    VALUES ('water','Enrichment fixture','enrichment-fixture',37,-107,'Existing city','OpenStreetMap','node/987654321','unknown')");
$id=(int)$db->lastInsertId();
$stmt=$db->prepare("INSERT INTO osm_resource_publications (osm_type,osm_id,region,source_snapshot,disposition,resource_id) VALUES ('node',987654321,'colorado',?,'published',?)");
$stmt->execute([json_encode(['latitude'=>37,'longitude'=>-107]),$id]);
function ev(int $v):string { $o=''; while ($v>=128) {$o.=chr(($v&127)|128);$v>>=7;} return $o.chr($v); }
function en(int $f,int $v):string {return ev($f*8).ev($v);}
function es(int $f,string $v):string {return ev($f*8+2).ev(strlen($v)).$v;}
function ez(int $v):int {return $v<0?-2*$v-1:2*$v;}
function ef(string $type,string $payload):string {
    $blob=en(2,strlen($payload)).es(3,gzcompress($payload));
    $header=es(1,$type).en(3,strlen($blob));
    return pack('N',strlen($header)).$header.$blob;
}
$strings='';
foreach (['','addr:city','Source city','contact:phone','555-0100','opening_hours','24/7','website','https://example.com','addr:street','Main St','addr:housenumber','42'] as $s) $strings.=es(1,$s);
$keys=ev(1).ev(3).ev(5).ev(7).ev(9).ev(11); $vals=ev(2).ev(4).ev(6).ev(8).ev(10).ev(12);
$node=en(1,ez(987654321)).es(2,$keys).es(3,$vals).en(8,ez(370000000)).en(9,ez(-1070000000));
$way=en(1,111).es(2,$keys).es(3,$vals);
$relation=en(1,222).es(2,$keys).es(3,$vals);
$dense=es(1,ev(ez(333))).es(8,ev(ez(370000000))).es(9,ev(ez(-1070000000))).es(10,ev(3).ev(4).ev(0));
$block=es(1,$strings).es(2,es(1,$node).es(3,$way).es(4,$relation).es(2,$dense));
$matched=iterator_to_array(llama_enrichment_block($block,['node'=>[987654321=>true,333=>true],'way'=>[111=>true],'relation'=>[222=>true]]),false);
$assert(count($matched)===4,'All OSM object types including dense nodes decoded');
$assert($matched[3]['tags']['contact:phone']==='555-0100','Dense node tags retained');
$assert(llama_enrichment_values(['website'=>'javascript:alert(1)'])===[],'Unsafe URL excluded');
$header=ef('OSMHeader',es(4,'OsmSchema-V0.6').es(4,'DenseNodes').en(32,time()-60));
$file=$header.ef('OSMData',$block);
$fetch=static fn($region,$offset,$length,$validator)=>['data'=>substr($file,$offset,$length),'size'=>strlen($file),'validator'=>'etag:"fixture"'];
$first=llama_enrichment_step($db,'colorado',$fetch);
$assert($first['matches']===0,'Header checkpoint');
$changed=static fn($region,$offset,$length,$validator)=>['data'=>substr($file,$offset,$length),'size'=>strlen($file),'validator'=>'etag:"changed"'];
try { llama_enrichment_step($db,'colorado',$changed); throw new LogicException('Changed source accepted'); }
catch (RuntimeException $e) { $assert(str_contains($e->getMessage(),'changed'),'Changed source rejected'); }
$second=llama_enrichment_step($db,'colorado',$fetch);
$assert($second['matches']===1 && $second['percent']===100,'Exact identity scan complete');
$row=$db->query('SELECT * FROM resources WHERE id='.$id)->fetch();
$assert($row['city']==='Existing city' && $row['street_address']==='42 Main St' && $row['phone']==='555-0100' && $row['website_url']==='https://example.com','Only blank contact fields filled');
$assert($row['hours_mode']==='24_hours' && $row['verified_at']===null,'Hours filled without verification');
$assert(llama_enrichment_step($db,'colorado',$fetch)['done']===true,'Completed state resumes without rescanning');
echo "PASS: exact PBF identities, safe autofill, source version protection and resumable completion.\n";


// Offline city repair: exercise the real worker, persistence and cursor.
require_once dirname(__DIR__,2).'/app/resource-address-enrichment.php';
$db->exec(file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261128_resource_address_enrichment.sql'));
$db->exec("DELETE FROM resource_address_enrichment; DELETE FROM resource_address_daily_usage");
$fixtureStart=(int)$db->query("SELECT COALESCE(MAX(id),0) FROM resources")->fetchColumn();
$db->exec("INSERT INTO resources (resource_type,name,slug,latitude,longitude,state_region,country_code,street_address,postal_code,city,hours_mode)
    VALUES ('water','Offline fixture A','offline-fixture-a',36,-112,'Arizona','US','Existing road','86052',NULL,'unknown'),
    ('water','Offline fixture B','offline-fixture-b',36.1,-112,'Arizona','US','Other road',NULL,NULL,'unknown'),
    ('water','Offline fixture C','offline-fixture-c',36.2,-112,'Arizona','US','Third road','86052','Keep city','unknown'),
    ('water','Offline fixture D','offline-fixture-d',36.3,-112,'Arizona','US',NULL,NULL,NULL,'unknown'),
    ('water','Offline fixture E','offline-fixture-e',36.4,-112,'Arizona','US',NULL,'59930',NULL,'unknown')");
$ids=$db->query("SELECT id,slug FROM resources WHERE slug LIKE 'offline-fixture-%' ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
$ids=array_flip($ids);
$cache=$db->prepare("INSERT INTO resource_address_enrichment (resource_id,latitude,longitude,status,candidate,applied_fields) VALUES (?,36.1,-112,'partial',?,'{}')");
$cache->execute([$ids['offline-fixture-b'],json_encode(['fields'=>['state_region'=>'AZ','country_code'=>'US','postal_code'=>'85632'],'reason'=>'Country or state mismatch'])]);
$cacheExisting=$db->prepare("INSERT INTO resource_address_enrichment (resource_id,latitude,longitude,status,candidate,applied_fields) VALUES (?,36.2,-112,'partial',?,'{}')");
$cacheExisting->execute([$ids['offline-fixture-c'],json_encode(['fields'=>['state_region'=>'AZ','country_code'=>'US','county'=>'Coconino County','postal_code'=>'86052','street_address'=>'Wrong road'],'automatic'=>['street_address'=>'Wrong road']])]);
$first=llama_resource_address_step($db,'Arizona',$fixtureStart);
$assert($first['processed']===5 && $first['cities_saved']===2 && $first['zip_saved']===1 && $first['unresolved']===4 && $first['completed_addresses']===1 && $first['requests']===0,'Local worker reports actual cities and zero API requests: '.json_encode($first));
$read=$db->prepare('SELECT city,postal_code,street_address FROM resources WHERE id=?');
$read->execute([$ids['offline-fixture-a']]);$assert($read->fetch()===['city'=>'North Rim','postal_code'=>'86052','street_address'=>'Existing road'],'Real city saved without overwriting street');
$read->execute([$ids['offline-fixture-b']]);$assert($read->fetch()===['city'=>'San Simon','postal_code'=>'85632','street_address'=>'Other road'],'Cached ZIP and actual city saved');
$read->execute([$ids['offline-fixture-c']]);$kept=$read->fetch();$assert($kept['city']==='Keep city' && $kept['street_address']==='Third road','Existing city and street preserved');
$assert($db->query('SELECT county FROM resources WHERE id='.$ids['offline-fixture-c'])->fetchColumn()==='Coconino County','Existing city does not prevent missing county from being filled');
$read->execute([$ids['offline-fixture-d']]);$assert(trim((string)$read->fetch()['city'])==='','Unknown city remains blank');
$read->execute([$ids['offline-fixture-e']]);$assert(trim((string)$read->fetch()['city'])==='','Conflicting state stays blank');
$assert(llama_resource_address_step($db,'Arizona',$first['next_id'])['done']===true,'Cursor terminates with unresolved records');
$again=llama_resource_address_step($db,'Arizona',$fixtureStart);
$assert($again['processed']===4 && $again['cities_saved']===0 && $again['fields_saved']===0,'Rerun never overwrites completed cities');
$assert((int)$db->query('SELECT COALESCE(SUM(requests),0) FROM resource_address_daily_usage')->fetchColumn()===0,'No provider credits consumed');
$db->exec("DELETE e FROM resource_address_enrichment e JOIN resources r ON r.id=e.resource_id WHERE r.slug LIKE 'offline-fixture-%'");
$db->exec("DELETE FROM resources WHERE slug LIKE 'offline-fixture-%'");
echo "PASS: offline city completion writes real fields, preserves addresses, and terminates with zero provider credits.\n";


// Real coordinate from the reported Chemin-A-Haut State Park case. These
// are local settlement fixtures (not a live provider or postal boundary test).
$town=$db->prepare("INSERT INTO osm_nearest_services (region,osm_type,osm_id,service_type,name,latitude,longitude,snapshot_date) VALUES (?,'node',?,'town',?,?,?,UTC_DATE())");
$town->execute(['louisiana',987654331,'Bastrop',32.774960,-91.905768]);
$town->execute(['louisiana',987654332,'Mer Rouge',32.775135,-91.792626]);
$town->execute(['louisiana',987654333,'Bonita',32.92056,-91.675]);
$town->execute(['arkansas',987654334,'Wrong state fixture',32.9080841,-91.8463368]);
$lat=32.9080841;$lon=-91.8463368;
$context=['latitude'=>$lat,'longitude'=>$lon,'state_region'=>'Louisiana','country_code'=>'US','city'=>'','postal_code'=>'','county'=>'Morehouse Parish'];
$remote=static function (): never {throw new RuntimeException('External lookup must not run when local locality is available');};
$local=llama_location_resolve_city($db,$context,[],'',$remote);
$assert($local['fields']===['city'=>'Bastrop'] && $local['source']==='osm_locality','Coordinate-only local city ranks useful population center without claiming a ZIP: '.json_encode($local));
$editor=llama_location_address_with_city($db,['state_name'=>'Louisiana','country_code'=>'US','county'=>'Morehouse Parish','postal_code'=>'','city'=>''],$lat,$lon,$remote);
$assert($editor['city']==='Bastrop' && $editor['postal_code']==='' && $editor['city_lookup']==='osm_locality','Shared interactive resolver gives same Bastrop result, without network or invented ZIP');
$postal=llama_location_resolve_city($db,array_replace($context,['postal_code'=>'71261']),[],'',$remote);
$assert($postal['fields']===['city'=>'Mer Rouge'] && $postal['source']==='postal_reference','Explicit matching ZIP takes priority over proximity');
$assert(llama_location_resolve_city($db,array_replace($context,['postal_code'=>'86052']))['fields']===[],'Conflicting ZIP cannot fall back to an unrelated geographic city');
$assert(llama_location_resolve_city($db,array_replace($context,['country_code'=>'CA']))['fields']===[],'Foreign address cannot use US settlement reference');
$cursor=(int)$db->query("SELECT COALESCE(MAX(id),0) FROM resources")->fetchColumn();
$db->exec("INSERT INTO resources (resource_type,name,slug,latitude,longitude,state_region,country_code,county,hours_mode)
    VALUES ('water','Chemin-A-Haut coordinate fixture','chemin-coordinate-fixture',32.9080841,-91.8463368,'Louisiana','US','Morehouse Parish','unknown')");
$fixtureId=(int)$db->lastInsertId();
$batch=llama_resource_address_step($db,'Louisiana',$cursor);
$assert($batch['cities_saved']===1 && $batch['requests']===0,'Real bulk path writes coordinate-only city and uses no API requests');
$read->execute([$fixtureId]);$saved=$read->fetch();
$assert($saved['city']==='Bastrop' && trim((string)$saved['postal_code'])==='' && trim((string)$saved['street_address'])==='','Actual City field written without inventing address fields');
$history=json_decode($db->query('SELECT candidate FROM resource_address_enrichment WHERE resource_id='.$fixtureId)->fetchColumn(),true);
$assert($history['postal_city_v1']['source']==='osm_locality' && $history['postal_city_v1']['details']['distance_meters']>10000,'Geographic source and distance retained');
$assert(llama_resource_address_step($db,'Louisiana',$batch['next_id'])['done']===true,'Coordinate repair pass finishes');
$assert((int)$db->query('SELECT COALESCE(SUM(requests),0) FROM resource_address_daily_usage')->fetchColumn()===0,'No API usage charged by geographic repair');
$db->exec('DELETE FROM resource_address_enrichment WHERE resource_id='.$fixtureId);
$db->exec('DELETE FROM resources WHERE id='.$fixtureId);
$db->exec('DELETE FROM osm_nearest_services WHERE osm_id BETWEEN 987654331 AND 987654334');
echo "PASS: Bastrop coordinate fixture, shared editor and bulk resolver, state and ZIP guards, offline storage.\n";

// Historic archived publications stay in the ledger but are not enrichment work.
$db->exec("UPDATE resources SET is_active=0 WHERE id=".$id);
$db->exec("DELETE FROM osm_resource_enrichment_jobs WHERE region='colorado'");
$eligible=$db->query("SELECT COUNT(*) FROM osm_resource_publications p".LLAMA_ENRICHMENT_ACTIVE_JOIN." WHERE p.osm_id=987654321 AND p.disposition='published'")->fetchColumn();
$assert((int)$eligible===0,'Archived Resource excluded from active enrichment totals');
$assert((int)$db->query("SELECT COUNT(*) FROM osm_resource_publications WHERE osm_id=987654321 AND disposition='published'")->fetchColumn()===1,'Historical publication preserved');
$db->exec("UPDATE resources SET is_active=1 WHERE id=".$id);
$assert((int)$db->query("SELECT COUNT(*) FROM osm_resource_publications p".LLAMA_ENRICHMENT_ACTIVE_JOIN." WHERE p.osm_id=987654321")->fetchColumn()===1,'Active exact identity eligible');
echo "PASS: active enrichment scope preserves publication history.\n";

 // Completed snapshot processing uses local rows and persistent batch counters.
require_once dirname(__DIR__,2).'/app/osm-resource-processing.php';
foreach (['20261127_osm_browser_import.sql','20261214_osm_state_processing.sql'] as $migration) {
    $db->exec(file_get_contents(dirname(__DIR__,2).'/tools/migrations/'.$migration));
}
$db->exec("DELETE FROM osm_resource_processing_jobs WHERE region='alaska'; DELETE FROM osm_resource_import_jobs WHERE region='alaska'; DELETE FROM osm_nearest_services WHERE region='alaska'");
$db->exec("DELETE FROM osm_resource_publications WHERE osm_id BETWEEN 987654350 AND 987654354; DELETE FROM resources WHERE source_external_id IN ('node/987654350','node/987654351','node/987654352','way/987654353','node/987654354')");
$db->exec("INSERT INTO resources (resource_type,name,slug,latitude,longitude,city,state_region,source_provider,source_external_id,hours_mode)
    VALUES ('water','State processing fixture','state-processing-fixture',60,-150,'Keep city','Alaska','OpenStreetMap','node/987654350','unknown')");
$existing=(int)$db->lastInsertId();
$ledger=$db->prepare("INSERT INTO osm_resource_publications (osm_type,osm_id,region,source_snapshot,disposition,resource_id) VALUES ('node',987654350,'alaska',?,'published',?)");
$ledger->execute([json_encode(['latitude'=>60,'longitude'=>-150]),$existing]);
$date=gmdate('Y-m-d'); $batch=str_repeat('a',32);
$job=$db->prepare("INSERT INTO osm_resource_import_jobs (region,batch_id,status,snapshot_date,import_mode) VALUES ('alaska',?,'complete',?,'local')");
$job->execute([$batch,$date]);
$source=$db->prepare("INSERT INTO osm_nearest_services (region,osm_type,osm_id,service_type,name,latitude,longitude,snapshot_date,address_tags) VALUES ('alaska',?,?,?,?,?,?,?,?)");
foreach ([
    ['node',987654350,'water_fill','State processing fixture',60,-150,$date,['contact:phone'=>'555-0130','addr:city'=>'Do not replace']],
    ['node',987654351,'toilet','State processing public toilet',60.1,-150,$date,['amenity'=>'toilets','opening_hours'=>'24/7']],
    ['node',987654352,'toilet','State processing indoor toilet',60.2,-150,$date,['amenity'=>'toilets','indoor'=>'yes']],
    ['way',987654353,'toilet','Retained area fixture',60.3,-150,$date,['amenity'=>'toilets']],
    ['node',987654354,'toilet','Stale point fixture',60.4,-150,'2000-01-01',['amenity'=>'toilets']],
] as $row) {
    $row[7]=json_encode($row[7]); $source->execute($row);
}
$first=llama_osm_processing_step($db,'alaska',42);
$assert(!$first['done'] && $first['processing']['phase']==='publish' && (int)$first['processing']['reconciled']===1 && (int)$first['processing']['updated_resources']===1,'Existing exact identity matched and updated once');
$second=llama_osm_processing_step($db,'alaska',42);
$assert(!$second['done'] && (int)$second['processing']['published']===1 && (int)$second['processing']['held']===1,'Only current eligible points published, indoor fixture held');
$last=llama_osm_processing_step($db,'alaska',42);
$assert($last['done'] && $last['processing']['phase']==='complete','Persisted processing reaches completion');
$assert(llama_osm_processing_step($db,'alaska',42)['processing']===$last['processing'],'Completed batch is idempotent');
$saved=$db->query('SELECT city,phone FROM resources WHERE id='.$existing)->fetch();
$assert($saved===['city'=>'Keep city','phone'=>'555-0130'],'Manual city preserved, source phone saved');
$assert((int)$db->query("SELECT COUNT(*) FROM osm_resource_publications WHERE osm_id IN (987654353,987654354)")->fetchColumn()===0,'Retained areas and stale points not published');
$db->exec("UPDATE osm_resource_import_jobs SET batch_id='bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',status='queued' WHERE region='alaska'");
$assert(llama_osm_processing_step($db,'alaska',42)['waiting']===true,'Queued refresh cannot process an old snapshot');
$db->exec("UPDATE osm_resource_import_jobs SET status='complete' WHERE region='alaska'");
$reset=llama_osm_processing_step($db,'alaska',42);
$assert((int)$reset['processing']['published']===0 && (int)$reset['processing']['reconciled']===2,'New import batch resets counters and matches existing publications');
echo "PASS: automatic state processing, persisted counters, safe resume, current snapshot and manual-field protection.\n";

foreach (['20261213_osm_full_state_queue.sql','20261215_osm_import_requester.sql'] as $migration)
    $db->exec(file_get_contents(dirname(__DIR__,2).'/tools/migrations/'.$migration));
$fullBatch=str_repeat('c',32);
$db->prepare("UPDATE osm_resource_import_jobs SET batch_id=?,import_mode='full',status='complete',requested_by=NULL WHERE region='alaska'")->execute([$fullBatch]);
$assert(llama_osm_processing_pending_full($db)===null,'Legacy completed full job cannot trigger unauthorized automatic publication');
$db->exec("UPDATE osm_resource_import_jobs SET requested_by=42 WHERE region='alaska'");
$pendingFull=llama_osm_processing_pending_full($db);
$assert($pendingFull && $pendingFull['region']==='alaska' && $pendingFull['batch_id']===$fullBatch,'Server finds authorized completed snapshot');
$assert(llama_osm_processing_step($db,'alaska',42,str_repeat('d',32))['superseded']===true,'Superseded server request cannot touch a replacement batch');
$firstFull=llama_osm_processing_run_full($db,$pendingFull,1);
$assert(!$firstFull['done'] && $firstFull['processing']['phase']==='publish','Server processing stops at a saved bounded checkpoint');
$assert(llama_osm_processing_pending_full($db)['batch_id']===$fullBatch,'Next worker run resumes same authorized batch');
$finishedFull=llama_osm_processing_run_full($db,$pendingFull,4);
$assert($finishedFull['done'] && (int)$finishedFull['processing']['published']===1,'Full worker publishes current area records without browser or another download');
$assert(llama_osm_processing_pending_full($db)===null,'Completed processing no longer selected by worker');
$assert((int)$db->query("SELECT COUNT(*) FROM osm_resource_publications WHERE osm_id=987654354")->fetchColumn()===0,'Stale point excluded even during full processing');
echo "PASS: authorized server-side state processing, bounded resume, superseded-batch protection and current area publication.\n";

require_once dirname(__DIR__,2).'/app/osm-state-statistics.php';
$metrics=llama_osm_state_metrics($db,'alaska');
$assert($metrics['source']===5 && $metrics['published']===3 && $metrics['held']===1,'State totals distinguish source identities, published and held');
$assert($metrics['reconciled']===2 && $metrics['updated']>=0,'Metrics read current batch counters');
$db->beginTransaction();
$source->execute(['node',987654350,'potable_water','Same feature',60,-150,$date,json_encode([])]);
$assert(llama_osm_state_snapshot($db,'alaska')['source_records']==5,'Multiple services count as one source record');
$db->prepare("UPDATE resources SET is_active=0 WHERE id=?")->execute([$existing]);
$metrics=llama_osm_state_metrics($db,'alaska');
$assert($metrics['published']===2 && $metrics['archived']===1 && $metrics['missing']===0,'Inactive Resource counts as archived, not deleted');
$db->prepare('DELETE FROM resource_services WHERE resource_id=?')->execute([$existing]);
$db->prepare('DELETE FROM resources WHERE id=?')->execute([$existing]);
$metrics=llama_osm_state_metrics($db,'alaska');
$assert($metrics['archived']===0 && $metrics['missing']===1,'Missing linked publication distinguished from inactive record');
$db->rollBack();
$assert(llama_osm_state_progress(['status'=>'queued'],null,true)['percent']===null,'Queued job has no invented percentage');
$assert(llama_osm_state_progress(['status'=>'importing','import_mode'=>'browser','source_bytes'=>1000,'source_offset'=>250],null,true)['percent']===25,'Browser progress uses source bytes');
$assert(llama_osm_state_progress(['status'=>'importing','import_mode'=>'full','expected_rows'=>80,'received_rows'=>20],null,true)['percent']===25,'Server import progress uses received rows');
$assert(llama_osm_state_progress(['status'=>'complete'],['phase'=>'publish'],true)['percent']===null,'Finished download does not mean completed pipeline');
$assert(llama_osm_state_progress(['status'=>'complete'],['phase'=>'complete'],true)['percent']===100,'Completed processing reports 100 percent');
echo "PASS: selected-state totals, missing-record detection and honest pipeline progress.\n";
$queued=['status'=>'queued','import_mode'=>'full','requested_by'=>42,'message'=>'Downloading state extract locally'];
$assert(llama_osm_overview_stage($queued,null,true,true,false)['group']==='queued','Queued row never claims active extraction without worker evidence');
$assert(llama_osm_overview_stage($queued,null,true,true,true)['stage']==='Downloading','Active worker identifies downloading even before source rows arrive');
$saved=['status'=>'complete','import_mode'=>'full','requested_by'=>42];
$assert(llama_osm_overview_stage($saved,null,true,true,false)['stage']==='Waiting to reconcile','Saved source is not completed publication');
$assert(llama_osm_overview_stage($saved,['phase'=>'publish'],true,true,false)['stage']==='Waiting to publish','Publication waiting behind another state is not marked active');
$assert(llama_osm_overview_stage($saved,['phase'=>'publish'],true,true,true)['stage']==='Publishing eligible Resources','Active publication gets its real stage');
$assert(llama_osm_overview_stage($saved,null,false,true,false)['group']==='attention','Missing processing setup is visible');
$assert(llama_osm_overview_stage($saved,null,true,false,false)['group']==='attention','Missing requester migration is visible');
$assert(llama_osm_overview_stage($saved,['phase'=>'complete'],true,true,false)['group']==='complete','Completion requires matching completed processing');
$assert(llama_osm_overview_worker_region(['state'=>'working','message'=>'Processing Idaho.'],true)==='idaho','Worker heartbeat identifies one state');
$assert(llama_osm_overview_worker_region(['state'=>'working','message'=>'Processing Idaho.'],false)===null,'Exited worker cannot look active');
$overview=llama_osm_state_overview($db);
$assert(count($overview['rows'])===count(llama_osm_resource_states()),'Overview lists every state');
$assert($overview['rows']['alaska']['group']==='complete' && $overview['rows']['alaska']['published']===llama_osm_state_publication_totals($db,'alaska')['published'],'Overview reflects actual completed publication and ledger totals');
echo "PASS: state queue overview distinguishes active, waiting, blocked and completed jobs.\n";


require_once dirname(__DIR__,2).'/app/resource-reconcile-jobs.php';
$db->exec(file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261215_resource_reconcile_jobs.sql'));
$db->exec("DELETE FROM resource_reconcile_jobs WHERE region='alaska'");
$ids=$db->query("SELECT r.id FROM resources r JOIN osm_resource_publications p ON p.resource_id=r.id WHERE p.region='alaska' AND r.is_active=1 AND r.parent_place_id IS NULL AND p.disposition='published'")->fetchAll(PDO::FETCH_COLUMN);
$assert(count($ids)===3,'Reconciliation scope includes published active Resources only');
foreach ($ids as $rid) $db->prepare('UPDATE resources SET verified_at=UTC_TIMESTAMP() WHERE id=?')->execute([$rid]);
$run=str_repeat('e',32);
$reconciled=llama_reconcile_job_step($db,'alaska',42,true,$run);
for ($attempt=0;$attempt<5 && $reconciled['job']['status']!=='complete';$attempt++) $reconciled=llama_reconcile_job_step($db,'alaska',42,false,$run);
$assert($reconciled['job']['status']==='complete' && (int)$reconciled['job']['checked']===3 && (int)$reconciled['job']['updated']===0,'Verified Resources checked but never changed');
$replayed=llama_reconcile_job_step($db,'alaska',42,true,$run);
$assert($replayed['job']===$reconciled['job'],'Lost start response cannot reset completed reconciliation');
foreach ($ids as $rid) $db->prepare('UPDATE resources SET verified_at=NULL WHERE id=?')->execute([$rid]);
$db->exec("DELETE FROM resource_reconcile_jobs WHERE region='alaska'");
echo "PASS: persistent state reconciliation and retry-safe checkpoint.\\n";

 // Exercise existing public-map records, not merely the new-publication classifier.
$venueIds=[];
$venueSource=$db->prepare("INSERT INTO osm_nearest_services (region,osm_type,osm_id,service_type,name,latitude,longitude,snapshot_date,address_tags) VALUES ('delaware','node',?,'toilet',?,?,?,?,?)");
$venueLedger=$db->prepare("INSERT INTO osm_resource_publications (osm_type,osm_id,region,source_snapshot,disposition,resource_id) VALUES ('node',?,'delaware',?,'published',?)");
foreach ([
    ['operator'=>'Example Hotel','addr:street'=>'Test Road'],
    ['llama:context:kind'=>'airport','llama:context:id'=>'way/987654381'],
    ['llama:context:kind'=>'campus','llama:context:id'=>'way/987654382','access'=>'yes'],
    ['llama:context:kind'=>'theme_park','llama:context:id'=>'way/987654382'],
] as $i=>$venueTags) {
    $osm=987654380+$i;
    $candidate=['region'=>'delaware','osm_type'=>'node','osm_id'=>$osm,'name'=>'Public restroom','latitude'=>39.1+$i/1000,'longitude'=>-75.5,'snapshot_date'=>$date,'services'=>['toilet'],'address_tags'=>$i===2?['access'=>'yes']:[]];
    $rid=llama_osm_publication_create($db,$candidate,42);
    $venueIds[]=$rid;
    $venueLedger->execute([$osm,json_encode(llama_osm_publication_baseline($candidate),JSON_THROW_ON_ERROR),$rid]);
    $venueSource->execute([$osm,$candidate['name'],$candidate['latitude'],$candidate['longitude'],$date,json_encode($venueTags)]);
}
$db->prepare("UPDATE resources SET name='Public restroom A - Test Road',slug='public-restroom-a-test-road' WHERE id=?")->execute([$venueIds[0]]);
$db->prepare('UPDATE resources SET verified_at=UTC_TIMESTAMP() WHERE id=?')->execute([$venueIds[3]]);
$venueRun=str_repeat('a',32);
$venueResult=llama_reconcile_job_step($db,'delaware',42,true,$venueRun);
for ($i=0;$i<10 && $venueResult['job']['status']!=='complete';$i++) $venueResult=llama_reconcile_job_step($db,'delaware',42,false,$venueRun);
$assert($venueResult['job']['status']==='complete' && (int)$venueResult['job']['updated']===3,'Existing hotel, airport and source-public campus fixtures archived by real reconciliation: '.json_encode($venueResult));
$activeStmt=$db->prepare('SELECT is_active FROM resources WHERE id=?');
foreach ($venueIds as $i=>$rid) {
    $activeStmt->execute([$rid]);
    $assert((int)$activeStmt->fetchColumn()===($i===3?1:0),'Venue cleanup actually removes public-map eligibility and preserves verified records');
}
echo "PASS: existing venue cleanup after automatic renaming, source-derived public access, and verification protection.\n";

$db->exec(file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261213_resource_address_batch.sql'));
$db->beginTransaction();
try {
    $states=['massachusetts'=>'Massachusetts','maine'=>'Maine','vermont'=>'Vermont','alaska'=>'Alaska','delaware'=>'Delaware'];
    $db->exec("DELETE FROM resource_reconcile_jobs WHERE region IN ('massachusetts','maine','vermont','alaska','delaware')");
    $job=$db->prepare("INSERT INTO resource_reconcile_jobs (region,run_id,through_id,total,checked,status,updated_at) VALUES (?,?,100,10,10,?,?)");
    foreach ([
        ['massachusetts','complete','2026-12-28 13:00:00'],
        ['maine','complete','2026-12-28 15:00:00'],
        ['vermont','running','2026-12-28 15:00:00'],
    ] as [$region,$status,$when]) $job->execute([$region,str_repeat('f',32),$status,$when]);
    $batch=$db->prepare('INSERT INTO resource_address_batch_jobs (status,inputs,updated_at) VALUES (?,?,?)');
    foreach ([
        ['complete',[['id'=>1,'state_region'=>'Massachusetts'],['id'=>2,'state_region'=>'Massachusetts']],'2026-12-28 14:00:00'],
        ['complete',[['id'=>3,'state_region'=>'Maine']],'2026-12-28 14:00:00'],
        ['pending',[['id'=>4,'state_region'=>'Alaska']],'2026-12-28 16:00:00'],
        ['complete',[['id'=>5,'state_region'=>'Maine'],['id'=>6,'state_region'=>'Delaware']],'2026-12-28 16:00:00'],
        ['complete',[['id'=>7,'state_region'=>'Maine'],['id'=>8]],'2026-12-28 17:00:00'],
    ] as [$status,$inputs,$when]) $batch->execute([$status,json_encode($inputs,JSON_THROW_ON_ERROR),$when]);
    $markers=llama_reconcile_state_markers($db,$states);
    $assert($markers['massachusetts']['label']==='Address batch saved · reconcile next','Newer address repair invalidates previous reconcile marker');
    $assert($markers['maine']['label']==='✓ Reconciled after address repair','Completed reconcile after repair is identified; mixed/legacy jobs ignored');
    $assert($markers['vermont']['label']==='Reconciliation in progress','Existing run is indicated');
    $assert($markers['alaska']['label']==='Address repair pending','Pending address repair is indicated');
    $assert($markers['delaware']['label']==='Not reconciled','Unstarted state is indicated without guessing legacy batch scope');
    $db->exec("UPDATE resource_reconcile_jobs SET updated_at='2026-12-28 15:00:00' WHERE region='massachusetts'");
    $assert(llama_reconcile_state_markers($db,$states)['massachusetts']['label']==='✓ Reconciled after address repair','Marker follows newly completed reconciliation');
} finally { $db->rollBack(); }
echo "PASS: state dropdown markers persist, separate address repair, and flag reconciliation after new address results.\n";
