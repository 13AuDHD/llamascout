<?php
declare(strict_types=1);

require_once __DIR__.'/place-report/season-definitions.php';
require_once __DIR__.'/place-pricing.php';

// Keep only explicit, dated Recreation.gov operating periods. A missing
// booking calendar is not evidence of closure or first-come availability.
function llama_rec_periods(string $facility, array $seasons): array
{
    $periods = [];
    foreach ($seasons as $row) {
        if ((string)($row['facility_id'] ?? '') !== $facility) continue;
        $start = llama_rec_day($row['season_start'] ?? '');
        $end = llama_rec_day($row['season_end'] ?? '');
        if (!$start || !$end || $end < $start) continue;
        $type = (string)($row['season_type'] ?? '');
        $name = match (llama_pricing_token($type)) {
            'peak', 'peak season' => 'Peak Season',
            'off peak', 'offpeak', 'non peak', 'nonpeak', 'off peak season', 'non peak season' => 'Off-Peak Season',
            'walk up', 'walk up season', 'walk in', 'walkin', 'fcfs', 'first come first served', 'fcfs season' => 'FCFS Season',
            'closed', 'closed season' => 'Closed',
            default => null,
        };
        $periods["$start/$end/$type"] = compact('start','end','name','type');
    }
    ksort($periods);
    return array_values($periods);
}

// Only a uniform full-year operating schedule can repeat. Do not turn
// a future opening, an exception, a closure or a gap into perpetual access.
function llama_rec_annual(array $periods, string $today): bool
{
    $year = (int)substr($today,0,4);
    $name = null;
    foreach ($periods as $p) {
        if ($p['end'] < $today) continue;
        if (!$p['name'] || $p['name']==='Closed' || ($name && $name!==$p['name'])
            || $p['start']!==$year.'-01-01' || $p['end']!==$year.'-12-31') return false;
        $name=$p['name'];
        ++$year;
    }
    return $name!==null;
}

