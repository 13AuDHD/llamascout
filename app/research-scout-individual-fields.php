<?php
declare(strict_types=1);
require_once __DIR__ . '/research-scout-pilot.php';
require_once __DIR__ . '/ridb-normalization.php';

/** Exact mapped structured attributes; do not interpret free-text observations. */
function llama_research_individual_attribute_map(): array
{
    return [
        'picnic_table'=>['amenity_picnic_table','bool'],
        'fire_ring'=>['amenity_fire_ring','bool'],
        'grill'=>['amenity_grill','bool'],
        'food_storage'=>['amenity_bear_box','bool'],
        'lantern_post'=>['amenity_lantern_post','bool'],
        'tent_pad_present'=>['tent_pad','bool'],
        'water_hookup'=>['hookup_water','bool'],
        'sewer_hookup'=>['hookup_sewer','bool'],
        'electric_hookup'=>['hookup_electric_service','electric'],
        'parking_surface'=>['parking_surface','surface'],
        'parking_length'=>['parking_length_feet','feet'],
        'site_length'=>['site_length_feet','feet'],
        'site_width'=>['site_width_feet','feet'],
        'overhead_clearance'=>['overhead_clearance_feet','feet'],
        'max_vehicle_length'=>['max_combined_length_feet','feet'],
        'max_motorhome_length'=>['max_motorhome_length_feet','feet'],
        'max_trailer_length'=>['max_trailer_length_feet','feet'],
        'tent_pad_length'=>['tent_pad_length_feet','feet'],
        'tent_pad_width'=>['tent_pad_width_feet','feet'],
        'max_people'=>['max_people','count'],
        'max_vehicles'=>['vehicle_capacity','count'],
    ];
}

function llama_research_individual_site_fields(bool $broad=false): array
{
    $editable = array_fill_keys(admin_place_campsite_field_keys(),true);
    $fields = [];
    foreach (llama_place_report_fields_for_scope('site') as $key=>$field) {
        if (!isset($editable[$key])) continue;
        $question = llama_research_inventory_question($field,'site',$broad);
        if ($question !== null) $fields[$key] = $question;
    }
    return $fields;
}

function llama_research_individual_value(string $kind,string $raw): ?string
{
    $value = strtolower(trim($raw));
    if ($kind === 'bool') {
        if (in_array($value,['yes','true','1','present','available'],true)) return '1';
        if (in_array($value,['no','false','0','none','not present','not available'],true)) return '0';
        return null;
    }
    if ($kind === 'feet' || $kind === 'count') {
        $pattern = $kind === 'feet' ? '/^(\d+(?:\.\d+)?)\s*(?:ft\.?|feet|foot|\\x27)?$/D' : '/^(\d+)$/D';
        if (!preg_match($pattern,$value,$matches) || (float)$matches[1] <= 0 || (float)$matches[1]>10000) return null;
        return (string)(0+$matches[1]);
    }
    if ($kind === 'surface') {
        // Do not collapse mixed or qualified surface descriptions to the first match.
        return in_array($value,['concrete','paved','asphalt','gravel','graded gravel','packed dirt','hard packed dirt',
            'dirt','sand','rock','grass','mixed'],true) ? llama_place_report_campsite_surface_form_value($raw) : null;
    }
    if ($kind === 'electric') {
        if (in_array($value,['no','false','0','none','not available'],true)) return 'none';
        // No inferred amperage from a generic Yes.
        if (!preg_match('~^(?:15|20|30|50)(?:\s*[/,+]\s*(?:15|20|30|50))*\s*(?:amp(?:s)?|a)?$~D',$value)) return null;
        $service = llama_place_report_campsite_electric_service_form_value($raw);
        // The canonical catalog has no 20 + 50 only choice.
        if (preg_match('/(?:15|20)/',$value) && str_contains($value,'50') && !str_contains($value,'30')) return null;
        return $service;
    }
    return null;
}

/** Each supported value has exact attribute evidence; conflicting or ambiguous
 * duplicate attributes are omitted, not resolved by first-row precedence. */
function llama_research_individual_extract(array $attrs,array $record): array
{
    $facts = llama_research_individual_group_extract([['raw'=>$record,'attrs'=>$attrs]])['facts'];
    foreach ($facts as &$fact) unset($fact['source_label']);
    unset($fact);
    return $facts;
}

/** Unparseable explicit values and disagreements are not missing answers. */
function llama_research_individual_group_extract(array $records): array
{
    $map = llama_research_individual_attribute_map();
    $values = [];
    foreach ($records as $record) {
    $source = (string)($record['label'] ?? '');
    foreach ($record['attrs'] as $attr) {
        $name = trim((string)($attr['attribute_name'] ?? ''));
        $raw = trim((string)($attr['attribute_value'] ?? ''));
        if ($name === '' || $raw === '') continue;
        $match = llama_ridb_normalization_match($name);
        $entry = $map[$match['canonical'] ?? ''] ?? null;
        if (!$entry) continue;
        [$key,$kind] = $entry;
        $value = llama_research_individual_value($kind,$raw);
        $values[$key][] = ['value'=>$value,'evidence'=>$name.': '.$raw,'source_label'=>$source];
    }
    $accessible = $record['raw']['CampsiteAccessible'] ?? $record['raw']['campsiteAccessible'] ?? null;
    if (is_bool($accessible) || is_string($accessible) || is_int($accessible)) {
        $raw = is_bool($accessible) ? ($accessible ? 'true' : 'false') : (string)$accessible;
        $values['site_accessible'][] = ['value'=>llama_research_individual_value('bool',$raw),'evidence'=>'CampsiteAccessible: '.$raw,'source_label'=>$source];
    }
    }
    $result = [];
    $blocked = [];
    foreach ($values as $key=>$rows) {
        $first = $rows[0];
        if ($first['value'] === null) { $blocked[$key] = true; continue; }
        foreach ($rows as $row) {
            if ($row['value'] !== $first['value']) { $blocked[$key] = true; continue 2; }
        }
        $result[$key] = $first;
    }
    return ['facts'=>$result,'blocked'=>$blocked];
}
