<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/place-report.php';
require_once __DIR__ . '/current-answers.php';
require_once __DIR__ . '/season-answers.php';
require_once dirname(__DIR__) . '/operating-calendar.php';
require_once __DIR__ . '/site-booking.php';

/**
 * A selection changes the presentation of a canonical Scout Report.
 * It never changes verified closure/visibility decisions or stored answers.
 */
function llama_public_calendar_date(mixed $value): ?string
{
    if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$m)
        || (int)$m[1]<1900 || (int)$m[1]>2100 || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) return null;
    return $value;
}

/** Resolve a calendar click against the canonical schedule, not a client-claimed closure. */
function llama_public_season_from_schedule(array $seasons,mixed $requestedSeason=null,?string $today=null,mixed $requestedDate=null): array
{
    $selected=null;
    $requested=is_scalar($requestedSeason)?trim((string)$requestedSeason):'';
    $preview=llama_public_calendar_date($requestedDate);
    if ($requested==='0') {
        // A normal report stays normal. A dated calendar gap is a distinct
        // preview, and must not fall back to today's operating season.
        if ($preview!==null && llama_season_for_date($seasons,$preview)!==null) $preview=null;
        return ['seasons'=>$seasons,'selected'=>null,'preview_date'=>$preview];
    }
    if (preg_match('/^[1-9][0-9]*$/D',$requested)===1) {
        foreach ($seasons as $season) if ((int)$season['id']===(int)$requested) {
            $selected=$season;
            break;
        }
    }
    if ($preview!==null && (!$selected || !llama_season_applies_on($selected,$preview))) $preview=null;
    if ($selected===null && $seasons) $selected=llama_season_for_date($seasons,$today??date('Y-m-d'));
    return ['seasons'=>$seasons,'selected'=>$selected,'preview_date'=>$preview];
}

function llama_public_season_selection(
    PDO $db,
    int $placeId,
    mixed $requestedSeason=null,
    ?string $today=null,
    mixed $requestedDate=null
): array {
    return llama_public_season_from_schedule(llama_seasons_for_place($db,$placeId),$requestedSeason,$today,$requestedDate);
}

/** Source marker for a season-specific answer, not an invented Scout visit. */
function llama_public_season_source(array $seasonalAnswer): array
{
    $approved = (string) ($seasonalAnswer['approved_at'] ?? '');
    return [
        'label' => 'Seasonal conditions',
        'dateLabel' => preg_match('/^\d{4}-\d{2}-\d{2}/', $approved)
            ? substr($approved, 0, 10) : '',
    ];
}

/** Project Place-season answers only into their existing canonical paths. */
function llama_public_season_project_place(
    array $data,
    array $overrides
): array {
    $unknown = array_values(
        array_unique(array_map('strval', (array) ($data['_answer_state'] ?? [])))
    );
    foreach ($overrides as $key => $answer) {
        $field = llama_season_question_for_scope((string) $key, 'place');
        $path = (string) ($field['storage'] ?? '');
        if ($path === '') {
            continue;
        }
        if ((string) ($answer['state'] ?? '') === 'unknown') {
            llama_place_report_set_path($data, $path, null);
            $unknown[] = (string) $key;
        } else {
            llama_place_report_set_path($data, $path, $answer['value']);
            $unknown = array_values(array_filter(
                $unknown, static fn (string $item): bool => $item !== $key
            ));
        }
    }
    $data['_answer_state'] = array_values(array_unique($unknown));
    return $data;
}

/**
 * Pure, scope-aware answer projection:
 * a Site-specific normal answer beats an inherited seasonal Place/Area change.
 * Site-season beats Site-normal; Area-season beats Area-normal; and so on.
 * No inactive season or unrelated Site enters this function.
 */
function llama_public_season_overlay_answer_layers(
    array $normalAnswers,
    array $layers,
    array $target
): array {
    $scopeRank = ['place' => 1, 'area' => 2, 'site' => 3];
    $sources = [];
    foreach ($layers as $layer) {
        $scope = (string) ($layer['scope'] ?? '');
        if (!isset($scopeRank[$scope])) {
            continue;
        }
        foreach ((array) ($layer['answers'] ?? []) as $key => $seasonal) {
            $field = llama_season_question_for_scope((string) $key, $scope);
            if (($field['storage'] ?? '') === '') {
                continue;
            }
            $normal = (array) ($normalAnswers[$key] ?? []);
            $originScope = (string) (($normal['origin'] ?? [])['scope'] ?? '');
            if (!empty($normal['recorded'])
                && ($scopeRank[$originScope] ?? 0) > $scopeRank[$scope]) {
                continue;
            }
            $state = (string) ($seasonal['state'] ?? '');
            if (!in_array($state, ['answered', 'unknown'], true)) {
                continue;
            }
            $sourceTarget = (array) ($layer['target'] ?? []);
            $raw = $state === 'unknown'
                ? llama_place_report_unknown_token()
                : ($seasonal['value'] ?? null);
            $normalAnswers[$key] = llama_place_report_current_answer_envelope(
                $field, true, $raw, $target,
                [
                    'scope' => $scope,
                    'source' => (string) ($sourceTarget['source'] ?? ''),
                    'id' => (int) ($sourceTarget['id'] ?? 0),
                    'origin_type' => 'seasonal_override',
                ]
            );
            $sources[$key] = llama_public_season_source($seasonal);
        }
    }
    return ['answers' => $normalAnswers, 'sources' => $sources];
}