// A previous import may have created separate full years with linked
// prices. Retire only matching generated seasons. Keep the old IDs for
// history and preserve every amount on its original absolute dates.
function llama_rec_prepare_annual(PDO $db,int $place,int $actor,string $url,array $p,array &$existing,array &$doc): bool
{
    $legacy=[];
    foreach ($existing as $old) {
        if (!$old['is_active']) continue;
        if ($old['name']!==$p['name'] || $old['start_mmdd']!=='01-01' || $old['end_mmdd']!=='12-31') return false;
        if ($old['is_recurring']) return true;
        if ($old['source_url']!==$url || $old['notes']!=='Recreation.gov: '.$p['type']
            || $old['is_default'] || $old['sort_order'] || !empty($doc['invalid'])
            || substr($old['starts_on'],0,4)!==substr($old['ends_on'],0,4)) return false;
        $legacy[$old['id']]=$old;
    }
    if (!$legacy) return true;
    foreach (['place_season_site_status','place_season_answers'] as $table) {
        $check=$db->prepare("SELECT 1 FROM $table WHERE place_id=? AND season_id IN (".implode(',',array_map('intval',array_keys($legacy))).") LIMIT 1");
        $check->execute([$place]);
        if ($check->fetchColumn()) return false;
    }
    $copy=$doc;
    foreach ($copy['rows'] as &$row) {
        foreach ($row['seasons'] as &$rate) {
            $old=$legacy[$rate['season_id']??0]??null;
            if (!$old) continue;
            if (!str_starts_with($row['id'],'rec-') || $row['source_url']!==$url
                || $row['price']!==null || $row['weekend_price']!==null || $row['holiday_price']!==null
                || $row['holiday_prices'] || $row['needs_review']) return false;
            unset($rate['season_id']);
            $rate+=['name'=>$old['name'],'start'=>$old['starts_on'],'end'=>$old['ends_on'],'recurring'=>false];
        }
        unset($rate);
    }
    unset($row);
    // Other rules may have their own season references. Leave those alone.
    if (preg_match('/"season_id":(?:'.implode('|',array_keys($legacy)).')(?![0-9])/',json_encode($copy,JSON_THROW_ON_ERROR))) return false;
    if ($copy!==$doc) {
        try { $copy=llama_pricing_validate($copy); }
        catch (InvalidArgumentException) { return false; }
        $json=json_encode($copy,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (strlen($json)>60000) return false;
        $db->prepare('UPDATE place_rules SET rate_cards_json=? WHERE place_id=?')->execute([$json,$place]);
        $doc=llama_pricing_document($db,['id'=>$place]);
        if ($doc!==$copy) throw new RuntimeException('Could not preserve original rate dates');
    }
    foreach ($legacy as $old) llama_season_save($db,$place,$actor,['is_active'=>0]+$old);
    $existing=llama_seasons_for_place($db,$place,true);
    return true;
}

// Existing broad rates can apply to a Site even without an explicit ID.
// Never silently supersede one, or layer another price onto the same dates.
function llama_rec_protected(array $doc, int $id, int $season, string $unit, array $period): bool
{
    foreach ($doc['rows'] as $row) {
        if ($row['unit'] !== $unit) continue;
        $ids = $row['match']['site_ids'] ?? [];
        if ($ids && !in_array($id,$ids,true)) continue;
        if ($row['price'] !== null || $row['weekend_price'] !== null || $row['holiday_price'] !== null
            || !empty($row['holiday_prices']) || !empty($row['occupancy_tiers']) || $row['needs_review']) return true;
        foreach ($row['seasons'] as $p) {
            if (isset($p['season_id'])) {
                if ($p['season_id'] === $season) return true;
            } elseif (!empty($p['recurring']) || ($p['start'] <= $period['end'] && $p['end'] >= $period['start'])) return true;
        }
    }
    return false;
}

/** Read only positive overnight fees matched to current, recognized operating dates. */
function llama_rec_import_fee_status(array $local,array $periods): ?string
{
    $valid=[];
    foreach ($periods as $p) if ($p['name'] && $p['name']!=='Closed') $valid[$p['start'].'/'.$p['end']]=true;
    $paid=$free=false;
    foreach ($local as $info) {
        if (($info['unit']??'')!=='night' || !empty($info['unavailable'])) continue;
        foreach ($info['fee_evidence']??[] as [$start,$end,$status]) {
            if (!isset($valid[$start.'/'.$end])) continue;
            $paid=$paid || in_array($status,['paid','mixed'],true);
            $free=$free || in_array($status,['free','mixed'],true);
        }
    }
    // Never turn missing data (or merely a zero template) into free camping.
    return $paid ? ($free?'mixed':'paid') : null;
}

/** Assemble a single occupancy row across dates, including explicit flat dates
 * where the same Site genuinely has a flat fee. Do not create competing rows. */
function llama_rec_tier_schedule(array $groupRates,array $flatRates): array
{
    if (!$groupRates) return [];
    $starts=[1=>true]; $capacity=null;
    foreach ($groupRates as $entry) {
        $tiers=$entry['tiers'];
        $last=$tiers[count($tiers)-1]['max_people'];
        if ($capacity!==null && $last!==$capacity) return [];
        $capacity=$last;
        foreach ($tiers as $tier) $starts[$tier['min_people']]=true;
    }
    $thresholds=array_keys($starts); sort($thresholds,SORT_NUMERIC);
    if (count($thresholds)>20 || count($groupRates)+count($flatRates)>30) return [];
    $out=[];
    foreach ($thresholds as $i=>$min) {
        $schedule=$flatRates;
        foreach ($groupRates as $entry) {
            foreach ($entry['tiers'] as $tier) {
                if ($min<$tier['min_people'] || $min>$tier['max_people']) continue;
                $schedule[]=$entry['period']+['price'=>$tier['cents']/100];
                break;
            }
        }
        $out[]=['min_people'=>$min,'max_people'=>($thresholds[$i+1]??($capacity+1))-1,'seasons'=>$schedule];
    }
    return $out;
}

/** Populate the existing classification only if an owner has not chosen one.
 * Retain explicit/manual overrides and existing pricing details. */
function llama_rec_fill_fee_profile(PDO $db,int $place,?string $fee,string $url,string $today): bool
{
    if ($fee===null) return false;
    $doc=llama_pricing_document($db,['id'=>$place]);
    if (!empty($doc['invalid']) || ($doc['profile']['fee_status']??null)!==null) return false;
    $q=$db->prepare('SELECT fee FROM place_rules WHERE place_id=? FOR UPDATE');
    $q->execute([$place]);
    $legacy=$q->fetch(PDO::FETCH_ASSOC);
    if ($legacy && $legacy['fee']!==null) return false;
    $doc['profile']['fee_status']=$fee;
    if ($doc['profile']['source_url']==='') $doc['profile']['source_url']=$url;
    if ($doc['profile']['verified_on']==='') $doc['profile']['verified_on']=$today;
    try { $doc=llama_pricing_validate($doc); }
    catch (InvalidArgumentException) { return false; }
    $json=json_encode($doc,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $q=$db->prepare('SELECT place_id FROM place_rules WHERE place_id=? FOR UPDATE');
    $q->execute([$place]);
    if ($q->fetchColumn()) $db->prepare('UPDATE place_rules SET rate_cards_json=? WHERE place_id=?')->execute([$json,$place]);
    else $db->prepare('INSERT INTO place_rules(place_id,rate_cards_json) VALUES(?,?)')->execute([$place,$json]);
    if (llama_pricing_document($db,['id'=>$place])!==$doc) throw new RuntimeException('Camping fee classification readback failed');
    return true;
}

function llama_rec_apply(PDO $db, int $place, int $actor, string $facility, array $data, string $today): array
{
    require_once __DIR__.'/admin-campsite-pricing.php';
    if ($actor < 1 || $db->inTransaction()) throw new LogicException('Invalid Recreation.gov import context');
    $db->beginTransaction();
    try {
        $lock = $db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');
        $lock->execute([$place]);
        if (!$lock->fetchColumn()) throw new RuntimeException('Missing Place');
        $sources = $db->prepare("SELECT source_external_id FROM place_external_sources
            WHERE place_id=? AND source_provider='ridb' AND source_type='facility' FOR UPDATE");
        $sources->execute([$place]);
        $facilities = array_unique(array_map('strval',$sources->fetchAll(PDO::FETCH_COLUMN)));
        if (!in_array($facility,$facilities,true)) throw new RuntimeException('Facility link changed');
        $sites = $db->prepare("SELECT id,source_external_id FROM place_campsites
            WHERE place_id=? AND is_active=1 AND source_provider='ridb' ORDER BY id FOR UPDATE");
        $sites->execute([$place]);
        $local = [];
        foreach ($sites as $site) {
            $key = $site['source_external_id'];
            if (isset($data['sites'][$key])) $local[(int)$site['id']] = $data['sites'][$key];
        }
        $doc = llama_pricing_document($db,['id'=>$place]);
        $existing = llama_seasons_for_place($db,$place,true);
        $url = 'https://www.recreation.gov/camping/campgrounds/'.$facility;
        $groups = [];
        $groupSchedules = [];
        $added = $prices = $held = 0;
        $current=array_values(array_filter($data['periods'],static fn($p)=>$p['end'] >= $today));
        $annual=$local && count($facilities)===1 && llama_rec_annual($current,$today)
            && llama_rec_prepare_annual($db,$place,$actor,$url,$current[0],$existing,$doc);
        foreach ($current as $i=>$p) {
            if (!$local || !$p['name']) { ++$held; continue; }
            try {
                $candidate = llama_season_definition(['name'=>$p['name'],'is_recurring'=>(int)$annual,
                    'start_mmdd'=>'01-01','end_mmdd'=>'12-31',
                    'starts_on'=>$p['start'],'ends_on'=>$p['end'],'is_active'=>1,'source_url'=>$url,
                    'notes'=>'Recreation.gov: '.$p['type']]);
            } catch (InvalidArgumentException) { ++$held; continue; }
            foreach ($current as $j=>$other) {
                if ($j!==$i && $other['start'] <= $p['end'] && $other['end'] >= $p['start']) {
                    ++$held;
                    continue 2;
                }
            }
            $season = 0;
            foreach ($existing as $old) {
                if (!$old['is_active'] || !llama_seasons_overlap($old,$candidate)) continue;
                if ($old['name']===$p['name'] && ($annual ? $old['is_recurring']
                    : (!$old['is_recurring'] && $old['starts_on']===$p['start'] && $old['ends_on']===$p['end']))) {
                    $season = (int)$old['id'];
                } else { ++$held; continue 2; }
            }
            if (!$season) {
                // One provider's operating dates cannot close a combined Place.
                if (count($facilities)>1 || $added>=60) { ++$held; continue; }
                $season = llama_season_save($db,$place,$actor,$candidate);
                $existing[]=array_replace($candidate,['id'=>$season]);
                ++$added;
            }
            if ($p['name']==='Closed' || !empty($doc['invalid'])) continue;
            foreach ($local as $id=>$info) {
                $period=$annual ? ['name'=>$p['name'],'start'=>$p['start'],'end'=>$p['end'],'recurring'=>false]
                    : ['season_id'=>$season];
                $unit=$info['unit'];
                $groupQuotes=[];
                foreach ($info['group_rates']??[] as $quote) {
                    if ($quote['start']===$p['start'] && $quote['end']===$p['end']) $groupQuotes[json_encode($quote['tiers'],JSON_THROW_ON_ERROR)]=$quote['tiers'];
                }
                if ($groupQuotes) {
                    if (count($groupQuotes)!==1 || ($doc['profile']['fee_status']??null)==='free') { ++$held; continue; }
                    // Occupancy rows must be exclusive for this Site/unit. Keep
                    // existing owner rates even if they use a different season.
                    foreach ($doc['rows'] as $row) {
                        $ids=$row['match']['site_ids']??[];
                        if ($row['unit']===$unit && (!$ids || in_array($id,$ids,true))) { ++$held; continue 2; }
                    }
                    $groupSchedules[$unit][$id][]=['period'=>$period,'tiers'=>reset($groupQuotes)];
                    continue;
                }
                $amounts = [];
                foreach ($info['rates'] as $quote) {
                    [$from,$to,$cents]=$quote;
                    if ($from!==$p['start'] || $to!==$p['end']) continue;
                    $amount=['price'=>$cents/100];
                    foreach ([3=>'weekend_price',4=>'holiday_price'] as $index=>$field) {
                        if (isset($quote[$index])) $amount[$field]=$quote[$index]/100;
                    }
                    $amounts[json_encode($amount,JSON_THROW_ON_ERROR)]=$amount;
                }
                if (count($amounts)!==1) continue;
                $unit = $info['unit'];
                $amount=reset($amounts);
                $price=$amount['price'];
                $status = $doc['profile']['fee_status'] ?? null;
                if ($unit==='night' && (($status==='free' && $price>0) || ($status==='paid' && $price==0))) continue;
                if (llama_rec_protected($doc,$id,$season,$unit,$p)) continue;
                // The operating calendar repeats. A future price still requires a dated quote.
                $groups[$unit][$id][] = $period+$amount;
            }
        }
        // Group identical complete schedules, never infer a price from a Site type.
        $rows = [];
        foreach ($groups as $unit=>$bySite) {
            foreach ($bySite as $id=>$schedule) {
                $key = $unit.json_encode($schedule,JSON_THROW_ON_ERROR);
                $rows[$key]['ids'][] = $id;
                $rows[$key]['unit'] = $unit;
                $rows[$key]['seasons'] = $schedule;
            }
        }
        $occupancyRows=[];
        foreach ($groupSchedules as $unit=>$bySite) {
            foreach ($bySite as $id=>$schedule) {
                $tiers=llama_rec_tier_schedule($schedule,$groups[$unit][$id]??[]);
                if (!$tiers) { ++$held; continue; }
                $key=$unit.json_encode($tiers,JSON_THROW_ON_ERROR);
                $occupancyRows[$key]['ids'][]=$id;
                $occupancyRows[$key]['unit']=$unit;
                $occupancyRows[$key]['tiers']=$tiers;
                // Remove this Site from the flat grouping above: the unified
                // occupancy schedule includes any flat seasonal amounts.
                foreach ($rows as &$row) $row['ids']=array_values(array_diff($row['ids'],[$id]));
                unset($row);
            }
        }
        $count = 0;
        foreach ($rows as $group) {
            $ids = $group['ids'];
            if (!$ids) continue;
            if (count($doc['rows'])>=500 || $count>=60 || count($ids)>1000 || count($group['seasons'])>30) { ++$held; continue; }
            $doc['rows'][] = ['id'=>'rec-'.bin2hex(random_bytes(12)), 'name'=>'Recreation.gov '.$group['unit'].' rate',
                'match'=>['site_ids'=>$ids,'site_selection'=>true], 'unit'=>$group['unit'],
                'seasons'=>$group['seasons'],'source_url'=>$url,'verified_on'=>$today];
            ++$count;
            $prices += count($ids)*count($group['seasons']);
        }
        foreach ($occupancyRows as $group) {
            $ids=$group['ids'];
            if (count($doc['rows'])>=500 || $count>=60 || count($ids)>250) { ++$held; continue; }
            $doc['rows'][]=['id'=>'rec-'.bin2hex(random_bytes(12)),'name'=>'Recreation.gov group-size rate',
                'match'=>['site_ids'=>$ids,'site_selection'=>true],'unit'=>$group['unit'],
                'occupancy_tiers'=>$group['tiers'],'source_url'=>$url,'verified_on'=>$today];
            ++$count;
            foreach ($group['tiers'] as $tier) $prices+=count($ids)*count($tier['seasons']);
        }
        if ($count) {
            try { admin_cpr_insert_research_document($db,$place,$doc,$count); }
            catch (InvalidArgumentException $e) {
                // Validation happens before the write. Preserve valid operating dates even if
                // the combined rate card exceeds storage/validation limits.
                $held+=$count;
                $prices=0;
                if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'recreation.pricing');
            }
        }
        // A confirmed charge is useful even when the precise schedule could
        // not safely be represented. A combined Place needs all its sources.
        $fee=count($facilities)===1 ? llama_rec_import_fee_status($local,$current) : null;
        $classified=llama_rec_fill_fee_profile($db,$place,$fee,$url,$today);
        $db->commit();
        return ['annual'=>$annual,'matched'=>count($local),'seasons'=>$added,'prices'=>$prices,'held'=>$held,
            'fee_status'=>$classified?$fee:null,'invalid'=>!empty($doc['invalid'])];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
