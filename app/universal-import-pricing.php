<?php
declare(strict_types=1);
require_once __DIR__.'/universal-import-place.php';
require_once __DIR__.'/admin-campsite-pricing.php';
require_once __DIR__.'/universal-import-pricing-schedules.php';
require_once __DIR__.'/admin-fee-policies.php';

/** Rates are not Scout Report fields. Only explicit fixed USD amounts with
 * an explicit accommodation billing unit are accepted by this first pass. */
function llama_import_rate_amount(string $raw,string $currency): ?float
{
    $raw=trim($raw);
    if (in_array(strtolower($raw),['free','no charge','no fee'],true)) return 0.0;
    if (!preg_match('/^(?:(USD|\$)\s*)?(\d{1,6}(?:\.\d{1,2})?)$/iD',$raw,$m)) return null;
    if ($currency!=='' && strtoupper($currency)!=='USD') return null;
    if (($m[1]??'')==='' && strtoupper($currency)!=='USD') return null;
    return llama_pricing_amount($m[2]);
}

function llama_import_rate_columns(array $row): array
{
    $out=[];$conflicts=[];
    foreach ($row['fields']??[] as $key=>$value) {
        $token=llama_import_review_token((string)$key);
        if (isset($out[$token]) && $out[$token]!==trim((string)$value)) $conflicts[$token]=true;
        $out[$token]=trim((string)$value);
    }
    return [$out,$conflicts];
}

/** Exact Site IDs and exact map legend category only. Do not use electrical
 * amperage as a substitute for Standard, Premium, Big Rig, etc. */
function llama_import_rate_map_categories(array $workspace,array $place,array $inventory): array
{
    $codes=[];
    foreach ($inventory as $site) $codes[mb_strtolower((string)$site['site_code'])][]=$site;
    $categories=[];$bad=[];$siteLabels=[];
    foreach ($workspace['sources'] as $source) foreach ($source['rows']??[] as $row) {
        if (($row['kind']??'')!=='site') continue;
        [$fields,$conflicts]=llama_import_rate_columns($row);
        $category=$fields['maplegendcategory']??'';
        if ($category==='') continue;
        $c=llama_import_review_candidate($row);
        if (strcasecmp($c['parent'],$place['name'])!==0) {
            if ($c['parent']==='') $bad[mb_strtolower($category)]=true;
            continue;
        }
        $key=mb_strtolower($category);
        $code=$c['answers']['site_number']['value']??null;
        $options=is_string($code)?($codes[mb_strtolower($code)]??[]):[];
        if ($conflicts || count($options)!==1 || $options[0]['site_code']!==$code || empty($options[0]['is_active'])
            || isset($c['answers']['site_loop']) || array_filter($c['held'],static fn($h)=>($h['key']??'')==='site_loop')) {
            $bad[$key]=true;continue;
        }
        $id=(int)$options[0]['id'];
        $siteLabels[$id][$key]=true;
        $categories[$key][$id]=['source'=>$source['label'],'hash'=>$source['sha256'],'record'=>$row['location'],'code'=>$code,'legend'=>$category];
    }
    foreach ($siteLabels as $labels) if (count($labels)>1) foreach ($labels as $key=>$_) $bad[$key]=true;
    foreach ($bad as $key=>$_) unset($categories[$key]);
    return $categories;
}

/** Read structured table rows. Preserve every held monetary observation;
 * generic fees, discounts, conditions and ambiguous billing units never
 * turn into an accommodation rate. */
