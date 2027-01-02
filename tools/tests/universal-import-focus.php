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
// Render the focused partial before advanced source review. Its Site-answer
// groups must not mutate the caller's independently collected identity groups.
if (!function_exists('moderation_e')) {function moderation_e($v):string {return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}}
if (!function_exists('start_llama_session')) {function start_llama_session():void {$_SESSION??=[];}}
if (!function_exists('moderation_csrf_token')) {function moderation_csrf_token():string {return 'test';}}
$workspace=$w;$focusName='Alpen Rose RV Park';$focusDestination=1;$focusResult=null;$focusError='';
$focusNames=$names;$focusMatches=[['id'=>1,'name'=>$focusName,'status'=>'active','city'=>'Durango','state'=>'CO']];
$focusType='rv-park-resort';$focusUrl='https://example.com/source-0.csv';
$focusPlan=['sources'=>['other'=>0],'blockers'=>[],'place_answers'=>['rows'=>[],'input'=>[]],
    'new_sites'=>[],'new_groups'=>[],'existing_bulk'=>['write_count'=>1,'groups'=>['electric'=>[
        'label'=>'Electrical service','values'=>['30a'],'key'=>'hookup_electric_service','ready'=>1,
        'sites'=>[['code'=>'1','status'=>'ready','evidence'=>[]]],
    ]]],'creation'=>null,'existing'=>$focusMatches[0],'matches'=>$focusMatches,'version'=>'test',
    'matched_sites'=>['1'=>1],'site_held'=>[]];
$groups=llama_import_workspace_groups($workspace);$workspaceIdentityGroups=$groups;$expectedGroups=$groups;
ob_start();require dirname(__DIR__,2).'/admin/partials/universal-import-focus.php';$markup=ob_get_clean();
$assert($groups===$expectedGroups && $workspaceIdentityGroups===$expectedGroups,'Focused partial preserves advanced identity groups.');
$assert(str_contains($markup,'Electrical service') && str_contains($markup,'existing Sites matched'),'Focused partial renders a real matched Site answer group.');
// Publishing the focused review is a terminal branch, not a second action
// dispatcher that can report "Unknown importer action" after a committed save.
$controller=file_get_contents(dirname(__DIR__,2).'/admin/universal-import.php');
$assert(str_contains($controller,"if (\$action==='focus_publish')") && !str_contains($controller,"road_discover") && !str_contains($controller,"road_publish") && str_contains($controller,"} elseif (in_array(\$action,['preview_pricing','publish_pricing'],true))") && !str_contains($controller,"// This reviewed source has its own bounded publication path."),'Single action dispatcher prevents post-save fallthrough.');
echo "PASS: focused Place selection, source reconciliation, canonical questionnaire and individual Site plans.\n";
