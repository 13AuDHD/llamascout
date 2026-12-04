<?php
declare(strict_types=1);

/** Convert a published record to the shared editor's complete input shape.
 * Keep the complete baseline server-side for sparse moderation.
 */
function llama_resource_observation_baseline(array $current): array
{
    $base=array_intersect_key($current,array_fill_keys(llama_resource_report_submittable_field_keys(),true));
    $base['parent_place_id']=(int)($current['parent_place_id']??0);
    $base['coordinates']=isset($current['latitude'],$current['longitude'])
        ? sprintf('%.7F, %.7F',(float)$current['latitude'],(float)$current['longitude']):'';
    $base['services']=[];
    foreach ($current['services']??[] as $row) {
        if (empty($row['is_active'])) continue;
        $key=$row['service_type'];
        $base['services'][$key]=array_intersect_key($row,array_flip(['status','fee_status','fee_description','access_notes','notes']))+['enabled'=>'1'];
    }
    $base['experience']=$current['experience']??[];
    $base['experience_present']='1';
    return $base;
}

/** Published facts may be corrected; visit-specific answers remain fresh. */
function llama_resource_observation_fact_keys(): array
{
    return ['name','resource_type','marker_service_type','access_policy','coordinates',
        'street_address','city','county','state_region','postal_code','country_code',
        'phone','website_url','hours_mode','fixed_open_hour','fixed_close_hour','weekly_hours'];
}

function llama_resource_observation_service_fact_keys(): array
{
    return ['fee_status','fee_description','access_notes'];
}

/** Stable equipment, published policies and Service attributes. Ratings,
 * current supplies, working equipment counts and visit notes remain fresh. */
function llama_resource_observation_experience_fact(string $key): bool
{
    return in_array($key, [
        'facility_water_year_round','service_water_type','facility_water_threaded',
        'facility_accessible','service_water_key_required','service_water_key_type',
        'facility_vehicle_fill_access','facility_hose_length','service_water_fill_points',
        'facility_dump_rinse_water','facility_dump_separate_potable','facility_dump_rv_access',
        'facility_dump_fee','service_dump_hose_provided','facility_shower_stalls',
        'facility_timed_shower','service_shower_minutes','facility_shower_cost',
        'facility_accessible_shower','facility_changing_area','facility_shower_storage',
        'facility_washer_count','facility_dryer_count','service_laundry_machine_types',
        'facility_wash_cost','facility_dry_cost','facility_payment_methods',
        'service_laundry_bill_changer','service_laundry_last_load','service_laundry_wifi',
        'service_fuel_grades','service_fuel_pumps','service_fuel_pay_at_pump',
        'service_ice_types','service_ice_bag_sizes','service_ice_self_serve',
        'service_propane_method','service_ev_connectors','service_ev_stalls',
        'service_air_cost','service_air_gauge','service_firewood_bundle',
        'service_recycling_types','service_trash_dumpster','service_groceries_refrigerated',
        'facility_toilet_count','service_toilet_stalls','service_toilet_urinals',
        'facility_toilet_type','facility_accessible_stall','facility_handwashing_sink',
        'facility_hand_drying','facility_restroom_ventilation',
        'facility_pool_heated','facility_pool_depth',
    ], true);
}

/** Compare canonical Experience multiselects as sets, not browser order. */
function llama_resource_observation_experience_same($a,$b): bool
{
    if (is_array($a) && is_array($b) && array_is_list($a) && array_is_list($b)) {
        $a=array_map('strval',$a);
        $b=array_map('strval',$b);
        sort($a,SORT_STRING);
        sort($b,SORT_STRING);
    }
    return llama_resource_observation_same($a,$b);
}

/** Compare browser scalars with DB scalars, ignoring representation types. */
function llama_resource_observation_same($a,$b): bool
{
    if (is_array($a) || is_array($b)) {
        if (!is_array($a) || !is_array($b) || count($a)!==count($b)) return false;
        foreach ($a as $key=>$value) {
            if (!array_key_exists($key,$b) || !llama_resource_observation_same($value,$b[$key])) return false;
        }
        return true;
    }
    return trim((string)$a)===trim((string)$b);
}

/** Explicit answers only. Empty string is omitted; zero and Unknown are
 * meaningful. Existing services are context, not an assertion of presence.
 * Hours are an atomic schedule, not independent partial day replacements.
 */
