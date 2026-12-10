<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/universal-import-source.php';
require_once dirname(__DIR__,2).'/app/universal-import-review.php';
$assert=static function(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);};
$row=llama_import_source_row(['name'=>'Example Camp','type'=>'camping area','latitude'=>'29.1','longitude'=>'-81.5',
    'land manager'=>'South Florida Water Management District','reservation required'=>'yes','reservation fee'=>'$0.00',
    'fee'=>'$25 per night','max people'=>'5','total sites'=>'12','check in time'=>'3:15 PM'],'CSV record 2');
$c=llama_import_review_candidate($row);
$assert($c['kind']==='place' && $c['coordinates']===['latitude'=>29.1,'longitude'=>-81.5],'Place coordinates');
$assert(($c['answers']['type']['value']??null)==='camping-area','Generic camping area is not a developed campground');
$assert(($c['answers']['land_manager']['value']??null)==='South Florida Water Management District','Canonical manager');
$assert(($c['answers']['reservation_required']['value']??null)===true,'Explicit yes');
$assert(isset($c['answers']['reservation_fee']) && (float)$c['answers']['reservation_fee']['value']===0.0,'Explicit zero reservation fee');
$assert(!isset($c['answers']['max_people']) && !isset($c['answers']['fee']),'No wrong scope or ambiguous fee');
$assert(in_array('fee',array_column($c['held'],'column'),true),'Fee retained for review');
$assert(($c['answers']['check_in_begins']['value']??null)==='15:15','Exact clock conversion');
$site=llama_import_review_candidate(llama_import_source_row(['name'=>'Site A','type'=>'campsite','parent campground'=>'Example Camp',
    'site number'=>'A','max people'=>'20','max vehicles'=>'17','site length ft'=>'27.54','site width'=>'15','water hookup'=>'no'],'CSV record 3'));
$assert($site['parent']==='Example Camp' && ($site['answers']['site_number']['value']??null)==='A','Explicit Site parent and identifier');
$assert(($site['answers']['vehicle_capacity']['value']??null)===17,'Exact vehicle capacity');
$assert(($site['answers']['site_length_feet']['value']??null)===27.54,'Exact dimension');
$assert(!isset($site['answers']['site_width_feet']),'No assumed dimension units');
$assert(($site['answers']['hookup_water']['value']??null)===false,'Explicit no retained');
$conflict=llama_import_review_candidate(llama_import_source_row(['name'=>'Site A','type'=>'campsite','max vehicles'=>'17','vehicle capacity'=>'18'],'row'));
$assert(!isset($conflict['answers']['vehicle_capacity']) && count($conflict['held'])>=2,'Conflicting values held');
$bad=llama_import_review_candidate(llama_import_source_row(['name'=>'Camp','type'=>'campground','latitude'=>'29','longitude'=>'-81','Geometry latitude'=>'30'],'row'));
$assert(!$bad['coordinates'] && !isset($bad['answers']['latitude']),'Conflicting coordinates held');
$resource=llama_import_review_candidate(llama_import_source_row(['name'=>'Dump Station','type'=>'dump station','latitude'=>'29.1','longitude'=>'-81.5'],'row'));
$assert($resource['resource']['type']==='dump_station' && $resource['resource']['service']==='dump_station','Canonical Resource identity');
$unknown=llama_import_review_candidate(llama_import_source_row(['name'=>'Camping property','description'=>'Camp for free'],'row'));
$assert($unknown['kind']==='unclassified' && !$unknown['answers'],'Unclassified source not guessed');
$child=llama_import_review_candidate(llama_import_source_row(['campground name'=>'Example Camp','site name'=>'Oak Site','site number'=>'12','type'=>'campsite'],'row'));
$assert($child['name']==='Oak Site' && $child['parent']==='Example Camp' && ($child['answers']['site_number']['value']??null)==='12','Site name and number are distinct from parent name.');
$parentConflict=llama_import_review_candidate(llama_import_source_row(['name'=>'Site 12','type'=>'campsite','parent campground'=>'Camp A','campground name'=>'Camp B'],'row'));
$assert($parentConflict['parent']==='' && in_array('Conflicting Parent Place names held for review.',$parentConflict['warnings'],true),'Conflicting parent names never pick an identity.');
$childResource=llama_import_review_candidate(llama_import_source_row(['campground name'=>'Example Camp','resource name'=>'Dump Station','type'=>'dump station'],'row'));
$assert($childResource['name']==='Dump Station' && $childResource['parent']==='Example Camp','Resource name is not parent name.');
echo "PASS: canonical scopes, explicit units, zero/no, precise values, conflicts, parent and Resource identity.\n";