/** The same canonical Place -> Area -> Site targets used by normal reporting. */
function llama_public_season_site_answers(
    PDO $db, int $placeId, int $seasonId,
    array $target, array $normalAnswers
): array {
    $verified = llama_report_verified_target(
        $db, $placeId, 'site',
        (string) ($target['source'] ?? ''),
        (int) ($target['id'] ?? 0)
    );
    $layers = [];
    $placeTarget = ['scope' => 'place', 'source' => 'place', 'id' => $placeId];
    $placeAnswers = llama_public_season_place_conditions($db, $placeId, $seasonId);
    $layers[] = ['scope' => 'place', 'target' => $placeTarget, 'answers' => $placeAnswers];
    $areaId = (int) ($verified['parent_area_id'] ?? 0);
    if ($areaId > 0) {
        $areaTarget = ['scope' => 'area', 'source' => 'map_feature', 'id' => $areaId];
        $layers[] = [
            'scope' => 'area', 'target' => $areaTarget,
            'answers' => llama_season_answers_for_target($db, $placeId, $seasonId, $areaTarget),
        ];
    }
    $siteAnswers = llama_season_answers_for_target($db, $placeId, $seasonId, $verified);
    $layers[] = ['scope' => 'site', 'target' => $verified, 'answers' => $siteAnswers];

    return llama_public_season_overlay_answer_layers($normalAnswers, $layers, $verified);
}

/**
 * Approved Site operating schedule for already-visible canonical campsite IDs.
 * No Place/Site discovery or authorization occurs here; callers filter first.
 */
function llama_public_season_site_statuses(
    PDO $db, int $placeId, int $seasonId, array $visibleSiteIds
): array {
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $visibleSiteIds),
        static fn (int $id): bool => $id > 0
    )));
    if (!$ids || $seasonId < 1) {
        return [];
    }
    // Site operating status is authored only in Campsite Pricing.
    // The former Place-season closure switch is retired. The canonical
    // Place Scout Report's Seasonal Closure and its dates remain distinct
    // from verified administrative closures handled by the normal API.
    $statuses = [];
    foreach (array_chunk($ids, 400) as $batch) {
        $marks = implode(',', array_fill(0, count($batch), '?'));
        $query = $db->prepare(
            'SELECT target_id, operating_status
             FROM place_season_site_status
             WHERE place_id = ? AND season_id = ?
               AND target_source = ? AND target_id IN (' . $marks . ')'
        );
        $query->execute([$placeId, $seasonId, 'campsite_record', ...$batch]);
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $status = (string) ($row['operating_status'] ?? '');
            if (in_array($status, ['open', 'closed'], true)) {
                $statuses[(int) $row['target_id']] = $status;
            }
        }
    }
    return $statuses;
}


/** Resolve normal schedule for visible Site IDs in a single batch.
 * Normal report selection changes report content, not the current schedule.
 */
function llama_public_effective_site_schedule(PDO $db, int $placeId, array $selection,
    array $visibleSiteIds, string $today): array
{
    $seasons = $selection['seasons'] ?? [];
    $preview = $selection['preview_date'] ?? null;
    $season = $preview !== null ? ($selection['selected'] ?? null)
        : ($selection['selected'] ?? llama_season_for_date($seasons, $today));
    $dated = llama_operating_calendar_has_dated_seasons($seasons);
    $facts = $season ? llama_operating_calendar_facts($db, $placeId) : [];
    $reportedClosed = $season && !empty($facts[(int) $season['id']]['closed']);
    if ($preview !== null) {
        $closure = llama_public_place_closure_record($db,$placeId);
        $reportedClosed = $reportedClosed || ($closure && llama_closure_is_active($closure,$preview)
            && (!empty($closure['closure_began']) || $preview >= $today));
    }
    $raw = $season ? llama_public_season_site_statuses($db, $placeId,
        (int) $season['id'], $visibleSiteIds) : [];
    $statuses = [];
    foreach ($visibleSiteIds as $id) {
        $id = (int) $id;
        if ($id > 0) {
            $statuses[$id] = llama_season_effective_site_status($season, $dated,
                $raw[$id] ?? null, $reportedClosed);
        }
    }
    return ['season' => $season, 'statuses' => $statuses];
}

