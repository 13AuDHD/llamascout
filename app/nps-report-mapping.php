<?php
declare(strict_types=1);

require_once __DIR__ . '/place-report.php';
require_once __DIR__ . '/admin-users.php';

/** Official NPS campground API v1 structured fields.
 * Reference: https://www.nps.gov/subjects/digital/nps-data-api.htm
 * No inference from omitted attributes, aggregated Site counts, or free text
 * beyond explicitly enumerated unambiguous statements.
 */
function llama_nps_report_token(mixed $value): string
{
    return is_string($value) ? strtolower(trim(preg_replace('/\s+/u',' ',$value) ?? $value)) : '';
}

function llama_nps_report_availability(mixed $value): ?string
{
    return match(llama_nps_report_token($value)) {
        'yes','yes - year round','yes - year-round','year round','year-round' => '1',
        'yes - seasonal','seasonal' => '2',
        'no','none','not available' => '0',
        default => null,
    };
}

/** Do not choose arbitrarily among multiple conflicting values. */
function llama_nps_report_enum_list(mixed $items,array $map): ?string
{
    if (!is_array($items) || !$items) return null;
    $values=[];
    foreach ($items as $item) {
        $token=llama_nps_report_token($item);
        if (!array_key_exists($token,$map)) return null;
        $values[]=$map[$token];
    }
    $values=array_values(array_unique($values));
    return count($values)===1 ? $values[0] : null;
}

function llama_nps_report_candidates(array $raw): array
{
    $out=[];
    $add=static function(string $key,mixed $value,string $path,mixed $evidence) use (&$out):void {
        if ($value===null) return;
        $field=llama_report_question($key);
        if (!$field || !in_array('place',(array)$field['report_scopes'],true) || !empty($field['derived'])) return;
        try {
            $answer=llama_place_report_parse_answer($field,$value);
            if ($answer['state']!=='answered') return;
            $out[$key]=['input'=>$value,'value'=>$answer['value'],'label'=>$field['label'],
                'path'=>$path,'evidence'=>$evidence];
        } catch (InvalidArgumentException) { /* A source value outside our schema is not a fact. */ }
    };
    $sites=is_array($raw['campsites'] ?? null)?$raw['campsites']:[];
    $total=$sites['totalSites'] ?? null;
    // Zero can be a default in this source, so do not assert zero physical Sites.
    if (is_scalar($total) && preg_match('/^[0-9]+$/D',(string)$total) && (int)$total>0 && (int)$total<=10000)
        $add('campsite_count',(string)(int)$total,'campsites.totalSites',$total);
    $a=is_array($raw['amenities'] ?? null)?$raw['amenities']:[];
    foreach (['trashRecyclingCollection'=>'amenity_trash','laundry'=>'amenity_laundry',
        'amphitheater'=>'amenity_amphitheater','dumpStation'=>'amenity_dump_station',
        'campStore'=>'amenity_camp_store','staffOrVolunteerHostOnsite'=>'amenity_campground_host'] as $source=>$key) {
        $v=llama_nps_report_availability($a[$source] ?? null);
        // Binary amenity fields express availability during normal operation;
        // original seasonal qualifier stays in evidence, not a made-up option.
        $add($key,$v==='2'?'1':$v,'amenities.'.$source,$a[$source] ?? null);
    }
    $toilets=[];
    foreach (['vault toilets'=>'pit','pit toilets'=>'pit','flush toilets'=>'flush','portable toilets'=>'portable',
        'portable toilet'=>'portable','vault toilet'=>'pit','pit toilet'=>'pit','flush toilet'=>'flush'] as $label=>$type) {
        foreach (['',' - year round',' - year-round',' - seasonal'] as $suffix) $toilets[$label.$suffix]=$type;
    }
    foreach (['none','no','no toilets'] as $no) $toilets[$no]='no';
    $add('amenity_toilets',llama_nps_report_enum_list($a['toilets'] ?? null,$toilets),'amenities.toilets',$a['toilets'] ?? null);
    $water=['none'=>'0','no water'=>'0','no potable water'=>'0','no'=>'0','potable water'=>'1'];
    foreach (['potable water','drinking water','water','water spigots','water spigot'] as $label) {
        $water[$label.' - year round']='1';$water[$label.' - year-round']='1';$water[$label.' - seasonal']='2';
    }
    $add('amenity_potable_water',llama_nps_report_enum_list($a['potableWater'] ?? null,$water),
        'amenities.potableWater',$a['potableWater'] ?? null);
    $showers=['none'=>'0','no'=>'0','no showers'=>'0','showers'=>'1'];
    foreach (['showers','hot showers','cold showers','hot','cold'] as $label)
        foreach (['',' - year round',' - year-round',' - seasonal'] as $suffix) $showers[$label.$suffix]='1';
    $add('amenity_showers',llama_nps_report_enum_list($a['showers'] ?? null,$showers),'amenities.showers',$a['showers'] ?? null);
    // Internet connectivity is not synonymous with WiFi. A documented No
    // supports absence; a generic Yes does not identify the connection type.
    $internet=llama_nps_report_availability($a['internetConnectivity'] ?? null);
    if ($internet==='0') $add('amenity_wifi','0','amenities.internetConnectivity',$a['internetConnectivity']);
    $access=is_array($raw['accessibility'] ?? null)?$raw['accessibility']:[];
    $wifi=llama_nps_report_token($access['internetInfo'] ?? null);
    if ($internet!=='0' && in_array(rtrim($wifi,'.'),['wifi available','wi-fi available','free wifi available','free wi-fi available','wifi is available','wi-fi is available'],true))
        $add('amenity_wifi','1','accessibility.internetInfo',$access['internetInfo']);
    // Only explicit facility-wide shared restroom accessibility, never ADA
    // campsite counts or generic wheelchair statements.
    $ada=llama_nps_report_token($access['adaInfo'] ?? null);
    if (in_array(rtrim($ada,'.'),['accessible restrooms are available','accessible toilets are available','restrooms are wheelchair accessible','all restrooms are accessible'],true))
        $add('amenity_accessible_restrooms','1','accessibility.adaInfo',$access['adaInfo']);
    // Official information URL, not a reservation URL masquerading as a map.
    $url=$raw['url'] ?? null;
    if (is_string($url) && preg_match('~^https://[^\s]+$~i',$url))
        $add('contact_website_url',$url,'url',$url);
    $reservation=llama_nps_report_token($raw['reservationInfo'] ?? null);
    if (in_array(rtrim($reservation,'.'),['reservations are required','reservations required','advance reservations are required'],true))
        $add('reservation_required','1','reservationInfo',$raw['reservationInfo']);
    elseif (in_array(rtrim($reservation,'.'),['reservations are not required','no reservations required','first come, first served','first-come, first-served'],true))
        $add('reservation_required','0','reservationInfo',$raw['reservationInfo']);
    // The weekly normal schedule is not an annual season or a live opening.
    $hours=$raw['operatingHours'] ?? null;
    if (is_array($hours) && count($hours)===1 && is_array($hours[0] ?? null)) {
        $description=rtrim(llama_nps_report_token($hours[0]['description'] ?? null),'.');
        if (in_array($description,['open year-round','open year round','the campground is open year-round','the campground is open year round','campground is open year-round','campground is open year round'],true))
            $add('place_open_year_round','1','operatingHours.0.description',$hours[0]['description']);
        $standard=$hours[0]['standardHours'] ?? [];
        $days=['monday','tuesday','wednesday','thursday','friday','saturday','sunday'];
        if (is_array($standard) && count(array_filter($days,static fn($d)=>llama_nps_report_token($standard[$d] ?? null)==='all day'))===7)
            $add('place_open_24_hours','1','operatingHours.0.standardHours',$standard);
    }
    return $out;
}

