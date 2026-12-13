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
        $overrides = $rule['overrides'] ?? [];
        if (!is_array($overrides) || !array_is_list($overrides) || count($overrides) > 59) {
            throw new InvalidArgumentException('Invalid reservation rule overrides.');
        }
        foreach ($overrides as $target) {
            if (!is_string($target) || $target === $id || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $target)) {
                throw new InvalidArgumentException('A rule cannot override itself or an invalid rule.');
            }
        }
        $overrides = array_values(array_unique($overrides));
        sort($overrides, SORT_STRING);
        if ($minimum === null && !$together && !$overrides) {
            throw new InvalidArgumentException('Specify a minimum stay, required consecutive nights or a rule to waive.');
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
        $holidayBlock = $rule['holiday_block'] ?? '';
        if (!in_array($holidayBlock,['','three_night_weekend'],true)) {
            throw new InvalidArgumentException('Choose a valid holiday night block.');
        }
        if ($holidayBlock !== '') {
            if ($when !== 'holiday' || !$together || $trigger !== 'any_night') {
                throw new InvalidArgumentException('A conditional holiday weekend applies to any night of its required block.');
            }
            foreach ($holidays as $holiday) {
                if (in_array($holiday['id'],$holidayIds,true) && !isset($holiday['calendar_event'])) {
                    throw new InvalidArgumentException('Conditional holiday weekends require named calendar events.');
                }
            }
        }
        $effectiveFrom = $rule['effective_from'] ?? '';
        $effectiveThrough = $rule['effective_through'] ?? '';
        if (!is_string($effectiveFrom) || !is_string($effectiveThrough)) throw new InvalidArgumentException('Invalid rule effective dates.');
        if ($effectiveFrom !== '') llama_pricing_date($effectiveFrom);
        if ($effectiveThrough !== '') llama_pricing_date($effectiveThrough);
        if ($effectiveFrom !== '' && $effectiveThrough !== '' && $effectiveThrough < $effectiveFrom)
            throw new InvalidArgumentException('Rule end date cannot precede its start date.');
        $period = $rule['period'] ?? null;
        if ($when === 'dates') {
            if (!is_array($period)) throw new InvalidArgumentException('Select a date range for this reservation rule.');
            $period = llama_pricing_period($period);
        } elseif ($period !== null) {
            throw new InvalidArgumentException('A date range is only valid for a date-specific reservation rule.');
        }
        // A required holiday/date block means every night of the published
        // window, not just a minimum-length stay somewhere inside that window.
        if ($together && $when !== 'weekdays' && $holidayBlock === '') {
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
        if ($overrides) $result[count($result)-1]['overrides'] = $overrides;
        if ($holidayBlock !== '') $result[count($result)-1]['holiday_block'] = $holidayBlock;
        if ($effectiveFrom !== '') $result[count($result)-1]['effective_from'] = $effectiveFrom;
        if ($effectiveThrough !== '') $result[count($result)-1]['effective_through'] = $effectiveThrough;
    }
    llama_reservation_rule_order($result);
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
    if (($rule['holiday_block'] ?? '') === 'three_night_weekend') {
        $parts[] = 'Friday or Saturday holiday: Thursday, Friday and Saturday nights; Sunday or Monday holiday: Friday, Saturday and Sunday nights. Tuesday through Thursday holidays have no specified weekend block';
    } elseif ($rule['require_together'] && $rule['when'] !== 'weekdays') {
        $parts[] = 'All nights of the specified date window must be reserved together';
    }
    $prefix = match ($rule['when']) {
        'weekdays' => ($rule['trigger'] === 'arrival' ? 'Arrivals on ' : 'Stays including ') . implode(', ', array_map(static fn($day) => $names[$day], $days)),
        'holiday' => ($rule['trigger'] === 'arrival' ? 'Arrivals during ' : 'Stays overlapping ') . implode(', ', array_column(array_filter($holidays, static fn($h) => in_array($h['id'], $rule['holiday_ids'], true)), 'name')),
        'dates' => ($rule['trigger'] === 'arrival' ? 'Arrivals during ' : 'Stays overlapping ') . $rule['period']['start'] . ' to ' . $rule['period']['end'] . ($rule['period']['recurring'] ? ' (annually)' : ''),
        default => 'All applicable reservations',
    };
    if (!empty($rule['holiday_block'])) $prefix = 'Stays overlapping the required weekend for ' . implode(', ',array_column(array_filter($holidays,static fn($h)=>in_array($h['id'],$rule['holiday_ids'],true)),'name'));
    $effective = '';
    if (!empty($rule['effective_from'])) $effective .= ' Effective from '.$rule['effective_from'].'.';
    if (!empty($rule['effective_through'])) $effective .= ' Effective through '.$rule['effective_through'].'.';
    return $prefix . ': ' . ($parts ? implode('; ', $parts) : 'Waives the selected requirements') . '.'.$effective;
}


