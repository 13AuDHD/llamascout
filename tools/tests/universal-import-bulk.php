<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/universal-import-source.php';
require_once dirname(__DIR__,2).'/app/universal-import-bulk.php';
$assert=static function(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);};
$rows=[];$inventory=[];$models=[];
for ($i=1;$i<=102;$i++) {
    $code=(string)$i;
    $rows[]=llama_import_source_row(['name'=>$code,'type'=>'campsite','site number'=>$code,'parent campground'=>'Camp A',
        'electrical hookup'=>$i<=42?'30 AMP':'50 AMP'],'Map Site '.$code);
    $inventory[]=['id'=>$i,'site_code'=>$code,'site_name'=>$code,'is_active'=>1];
    $models[$i]=['values'=>[],'baseline'=>[],'overrides'=>[],'imported'=>[],'place_type'=>'developed-campground'];
}
// Existing disagreement, existing agreement and explicit no are all preserved.
$models[1]['overrides']=['hookup_electric_service'=>'50a','site_hookups_available'=>true];
$models[2]['overrides']=['hookup_electric_service'=>'30a','site_hookups_available'=>true];
$models[3]['overrides']=['site_hookups_available'=>false];$models[3]['values']=['site_hookups_available'=>false];
$workspace=['sources'=>['map'=>['rows'=>$rows,'label'=>'Official map','sha256'=>'maphash']]];
$s=llama_import_bulk_sources($workspace,['name'=>'Camp A'],$inventory);
$assert(count($s['matched'])===102,'All individually identified Sites matched.');
$p=llama_import_bulk_plan($s['matched'],$models,$inventory);
$by=[];foreach ($p['groups'] as $gid=>$g) if (count($g['values'])===1) $by[$g['key'].':'.json_encode($g['values'][0])]=$gid;
$thirty=$by['hookup_electric_service:"30a"'];$fifty=$by['hookup_electric_service:"50a"'];$presence=$by['site_hookups_available:true'];
$assert($p['groups'][$thirty]['ready']===39 && $p['groups'][$fifty]['ready']===60,'Correct groups, existing answers and unavailable parent excluded.');
$assert($p['groups'][$presence]['ready']===99,'Positive explicit hookup establishes parent only.');
$assert($p['write_count']===198,'Bulk count correct.');
try {llama_import_bulk_plan($s['matched'],$models,$inventory,[$thirty]);throw new LogicException('Missing dependency accepted');}
catch (InvalidArgumentException $e) {}
$approved=llama_import_bulk_plan($s['matched'],$models,$inventory,[$thirty,$fifty,$presence]);
$assert($approved['write_count']===198 && !isset($approved['writes'][1],$approved['writes'][2],$approved['writes'][3]),'Existing answers preserved.');
foreach ($approved['writes'] as $answers) $assert(!isset($answers['hookup_water'],$answers['hookup_sewer']),'No invented utilities.');
$inventory[]=['id'=>103,'site_code'=>'4','site_name'=>'4','is_active'=>0];
$s=llama_import_bulk_sources($workspace,['name'=>'Camp A'],$inventory);
$assert(!isset($s['matched'][4]) && count($s['held'])>0,'Duplicate including inactive record held.');
$workspace['sources']['other']=['rows'=>[llama_import_source_row(['name'=>'5','type'=>'campsite','site number'=>'5','electrical hookup'=>'50 AMP'],'Unidentified Site')],'label'=>'Other','sha256'=>'otherhash'];
$s=llama_import_bulk_sources($workspace,['name'=>'Camp A'],$inventory);
$assert(!isset($s['matched'][5]),'Unidentified parent blocks potentially conflicting Site.');
echo "PASS: 102-Site grouping, existing exceptions, dependency selection, exact identity and evidence-preserving bulk planning.\n";
