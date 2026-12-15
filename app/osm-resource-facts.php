<?php
declare(strict_types=1);
require_once __DIR__.'/osm-resource-access.php';
require_once __DIR__.'/resources.php';
require_once __DIR__.'/resource-experience.php';

/** Explicit source facts only, using the existing Experience question catalog.
 * A source object describes itself, not every neighboring room or facility. */
function llama_osm_fact_answers(array $tags,array $services): array {
    $answers=[];
    $get=static fn($key)=>strtolower(trim((string)($tags[$key] ?? '')));
    $tri=static fn($key)=>in_array($get($key),['yes','no'],true)?$get($key):null;
    $add=static function(string $service,string $group,string $key,mixed $value) use (&$answers,$services):void {
        if (in_array($service,$services,true) && $value!==null && $value!=='' && $value!==[]) $answers[$service][$group][$key]=$value;
    };
    $water=$get('drinking_water');
    $potable=match($water) {'yes'=>'potable','no'=>'non_potable',default=>($water==='' && (in_array($get('amenity'),['drinking_water','water_point'],true) || $get('water_point')==='yes' || $get('waterway')==='water_point')?'potable':null)};
    $hardware=match($get('fountain')) {
        'bubbler'=>'bubbler','bottle_refill'=>'bottle_refill',default=>match(true) {
            $get('man_made')==='water_tap'=>'spigot',
            $get('pump')==='manual'=>'hand_pump',
            $get('amenity')==='water_point' || $get('water_point')==='yes' || $get('waterway')==='water_point'=>'water_point',
            default=>null,
        }
    };
    foreach (['potable_water','water_fill','bottle_refill'] as $service) {
        $add($service,'general','service_water_type',$potable);
        $add($service,'general','service_water_source_type',$hardware);
        $add($service,'general','facility_water_year_round',match($get('seasonal')){'yes'=>'no','no'=>'yes',default=>null});
    }
    foreach (['potable_water','bottle_refill'] as $service) $add($service,'general','facility_accessible',$tri('wheelchair'));
    $gender=static fn($key)=>$get($key)!==''?$get($key):$get('toilets:'.$key);
    // Both male/female=yes without unisex=yes does not establish one shared
    // room or two separate rooms. Keep the neutral group until clarified.
    $group=match(true) {
        $gender('unisex')==='yes'=>'all_gender',
        $gender('female')==='yes' && $gender('male')!=='yes'=>'women',
        $gender('male')==='yes' && $gender('female')!=='yes'=>'men',
        default=>'general',
    };
    $type=match($get('toilets:disposal')) {
        'flush'=>'flush','pitlatrine','vault'=>'vault','composting'=>'composting',default=>null,
    };
    $add('toilet',$group,'facility_toilet_type',$type);
    // Wheelchair accessibility of a building is not proof of an accessible
    // stall; only the explicit toilet accessibility tag is used here.
    $add('toilet',$group,'facility_accessible_stall',$tri('toilets:wheelchair'));
    $add('shower','general','facility_hot_water',match($get('hot_water')){'yes','fee'=>'yes','no'=>'no',default=>null});
    if ($get('amenity')==='shower' && $get('fee')==='no') $add('shower','general','facility_shower_cost','0');
    $add('dump_station','general','facility_dump_rinse_water',$tri('sanitary_dump_station:rinse_water'));
    if ($get('sanitary_dump_station:fee')==='no' || ($get('amenity')==='sanitary_dump_station' && $get('fee')==='no')) $add('dump_station','general','facility_dump_fee','0');
    if ($get('shop')==='laundry') {
        $add('laundry','general','service_laundry_wifi',match($get('internet_access')){'wlan'=>'yes','no'=>'no',default=>null});
        $methods=[];
        foreach (['payment:coins'=>'coins','payment:credit_cards'=>'credit_card','payment:tokens'=>'tokens'] as $tag=>$answer) if ($get($tag)==='yes') $methods[]=$answer;
        if ($get('fee')==='no' && !$methods) $methods[]='free';
        $add('laundry','general','facility_payment_methods',$methods);
    }
    $grades=[];
    foreach (['fuel:octane_85'=>'85','fuel:octane_87'=>'87','fuel:octane_88'=>'88','fuel:octane_89'=>'89','fuel:octane_91'=>'91','fuel:octane_93'=>'93','fuel:diesel'=>'diesel','fuel:biodiesel'=>'biodiesel','fuel:e85'=>'e85'] as $tag=>$answer) if ($get($tag)==='yes') $grades[]=$answer;
    // Octane numbering is not necessarily US AKI. Only map diesel and
    // explicitly identified E85/biodiesel until the octane convention is known.
    $add('fuel','general','service_fuel_grades',array_values(array_intersect($grades,['diesel','biodiesel','e85'])));
    $connectors=[];
    foreach (['socket:type1'=>'j1772','socket:ccs1'=>'ccs','socket:chademo'=>'chademo','socket:nacs'=>'nacs'] as $tag=>$answer) {
        if ($get($tag)==='yes' || (ctype_digit($get($tag)) && (int)$get($tag)>0)) $connectors[]=$answer;
    }
    $add('ev_charging','general','service_ev_connectors',$connectors);
    return $answers ? llama_resource_experience_clean($answers,$services) : [];
}

