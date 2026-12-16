<?php

declare(strict_types=1);

require_once __DIR__ . '/operating-closures.php';
require_once __DIR__ . '/operating-calendar.php';

/** Normal schedule status, never live vacancy or a verified closure record. */
function llama_closure_map_schedule_status(array $seasons, array $facts, string $today): string
{
    if (!llama_operating_calendar_has_dated_seasons($seasons)) return 'unknown';
    $season = llama_season_for_date($seasons, $today);
    return llama_season_place_closed($season, true, ($facts[(int)($season['id'] ?? 0)]['closed'] ?? false) === true)
        ? 'seasonal' : 'open';
}

/** Find the next published open date, not a promise of actual reopening.
 * During a managed closure an open interval can only begin at a season start.
 * Check dated starts and recurring starts (including the next leap year).
 */
function llama_closure_map_next_scheduled_open(array $seasons, array $facts, string $today): ?string
{
    if (llama_closure_map_schedule_status($seasons,$facts,$today)!=='seasonal') return null;
    $year=(int)substr($today,0,4);
    $candidates=[];
    foreach ($seasons as $season) {
        if ((int)($season['is_active']??1)!==1) continue;
        if (!llama_season_calendar_repeats($season)) {
            $date=llama_season_absolute_date($season['starts_on']??null);
            if ($date!==null && $date>$today) $candidates[$date]=true;
            continue;
        }
        $start=(string)($season['start_mmdd']??'');
        if (!preg_match('/^(\d{2})-(\d{2})$/D',$start,$parts)) continue;
        for ($y=$year;$y<=$year+4;++$y) {
            if (!checkdate((int)$parts[1],(int)$parts[2],$y)) continue;
            $date=sprintf('%04d-%s',$y,$start);
            if ($date>$today) $candidates[$date]=true;
        }
    }
    ksort($candidates);
    foreach (array_keys($candidates) as $date) {
        if (llama_closure_map_schedule_status($seasons,$facts,$date)==='open') return $date;
    }
    return null;
}

/** Read only managed calendar data in one bounded query per source family. */
function llama_closure_map_schedules(PDO $db, array $batch): array
{
    $marks = implode(',', array_fill(0, count($batch), '?'));
    $columns = llama_season_year_columns_ready($db)
        ? ', s.is_recurring, s.starts_on, s.ends_on'
        : ', 1 AS is_recurring, NULL AS starts_on, NULL AS ends_on';
    $groups = [];
    try {
        $q = $db->prepare('SELECT s.id, s.place_id, s.name, s.start_mmdd, s.end_mmdd, s.is_active, p.state'
            . $columns . ' FROM place_seasons s JOIN places p ON p.id=s.place_id'
            . ' WHERE s.is_active=1 AND s.place_id IN (' . $marks . ') ORDER BY s.sort_order,s.id');
        $q->execute($batch);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id=(int)$row['place_id'];
            $groups[$id]['state']=$row['state'];
            $groups[$id]['seasons'][]=$row;
        }
    } catch (PDOException $e) {
        if (!in_array((string)($e->errorInfo[1]??''), ['1146','1054'], true)) throw $e;
        return [];
    }
    if (!$groups) return [];
    try {
        $q=$db->prepare("SELECT place_id,season_id,value_json FROM place_season_answers
            WHERE target_scope='place' AND target_source='place' AND target_id=place_id
            AND answer_state='answered' AND question_key='seasonal_place_closed'
            AND place_id IN (" . $marks . ")");
        $q->execute($batch);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id=(int)$row['place_id'];
            if (isset($groups[$id]) && json_decode((string)$row['value_json'],true)===true)
                $groups[$id]['facts'][(int)$row['season_id']]['closed']=true;
        }
    } catch (PDOException $e) {
        if (!in_array((string)($e->errorInfo[1]??''), ['1146','1054'], true)) throw $e;
    }
    return $groups;
}

/** Sort seasonal cards by published ISO date, unknown dates last.
 * Keep the prior alphabetical / ID order as a stable tie-breaker. */