function llama_import_rate_observations(array $workspace,array $place,array $inventory,array $seasons): array
{
    $categories=llama_import_rate_map_categories($workspace,$place,$inventory);
    $byCode=[];$byId=[];
    foreach ($inventory as $site) {
        $byCode[mb_strtolower((string)$site['site_code'])][]=$site;
        $byId[(int)$site['id']]=$site;
    }
    $workspace=llama_import_pricing_expand($workspace);
    $out=[];$held=[];$textFindings=[];
    $amountKeys=['nightlyrate'=>'night','nightlyprice'=>'night','ratepernight'=>'night','pricepernight'=>'night',
        'dailyaccommodationrate'=>'day','dayusesiterate'=>'day','weeklyrate'=>'week','monthlyrate'=>'month',
        'extravehiclepernight'=>'vehicle_night'];
    foreach ($workspace['sources'] as $sid=>$source) foreach ($source['rows']??[] as $index=>$row) {
        [$fields,$conflicts]=llama_import_rate_columns($row);
        $monetary=array_filter($fields,static fn($v,$k)=>(preg_match('/fee|price|rate|discount|charge|cost|amount|tax|surcharge/',$k) || $k==='extravehiclepernight') && $v!=='',ARRAY_FILTER_USE_BOTH);
        if (!$monetary || isset($fields['discountcategory'])) continue;
        $parents=array_values(array_unique(array_map('mb_strtolower',array_intersect_key($fields,array_fill_keys(['parentcampground','parentplace','campgroundname','propertyname'],true)))));
        if (count($parents)===1 && $parents[0]!==mb_strtolower($place['name'])) continue;
        $evidence=['source'=>$source['label'],'hash'=>$source['sha256'],'record'=>$row['location'],'fields'=>$row['original_rate_fields']??$row['fields']];
        if (isset($row['pricing_excerpt'])) $evidence['excerpt']=$row['pricing_excerpt'];
        $targetHint=$fields['ratecategory']??$fields['pricingcategory']??$fields['category']??'';
        $codeHint=$fields['sitenumber']??$fields['sitecode']??'';
        $potentialAccommodation=(bool)array_intersect_key($fields,$amountKeys) || isset($fields['weekdayrate']) || isset($fields['weekendrate']) || isset($fields['holidayrate'])
            || isset($fields['accommodationrate']) || isset($fields['nightlyfee']) || isset($fields['campingfee'])
            || isset($fields['ratecategory']) || isset($fields['pricingcategory']);
        $reject=static function(string $reason) use (&$held,$evidence,$targetHint,$codeHint,$potentialAccommodation,$fields):void {
            $held[]=$evidence+['reason'=>$reason,'potential_accommodation'=>$potentialAccommodation,
                'target_hint'=>$targetHint,'code_hint'=>$codeHint,'all_sites'=>strtolower($fields['scope']??'')==='all sites'];
        };
        if (count($parents)>1) {$reject('Conflicting Parent Place names.');continue;}
        $amounts=array_intersect_key($fields,$amountKeys);
        if (!$amounts && isset($fields['accommodationrate'],$fields['billingunit'])) {
            $unit=match(strtolower($fields['billingunit'])) {'night','per night','nightly'=>'night','day','per day'=>'day','week','per week'=>'week','month','per month'=>'month',default=>''};
            $amounts=['accommodationrate'=>$fields['accommodationrate']];
        } else $unit=count($amounts)===1?$amountKeys[array_key_first($amounts)]:'';
        if ($conflicts || count($amounts)!==1 || !$unit) {$reject('No single explicit accommodation rate and billing unit.');continue;}
        // Conditions are never dropped. Accept only the exact structured
        // vocabulary, so extra columns need manual reconciliation.
        $allowed=['name','type','recordtype','parentcampground','parentplace','campgroundname','propertyname',
            'ratecategory','pricingcategory','category','sitenumber','sitecode','currency','billingunit','accommodationrate',
            'seasonstart','seasonend','datekind','scope','daykind','holidayname','minpeople','maxpeople',...array_keys($amountKeys)];
        $unknown=array_diff(array_keys($fields),$allowed);
        if ($unknown) {$reject('Additional source conditions or fields require pricing review: '.implode(', ',$unknown));continue;}
        if (isset($fields['billingunit']) && !in_array(strtolower($fields['billingunit']),[$unit,'per '.$unit,$unit==='night'?'nightly':($unit==='day'?'daily':$unit.'ly')],true)) {
            $reject('Conflicting billing units.');continue;
        }
        $amount=llama_import_rate_amount(reset($amounts),$fields['currency']??'');
        if ($amount===null || (isset($fields['currency']) && strtoupper($fields['currency'])!=='USD')) {$reject('Amount is ambiguous or currency is not explicit USD.');continue;}
        $target=$fields['ratecategory']??$fields['pricingcategory']??$fields['category']??'';
        $code=$fields['sitenumber']??$fields['sitecode']??'';
        if ($code!=='' && ($target!=='' || isset($fields['scope']))) {$reject('Multiple targeting conditions require review.');continue;}
        if (isset($fields['scope']) && strtolower($fields['scope'])!=='all sites') {$reject('Unsupported explicit rate scope.');continue;}
        $ids=[];$mapEvidence=[];
        if ($code!=='') {
            $options=$byCode[mb_strtolower($code)]??[];
            if (count($options)===1 && $options[0]['site_code']===$code && !empty($options[0]['is_active'])) $ids=[(int)$options[0]['id']];
            $target='Site '.$code;
        } elseif (in_array(strtolower($target),['all sites','all campsites'],true) || strtolower($fields['scope']??'')==='all sites') {
            if ($target!=='' && !in_array(strtolower($target),['all sites','all campsites'],true)) {$reject('Conflicting rate scope.');continue;}
            foreach ($inventory as $site) if (!empty($site['is_active'])) $ids[]=(int)$site['id'];
            $target='All current Sites';
        } elseif ($target!=='') {
            $mapEvidence=$categories[mb_strtolower($target)]??[];
            $ids=array_map('intval',array_keys($mapEvidence));
        }
        if (!$ids) {$reject('No verified exact Site selection or map legend category.');continue;}
        sort($ids);
        foreach ($ids as $id) {
            $primary=llama_pricing_site_unit($byId[$id]+['place_type'=>$place['type']]);
            if (($unit==='day')!==($primary==='day')) {$reject('Day-use and overnight Site types cannot share this rate.');continue 2;}
        }
        $seasonId=null;
        if (isset($fields['seasonstart']) || isset($fields['seasonend']) || isset($fields['datekind'])) {
            $kind=$fields['datekind']??'';$start=$fields['seasonstart']??'';$end=$fields['seasonend']??'';
            $matches=[];
            foreach ($seasons as $s) if (!empty($s['is_active']) &&
                (($kind==='annual' && !empty($s['is_recurring']) && $start===($s['start_mmdd']??'') && $end===($s['end_mmdd']??''))
                || ($kind==='dated' && empty($s['is_recurring']) && $start===($s['starts_on']??'') && $end===($s['ends_on']??'')))) $matches[]=(int)$s['id'];
            if ($start==='' || $end==='' || count($matches)!==1) {$reject('Requires exact existing operating season dates.');continue;}
            $seasonId=$matches[0];
        }
        try {$slot=llama_import_pricing_slot($fields,$unit,$seasonId);}
        catch (InvalidArgumentException $e) {$reject($e->getMessage());continue;}
        $identity=[$ids,$unit,$seasonId,$amount];
        if ($slot!==['day'=>'base','holiday'=>'','min'=>null,'max'=>null]) $identity[]=$slot;
        $id=hash('sha256',serialize($identity));
        $out[$id]??=['id'=>$id,'name'=>$target,'ids'=>$ids,'unit'=>$unit,'season_id'=>$seasonId,'amount'=>$amount,'slot'=>$slot,'evidence'=>[],'map_evidence'=>[]];
        $out[$id]['evidence'][]=$evidence;
        $out[$id]['map_evidence']+=$mapEvidence;
    }
    // Keep relevant ordinary prose visible without claiming it is a rate.
    foreach ($workspace['sources'] as $source) {
        foreach (explode("\n",$source['text']??'') as $line) {
            if (count($textFindings)>=60) break 2;
            if (preg_match('/\$\s*\d|\b(?:nightly|weekly|monthly|per night|camping fees?|discounts?|surcharges?|free camping)\b/i',$line)) {
                $textFindings[]=['source'=>$source['label'],'excerpt'=>mb_strcut($line,0,2000,'UTF-8')];
            }
        }
    }
    ksort($out);
    return ['rates'=>$out,'held'=>$held,'text_findings'=>$textFindings];
}

