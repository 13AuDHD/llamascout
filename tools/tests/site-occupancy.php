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


// The shared navigation must not expose other viewers' stays or bypass the
// existing Site access, location proof, and checkout ownership checks.
$source = file_get_contents(dirname(__DIR__,2).'/app/site-occupancy.php');
$hub = file_get_contents(dirname(__DIR__,2).'/check-in.php');
$hero = file_get_contents(dirname(__DIR__,2).'/partials/place/hero.php');
$css = file_get_contents(dirname(__DIR__,2).'/css/place-detail.css');
$check(str_contains($source,'WHERE user_id = ? AND expires_at > UTC_TIMESTAMP() LIMIT 1')
    && llama_site_occupancy_current_own(new class extends PDO { public function __construct() {} },0)===null,
    'Current stay lookup is authenticated and owner-scoped');
$check(str_contains($hub,'user_has_place_complete_access($stayPlaceId, $userId)')
    && str_contains($hub,'llama_site_can_read($stayPlace, $staySite, true, [])')
    && str_contains($hub,'llama_site_occupancy_overnight_eligible($candidate)')
    && str_contains($hub,'llama_site_occupancy_has_coordinates($candidate)'),
    'Site picker and manage link enforce existing access and overnight eligibility');
$check(str_contains($hub,'checkout_current_stay') && str_contains($hub,'llama_site_occupancy_checkout($db, $userId,')
    && str_contains($hub,'llama_place_checkin_verify_csrf'), 'Owner checkout remains CSRF-protected');
$check(str_contains($hero,"Check Ins\n") && !str_contains($hero,'Suggest Update')
    && str_contains($css,'.place-detail-actions .place-detail-action-button {'),
    'Consistent public header action labels and typography');
echo "PASS: Check Ins hub navigation and owner-scoped stay management.\n";
