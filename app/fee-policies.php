<?php
declare(strict_types=1);

/** Existing Scout Report amounts remain canonical. The policy describes how
 * they are charged, not a second copy of the amount. Extra vehicles can use
 * the existing vehicle_night schedule; that and the reported fee are alternatives. */
function llama_fee_policy_catalog(): array
{
    return [
        'reservation'=>['label'=>'Reservation / booking','field'=>'reservation_fee'],
        'entrance'=>['label'=>'Entrance / facility','field'=>'entrance_facility_fee'],
        'parking'=>['label'=>'Parking / pass','field'=>'parking_fee'],
        'entrance_parking'=>['label'=>'Combined entrance / parking','field'=>'parking_entrance_fee'],
        'membership'=>['label'=>'Membership','field'=>'membership_fee'],
        'extra_vehicle'=>['label'=>'Extra vehicle','field'=>'extra_vehicle_fee'],
        'electricity'=>['label'=>'Electricity','field'=>null],
        'water'=>['label'=>'Water','field'=>null],
        'sewer'=>['label'=>'Sewer','field'=>null],
        'utility_bundle'=>['label'=>'Combined utilities','field'=>null],
        'tax'=>['label'=>'Tax','field'=>null],
        'deposit'=>['label'=>'Deposit','field'=>null],
        'permit'=>['label'=>'Camping permit / pass','field'=>null],
        'service'=>['label'=>'Other service fee','field'=>null],
        'discount'=>['label'=>'Discount / pass benefit','field'=>null],
    ];
}

/** Stable references to the existing discounts_available question options.
 * These are eligibility categories, not a second availability answer. */
function llama_discount_policy_categories(): array
{
    return ['senior'=>'Senior','military_veteran'=>'Military/Veteran','disability_access'=>'Disability/Access',
        'interagency_pass'=>'Interagency Pass','annual_pass'=>'Annual Pass','resident_local'=>'Resident/Local',
        'membership'=>'Membership','first_responder'=>'First Responder','other'=>'Other'];
}

function llama_discount_policy_targets(): array
{
    return ['lodging'=>'Camping rate','reservation'=>'Reservation fee','entrance'=>'Entrance fee',
        'parking'=>'Parking fee','entrance_parking'=>'Combined entrance / parking','membership'=>'Membership fee',
        'extra_vehicle'=>'Extra vehicle fee','electricity'=>'Electricity','water'=>'Water','sewer'=>'Sewer',
        'utility_bundle'=>'Combined utilities'];
}

/** Separate named taxes, deposits, permits and services may coexist. */
function llama_fee_policy_key(array $row): string
{
    if ($row['kind']==='discount') return 'discount:'.$row['discount_category'].':'.$row['discount_target'];
    return in_array($row['kind'],['tax','deposit','permit','service'],true)
        ? $row['kind'].':'.mb_strtolower(trim($row['name'])) : $row['kind'];
}

