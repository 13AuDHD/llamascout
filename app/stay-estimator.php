<?php
declare(strict_types=1);

require_once __DIR__ . '/place-pricing.php';

/** A full calendar month is first-of-month to first-of-next-month.
 * Mid-month anniversary billing and partial months require published terms. */
function llama_stay_calendar_months(DateTimeImmutable $start, DateTimeImmutable $end): ?int
{
    if ($start->format('d')!=='01' || $end->format('d')!=='01' || $end<=$start) return null;
    return ((int)$end->format('Y')-(int)$start->format('Y'))*12
        +(int)$end->format('n')-(int)$start->format('n');
}

/**
 * Informational estimate for one authorized overnight Site.
 * Each night is supplied by the server with its canonical season, effective
 * published report values and known operating status. Never accept those
 * facts from a visitor. The caller owns access, date/season and closure reads.
 * No reservation, availability, payment or discount eligibility is inferred.
 */
function llama_stay_estimate(array $doc,array $site,string $arrival,string $departure,int $people,int $vehicles,array $nights,string $unit='night'): array
{
    llama_pricing_date($arrival);llama_pricing_date($departure);
    $start=new DateTimeImmutable($arrival);$end=new DateTimeImmutable($departure);
    $count=(int)$start->diff($end)->format('%r%a');
    if ($count<1 || $count>366 || $people<1 || $people>100000 || $vehicles<1 || $vehicles>1000
        || !in_array($unit,['night','week','month','stay'],true) || count($nights)!==$count
        || (int)($site['id'] ?? 0)<1 || llama_pricing_site_unit($site)!=='night') {
        throw new InvalidArgumentException('Select an overnight Site, 1 to 366 nights, and valid party and vehicle counts.');
    }
    $siteId=(int)$site['id'];
    $lines=[];$pending=[];$deposits=[];$discounts=[];$warnings=[];$blocked=[];
    $known=0;$lodging=0;$lodgingComplete=true;$packages=[];$feesByKey=[];$nightly=[];
    $discountCoverage=[];$deferredTaxes=[];$mandatoryFees=0;
    $detailed=empty($doc['invalid']) && ($doc['profile']['mode'] ?? 'detailed')==='detailed';
    $capacity=filter_var($site['max_people'] ?? null,FILTER_VALIDATE_INT);
    if ($capacity!==false && $capacity>0 && $people>$capacity) $blocked['capacity']='Party exceeds the reported Site capacity.';
    $vehicleCapacity=filter_var($site['max_vehicles'] ?? null,FILTER_VALIDATE_INT);
    if ($vehicleCapacity!==false && $vehicleCapacity>0 && $vehicles>$vehicleCapacity) $blocked['vehicles']='Vehicle count exceeds the reported Site capacity.';
    $catalog=llama_fee_policy_catalog();
    $cents=static fn(float $amount):int=>(int)round($amount*100);
    $line=static fn(string $name,int $amount):array=>['name'=>$name,'amount'=>$amount/100];
    $add=static function(array &$bucket,string $key,string $name,string $reason):void {
        $bucket[$key]=['name'=>$name,'reason'=>$reason];
    };
    for ($i=0;$i<$count;$i++) {
        $date=$start->modify('+'.$i.' days')->format('Y-m-d');
        $night=$nights[$i] ?? [];
        if (($night['date'] ?? '')!==$date || !is_array($night['values'] ?? null)) throw new InvalidArgumentException('The canonical stay context is incomplete.');
        $season=$night['season_id'] ?? null;
        if ($season!==null && (!is_int($season)||$season<1)) throw new InvalidArgumentException('Invalid canonical season.');
        $values=$night['values'];
        $stayLimit=$values['stay_limit_days']??null;
        // The existing question expresses a limit in days, not a billing unit.
        // More nights than the reported days necessarily exceeds that limit;
        // an equal or shorter stay is not proof of compliance (day counting,
        // previous visits and rolling windows may differ by provider).
        if (is_string($stayLimit)&&preg_match('/^([1-9][0-9]*) nights?$/D',$stayLimit,$nightLimit)) {
            $limit=(int)$nightLimit[1];
            if ($count>$limit) $blocked['stay-limit-nights-'.$limit]='The stay exceeds a reported '.$limit.'-night stay limit.';
        } elseif ((is_int($stayLimit)||is_string($stayLimit))
            && preg_match('/^[1-9][0-9]{0,3}$/D',(string)$stayLimit)) {
            $limit=(int)$stayLimit;
            if ($count>$limit) $blocked['stay-limit-'.$limit]='The stay exceeds a reported '.$limit.'-day stay limit.';
            $warnings['stay-limit-history']='Confirm how the provider counts stay days and any rolling limits or previous visits.';
        } elseif ($stayLimit==='permit-limit' || $stayLimit==='varies-by-season') {
            $warnings['stay-limit-terms']='The published stay limit depends on the permit or season; confirm the applicable limit.';
        }
        $status=$night['operating_status'] ?? 'unknown';
        if ($status==='closed') $blocked['closure']='One or more requested nights are reported closed.';
        elseif ($status!=='open') $warnings['operation']='Operating status is not confirmed for every night.';
        $daily=$doc;unset($daily['_base_only']);$daily['_season_id']=$season;
        $price=$detailed?llama_pricing_for_site($daily,$site,$date,$unit,$people):[];
        if (($price['state'] ?? '')!=='priced' || !isset($price['amount'])) {
            $lodgingComplete=false;
            $add($pending,'lodging','Camping rate','One or more nights have no confirmed applicable price.');
        } elseif ($unit==='night') {
            $n=$cents((float)$price['amount']);$lodging+=$n;
            $nightly[$n]=($nightly[$n]??0)+1;
        } else {
            $packages[]=[$price['row_id']??'',(float)$price['amount'],$price['stay_terms']??null];
        }
        if (empty($doc['invalid']) && !empty($doc['reservation_rules'])) {
            $rules=llama_reservation_rules_for_night($doc,$siteId,$season,$date,$arrival);
            if (($rules['minimum_nights']??0)>$count) $blocked['minimum']='The stay is shorter than a published minimum stay requirement.';
            $blocked += llama_reservation_missing_blocks($rules['active'],$doc['holidays']??[],$date,$arrival,$departure);
        }
        $approved=$values['discounts_available']??[];
        if (is_string($approved)) $approved=json_decode($approved,true);
        if (!is_array($approved)) $approved=[];
        foreach (llama_discount_policies_for_target($daily,$approved,$siteId,$season) as $discount) {
            $discounts[$discount['id']]=['name'=>$discount['name'],'amount'=>$discount['amount'],'basis'=>$discount['basis'],
                'condition'=>$discount['condition'],'target'=>$discount['discount_target']];
            $discountCoverage[$discount['id']][]=$date;
        }
        $policies=llama_fee_policies_for_target($daily,$siteId,$season);
        $represented=[];
        foreach ($policies as $fee) {
            $key=llama_fee_policy_key($fee);$represented[$fee['kind']]=true;
            $amount=null;
            if ($fee['amount_source']==='fixed') $amount=$fee['amount'];
            elseif ($fee['amount_source']==='report') {
                $raw=$values[$catalog[$fee['kind']]['field']]??null;
                if (is_numeric($raw)&&is_finite((float)$raw)&&(float)$raw>=0&&(float)$raw<=999999.99) $amount=(float)$raw;
            } elseif ($detailed) {
                $vehicle=llama_pricing_for_site($daily,$site,$date,'vehicle_night');
                if (($vehicle['state']??'')==='priced' && isset($vehicle['amount'])) $amount=(float)$vehicle['amount'];
            }
            $feesByKey[$key][]=['fee'=>$fee,'amount'=>$amount,'night'=>$i];
        }
        // A legacy amount alone does not establish its unit or applicability.
        foreach ($catalog as $kind=>$definition) {
            if ($kind==='discount'||isset($represented[$kind])||$definition['field']===null) continue;
            if (isset($values[$definition['field']]) && is_numeric($values[$definition['field']]) && (float)$values[$definition['field']]>0)
                $add($pending,'legacy-'.$kind,$definition['label'],'Reported amount without a matching billing policy; confirm the charge.');
        }
        if ($detailed) {
            $personRate=llama_pricing_for_site($daily,$site,$date,'person_night');
            if (($personRate['state']??'')==='priced' && ($personRate['amount']??0)>0)
                $add($pending,'person-rate','Per-person rate','Confirm whether this is an alternative lodging rate or an additional charge.');
        }
        if (!isset($represented['extra_vehicle']) && $detailed) {
            $vehicle=llama_pricing_for_site($daily,$site,$date,'vehicle_night');
            if (($vehicle['state']??'')==='priced' && ($vehicle['amount']??0)>0)
                $add($pending,'legacy-extra_vehicle','Extra vehicle','Published vehicle rate without a confirmed included-vehicle allowance.');
        }
    }
    if ($unit!=='night' && $lodgingComplete) {
        $first=$packages[0]??null;$terms=$first[2]??null;
        $same=$first!==null && count($packages)===$count;
        foreach ($packages as $package) if ($package!==$first) $same=false;
        $basis=$terms['billing_basis']??'unknown';$period=$terms['period_nights']??0;
        $qualifies=$count>=($terms['min_nights']??1) && $count<=($terms['max_nights']??3660);
        $quantity=null;
        if ($basis==='fixed_nights' && $period>0 && $count%$period===0) $quantity=intdiv($count,$period);
        if ($unit==='month' && $basis==='calendar_month') $quantity=llama_stay_calendar_months($start,$end);
        if ($unit==='stay' && $basis==='whole_stay') $quantity=1;
        // Fixed stay package is one package, never an assumed repeatable rate.
        if ($unit==='stay' && $quantity!==1) $quantity=null;
        if ($same && $qualifies && $quantity!==null) {
            $lodging=$quantity*$cents($first[1]);
            $lines[]=$line('Camping package ('.$quantity.' × '.llama_pricing_money($first[1]).')',$lodging);
        } else {
            $lodgingComplete=false;
            $add($pending,'lodging','Camping package','Billing period, qualifying stay, or changing rate requires confirmation. No automatic proration.');
        }
    }
    if ($unit==='night') foreach ($nightly as $amount=>$quantity) $lines[]=$line($quantity.' night(s) × '.llama_pricing_money($amount/100),$amount*$quantity);
    $known=$lodging;
    foreach ($feesByKey as $key=>$entries) {
        $name=$entries[0]['fee']['name'];$feeTotal=0;$feeComplete=true;$depositType=null;$chargeMode=null;$once=null;
        $taxBaseByNight=[];$taxBase=null;$reason='Applicability, amount, billing terms or seasonal changes require confirmation.';
        foreach ($entries as $entry) {
            $fee=$entry['fee'];$amount=$entry['amount'];$status=$fee['status'];$basis=$fee['basis'];
            if ($fee['kind']==='deposit') {
                $type=$fee['refundability'];
                if ($depositType!==null && $depositType!==$type) {$feeComplete=false;break;}
                $depositType=$type;
            }
            if (in_array($status,['included','not_charged'],true)) {
                if ($chargeMode==='once') {$feeComplete=false;break;}
                continue;
            }
            // Metered utilities need actual consumption. Pass duration does
            // not establish how many passes a group needs or renewal rules.
            if ($basis==='pass' && $amount!==null) {
                $validity=$fee['valid_days']??null;
                $reason='Published pass price on '.$nights[$entry['night']]['date'].': '.llama_pricing_money((float)$amount).' per pass.'
                    .($validity!==null?' Valid for '.$validity.' day(s).':' Validity not reported.')
                    .' Confirm applicability, how many passes are needed and whether renewal is required.';
                if ($validity!==null && $count>$validity) $reason.=' The stay exceeds one pass validity period.';
                $feeComplete=false;break;
            }
            if (($basis==='kwh' || $basis==='gallon') && $amount!==null) {
                $reason='Metered rate on '.$nights[$entry['night']]['date'].': '.llama_pricing_money((float)$amount).($basis==='kwh'?' per kWh.':' per gallon.')
                    .' Actual usage is required to calculate the charge.';
                $feeComplete=false;break;
            }
            if ($status!=='required') {$feeComplete=false;break;}
            if ($amount===null) {$feeComplete=false;break;}
            // Only compute explicit, unambiguous billing units. No daily
            // checkout assumption, partial periods or assumed monthly basis.
            $perNight=match($basis) {
                'night'=>1,'person_night'=>$people,'vehicle_night'=>$vehicles,
                'extra_vehicle_night'=>$fee['included_vehicles']===null?null:max(0,$vehicles-$fee['included_vehicles']),
                default=>null
            };
            if ($perNight!==null) {
                if ($chargeMode!==null && $chargeMode!=='night') {$feeComplete=false;break;}
                $chargeMode='night';$feeTotal+=$perNight*$cents((float)$amount);continue;
            }
            $quantity=match($basis) {
                'reservation','stay'=>1,'person'=>$people,'vehicle'=>$vehicles,
                'extra_vehicle_stay'=>$fee['included_vehicles']===null?null:max(0,$vehicles-$fee['included_vehicles']),
                'week'=>$count%7===0?intdiv($count,7):null,
                default=>null
            };
            if ($quantity!==null) {
                $candidate=[$basis,$quantity,$amount,$fee['id']];
                if (($chargeMode!==null&&$chargeMode!=='once')||($once!==null&&$once!==$candidate)) {$feeComplete=false;break;}
                $chargeMode='once';$once=$candidate;continue;
            }
            // Percent taxes are resolved after non-tax charges. Do not tax
            // another tax, a refundable deposit or an unconfirmed charge.
            if ($fee['kind']==='tax' && $basis==='percent' && in_array($fee['tax_base'],['lodging','lodging_and_mandatory_fees'],true) && $lodgingComplete) {
                if (($chargeMode!==null&&$chargeMode!=='tax') || ($taxBase!==null&&$taxBase!==$fee['tax_base'])) {$feeComplete=false;break;}
                $chargeMode='tax';$taxBase=$fee['tax_base'];$taxBaseByNight[]=(float)$amount;continue;
            }
            $feeComplete=false;break;
        }
        if ($chargeMode==='once') {
            if (count($entries)!==$count || $once===null) $feeComplete=false;
            // A waived night before a once-per-stay fee is also ambiguous.
            foreach ($entries as $entry) if ($entry['fee']['status']!=='required') $feeComplete=false;
            if ($once!==null) $feeTotal=$once[1]*$cents((float)$once[2]);
        }
        if ($chargeMode==='tax') {
            if (count($taxBaseByNight)!==$count || count(array_unique($taxBaseByNight,SORT_REGULAR))!==1) $feeComplete=false;
            else {
                $deferredTaxes[$key]=['name'=>$name,'base'=>$taxBase,'percent'=>$taxBaseByNight[0]];
                continue;
            }
        }
        if (!$feeComplete) {
            $add($pending,$key,$name,$reason);
            continue;
        }
        if ($chargeMode===null) continue;
        if ($depositType!==null && $depositType!=='nonrefundable') {
            $deposits[]=$line($name,$feeTotal)+['refundability'=>$depositType];continue;
        }
        $lines[]=$line($name,$feeTotal);$known+=$feeTotal;
        if ($entries[0]['fee']['kind']!=='tax') $mandatoryFees+=$feeTotal;
    }
    // Do not compute a broader taxable base while other documented
    // charges remain unresolved. Ignore unresolved taxes themselves.
    $unresolvedCharge=false;
    foreach (array_keys($pending) as $key) {
        if (!str_starts_with($key,'tax:')) {$unresolvedCharge=true;break;}
    }
    foreach ($deferredTaxes as $key=>$tax) {
        if ($tax['base']==='lodging_and_mandatory_fees' && $unresolvedCharge) {
            $add($pending,$key,$tax['name'],'Taxable mandatory charges are not fully resolved.');
            continue;
        }
        $base=$lodging+($tax['base']==='lodging_and_mandatory_fees'?$mandatoryFees:0);
        $feeTotal=(int)round($base*$tax['percent']/100);
        $lines[]=$line($tax['name'],$feeTotal);$known+=$feeTotal;
    }
    foreach ($discounts as $id=>&$discount) {
        $dates=$discountCoverage[$id];
        $discount['reported_nights']=count($dates);
        $discount['first_reported_night']=$dates[0];
        $discount['last_reported_night']=$dates[count($dates)-1];
        $discount['covers_stay']=count($dates)===$count;
    }
    unset($discount);
    if ($blocked) $warnings['blocked']='Published restrictions conflict with this stay; the estimate is not a booking recommendation.';
    $warnings['coverage']='Only documented, calculable charges are included. Unreported fees, taxes and discounts may change the total.';
    $warnings['availability']='Not a reservation or live availability check.';
    $warnings['stay-history']='Prior stays, permit eligibility and cumulative or rolling stay allowances are not verified.';
    return ['currency'=>'USD','nights'=>$count,'unit'=>$unit,'known_subtotal'=>$known/100,
        'lodging_complete'=>$lodgingComplete,'lines'=>$lines,'unresolved'=>array_values($pending),
        'deposits'=>$deposits,'potential_discounts'=>array_values($discounts),'restrictions'=>array_values($blocked),
        'warnings'=>array_values($warnings),'is_final_total'=>false];
}
