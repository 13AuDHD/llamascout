<?php
declare(strict_types=1);

/** Convert a published record to the shared editor's complete input shape.
 * Keep this baseline server-side; a contributor never sees prefilled answers.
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
    $full=array_replace($base,$patch);
    foreach ($raw['services']??[] as $key=>$row) {
        if (!isset(llama_resource_service_types()[$key])) throw new InvalidArgumentException('Choose a valid Service.');
        if (empty($row['enabled'])) continue;
        $values=array_filter(array_intersect_key($row,array_flip(['status','fee_status','fee_description','access_notes','notes'])),
            static fn($v):bool => is_scalar($v) && trim((string)$v)!=='');
        if (!isset($base['services'][$key])) {
            $full['services'][$key]=['enabled'=>'1','status'=>'unknown','fee_status'=>'unknown'];
            $patch['services'][$key]=['enabled'=>'1']+$values;
        } elseif ($values) $patch['services'][$key]=$values;
        $full['services'][$key]=array_replace($full['services'][$key],$values);
    }
    $experience=llama_resource_experience_clean($raw['experience']??[],array_keys($full['services']));
    if ($experience) {
        $patch['experience']=$experience;
        foreach ($experience as $service=>$groups) foreach ($groups as $group=>$answers) foreach ($answers as $key=>$value) {
            // Replace a multiselect answer as a whole; do not union it with
            // old choices or erase other questions in the same group.
            $full['experience'][$service][$group][$key]=$value;
        }
    }
    return ['full'=>$full,'patch'=>$patch];
}

/** Existing Service cards remain available as question scope, with no
 * preselected status, fee, or Experience answers. */
function llama_resource_observation_form(array $current,array $patch=[]): array
{
    $form=$patch;
    $form['parent_place_id']=(int)($current['parent_place_id']??0);
    $form['experience']=$patch['experience']??[];
    $form['weekly_hours']=$patch['weekly_hours']??[];
    $form['services']=[];
    foreach (llama_resource_observation_baseline($current)['services'] as $key=>$_) {
        $form['services'][$key]=['enabled'=>'1']+($patch['services'][$key]??[]);
    }
    foreach ($patch['services']??[] as $key=>$row) {
        if (!isset($form['services'][$key])) $form['services'][$key]=['enabled'=>'1']+$row;
    }
    return $form;
}
