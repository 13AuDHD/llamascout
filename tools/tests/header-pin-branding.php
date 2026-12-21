<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/branding.php';

function expect_pin(string $expected, ?string $state, int $now): void
{
    $actual = llama_active_header_pin($state, $now);
    if ($actual !== $expected) {
        throw new RuntimeException("Expected $expected, got $actual");
    }
}

$start = '2026-12-25T12:00';
$end = '2026-12-25T13:00';
$startAt = llama_header_pin_utc($start);
$endAt = llama_header_pin_utc($end);
$state = json_encode(llama_header_pin_selection('celebration', $start, $end), JSON_THROW_ON_ERROR);
expect_pin('original', $state, $startAt - 1);
expect_pin('celebration', $state, $startAt);
expect_pin('celebration', $state, $endAt - 1);
expect_pin('original', $state, $endAt);
expect_pin('original', null, $startAt);
expect_pin('original', '{"pin":"../../invalid","start":"","end":""}', $startAt);
expect_pin('original', '{"pin":"launch-day","start":"invalid","end":""}', $startAt);
expect_pin('launch-day', '{"pin":"launch-day","start":"","end":""}', $startAt);

foreach ([['2026-02-30T12:00', ''], [$end, $start]] as [$from, $to]) {
    try {
        llama_header_pin_selection('celebration', $from, $to);
        throw new RuntimeException('Invalid schedule was accepted.');
    } catch (InvalidArgumentException) {
        // Expected.
    }
}

$pins = array_keys(llama_header_pin_options());
if (count($pins) !== 23 || !in_array('santa-hat', $pins, true)) {
    throw new RuntimeException('Expected all 23 header pins, including Santa Hat.');
}
foreach ($pins as $pin) {
    $selection = json_encode(llama_header_pin_selection($pin, '', ''), JSON_THROW_ON_ERROR);
    expect_pin($pin, $selection, $startAt);
}
$assets = array_merge(array_map(static fn (string $pin): string => $pin . '.webp', $pins), [
    'wordmark-green.svg', 'wordmark-white.svg',
]);
foreach ($assets as $asset) {
    if (!is_file(dirname(__DIR__, 2) . '/images/header-pins/' . $asset)) {
        throw new RuntimeException("Missing header asset $asset.");
    }
}

$header = file_get_contents(dirname(__DIR__, 2) . '/partials/header.php');
if (substr_count($header, 'class="site-header-pin"') !== 1
    || !str_contains($header, '/images/header-pins/wordmark-green.svg')
    || !str_contains($header, '/images/header-pins/wordmark-white.svg')
    || str_contains($header, 'llama_brand_logo_dark_url()')) {
    throw new RuntimeException('The public header must use the same split wordmark for every pin.');
}

echo "PASS: header pin window, defaults, validation and assets.\n";
