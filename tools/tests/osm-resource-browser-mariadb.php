<?php
declare(strict_types=1);
$dsn=(string)getenv('LLAMA_OSM_TEST_DSN');
if (!preg_match('/(?:^|;)dbname=llama_osm_import_test(?:;|$)/',$dsn)) throw new RuntimeException('Disposable test DB required.');
require_once dirname(__DIR__,2) . '/app/osm-resource-browser.php';
$db=new PDO($dsn,(string)getenv('LLAMA_OSM_TEST_USER'),(string)getenv('LLAMA_OSM_TEST_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
$assert=static function(bool $ok,string $message):void { if (!$ok) throw new RuntimeException('FAIL: '.$message); };
$root=dirname(__DIR__,2);
foreach ([
    [['amenity'=>'water_point'],['potable_water','water_fill']],
    [['man_made'=>'water_tap'],['water_fill']],
    [['man_made'=>'water_tap','drinking_water'=>'no'],['water_fill']],
    [['amenity'=>'drinking_water','fountain'=>'bottle_refill'],['bottle_refill','potable_water']],
    [['amenity'=>'drinking_water','man_made'=>'drinking_fountain'],['potable_water']],
    [['amenity'=>'waste_disposal'],['trash']],
    [['amenity'=>'waste_disposal','access'=>'yes','waste'=>'household'],['public_trash','trash']],
    [['amenity'=>'waste_disposal','access'=>'yes','waste'=>'trash','not:waste'=>'household'],['trash']],
    [['amenity'=>'waste_disposal','access'=>'private','waste'=>'household'],['trash']],
] as [$tags,$expected]) $assert(llama_pbf_services($tags)===$expected,'Water and public trash classification: '.json_encode($tags));
foreach (['20261127_osm_nearest_services.sql','20261127_osm_resource_import.sql','20261127_osm_browser_import.sql','20261213_osm_address_tags.sql'] as $migration) {
    $db->exec(file_get_contents($root.'/tools/migrations/'.$migration));
}
$db->exec('DELETE FROM osm_resource_import_stage; DELETE FROM osm_resource_import_jobs; DELETE FROM osm_nearest_services');
function v(int $value):string {
    $out='';
    while ($value>=128) { $out.=chr(($value&127)|128); $value>>=7; }
    return $out.chr($value);
}
function n(int $field,int $value):string { return v($field*8).v($value); }
function s(int $field,string $value):string { return v($field*8+2).v(strlen($value)).$value; }
function zz(int $value):int { return $value<0 ? -2*$value-1 : 2*$value; }
function frame(string $type,string $payload):string {
    $blob=n(2,strlen($payload)).s(3,gzcompress($payload));
    $header=s(1,$type).n(3,strlen($blob));
    return pack('N',strlen($header)).$header.$blob;
}
$stamp=time()-3600;
$date=gmdate('Y-m-d',$stamp);
$old=gmdate('Y-m-d',$stamp-86400);
$header=frame('OSMHeader',s(4,'OsmSchema-V0.6').s(4,'DenseNodes').n(32,$stamp));
$strings=s(1,'').s(1,'amenity').s(1,'drinking_water').s(1,'name').s(1,'Example Water').s(1,'access').s(1,'private').s(1,'addr:street').s(1,'Main St').s(1,'addr:postcode').s(1,'81301');
$ids=$lats=$lons=$pairs='';
for ($i=1;$i<=502;$i++) {
    $ids.=v(zz(1));
    $lats.=v(zz($i===1?371000000:1));
    $lons.=v(zz($i===1?-1071000000:1));
    $pairs.=v(1).v(2).v(3).v(4).($i===502?v(5).v(6):'').($i===1?v(7).v(8).v(9).v(10):'').v(0);
}
$dense=s(1,$ids).s(8,$lats).s(9,$lons).s(10,$pairs);
$data=frame('OSMData',s(1,$strings).s(2,s(2,$dense)));
$file=$header.$data;
// An older 100-row cursor can be resumed with the larger batch size.
$oldSlice=llama_osm_browser_slice($data,strlen($header),strlen($file),0,100);
$assert($oldSlice['rows'][0]['address_tags']===['addr:street'=>'Main St','addr:postcode'=>'81301','name'=>'Example Water','amenity'=>'drinking_water'],'Browser PBF decoder retains address tags');
$assert(count($oldSlice['rows'])===100 && $oldSlice['row_offset']===100,'Old browser cursor remains compatible');
$newSlice=llama_osm_browser_slice($data,strlen($header),strlen($file),100);
$assert(count($newSlice['rows'])===402 && $newSlice['offset']===strlen($file),'Larger batch resumes without duplicate records');
$assert($newSlice['rows'][0]['osm_id']===101,'No skipped or duplicated record at old checkpoint');
$assert(!llama_pbf_block_may_match(['','highway','residential','name','Main Street']),'Ignore irrelevant blocks');
foreach ([
    ['','amenity','drinking_water'], ['','shop','laundry'], ['','place','town'],
    ['','healthcare','hospital'], ['','fuel:propane','yes'], ['','propane','yes'],
    ['','drinking_water','yes'], ['','shop','convenience','alcohol','yes'],
] as $table) $assert(llama_pbf_block_may_match($table),'No supported service lost by block prefilter');

$fetch=static fn($region,$offset,$length,$validator)=>['data'=>substr($file,$offset,$length),'size'=>strlen($file),'validator'=>'etag:"fixture"'];
$insert=$db->prepare('INSERT INTO osm_nearest_services (region,osm_type,osm_id,service_type,name,latitude,longitude,snapshot_date) VALUES (?,?,?,?,?,?,?,?)');
$insert->execute(['colorado','node',800,'fuel','Old point',37,-107,$old]);
$insert->execute(['colorado','way',900,'fuel','Old mapped area',37,-107,$old]);
$assert(llama_osm_resource_queue($db,['colorado'])===['colorado'],'Admin action queues without credentials');
$live=static fn()=> $db->query("SELECT name FROM osm_nearest_services WHERE region='colorado' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$db->exec("UPDATE osm_resource_import_jobs SET updated_at=UTC_TIMESTAMP()+INTERVAL 2 SECOND WHERE region='colorado'");
try {
    llama_osm_browser_step($db,$fetch,50000);
    throw new LogicException('Cooldown not enforced');
} catch (LlamaOsmBrowserRetry $e) {}
$r=llama_osm_browser_step($db,$fetch,50000,false);
$assert($r['job']['status']==='importing' && $r['job']['offset']===strlen($header),'First step reads header only');
$r=llama_osm_browser_step($db,$fetch,50000,false);
$assert($r['job']['rows']===500 && $r['job']['offset']===strlen($header),'Exactly 500 rows; same-block checkpoint saved');
$assert($live()===['Old mapped area','Old point'],'Live snapshot untouched during staging');
$r=llama_osm_browser_step($db,$fetch,50000,false);
$assert($r['job']['rows']===502 && $r['job']['offset']===strlen($file),'Resume within block; private point retained for access classification');
$r=llama_osm_browser_step($db,$fetch,50000,false);
$assert($r['job']['status']==='complete' && count($live())===503,'Atomic point refresh preserves mapped area');
$assert(json_decode($db->query("SELECT address_tags FROM osm_nearest_services WHERE region='colorado' AND osm_id=1 AND osm_type='node'")->fetchColumn(),true)===['addr:street'=>'Main St','addr:postcode'=>'81301','name'=>'Example Water','amenity'=>'drinking_water'],'Browser import saves retained address tags');
$assert($db->query("SELECT name FROM osm_nearest_services WHERE osm_type='way'")->fetchColumn()==='Old mapped area','Old area retained');
$assert((int)$db->query("SELECT COUNT(*) FROM osm_nearest_services WHERE osm_type='node' AND name='Example Water'")->fetchColumn()===502,'All point identities imported');
$assert(llama_osm_browser_step($db,$fetch,50000,false)['done']===true,'Queue drained');
llama_osm_resource_queue($db,['colorado']);
llama_osm_browser_step($db,$fetch,50000,false);
$changed=static fn($region,$offset,$length,$validator)=>['data'=>substr($file,$offset,$length),'size'=>strlen($file),'validator'=>'etag:"changed"'];
try { llama_osm_browser_step($db,$changed,50000,false); throw new LogicException('Changed source accepted'); }
catch (RuntimeException $e) { $assert(str_contains($e->getMessage(),'changed'),'Changed source rejected'); }
$assert(count($live())===503,'Changed file preserves previous snapshot');
$assert(llama_osm_resource_inventory($db)['colorado']['job']['status']==='error','Changed snapshot can be restarted');
$assert(llama_pbf_services(['amenity'=>'sanitary_dump_station'])===['dump_station'],'Dump station');
$assert(llama_pbf_services(['shop'=>'laundry','self_service'=>'no'])===[],'Non-self-service laundry exclusion');
$assert(llama_pbf_services(['amenity'=>'fuel','fuel:propane'=>'yes'])===['fuel','propane'],'Multiple tagged services');
llama_osm_resource_queue($db,['alaska','arizona']);
$assert(llama_osm_browser_job($db,'arizona')['region']==='arizona','Scoped browser worker selects requested state only');
$assert(llama_osm_browser_job($db,'hawaii')===null,'Scoped worker never falls through to another state');
$assert(llama_osm_browser_step($db,$fetch,50000,false,'hawaii')['done']===true,'Empty scoped queue returns done without processing another state');
$assert(!llama_osm_resource_full_queue_ready($db),'Old enum does not enable full queue');
$db->exec(file_get_contents($root.'/tools/migrations/20261213_osm_full_state_queue.sql'));
$assert(llama_osm_resource_full_queue_ready($db),'Full job mode available after migration');
$assert(llama_osm_resource_queue($db,['colorado'],false,true)===['colorado'],'Full queue accepts completed or failed state');
$assert(llama_osm_browser_job($db,'colorado')===null,'Browser cannot select a full queued job');
$assert(llama_osm_browser_step($db,$fetch,50000,false,'colorado')['done']===true,'Scoped browser step cannot consume a full job');
$assert(llama_osm_resource_queue($db,['colorado'],true)===[],'Point-only restart cannot downgrade active full job');
$assert(llama_osm_resource_inventory($db)['colorado']['job']['import_mode']==='full','Full mode remains durable');
$assert(llama_osm_resource_queue($db,['alaska'],false,true)===[],'Full queue does not supersede active point import');
$assert(llama_osm_browser_job($db,'arizona')['region']==='arizona','Normal browser queue remains usable');
$db->exec("UPDATE osm_resource_import_jobs SET status='complete' WHERE region='colorado'");
$assert(llama_osm_resource_queue($db,['colorado'])===['colorado'],'Ordinary refresh allowed after full job completes');
$assert(llama_osm_browser_job($db,'colorado')!==null,'Ordinary refresh is browser eligible');
echo "PASS: browser SQL queue, full-worker reservation, bounded row cursor, staged refresh, preservation of mapped areas, source-version protection.\n";

$limited=llama_osm_browser_transient_error(429,0,'90');
$assert($limited instanceof LlamaOsmBrowserRetry && $limited->retryAfter===90 && str_contains($limited->getMessage(),'429'),'Respect provider rate limit delay');
$assert(llama_osm_browser_transient_error(503,0)->retryAfter===5,'Server errors retry');
$assert(str_contains(llama_osm_browser_transient_error(0,28)->getMessage(),'timed out'),'Timeout diagnosed');
$assert(str_contains(llama_osm_browser_transient_error(0,6)->getMessage(),'DNS'),'DNS failure diagnosed');
$assert(llama_osm_browser_transient_error(206,0)===null,'Valid partial response not retried');
echo "PASS: state source retry diagnostics.\n";

$now=strtotime('2026-12-15T12:00:00Z');
$assert(llama_osm_resource_worker_available(['state'=>'ready','at'=>'2026-12-15T11:59:00Z'],$now),'Recent worker heartbeat accepted');
$assert(!llama_osm_resource_worker_available(['state'=>'ready','at'=>'2026-12-15T11:00:00Z'],$now),'Stale worker heartbeat not mistaken for availability');
$assert(!llama_osm_resource_worker_available(['state'=>'blocked','at'=>'2026-12-15T11:59:00Z'],$now),'Blocked worker not treated as ready');
$assert(llama_osm_resource_preferred_mode(true,true,null)==='full','Ready server makes full import the default');
$assert(llama_osm_resource_preferred_mode(true,false,null)==='browser','No active worker falls back to browser');
$assert(llama_osm_resource_preferred_mode(true,false,['import_mode'=>'full','status'=>'complete'])==='full','Existing full state never silently downgrades');
$assert(llama_osm_resource_preferred_mode(true,true,['import_mode'=>'browser','status'=>'importing'])==='browser','Active browser job stays in its mode');
$assert(llama_osm_resource_job_route(null)==='missing','No job is not a completed download');
$assert(llama_osm_resource_job_route(['status'=>'queued','import_mode'=>'full'])==='server','Full queue waits for server');
$assert(llama_osm_resource_job_route(['status'=>'importing','import_mode'=>'local'])==='server','Active local job waits for worker');
$assert(llama_osm_resource_job_route(['status'=>'queued','import_mode'=>'browser'])==='browser','Explicit browser job uses bounded web step');
$assert(llama_osm_resource_job_route(['status'=>'complete','import_mode'=>'full'])==='complete','Completed server download advances to saved processing');
$assert(llama_osm_resource_job_route(['status'=>'error','import_mode'=>'full'])==='failed','Failed full download is never reported as complete');
$filters=llama_osm_resource_full_filters(true);
foreach (['nwr/man_made=water_tap','nwr/water_point=yes','nwr/waterway=water_point','nwr/fountain=bottle_refill','nwr/drinking_water:refill=yes','nwr/landuse=landfill','wr/amenity=university,college,school,kindergarten,hospital','wr/landuse=university,school','wr/building=university,college,school,kindergarten,mall,hospital,stadium','wr/shop=mall','wr/leisure=stadium,water_park','wr/tourism=camp_site,caravan_site'] as $filter)
    $assert(in_array($filter,$filters,true),'Full worker keeps required source features: '.$filter);
$db->exec(file_get_contents($root.'/tools/migrations/20261215_osm_import_requester.sql'));
$assert(llama_osm_resource_queue($db,['arizona'],false,true,42,false,true)===['arizona'],'Still-queued legacy point job can become full');
$job=llama_osm_resource_inventory($db)['arizona']['job'];
$assert($job['import_mode']==='full' && (int)$job['requested_by']===42,'Full job stores authorization');
$assert(llama_osm_resource_queue($db,['arizona'],false,false,42,true,true)===[],'Queued full job cannot be downgraded');
$assert(llama_osm_resource_queue($db,['hawaii'],false,false,42,true)===['hawaii'],'Explicit browser queue supported');
$db->exec("UPDATE osm_resource_import_jobs SET status='importing' WHERE region='hawaii'");
$assert(llama_osm_resource_queue($db,['hawaii'],false,true,42,false,true)===[],'Concurrent queue upgrade cannot restart importing state');
$assert(llama_osm_resource_inventory($db)['hawaii']['job']['import_mode']==='browser','Active browser cursor protected');
$db->exec("UPDATE osm_resource_import_jobs SET requested_by=NULL,import_mode='local' WHERE region='arizona'; DELETE FROM osm_resource_import_jobs WHERE region='hawaii'");
echo "PASS: unified state routing, worker heartbeat, filter coverage, requester persistence and queue-mode protection.\n";