/**
 * Explicit directed precedence. Validate references and reject cycles.
 * Stable ordering by ID makes results independent of the order of stored rows.
 */
function llama_reservation_rule_order(array $rules): array
{
    $byId = array_column($rules, null, 'id');
    $incoming = array_fill_keys(array_keys($byId), 0);
    foreach ($byId as $rule) {
        foreach ($rule['overrides'] ?? [] as $target) {
            if (!isset($byId[$target])) {
                throw new InvalidArgumentException('A reservation rule refers to a missing requirement. Remove the override before deleting that rule.');
            }
            ++$incoming[$target];
        }
    }
    $order = [];
    while ($incoming) {
        $ready = array_keys(array_filter($incoming, static fn($count) => $count === 0));
        if (!$ready) throw new InvalidArgumentException('Reservation rule overrides cannot form a circular dependency.');
        sort($ready, SORT_STRING);
        foreach ($ready as $id) {
            $order[] = $id;
            unset($incoming[$id]);
            foreach ($byId[$id]['overrides'] ?? [] as $target) --$incoming[$target];
        }
    }
    return $order;
}

/**
 * Resolve the rules triggered on one actual night of a proposed stay.
 * An exception suppresses ONLY explicitly named rules that trigger on that
 * same night for that Site/season. A suppressed rule cannot suppress others.
 * No inference of bookability, closures, stay maximums or fee amounts.
 * Call with already validated pricing rules and canonical season for the night.
 */
function llama_reservation_rules_for_night(array $doc, ?int $siteId, ?int $seasonId, string $night, string $arrival): array
{
    llama_pricing_date($night);
    llama_pricing_date($arrival);
    if ($night < $arrival) throw new InvalidArgumentException('The stay night cannot precede arrival.');
    $rules = $doc['reservation_rules'] ?? [];
    $holidays = array_column($doc['holidays'] ?? [], null, 'id');
    $weekday = (int)(new DateTimeImmutable($night))->format('N');
    $matched = [];
    foreach ($rules as $rule) {
        if ($rule['site_ids'] && !in_array($siteId, $rule['site_ids'], true)) continue;
        if ($rule['season_ids'] && !in_array($seasonId, $rule['season_ids'], true)) continue;
        if ($rule['trigger'] === 'arrival' && $night !== $arrival) continue;
        if ((!empty($rule['effective_from']) && $night < $rule['effective_from']) || (!empty($rule['effective_through']) && $night > $rule['effective_through'])) continue;
        $applies = match ($rule['when']) {
            'always' => true,
            'weekdays' => in_array($weekday, $rule['weekdays'], true),
            'dates' => llama_pricing_in_period($rule['period'], $night),
            'holiday' => !empty($rule['holiday_block'])
                ? (bool)llama_reservation_holiday_weekend_blocks($rule,$holidays,$night)
                : (bool)array_filter($rule['holiday_ids'], static fn($id) =>
                    isset($holidays[$id]) && llama_pricing_in_period($holidays[$id], $night)),
            default => false,
        };
        if ($applies) $matched[$rule['id']] = $rule;
    }
    $active = [];
    $suppressed = [];
    foreach (llama_reservation_rule_order($rules) as $id) {
        if (!isset($matched[$id]) || isset($suppressed[$id])) continue;
        $rule = $matched[$id];
        $active[] = $rule;
        foreach ($rule['overrides'] ?? [] as $target) {
            if (isset($matched[$target])) $suppressed[$target] = $id;
        }
    }
    $minimum = null;
    foreach ($active as $rule) {
        if ($rule['minimum_nights'] !== null) $minimum = max($minimum ?? 0, $rule['minimum_nights']);
    }
    return ['active'=>$active, 'suppressed'=>$suppressed, 'minimum_nights'=>$minimum];
}


