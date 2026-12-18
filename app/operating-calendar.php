<?php
declare(strict_types=1);

require_once __DIR__ . '/place-report/season-definitions.php';
require_once __DIR__ . '/operating-closures.php';

/** Shared normal Place schedule rule. Missing an entire schedule is not closure. */
function llama_season_place_closed(?array $season, bool $hasDatedSeasons, bool $reportedClosed = false): bool
{
    return $reportedClosed || ($season === null ? $hasDatedSeasons
        : llama_season_operating_type($season) === 'closed');
}

/** Normal operating status only; verified closures and live occupancy are separate. */
function llama_season_effective_site_status(?array $season, bool $hasDatedSeasons,
    ?string $siteStatus, bool $reportedClosed = false): ?string
{
    if (llama_season_place_closed($season, $hasDatedSeasons, $reportedClosed)
        || $siteStatus === 'closed') {
        return 'closed';
    }
    if ($siteStatus === 'open') return 'open';
    // A campground's open season does not prove each individual Site is open.
    return null;
}

/** Project the season's booking policy without altering recorded Site facts. */
function llama_season_effective_booking_method(?array $season, ?string $siteStatus,
    ?string $reportedMethod, bool $verifiedClosed = false): ?string
{
    if ($verifiedClosed || $siteStatus === 'closed') return null;
    if ($season && llama_season_operating_type($season) === 'fcfs') return 'first_come';
    return $reportedMethod;
}

/**
 * A Place's annual operating calendar, not a booking availability search.
 * Only canonical Place seasons and verified Place closures participate.
 * Site-specific status and Scout Report observations never become Place facts.
 */
function llama_operating_calendar_year(array $seasons, array $seasonFacts, ?array $closure, int $year, string $today): array
{
    if ($year < 1900 || $year > 2100) {
        throw new InvalidArgumentException('Calendar year is out of range.');
    }
    $seasons = llama_season_operating_schedule($seasons);
    $start = new DateTimeImmutable(sprintf('%04d-01-01', $year));
    $end = $start->modify('+1 year');
    $days = (int) $start->diff($end)->days;
    $segments = [];
    $managed = llama_operating_calendar_has_dated_seasons($seasons);
    $scheduled = 0;
    $first = null;
    $last = null;
    $offset = 0;
    // Bounded to one year; each day uses the existing inclusive season and
    // exclusive reopening contracts. No database work inside this loop.
    for ($day = $start; $day < $end; $day = $day->modify('+1 day'), ++$offset) {
        $date = $day->format('Y-m-d');
        $season = llama_season_for_date($seasons, $date);
        $id = (int) ($season['id'] ?? 0);
        $facts = $seasonFacts[$id] ?? [];
        $type = $season ? llama_season_operating_type($season) : null;
        $normallyClosed = llama_season_place_closed($season, $managed, ($facts['closed'] ?? false) === true);
        $state = $season ? ($normallyClosed ? 'season_closed' : 'scheduled')
            : ($managed ? 'season_closed' : 'unreported');
        $name = $season ? (string) $season['name'] : 'No published season';
        $method = $normallyClosed || !$season ? null
            : ($type === 'fcfs' ? 'first_come' : ($facts['method'] ?? null));
        if ($season && !$normallyClosed) {
            ++$scheduled;
            $first ??= $date;
            $last = $date;
        }
        if ($closure && llama_closure_is_active($closure, $date)) {
            // Undated verified closures have no known historical start.
            // Show them from today forward, not retroactively across years.
            if (!empty($closure['closure_began']) || $date >= $today) {
                $state = 'verified_closed';
                $name = 'Verified closure';
                $method = null;
            }
        }
        $key = [$id, $state, $name, $method, $type];
        $previous = count($segments) - 1;
        if ($previous >= 0 && $segments[$previous]['key'] === $key) {
            $segments[$previous]['end'] = $date;
            ++$segments[$previous]['days'];
        } else {
            $segments[] = ['key' => $key, 'season_id' => $id, 'state' => $state,
                'name' => $name, 'method' => $method, 'type' => $type, 'start' => $date,
                'end' => $date, 'offset' => $offset, 'days' => 1];
        }
    }
    foreach ($segments as &$segment) unset($segment['key']);
    unset($segment);
    return ['year' => $year, 'days' => $days, 'segments' => $segments,
        'scheduled_days' => $scheduled, 'first' => $first, 'last' => $last, 'managed' => $managed];
}

/** One batch of Place-level facts, never a query per Site or season. */
function llama_operating_calendar_facts(PDO $db, int $placeId): array
{
    $q = $db->prepare("SELECT season_id, question_key, value_json FROM place_season_answers
        WHERE place_id = ? AND target_scope = 'place' AND target_source = 'place'
        AND target_id = ? AND answer_state = 'answered'
        AND question_key IN ('seasonal_place_closed','seasonal_booking_method')");
    $q->execute([$placeId, $placeId]);
    $facts = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int) $row['season_id'];
        $value = json_decode((string) $row['value_json'], true);
        if ($row['question_key'] === 'seasonal_place_closed' && $value === true) {
            $facts[$id]['closed'] = true;
        } elseif ($row['question_key'] === 'seasonal_booking_method' && in_array($value, ['reservable','first_come'], true)) {
            $facts[$id]['method'] = $value;
        }
    }
    return $facts;
}


/** Undated manual report views alone do not replace legacy seasonal dates. */
function llama_operating_calendar_has_dated_seasons(array $seasons): bool
{
    foreach ($seasons as $season) {
        if ((int) ($season['is_active'] ?? 1) !== 1) continue;
        if (llama_season_calendar_repeats($season)) {
            if (!empty($season['start_mmdd']) && !empty($season['end_mmdd'])) return true;
        } elseif (!empty($season['starts_on']) && !empty($season['ends_on'])) {
            return true;
        }
    }
    return false;
}
