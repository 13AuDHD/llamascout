<?php
declare(strict_types=1);

/** Parse complete, explicit rate sentences; never strip an exception or infer
 * a Site target from surrounding prose. Other text remains visible for review. */
function llama_import_pricing_text_rows(string $text): array
{
    $rows=[];
    foreach (preg_split('/\n+|(?<=[.!?])\s+(?=[A-Z])/', $text)?:[] as $part) {
        if (count($rows)>=60) break;
        $part=trim($part);
        $m=[];
        if (preg_match('/^(All sites|All campsites|Site [A-Za-z0-9_.-]+|[A-Za-z0-9][A-Za-z0-9 -]{0,100} (?:AMP|amp|sites|Sites))\s*(?::|costs?|are|is)\s*(\$\s*\d{1,6}(?:\.\d{1,2})?|free)\s*(?:per|\/)\s*(night|day|week|month)\.?$/iD',$part,$m)) {
            // A full sentence must state the category and exact unit.
            $fields=['billing unit'=>strtolower($m[3]),'accommodation rate'=>$m[2]];
            if (preg_match('/^Site ([A-Za-z0-9_.-]+)$/iD',$m[1],$code)) $fields['site number']=$code[1];
            else $fields['rate category']=$m[1];
            $rows[]=['kind'=>'unclassified','name'=>'','location'=>'Explicit text rate','fields'=>$fields,'pricing_excerpt'=>$part];
        }
        // Explicit labelled extra-vehicle charge only, not a per-vehicle
        // campsite price or an included vehicle allowance.
        elseif (preg_match('/^(All sites|All campsites|Site [A-Za-z0-9_.-]+):\s*(?:extra vehicle fee|additional vehicle fee)\s*(?:is|:)?\s*(\$\s*\d{1,6}(?:\.\d{1,2})?)\s*(?:per extra vehicle per night|per additional vehicle per night)\.?$/iD',$part,$m)) {
            $fields=['extra vehicle per night'=>$m[2]];
            if (preg_match('/^Site (.+)$/iD',$m[1],$code)) $fields['site number']=$code[1]; else $fields['rate category']=$m[1];
            $rows[]=['kind'=>'unclassified','name'=>'','location'=>'Explicit text surcharge','fields'=>$fields,'pricing_excerpt'=>$part];
        } elseif (preg_match('/^(All sites|All campsites):\s*(Senior|Military\/Veteran|Disability\/Access|Interagency Pass|Annual Pass|Resident\/Local|Membership|First Responder)\s+discount(?:\s+of)?\s+(\d{1,3}(?:\.\d{1,4})?%)\s+off\s+(?:the\s+)?camping rates?\s+for\s+(.{1,500})$/iD',$part,$m)) {
            $rows[]=['kind'=>'unclassified','name'=>'','location'=>'Explicit text discount','pricing_excerpt'=>$part,'fields'=>[
                'scope'=>'all sites','discount category'=>$m[2],'discount target'=>'lodging',
                'discount percent'=>$m[3],'condition'=>$m[4]]];
        } elseif (preg_match('/^(All sites|All campsites|Site [A-Za-z0-9_.-]+|[A-Za-z0-9][A-Za-z0-9 -]{0,100} (?:AMP|sites))\s*(?::|costs?|are|is)\s*.*(?:\$\s*\d|\bfree\b).*(?:per night|\/night|nightly)\b/i',$part,$m)) {
            // A competing qualified price must not disappear just because
            // the strict sentence parser cannot safely interpret it.
            $fields=['nightly rate'=>$part,'unresolved conditions'=>$part];
            if (preg_match('/^Site (.+)$/iD',$m[1],$code)) $fields['site number']=$code[1];else $fields['rate category']=$m[1];
            $rows[]=['kind'=>'unclassified','name'=>'','location'=>'Qualified text rate (held)','fields'=>$fields,'pricing_excerpt'=>$part];
        }
    }
    return $rows;
}

/** Expand only explicit column headings. Preserve the entire source row for
 * audit, and reject contradictory schedule descriptions in the normal parser. */
