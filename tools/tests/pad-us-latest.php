<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/pad-us-sync.php';
function expect(bool $condition,string $message):void { if(!$condition)throw new RuntimeException($message); }
$metadata=['name'=>'PADUS4_1ManagerName','copyrightText'=>'USGS, Protected Areas Database of the United States (PAD-US) 4.1: data release','description'=>'Revised - April 2024 (Version 4.0) Revised - March 2025 (Version 4.1)'];
$result=llama_pad_us_version_check(['version'=>'4.1'],$metadata);
expect($result['status']==='match'&&$result['released']==='March 2025','Current release and date');
expect(llama_pad_us_version_check(['version'=>'4.0'],$metadata)['status']==='newer','Update available');
expect(llama_pad_us_version_check(['version'=>'5.0'],$metadata)['status']==='older','Older source detected');
$metadata['name']='PADUS5_0ManagerName';
try {llama_pad_us_service_release($metadata);throw new LogicException('Disagreeing citations must fail');}catch(RuntimeException $e){}
try {llama_pad_us_service_release([]);throw new LogicException('Missing metadata must fail');}catch(RuntimeException $e){}
echo "PASS: PAD-US release metadata, comparison and fail-closed checks.\n";
