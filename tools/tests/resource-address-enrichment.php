<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/resource-address-enrichment.php';
$assert=static function(bool $ok,string $message):void {if (!$ok) throw new RuntimeException('FAIL: '.$message);};
$ref=llama_postal_city_reference();
$assert(count($ref)>=38000,'Deployed full ZIP reference available');
$assert(llama_postal_locality_population('LA','Bastrop')===23266,'Local reference retains Bastrop postal population');
$assert(llama_postal_locality_population('LA','Mer Rouge')===1684,'Local reference retains Mer Rouge postal population');
$examples=['86052'=>['AZ','North Rim'],'85927'=>['AZ','Greer'],'85632'=>['AZ','San Simon'],'59930'=>['MT','Rexford'],'59725'=>['MT','Dillon'],'59471'=>['MT','Roy'],'86018'=>['AZ','Parks'],'00601'=>['PR','Adjuntas']];
foreach ($examples as $zip=>$pair) {
    $assert($ref[$zip]===$pair,'Reference ZIP '.$zip);
    $r=['state_region'=>$pair[0],'country_code'=>'US','postal_code'=>(string)$zip,'city'=>'','street_address'=>'Existing road'];
    $result=llama_resource_postal_completion($r,[],$ref);
    $assert($result['fields']===['city'=>$pair[1]],'Writes actual city only for '.$zip);
}
$r=['state_region'=>'Arizona','country_code'=>'US','postal_code'=>'86052-1234','city'=>'','county'=>'Coconino County'];
$assert(llama_resource_postal_completion($r,[],$ref)['fields']===['city'=>'North Rim'],'Full state and ZIP+4 supported');
$assert(llama_resource_postal_completion(array_replace($r,['state_region'=>'Montana']),[],$ref)['fields']===[],'Conflicting ZIP/state blocked');
$assert(llama_resource_postal_completion(array_replace($r,['country_code'=>'CA']),[],$ref)['fields']===[],'Non-US resource blocked');
$assert(llama_resource_postal_completion(array_replace($r,['city'=>'Existing city']),[],$ref)['fields']===[],'Existing city preserved');
$cached=['reason'=>'Country or state mismatch','fields'=>['state_region'=>'AZ','country_code'=>'US','county'=>'Coconino County','postal_code'=>'86052']];
$missing=array_replace($r,['postal_code'=>'']);
$assert(llama_resource_postal_completion($missing,$cached,$ref)['fields']===['city'=>'North Rim','postal_code'=>'86052'],'Recover ZIP and city from coordinate-matched cached address despite obsolete diagnostic');
$cached['fields']['state_region']='UT';
$assert(llama_resource_postal_completion($missing,$cached,$ref)['fields']===[],'Conflicting cached state blocked');
$assert(llama_resource_postal_completion($missing,[],$ref,'North Rim')['fields']===['city'=>'North Rim'],'Exact OSM address locality accepted');
$assert(llama_resource_postal_completion($missing,['nearby_town'=>['name'=>'Alpine']],$ref)['fields']===[],'Nearby settlement never written as actual city');
$assert(llama_resource_postal_completion($missing,[],$ref,'Coconino County')['fields']===[],'County not used as city');
$assert(llama_resource_postal_completion(array_replace($missing,['postal_code'=>'00000']),[],$ref)['fields']===[],'Unknown ZIP does not invent city');
$assert(llama_resource_postal_completion($r,[],[],'')['fields']===[],'Missing lookup entry safe');
$source=file_get_contents(dirname(__DIR__,2).'/app/resource-address-enrichment.php');
$assert(!str_contains($source,'llama_address_geoapify_request') && !str_contains($source,'resource_address_daily_usage'),'Bulk job has no paid request path');
echo "PASS: offline postal reference, screenshot ZIPs, existing field protection and safe unresolved results.\n";