function llama_import_pricing_expand(array $workspace): array
{
    foreach ($workspace['sources'] as &$source) {
        $rows=[];
        foreach ($source['rows']??[] as $row) {
            [$fields,$conflicts]=llama_import_rate_columns($row);
            $slots=['weekdayrate'=>'weekday','weekendrate'=>'weekend','holidayrate'=>'holiday'];
            $found=array_intersect_key($fields,$slots);
            if (!$found || $conflicts || isset($fields['daykind']) || array_intersect_key($fields,array_fill_keys(['nightlyrate','nightlyprice','ratepernight','pricepernight','accommodationrate','weeklyrate','monthlyrate','dailyaccommodationrate','dayusesiterate','extravehiclepernight'],true))) {
                $rows[]=$row;continue;
            }
            foreach ($found as $column=>$value) {
                $copy=$row;$copy['original_rate_fields']=$row['fields'];
                $copy['fields']=array_diff_key($fields,$slots);
                $copy['fields']['nightly rate']=$value;$copy['fields']['day kind']=$slots[$column];
                $rows[]=$copy;
            }
        }
        // Exact text statements may duplicate a structured row; the
        // observation identity deduplicates their equivalent amounts.
        if (count($rows)<600) $rows=array_merge($rows,llama_import_pricing_text_rows((string)($source['text']??'')));
        $source['rows']=$rows;
    }
    unset($source);return $workspace;
}

function llama_import_pricing_slot(array $fields,string $unit,?int $seasonId): array
{
    $day=strtolower($fields['daykind']??'base');
    if (!in_array($day,['base','weekday','weekend','holiday'],true) || ($day!=='base' && $unit!=='night')) throw new InvalidArgumentException('Day-of-week rates require explicit nightly billing.');
    $holiday=$fields['holidayname']??'';
    if ($holiday!=='' && ($day!=='holiday' || $seasonId!==null)) throw new InvalidArgumentException('Named holiday must refer to a whole-schedule holiday override.');
    $min=$max=null;
    if (isset($fields['minpeople']) || isset($fields['maxpeople'])) {
        if ($unit==='vehicle_night' || !preg_match('/^[1-9]\d{0,4}$/D',$fields['minpeople']??'')
            || !preg_match('/^(?:[1-9]\d{0,4}|unlimited)$/Di',$fields['maxpeople']??'')) throw new InvalidArgumentException('Occupancy tier requires explicit minimum and maximum or unlimited.');
        $min=(int)$fields['minpeople'];$max=strcasecmp($fields['maxpeople'],'unlimited')===0?null:(int)$fields['maxpeople'];
        if ($max!==null && $max<$min) throw new InvalidArgumentException('Invalid occupancy tier.');
    }
    return compact('day','holiday','min','max');
}

function llama_import_pricing_schedule_parts(array $observations,array $doc): array
{
    $periods=[];
    foreach ($observations as $o) {
        $slot=$o['slot']??['day'=>'base','holiday'=>'','min'=>null,'max'=>null];
        $period=$o['season_id']??0;
        $day=$slot['day'];$holiday=$slot['holiday'];
        if ($holiday!=='') {
            $matches=array_values(array_filter($doc['holidays'],static fn($h)=>strcasecmp($h['name']??'',$holiday)===0));
            if (count($matches)!==1) throw new InvalidArgumentException('Named holiday must match exactly one existing holiday.');
            $day='event:'.$matches[0]['id'];
        }
        if (isset($periods[$period][$day]) && $periods[$period][$day]!==$o['amount']) throw new InvalidArgumentException('Conflicting amounts for the same rate schedule.');
        $periods[$period][$day]=$o['amount'];
    }
    $schedule=['seasons'=>[],'holiday_prices'=>[]];
    ksort($periods,SORT_NUMERIC);
    foreach ($periods as $period=>$values) {
        if (isset($values['weekday']) && !isset($values['weekend'])) throw new InvalidArgumentException('Weekday rate without an explicit weekend rate; cannot assume the same amount.');
        if (!isset($values['base']) && !isset($values['weekday'])) throw new InvalidArgumentException('Weekend/holiday-only rate requires an explicit base or weekday rate.');
        if (isset($values['base'],$values['weekday']) && $values['base']!==$values['weekday']) throw new InvalidArgumentException('Base and weekday amounts conflict.');
        $part=['price'=>$values['weekday']??$values['base']];
        if (isset($values['weekend'])) $part['weekend_price']=$values['weekend'];
        if (isset($values['holiday'])) $part['holiday_price']=$values['holiday'];
        foreach ($values as $key=>$amount) if (str_starts_with($key,'event:')) $schedule['holiday_prices'][substr($key,6)]=$amount;
        if ($period) $schedule['seasons'][]=['season_id'=>(int)$period]+$part; else $schedule+=$part;
    }
    return $schedule;
}

