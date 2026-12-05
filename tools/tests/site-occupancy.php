<?php
declare(strict_types=1);
function start_llama_session():void { $_SESSION ??= []; }
require_once dirname(__DIR__,2).'/app/site-occupancy.php';
$check=static function(bool $ok,string $message):void { if (!$ok) throw new RuntimeException('FAIL: '.$message); };
$check(llama_site_occupancy_nights('1')===1 && llama_site_occupancy_nights('30')===30,'Valid nights');
foreach ([0,31,-1,'1.5',null,[],true] as $bad) {
    try { llama_site_occupancy_nights($bad); } catch (InvalidArgumentException) { continue; }
    throw new RuntimeException('Accepted invalid stay duration');
}
$site=['id'=>55,'latitude'=>37.25,'longitude'=>-107.87];
$near=llama_site_occupancy_preflight(7,1,$site,37.25,-107.87,5);
$check($near['status']==='allowed','Exact Site GPS accepted');
$token=$near['proof_token'];
$check(llama_place_checkin_location_proof($token,7,1,55)!==null,'Proof bound to selected Site');
$check(llama_place_checkin_location_proof($token,7,1,56)===null
    && llama_place_checkin_location_proof($token,8,1,55)===null
    && llama_place_checkin_location_proof($token,7,2,55)===null
    && llama_place_checkin_location_proof($token,7,1)===null,'Cannot reuse proof across Sites, Places, users or reward check-ins');
$check(llama_site_occupancy_preflight(7,1,$site,37.25,-107.87,100)['status']==='retry','Reject inaccurate location');
$check(llama_site_occupancy_preflight(7,1,$site,38.0,-107.87,5)['status']==='too_far','Reject distant device');
$check(!llama_site_occupancy_has_coordinates(['latitude'=>0,'longitude'=>0]),'Missing Site pin');
llama_place_checkin_consume_location_proof($token);
$check(llama_place_checkin_location_proof($token,7,1,55)===null,'One-time proof consumed');
echo "PASS: Site occupancy duration, GPS, proof isolation and expiration contract.\n";
