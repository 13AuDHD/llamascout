<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/universal-import-place.php';
$assert=static function(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);};
$reject=static function(callable $fn):void {try {$fn();} catch (InvalidArgumentException $e) {return;} throw new RuntimeException('Invalid identity accepted.');};
$v=llama_import_source_inspect("name,type,latitude,longitude,state\nCypress Camp,camping area,29.1234567,-81.2345678,FL\nMissing Camp,campground,,\nSite 1,campsite,29.123,-81.234,\n",'sample.csv');
$w=llama_import_workspace_add(llama_import_workspace_load(null,1),$v);
$ref=$w['id'].':0';$workspace=$w['workspace'];$url='https://example.com/camping';
$p=llama_import_place_identity($workspace,$ref,'camping-area',$url);
$assert($p['name']==='Cypress Camp' && $p['placeType']==='camping-area','No developed-campground default.');
$assert($p['fields']['places']['latitude']===29.1234567 && $p['fields']['places']['public_latitude']===29.1,'Exact coordinates and protected public precision.');
$assert($p['fields']['places']['description']===null && !isset($p['fields']['place_facility_facts']),'No fabricated official facts.');
$assert($p['source']['record_id']===llama_import_place_identity($workspace,$ref,'rv-park-resort',$url)['source']['record_id'],'Type correction cannot create a second source key.');
$reject(static fn()=>llama_import_place_identity($workspace,$w['id'].':1','camping-area',$url));
$reject(static fn()=>llama_import_place_identity($workspace,$w['id'].':2','camping-area',$url));
$reject(static fn()=>llama_import_place_identity($workspace,$ref,'',$url));
$reject(static fn()=>llama_import_place_identity($workspace,$ref,'camping-area','https://localhost/map'));
echo "PASS: verified Place identity, source coordinate precision, stable source key and no fabricated facts.\n";
