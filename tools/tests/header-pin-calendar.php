<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/header-pin-calendar.php';

function calendar_assert(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function calendar_days(array $weeks): array {
    $days = [];
    foreach ($weeks as $week) foreach ($week['segments'] as $s) {
        for ($col = $s['column'] - 1; $col < $s['column'] - 1 + $s['span']; $col++) {
            $days[$s['index']][] = $week['days'][$col]->format('j');
        }
    }
    return $days;
}
$month = llama_header_pin_calendar_month('2027-12');
$windows = [
    ['pin'=>'santa','start'=>'2027-12-21T07:00','end'=>'2027-12-26T07:00'],
    ['pin'=>'next','start'=>'2027-12-26T07:00','end'=>'2028-01-01T07:00'],
];
$days = calendar_days(llama_header_pin_calendar_weeks($month, $windows));
calendar_assert($days[0] === ['21','22','23','24','25'], 'Midnight end must exclude Dec 26');
calendar_assert($days[1] === ['26','27','28','29','30','31'], 'Second window must start Dec 26');
$windows[0]['end'] = '2027-12-26T13:00'; $windows[1]['start'] = '2027-12-26T13:00';
$week = llama_header_pin_calendar_weeks($month, $windows)[4];
calendar_assert(count($week['segments']) === 2 && $week['segments'][0]['row'] !== $week['segments'][1]['row'], 'Same-day transition must stack');
$dst = [['pin'=>'spring','start'=>'2027-03-14T07:00','end'=>'2027-03-15T06:00']];
$days = calendar_days(llama_header_pin_calendar_weeks(llama_header_pin_calendar_month('2027-03'), $dst));
calendar_assert($days[0] === ['14'], 'DST day must have correct bounds');
$open = [['pin'=>'open','start'=>'','end'=>'2027-12-02T07:00']];
$days = calendar_days(llama_header_pin_calendar_weeks($month, $open));
calendar_assert($days[0] === ['1'], 'Unbounded start clipped to current month');
calendar_assert(llama_header_pin_calendar_date_utc('2027-03-14') === '2027-03-14T07:00', 'Start at local midnight');
calendar_assert(llama_header_pin_calendar_date_utc('2027-03-14', true) === '2027-03-15T06:00', 'Last day included across daylight saving');
calendar_assert(llama_header_pin_calendar_date_value('2027-03-15T06:00', true) === '2027-03-14', 'Midnight end shown as previous day');
calendar_assert(llama_header_pin_calendar_date_utc('2027-12-21', false, '2027-12-21T22:57') === '2027-12-21T22:57', 'Preserve unchanged legacy boundary');
try {
    llama_header_pin_calendar_date_utc('2027-02-30');
    throw new RuntimeException('Invalid dates must be rejected');
} catch (InvalidArgumentException $expected) {}
echo "Header pin calendar tests passed\n";
