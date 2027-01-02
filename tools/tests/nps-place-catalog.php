<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/nps-place-catalog.php';
$assert=static function(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);};
$physical=llama_nps_catalog_state_scope([['type'=>'Physical','stateCode'=>'CO'],['type'=>'Mailing','stateCode'=>'AZ']],'CO,UT');
$assert($physical===['states'=>['CO'],'basis'=>'address'],'Physical state overrides mailing and park coverage.');
$fallback=llama_nps_catalog_state_scope([['type'=>'Mailing','stateCode'=>'NV']],'AZ, UT');
$assert($fallback===['states'=>['AZ','UT'],'basis'=>'park'],'Multi-state park coverage remains a fallback; never treat mailing address as physical.');
$assert(llama_nps_catalog_state_scope([],'')===['states'=>[],'basis'=>'unknown'],'Missing location stays unknown.');
$rows=[];for($i=1;$i<=65;$i++)$rows[]=['record_name'=>'Camp '.$i,'record_id'=>'id-'.$i,'park_code'=>$i===1?'grca':'test','states'=>$i===1?['AZ','UT']:['CO']];
$p=llama_nps_catalog_page($rows,'','',3);$assert($p['total']===65&&$p['pages']===3&&count($p['rows'])===5,'Final page includes remaining records.');
$p=llama_nps_catalog_page($rows,'','CO',1);$assert($p['total']===64&&count($p['rows'])===30,'State filter applies before pagination.');
$p=llama_nps_catalog_page($rows,'grca','UT',1);$assert($p['total']===1,'A park scope can be found in either covered state without duplicate records.');
$p=llama_nps_catalog_page($rows,'id-65','CO',1);$assert($p['total']===1&&$p['rows'][0]['record_name']==='Camp 65','Exact source ID lookup.');
echo "PASS: NPS states, physical vs park evidence, optional search and counted pagination.\n";
