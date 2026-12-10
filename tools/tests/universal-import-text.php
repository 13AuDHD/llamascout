<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/universal-import-text.php';
$assert=static function(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);};
$source="Campground: Cypress Camp\nReservation required: yes\nBooking fee: \$0.00\nMaximum stay days: 7 days\nSite: Oak 12\nSite number: 12\nMaximum vehicles: 17\nSite length ft: 27.54 feet\nWater hookup: no\nResource: Dump station\nResource type: dump station";
$result=llama_import_text_labelled($source);
$assert(count($result['rows'])===3,'Explicit named entities');
$place=llama_import_review_candidate($result['rows'][0]);
$site=llama_import_review_candidate($result['rows'][1]);
$resource=llama_import_review_candidate($result['rows'][2]);
$assert(($place['answers']['stay_limit_days']['value']??null)===7,'Days parsed');
$assert(isset($place['answers']['reservation_fee']) && (float)$place['answers']['reservation_fee']['value']===0.0,'Zero fee retained');
$assert($site['parent']==='Cypress Camp' && ($site['answers']['vehicle_capacity']['value']??null)===17,'Site parent and exact count');
$assert(($site['answers']['site_length_feet']['value']??null)===27.54 && ($site['answers']['hookup_water']['value']??null)===false,'Units and explicit no');
$assert(!isset($site['answers']['reservation_fee']),'No automatic inheritance');
$assert(($resource['resource']['type']??null)==='dump_station','Resource type');
$assert($result['rows'][1]['text_evidence']['site_length_feet'][0]==='Site length ft: 27.54 feet','Exact evidence retained');
$assert(!llama_import_text_labelled('There are 20 campsites here.')['rows'],'No fabricated sites from totals');
$record=['kind'=>'site','name'=>'Oak 12','name_evidence'=>'Site: Oak 12','parent'=>'Cypress Camp','parent_evidence'=>'Campground: Cypress Camp','facts'=>[
    ['key'=>'vehicle_capacity','value'=>'17','evidence'=>'Maximum vehicles: 17'],
    ['key'=>'vehicle_capacity','value'=>'99','evidence'=>'Maximum vehicles: 17'],
    ['key'=>'site_length_feet','value'=>'27.54','evidence'=>'Site length ft: 27.54 feet'],
    ['key'=>'visited_at','value'=>'12','evidence'=>'Site number: 12'],
    ['key'=>'max_people','value'=>'17','evidence'=>'Invented evidence 17'],
]];
$validated=llama_import_text_rows($source,[$record],'AI text');
$c=llama_import_review_candidate($validated['rows'][0]);
$assert(($c['answers']['vehicle_capacity']['value']??null)===17 && !isset($c['answers']['site_length_feet'],$c['answers']['visited_at'],$c['answers']['max_people']),'Reject unsupported or invalid AI claims');
$assert($validated['warnings']!==[],'Rejected claims disclosed');
$geo=llama_import_text_labelled("Resource: Dump Station\nResource type: dump station\nLatitude: 29.1\nLongitude: -81.5");
$g=llama_import_review_candidate($geo['rows'][0]);
$assert($g['coordinates']===['latitude'=>29.1,'longitude'=>-81.5],'Resource coordinates retained.');
$explicitUnits=llama_import_text_labelled("Campground: Cypress Camp\nMaximum stay days: 7\nSite: Oak 12\nSite length ft: 27.54");
$assert((llama_import_review_candidate($explicitUnits['rows'][0])['answers']['stay_limit_days']['value']??null)===7,'Explicit labelled day units accepted.');
$assert((llama_import_review_candidate($explicitUnits['rows'][1])['answers']['site_length_feet']['value']??null)===27.54,'Explicit labelled feet units accepted.');
$payload=llama_import_text_ai_payload($source);
$assert(!isset($payload['tools']) && $payload['store']===false && $payload['max_output_tokens']===4096,'Bounded non-web extraction');
try {llama_import_text_ai_payload(str_repeat('x',30001));throw new LogicException('Oversized source accepted');}
catch (InvalidArgumentException $e) {}
echo "PASS: labelled text, canonical mapping, literal AI evidence, scope and unit guards, bounded payload.\n";