/** Review against the current canonical answers. Never overwrite recorded
 * false, zero, explicit Unknown, or a manually curated value. */
function llama_nps_report_missing_plan(array $candidates,array $current,array $baseForm=[]): array
{
    $input=[];$ready=[];$skipped=[];
    foreach ($candidates as $key=>$item) {
        if (!empty($current[$key]['recorded'])) { $skipped[$key]='already recorded';continue; }
        $input[$key]=$item['input'];$ready[$key]=$item;
    }
    do {
        $removed=false;
        $effective=array_replace($baseForm,$input);
        foreach ($input as $key=>$value) {
            if (!llama_place_report_question_applicable($effective,$key)) {
                unset($input[$key],$ready[$key]);$skipped[$key]='not applicable';$removed=true;
            }
        }
    } while ($removed);
    return ['input'=>$input,'ready'=>$ready,'skipped'=>$skipped];
}

/** Caller is inside the Place transaction and owns its lock. Use the canonical
 * publisher (including legacy mirrors), not a parallel Scout Report store.
 * Audit links exact per-field source paths and snapshot to the official cache. */
function llama_nps_report_apply(PDO $db,int $placeId,int $actor,array $source,?array $mapped=null): array
{
    if (!$db->inTransaction() || $actor<1 || $placeId<1) throw new InvalidArgumentException('Authorized Place transaction required.');
    $candidates=$mapped ?? llama_nps_report_candidates($source['raw']);
    if (!$candidates) return ['applied'=>0,'skipped'=>0];
    if (!llama_report_current_store_available($db)) return ['applied'=>0,'skipped'=>count($candidates)];
    $current=llama_place_report_current_place_answers($db,$placeId,false);
    $form=[];
    foreach ($current as $key=>$answer) {
        $field=llama_report_question($key);
        if ($field && !empty($answer['recorded'])) $form[$key]=llama_place_report_answer_form_value($field,$answer['value'] ?? null,($answer['state'] ?? '')==='unknown');
    }
    $plan=llama_nps_report_missing_plan($candidates,$current,$form);
    if (!$plan['input']) return ['applied'=>0,'skipped'=>count($plan['skipped'])];
    $data=[];
    foreach ($plan['ready'] as $key=>$item) {
        $field=llama_report_question($key);
        llama_place_report_set_path($data,(string)$field['storage'],$item['value']);
    }
    llama_place_report_publish_data($db,$placeId,$data,array_keys($plan['ready']));
    $after=llama_place_report_current_place_answers($db,$placeId,false);
    foreach ($plan['ready'] as $key=>$item) {
        if (empty($after[$key]['recorded']) || ($after[$key]['state'] ?? '')!=='answered'
            || !llama_place_report_values_equal($after[$key]['value'],$item['value'],llama_report_question($key)))
            throw new RuntimeException('NPS canonical answer verification failed: '.$key);
    }
    admin_users_audit($db,$actor,null,'nps.place_answers_applied','Imported official NPS campground answers.',
        ['place_id'=>$placeId,'provider'=>'nps','source_id'=>$source['record_id'],'park_code'=>$source['park_code'],
            'source_hash'=>$source['source_hash'],'source_url'=>$source['source_url'],'answers'=>$plan['ready']]);
    return ['applied'=>count($plan['ready']),'skipped'=>count($plan['skipped'])];
}
