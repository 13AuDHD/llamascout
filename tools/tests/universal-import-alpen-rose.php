<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/universal-import-text.php';
require_once dirname(__DIR__,2).'/app/universal-import-answers.php';
$assert=static function(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);};
// Short source observations reproduced from the user's failed Admin test,
// not a live crawl or invented provider response.
$name='Alpen Rose RV Park';
$source="Alpen Rose RV Park is located in Colorado near Durango\nCoordinates 37.35059632 N107.855453 W\nShowers Drinking Water Electric Hookups Toilets\nFor Campers Trash Picnic Table\nOn-site amenities include laundry, a convenience store, a trout pond, and a restaurant\nFor Vehicles Sanitary Dump Sewer Hookups\nAmenities include playground, pool, laundry, bathrooms, and shower.\nThe two-acre dog park is a recurring highlight across reviews\nopen April through October with nightly rates typically running \$65 and up";
$facts=[
 ['key'=>'latitude','value'=>'37.35059632','answer'=>'37.35059632','evidence'=>'Coordinates 37.35059632 N107.855453 W'],
 ['key'=>'longitude','value'=>'107.855453','answer'=>'107.855453','evidence'=>'Coordinates 37.35059632 N107.855453 W'],
 ['key'=>'amenity_showers','value'=>'Showers','answer'=>'1','evidence'=>'Showers Drinking Water Electric Hookups Toilets'],
 ['key'=>'amenity_potable_water','value'=>'Drinking Water','answer'=>'1','evidence'=>'Showers Drinking Water Electric Hookups Toilets'],
 ['key'=>'amenity_toilets','value'=>'Toilets','answer'=>'present_unknown_type','evidence'=>'Showers Drinking Water Electric Hookups Toilets'],
 ['key'=>'amenity_trash','value'=>'Trash','answer'=>'1','evidence'=>'For Campers Trash Picnic Table'],
 ['key'=>'amenity_laundry','value'=>'laundry','answer'=>'1','evidence'=>'On-site amenities include laundry, a convenience store, a trout pond, and a restaurant'],
 ['key'=>'amenity_camp_store','value'=>'convenience store','answer'=>'1','evidence'=>'On-site amenities include laundry, a convenience store, a trout pond, and a restaurant'],
 ['key'=>'amenity_dump_station','value'=>'Sanitary Dump','answer'=>'1','evidence'=>'For Vehicles Sanitary Dump Sewer Hookups'],
 ['key'=>'amenity_playground','value'=>'playground','answer'=>'1','evidence'=>'Amenities include playground, pool, laundry, bathrooms, and shower.'],
 ['key'=>'amenity_dog_park','value'=>'two-acre dog park','answer'=>'1','evidence'=>'The two-acre dog park is a recurring highlight across reviews'],
 ['key'=>'place_open_year_round','value'=>'open April through October','answer'=>'0','evidence'=>'open April through October with nightly rates typically running $65 and up'],
];
$record=['kind'=>'place','name'=>$name,'name_evidence'=>$name,'parent'=>'','parent_evidence'=>'','facts'=>$facts];
$rows=llama_import_text_rows($source,[$record],'AI text')['rows'];
$c=llama_import_review_candidate($rows[0]);
$assert($c['coordinates']===['latitude'=>37.3505963,'longitude'=>-107.855453],'West coordinate must be negative.');
foreach (array_slice($facts,2) as $fact) $assert(isset($c['answers'][$fact['key']]),'Previously rejected fact: '.$fact['key']);
$assert($c['answers']['place_open_year_round']['value']===false,'Seasonal opening is not year-round.');
$old=$record;$old['facts']=array_map(static function($x){unset($x['answer']);return $x;},$facts);
$oldRows=llama_import_text_rows($source,[$old],'AI text')['rows'];
$legacy=llama_import_review_candidate($oldRows[0]);
$assert($legacy['coordinates']===$c['coordinates'],'Existing extraction recovers correct sign.');
$assert(isset($legacy['answers']['amenity_showers'],$legacy['answers']['amenity_potable_water'],$legacy['answers']['amenity_dump_station']),'Legacy amenity evidence recovered without another request.');
$payload=llama_import_text_ai_payload($source,$name);
$assert(json_decode($payload['input'],true)['target']===$name,'Target context sent.');
$assert(in_array('answer',$payload['text']['format']['schema']['properties']['records']['items']['properties']['facts']['items']['required'],true),'Separate canonical answer and source phrase.');
echo "PASS: Alpen Rose evidence maps to canonical amenities, seasonal status and signed coordinates; legacy recovery and target-aware request.\n";