/** Map free/paid only for the described service, not unrelated attached services. */
function llama_osm_fact_fee(array $tags,string $service): ?string {
    $amenity=$tags['amenity'] ?? '';
    $direct=match($service) {
        'toilet'=>$amenity==='toilets','shower'=>$amenity==='shower',
        'dump_station'=>$amenity==='sanitary_dump_station',
        'potable_water','bottle_refill','water_fill'=>in_array($amenity,['drinking_water','water_point'],true) || ($tags['man_made'] ?? '')==='water_tap',
        'laundry'=>($tags['shop'] ?? '')==='laundry',
        'trash'=>in_array($amenity,['waste_disposal','waste_transfer_station'],true),
        'ev_charging'=>$amenity==='charging_station',default=>false,
    };
    $fee=$service==='dump_station'?($tags['sanitary_dump_station:fee'] ?? ($direct?($tags['fee'] ?? ''):'')):($direct?($tags['fee'] ?? ''):'');
    return match($fee){'yes'=>'paid','no'=>'free',default=>null};
}

/** Fill only unanswered existing fields. Never manufacture Scout reports. */
function llama_osm_facts_apply(PDO $db,int $id,array $tags): array {
    $applied=[];
    $q=$db->prepare('SELECT * FROM resources WHERE id=? FOR UPDATE');
    $q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
    if (!$r || !(int)$r['is_active']) return [];
    // Apply explicit contact details and supported hours during the first
    // publication as well as subsequent blank-field enrichment.
    $set=[]; $params=[];
    $phone=trim((string)($tags['contact:phone'] ?? $tags['phone'] ?? ''));
    $website=trim((string)($tags['contact:website'] ?? $tags['website'] ?? ''));
    $email=trim((string)($tags['contact:email'] ?? $tags['email'] ?? ''));
    $values=[
        'phone'=>mb_strlen($phone)<=64?$phone:'',
        'website_url'=>mb_strlen($website)<=2000 && preg_match('~^https?://~i',$website) && filter_var($website,FILTER_VALIDATE_URL)?$website:'',
        'email'=>mb_strlen($email)<=254 && filter_var($email,FILTER_VALIDATE_EMAIL)?$email:'',
    ];
    foreach ($values as $field=>$value) {
        if ($value==='' || !array_key_exists($field,$r) || trim((string)$r[$field])!=='') continue;
        $set[]=$field.'=?'; $params[]=$value; $applied[]=$field;
    }
    $hours=trim((string)($tags['opening_hours'] ?? ''));
    if (array_key_exists('hours_mode',$r) && in_array($r['hours_mode'],['','unknown',null],true) && trim((string)($r['hours_text'] ?? ''))==='') {
        if ($hours==='24/7') {
            $set[]="hours_mode='24_hours'"; $applied[]='hours_mode';
        } elseif (array_key_exists('fixed_open_hour',$r) && array_key_exists('fixed_close_hour',$r)
            && preg_match('/^(?:Mo-Su )?([01][0-9]|2[0-3]):00-([01][0-9]|2[0-3]):00$/D',$hours,$m) && $m[1]!==$m[2]) {
            $set[]="hours_mode='fixed_hours'"; $set[]='fixed_open_hour=?'; $set[]='fixed_close_hour=?';
            array_push($params,(int)$m[1],(int)$m[2]); $applied[]='hours_mode';
        }
    }
    if ($set) {
        $params[]=$id;
        $db->prepare('UPDATE resources SET '.implode(',',$set).' WHERE id=?')->execute($params);
    }
    $q=$db->prepare('SELECT service_type,fee_status FROM resource_services WHERE resource_id=? AND is_active=1');
    $q->execute([$id]);$services=$q->fetchAll(PDO::FETCH_ASSOC);
    if (array_key_exists('experience_json',$r)) {
        $old=json_decode((string)$r['experience_json'],true);
        $old=is_array($old)?$old:[];
        $new=$old;
        $incoming=llama_osm_fact_answers($tags,array_column($services,'service_type'));
        foreach ($incoming as $service=>$groups) foreach ($groups as $group=>$fields) foreach ($fields as $key=>$value) {
            if (isset($new[$service][$group][$key]) && $new[$service][$group][$key]!=='') continue;
            // Don't add an unspecified restroom answer alongside a more
            // specific manually recorded group for the same question.
            if ($service==='toilet' && $group==='general') {
                $known=false;
                foreach (['men','women','all_gender'] as $g) if (isset($new[$service][$g][$key])) $known=true;
                if ($known) continue;
            }
            $new[$service][$group][$key]=$value;
            $applied[]=$service.'.'.$group.'.'.$key;
        }
        if ($new!==$old) $db->prepare('UPDATE resources SET experience_json=? WHERE id=?')->execute([json_encode($new,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),$id]);
    }
    if (array_key_exists('access_policy',$r) && in_array($r['access_policy'],['','unknown',null],true) && in_array($tags['access'] ?? '',['yes','permissive'],true) && empty($tags['access:conditional']) && !llama_osm_access_venue_hold($tags)) {
        $db->prepare("UPDATE resources SET access_policy='public' WHERE id=?")->execute([$id]);$applied[]='access_policy';
    }
    foreach ($services as $service) {
        if (!in_array($service['fee_status'],['','unknown',null],true)) continue;
        $fee=llama_osm_fact_fee($tags,$service['service_type']);
        if ($fee===null) continue;
        $db->prepare("UPDATE resource_services SET fee_status=? WHERE resource_id=? AND service_type=? AND fee_status='unknown'")->execute([$fee,$id,$service['service_type']]);
        $applied[]=$service['service_type'].'.fee_status';
    }
    return $applied;
}
