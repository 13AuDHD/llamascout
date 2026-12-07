<?php

declare(strict_types=1);

/**
 * Informational reservation restrictions, not inventory or a booking engine.
 * Independent of the days charged at a weekend rate. ISO weekdays 1..7.
 * A rule can require a minimum stay, a consecutive block, or both.
 * No rule means not reported, not proof that no restrictions apply.
 */
function llama_reservation_rules_validate(mixed $raw, array $holidays): array
{
    if (!is_array($raw) || !array_is_list($raw) || count($raw) > 60) {
        throw new InvalidArgumentException('Invalid or excessive reservation rules.');
    }
    $result = [];
    foreach ($raw as $index => $rule) {
        if (!is_array($rule) || array_is_list($rule)) {
            throw new InvalidArgumentException('Invalid reservation rule.');
        }
        $id = $rule['id'] ?? 'reservation-' . $index;
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $id)
            || in_array($id, array_column($result, 'id'), true)) {
            throw new InvalidArgumentException('Invalid or duplicate reservation rule ID.');
        }
        $name = $rule['name'] ?? '';
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Give the reservation rule a name.');
        }
        $siteIds = $rule['site_ids'] ?? [];
        if (!is_array($siteIds) || !array_is_list($siteIds) || count($siteIds) > 1000) {
            throw new InvalidArgumentException('Invalid reservation rule Site selection.');
        }
        foreach ($siteIds as $siteId) {
            if (!is_int($siteId) || $siteId < 1) throw new InvalidArgumentException('Invalid reservation rule Site.');
        }
        $siteIds = array_values(array_unique($siteIds));
        sort($siteIds, SORT_NUMERIC);
        $seasonIds = $rule['season_ids'] ?? [];
        if (!is_array($seasonIds) || !array_is_list($seasonIds) || count($seasonIds) > 30) {
            throw new InvalidArgumentException('Invalid reservation rule seasons.');
        }
        foreach ($seasonIds as $seasonId) {
            if (!is_int($seasonId) || $seasonId < 1) throw new InvalidArgumentException('Invalid reservation rule season.');
        }
        $seasonIds = array_values(array_unique($seasonIds));
        sort($seasonIds, SORT_NUMERIC);
        $when = $rule['when'] ?? 'always';
        if (!in_array($when, ['always', 'weekdays', 'holiday', 'dates'], true)) {
            throw new InvalidArgumentException('Invalid reservation rule date condition.');
        }
        $trigger = $rule['trigger'] ?? 'any_night';
        if (!in_array($trigger, ['arrival', 'any_night'], true)) {
            throw new InvalidArgumentException('Invalid reservation rule trigger.');
        }
        $days = $rule['weekdays'] ?? [];
        if (!is_array($days) || !array_is_list($days) || count($days) > 7) {
            throw new InvalidArgumentException('Invalid required weekdays.');
        }
        foreach ($days as $day) {
            if (!is_int($day) || $day < 1 || $day > 7) throw new InvalidArgumentException('Choose valid ISO weekdays.');
        }
        $days = array_values(array_unique($days));
        sort($days, SORT_NUMERIC);
        if (($when === 'weekdays') !== ($days !== [])) {
            throw new InvalidArgumentException('Select weekdays only for a weekday rule.');
        }
        $together = $rule['require_together'] ?? false;
        if (!is_bool($together) || ($together && $when === 'always')) {
            throw new InvalidArgumentException('Required night blocks need weekdays, holidays or a date range.');
        }
        if ($together && $when === 'weekdays') {
            if (count($days) < 2) throw new InvalidArgumentException('Select at least two consecutive required nights.');
            $starts = 0;
            foreach ($days as $day) if (!in_array($day === 1 ? 7 : $day - 1, $days, true)) ++$starts;
            if ($starts > 1) throw new InvalidArgumentException('Required nights must be consecutive, including across Sunday.');
        }
        $minimum = $rule['minimum_nights'] ?? null;
        if ($minimum !== null && (!is_int($minimum) || $minimum < 1 || $minimum > 3660)) {
            throw new InvalidArgumentException('Enter a valid minimum number of nights.');
        }
        if ($minimum === null && !$together) {
            throw new InvalidArgumentException('Specify a minimum stay or required consecutive nights.');
        }
        $holidayIds = $rule['holiday_ids'] ?? [];
        if (!is_array($holidayIds) || !array_is_list($holidayIds) || count($holidayIds) > 60) {
            throw new InvalidArgumentException('Invalid reservation rule holidays.');
        }
        foreach ($holidayIds as $holidayId) {
            if (!is_string($holidayId) || !in_array($holidayId, array_column($holidays, 'id'), true)) {
                throw new InvalidArgumentException('Reservation rule refers to a missing holiday. Update the rule before removing the holiday.');
            }
        }
        $holidayIds = array_values(array_unique($holidayIds));
        sort($holidayIds, SORT_STRING);
        if (($when === 'holiday') !== ($holidayIds !== [])) {
            throw new InvalidArgumentException('Select existing holidays only for a holiday rule.');
        }
        $period = $rule['period'] ?? null;
        if ($when === 'dates') {
            if (!is_array($period)) throw new InvalidArgumentException('Select a date range for this reservation rule.');
            $period = llama_pricing_period($period);
        } elseif ($period !== null) {
            throw new InvalidArgumentException('A date range is only valid for a date-specific reservation rule.');
        }
        // A required holiday/date block means every night of the published
        // window, not just a minimum-length stay somewhere inside that window.
        if ($together && $when !== 'weekdays') {
            $blocks = $when === 'dates' ? [$period] : array_values(array_filter(
                $holidays, static fn($holiday) => in_array($holiday['id'], $holidayIds, true)
            ));
            foreach ($blocks as $block) {
                if ($block['start'] === $block['end']) {
                    throw new InvalidArgumentException('A required date block must include at least two nights.');
                }
            }
        }
        $notes = $rule['notes'] ?? '';
        $source = $rule['source_url'] ?? '';
        $verified = $rule['verified_on'] ?? '';
        if (!is_string($notes) || mb_strlen($notes) > 1000 || !is_string($source) || strlen($source) > 2048 || !is_string($verified)) {
            throw new InvalidArgumentException('Invalid reservation rule evidence.');
        }
        $source = trim($source);
        if ($source !== '' && (!filter_var($source, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($source, PHP_URL_SCHEME)), ['http','https'], true))) {
            throw new InvalidArgumentException('Enter a valid reservation rule source URL.');
        }
        $result[] = ['id'=>$id, 'name'=>trim($name), 'site_ids'=>$siteIds, 'season_ids'=>$seasonIds,
            'when'=>$when, 'trigger'=>$trigger, 'weekdays'=>$days, 'require_together'=>$together,
            'minimum_nights'=>$minimum, 'holiday_ids'=>$holidayIds, 'period'=>$period,
            'notes'=>trim($notes), 'source_url'=>$source,
            'verified_on'=>$verified === '' ? '' : llama_pricing_date($verified)];
    }
    return $result;
}