/** Conservative append-only overlap check. Existing category/Area selectors
 * may be indeterminate; only explicit disjoint Site lists prove separation. */
function llama_import_rate_overlap(array $ids,array $match): bool
{
    $existing=$match['site_ids']??[];
    return !$existing || (bool)array_intersect($ids,$existing);
}

function llama_import_rate_plan(array $observations,array $doc,mixed $legacyFee): array
{
    $rates=llama_import_pricing_schedules($observations['rates'],$doc);
    foreach ($rates as $id=>&$rate) {
        $rate['status']=$rate['schedule_error']??'ready';
        if ($rate['status']!=='ready') continue;
        if (!empty($doc['invalid']) || $legacyFee!==null || $doc['profile']!==llama_pricing_empty()['profile']) {
            $rate['status']='existing pricing or legacy fee requires manual review';continue;
        }
        foreach ($rates as $otherId=>$other) if ($id!==$otherId && $rate['unit']===$other['unit'] && array_intersect($rate['ids'],$other['ids'])) {
            $rate['status']='overlapping source rate';break;
        }
        if ($rate['status']!=='ready') continue;
        foreach ($observations['held'] as $hold) {
            if (empty($hold['potential_accommodation'])) continue;
            $target=strtolower($hold['target_hint']??'');
            $code=$hold['code_hint']??'';
            $sameCode=$code!=='' && strcasecmp('Site '.$code,$rate['name'])===0;
            foreach ($rate['map_evidence'] as $map) if ($code!=='' && strcasecmp($map['code'],$code)===0) $sameCode=true;
            if (!empty($hold['all_sites']) || in_array($target,['all sites','all campsites'],true)
                || ($target==='' && $code==='') || $sameCode || strcasecmp($target,$rate['name'])===0
                || $rate['name']==='All current Sites') {
                $rate['status']='unresolved potentially competing source observation';break;
            }
        }
        if ($rate['status']!=='ready') continue;
        foreach ($doc['rows'] as $existing) {
            if ($existing['unit']!==$rate['unit'] || !llama_import_rate_overlap($rate['ids'],$existing['match'])) continue;
            $rate['status']=$existing['id']==='universal-'.substr($id,0,48)?'already imported':'possible existing rate overlap';break;
        }
    }
    unset($rate);
    return ['rates'=>$rates,'held'=>$observations['held'],'text_findings'=>$observations['text_findings']??[]];
}

