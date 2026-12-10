<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/universal-import-text.php';
require_once dirname(__DIR__,2).'/app/universal-import-answers.php';
$assert=static function(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);};
$source="Campground: Cypress Camp\nPets allowed: yes\nLeash required: yes\nCampfires allowed: prohibited\nShared toilet type: flush toilets\nShared laundry: yes\nDump station: no\nOpen year round: yes\nQuiet hours required: yes\nQuiet hours begin: 10 PM\nQuiet hours end: 7 AM\nSite: Oak 12\nSite number: 12\nSite hookups available: yes\nElectrical hookup: 50 AMP\nWater hookup: no\nPicnic table: yes\nTent pad: no\nBack in site: yes";
$v=llama_import_text_labelled($source);
$assert(count($v['rows'])===2,'Named Place and Site retained.');
$p=llama_import_review_candidate($v['rows'][0]);$s=llama_import_review_candidate($v['rows'][1]);
foreach (['pets_allowed'=>true,'dogs_required_to_be_leashed'=>true,'campfire_allowed'=>0,'amenity_toilets'=>'flush','amenity_laundry'=>true,'amenity_dump_station'=>false,'place_open_year_round'=>true,'place_quiet_hours'=>true,'place_quiet_hours_begin'=>'22:00','place_quiet_hours_end'=>'07:00'] as $key=>$expected) {
    $assert(isset($p['answers'][$key]) && llama_place_report_values_equal($p['answers'][$key]['value'],$expected,llama_report_question($key)),'Missing or incorrect Place fact: '.$key);
}
foreach (['site_hookups_available'=>true,'hookup_electric_service'=>'50a','hookup_water'=>false,'amenity_picnic_table'=>true,'tent_pad'=>false,'back_in'=>true] as $key=>$expected) {
    $assert(isset($s['answers'][$key]) && llama_place_report_values_equal($s['answers'][$key]['value'],$expected,llama_report_question($key)),'Missing or incorrect Site fact: '.$key);
}
$assert(!isset($s['answers']['amenity_laundry'],$p['answers']['amenity_picnic_table'],$s['answers']['hookup_sewer']),'No scope leakage or implied hookup.');
$assert(!isset(llama_import_text_fields('site')['site_shade'],llama_import_text_fields('place')['visited_at']),'No invented ratings or visit metadata.');
$bad=llama_import_text_labelled("Campground: Cypress Camp\nPets allowed: yes\nPets allowed: no");
$c=llama_import_review_candidate($bad['rows'][0]);
$assert(!isset($c['answers']['pets_allowed']) && count(array_filter($c['held'],static fn($h)=>($h['key']??'')==='pets_allowed'))===2,'Conflicting text held with typed evidence.');
$good=llama_import_text_labelled("Campground: Cypress Camp\nPets allowed: yes");
$facts=llama_import_answer_collect([
    'a'=>['candidate'=>$c,'row'=>$bad['rows'][0],'label'=>'Rules','hash'=>'one'],
    'b'=>['candidate'=>llama_import_review_candidate($good['rows'][0]),'row'=>$good['rows'][0],'label'=>'FAQ','hash'=>'two'],
],'place');
$assert($facts['pets_allowed']['held'] && count($facts['pets_allowed']['evidence'])===3,'Conflicting source cannot be hidden by another agreeing source.');
$payload=llama_import_text_ai_payload($source);
$input=json_decode($payload['input'],true,32,JSON_THROW_ON_ERROR);
$assert(isset($input['place_questions']['pets_allowed']['help']) && !isset($input['place_questions']['pets_allowed']['aliases']),'AI gets canonical context without redundant aliases.');
echo "PASS: factual rules, facilities, hours, electrical service, Site equipment, scope and cross-source conflict protection.\n";