/** Human-readable requirements without claiming a stay is bookable. */
function llama_reservation_rule_description(array $rule, array $holidays): string
{
    $names = [1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday'];
    $parts = [];
    if ($rule['minimum_nights'] !== null) $parts[] = 'Minimum ' . $rule['minimum_nights'] . ' consecutive night' . ($rule['minimum_nights'] === 1 ? '' : 's');
    $days = $rule['weekdays'];
    if ($rule['require_together'] && $rule['when'] === 'weekdays') {
        // Present a contiguous block in chronological order, even across Sunday.
        $first = $days[0];
        foreach ($days as $day) if (!in_array($day === 1 ? 7 : $day - 1, $days, true)) { $first = $day; break; }
        $ordered = [];
        for ($i = 0; $i < count($days); ++$i) $ordered[] = $names[(($first - 1 + $i) % 7) + 1];
        $parts[] = implode(', ', $ordered) . ' nights must be reserved together';
    }
    if ($rule['require_together'] && $rule['when'] !== 'weekdays') {
        $parts[] = 'All nights of the specified date window must be reserved together';
    }
    $prefix = match ($rule['when']) {
        'weekdays' => ($rule['trigger'] === 'arrival' ? 'Arrivals on ' : 'Stays including ') . implode(', ', array_map(static fn($day) => $names[$day], $days)),
        'holiday' => ($rule['trigger'] === 'arrival' ? 'Arrivals during ' : 'Stays overlapping ') . implode(', ', array_column(array_filter($holidays, static fn($h) => in_array($h['id'], $rule['holiday_ids'], true)), 'name')),
        'dates' => ($rule['trigger'] === 'arrival' ? 'Arrivals during ' : 'Stays overlapping ') . $rule['period']['start'] . ' to ' . $rule['period']['end'] . ($rule['period']['recurring'] ? ' (annually)' : ''),
        default => 'All applicable reservations',
    };
    return $prefix . ': ' . implode('; ', $parts) . '.';
}
