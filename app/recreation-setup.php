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
            'walk in', 'walkin', 'fcfs', 'first come first served', 'fcfs season' => 'FCFS Season',
            'closed', 'closed season' => 'Closed',
            default => null,
        };
        $periods["$start/$end/$type"] = compact('start','end','name','type');
    }
    ksort($periods);
    return array_values($periods);
}

// Existing broad rates can apply to a Site even without an explicit ID.
// Never silently supersede one, or layer another price onto the same dates.
function llama_rec_protected(array $doc, int $id, int $season, string $unit): bool
{
    foreach ($doc['rows'] as $row) {
        if ($row['unit'] !== $unit) continue;
        $ids = $row['match']['site_ids'] ?? [];
        if ($ids && !in_array($id,$ids,true)) continue;
        if ($row['price'] !== null || $row['weekend_price'] !== null || $row['holiday_price'] !== null
            || !empty($row['holiday_prices']) || !empty($row['occupancy_tiers']) || $row['needs_review']) return true;
        foreach ($row['seasons'] as $p) {
            if (!isset($p['season_id']) || $p['season_id'] === $season) return true;
        }
    }
    return false;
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
        $added = $prices = $held = 0;
        foreach ($data['periods'] as $i=>$p) {
            if ($p['end'] < $today) continue;
            if (!$local || !$p['name']) { ++$held; continue; }
            try {
                $candidate = llama_season_definition(['name'=>$p['name'],'is_recurring'=>0,
                    'starts_on'=>$p['start'],'ends_on'=>$p['end'],'is_active'=>1,'source_url'=>$url,
                    'notes'=>'Recreation.gov: '.$p['type']]);
            } catch (InvalidArgumentException) { ++$held; continue; }
            foreach ($data['periods'] as $j=>$other) {
                if ($j!==$i && $other['start'] <= $p['end'] && $other['end'] >= $p['start']) {
                    ++$held;
                    continue 2;
                }
            }
            $season = 0;
            foreach ($existing as $old) {
                if (!llama_seasons_overlap($old,$candidate)) continue;
                if ($old['is_active'] && !$old['is_recurring'] && $old['starts_on']===$p['start']
                    && $old['ends_on']===$p['end'] && $old['name']===$p['name']) {
                    $season = (int)$old['id'];
                } else { ++$held; continue 2; }
            }
            if (!$season) {
                // One provider's operating dates cannot close a combined Place.
                if (count($facilities)>1 || $added>=60) { ++$held; continue; }
                $season = llama_season_save($db,$place,$actor,$candidate);
                ++$added;
            }
            if ($p['name']==='Closed' || !empty($doc['invalid'])) continue;
            foreach ($local as $id=>$info) {
                $amounts = [];
                foreach ($info['rates'] as [$from,$to,$cents]) {
                    if ($from===$p['start'] && $to===$p['end']) $amounts[$cents]=true;
                }
                if (count($amounts)!==1) continue;
                $unit = $info['unit'];
                $price = array_key_first($amounts)/100;
                $status = $doc['profile']['fee_status'] ?? null;
                if ($unit==='night' && (($status==='free' && $price>0) || ($status==='paid' && $price==0))) continue;
                if (llama_rec_protected($doc,$id,$season,$unit)) continue;
                $groups[$unit][$id][] = ['season_id'=>$season,'price'=>$price];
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
        $count = 0;
        foreach ($rows as $group) {
            $ids = $group['ids'];
            if ($count>=60 || count($ids)>1000 || count($group['seasons'])>30) { ++$held; continue; }
            $doc['rows'][] = ['id'=>'rec-'.bin2hex(random_bytes(12)), 'name'=>'Recreation.gov '.$group['unit'].' rate',
                'match'=>['site_ids'=>$ids,'site_selection'=>true], 'unit'=>$group['unit'],
                'seasons'=>$group['seasons'],'source_url'=>$url,'verified_on'=>$today];
            ++$count;
            $prices += count($ids)*count($group['seasons']);
        }
        if ($count) admin_cpr_insert_research_document($db,$place,$doc,$count);
        $db->commit();
        return ['matched'=>count($local),'seasons'=>$added,'prices'=>$prices,'held'=>$held,'invalid'=>!empty($doc['invalid'])];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
