<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/universal-import-resource.php';
$assert=static function(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);};
$reject=static function(callable $fn):void {try {$fn();} catch (InvalidArgumentException $e) {return;} throw new RuntimeException('Invalid Resource accepted.');};
$v=llama_import_source_inspect("name,type,parent campground,latitude,longitude\nCamp Host,camp host,Camp A,,\nDump Station,dump station,,29.1,-81.5\nCamp A,campground,,29,-81\n",'map.csv');
$w=llama_import_workspace_add(llama_import_workspace_load(null,1),$v);$workspace=$w['workspace'];$ref=$w['id'].':0';$url='https://example.com/map';
$p=llama_import_resource_identity($workspace,$ref,1,'camp_host',['camp_host'],$url);
$assert($p['input']['coordinates']==='' && $p['input']['status']==='unknown' && $p['input']['hours_mode']==='unknown','No invented pin or operations.');
$assert(array_keys($p['input']['services'])===['camp_host'] && $p['input']['services']['camp_host']['fee_status']==='unknown','No inferred firewood or fees.');
$assert($p['candidate']['resource']['service']==='camp_host','Host source mapping.');
$reject(static fn()=>llama_import_resource_identity($workspace,$ref,0,'camp_host',['camp_host'],$url));
$reject(static fn()=>llama_import_resource_identity($workspace,$ref,1,'laundry',['laundry'],$url));
$reject(static fn()=>llama_import_resource_identity($workspace,$ref,1,'camp_host',['firewood'],$url));
$reject(static fn()=>llama_import_resource_identity($workspace,$w['id'].':2',1,'camp_host',['camp_host'],$url));
$d=llama_import_resource_identity($workspace,$w['id'].':1',0,'dump_station',['dump_station'],$url);
$assert($d['input']['coordinates']==='29.1, -81.5','Standalone explicit GPS preserved.');
echo "PASS: Resource identity, explicit services, no fabricated GPS or hours, standalone and parent guards.\n";
