<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/universal-import-focus.php';
$assert=static function(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);};
$w=llama_import_workspace_load(null,1);
foreach ([
 "name,type,latitude,longitude,shared showers\nAlpen Rose RV Park,rv park,37.3505963,-107.855453,yes\nNearby Camp,campground,37,-107,yes\n",
 "name,type,shared laundry\nAlpen Rose RV Park,rv park,yes\n",
 "name,type,parent campground,site number,electrical hookup\n1,campsite,Alpen Rose RV Park,1,30 AMP\n2,campsite,Alpen Rose RV Park,2,50 AMP\n1,campsite,Nearby Camp,1,50 AMP\n",
] as $i=>$csv) $w=llama_import_workspace_add($w,llama_import_source_inspect($csv,'https://example.com/source-'.$i.'.csv'))['workspace'];
$names=llama_import_focus_names($w);
$assert($names[0]['name']==='Alpen Rose RV Park' && count($names[0]['sources'])===3,'Strongest target prioritized.');
$focus=llama_import_focus_sources($w,'Alpen Rose RV Park');
$assert(count($focus['places'])===2 && count($focus['sites'])===2 && $focus['other']===1,'Other Place and its Sites excluded.');
$identity=llama_import_focus_identity($focus['places']);
$assert($identity['coordinates']['longitude']===-107.855453,'Verified source coordinates.');
$answers=llama_import_answer_plan(llama_import_answer_collect($focus['places'],'place'),'place',[],['type'=>'rv-park-resort']);
$assert(isset($answers['input']['amenity_showers'],$answers['input']['amenity_laundry']),'Consolidated ready questionnaire.');
$sites=llama_import_focus_site_candidates($focus['sites']);
$assert(array_keys($sites['sites'])===[1,2],'Exact individually identified Sites only.');
$site=llama_import_focus_new_site_plan($sites['sites'][1],'rv-park-resort');
$assert(isset($site['plan']['input']['hookup_electric_service'],$site['plan']['input']['site_hookups_available']) && !isset($site['plan']['input']['hookup_water']),'Verified utility and its prerequisite, no invented water.');
echo "PASS: focused Place selection, source reconciliation, canonical questionnaire and individual Site plans.\n";
