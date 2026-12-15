<?php
declare(strict_types=1);
$dsn=(string)getenv('LLAMA_OSM_TEST_DSN');
if (!preg_match('/(?:^|;)dbname=llama_osm_import_test(?:;|$)/',$dsn)) throw new RuntimeException('Disposable test database required.');
require_once dirname(__DIR__,2).'/app/resource-address-batch.php';
$db=new PDO($dsn,(string)getenv('LLAMA_OSM_TEST_USER'),(string)getenv('LLAMA_OSM_TEST_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
$assert=static function(bool $ok,string $message):void {if (!$ok) throw new RuntimeException('FAIL: '.$message);};
$db->exec(file_get_contents(dirname(__DIR__,2).'/tools/migrations/20261213_resource_address_batch.sql'));
$db->exec('DELETE FROM resource_address_batch_jobs; DELETE FROM resource_address_daily_usage');
$put=$db->prepare("INSERT INTO resources (resource_type,name,slug,latitude,longitude,state_region,city,street_address,country_code,source_provider,source_external_id,hours_mode,manual_address_fields)
    VALUES ('water',?,?,20.915127,-156.384577,'Hawaii',?,?, 'US','OpenStreetMap',?,'unknown',?)");
$ids=[];
for ($i=0;$i<6;$i++) {
    $put->execute(['Pilot fixture '.$i,'batch-pilot-'.$i,'Wrong city',$i===1?'18 Main Street, Suite 200':null,$i===0?'node/568280299':'node/'.(990001+$i),$i===2?'["city"]':null]);
    $ids[]=(int)$db->lastInsertId();
}
$payload=null;$calls=0;
$transport=static function(?array $body,?string $id) use (&$payload,&$calls,$assert):array {
    ++$calls;
    if ($body!==null) {
        $payload=$body;
        $assert($body['api']==='/v1/geocode/reverse' && $body['priority']===0.5 && count($body['inputs'])===5,'Actual provider batch, five coordinates, discounted priority');
        $assert($body['params']===['format'=>'json','lang'=>'en','limit'=>1],'Same reverse geocoding parameters as editor');
        return ['http'=>202,'data'=>['id'=>'fixture-batch-id','status'=>'pending']];
    }
    $assert($id==='fixture-batch-id','Resumes original provider job');
    $results=[];
    foreach (array_reverse($payload['inputs']) as $entry) $results[]=['id'=>$entry['id'],'result'=>['results'=>[[
        'lat'=>20.915127,'lon'=>-156.384577,'distance'=>10,'result_type'=>'building',
        'housenumber'=>'42','street'=>'Hana Highway','city'=>'Paia','county'=>'Maui County',
        'state'=>'Hawaii','state_code'=>'HI','postcode'=>'96779','country'=>'United States','country_code'=>'us',
    ]]]];
    return ['http'=>200,'data'=>['id'=>$id,'results'=>$results]];
};
$first=llama_address_batch_run($db,'start',$transport,2500,'Hawaii',5);
$assert($first['status']==='pending' && $first['spent']===3.5 && $calls===1,'Submit one job at 3.5 credits');
$assert($first['batch_size']===5 && $first['job_id']>0 && $first['poll_in_seconds']>0 && $first['poll_in_seconds']<=60,'Live status reports submitted coordinates, saved job and actual poll deadline');
$assert($payload['inputs'][0]['id']===(string)$ids[0],'Reported Paia restroom prioritized');
$assert(llama_address_batch_scope($db,llama_address_batch_current($db))==='Hawaii','Saved address batch retains its state scope');
try {
    llama_address_batch_run($db,'poll',$transport,2500,'Colorado',5);
    throw new LogicException('Another state resumed a pending batch');
} catch (RuntimeException $e) {$assert(str_contains($e->getMessage(),'another state'),'Cross-state pending job rejected');}
$assert($calls===1 && llama_address_batch_spent($db)===7,'Wrong-state request makes no provider call or charge');
$legacy=llama_address_batch_current($db);
$legacy['inputs']=json_encode([['id'=>$ids[0]],['id'=>$ids[1]]]);
$assert(llama_address_batch_scope($db,$legacy)==='Hawaii','Older homogeneous batch scope recovered from exact IDs');
$legacy['inputs']=json_encode([['id'=>$ids[0],'state_region'=>'Hawaii'],['id'=>$ids[1],'state_region'=>'Colorado']]);
$assert(llama_address_batch_scope($db,$legacy)==='','Mixed legacy job identified for recovery only');
try {
    llama_address_batch_run($db,'start',$transport,2500,'',5,true);
    throw new LogicException('Legacy recovery started new work');
} catch (RuntimeException $e) {$assert(str_contains($e->getMessage(),'legacy'),'Recovery cannot start a new job');}
$again=llama_address_batch_run($db,'start',$transport,2500,'Hawaii',5);
$assert($again['status']==='pending' && $calls===1,'Repeated clicks do not resubmit');
$early=llama_address_batch_run($db,'poll',$transport,2500,'Hawaii',5);
$assert($early['status']==='pending' && $calls===1,'Early poll consumes no credits');
$db->exec('UPDATE resource_address_batch_jobs SET next_poll_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND');
$db->prepare('UPDATE resources SET latitude=20.90 WHERE id=?')->execute([$ids[4]]);
$done=llama_address_batch_run($db,'poll',$transport,2500,'Hawaii',5);
$assert($done['status']==='complete' && $done['spent']===4.5 && $calls===2,'Retrieve and save exactly one batch at discounted rate');
$assert($done['summary']['checked']===5 && $done['summary']['fields_saved']>0,'Actual writes counted');
$get=$db->prepare('SELECT * FROM resources WHERE id=?');
$get->execute([$ids[0]]);$r=$get->fetch();
$assert($r['street_address']==='42 Hana Highway' && $r['county']==='Maui County' && $r['city']==='Paia' && $r['postal_code']==='96779','All returned usable fields saved, incorrect city repaired: '.json_encode($r));
$assert((float)$r['latitude']===20.915127 && (float)$r['longitude']===-156.384577,'Coordinates preserved');
$get->execute([$ids[1]]);$r=$get->fetch();
$assert($r['street_address']==='18 Main Street, Suite 200' && $r['postal_code']==='96779','Preserve previously entered suite, repair other fields');
$get->execute([$ids[2]]);$r=$get->fetch();
$assert($r['city']==='Wrong city' && $r['county']==='Maui County','Explicit manually edited city protected');
$get->execute([$ids[4]]);$r=$get->fetch();
$assert($r['city']==='Wrong city','Coordinate changes invalidate pending result');
$get->execute([$ids[5]]);$r=$get->fetch();
$assert($r['city']==='Wrong city','No sixth Resource searched');
$cache=$db->prepare('SELECT candidate FROM resource_address_enrichment WHERE resource_id=?');
$cache->execute([$ids[0]]);
$assert(isset(json_decode($cache->fetchColumn(),true)['geoapify_batch_v1']['result']),'Raw result retained permanently');
$again=llama_address_batch_run($db,'status',$transport,2500,'Hawaii',5);
$assert($again['status']==='complete' && $calls===2 && $again['spent']===4.5,'Reading completed results never charges again');
$assert($again['remaining']===2,'Only the moved and unsearched fixtures remain eligible');
$db->prepare('UPDATE resources SET is_active=0 WHERE id=?')->execute([$ids[4]]);
// Add 100 more fixtures so the next provider batch crosses the apply boundary.
for ($i=6;$i<106;$i++) {
    $put->execute(['Next fixture '.$i,'batch-pilot-'.$i,'Wrong city',null,'node/'.(990001+$i),null]);
}
$nextPayload=null;$nextCalls=0;
$nextTransport=static function(?array $body,?string $id) use (&$nextPayload,&$nextCalls,$assert,$ids):array {
    ++$nextCalls;
    if ($body!==null) {
        $nextPayload=$body;
        $assert(count($body['inputs'])===101,'Next batch includes only new records');
        $assert($body['inputs'][0]['id']===(string)$ids[5],'Previously searched pilot records skipped');
        return ['http'=>202,'data'=>['id'=>'second-fixture','status'=>'pending']];
    }
    $assert($id==='second-fixture','Retrieve new saved provider job');
    $results=[];
    foreach ($nextPayload['inputs'] as $entry) $results[]=['id'=>$entry['id'],'result'=>['results'=>[[
        'city'=>'Paia','county'=>'Maui County','state'=>'Hawaii','state_code'=>'HI','postcode'=>'96779','country_code'=>'us',
    ]]]];
    return ['http'=>200,'data'=>['id'=>$id,'results'=>$results]];
};
$next=llama_address_batch_run($db,'start',$nextTransport,2500,'Hawaii');
$assert($next['status']==='pending' && $nextCalls===1 && (float)$next['spent']===56.0,'Submit second batch without repurchasing original coordinates');
$db->exec("UPDATE resource_address_batch_jobs SET next_poll_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE status='pending'");
$partial=llama_address_batch_run($db,'poll',$nextTransport,2500,'Hawaii');
$assert($partial['status']==='received' && $partial['summary']['checked']===100 && $partial['batch_size']===101 && $partial['job_id']!==$first['job_id'] && $nextCalls===2,'Large batch commits bounded first slice and reports real progress');
$complete=llama_address_batch_run($db,'status',$nextTransport,2500,'Hawaii');
$assert($complete['status']==='complete' && $complete['summary']['checked']===101 && $complete['batch_size']===101 && $complete['job_id']===$partial['job_id'] && $complete['remaining']===0 && $nextCalls===2,'Resume application without another provider request');
$empty=llama_address_batch_run($db,'start',$nextTransport,2500,'Hawaii');
$assert($empty['remaining']===0 && $nextCalls===2,'Completed state cannot spend again');
try {llama_address_batch_charge($db,5000,2500);throw new LogicException('Daily cap not enforced');}
catch (RuntimeException $e) {$assert(str_contains($e->getMessage(),'limit'),'Daily bulk cap enforced');}
$assert(llama_address_batch_spent($db)===114,'Rejected reservation does not spend credits');
$wrong=llama_address_batch_candidate($r,['city'=>'Paia','state'=>'Hawaii','postcode'=>'81301','country_code'=>'us','formatted'=>'Wrong ZIP']);
$assert($wrong['fields']===[],'Conflicting ZIP and state cannot overwrite an address');
$db->exec("DELETE e FROM resource_address_enrichment e JOIN resources r ON r.id=e.resource_id WHERE r.slug LIKE 'batch-pilot-%'");
$db->exec("DELETE FROM resources WHERE slug LIKE 'batch-pilot-%'");
$db->exec('DELETE FROM resource_address_batch_jobs; DELETE FROM resource_address_daily_usage');
echo "PASS: real batch request structure, persistent job, half-credit budget, ID mapping, repair, protected manual fields, stale coordinates, and no duplicate charges.\n";
