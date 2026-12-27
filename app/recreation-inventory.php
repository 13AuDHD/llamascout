<?php
declare(strict_types=1);

// Recreation.gov calendar keys are local camping dates serialized at UTC midnight.
function llama_rec_day(string $stamp): ?string
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T00:00:00(?:\.0+)?Z$/D', $stamp, $m)
        || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    return substr($stamp, 0, 10);
}

/** The provider publishes cumulative increments at occupancy thresholds. */
function llama_rec_group_fee_increments(mixed $raw): array
{
    if (!is_array($raw) || !$raw || count($raw)>20) return [];
    $fees=[];
    foreach ($raw as $threshold=>$amount) {
        if (!preg_match('/^[1-9][0-9]{0,4}$/D',(string)$threshold)
            || (!is_int($amount) && !is_float($amount)) || !is_finite($amount) || $amount<0 || $amount>999999.99) return [];
        $fees[(int)$threshold]=(int)round($amount*100);
    }
    ksort($fees,SORT_NUMERIC);
    return array_key_first($fees)===1 ? $fees : [];
}

/** Only an actual overnight fee counts: never a reservation, deposit or parking charge. */
function llama_rec_camping_rate_status(array $rate): ?string
{
    $base=$rate['per_night']??null;
    if ((!is_int($base) && !is_float($base)) || !is_finite($base) || $base<0) return null;
    $group=llama_rec_group_fee_increments($rate['group_fees']??null);
    $person=$rate['per_person']??0;
    if ((!is_int($person) && !is_float($person)) || !is_finite($person) || $person<0) return null;
    if ($base>0 || $person>0 || array_sum($group)>0) return 'paid';
    // A zero placeholder alongside an unsupported conditional fee is not free.
    if (!empty($rate['group_fees']) || !empty($rate['increment_fees'])) return null;
    foreach (['weekend','holiday'] as $field) {
        $amount=$rate[$field]??0;
        if ((!is_int($amount) && !is_float($amount)) || !is_finite($amount) || $amount<0) return null;
        if ($amount>0) return 'mixed';
    }
    return 'free';
}

/** Preserve the group schedule only for reservable seasons and known capacity.
 * Walk-in rates can use a different charging basis (e.g. per vehicle).
 * Do not apply those reservation templates to first-come stays.
 */
function llama_rec_group_tiers(array $rate,array $site,string $seasonType): array
{
    if ($site['type_of_use']!=='Overnight' || !str_starts_with(strtoupper($site['campsite_type']),'GROUP ')
        || !in_array(strtolower(trim($seasonType)),['peak','peak season','off peak','off-peak','off peak season'],true)
        || ($rate['per_night']??null)!=0 || !empty($rate['per_person']) || !empty($rate['increment_fees'])
        || !empty($rate['weekend']) || !empty($rate['holiday'])) return [];
    $fees=llama_rec_group_fee_increments($rate['group_fees']??null);
    if (!$fees || $fees[1]<=0) return [];
    $max=[]; $min=[];
    foreach (($site['attributes']??[]) as $attribute) {
        $code=$attribute['attribute_code']??'';
        $value=filter_var($attribute['attribute_value']??null,FILTER_VALIDATE_INT);
        if (!$value || $value<1 || $value>100000) continue;
        if ($code==='max_num_people') $max[$value]=$value;
        if ($code==='min_num_people') $min[$value]=$value;
    }
    if (count($max)!==1 || ($min && $min!==[1=>1])) return [];
    $capacity=reset($max);
    $thresholds=array_keys($fees); $tiers=[]; $total=0;
    foreach ($thresholds as $i=>$start) {
        if ($start>$capacity) break;
        $total+=$fees[$start];
        if ($total>99999999) return [];
        $tiers[]=['min_people'=>$start,'max_people'=>min($capacity,($thresholds[$i+1]??($capacity+1))-1),'cents'=>$total];
    }
    return $tiers;
}