function llama_fee_policies_validate(mixed $raw): array
{
    if (!is_array($raw) || !array_is_list($raw) || count($raw)>60) throw new InvalidArgumentException('Invalid or excessive additional fee policies.');
    $catalog=llama_fee_policy_catalog(); $rows=[];
    foreach ($raw as $i=>$policy) {
        if (!is_array($policy) || array_is_list($policy)) throw new InvalidArgumentException('Invalid fee policy.');
        $id=$policy['id'] ?? 'fee-'.$i;
        $kind=$policy['kind'] ?? '';
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$id) || in_array($id,array_column($rows,'id'),true)
            || !is_string($kind) || !isset($catalog[$kind])) throw new InvalidArgumentException('Invalid fee identifier or category.');
        $name=$policy['name'] ?? $catalog[$kind]['label'];
        if (!is_string($name) || trim($name)==='' || mb_strlen($name)>120) throw new InvalidArgumentException('Enter a fee name.');
        $ids=$policy['site_ids'] ?? [];
        if (!is_array($ids) || !array_is_list($ids) || count($ids)>1000) throw new InvalidArgumentException('Invalid fee Site selection.');
        foreach ($ids as $siteId) if (!is_int($siteId) || $siteId<1) throw new InvalidArgumentException('Invalid fee Site.');
        $ids=array_values(array_unique($ids));sort($ids,SORT_NUMERIC);
        $seasons=$policy['season_ids'] ?? [];
        if (!is_array($seasons) || !array_is_list($seasons) || count($seasons)>30) throw new InvalidArgumentException('Invalid fee seasons.');
        foreach ($seasons as $seasonId) if (!is_int($seasonId) || $seasonId<1) throw new InvalidArgumentException('Invalid fee season.');
        $seasons=array_values(array_unique($seasons));sort($seasons,SORT_NUMERIC);
        $discountCategory=$policy['discount_category'] ?? null;
        $discountTarget=$policy['discount_target'] ?? null;
        if ($kind==='discount') {
            if (!is_string($discountCategory) || !isset(llama_discount_policy_categories()[$discountCategory])
                || !is_string($discountTarget) || !isset(llama_discount_policy_targets()[$discountTarget])) throw new InvalidArgumentException('Choose an existing discount category and charge to which it applies.');
        } elseif ($discountCategory!==null || $discountTarget!==null) throw new InvalidArgumentException('Discount terms apply only to discounts.');
        $status=$policy['status'] ?? 'unknown';
        if (!in_array($status,['required','conditional','optional','included','not_charged','unknown'],true)) throw new InvalidArgumentException('Choose whether the fee applies.');
        if ($kind==='discount' && !in_array($status,['conditional','unknown'],true)) throw new InvalidArgumentException('Discount terms require confirmed eligibility, not automatic application.');
        $basis=$policy['basis'] ?? 'unknown';
        if (!in_array($basis,['unknown','reservation','stay','night','day','week','month','season','person','person_night','person_day','vehicle','vehicle_night','vehicle_day','extra_vehicle_night','extra_vehicle_stay','pass','kwh','gallon','percent'],true)) throw new InvalidArgumentException('Invalid fee billing basis.');
        $field=$catalog[$kind]['field'];
        $source=$policy['amount_source'] ?? ($field!==null?'report':'fixed');
        $allowed=$field!==null ? ['report'] : ['fixed'];
        if ($kind==='extra_vehicle') $allowed[]='vehicle_rate';
        if (!in_array($source,$allowed,true)) throw new InvalidArgumentException('Reuse the existing amount instead of duplicating a fee.');
        if ($source==='vehicle_rate' && $basis!=='extra_vehicle_night') throw new InvalidArgumentException('The existing extra vehicle rate is per extra vehicle per night.');
        if ($basis==='percent' && !in_array($kind,['tax','discount'],true)) throw new InvalidArgumentException('Percentage billing applies to taxes and discounts.');
        if ($kind==='discount' && !in_array($basis,['unknown','percent','night','stay'],true)) throw new InvalidArgumentException('Choose percentage, per-night or per-stay discount terms.');
        if ($kind==='tax' && !in_array($basis,['unknown','percent','night','stay','person_night'],true)) throw new InvalidArgumentException('Invalid tax billing basis.');
        if ($basis==='kwh' && $kind!=='electricity') throw new InvalidArgumentException('Kilowatt-hour pricing applies to electricity.');
        if ($basis==='gallon' && $kind!=='water') throw new InvalidArgumentException('Per-gallon pricing applies to water.');
        if ($source!=='fixed' && array_key_exists('amount',$policy) && $policy['amount']!==null) throw new InvalidArgumentException('Do not duplicate existing Scout Report or extra vehicle amounts.');
        $rawAmount=$policy['amount'] ?? null;
        if ($source==='fixed' && $basis==='percent' && $rawAmount!==null && $rawAmount!=='') {
            if (!is_numeric($rawAmount) || !is_finite((float)$rawAmount) || (float)$rawAmount<0 || (float)$rawAmount>100) throw new InvalidArgumentException('Percentage must be between 0 and 100.');
            $amount=round((float)$rawAmount,4);
        } else $amount=$source==='fixed'?llama_pricing_amount($rawAmount):null;
        if (in_array($status,['included','not_charged'],true) && $amount!==null && $amount>0) throw new InvalidArgumentException('Included or uncharged fees cannot add a positive charge.');
        $included=$policy['included_vehicles'] ?? null;
        if ($included!==null && ($kind!=='extra_vehicle' || !is_int($included) || $included<0 || $included>1000)) throw new InvalidArgumentException('Invalid included vehicle allowance.');
        $validity=$policy['valid_days'] ?? null;
        if ($validity!==null && ($basis!=='pass' || !is_int($validity) || $validity<1 || $validity>3660)) throw new InvalidArgumentException('Pass validity must be a positive number of days.');
        $taxBase=$policy['tax_base'] ?? 'unknown';
        if (!in_array($taxBase,['unknown','lodging','lodging_and_mandatory_fees'],true) || ($taxBase!=='unknown' && ($kind!=='tax' || $basis!=='percent'))) throw new InvalidArgumentException('Specify a taxable base only for a percentage tax.');
        $refund=$policy['refundability'] ?? 'unknown';
        if (!in_array($refund,['unknown','refundable','partially_refundable','nonrefundable'],true) || ($refund!=='unknown' && $kind!=='deposit')) throw new InvalidArgumentException('Refundability applies to deposits.');
        $condition=$policy['condition'] ?? '';
        $notes=$policy['notes'] ?? '';
        $url=$policy['source_url'] ?? '';
        $verified=$policy['verified_on'] ?? '';
        if (!is_string($condition) || mb_strlen($condition)>500 || !is_string($notes) || mb_strlen($notes)>1000
            || !is_string($url) || strlen($url)>2048 || !is_string($verified)) throw new InvalidArgumentException('Invalid fee evidence.');
        if ($status==='conditional' && trim($condition)==='') throw new InvalidArgumentException('Describe when the conditional fee applies.');
        $url=trim($url);
        if ($url!=='' && (!filter_var($url,FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)),['http','https'],true))) throw new InvalidArgumentException('Invalid fee source URL.');
        foreach ($rows as $other) {
            $sameLevel=(!$ids && !$other['site_ids']) || ($ids && $other['site_ids'] && array_intersect($ids,$other['site_ids']));
            $canOverlap=!$ids || !$other['site_ids'] || array_intersect($ids,$other['site_ids']);
            $otherSeasons=$other['season_ids'] ?? [];
            $sameSeasonLevel=(!$seasons && !$otherSeasons) || ($seasons && $otherSeasons && array_intersect($seasons,$otherSeasons));
            $seasonOverlap=!$seasons || !$otherSeasons || array_intersect($seasons,$otherSeasons);
            $key=llama_fee_policy_key(['kind'=>$kind,'name'=>$name,'discount_category'=>$discountCategory,'discount_target'=>$discountTarget]);
            if ($sameLevel && $sameSeasonLevel && llama_fee_policy_key($other)===$key) throw new InvalidArgumentException('Overlapping fee policies for the same category and season.');
            $pair=[$kind,$other['kind']];
            if ($canOverlap && $seasonOverlap && in_array('entrance_parking',$pair,true) && array_intersect(['entrance','parking'],$pair)) throw new InvalidArgumentException('A combined entrance/parking charge cannot overlap separate entrance or parking policies.');
            if ($canOverlap && $seasonOverlap && in_array('utility_bundle',$pair,true) && array_intersect(['electricity','water','sewer'],$pair)) throw new InvalidArgumentException('A combined utility charge cannot overlap separate utility policies.');
        }
        $rows[]=['id'=>$id,'kind'=>$kind,'name'=>trim($name),'site_ids'=>$ids,'status'=>$status,'basis'=>$basis,
            'amount_source'=>$source,'amount'=>$amount,'included_vehicles'=>$included,'valid_days'=>$validity,
            'tax_base'=>$taxBase,'refundability'=>$refund,'condition'=>trim($condition),'notes'=>trim($notes),
            'source_url'=>$url,'verified_on'=>$verified===''?'':llama_pricing_date($verified)];
        if ($seasons) $rows[count($rows)-1]['season_ids']=$seasons;
        if ($kind==='discount') {
            $rows[count($rows)-1]['discount_category']=$discountCategory;
            $rows[count($rows)-1]['discount_target']=$discountTarget;
        }
    }
    return $rows;
}

