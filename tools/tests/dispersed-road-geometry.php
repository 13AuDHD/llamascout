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
