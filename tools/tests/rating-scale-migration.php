<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/tools/migrations/rating-scale/rating-scale-migration.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$inventory = llama_rating_scale_migration_inventory();
$fields = llama_place_report_fields();
$keys = $inventory['questions'];
foreach (['connectivity_overall','connectivity_att','connectivity_verizon','connectivity_satellite',
    'site_wifi_rating','daytime_noise','nighttime_privacy','felt_safe_daytime_rating',
    'approach_road_condition','approach_deep_ruts','facility_cleanliness','facility_shower_pressure'] as $key) {
    $assert(isset($keys[$key]), 'Missing rating: ' . $key);
}
foreach (['amenity_wifi','amenity_picnic_table','max_people','site_width_feet','site_rating',
    'condition_rating','location_rating','capacity_size_rating','site_potable_water','hookup_electric_service'] as $key) {
    $assert(!isset($keys[$key]), 'Not a numeric rating: ' . $key);
}
foreach ($fields as $key => $field) {
    $assert(isset($keys[$key]) === (($field['type'] === 'rating') && (empty($field['derived']) || !empty($field['historical_rating']))),
        'Inventory must follow the canonical field type: ' . $key);
}
$assert(isset($inventory['columns']['place_sensory.noise:daytime'],
    $inventory['columns']['place_sensory.noise:nighttime']), 'Both sensory periods must be independently migrated.');
$assert(isset($inventory['columns']['place_connectivity.overall:']), 'Legacy connectivity column missing.');
$assert(!isset($inventory['columns']['place_amenities.wifi:']), 'Boolean WiFi availability is not a rating.');
$assert(isset($inventory['resource_occurrences']['toilet']['men']['facility_cleanliness'],
    $inventory['resource_occurrences']['toilet']['women']['facility_cleanliness'],
    $inventory['resource_occurrences']['shower']['general']['facility_cleanliness']),
    'Resource rating migration must preserve independent Service/group occurrences.');
$assert(llama_rating_scale_choices(false) === ['0','1','2','3','4','5'], 'New scale must have six values.');
$assert(llama_rating_scale_choices(true) === ['1','2','3','4','5'], 'Legacy scale remains unchanged before cutover.');
foreach ([0,2,3,4,5,null,'','0','2',true,false] as $value) {
    $assert(llama_rating_scale_convert_legacy_value($value,true) === $value, 'Only rating 1 changes.');
}
$assert(llama_rating_scale_convert_legacy_value(1,true) === 0
    && llama_rating_scale_convert_legacy_value('1',true) === '0'
    && llama_rating_scale_convert_legacy_value(1.0,true) === 0
    && llama_rating_scale_convert_legacy_value('1.00',true) === '0',
    'Every stored numeric representation of old rating 1 becomes zero.');
$assert(llama_rating_scale_convert_legacy_value(1,false) === 1
    && llama_rating_scale_convert_legacy_value('1',false) === '1',
    'Never transform Yes or a numeric measurement.');
$legacy = ['connectivity_overall'=>1,'site_wifi_rating'=>'1','daytime_noise'=>2,
    'amenity_wifi'=>1,'max_people'=>1,'amenity_picnic_table'=>llama_place_report_unknown_token(),
    'experience_summary'=>'Unknown road; 1 mile','unregistered'=>1];
$converted = llama_rating_scale_convert_legacy_map($legacy,$fields,$keys);
$expected = $legacy;
$expected['connectivity_overall']=0;
$expected['site_wifi_rating']='0';
unset($expected['amenity_picnic_table']);
$assert($converted === $expected, 'Flat question map conversion must be narrowly typed and omit Unknown.');
$paths = array_fill_keys(array_column($fields,'storage'), true);
$pathMap = ['connectivity.overall'=>1,'details.site_wifi_rating'=>'1','amenities.wifi'=>1];
$assert(llama_rating_scale_convert_legacy_map($pathMap,$paths,$inventory['paths'])
    === ['connectivity.overall'=>0,'details.site_wifi_rating'=>'0','amenities.wifi'=>1],
    'Storage-path moderation proposals must be migrated without changing boolean facts.');
$nested = ['connectivity'=>['overall'=>1,'att'=>5],'amenities'=>['wifi'=>1,'picnic_table'=>1],
    'sensory'=>['daytime'=>['noise'=>1]],'_answer_state'=>['amenity_picnic_table']];
$next = llama_rating_scale_convert_legacy_report_data($nested,$fields);
$assert($next['connectivity']===['overall'=>0,'att'=>5] && $next['sensory']['daytime']['noise']===0
    && $next['amenities']['wifi']===1 && $next['amenities']['picnic_table']===null
    && !isset($next['_answer_state']), 'Nested reports must not turn Unknown into No or zero.');
$assert(llama_rating_scale_convert_legacy_answer('unknown',null,true)===null
    && llama_rating_scale_convert_legacy_answer('unanswered',null,false)===null
    && llama_rating_scale_convert_legacy_answer('answered',1,true)===['state'=>'answered','value'=>0]
    && llama_rating_scale_convert_legacy_answer('answered',false,false)===['state'=>'answered','value'=>false],
    'Ledger conversion must retain explicit No/zero and drop missing information.');
$resource = ['toilet'=>['men'=>['facility_cleanliness'=>'1','facility_toilet_count'=>'1',
    'facility_toilet_paper'=>'unknown'],'women'=>['facility_cleanliness'=>'4']],
    'shower'=>['general'=>['facility_cleanliness'=>'1','service_access_notes'=>'unknown']]];
$resourceNext=llama_rating_scale_convert_legacy_resource($resource,llama_resource_experience_manifest());
$assert($resourceNext['toilet']['men']===['facility_cleanliness'=>'0','facility_toilet_count'=>'1']
    && $resourceNext['toilet']['women']['facility_cleanliness']==='4'
    && $resourceNext['shower']['general']===['facility_cleanliness'=>'0','service_access_notes'=>'unknown'],
    'Only exact Resource rating occurrences and intentional Unknown choices may change.');
$historic=['fields'=>['retired_rating'=>['type'=>'rating'],'retired_select'=>['type'=>'select']]];
$assert(llama_rating_scale_snapshot_rating_keys($historic)===['retired_rating'=>true],
    'Historical rating identity comes from its own schema, not current field names.');
echo 'PASS: rating migration inventory (' . count($keys) . ' registered rating keys, '
    . count($inventory['columns']) . ' legacy column/period destinations), 1-to-0 mapping, Unknown cleanup and historical schemas.' . PHP_EOL;
