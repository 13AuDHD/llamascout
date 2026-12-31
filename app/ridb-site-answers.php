<?php
declare(strict_types=1);

require_once __DIR__ . '/ridb-normalization.php';

/** Combine both RIDB Site attribute representations, preserving explicit
 * false and conflicting values. The normal importer and coverage use this
 * same source set. */
function llama_ridb_site_attribute_rows(array $raw,array $rows): array
{
    foreach (['ATTRIBUTES','Attributes','attributes'] as $key) {
        $embedded=$raw[$key]??null;
        if (!is_array($embedded) || !$embedded) continue;
        if (isset($embedded['AttributeName']) || isset($embedded['AttributeKey']) || isset($embedded['attributeName'])) $embedded=[$embedded];
        foreach ($embedded as $attribute) if (is_array($attribute)) $rows[]=$attribute;
    }
    $unique=[];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $name=$row['AttributeName']??$row['AttributeKey']??$row['attributeName']??$row['attribute_name']??'';
        $value=$row['AttributeValue']??$row['AttributeText']??$row['attributeValue']??$row['attribute_value']??'';
        if (!is_scalar($name) || !is_scalar($value)) continue;
        $name=trim((string)$name);
        $value=is_bool($value)?($value?'Yes':'No'):trim((string)$value);
        if ($name==='') continue;
        $unique[serialize([$name,$value])]=['attribute_name'=>$name,'attribute_value'=>$value];
    }
    return array_values($unique);
}

/** Keep obviously contradictory ordinary-site vehicle counts as raw source
 * evidence, not a normalized capacity. Never infer a replacement number.
 * Group parking and modest vehicle/trailer combinations are not suppressed. */
function llama_ridb_vehicle_capacity_suspicious(mixed $people,mixed $vehicles,mixed $size=null,string $rawType=''): bool
{
    if (!is_numeric($people)||!is_numeric($vehicles)||(float)$people<=0
        ||(float)$vehicles<25||(float)$vehicles<=(float)$people) return false;
    $size=strtolower(trim((string)$size));
    if ($size==='group'||preg_match('/\bGROUP\b/i',$rawType)) return false;
    return in_array($size,['single','double','triple'],true)
        ||preg_match('/\b(?:STANDARD|TENT|RV|EQUESTRIAN)\b/i',$rawType)===1;
}

/** Guard older summaries only when the recorded provider is RIDB. */
function llama_ridb_site_vehicle_capacity_suspicious(array $site): bool
{
    $provider=strtolower(trim((string)($site['source_provider']??'')));
    if (!in_array($provider,['ridb','recreation.gov / ridb','recreation.gov'],true)) return false;
    $size=null;
    foreach ($site['features']??[] as $feature) {
        if (($feature['feature_key']??'')==='capacity_size_rating' && (int)($feature['is_active']??1)===1) {
            $size=$feature['feature_value']??null;
            if (strtolower(trim((string)$size))==='group') break;
        }
    }
    return llama_ridb_vehicle_capacity_suspicious($site['max_people']??null,$site['max_vehicles']??null,$size,(string)($site['raw_site_type']??''));
}