function llama_rec_rates(string $facility, array $sites, array $seasons): array
{
    if (!$sites) throw new UnexpectedValueException('Missing sites');
    $out = [];
    foreach ($sites as $site) {
        $id = (string)($site['campsite_id'] ?? '');
        if (empty($site['campsite_type']) || (string)($site['facility_id'] ?? '') !== $facility || !preg_match('/^[1-9][0-9]*$/D', $id)
            || ($site['is_deactivated'] ?? true) || !empty($site['hide_external'])
            || !in_array($site['type_of_use'] ?? '', ['Overnight','Day'], true)
            || strtoupper($site['campsite_type'] ?? 'MANAGEMENT') === 'MANAGEMENT') continue;
        if (isset($out[$id])) throw new UnexpectedValueException('Duplicate campsite');
        $out[$id] = ['unavailable'=>($site['campsite_status'] ?? '') === 'Not Available', 'unit'=>$site['type_of_use'] === 'Day' ? 'day' : 'night', 'rates'=>[], 'group_rates'=>[], 'fee_evidence'=>[]];
        foreach ($seasons as $season) {
            if ((string)($season['facility_id'] ?? '') !== $facility) continue;
            $key = $site['fee_templates'][$season['season_type'] ?? ''] ?? null;
            $start = llama_rec_day($season['season_start'] ?? '');
            $end = llama_rec_day($season['season_end'] ?? '');
            if (!$key || !$start || !$end || $end < $start) continue;
            $rate = $season['rate_map'][$key] ?? [];
            $price = $rate['per_night'] ?? null;
            // Match the exact Site template, not the category's lowest price.
            if (!is_numeric($season['price_map'][$key] ?? null) || $price != $season['price_map'][$key]) continue;
            $future=$rate['future_fees']??null;
            if (!empty($future)) {
                $effective=llama_rec_day($future['effective_date']??'');
                if (!$effective || ($effective>$start && $effective<=$end)) continue;
                // A fee effective before this season governs its entire window.
                // Never apply a new fee early or flatten a mid-season change.
                if ($effective<=$start) {
                    if (!empty($future['future_fees'])) continue;
                    $rate=$future;
                }
            }
            $price=$rate['per_night']??null;
            if (($rate['template_id'] ?? null) !== $key || ($rate['site_type'] ?? '') !== $site['campsite_type']
                || (!is_int($price) && !is_float($price)) || $price < 0 || !is_finite($price)) continue;
            if ($out[$id]['unit']==='night' && ($status=llama_rec_camping_rate_status($rate))!==null) {
                $out[$id]['fee_evidence'][]=[$start,$end,$status];
            }
            if ($tiers=llama_rec_group_tiers($rate,$site,(string)($season['season_type']??''))) {
                $out[$id]['group_rates'][]=['start'=>$start,'end'=>$end,'tiers'=>$tiers];
                continue;
            }
            if (!empty($rate['per_person']) || !empty($rate['group_fees']) || !empty($rate['increment_fees'])) continue;
            $quote=[$start,$end,(int)round($price*100)];
            foreach (['weekend','holiday'] as $field) {
                $extra=$rate[$field]??0;
                if ((!is_int($extra)&&!is_float($extra)) || !is_finite($extra) || $extra<0) continue 2;
                // Provider fees are additions; canonical pricing expects totals.
                $quote[]=$extra>0?(int)round(($price+$extra)*100):null;
            }
            $out[$id]['rates'][]=$quote[3]===null && $quote[4]===null ? array_slice($quote,0,3) : $quote;
        }
    }
    if (!$out) throw new UnexpectedValueException('No usable campsite records');
    return $out;
}

function llama_rec_month(string $month, array $sites): array
{
    if (!$sites) throw new UnexpectedValueException('Missing availability roster');
    $out = [];
    foreach ($sites as $id=>$site) {
        if ((string)($site['campsite_id'] ?? '') !== (string)$id || !empty($site['hide_external'])) continue;
        if (!is_array($site['availabilities'] ?? null)) throw new UnexpectedValueException('Invalid calendar');
        foreach ($site['availabilities'] as $stamp=>$status) {
            $day = llama_rec_day($stamp);
            if (!$day || substr($day,0,7) !== $month) continue;
            $label = match ($status) {
                'Available' => ($site['quantities'][$stamp] ?? 0) > 0 ? 'Available' : null,
                'Reserved' => 'Reserved',
                'Not Reservable' => 'Not reservable',
                'Not Released', 'Not Yet Released' => 'Unreleased',
                'Closed' => 'Closed',
                'Not Available' => 'Unavailable',
                'First Come First Served', 'First-come, First-served' => 'FCFS',
                default => null,
            };
            if ($label !== null) $out[$id][$day] = $label;
        }
    }
    return $out;
}