function llama_closure_admin_calendar_sort(array $closed): array
{
    usort($closed, static function (array $a, array $b): int {
        return (($a['next_open'] === null) <=> ($b['next_open'] === null))
            ?: strcmp($a['next_open'] ?? '', $b['next_open'] ?? '')
            ?: strcasecmp($a['place_name'], $b['place_name'])
            ?: ($a['place_id'] <=> $b['place_id']);
    });
    return $closed;
}

/** Admin listing uses the same normal calendar projection as the map.
 * No synthetic verified closure records, no individual Site closure inference.
 */
function llama_closure_admin_calendar_list(PDO $db, array $places, array $verifiedPlaceIds): array
{
    $byId=array_column($places,null,'id');
    unset($byId[0]);
    $closed=[];
    foreach (array_chunk(array_keys($byId),400) as $batch) {
        foreach (llama_closure_map_schedules($db,$batch) as $id=>$group) {
            $today=llama_closure_local_today((string)$group['state']);
            $facts=$group['facts']??[];
            if (llama_closure_map_schedule_status($group['seasons'],$facts,$today)!=='seasonal') continue;
            $closed[]=[
                'place_id'=>$id,
                'place_name'=>(string)$byId[$id]['name'],
                'state'=>(string)$group['state'],
                'next_open'=>llama_closure_map_next_scheduled_open($group['seasons'],$facts,$today),
                'verified_override'=>isset($verifiedPlaceIds[$id]),
            ];
        }
    }
    return llama_closure_admin_calendar_sort($closed);
}

/**
 * Attach managed operating schedules and verified closures to already-authorized
 * map records. A closed Site never closes its Place; verified closures win.
 * Unknown and non-closed records remain visible by default.
 */
function llama_closure_enrich_map_places(PDO $db, array $places): array
{
    if ($places === []) {
        return $places;
    }

    $indices = [];
    foreach ($places as $index => $place) {
        if (!is_array($place)) {
            continue;
        }
        $id = (int) ($place['id'] ?? 0);
        if ($id > 0) {
            $indices[$id][] = $index;
        }
        $places[$index]['operating_status'] = 'unknown';
        $places[$index]['is_closed'] = false;
        $places[$index]['closure_reason'] = null;
        $places[$index]['expected_reopening'] = null;
    }

    if ($indices === []) {
        return $places;
    }

    $ids = array_keys($indices);
    // A bounded batch prevents placeholders and query sizes from growing
    // excessively for the full national map.
    foreach (array_chunk($ids, 400) as $batch) {
        foreach (llama_closure_map_schedules($db,$batch) as $id=>$group) {
            $status=llama_closure_map_schedule_status($group['seasons'],$group['facts']??[],
                llama_closure_local_today((string)$group['state']));
            foreach ($indices[$id]??[] as $index) {
                $places[$index]['operating_status']=$status;
                $places[$index]['is_closed']=$status==='seasonal';
                if ($status==='seasonal') $places[$index]['closure_reason']='Outside the published operating schedule';
            }
        }
        $placeholder = implode(',', array_fill(0, count($batch), '?'));
        $stmt = $db->prepare(
            'SELECT c.place_id, c.status, c.reason, c.closure_began, '
            . 'c.expected_reopening, p.state '
            . 'FROM place_operating_closures c '
            . 'INNER JOIN places p ON p.id = c.place_id '
            . "WHERE c.campsite_id IS NULL AND c.status IN ('temporary','seasonal','permanent') "
            . 'AND c.place_id IN (' . $placeholder . ')'
        );
        $stmt->execute($batch);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!llama_closure_is_active(
                $row,
                llama_closure_local_today((string) ($row['state'] ?? ''))
            )) {
                continue;
            }
            $id = (int) $row['place_id'];
            foreach ($indices[$id] ?? [] as $index) {
                $places[$index]['operating_status'] = (string) $row['status'];
                $places[$index]['is_closed'] = true;
                $places[$index]['closure_reason'] = (string) $row['reason'];
                $places[$index]['expected_reopening'] = $row['expected_reopening'];
            }
        }
    }

    return $places;
}
