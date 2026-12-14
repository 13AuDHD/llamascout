<?php
declare(strict_types=1);
require_once __DIR__.'/../../app/place-dispersed-roads.php';
function check(bool $condition,string $message):void {if(!$condition)throw new RuntimeException($message);}
$a=['status'=>'scouted','geometry'=>['type'=>'LineString','coordinates'=>[[-107,37],[-107.01,37.01]]]];
$b=['status'=>'excluded','geometry'=>['type'=>'LineString','coordinates'=>[[-107.02,37.02],[-107.03,37.03]]]];
$c=llama_dispersed_road_validate([$a,$b]);
check(count($c)===2&&$c[0]['geometry']['type']==='LineString'&&count($c[0]['geometry']['coordinates'])===2,'Independent open lines are retained without closing or joining');
check($c[1]['status']==='excluded','Excluded gap remains separate');
foreach ([['status'=>'allowed','geometry'=>$a['geometry']],['status'=>'unknown','geometry'=>['type'=>'Polygon','coordinates'=>[]]],['status'=>'unknown','geometry'=>['type'=>'LineString','coordinates'=>[[-107,37],[-107,37]]]]] as $invalid) {
    $failed=false;try{llama_dispersed_road_validate([$invalid]);}catch(InvalidArgumentException $e){$failed=true;}
    check($failed,'Invalid geometry or permission claim rejected');
}
$imported=$a;$imported['source']='usfs_reference';$imported['road_id']='563';$imported['status']='unknown';
check(llama_dispersed_road_validate([$imported])[0]['road_id']==='563','Reference road identity preserved');
echo "Dispersed road geometry validation passed\n";

require_once __DIR__.'/../../app/ridb-import.php';
check(llama_ridb_import_place_type('Lincoln Creek Dispersed Campground')==='dispersed-camping','Explicit RIDB dispersed campground becomes a dispersed Place');
check(llama_ridb_import_place_type('FR 563 Dispersed Camping')==='dispersed-camping','Explicit dispersed camping name becomes a dispersed Place');
check(llama_ridb_import_place_type('Junction Creek Campground')==='developed-campground','Ordinary campgrounds unchanged');
if (($dsn=getenv('LLAMA_DISPERSED_TEST_DSN'))!==false && $dsn!=='') {
    $db=new PDO($dsn,'root',(string)getenv('LLAMA_DISPERSED_TEST_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE places(id BIGINT UNSIGNED PRIMARY KEY,type VARCHAR(64),status VARCHAR(32)) ENGINE=InnoDB");
    $db->exec(file_get_contents(__DIR__.'/../migrations/20261213_place_dispersed_roads.sql'));
    $db->exec("INSERT INTO places VALUES (1,'dispersed-camping','active'),(2,'developed-campground','active')");
    $empty=llama_dispersed_road_read($db,1);
    llama_dispersed_road_save($db,1,1,[$a,$b],$empty['revision']);
    $saved=llama_dispersed_road_read($db,1);
    check($saved['sections']===$c,'All independent lines and statuses survive database round trip');
    $stale=false;try{llama_dispersed_road_save($db,1,1,[],$empty['revision']);}catch(RuntimeException $e){$stale=true;}
    check($stale&&llama_dispersed_road_read($db,1)===$saved,'Stale save cannot remove stored sections');
    $rejected=false;try{llama_dispersed_road_save($db,2,1,[$a],$empty['revision']);}catch(RuntimeException $e){$rejected=true;}
    check($rejected,'Developed campground cannot receive dispersed roads');
    $db->exec('DELETE FROM places WHERE id=1');
    check(llama_dispersed_road_read($db,1)['sections']===[],'Place deletion cascades to its road record');
    echo "Dispersed road persistence passed\n";
}
