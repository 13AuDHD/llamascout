<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/universal-import-visual.php';
$assert=static function(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);};
$ids=static fn(array $numbers):array=>array_map('strval',$numbers);
// Regression fixture transcribes the visible site IDs and legend categories
// of a sample 102-Site map; no copyrighted artwork or inferred map points.
$map=['groups'=>[
    ['legend'=>'Standard 30 AMP','site_ids'=>$ids([...range(31,37),...range(41,45),48,...range(52,74),...range(77,82)])],
    ['legend'=>'Standard 50 AMP','site_ids'=>$ids([...range(38,40),46,47,75,76,83,84,85])],
    ['legend'=>'Big Rig 50 AMP','site_ids'=>range('A','Q')],
    ['legend'=>'Premium 50 AMP','site_ids'=>$ids([...range(1,30),49,50,51])],
],'features'=>[
    ['label'=>'Laundry','kind'=>'resource','evidence'=>'Laundry symbol near office'],
    ['label'=>'Pet playground','kind'=>'area','evidence'=>'Marked pet playground'],
],'notes'=>['No parking on grass.']];
$v=llama_import_visual_rows($map,'Example Camp');
$assert(count($v['rows'])===104,'More than 100 explicit Sites plus features retained.');
$assert(array_values($v['visual_summary'])===[42,10,17,33],'Legend category counts retained.');
foreach (array_slice($v['rows'],0,102) as $row) {
    $c=llama_import_review_candidate($row);
    $expected=str_contains($row['fields']['Map legend category'],'30 AMP')?'30a':'50a';
    $assert(($c['answers']['hookup_electric_service']['value']??null)===$expected,'Canonical electric hookup missing');
    $assert($c['parent']==='Example Camp' && !$c['coordinates'],'Parent retained, no GPS inferred.');
    $assert(!isset($c['answers']['hookup_water'],$c['answers']['hookup_sewer'],$c['answers']['max_combined_length_feet'],$c['answers']['fee']),'No implied answers');
}
$assert($v['rows'][103]['kind']==='unclassified','Area held, not a standalone Resource.');
$assert(llama_import_visual_electric('30 + 50 AMP')==='30-50a','Explicit combined hookup');
$assert(llama_import_visual_electric('30 or 50 AMP')===null,'Alternatives not combined');
$assert(llama_import_visual_electric('Premium 50 AMP')==='50a','50 amp does not imply 30 amp');
$bad=llama_import_visual_rows(['groups'=>[
    ['legend'=>'30 AMP','site_ids'=>['1','01','2-9','B-27']],
    ['legend'=>'50 AMP','site_ids'=>['1']],
],'features'=>[],'notes'=>[]]);
$assert(array_column($bad['rows'],'name')===['01','B-27'],'Duplicate and range held, leading zero preserved.');
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j0n8AAAAASUVORK5CYII=',true);
$preview=llama_import_source_inspect($png,'test.png');
$assert($preview['kind']==='Visual map' && $preview['image_info']['mime']==='image/png','Image detected by header.');
$payload=llama_import_visual_payload($png);
$assert(!isset($payload['tools']) && $payload['store']===false && $payload['max_output_tokens']===8192,'Bounded visual request.');
$assert(str_starts_with($payload['input'][0]['content'][1]['image_url'],'data:image/png;base64,'),'Correct image content type.');
$explicit=llama_import_visual_rows(['groups'=>[
    ['legend'=>'Water & electric 20A | Tent Site','site_ids'=>['201']],
    ['legend'=>'Water, Electric 30A & Sewer | RV and Popup Site','site_ids'=>['305']],
    ['legend'=>'Water, Electric 50A & Sewer | RV and Popup Site','site_ids'=>['321','501']],
    ['legend'=>'Tent Sites | 12’ X 12’ Tent Platform','site_ids'=>['105']],
    ['legend'=>'Water & Electric 30A','site_ids'=>['326']],
],'features'=>[],'notes'=>[]],'Bass Harbor Campground');
$byId=[];foreach($explicit['rows'] as $row) $byId[$row['name']]=$row['fields'];
$assert($byId['201']['hookup_electric_service']==='20a' && $byId['201']['hookup_water']==='yes' && $byId['201']['tent_camping_suitable']==='yes','Bass Harbor 20A, water and tent evidence retained.');
$assert($byId['305']['hookup_electric_service']==='30a' && $byId['305']['hookup_sewer']==='yes' && $byId['305']['rv_suitable']==='yes','Bass Harbor 30A full hookup retained.');
$assert($byId['321']['hookup_electric_service']==='50a' && $byId['501']['hookup_electric_service']==='50a','Explicit 50A exception preserved.');
$assert($byId['105']['tent_pad']==='yes' && $byId['105']['tent_pad_width_feet']==='12 ft' && $byId['105']['tent_pad_length_feet']==='12 ft','Explicit tent platform dimensions retained.');
$assert(!isset($byId['326']['hookup_sewer']),'Unstated sewer not guessed.');
$assert(!isset(llama_import_visual_map_fields('Water Faucet | Restroom')['hookup_water']),'Shared resource not a hookup.');
if (is_executable('/usr/bin/pdftoppm') && function_exists('proc_open')) {
    $pdf="%PDF-1.4\n";$offsets=[0];
    $stream="0 0 1 rg 20 20 60 60 re f\n";
    $objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 100] /Contents 4 0 R >>',
        "<< /Length ".strlen($stream)." >>\nstream\n".$stream."endstream"];
    foreach ($objects as $i=>$obj) {$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n".$obj."\nendobj\n";}
    $xref=strlen($pdf);$pdf.="xref\n0 5\n0000000000 65535 f \n";
    foreach (array_slice($offsets,1) as $offset) $pdf.=sprintf("%010d 00000 n \n",$offset);
    $pdf.="trailer\n<< /Size 5 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    $render=llama_import_source_inspect($pdf,'Campground-Map.pdf','application/pdf');
    $assert($render['kind']==='PDF map' && $render['image_info']['mime']==='image/png' && str_starts_with($render['visual_body'],"\x89PNG"),'PDF map routed through bounded raster renderer.');
}
$ranges=llama_import_visual_printed_ranges("101-145 Tent Sites\n201-218 Water & electric 20A\n301-325 Water, Electric 30A & Sewer\n501-508 Water, Electric 50A* & Sewer");
$assert(count($ranges)===4,'Recognize independent PDF legend ranges.');
$confirmed=llama_import_visual_confirm_fields('117','12’ X 12’ Tent Platform',$ranges);
$assert($confirmed['fields']['tent_camping_suitable']==='yes' && $confirmed['fields']['tent_pad_width_feet']==='12 ft','Printed range corroborates a dedicated tent platform.');
$confirmed=llama_import_visual_confirm_fields('219','Water & electric 20A | 12’ X 12’ Tent Platform',$ranges);
$assert(isset($confirmed['fields']['hookup_water']) && !isset($confirmed['fields']['tent_pad_width_feet']) && $confirmed['notes'],'Ambiguous hookup-platform symbol holds dimensions.');
$confirmed=llama_import_visual_confirm_fields('321','Water & electric 50A & Sewer',$ranges);
$assert(!isset($confirmed['fields']['hookup_electric_service']) && $confirmed['notes'],'Conflict between printed range and visually observed exception held, not flattened.');
$withText=llama_import_visual_rows(['groups'=>[['legend'=>'','site_ids'=>['117']]],'features'=>[],'notes'=>[]],'Example', "101-145 Tent Sites");
$assert(count($withText['rows'])===1 && $withText['rows'][0]['fields']['tent_camping_suitable']==='yes','Range supplies facts only for already identified sites, never creates inventory.');
$footnotes=llama_import_visual_rows(['groups'=>[['legend'=>'50A Water & Sewer','site_ids'=>['321*','B-27†','1-9*']]],'features'=>[],'notes'=>[]],'Example');
$assert(array_column($footnotes['rows'],'name')===['321','B-27'],'Footnote markers retained as evidence, not rejected or stored as part of Site code.');
$assert($footnotes['rows'][0]['fields']['Map printed site label']==='321*','Original footnoted label preserved.');
$duplicates=llama_import_visual_rows(['groups'=>[['legend'=>'30A','site_ids'=>['321*']],['legend'=>'50A','site_ids'=>['321']]],'features'=>[],'notes'=>[]],'Example');
$assert(!$duplicates['rows'],'Conflicting bare and footnoted Site identifiers held as duplicates.');
echo "PASS: 102-Site inventory, electrical legends, parent, duplicates, no invented GPS, image intake and request bounds.\n";