function llama_import_rate_document(array $doc,array $rate,string $url): array
{
    if ($rate['status']!=='ready') throw new InvalidArgumentException('Rate is not ready.');
    $row=['id'=>'universal-'.substr($rate['id'],0,48),'name'=>$rate['name'],
        'match'=>['site_ids'=>$rate['ids'],'site_selection'=>true],'unit'=>$rate['unit'],
        'source_url'=>$url,'verified_on'=>'','notes'=>'Reviewed Universal Importer source.'];
    if (isset($rate['schedule'])) $row+=$rate['schedule'];
    elseif ($rate['season_id']!==null) $row['seasons']=[['season_id'=>$rate['season_id'],'price'=>$rate['amount']]];
    else $row['price']=$rate['amount'];
    $doc['rows'][]=$row;
    return llama_pricing_validate($doc);
}

function llama_import_rate_preview(PDO $db,array $workspace,int $placeId): array
{
    $q=$db->prepare('SELECT id,name,type,status FROM places WHERE id=?');$q->execute([$placeId]);$place=$q->fetch(PDO::FETCH_ASSOC);
    if (!$place || !in_array($place['status'],['active','featured'],true)) throw new InvalidArgumentException('Choose an active Place.');
    $q=$db->prepare('SELECT * FROM place_campsites WHERE place_id=? ORDER BY id LIMIT 1001');$q->execute([$placeId]);$inventory=$q->fetchAll(PDO::FETCH_ASSOC);
    if (count($inventory)>1000) throw new InvalidArgumentException('Inventory exceeds the 1000-Site review limit.');
    $seasons=llama_seasons_for_place($db,$placeId,true);
    $doc=llama_pricing_document($db,['id'=>$placeId]);
    // Read the existing rules row as the NPS importer does. The retired
    // flat fee is only a blocker if the existing schema still stores it.
    $q=$db->prepare('SELECT * FROM place_rules WHERE place_id=?');$q->execute([$placeId]);
    $legacy=$q->fetch(PDO::FETCH_ASSOC);
    $legacy=['fee'=>$legacy['fee']??null,'extra_vehicle_fee'=>$legacy['extra_vehicle_fee']??null];
    $plan=llama_import_rate_plan(llama_import_rate_observations($workspace,$place,$inventory,$seasons),$doc,$legacy['fee']??null);
    // Discounts Available belongs to Sites. A whole-Place policy requires
    // explicit matching eligibility across every active Site.
    $scoped=llama_report_current_store_available($db)?llama_report_current_store_scoped_for_place($db,$placeId):[];
    $approved=null;
    foreach ($inventory as $site) {
        if (empty($site['is_active'])) continue;
        $answer=$scoped['site']['campsite_record'][(int)$site['id']]['discounts_available']??[];
        $categories=($answer['state']??'')==='answered' && is_array($answer['value']??null)?$answer['value']:[];
        if (array_intersect(['none','unknown'],$categories)) $categories=[];
        $approved=$approved===null?$categories:array_values(array_intersect($approved,$categories));
    }
    $plan['discounts']=llama_import_pricing_discounts($workspace,$place,$doc,$approved??[]);
    foreach ($plan['rates'] as &$rate) if ($rate['unit']==='vehicle_night' && ($legacy['extra_vehicle_fee']!==null || array_filter($doc['fee_policies']??[],static fn($p)=>$p['kind']==='extra_vehicle'))) $rate['status']='existing extra vehicle fee or policy requires manual review';
    unset($rate);
    return $plan+['place'=>$place,'inventory'=>$inventory,'seasons'=>$seasons,'document'=>$doc,
        'version'=>hash('sha256',serialize([$place,$inventory,$seasons,$doc,$legacy,$plan]))];
}