/** Exact mapped structured attributes; do not interpret free-text observations. */
function llama_ridb_site_answer_map(): array
{
    return [
        'pets_allowed'=>['pets_allowed','bool'],
        'campfire_allowed'=>['campfire_allowed','bool'],
        'food_storage_required'=>['food_storage_required','bool'],
        'picnic_table'=>['amenity_picnic_table','amenity'],
        'grill'=>['amenity_grill','amenity'],
        'food_storage'=>['amenity_bear_box','amenity'],
        'lantern_post'=>['amenity_lantern_post','amenity'],
        'tent_pad_present'=>['tent_pad','bool'],
        'water_hookup'=>['hookup_water','bool'],
        'sewer_hookup'=>['hookup_sewer','bool'],
        'parking_surface'=>['parking_surface','surface'],
        'parking_grade'=>['parking_grade','grade'],
        'capacity_size_rating'=>['capacity_size_rating','capacity_size'],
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
        $bool=llama_ridb_exact_bool($raw);
        return $bool===null?null:($bool?'1':'0');
    }
    if ($kind === 'amenity') {
        $bool=llama_ridb_site_answer_value('bool',$raw);
        if ($bool!==null) return $bool;
        // A positive equipment count is affirmative evidence, not a rating.
        if (preg_match('/^\d+$/D',$value)) return (float)$value>0?'1':'0';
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
    if ($kind === 'capacity_size') {
        return in_array($value,['single','double','triple','group'],true)?ucfirst($value):null;
    }
    if ($kind === 'grade') {
        return match (llama_ridb_normalization_key($raw)) {
            'LEVEL','FLAT'=>'level',
            'SLIGHT','SLIGHT GRADE'=>'slight',
            'MODERATE','MODERATE GRADE'=>'moderate',
            'STEEP','STEEP GRADE'=>'steep',
            'VERY STEEP','VERY STEEP GRADE'=>'very-steep',
            'VARIES','VARIABLE'=>'varies',
            default=>null,
        };
    }
    if ($kind === 'surface') {
        // Exact aliases only; loose gravel is distinct from graded gravel.
        return match (llama_ridb_normalization_key($raw)) {
            'PAVED','ASPHALT','PAVED ASPHALT'=>'paved',
            'CONCRETE'=>'concrete',
            'GRAVEL','GRADED GRAVEL'=>'graded-gravel',
            'LOOSE GRAVEL'=>'loose-gravel',
            'PACKED DIRT','HARD PACKED DIRT','HARDPACK','HARD PACK'=>'hard-packed-dirt',
            'DIRT','EARTH'=>'dirt',
            'SAND','SANDY'=>'sand',
            'ROCK','ROCKY','BEDROCK'=>'rock',
            'GRASS','GRASSY'=>'grass',
            'MIXED','MIXED SURFACE'=>'mixed',
            default=>null,
        };
    }
    if ($kind === 'electric') {
        if (llama_ridb_site_answer_value('bool',$raw)==='0') return 'none';
        // Strip repeated unit words, then accept only a complete list of
        // supported amperages, not arbitrary numbers in descriptive notes.
        $ampsText=preg_replace('/\b(?:amperes?|amps?|ampere|a)\b/i','',$value);
        $ampsText=preg_replace('/(?<=\d)(?:amperes?|amps?|a)\b/i','',$ampsText);
        $ampsText=preg_replace('/\b(?:and|or)\b|&/i','/',$ampsText);
        $ampsText=trim($ampsText);
        if (!preg_match('~^(?:15|20|30|50)(?:\s*[/,+-]\s*(?:15|20|30|50))*$~D',$ampsText)) return null;
        preg_match_all('/15|20|30|50/',$ampsText,$amps);
        return implode('-',array_values(array_intersect(['20','30','50'],array_map(static fn($a)=>$a==='15'?'20':$a,$amps[0])))).'a';
    }
    return null;
}


/** RIDB publishes some explicit amenity and hookup entries as a name/value
 * pair (e.g. Picnic Table: Picnic Table, GRILLS: Grills). Translate only
 * recognized labels for the same physical feature, never arbitrary text. */
function llama_ridb_site_presence_value(string $canonical,string $raw,string $kind='bool'): ?string
{
    $value=llama_ridb_site_answer_value($kind,$raw);
    if ($value!==null) return $value;
    $label=llama_ridb_normalization_match($raw)['canonical']??'';
    if (in_array($canonical,['electric_hookup','electricity_available'],true)) {
        return in_array($label,['electric_hookup','electricity_available'],true)?'1':null;
    }
    return in_array($canonical,['picnic_table','grill','food_storage','lantern_post','fire_ring',
        'water_hookup','sewer_hookup','full_hookup'],true)&&$label===$canonical?'1':null;
}

/** Explicit individual Site access labels; generic proximity is not access. */
function llama_ridb_site_direct_access_key(string $name): ?string
{
    return match(llama_ridb_normalization_key($name)) {
        'DIRECT LAKE ACCESS','LAKE ACCESS FROM SITE','LAKE ACCESS AT SITE','LAKE ACCESS'=>'site_lake_access',
        'DIRECT RIVER ACCESS','RIVER ACCESS FROM SITE','RIVER ACCESS AT SITE','RIVER ACCESS'=>'site_river_access',
        'DIRECT TRAIL ACCESS','TRAIL ACCESS FROM SITE','TRAIL ACCESS AT SITE','TRAIL ACCESS'=>'site_trail_access',
        default=>null,
    };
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
    if ($canonical==='double_driveway') {
        // No does not establish single parking: triple/group may be possible.
        return ['parking_size'=>$bool==='1'?'double':null];
    }
    if ($canonical==='parking_type') {
        $style=match(llama_ridb_normalization_key($raw)) {
            'BACK IN'=>'back_in','PULL THROUGH','PULL THRU'=>'pull_through',
            'PARALLEL','PARALLEL PARKING'=>'parallel','PULL IN','FRONT IN'=>'pull_in',
            default=>null,
        };
        $answers=[];
        foreach (['back_in','pull_through','parallel'] as $key) $answers[$key]=$style===null?null:($style===$key?'1':'0');
        return $answers;
    }
    // Only exact endpoints of the approved 0–5 shade scale are established
    // by these categorical source values. Partial/yes has no exact rating.
    if ($canonical==='shade') {
        $shade=match(llama_ridb_normalization_key($raw)) {
            'NONE','NO SHADE','NO','UNSHADED'=>'0',
            'FULL','FULL SHADE','HEAVY','HEAVY SHADE'=>'5',
            default=>null,
        };
        return ['environment_shade'=>$shade];
    }
    // Explicit physical details take precedence over designation-derived
    // defaults. Generic privacy and quiet-area descriptions are not ratings.
    $physical=match($nameKey) {
        'WHEELCHAIR FRIENDLY','WHEELCHAIR ACCESSIBLE','WHEELCHAIR USABLE','WHEELCHAIR USEABLE'=>'wheelchair_friendly',
        'OUTDOOR MOBILITY DEVICE FRIENDLY','OUTDOOR MOBILITY DEVICE ACCESSIBLE'=>'mobility_device_friendly',
        'FLAT WALKING SURFACE'=>'flat_walking_surface',
        'STEP FREE ACCESS','STEP FREE','NO STEPS'=>'step_free_access',
        'ACCESSIBLE TOILET AT SITE','SITE ACCESSIBLE TOILET','ACCESSIBLE TOILET','ACCESSIBLE TOILETS',
        'ACCESSIBLE PIT TOILETS','ACCESSIBLE FLUSH TOILETS','ACCESSIBLE VAULT TOILETS'=>'accessible_toilet',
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
    if (in_array($nameKey,['CAMPSITEACCESSIBLE','CAMPSITE ACCESSIBLE','ADA ACCESSIBLE','ADA ACCESSIBLE SITE','ACCESSIBLE SITE'],true)) return ['site_accessible'=>$bool];
    if ($nameKey==='CAMPSITERESERVABLE') return ['site_reservation_method'=>llama_ridb_site_answer_value('reservation',$raw)];
    if (in_array($nameKey,['ACCESSIBLE PICNIC TABLE','ACCESSIBLE PICNIC TABLES','ADA PICNIC TABLE','ADA PICNIC TABLES'],true)) {
        $present=llama_ridb_site_answer_value('amenity',$raw);
        if ($present===null && in_array(llama_ridb_normalization_key($raw),
            ['ACCESSIBLE PICNIC TABLE','ACCESSIBLE PICNIC TABLES','ADA PICNIC TABLE','ADA PICNIC TABLES'],true)) $present='1';
        return $present==='1' ? ['amenity_picnic_table'=>'1','accessible_picnic_table'=>'1']
            : ['accessible_picnic_table'=>$present];
    }
    if (in_array($nameKey,['POTABLE WATER','DRINKING WATER','POTABLE WATER SEASONAL','DRINKING WATER SEASONAL','DRINKING WATER HAND PUMP','DRINKING WATER PEAK SEASON','POTABLE WATER PEAK SEASON'],true)) {
        $value=llama_ridb_site_answer_value('seasonal_water',$raw);
        if ($value==='1' && (str_ends_with($nameKey,'SEASONAL') || str_ends_with($nameKey,'PEAK SEASON'))) $value='2';
        return ['site_potable_water'=>$value];
    }
    $directAccess=llama_ridb_site_direct_access_key($name);
    if ($directAccess!==null) return [$directAccess=>$bool??(llama_ridb_site_direct_access_key($raw)===$directAccess?'1':null)];
    // Owner policy: imported RIDB rings/pits are developed fire-ring
    // equipment. This does not apply to manually scouted rock rings.
    if ($canonical==='fire_ring') {
        return ['amenity_fire_ring'=>llama_ridb_site_presence_value($canonical,$raw,'amenity')
            ??(in_array(llama_ridb_normalization_key($raw),['METAL','METAL FIRE RING','METAL CAMPFIRE RING','FIRE RING','FIRE PIT'],true)?'1':null)];
    }
    if (in_array($canonical,['electric_hookup','electricity_available','electric_amperage'],true)) {
        $service=llama_ridb_site_answer_value('electric',$raw);
        $present=llama_ridb_site_presence_value($canonical,$raw);
        return ['hookup_electric_service'=>$service??($present==='1'?'unspecified':null),
            'site_hookups_available'=>($present==='1'||($service!==null&&$service!=='none'))?'1':null];
    }
    if ($canonical==='hookups_available') return ['site_hookups_available'=>$bool];
    if ($canonical==='full_hookup' && llama_ridb_site_presence_value($canonical,$raw)==='1') return ['hookup_water'=>'1','hookup_sewer'=>'1','hookup_electric_service'=>'unspecified','site_hookups_available'=>'1'];
    $entry=llama_ridb_site_answer_map()[$canonical]??null;
    if ($entry===null) return [];
    [$key,$kind]=$entry;
    return [$key=>in_array($kind,['amenity','bool'],true)?llama_ridb_site_presence_value($canonical,$raw,$kind):llama_ridb_site_answer_value($kind,$raw)];
}

/** A blank source is not an answer. Explicit invalid values and conflicts are
 * reported separately so one valid alias cannot conceal a disagreement. */
function llama_ridb_site_answer_extract(array $records): array
{
    $values=[];$utilityRows=[];$siteTypes=[];$equipment=[];
    foreach ($records as $record) {
        $source=(string)($record['label']??'');
        $siteTypes[]=(string)($record['raw']['CampsiteType']??$record['raw']['campsiteType']??'');
        foreach (llama_ridb_site_equipment_features($record['raw']??[]) as $feature) $equipment[]=$feature+['source_provider'=>'ridb'];
        // RIDB publishes separate MaxLength values for explicitly permitted equipment.
        // An RV and a trailer limit are not driveway length or combined vehicle length.
        foreach (['PERMITTEDEQUIPMENT','PermittedEquipment','permittedEquipment'] as $equipmentKey) {
            $items=$record['raw'][$equipmentKey]??[];
            if (!is_array($items)) continue;
            if (isset($items['EquipmentName']) || isset($items['equipmentName'])) $items=[$items];
            foreach ($items as $item) {
                if (!is_array($item)) continue;
                $name=trim((string)($item['EquipmentName']??$item['equipmentName']??''));
                $key=match(llama_ridb_site_equipment_setup($name)) {
                    'motorhome'=>'max_motorhome_length_feet', 'travel_trailer'=>'max_trailer_length_feet',
                    default=>null,
                };
                $length=$item['MaxLength']??$item['maxLength']??null;
                if ($key===null || $length===null || $length==='') continue;
                $feet=llama_ridb_length_feet($length);
                $values[$key][]=['value'=>$feet===null?null:(string)$feet,
                    'evidence'=>'RIDB permitted equipment '.$name.': maximum length '.(is_scalar($length)?(string)$length:'invalid').' ft',
                    'source_label'=>$source];
            }
        }
        foreach (llama_ridb_site_attribute_rows($record['raw']??[],$record['attrs']??[]) as $attr) {
            $name=trim((string)($attr['attribute_name']??''));
            $raw=trim((string)($attr['attribute_value']??''));
            if ($name==='' || $raw==='') continue;
            $canonical=llama_ridb_normalization_match($name)['canonical']??'';
            if (in_array($canonical,llama_ridb_site_utility_keys(),true)) {
                $utilityRows[$canonical][]=['name'=>$name,'value'=>$raw];
                continue;
            }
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
    if (llama_ridb_vehicle_capacity_suspicious($facts['max_people']['value']??null,
        $facts['vehicle_capacity']['value']??null,$facts['capacity_size_rating']['value']??null,implode(' ',$siteTypes))) {
        unset($facts['vehicle_capacity']);
        $blocked['vehicle_capacity']=true;
        $reasons['vehicle_capacity']='implausible_vehicle_capacity';
    }
    // Resolve utilities jointly, rather than treating Yes and a separate
    // exact amperage as conflicting answers to the same question.
    $typeEvidence=array_values(array_unique(array_filter(array_map('llama_ridb_site_type_electric',$siteTypes),static fn($v)=>$v!==null)));
    $type=count($typeEvidence)===1?($typeEvidence[0]==='1'?'ELECTRIC':'NONELECTRIC'):'';
    $utility=llama_ridb_site_hookup_evidence($utilityRows,$type);
    foreach (llama_ridb_site_utility_answers($utility) as $key=>$value) {
        $facts[$key]=['value'=>$value,'evidence'=>'RIDB Site utility attributes / Site type','source_label'=>'RIDB Site'];
    }
    foreach (['electric'=>'hookup_electric_service','water'=>'hookup_water','sewer'=>'hookup_sewer'] as $utilityKey=>$answerKey) {
        if (in_array($utilityKey,$utility['observed'],true) && !isset($facts[$answerKey])) {
            $blocked[$answerKey]=true;$reasons[$answerKey]='conflicting_or_untranslatable_value';
        }
    }
    $permissions=llama_ridb_site_equipment_permissions(['features'=>$equipment]);
    if (isset($permissions['site_allowed_setups'])) $facts['site_allowed_setups']=[
        'value'=>$permissions['site_allowed_setups'],'evidence'=>'RIDB permitted equipment: '.implode(', ',array_column($equipment,'feature_value')),
        'source_label'=>'RIDB Site'];
    foreach (['rv_suitable','tent_camping_suitable'] as $key) {
        if (isset($permissions[$key]) && !isset($facts[$key]) && !isset($blocked[$key])) {
            $facts[$key]=['value'=>$permissions[$key],
                'evidence'=>'RIDB permitted equipment: '.implode(', ',array_column($equipment,'feature_value')),
                'source_label'=>'RIDB Site'];
        }
    }
    // An officially accessible RIDB Site supplies provider-derived defaults
    // for wheelchair/step-free access and a confirmed present picnic table.
    // Explicit Site details (including negatives/conflicts) take precedence.
    if (($facts['site_accessible']['value']??null)==='1') {
        foreach (['wheelchair_friendly','step_free_access','accessible_picnic_table'] as $key) {
            if (isset($values[$key])) continue;
            if ($key==='accessible_picnic_table' && ($facts['amenity_picnic_table']['value']??null)!=='1') continue;
            $facts[$key]=array_replace($facts['site_accessible'],[
                'value'=>'1','evidence'=>'RIDB accessible Site designation (inferred default)'
                    .($key==='accessible_picnic_table'?'; '.$facts['amenity_picnic_table']['evidence']:'')]);
        }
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

/** Raw exact Site answers take precedence over legacy summary columns.
 * Utilities and combined/individual vehicle lengths have separate resolvers. */
function llama_ridb_site_feature_answer_keys(): array
{
    return ['site_accessible','amenity_picnic_table','accessible_picnic_table','amenity_fire_ring',
        'amenity_grill','amenity_bear_box','amenity_lantern_post','site_potable_water',
        'site_lake_access','site_river_access','site_trail_access',
        'pets_allowed','campfire_allowed','food_storage_required','check_in_required','check_in_begins',
        'check_out_required','checkout_ends','site_reservation_method',
        'environment_shade','wheelchair_friendly','mobility_device_friendly','flat_walking_surface',
        'step_free_access','accessible_toilet','walking_distance_from_vehicle',
        'parking_size','capacity_size_rating','back_in','pull_through','parallel',
        'site_length_feet','site_width_feet','parking_length_feet','overhead_clearance_feet',
        'tent_pad_length_feet','tent_pad_width_feet','max_people','vehicle_capacity',
        'tent_pad','parking_surface','parking_grade'];
}

function llama_ridb_site_feature_answers(array $site): array
{
    $attrs=[];
    foreach ($site['features']??[] as $feature) {
        if ((int)($feature['is_active']??1)!==1) continue;
        $provider=strtolower(trim((string)($feature['source_provider']??'')));
        if (!in_array($provider,['ridb','recreation.gov / ridb','recreation.gov'],true)) continue;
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
    $raw=[];
    if (in_array(strtolower(trim((string)($site['identity_source_provider']??$site['source_provider']??''))),['ridb','recreation.gov / ridb'],true)) {
        $accessible=strtolower(trim((string)($site['accessible_status']??'')));
        if (in_array($accessible,['yes','no'],true)) $raw['CampsiteAccessible']=$accessible;
    }
    $raw['CampsiteType']=(string)($site['raw_site_type']??'');
    $result=llama_ridb_site_answer_extract([['attrs'=>$attrs,'raw'=>$raw]]);
    if (!isset($result['facts']['vehicle_capacity']) && llama_ridb_site_vehicle_capacity_suspicious($site)) {
        $result['blocked']['vehicle_capacity']=true;
        $result['reasons']['vehicle_capacity']='implausible_vehicle_capacity';
    }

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

/** The same RIDB equipment rows feed persistence and questionnaire coverage. */
function llama_ridb_site_equipment_features(array $raw): array
{
    $features=[];
    foreach (['PERMITTEDEQUIPMENT','PermittedEquipment','permittedEquipment'] as $key) {
        $items=$raw[$key]??[];
        if (!is_array($items)) continue;
        if (isset($items['EquipmentName']) || isset($items['equipmentName'])) $items=[$items];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $name=trim((string)($item['EquipmentName']??$item['equipmentName']??''));
            if ($name==='') continue;
            $length=$item['MaxLength']??$item['maxLength']??null;
            $qualifier=is_numeric($length)?'Maximum length: '.rtrim(rtrim(number_format((float)$length,2,'.',''),'0'),'.').' ft':null;
            $features[serialize([$name,$qualifier])]=['feature_key'=>'permitted_equipment','feature_value'=>$name,'qualifier'=>$qualifier];
        }
    }
    return array_values($features);
}

function llama_ridb_site_equipment_setup(string $name): ?string
{
    return match(llama_ridb_normalization_key($name)) {
        'TENT','TENTS','GROUND TENT','TENT CAMPING','SMALL TENT','LARGE TENT','TENT SMALL','TENT LARGE'=>'ground_tent',
        'ROOFTOP TENT','ROOF TOP TENT'=>'rooftop_tent',
        'CAR','SUV','CAR SUV','CAR CAMPING','VEHICLE'=>'car_suv',
        'VAN','CAMPER VAN','CAMPERVAN','CAMPING VAN','CLASS B','CLASS B MOTORHOME'=>'campervan',
        'TRUCK CAMPER','PICKUP CAMPER','PICK UP CAMPER','SLIDE IN CAMPER'=>'truck_camper',
        'RV','RV MOTORHOME','MOTORHOME','MOTOR HOME','CLASS A','CLASS C'=>'motorhome',
        'TRAILER','TRAVEL TRAILER','CAMPING TRAILER','TRAVEL TRAILER CAMPING TRAILER'=>'travel_trailer',
        'FIFTH WHEEL','FIFTH WHEEL TRAILER','5TH WHEEL','5TH WHEEL TRAILER'=>'fifth_wheel',
        'POP UP','POPUP','POP UP CAMPER','POPUP CAMPER','POP UP TRAILER','TENT TRAILER'=>'pop_up_camper',
        default=>null,
    };
}

/** Positive permissions only; no invented setup from broad Site type. */
function llama_ridb_site_equipment_permissions(array $site): array
{
    $setups=[];
    foreach ($site['features']??[] as $feature) {
        if (($feature['feature_key']??'')!=='permitted_equipment' || (int)($feature['is_active']??1)!==1) continue;
        $provider=strtolower(trim((string)($feature['source_provider']??'')));
        if (!in_array($provider,['ridb','recreation.gov / ridb','recreation.gov'],true)) continue;
        $setup=llama_ridb_site_equipment_setup((string)($feature['feature_value']??''));
        if ($setup!==null) $setups[$setup]=true;
    }
    if (!$setups) return [];
    $answers=['site_allowed_setups'=>array_keys($setups)];
    sort($answers['site_allowed_setups'],SORT_STRING);
    if (isset($setups['ground_tent']) || isset($setups['rooftop_tent'])) $answers['tent_camping_suitable']='1';
    if (array_intersect(array_keys($setups),['campervan','truck_camper','motorhome','travel_trailer','fifth_wheel','pop_up_camper'])) $answers['rv_suitable']='1';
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

function llama_ridb_site_utility_keys(): array
{
    return ['electric_hookup','electricity_available','electric_amperage','water_hookup','sewer_hookup','full_hookup','hookups_available'];
}

/** Canonical answer values shared by the Site and source coverage readers. */
function llama_ridb_site_utility_answers(array $utility): array
{
    $answers=[];
    foreach (['water','sewer'] as $key) if ($utility[$key]!==null) $answers['hookup_'.$key]=$utility[$key];
    if ($utility['service']!==null) $answers['hookup_electric_service']=$utility['service'];
    $values=[$utility['electric'],$utility['water'],$utility['sewer']];
    if (in_array('1',$values,true)||$utility['parent']==='1') $answers['site_hookups_available']='1';
    elseif ($values===['0','0','0']||$utility['parent']==='0') $answers['site_hookups_available']='0';
    return $answers;
}

/** Shared structured hookup interpretation; reject conflicting explicit evidence. */
function llama_ridb_site_hookup_evidence(array $mapped,string $rawType): array
{
    $evidence=['electric'=>[],'water'=>[],'sewer'=>[]];
    $services=[];
    foreach (array_merge($mapped['electric_hookup']??[],$mapped['electricity_available']??[]) as $row) {
        $raw=trim((string)($row['value']??''));
        if ($raw==='') continue;
        $bool=llama_ridb_site_presence_value('electric_hookup',$raw);
        $service=llama_ridb_site_answer_value('electric',$raw);
        $evidence['electric'][]=$bool??($service!==null?'1':null);
        if ($bool!=='1') $services[]=$service;
    }
    foreach ($mapped['electric_amperage']??[] as $row) {
        $raw=trim((string)($row['value']??''));
        if ($raw==='') continue;
        $service=llama_ridb_site_answer_value('electric',$raw);
        if ($service!==null && $service!=='none') {
            $services[]=$service;$evidence['electric'][]='1';
        } elseif ($service===null) {
            // An explicitly unsupported rating is not the same as an absent rating.
            $services[]=null;$evidence['electric'][]=null;
        }
    }
    foreach (['water','sewer'] as $key) foreach ($mapped[$key.'_hookup']??[] as $row) {
        $raw=trim((string)($row['value']??''));
        if ($raw!=='') $evidence[$key][]=llama_ridb_site_presence_value($key.'_hookup',$raw);
    }
    foreach ($mapped['full_hookup']??[] as $row) {
        if (llama_ridb_site_presence_value('full_hookup',(string)($row['value']??''))==='1') {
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
    $result['service']=$result['electric']==='0'?'none':($result['electric']==='1'?($consensus($services)??(!$services?'unspecified':null)):null);
    $parent=llama_ridb_site_consensus($mapped['hookups_available']??[],'bool');
    $result['parent']=$parent;
    if ($parent==='0' && !in_array('1',[$result['electric'],$result['water'],$result['sewer']],true)) {
        foreach (['electric','water','sewer'] as $utility) {
            if (!in_array($utility,$result['observed'],true)) $result[$utility]='0';
        }
        $result['service']=$result['electric']==='0'?'none':null;
        $result['observed']=['electric','water','sewer'];
    }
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