/** Same exact target and billing unit become one canonical schedule. Only
 * identical complete scopes are merged; partial overlaps are still held. */
function llama_import_pricing_schedules(array $rates,array $doc): array
{
    $groups=[];
    foreach ($rates as $rate) $groups[hash('sha256',serialize([$rate['ids'],$rate['unit']]))][]=$rate;
    $out=[];
    foreach ($groups as $group) {
        $first=$group[0];
        $advanced=count($group)>1 || ($first['slot']??null)!==['day'=>'base','holiday'=>'','min'=>null,'max'=>null];
        if (!$advanced) {$out[$first['id']]=$first;continue;}
        $tiers=[];$flat=[];$allEvidence=[];$map=[];
        foreach ($group as $rate) {
            $slot=$rate['slot'];$allEvidence=array_merge($allEvidence,$rate['evidence']);$map+=$rate['map_evidence'];
            if ($slot['min']===null) $flat[]=$rate;
            else $tiers[$slot['min'].':'.($slot['max']??'unlimited')][]=$rate;
        }
        try {
            if ($flat && $tiers) throw new InvalidArgumentException('Flat and occupancy-based rates overlap.');
            if ($flat) $schedule=llama_import_pricing_schedule_parts($flat,$doc);
            else {
                $schedule=['occupancy_tiers'=>[]];
                foreach ($tiers as $items) {
                    $s=$items[0]['slot'];
                    $schedule['occupancy_tiers'][]=['min_people'=>$s['min'],'max_people'=>$s['max']]+llama_import_pricing_schedule_parts($items,$doc);
                }
                usort($schedule['occupancy_tiers'],static fn($a,$b)=>$a['min_people']<=>$b['min_people']);
                // Canonical validator enforces consecutive tiers and max bounds.
            }
            $temp=llama_pricing_empty();$temp['holidays']=$doc['holidays'];
            $temp['rows'][]=['id'=>'check','unit'=>$first['unit'],'match'=>['site_ids'=>$first['ids'],'site_selection'=>true]]+$schedule;
            llama_pricing_validate($temp);
            $id=hash('sha256',serialize([$first['ids'],$first['unit'],$schedule]));
            $out[$id]=array_replace($first,['id'=>$id,'season_id'=>null,'schedule'=>$schedule,'evidence'=>$allEvidence,'map_evidence'=>$map]);
        } catch (InvalidArgumentException $e) {
            // Keep each original observation visible, and no eligible rate.
            foreach ($group as $rate) $out[$rate['id']]=$rate+['schedule_error'=>'overlapping source rate: '.$e->getMessage()];
        }
    }
    ksort($out);return $out;
}

/** Explicit whole-Place discount policies only. The existing approved
 * discount category remains the source of eligibility; never silently add it. */
