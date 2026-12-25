<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/admin-place-location.php';

function check(mixed $actual, mixed $expected, string $message): void {
    if ($actual !== $expected) throw new RuntimeException($message . ': ' . json_encode($actual));
}
$lookup = [
    'location'=>['latitude'=>37.4624,'longitude'=>-107.6809,'elevation_feet'=>8464,
        'road'=>'Forest Road 596','city'=>'Durango','county'=>'La Plata County','state'=>'CO'],
    'pad_us'=>['best_match'=>['mapped'=>true,'property_type'=>'National Forest','manager'=>'USDA Forest Service']],
    'local_management_area'=>['name'=>'Columbine Ranger District'],
];
$fields = llama_place_location_report_fields($lookup);
check($fields, ['elevation_feet'=>8464,'road'=>'Forest Road 596','city'=>'Durango','county'=>'La Plata County',
    'state'=>'Colorado','land_type'=>'National Forest','land_manager'=>'U.S. Forest Service','region'=>'Columbine Ranger District'], 'Transfer Park fixture produces all location fields');
$base = llama_place_report_data_from_published_place(['type'=>'developed-campground','city'=>'Curated city'],['county']);
$current = ['road'=>['recorded'=>true,'value'=>'Curated road']];
check(admin_place_location_missing_inputs($fields,$base,$current),
    ['elevation_feet'=>'8464','state'=>'Colorado','land_type'=>'National Forest',
     'land_manager'=>'U.S. Forest Service','region'=>'Columbine Ranger District'], 'fill missing only, preserve existing and explicit unknown');
check(admin_place_location_missing_inputs($fields,llama_place_report_data_from_published_place(['land_type'=>'Private Property']),[]),
    ['elevation_feet'=>'8464','road'=>'Forest Road 596','city'=>'Durango','county'=>'La Plata County','state'=>'Colorado'],
    'do not infer conflicting land manager or unit');
check(llama_place_location_report_fields(['location'=>['elevation_feet'=>0,'state'=>'invalid'],
    'pad_us'=>['best_match'=>['mapped'=>false,'property_type'=>'National Forest','manager'=>'USDA Forest Service']]]),
    ['elevation_feet'=>0], 'unmapped land and invalid state do not create claims; zero elevation survives');
check(llama_place_location_report_fields([]),[],'failed lookup supplies no invented values');
echo "RIDB location autofill mapping and preservation passed.\n";