/** Scope first, then explicit season: Site-season > Site > Place-season > Place.
 * Callers supply the canonical active season for a date; no season selects
 * only normal policies. Discounts are never returned as charges. */
function llama_fee_policy_resolve(array $doc, ?int $siteId, ?int $seasonId, bool $discounts): array
{
    if (!empty($doc['invalid'])) return [];
    $chosen=[];$ranks=[];
    foreach ($doc['fee_policies'] ?? [] as $row) {
        if (($row['kind']==='discount')!==$discounts) continue;
        if ($row['site_ids'] && ($siteId===null || !in_array($siteId,$row['site_ids'],true))) continue;
        $seasons=$row['season_ids'] ?? [];
        if ($seasons && ($seasonId===null || !in_array($seasonId,$seasons,true))) continue;
        $rank=($row['site_ids']?2:0)+($seasons?1:0);
        $key=llama_fee_policy_key($row);
        if (!isset($ranks[$key]) || $rank>$ranks[$key]) {
            $chosen[$key]=$row;$ranks[$key]=$rank;
        }
    }
    return array_values($chosen);
}

function llama_fee_policies_for_target(array $doc, ?int $siteId=null, ?int $seasonId=null): array
{
    return llama_fee_policy_resolve($doc,$siteId,$seasonId,false);
}

/** Only approved, effective Scout Report categories can expose discount terms.
 * Eligibility, exclusions, and stacking still require separate confirmation.
 * This does not subtract any amount or assert a visitor qualifies. */
function llama_discount_policies_for_target(array $doc,array $approvedCategories,?int $siteId=null,?int $seasonId=null): array
{
    if (array_intersect(['none','unknown'],$approvedCategories)) return [];
    return array_values(array_filter(llama_fee_policy_resolve($doc,$siteId,$seasonId,true),
        static fn($row)=>in_array($row['discount_category'],$approvedCategories,true)));
}
