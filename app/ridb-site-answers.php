<?php
declare(strict_types=1);

require_once __DIR__ . '/ridb-normalization.php';

/** Exact mapped structured attributes; do not interpret free-text observations. */
function llama_ridb_site_answer_map(): array
{
    return [
        'pets_allowed'=>['pets_allowed','bool'],
        'campfire_allowed'=>['campfire_allowed','bool'],
        'food_storage_required'=>['food_storage_required','bool'],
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

function llama_ridb_site_answer_value(string $kind,string $raw): ?string
{
    $value = strtolower(trim($raw));
    if ($kind === 'bool') {
        if (in_array($value,['y','yes','true','1','present','available'],true)) return '1';
        if (in_array($value,['n','no','false','0','none','not present','not available'],true)) return '0';
        return null;
    }
    if ($kind === 'time') {
        return llama_ridb_exact_time($raw);
    }
    if ($kind === 'reservation') {
        return match (llama_ridb_site_answer_value('bool',$raw)) {
            '1'=>'reservable', '0'=>'not_reservable', default=>null,
        };
    }
    if ($kind === 'seasonal_water') {
        if ($value === 'seasonal') return '2';
        return llama_ridb_site_answer_value('bool',$raw);
    }
    if ($kind === 'feet') {
        $feet=llama_ridb_length_feet($raw);
        return $feet===null?null:(string)$feet;
    }
    if ($kind === 'count') {
        $pattern = '/^(\\d+)$/D';
        if (!preg_match($pattern,$value,$matches) || (float)$matches[1] <= 0 || (float)$matches[1]>10000) return null;
        return (string)(0+$matches[1]);
    }
    if ($kind === 'surface') {
        // Do not collapse mixed or qualified surface descriptions to the first match.
        return in_array($value,['concrete','paved','asphalt','gravel','graded gravel','packed dirt','hard packed dirt',
            'dirt','sand','rock','grass','mixed'],true) ? llama_place_report_campsite_surface_form_value($raw) : null;
    }
    if ($kind === 'electric') {
        if (llama_ridb_site_answer_value('bool',$raw)==='0') return 'none';
        // No inferred amperage from a generic Yes.
        if (!preg_match('~^(?:15|20|30|50)(?:\s*[/,+]\s*(?:15|20|30|50))*\s*(?:amp(?:s)?|a)?$~D',$value)) return null;
        preg_match_all('/15|20|30|50/',$value,$amps);
        $service = implode('-',array_values(array_intersect(['20','30','50'],array_map(static fn($a)=>$a==='15'?'20':$a,$amps[0])))).'a';
        // The canonical catalog has no 20 + 50 only choice.
        if (preg_match('/(?:15|20)/',$value) && str_contains($value,'50') && !str_contains($value,'30')) return null;
        return $service;
    }
    return null;
}


/** One source attribute can establish more than one exact questionnaire fact.
 * This contract is shared by the stored Site baseline and cached RIDB research.
 * Generic proximity and administrative metadata are not individual amenities.
 */
function llama_ridb_site_answer_entries(string $name, string $raw): array
{
    $nameKey=llama_ridb_normalization_key($name);
    $canonical=llama_ridb_normalization_match($name)['canonical']??'';
    $bool=llama_ridb_site_answer_value('bool',$raw);
    // Only exact endpoints of the approved 0–5 shade scale are established
    // by these categorical source values. Partial/yes has no exact rating.
    if ($canonical==='shade') {
        $shade=match(llama_ridb_normalization_key($raw)) {
            'NONE','NO SHADE','NO','UNSHADED'=>'0',
            'FULL','FULL SHADE','HEAVY','HEAVY SHADE'=>'5',
            default=>null,
        };
        return ['site_shade'=>$shade];
    }
    // An official ADA designation is separate from these physical details.
    // Generic Accessibility, Privacy and Quiet Area descriptions are not
    // evidence for any particular mobility or day/night sensory answer.
    $physical=match($nameKey) {
        'WHEELCHAIR FRIENDLY','WHEELCHAIR ACCESSIBLE'=>'wheelchair_friendly',
        'OUTDOOR MOBILITY DEVICE FRIENDLY','OUTDOOR MOBILITY DEVICE ACCESSIBLE'=>'mobility_device_friendly',
        'FLAT WALKING SURFACE'=>'flat_walking_surface',
        'STEP FREE ACCESS'=>'step_free_access',
        'ACCESSIBLE TOILET AT SITE','SITE ACCESSIBLE TOILET'=>'accessible_toilet',
        default=>null,
    };
    if ($physical!==null) return [$physical=>$bool];
    if (in_array($nameKey,['WALKING DISTANCE FROM VEHICLE','WALKING DISTANCE FROM PARKED VEHICLE'],true)) {
        return ['walking_distance_from_vehicle'=>llama_ridb_site_walking_distance($raw)];
    }
    if ($canonical==='checkin_time' || $canonical==='checkout_time') {
        $time=llama_ridb_site_answer_value('time',$raw);
        return $canonical==='checkin_time'
            ? ['check_in_begins'=>$time]
            : ['checkout_ends'=>$time];
    }
    if ($nameKey==='CAMPSITERESERVABLE') return ['site_reservation_method'=>llama_ridb_site_answer_value('reservation',$raw)];
    if ($nameKey==='ACCESSIBLE PICNIC TABLE' || $nameKey==='ACCESSIBLE PICNIC TABLES') {
        return $bool==='1' ? ['amenity_picnic_table'=>'1','accessible_picnic_table'=>'1']
            : ['accessible_picnic_table'=>$bool];
    }
    if (in_array($nameKey,['POTABLE WATER','DRINKING WATER','POTABLE WATER SEASONAL','DRINKING WATER SEASONAL'],true)) {
        $value=llama_ridb_site_answer_value('seasonal_water',$raw);
        if ($value==='1' && str_ends_with($nameKey,'SEASONAL')) $value='2';
        return ['site_potable_water'=>$value];
    }
    $directAccess=match($nameKey) {
        'DIRECT LAKE ACCESS','LAKE ACCESS FROM SITE'=>'site_lake_access',
        'DIRECT RIVER ACCESS','RIVER ACCESS FROM SITE'=>'site_river_access',
        'DIRECT TRAIL ACCESS','TRAIL ACCESS FROM SITE'=>'site_trail_access',
        default=>null,
    };
    if ($directAccess!==null) return [$directAccess=>$bool];
    // Llama Scout treats an explicit RIDB ring as its metal campfire ring
    // amenity. A generic fire pit or campfire permission is not a ring.
    if (in_array($nameKey,['FIRE RING','FIRE RINGS','CAMPFIRE RING','CAMPFIRE RINGS',
        'METAL FIRE RING','METAL FIRE RINGS','METAL CAMPFIRE RING','METAL CAMPFIRE RINGS'],true)) {
        return ['amenity_fire_ring'=>$bool??(in_array(llama_ridb_normalization_key($raw),
            ['METAL','METAL FIRE RING','METAL CAMPFIRE RING'],true)?'1':null)];
    }
    if ($canonical==='fire_ring') {
        return ['amenity_fire_ring'=>$bool==='0' ? '0' :
            (in_array(llama_ridb_normalization_key($raw),['METAL','METAL FIRE RING'],true)?'1':null)];
    }
    if ($canonical==='electric_hookup') {
        $service=llama_ridb_site_answer_value('electric',$raw);
        // A generic Yes establishes presence, not an amperage choice.
        return ['hookup_electric_service'=>$service];
    }
    if ($canonical==='full_hookup' && $bool==='1') return ['hookup_water'=>'1','hookup_sewer'=>'1','site_hookups_available'=>'1'];
    $entry=llama_ridb_site_answer_map()[$canonical]??null;
    if ($entry===null) return [];
    [$key,$kind]=$entry;
    return [$key=>llama_ridb_site_answer_value($kind,$raw)];
}

/** A blank source is not an answer. Explicit invalid values and conflicts are
 * reported separately so one valid alias cannot conceal a disagreement. */
function llama_ridb_site_answer_extract(array $records): array
{
    $values=[];
    foreach ($records as $record) {
        $source=(string)($record['label']??'');
        foreach ($record['attrs']??[] as $attr) {
            $name=trim((string)($attr['attribute_name']??''));
            $raw=trim((string)($attr['attribute_value']??''));
            if ($name==='' || $raw==='') continue;
            foreach (llama_ridb_site_answer_entries($name,$raw) as $key=>$value) {
                $values[$key][]=['value'=>$value,'evidence'=>$name.': '.$raw,'source_label'=>$source];
            }
        }
        $reservable=$record['raw']['CampsiteReservable']??$record['raw']['campsiteReservable']??null;
        if (is_bool($reservable)||is_string($reservable)||is_int($reservable)) {
            $raw=is_bool($reservable)?($reservable?'true':'false'):(string)$reservable;
            $values['site_reservation_method'][]=['value'=>llama_ridb_site_answer_value('reservation',$raw),
                'evidence'=>'CampsiteReservable: '.$raw,'source_label'=>$source];
        }
        $accessible=$record['raw']['CampsiteAccessible']??$record['raw']['campsiteAccessible']??null;
        if (is_bool($accessible)||is_string($accessible)||is_int($accessible)) {
            $raw=is_bool($accessible)?($accessible?'true':'false'):(string)$accessible;
            $values['site_accessible'][]=['value'=>llama_ridb_site_answer_value('bool',$raw),
                'evidence'=>'CampsiteAccessible: '.$raw,'source_label'=>$source];
        }
    }
    $facts=[];$blocked=[];$reasons=[];
    foreach ($values as $key=>$rows) {
        $distinct=[];
        foreach ($rows as $row) if (!in_array($row['value'],$distinct,true)) $distinct[]=$row['value'];
        if (count($distinct)>1 || $rows[0]['value']===null) {
            $blocked[$key]=true;
            $reasons[$key]=count($distinct)>1?'conflicting_values':'untranslatable_value';
            continue;
        }
        $facts[$key]=$rows[0];
    }
    // A positive accessible-table answer cannot survive a conflicting or
    // negative parent table answer.
    if (($facts['accessible_picnic_table']['value']??null)==='1'
        && ($facts['amenity_picnic_table']['value']??null)!=='1') {
        unset($facts['accessible_picnic_table']);
        $blocked['accessible_picnic_table']=true;
        $reasons['accessible_picnic_table']='conflicting_parent';
    }
    // A documented check-in/out time establishes a timed check-in/out
    // requirement; it says nothing about whether a staffed desk is involved.
    foreach (['check_in_begins'=>'check_in_required','checkout_ends'=>'check_out_required'] as $time=>$parent) {
        if (isset($facts[$time])) $facts[$parent]=array_replace($facts[$time],['value'=>'1']);
    }
    return ['facts'=>$facts,'blocked'=>$blocked,'reasons'=>$reasons];
}

/** Only exact individual Site amenities are added to the existing baseline.
 * Existing structured dimensions and hookup facts still use their canonical
 * columns until the next migration-free parser audit. */
function llama_ridb_site_feature_answer_keys(): array
{
    return ['amenity_picnic_table','accessible_picnic_table','amenity_fire_ring',
        'amenity_grill','amenity_bear_box','amenity_lantern_post','site_potable_water',
        'site_lake_access','site_river_access','site_trail_access',
        'pets_allowed','campfire_allowed','food_storage_required','check_in_required','check_in_begins',
        'check_out_required','checkout_ends','site_reservation_method',
        'site_shade','wheelchair_friendly','mobility_device_friendly','flat_walking_surface',
        'step_free_access','accessible_toilet','walking_distance_from_vehicle'];
}

function llama_ridb_site_feature_answers(array $site): array
{
    $attrs=[];
    foreach ($site['features']??[] as $feature) {
        if ((int)($feature['is_active']??1)!==1) continue;
        $provider=strtolower(trim((string)($feature['source_provider']??'')));
        if (!in_array($provider,['ridb','recreation.gov / ridb'],true)) continue;
        $name=trim((string)($feature['qualifier']??''));
        $canonical=llama_ridb_normalization_match($name)['canonical']??null;
        $key=(string)($feature['feature_key']??'');
        if ($key==='ridb_reservable') { $name='CampsiteReservable'; }
        elseif ($name==='' || ($key!=='source_attribute' && $key!==$canonical)) continue;
        $attrs[]=['attribute_name'=>$name,'attribute_value'=>$feature['feature_value']??''];
    }
    // Older imports stored the time only in the structured facts row.
    // Do not fall back to that lossy summary when original source rows exist.
    foreach (['checkin_time'=>'Check-in Time','checkout_time'=>'Check-out Time'] as $key=>$name) {
        $found=false;
        foreach ($attrs as $attr) {
            if ((llama_ridb_normalization_match($attr['attribute_name'])['canonical']??'')===$key) { $found=true; break; }
        }
        if (!$found && in_array(strtolower(trim((string)($site['source_provider']??''))),['ridb','recreation.gov / ridb'],true)
            && trim((string)($site[$key]??''))!=='') $attrs[]=['attribute_name'=>$name,'attribute_value'=>$site[$key]];
    }
    // Older imports retained shade in a dedicated source-value column.
    // Original attributes, when present, take precedence over that summary.
    $hasShade=false;
    foreach ($attrs as $attr) {
        if ((llama_ridb_normalization_match($attr['attribute_name'])['canonical']??'')==='shade') { $hasShade=true; break; }
    }
    if (!$hasShade && in_array(strtolower(trim((string)($site['source_provider']??''))),['ridb','recreation.gov / ridb'],true)
        && trim((string)($site['shade_source_value']??''))!=='') {
        $attrs[]=['attribute_name'=>'Shade','attribute_value'=>$site['shade_source_value']];
    }
    $result=llama_ridb_site_answer_extract([['attrs'=>$attrs,'raw'=>[]]]);
    $keys=array_fill_keys(llama_ridb_site_feature_answer_keys(),true);
    foreach (['facts','blocked','reasons'] as $part) $result[$part]=array_intersect_key($result[$part],$keys);
    return $result;
}


/** Consensus over every nonempty source row, not the first attribute. */
function llama_ridb_site_consensus(array $rows,string $kind): ?string
{
    $values=[];
    foreach ($rows as $row) {
        $raw=trim((string)($row['value']??''));
        if ($raw==='') continue;
        $value=llama_ridb_site_answer_value($kind,$raw);
        if ($value===null) return null;
        if (!in_array($value,$values,true)) $values[]=$value;
    }
    return count($values)===1?$values[0]:null;
}

/** Positive evidence for equipment, not assumed absence of omitted types. */
function llama_ridb_site_equipment_permissions(array $site): array
{
    $answers=[];
    foreach ($site['features']??[] as $feature) {
        if (($feature['feature_key']??'')!=='permitted_equipment' || (int)($feature['is_active']??1)!==1) continue;
        $provider=strtolower(trim((string)($feature['source_provider']??'')));
        if (!in_array($provider,['ridb','recreation.gov / ridb'],true)) continue;
        $name=llama_ridb_normalization_key((string)($feature['feature_value']??''));
        if (preg_match('/^TENTS?(?: |$)/',$name)) $answers['tent_camping_suitable']='1';
        if (in_array($name,['RV','RV MOTORHOME','MOTORHOME','MOTOR HOME','CAMPER VAN'],true)) $answers['rv_suitable']='1';
        if (in_array($name,['TRAILER','TRAVEL TRAILER','CAMPING TRAILER','TRAVEL TRAILER CAMPING TRAILER','FIFTH WHEEL','POP UP','POP UP CAMPER'],true)) $answers['trailer_suitable']='1';
    }
    return $answers;
}

/** Site type is explicit electricity evidence, not a water/sewer claim. */
function llama_ridb_site_type_electric(string $raw): ?string
{
    $type=llama_ridb_normalization_key($raw);
    if (preg_match('/\b(?:NON ?ELECTRIC|NO ELECTRIC)\b/',$type)) return '0';
    if (preg_match('/\bELECTRIC\b/',$type)) return '1';
    return null;
}

/** Shared structured hookup interpretation; reject conflicting explicit evidence. */
function llama_ridb_site_hookup_evidence(array $mapped,string $rawType): array
{
    $evidence=['electric'=>[],'water'=>[],'sewer'=>[]];
    $services=[];
    foreach ($mapped['electric_hookup']??[] as $row) {
        $raw=trim((string)($row['value']??''));
        if ($raw==='') continue;
        $bool=llama_ridb_site_answer_value('bool',$raw);
        $service=llama_ridb_site_answer_value('electric',$raw);
        $evidence['electric'][]=$bool??($service!==null?'1':null);
        if ($bool!=='1') $services[]=$service;
    }
    foreach (['water','sewer'] as $key) foreach ($mapped[$key.'_hookup']??[] as $row) {
        $raw=trim((string)($row['value']??''));
        if ($raw!=='') $evidence[$key][]=llama_ridb_site_answer_value('bool',$raw);
    }
    foreach ($mapped['full_hookup']??[] as $row) {
        if (llama_ridb_site_answer_value('bool',(string)($row['value']??''))==='1') {
            foreach ($evidence as &$values) $values[]='1';
            unset($values);
        }
    }
    $type=llama_ridb_site_type_electric($rawType);
    if ($type!==null) $evidence['electric'][]=$type;
    $consensus=static function(array $values):?string {
        if (!$values || in_array(null,$values,true) || count(array_unique($values))!==1) return null;
        return $values[0];
    };
    $result=[];
    foreach ($evidence as $key=>$values) $result[$key]=$consensus($values);
    $result['observed']=array_keys(array_filter($evidence));
    $result['service']=$result['electric']==='0'?'none':($result['electric']==='1'?$consensus($services):null);
    return $result;
}


/** Only explicit vehicle-to-Site distance, with a stated unit. Do not
 * reinterpret hike length, driveway length, or proximity to water. */
function llama_ridb_site_walking_distance(string $raw): ?string
{
    $text=strtolower(trim($raw));
    if (in_array($text,['at vehicle','beside vehicle','at / beside vehicle'],true)) return 'at-vehicle';
    if (!preg_match('/^(\d+(?:\.\d+)?)\s*(ft\.?|feet|foot|m|meters?|metres?)$/D',$text,$m)) return null;
    $feet=(float)$m[1]*(in_array($m[2],['ft','ft.','feet','foot'],true)?1:1/0.3048);
    if (!is_finite($feet)) return null;
    return match(true) {
        $feet===0.0=>'at-vehicle',
        $feet<50=>'under-50-ft',
        $feet<100=>'50-100-ft',
        $feet<250=>'100-250-ft',
        $feet<500=>'250-500-ft',
        default=>'500-plus-ft',
    };
}