// Project only local IDs from the visibility-filtered catalog. Never export the cached roster.
function llama_rec_catalog(PDO $db, int $placeId, array $ids, int $now, string $requested='', ?bool &$linked=null): array
{
    $linked = false;
    if (!$ids) return [];
    $q = $db->prepare("SELECT DISTINCT c.id,c.source_external_id AS site_id,f.source_external_id AS facility
        FROM place_campsites c JOIN place_external_sources f ON f.place_id=c.place_id
        WHERE c.place_id=? AND c.is_active=1 AND c.source_provider='ridb'
          AND f.source_provider='ridb' AND f.source_type='facility'");
    $q->execute([$placeId]);
    $allowed = array_fill_keys($ids, true);
    $links = [];
    foreach ($q as $row) {
        if (isset($allowed[$row['id']])) $links[$row['facility']][$row['site_id']] = (int)$row['id'];
    }
    if (!$links) return [];
    $linked = true;
    try {
        $read = $db->prepare("SELECT part,updated,payload,requested FROM recreation_inventory
        WHERE facility=? AND part <> 'setup' AND (updated>? OR part='rates' OR requested>?) ORDER BY part DESC");
    } catch (PDOException $e) {
        // Native prepares before the first dashboard run on a new deployment.
        if ($e->getCode() === '42S02') return [];
        throw $e;
    }
    $queue = $db->prepare("INSERT INTO recreation_inventory(facility,part,requested)
        VALUES(?,?,?) ON DUPLICATE KEY UPDATE requested=IF(requested<VALUES(requested)-300,VALUES(requested),requested)");
    $out = [];
    foreach ($links as $facility=>$local) {
        try {
            $read->execute([$facility,$now-172800,$now-300]);
        } catch (PDOException $e) {
            if ($e->getCode() === '42S02') return [];
            throw $e;
        }
        $data = [];
        $requests = [];
        foreach ($read as $row) {
            $requests[$row['part']] = (int)$row['requested'];
            $age = $now - (int)$row['updated'];
            if (!$row['updated'] || $age > 172800 || $age < 0 || ($row['part'] !== 'rates' && $age > 1800)) continue;
            $part = json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
            if ($row['part'] === 'rates') {
                $today = (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($part['zone']))->format('Y-m-d');
                foreach ($local as $key=>$id) {
                    if (!isset($part['sites'][$key])) continue;
                    $info = $part['sites'][$key];
                    $data[$id] = ['source'=>(string)$key,'today'=>$today,'unit'=>$info['unit'],'rates_at'=>(int)$row['updated'],
                        'rates'=>array_values(array_filter($info['rates'],static fn($r)=>$r[1] >= $today)),
                        'unavailable'=>!empty($info['unavailable']), 'calendar'=>[], 'checked'=>[]];
                }
            } else {
                foreach ($local as $key=>$id) {
                    if (isset($data[$id],$part[$key])) {
                        $data[$id]['calendar'] += $part[$key];
                        $data[$id]['checked'][$row['part']] = (int)$row['updated'];
                    }
                }
            }
        }
        if (!$data && ($requests['rates'] ?? 0) < $now-300) {
            $queue->execute([$facility,'rates',$now]);
        }
        if ($data) {
            $month = substr($today,0,7);
            if (llama_rec_day($requested.'-01T00:00:00Z') && $requested >= $month
                && $requested <= (new DateTimeImmutable($month.'-01'))->modify('+12 months')->format('Y-m')) {
                $month = $requested;
            }
            if (($requests[$month] ?? 0) < $now-300) $queue->execute([$facility,$month,$now]);
        }
        $out += $data;
    }
    return $out;
}