function llama_import_rate_publish(PDO $db,array $workspace,int $actor,int $placeId,string $id,string $url,string $version,bool $confirmed): void
{
    if (!$confirmed || $actor<1 || $db->inTransaction() || !preg_match('/^[a-f0-9]{64}$/D',$version)) throw new InvalidArgumentException('Confirm the current pricing preview.');
    if (strlen($url)>1000) throw new InvalidArgumentException('Source URL exceeds the supported length.');
    llama_import_source_url($url);
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');$q->execute([$placeId]);
        if (!$q->fetchColumn()) throw new InvalidArgumentException('Place not found.');
        $q=$db->prepare('SELECT id FROM place_campsites WHERE place_id=? ORDER BY id FOR UPDATE');$q->execute([$placeId]);$q->fetchAll(PDO::FETCH_COLUMN);
        $plan=llama_import_rate_preview($db,$workspace,$placeId);
        if (!hash_equals($plan['version'],$version)) throw new InvalidArgumentException('Sources, pricing or inventory changed. Review again.');
        $rate=$plan['rates'][$id]??null;
        $discount=$plan['discounts'][$id]??null;
        if ($discount) {
            if ($discount['status']!=='ready') throw new InvalidArgumentException('Select a ready discount.');
            if (strlen(json_encode($discount,JSON_THROW_ON_ERROR))>45000) throw new InvalidArgumentException('Discount evidence exceeds audit limit.');
            $policy=$discount['policy'];$policy['source_url']=$url;
            admin_cpr_insert_reviewed_fee_policy($db,$placeId,$policy);
            admin_users_audit($db,$actor,null,'universal_import.discount_applied','Applied reviewed conditional discount terms.',
                ['place_id'=>$placeId,'source_url'=>$url,'discount'=>$discount]);
            $db->commit();return;
        }
        if (!$rate || $rate['status']!=='ready') throw new InvalidArgumentException('Select a ready rate.');
        if (strlen(json_encode($rate,JSON_THROW_ON_ERROR))>45000) throw new InvalidArgumentException('Evidence exceeds audit limit; review a smaller source.');
        $doc=llama_import_rate_document($plan['document'],$rate,$url);
        admin_cpr_insert_research_document($db,$placeId,$doc);
        admin_users_audit($db,$actor,null,'universal_import.rate_applied','Applied a reviewed accommodation rate.',
            ['place_id'=>$placeId,'source_url'=>$url,'rate'=>$rate]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