/** Effective editor/public summary method. Normal booking facts are inherited
 * only when no seasonal Site answer exists; explicit unknown blocks fallback.
 * An operating status of open alone says nothing about booking or vacancy.
 */
function llama_season_booking_status(array $season, ?string $operating, ?array $answer,
    ?string $normalMethod, array $facts=[]): string
{
    if (llama_season_place_closed($season,false,($facts['closed']??false)===true) || $operating==='closed') return 'unavailable';
    if (llama_season_operating_type($season)==='fcfs') return 'fcfs';
    $value=$answer===null ? ($facts['method']??$normalMethod)
        : (($answer['state']??'')==='answered' ? ($answer['value']??null) : null);
    return match ($value) {
        'reservable' => 'reservable', 'first_come' => 'fcfs', 'not_reservable' => 'available',
        'reservation_required' => 'reservation_required', 'reservation_optional' => 'reservation_optional',
        default=>'unknown',
    };
}

/**
 * Effective seasonal reservation methods for supplied, already-authorized
 * Site IDs. This describes normal operating policies, not real-time availability.
 */
function llama_season_site_reservation_snapshot(PDO $db, int $placeId, int $seasonId, array $siteIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $siteIds),
        static fn (int $id): bool => $id > 0)));
    sort($ids, SORT_NUMERIC);
    if (!$ids) return [];
    $season=llama_season_verified_place($db,$placeId,$seasonId);
    $facts=llama_operating_calendar_facts($db,$placeId)[$seasonId]??[];
    $normal=llama_public_site_booking_methods($db,$placeId,null,$ids);
    $operating = llama_public_season_site_statuses($db, $placeId, $seasonId, $ids);
    $methods = [];
    foreach (array_chunk($ids, 400) as $batch) {
        $marks = implode(',', array_fill(0, count($batch), '?'));
        $q = $db->prepare("SELECT target_id, answer_state, value_json FROM place_season_answers
            WHERE place_id = ? AND season_id = ? AND target_scope = 'site'
              AND target_source = 'campsite_record' AND question_key = 'site_reservation_method'
              AND target_id IN (" . $marks . ")");
        $q->execute([$placeId, $seasonId, ...$batch]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $methods[(int) $row['target_id']] = [
                'state' => (string) $row['answer_state'],
                'value' => json_decode((string) ($row['value_json'] ?? 'null'), true),
            ];
        }
    }
    $result = [];
    foreach ($ids as $id) {
        $answer = $methods[$id] ?? null;
        $status=llama_season_booking_status($season,$operating[$id]??null,$answer,$normal[$id]??null,$facts);
        $result[$id] = ['status' => $status, 'operating' => $operating[$id] ?? null, 'answer' => $answer,
            'normal_method'=>$normal[$id]??null];
    }
    return $result;
}

function llama_public_season_place_conditions(PDO $db, int $placeId, int $seasonId): array
{
    return llama_season_answers_for_target(
        $db, $placeId, $seasonId, ['scope' => 'place', 'source' => 'place', 'id' => $placeId]
    );
}

/** The calendar and current-status consumers use the same verified record. */
function llama_public_place_closure_record(PDO $db, int $placeId): ?array
{
    if ($placeId < 1) {
        return null;
    }
    require_once __DIR__ . '/../operating-closures.php';
    $stmt = $db->prepare(
        "SELECT c.status, c.reason, c.closure_began, c.expected_reopening,
                c.verified_at, p.state
         FROM place_operating_closures c
         INNER JOIN places p ON p.id = c.place_id
         WHERE c.place_id = ? AND c.campsite_id IS NULL
           AND c.status IN ('temporary', 'seasonal', 'permanent')
         LIMIT 1"
    );
    $stmt->execute([$placeId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/** A verified closure overrides normal seasons only while its date window is active. */
function llama_public_place_active_closure(PDO $db, int $placeId): ?array
{
    $row = llama_public_place_closure_record($db, $placeId);
    if (!$row || !llama_closure_is_active(
        $row, llama_closure_local_today((string) ($row['state'] ?? ''))
    )) {
        return null;
    }
    return $row;
}

function llama_public_place_verified_closed(PDO $db, int $placeId): bool
{
    return llama_public_place_active_closure($db, $placeId) !== null;
}