function llama_resource_observation_merge(array $current,array $input): array
{
    $raw=llama_resource_submission_input($input);
    $base=llama_resource_observation_baseline($current);
    $patch=[];
    foreach ($raw as $key=>$value) {
        if (in_array($key,['parent_place_id','services','experience','experience_present','weekly_hours','fixed_open_hour','fixed_close_hour'],true)) continue;
        if (is_scalar($value) && trim((string)$value)!=='') $patch[$key]=$value;
    }
    if (isset($raw['parent_place_id']) && (string)$raw['parent_place_id']!==(string)$base['parent_place_id']) {
        throw new InvalidArgumentException('A Resource update cannot change its Parent Place.');
    }
    if (isset($patch['hours_mode'])) {
        if ($patch['hours_mode']==='fixed_hours') {
            foreach (['fixed_open_hour','fixed_close_hour'] as $key) {
                if (!isset($raw[$key]) || (string)$raw[$key]==='') throw new InvalidArgumentException('Enter both opening and closing times.');
                $patch[$key]=$raw[$key];
            }
        } elseif ($patch['hours_mode']==='varied_hours') {
            $patch['weekly_hours']=$raw['weekly_hours']??[];
            foreach (llama_resource_weekdays() as $day=>$_) {
                foreach (['open_hour','close_hour'] as $key) {
                    if (!isset($patch['weekly_hours'][$day][$key]) || (string)$patch['weekly_hours'][$day][$key]==='') {
                        throw new InvalidArgumentException('Enter opening and closing times for every day.');
                    }
                }
            }
        }
    }
    // Hours are one proposed schedule: compare the active fields only.
    if (isset($patch['hours_mode']) && llama_resource_observation_same($patch['hours_mode'],$base['hours_mode']??null)) {
        $same=true;
        foreach (['fixed_open_hour','fixed_close_hour','weekly_hours'] as $key) {
            if (!isset($patch[$key])) continue;
            $old=$base[$key]??null;
            if ($key==='weekly_hours' && is_array($old)) {
                $old=array_map(static fn($row)=>array_intersect_key($row,array_flip(['open_hour','close_hour'])),$old);
            }
            if (!llama_resource_observation_same($patch[$key],$old)) $same=false;
        }
        if ($same) foreach (['hours_mode','fixed_open_hour','fixed_close_hour','weekly_hours'] as $key) unset($patch[$key]);
    }
    foreach (llama_resource_observation_fact_keys() as $key) {
        if (in_array($key,['hours_mode','fixed_open_hour','fixed_close_hour','weekly_hours'],true)) continue;
        if (isset($patch[$key]) && llama_resource_observation_same($patch[$key],$base[$key]??null)) unset($patch[$key]);
    }
    $full=array_replace($base,$patch);
    foreach ($raw['services']??[] as $key=>$row) {
        if (!isset(llama_resource_service_types()[$key])) throw new InvalidArgumentException('Choose a valid Service.');
        if (empty($row['enabled'])) continue;
        $values=array_filter(array_intersect_key($row,array_flip(['status','fee_status','fee_description','access_notes','notes'])),
            static fn($v):bool => is_scalar($v) && trim((string)$v)!=='');
        if (!isset($base['services'][$key])) {
            $full['services'][$key]=['enabled'=>'1','status'=>'unknown','fee_status'=>'unknown'];
            $patch['services'][$key]=['enabled'=>'1']+$values;
        } else {
            foreach (llama_resource_observation_service_fact_keys() as $field) {
                if (isset($values[$field]) && llama_resource_observation_same($values[$field],$base['services'][$key][$field]??null)) unset($values[$field]);
            }
            if ($values) $patch['services'][$key]=$values;
        }
        $full['services'][$key]=array_replace($full['services'][$key],$values);
    }
    $experience=llama_resource_experience_clean($raw['experience']??[],array_keys($full['services']));
    foreach ($experience as $service=>$groups) foreach ($groups as $group=>$answers) foreach ($answers as $key=>$value) {
            if (llama_resource_observation_experience_fact($key)
                && llama_resource_observation_experience_same($value,$base['experience'][$service][$group][$key]??null)) continue;
            $patch['experience'][$service][$group][$key]=$value;
            // Replace a multiselect answer as a whole; do not union it with
            // old choices or erase other questions in the same group.
            $full['experience'][$service][$group][$key]=$value;
    }
    return ['full'=>$full,'patch'=>$patch];
}

/** Existing facts are editable context; visit-specific Experience answers
 * start unanswered. Revisions overlay the contributor's own proposal. */
function llama_resource_observation_form(array $current,array $patch=[]): array
{
    $baseline=llama_resource_observation_baseline($current);
    $form=array_replace(array_intersect_key($baseline,array_flip(llama_resource_observation_fact_keys())),$patch);
    $form['parent_place_id']=(int)($current['parent_place_id']??0);
    $form['experience']=[];
    $manifest=llama_resource_experience_manifest();
    foreach ($baseline['services'] as $service=>$_) {
        foreach ($manifest[$service]??[] as $group=>$definition) {
            foreach ($definition['questions'] as $key=>$_question) {
                if (llama_resource_observation_experience_fact($key)
                    && isset($baseline['experience'][$service][$group][$key])) {
                    $form['experience'][$service][$group][$key]=$baseline['experience'][$service][$group][$key];
                }
            }
        }
    }
    foreach ($patch['experience']??[] as $service=>$groups) foreach ($groups as $group=>$answers) foreach ($answers as $key=>$value) {
        $form['experience'][$service][$group][$key]=$value;
    }
    $form['weekly_hours']=$form['weekly_hours']??[];
    $form['services']=[];
    foreach ($baseline['services'] as $key=>$row) {
        $facts=array_intersect_key($row,array_flip(llama_resource_observation_service_fact_keys()));
        $form['services'][$key]=['enabled'=>'1']+array_replace($facts,$patch['services'][$key]??[]);
    }
    foreach ($patch['services']??[] as $key=>$row) {
        if (!isset($form['services'][$key])) $form['services'][$key]=['enabled'=>'1']+$row;
    }
    return $form;
}
