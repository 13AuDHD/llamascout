<?php
declare(strict_types=1);

require_once __DIR__ . '/stay-estimator.php';
require_once __DIR__ . '/operating-calendar.php';
require_once __DIR__ . '/place-report/season-public.php';
require_once __DIR__ . '/public-fee-details.php';

/** Validate only visitor choices; no rates, answers, seasons or closure state
 * may be supplied by a client. Bound work before loading report contexts. */
function llama_stay_estimate_request(array $input): array
{
    $arrival = $input['arrival'] ?? null;
    $departure = $input['departure'] ?? null;
    $unit = $input['unit'] ?? 'night';
    if (!is_string($arrival) || !is_string($departure)
        || !is_string($unit) || !in_array($unit, ['night','week','month','stay'], true)
        || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $arrival)
        || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $departure)
        || $arrival < '1900-01-01' || $departure > '2100-12-31') {
        throw new InvalidArgumentException('Enter valid arrival and departure dates and a supported rate unit.');
    }
    llama_pricing_date($arrival);
    llama_pricing_date($departure);
    $days = (int) (new DateTimeImmutable($arrival))->diff(new DateTimeImmutable($departure))->format('%r%a');
    if ($days < 1 || $days > 366) {
        throw new InvalidArgumentException('Select a stay of 1 to 366 nights.');
    }
    $counts = [];
    foreach (['people' => 100000, 'vehicles' => 1000] as $key => $max) {
        $raw = $input[$key] ?? null;
        if ((!is_int($raw) && !is_string($raw))
            || !preg_match('/^[1-9][0-9]{0,5}$/D', (string) $raw)
            || (int) $raw > $max) {
            throw new InvalidArgumentException('Enter valid positive party and vehicle counts.');
        }
        $counts[$key] = (int) $raw;
    }
    return ['arrival' => $arrival, 'departure' => $departure, 'unit' => $unit] + $counts;
}

/** Same verified closure date semantics as the operating calendar. A
 * scheduled season is not proof of availability, or even explicit opening. */
function llama_stay_night_status(array $closures, string $date, string $today,
    bool $hasDatedSeasons, ?int $seasonId, ?string $siteStatus, bool $placeSeasonClosed): string
{
    foreach ($closures as $closure) {
        if (llama_closure_is_active($closure, $date)
            && (!empty($closure['closure_began']) || $date >= $today)) {
            return 'closed';
        }
    }
    if (($hasDatedSeasons && $seasonId === null) || $siteStatus === 'closed' || $placeSeasonClosed) {
        return 'closed';
    }
    return $siteStatus === 'open' ? 'open' : 'unknown';
}

/** Resolve date ranges with a request-local cache: at most one report and
 * status lookup per matching season, never one database lookup per night.
 * Caller supplies canonical seasons and a loader for authorized context. */
function llama_stay_nights(array $request, array $seasons, array $closures,
    string $today, callable $load): array
{
    $request = llama_stay_estimate_request($request);
    $dated = llama_operating_calendar_has_dated_seasons($seasons);
    $cache = [];
    $nights = [];
    $end = new DateTimeImmutable($request['departure']);
    for ($day = new DateTimeImmutable($request['arrival']); $day < $end; $day = $day->modify('+1 day')) {
        $date = $day->format('Y-m-d');
        $selected = llama_season_for_date($seasons, $date);
        $seasonId = isset($selected['id']) ? (int) $selected['id'] : null;
        $key = $seasonId ?? 0;
        if (!array_key_exists($key, $cache)) {
            if (count($cache) >= 32) {
                throw new InvalidArgumentException('This stay crosses too many published seasons. Select a shorter stay.');
            }
            $cache[$key] = $load($seasonId);
        }
        $facts = $cache[$key];
        $nights[] = [
            'date' => $date,
            'season_id' => $seasonId,
            'values' => $facts['values'],
            'operating_status' => llama_stay_night_status($closures, $date, $today, $dated,
                $seasonId, $facts['site_status'] ?? null,
                llama_season_place_closed($selected, $dated, !empty($facts['place_closed']))),
        ];
    }
    return $nights;
}

/** Read model for an already-authorized canonical overnight Site. No owner
 * privileges are implied. Future owner-authoritative rates will use a separate
 * authorized context adapter and may reuse the pure calculation engine. */
function llama_public_stay_estimate(PDO $db, array $place, array $site, array $request): array
{
    $request = llama_stay_estimate_request($request);
    $placeId = (int) $place['id'];
    $siteId = (int) $site['id'];
    $site['place_type'] = $place['type'] ?? '';
    if (llama_pricing_site_unit($site) !== 'night') {
        throw new InvalidArgumentException('Select an overnight Site.');
    }
    $doc = llama_pricing_document($db, $place);
    $context = llama_pricing_effective_site_contexts($db, $placeId, [$site], $doc)[$siteId] ?? $site;
    $model = llama_place_report_current_answer_model($db, $placeId,
        ['scope' => 'site', 'source' => 'campsite_record', 'id' => $siteId]);
    $normal = $model['answers'];
    $seasons = llama_seasons_for_place($db, $placeId);
    $seasonFacts = $seasons ? llama_operating_calendar_facts($db, $placeId) : [];
    // Read verified Place and Site closure records, not just today's active ones.
    $q = $db->prepare("SELECT status, closure_began, expected_reopening
        FROM place_operating_closures WHERE place_id = ?
        AND (campsite_id IS NULL OR campsite_id = ?)
        AND status IN ('temporary','seasonal','permanent')");
    $q->execute([$placeId, $siteId]);
    $closures = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $load = static function (?int $seasonId) use ($db, $placeId, $siteId, $model, $normal, $seasonFacts): array {
        $answers = $normal;
        $status = null;
        if ($seasonId !== null) {
            $answers = llama_public_season_site_answers($db, $placeId, $seasonId, $model['target'], $normal)['answers'];
            $status = llama_public_season_site_statuses($db, $placeId, $seasonId, [$siteId])[$siteId] ?? null;
        }
        $effective = llama_place_report_current_answer_values($answers, 'effective');
        $values = llama_public_fee_site_values($answers, $effective);
        // Stay limit is an existing inherited Scout Report answer, not a
        // second maximum-stay setting. Respect explicit unknown and applicability.
        $limit = $answers['stay_limit_days'] ?? [];
        if (($limit['state'] ?? '') === 'answered' && !empty($limit['recorded'])
            && llama_place_report_question_applicable($effective, 'stay_limit_days')) {
            $values['stay_limit_days'] = $limit['value'];
        }
        return ['values' => $values,
            'site_status' => $status, 'place_closed' => $seasonId !== null && !empty($seasonFacts[$seasonId]['closed'])];
    };
    $nights = llama_stay_nights($request, $seasons, $closures,
        llama_closure_local_today((string) ($place['state'] ?? '')), $load);
    return llama_stay_estimate($doc, $context, $request['arrival'], $request['departure'],
        $request['people'], $request['vehicles'], $nights, $request['unit']);
}