function llama_import_pricing_discounts(array $workspace,array $place,array $doc,array $approved): array
{
    $out=[];
    $workspace=llama_import_pricing_expand($workspace);
    foreach ($workspace['sources'] as $source) foreach ($source['rows']??[] as $row) {
        [$f,$conflicts]=llama_import_rate_columns($row);
        if (!isset($f['discountcategory'])) continue;
        $parents=array_values(array_unique(array_map('mb_strtolower',array_intersect_key($f,array_fill_keys(['parentcampground','parentplace'],true)))));
        if (count($parents)===1 && $parents[0]!==mb_strtolower($place['name'])) continue;
        $evidence=['source'=>$source['label'],'hash'=>$source['sha256'],'record'=>$row['location'],'fields'=>$row['fields']];
        if (isset($row['pricing_excerpt'])) $evidence['excerpt']=$row['pricing_excerpt'];
        $id=hash('sha256',serialize([$evidence]));
        $status='ready';$policy=null;
        try {
            $allowed=['name','type','recordtype','parentcampground','parentplace','scope','discountcategory','discounttarget','discountpercent','discountamount','discountbasis','condition','currency'];
            if ($conflicts || count($parents)>1 || array_diff(array_keys($f),$allowed) || strtolower($f['scope']??'')!=='all sites') throw new InvalidArgumentException('Requires explicit whole-Place discount scope and conditions.');
            $category=llama_import_review_token($f['discountcategory']);
            $categories=llama_discount_policy_categories();$categoryKey=null;
            foreach ($categories as $k=>$label) if (in_array($category,[llama_import_review_token($k),llama_import_review_token($label)],true)) $categoryKey=$k;
            $target=$f['discounttarget']??'';
            if (!isset(llama_discount_policy_targets()[$target]) || !$categoryKey || empty($f['condition'])) throw new InvalidArgumentException('Requires explicit eligible category, charge and conditions.');
            if (isset($f['discountpercent']) && !isset($f['discountamount']) && !isset($f['discountbasis']) && !isset($f['currency'])) {
                if (!preg_match('/^(\d{1,3}(?:\.\d{1,4})?)\s*%$/D',$f['discountpercent'],$m)) throw new InvalidArgumentException('Requires an explicit percentage.');
                $amount=(float)$m[1];$basis='percent';
            } elseif (!isset($f['discountpercent']) && isset($f['discountamount'],$f['discountbasis'])) {
                $basis=$f['discountbasis'];$amount=llama_import_rate_amount($f['discountamount'],$f['currency']??'');
                if ($amount===null || !in_array($basis,['night','stay'],true)) throw new InvalidArgumentException('Requires exact USD discount amount per night or stay.');
            } else throw new InvalidArgumentException('Discount amount or basis is ambiguous.');
            $policy=['id'=>'universal-'.substr(hash('sha256',serialize([$categoryKey,$target,$basis,$amount,$f['condition']])),0,48),
                'kind'=>'discount','name'=>$categories[$categoryKey].' discount','status'=>'conditional','basis'=>$basis,'amount_source'=>'fixed','amount'=>$amount,
                'discount_category'=>$categoryKey,'discount_target'=>$target,'condition'=>$f['condition']];
            $policy=llama_fee_policies_validate([$policy])[0];
            if (!empty($doc['invalid'])) throw new InvalidArgumentException('Existing pricing needs review.');
            if (!in_array($categoryKey,$approved,true) || array_intersect(['none','unknown'],$approved)) throw new InvalidArgumentException('Verify and approve Discounts Available for every active Site covered by this whole-Place source.');
            foreach ($doc['fee_policies']??[] as $old) if (llama_fee_policy_key($old)===llama_fee_policy_key($policy))
                throw new InvalidArgumentException($old['id']===$policy['id']?'already imported':'Existing discount policy protected.');
        } catch (InvalidArgumentException $e) {$status=$e->getMessage();}
        $out[$id]=['id'=>$id,'status'=>$status,'policy'=>$policy,'evidence'=>[$evidence]];
    }
    // Competing terms are never silently selected. Identical policies can
    // agree across sources; differing conditions or amounts are held.
    foreach ($out as $id=>&$item) if ($item['policy'] && $item['status']==='ready') {
        foreach ($out as $otherId=>$other) if ($id!==$otherId && $other['policy'] &&
            llama_fee_policy_key($item['policy'])===llama_fee_policy_key($other['policy']) && $item['policy']!==$other['policy']) {
            $item['status']='Conflicting discount terms';break;
        }
    }
    unset($item);return $out;
}

/** Human-readable rows for the existing review UI, not raw JSON. */
function llama_import_pricing_schedule_display(array $schedule,array $seasons,array $holidays): array
{
    $out=[];$seasonNames=array_column($seasons,'name','id');$holidayNames=array_column($holidays,'name','id');
    $add=static function(array $part,string $label) use (&$out,$seasonNames,$holidayNames):void {
        foreach (['price'=>'Base / weekday','weekend_price'=>'Weekend','holiday_price'=>'Holiday'] as $key=>$name)
            if (isset($part[$key])) $out[]=['period'=>$label.' · '.$name,'amount'=>$part[$key]];
        foreach ($part['holiday_prices']??[] as $id=>$amount) $out[]=['period'=>$label.' · '.($holidayNames[$id]??'Holiday #'.$id),'amount'=>$amount];
        foreach ($part['seasons']??[] as $s) foreach (['price'=>'Base / weekday','weekend_price'=>'Weekend','holiday_price'=>'Holiday'] as $key=>$name)
            if (isset($s[$key])) $out[]=['period'=>$label.' · '.($seasonNames[$s['season_id']]??'Season #'.$s['season_id']).' · '.$name,'amount'=>$s[$key]];
    };
    if (isset($schedule['occupancy_tiers'])) foreach ($schedule['occupancy_tiers'] as $tier) $add($tier,$tier['min_people'].' to '.($tier['max_people']??'unlimited').' people');
    else $add($schedule,'Rate');
    return $out;
}
