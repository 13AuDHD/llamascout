<?php

declare(strict_types=1);

require_once __DIR__ . '/branding.php';

/** Monthly calendar dates and interval segments in the scheduling timezone. */
function llama_header_pin_calendar_month(string $requested, ?DateTimeImmutable $now = null): DateTimeImmutable
{
    $zone = new DateTimeZone(LLAMA_HEADER_PIN_TIMEZONE);
    $now = ($now ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
    if (preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $requested) && (int) substr($requested, 0, 4) >= 1970 && (int) substr($requested, 0, 4) <= 9998) {
        $month = DateTimeImmutable::createFromFormat('!Y-m', $requested, $zone);
        if ($month !== false) {
            return $month;
        }
    }
    return $now->modify('first day of this month')->setTime(0, 0);
}

/** Clip half-open UTC windows to local calendar days; stack same-day transitions. */
function llama_header_pin_calendar_weeks(DateTimeImmutable $month, array $windows): array
{
    $nextMonth = $month->modify('first day of next month');
    $first = $month->modify('-' . $month->format('w') . ' days');
    $weeks = [];
    for ($week = $first; $week < $nextMonth; $week = $week->modify('+7 days')) {
        $days = [];
        for ($column = 0; $column < 7; $column++) {
            $day = $week->modify('+' . $column . ' days');
            $days[] = $day >= $month && $day < $nextMonth ? $day : null;
        }
        $segments = [];
        $laneEnds = [];
        foreach ($windows as $index => $window) {
            $start = llama_header_pin_utc($window['start']);
            $end = llama_header_pin_utc($window['end']);
            $columns = [];
            foreach ($days as $column => $day) {
                if ($day !== null
                    && ($start === null || $start < $day->modify('+1 day')->getTimestamp())
                    && ($end === null || $end > $day->getTimestamp())) {
                    $columns[] = $column;
                }
            }
            if (!$columns) {
                continue;
            }
            $from = $columns[0];
            $through = $columns[count($columns) - 1];
            $lane = 0;
            while (isset($laneEnds[$lane]) && $laneEnds[$lane] >= $from) {
                $lane++;
            }
            $laneEnds[$lane] = $through;
            $segments[] = ['index' => $index, 'column' => $from + 1, 'span' => $through - $from + 1, 'row' => $lane + 1];
        }
        $weeks[] = ['days' => $days, 'segments' => $segments];
    }
    return $weeks;
}

/** The end date shown to the owner is the final displayed calendar day. */
function llama_header_pin_calendar_date_value(string $utc, bool $lastDay = false): string
{
    $local = llama_header_pin_as_local($utc);
    if ($local === '') {
        return '';
    }
    $date = new DateTimeImmutable($local, new DateTimeZone(LLAMA_HEADER_PIN_TIMEZONE));
    if ($lastDay && $date->format('H:i') === '00:00') {
        $date = $date->modify('-1 day');
    }
    return $date->format('Y-m-d');
}

function llama_header_pin_calendar_date_utc(string $input, bool $lastDay = false, string $unchangedUtc = ''): string
{
    $input = trim($input);
    if ($input === '') {
        return '';
    }
    $zone = new DateTimeZone(LLAMA_HEADER_PIN_TIMEZONE);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $input, $zone);
    if (!$date || $date->format('Y-m-d') !== $input) {
        throw new InvalidArgumentException('Choose a valid calendar date.');
    }
    if ($unchangedUtc !== '' && $input === llama_header_pin_calendar_date_value($unchangedUtc, $lastDay)) {
        return $unchangedUtc;
    }
    if ($lastDay) {
        $date = $date->modify('+1 day');
    }
    return llama_header_pin_local_as_utc($date->format('Y-m-d') . 'T00:00');
}
