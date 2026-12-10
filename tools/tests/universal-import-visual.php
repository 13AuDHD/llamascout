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
echo "PASS: 102-Site inventory, electrical legends, parent, duplicates, no invented GPS, image intake and request bounds.\n";