/** Concise customer wording; evidence and internal notes never enter the public projection. */
function llama_reservation_public_description(array $rule): string
{
    $names = [1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday'];
    $join = static function (array $values, string $last = 'and'): string {
        if (count($values) < 2) return implode('', $values);
        $end = array_pop($values);
        return implode(', ', $values).' '.$last.' '.$end;
    };
    $days = $rule['weekdays'];
    $arrival = $rule['trigger'] === 'arrival';
    $condition = match ($rule['when']) {
        'weekdays' => ($arrival ? 'If you arrive on ' : 'If your stay includes ').$join(array_map(static fn($day)=>$names[$day],$days),'or').($arrival?'':' night(s)'),
        'holiday' => $arrival ? 'If you arrive during a listed holiday' : 'If your stay overlaps a listed holiday',
        'dates' => ($arrival ? 'If you arrive between ' : 'If your stay overlaps ').$rule['period']['start'].' and '.$rule['period']['end'].($rule['period']['recurring']?' each year':''),
        default => '',
    };
    $parts = [];
    if (($rule['holiday_block'] ?? '') === 'three_night_weekend') {
        $parts[] = 'Book all three nights if your stay includes any night of a required holiday weekend. Friday or Saturday holidays: Thursday through Saturday nights. Sunday or Monday holidays: Friday through Sunday nights. No extra weekend block for Tuesday through Thursday holidays.';
    } elseif ($rule['require_together'] && $rule['when'] === 'weekdays') {
        $first = $days[0];
        foreach ($days as $day) if (!in_array($day === 1 ? 7 : $day - 1, $days, true)) { $first = $day; break; }
        $ordered = [];
        for ($i = 0; $i < count($days); ++$i) $ordered[] = $names[(($first - 1 + $i) % 7) + 1];
        $parts[] = ($arrival ? $condition.', reserve ' : '').$join($ordered).' nights'.($arrival?' together.':' must be reserved together.');
    } elseif ($rule['require_together']) {
        $parts[] = $condition.', reserve all nights of that holiday or date range together.';
    }
    if ($rule['minimum_nights'] !== null) {
        $minimum = 'book at least '.$rule['minimum_nights'].' consecutive night'.($rule['minimum_nights'] === 1 ? '' : 's').'.';
        $parts[] = ($rule['holiday_block'] ?? '') === 'three_night_weekend'
            ? 'For those weekends, '.$minimum
            : ($condition !== '' ? $condition.', '.$minimum : ucfirst($minimum));
    }
    if (!$parts) $parts[] = $condition !== '' ? $condition.', the listed exceptions apply.' : 'The listed exceptions apply.';
    return implode(' ', $parts);
}

/**
 * Presentation of published requirements for one authorized target.
 * Never expose selectors, IDs of other Sites, or names of out-of-scope rules.
 * Keep all dated requirements visible, including those for future holidays.
 * Archived or missing season assignments are not current published policy.
 */
function llama_reservation_public_requirements(array $doc, array $seasons, ?int $siteId = null): array
{
    if (!empty($doc['invalid'])) return [];
    $seasonNames = [];
    foreach ($seasons as $season) {
        if ((int)($season['is_active'] ?? 1) === 1) {
            $seasonNames[(int)$season['id']] = (string)$season['name'];
        }
    }
    $visible = [];
    foreach ($doc['reservation_rules'] ?? [] as $rule) {
        if ($rule['site_ids'] && ($siteId === null || !in_array($siteId,$rule['site_ids'],true))) continue;
        if ($rule['season_ids'] && !array_intersect($rule['season_ids'],array_keys($seasonNames))) continue;
        $visible[$rule['id']] = $rule;
    }
    $rows = [];
    foreach (llama_reservation_rule_order($doc['reservation_rules'] ?? []) as $id) {
        if (!isset($visible[$id])) continue;
        $rule = $visible[$id];
        $replaces = [];
        foreach ($rule['overrides'] ?? [] as $target) {
            if (isset($visible[$target])) $replaces[] = $visible[$target]['name'];
        }
        // A waiver with no visible target has no useful public meaning.
        if ($rule['minimum_nights'] === null && !$rule['require_together'] && !$replaces) continue;
        $assigned = array_intersect_key($seasonNames,array_flip($rule['season_ids']));
        $rows[] = [
            'name'=>$rule['name'],
            'description'=>llama_reservation_public_description($rule),
            'scope'=>$rule['site_ids'] ? 'Site-specific' : 'Place-wide',
            'seasons'=>array_values($assigned),
            'replaces'=>$replaces,
            'holidays'=>array_values(array_column(array_filter($doc['holidays'] ?? [],static fn($h)=>in_array($h['id'],$rule['holiday_ids'],true)),'name')),
            'effective_from'=>$rule['effective_from'] ?? '',
            'effective_through'=>$rule['effective_through'] ?? '',
            'source_url'=>$rule['source_url'],
        ];
    }
    return $rows;
}


/** Return the actual inclusive occurrence of a date window containing a
 * triggering night. Recurring windows can cross New Year; Feb 29 boundaries
 * use the existing month/day matching contract in non-leap years. */
function llama_reservation_period_occurrence(array $period, string $night): array
{
    if (!llama_pricing_in_period($period, $night)) {
        throw new InvalidArgumentException('Night is outside the required date block.');
    }
    if (isset($period['calendar_event'])) return llama_calendar_named_occurrence($period,$night);
    if (empty($period['recurring'])) return [$period['start'], $period['end']];
    $year = (int) substr($night, 0, 4);
    $wrap = $period['start'] > $period['end'];
    $startYear = $wrap && substr($night, 5) <= $period['end'] ? $year - 1 : $year;
    $endYear = $startYear + ($wrap ? 1 : 0);
    $start = sprintf('%04d-%s', $startYear, $period['start']);
    $end = sprintf('%04d-%s', $endYear, $period['end']);
    // The only allowed recurring date invalid in a particular year is Feb 29.
    // Its lower bound becomes March 1; its upper bound becomes February 28.
    $startDate = new DateTimeImmutable($start);
    $endDate = new DateTimeImmutable($end);
    if ($endDate->format('Y-m-d') !== $end) $endDate = $endDate->modify('-1 day');
    return [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')];
}

/** Required night windows, not holiday pricing windows. A Monday holiday
 * ends with Monday checkout. Midweek holidays are deliberately unspecified.
 * Compute a bounded set of annual occurrences, including New Year crossings.
 */
function llama_reservation_holiday_weekend_blocks(array $rule,array $holidays,string $night): array
{
    if (($rule['holiday_block']??'')!=='three_night_weekend') return [];
    $year=(int)substr($night,0,4);
    $blocks=[];
    static $cache=[];
    foreach ($holidays as $holiday) {
        if (!isset($holiday['calendar_event']) || !in_array($holiday['id'],$rule['holiday_ids'],true)) continue;
        foreach ([$year-1,$year,$year+1] as $candidate) {
            if ($candidate<1 || $candidate>9999) continue;
            $event=$holiday['calendar_event']; $observed=$holiday['calendar_observed']??false;
            $key=$event.':'.$candidate.':'.(int)$observed;
            if (!array_key_exists($key,$cache)) {
                $date=new DateTimeImmutable(llama_calendar_event_date($event,$candidate,$observed),new DateTimeZone('UTC'));
                $offset=match((int)$date->format('N')) {5=>1,6=>2,7=>2,1=>3,default=>null};
                $cache[$key]=null;
                if ($offset!==null) {
                    $start=$date->modify('-'.$offset.' days');
                    $cache[$key]=[$start->format('Y-m-d'),$start->modify('+2 days')->format('Y-m-d')];
                }
            }
            $block=$cache[$key];
            if ($block!==null && $night >= $block[0] && $night <= $block[1]) $blocks[implode(':',$block)]=$block;
        }
    }
    return array_values($blocks);
}

/** An active trigger requires its entire occurrence, independent of weekend
 * pricing. Arrival triggers are evaluated only on arrival by the resolver.
 * The all-seven-days case uses Monday through Sunday as displayed by the editor.
 * Explicit overrides suppress a rule only on its matching trigger night. */
function llama_reservation_required_blocks(array $rule, array $holidays, string $night): array
{
    if (empty($rule['require_together'])) return [];
    if (!empty($rule['holiday_block'])) return llama_reservation_holiday_weekend_blocks($rule,$holidays,$night);
    if ($rule['when'] === 'weekdays') {
        $days = $rule['weekdays'];
        $first = $days[0];
        foreach ($days as $day) {
            if (!in_array($day === 1 ? 7 : $day - 1, $days, true)) {
                $first = $day;
                break;
            }
        }
        $date = new DateTimeImmutable($night);
        $offset = ((int)$date->format('N') - $first + 7) % 7;
        $start = $date->modify('-' . $offset . ' days');
        $end = $start->modify('+' . (count($days) - 1) . ' days');
        return [[$start->format('Y-m-d'), $end->format('Y-m-d')]];
    }
    $periods = $rule['when'] === 'dates' ? [$rule['period']] : array_filter(
        $holidays, static fn(array $h): bool => in_array($h['id'], $rule['holiday_ids'], true));
    $blocks = [];
    foreach ($periods as $period) {
        if (llama_pricing_in_period($period, $night)) {
            $blocks[] = llama_reservation_period_occurrence($period, $night);
        }
    }
    return $blocks;
}

/** Check a single resolved trigger against the checkout-exclusive stay.
 * Return human-readable missing block dates without internal rule selectors. */
function llama_reservation_missing_blocks(array $active, array $holidays, string $night,
    string $arrival, string $departure): array
{
    $missing = [];
    foreach ($active as $rule) {
        foreach (llama_reservation_required_blocks($rule, $holidays, $night) as [$first, $last]) {
            if ($arrival > $first || $departure <= $last) {
                $key = $rule['id'] . ':' . $first . ':' . $last;
                $missing[$key] = $rule['name'] . ': nights ' . $first . ' through ' . $last . ' must be reserved together.';
            }
        }
    }
    return $missing;
}
