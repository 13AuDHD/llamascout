<?php
declare(strict_types=1);
require_once dirname(__DIR__,2) . '/app/research-scout-coordinator.php';

function check_coordinator(bool $ok,string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
check_coordinator(llama_research_scout_role(0)==='place' && llama_research_scout_role(-3)==='place' && llama_research_scout_role(6)==='site'
    && llama_research_scout_role(-1)==='rates' && llama_research_scout_role(-2)==='resource','Target maps to exact specialty.');
$batch = ['background'=>true,'queue'=>[0,42,-1,-2],'cursor'=>1,'inflight'=>null,'paused'=>'','pending_apply'=>null,'mode'=>'local','revision'=>0];
check_coordinator(llama_research_scout_next($batch)==='site','Next Site task selected.');
check_coordinator(llama_research_scout_next(array_replace($batch,['pending_apply'=>['site_id'=>0]]))==='place','Apply prior saved findings before any new research.');
check_coordinator(llama_research_scout_next(array_replace($batch,['background'=>false]))===null,'Browser-only batches never run in background.');
check_coordinator(llama_research_scout_next(array_replace($batch,['paused'=>'Budget unavailable']))===null,'Paused batch does not run.');
check_coordinator(llama_research_scout_next(array_replace($batch,['inflight'=>['token'=>'claim']]))===null,'Uncertain claim never retried.');

$dsn=getenv('LLAMA_RESEARCH_COORDINATOR_DSN');
if (!$dsn || !str_contains($dsn,'dbname=llama_research_coordinator_test')) throw new RuntimeException('Use a dedicated disposable coordinator database.');
$db=new PDO($dsn,(string)getenv('LLAMA_RESEARCH_COORDINATOR_USER'),(string)getenv('LLAMA_RESEARCH_COORDINATOR_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE places(id INT PRIMARY KEY,name VARCHAR(80))");
$db->exec("CREATE TABLE users(id INT PRIMARY KEY,status VARCHAR(32))");
$db->exec("CREATE TABLE roles(id INT PRIMARY KEY,slug VARCHAR(32))");
$db->exec("CREATE TABLE user_roles(user_id INT,role_id INT,PRIMARY KEY(user_id,role_id))");
$db->exec("CREATE TABLE research_scout_runs(run_id CHAR(32) PRIMARY KEY,place_id INT,actor_user_id INT,status VARCHAR(32),result_json LONGTEXT,proposal_count INT DEFAULT 0,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
$db->exec("INSERT INTO users VALUES (1,'active'),(2,'disabled'),(3,'active')");
$db->exec("INSERT INTO roles VALUES (1,'owner'),(2,'member')");
$db->exec("INSERT INTO user_roles VALUES (1,1),(2,1),(3,2)");
$seed=$db->prepare("INSERT INTO places VALUES (?,?)");
$run=$db->prepare("INSERT INTO research_scout_runs(run_id,place_id,actor_user_id,status,result_json) VALUES (?,?,?,'partial',?)");
foreach ([1=>0,2=>42,3=>-1,4=>-2,5=>42,6=>42,7=>42,8=>42,9=>42] as $place=>$target) {
    $seed->execute([$place,'Place '.$place]);
    $b=array_replace($batch,['queue'=>[$target],'cursor'=>0]);
    if ($place===5) $b['background']=false;
    if ($place===6) $b['paused']='Review needed';
    if ($place===7) $b['inflight']=['token'=>'claim','started'=>time()];
    $actor=$place===8 ? 2 : ($place===9 ? 3 : 1);
    $result=llama_research_batch_empty();
    $result['campground_batch']=$b;
    $run->execute([str_pad((string)$place,32,'a'),$place,$actor,json_encode($result,JSON_THROW_ON_ERROR)]);
}
foreach (['place'=>1,'site'=>2,'rates'=>3,'resource'=>4] as $role=>$place) {
    $jobs=llama_research_scout_jobs($db,20,$role);
    check_coordinator(count($jobs)===1 && (int)$jobs[0]['place_id']===$place,'Only authorized available work is dispatched to its specialty: '.$role);
}
$id=str_pad('2',32,'a');
$claim=llama_research_batch_claim($db,2,$id,1,0,false,true);
check_coordinator($claim!==null && $claim['site_id']===42,'Durable claim returns selected Site.');
check_coordinator(llama_research_batch_claim($db,2,$id,1,0,false,true)===null,'Duplicate worker cannot claim same step.');
check_coordinator(llama_research_scout_jobs($db,20,'site')===[],'Claimed task removed from available queue.');
check_coordinator(llama_research_batch_claim($db,5,str_pad('5',32,'a'),1,0,false,true)===null,'Background worker rejects an unapproved browser-only run.');
echo "Research Scout coordinator policy and durable dispatch passed.\n";

$db->exec("ALTER TABLE research_scout_runs MODIFY status VARCHAR(32) NOT NULL DEFAULT 'running', ADD model_id VARCHAR(80), ADD research_mode VARCHAR(16), ADD context_hash CHAR(64), ADD site_count INT");
$db->exec("INSERT INTO places VALUES(10,'Web research fixture')");
$webBatchId=llama_research_batch_start($db,10,1,'web',[42=>[]],true,true);
$webBatch=llama_research_batch_read($db,10,$webBatchId,1)['result']['campground_batch'];
check_coordinator($webBatch['background'] && $webBatch['mode']==='web' && $webBatch['queue']===[0,-3,42,-1,-2],'Explicit web background job routes to all four specialties.');
$rateId=llama_research_run_start($db,10,1,'web',['id'=>10,'site_count'=>1],'gpt-6-luna-rates');
check_coordinator(strlen($rateId)===32,'Web rate findings can be stored in a durable review run.');
$ctx=['id'=>10,'name'=>'Fixture','individual_site'=>['site_label'=>'Site 4','ridb_site_id'=>'456','ridb_facility_id'=>'123'],
    'source'=>'','fields'=>['hookup_electric_service'=>['label'=>'Electrical hookup','type'=>'select','options'=>['none'=>'None']]]];
$calls=[];
$runner=static function(array $input,bool $web) use (&$calls): array {
    $calls[]=$web;
    return llama_research_batch_empty();
};
$result=llama_research_pilot_run_workflow($db,$ctx,$runner);
check_coordinator($calls===[true] && $result['web_attempted'],'An empty cached source skips paid local inference and uses explicitly authorized web pass.');
$payload=llama_research_pilot_payload($ctx,true);
check_coordinator($payload['tools'][0]['filters']['allowed_domains']===['recreation.gov'],'Site Scout web sources remain bound to official site pages.');
echo "Authorized official web routing and no-cache fallback passed.\n";

$db->exec("INSERT INTO places VALUES(11,'Free official data fixture')");
$ridbBatchId=llama_research_batch_start($db,11,1,'ridb',[42=>[]],true,true);
$ridbBatch=llama_research_batch_read($db,11,$ridbBatchId,1);
check_coordinator($ridbBatch['model_id']==='ridb-structured' && $ridbBatch['result']['campground_batch']['queue']===[42,-2],
    'Free live official data uses separate no-AI Site queue.');
$raw=['CampsiteID'=>'97135','FacilityID'=>'123','CampsiteName'=>'001','CampsiteType'=>'STANDARD NONELECTRIC',
    'ATTRIBUTES'=>[['AttributeName'=>'Driveway Length','AttributeValue'=>'55']],
    'PERMITTEDEQUIPMENT'=>[['EquipmentName'=>'RV','MaxLength'=>36],['EquipmentName'=>'Trailer','MaxLength'=>28],['EquipmentName'=>'Tent','MaxLength'=>36]]];
$record=['raw'=>['CampsiteID'=>'97135','FacilityID'=>'123','CampsiteType'=>'STANDARD NONELECTRIC'],'attrs'=>[],'facility'=>'123','label'=>'Cached RIDB'];
$fetched=[];
$records=llama_research_individual_fresh_records(['97135'=>$record],[],static function(string $id) use ($raw,&$fetched): array {$fetched[]=$id; return $raw;});
$answers=llama_ridb_site_answer_extract($records)['facts'];
check_coordinator($fetched===['97135'] && $answers['max_motorhome_length_feet']['value']==='36'
    && $answers['max_trailer_length_feet']['value']==='28' && $answers['parking_length_feet']['value']==='55',
    'Use exact official equipment lengths without confusing them with driveway length.');
check_coordinator(($answers['rv_suitable']['value']??null)==='1','Permitted RV is positive suitability evidence.');
$conflict=$raw; $conflict['PERMITTEDEQUIPMENT'][0]['MaxLength']=20;
$result=llama_ridb_site_answer_extract([$records['official:97135'],['raw'=>$conflict,'attrs'=>[],'label'=>'Another verified source']]);
check_coordinator(!isset($result['facts']['max_motorhome_length_feet']) && isset($result['blocked']['max_motorhome_length_feet']),
    'Conflicting explicit RV equipment lengths are not guessed.');
$rejected=false;
try { llama_research_individual_fresh_records(['97135'=>$record],[],static fn(string $id):array=>array_replace($raw,['CampsiteID'=>'97131'])); }
catch (InvalidArgumentException $e) { $rejected=true; }
check_coordinator($rejected,'Fresh data from a different Site is rejected.');
echo "Free official Site data and exact equipment length fixtures passed.\n";
