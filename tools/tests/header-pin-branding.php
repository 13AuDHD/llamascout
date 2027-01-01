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
if (count($pins) !== 24 || !in_array('santa-hat', $pins, true) || !in_array('memorial-day', $pins, true)) {
    throw new RuntimeException('Expected all 24 header pins, including Santa Hat and Memorial Day.');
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

// The pin uses a square contain-fit frame; the split wordmark uses its natural aspect ratio.
$css = file_get_contents(dirname(__DIR__, 2) . '/css/site.css');
if (!preg_match('/\.site-header-pin\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*(\d+)fr\)\s*minmax\(0,\s*(\d+)fr\)/s', $css, $columns)) {
    throw new RuntimeException('Could not determine the split header logo column widths.');
}
$brandRoot = dirname(__DIR__, 2) . '/images/brand/';
foreach (['keyline-primary-pin.svg', 'keyline-wordmark-green.svg', 'keyline-wordmark-white.svg'] as $asset) {
    if (!is_file($brandRoot . $asset)) {
        throw new RuntimeException("Missing canonical keyline asset $asset.");
    }
}
$pinSvg = file_get_contents($brandRoot . 'keyline-primary-pin.svg');
if (!str_contains($pinSvg, 'stroke="#FFFFFF"') || !str_contains($pinSvg, 'fill="#0A3D25"')
    || !preg_match('/viewBox="[-\d.]+ [-\d.]+ (\d+) (\d+)"/', $pinSvg, $pinView) || $pinView[1] !== $pinView[2]) {
    throw new RuntimeException('Default pin must use square Forest vector artwork with a white keyline.');
}
$wordmark = file_get_contents($brandRoot . 'keyline-wordmark-green.svg');
if (!preg_match('/viewBox="[-\d.]+ [-\d.]+ (\d+) (\d+)"/', $wordmark, $wordmarkView)) {
    throw new RuntimeException('Could not determine canonical wordmark dimensions.');
}
$wordmarkHeight = (int) $columns[2] * (int) $wordmarkView[2] / (int) $wordmarkView[1];
$base = 'https://llamascout.com';
if (llama_header_pin_asset_url($base, 'original') !== $base . '/images/brand/keyline-primary-pin.svg'
    || llama_header_pin_asset_url($base, 'invalid') !== $base . '/images/brand/keyline-primary-pin.svg') {
    throw new RuntimeException('Default header pin must use the canonical outlined primary SVG.');
}
foreach ($pins as $pin) {
    if ($pin !== 'original' && llama_header_pin_asset_url($base, $pin) !== $base . '/images/header-pins/' . $pin . '.webp') {
        throw new RuntimeException("Scheduled asset changed for $pin.");
    }
}
foreach ($pins as $pin) {
    $dimensions = getimagesize(dirname(__DIR__, 2) . '/images/header-pins/' . $pin . '.webp');
    if ($dimensions === false) {
        throw new RuntimeException("Could not read header pin dimensions for $pin.");
    }
    [$width, $height] = $dimensions;
    $pinHeight = (int) $columns[1] * min(1, $height / $width);
    if ($pinHeight / $wordmarkHeight < 0.98 || $pinHeight / $wordmarkHeight > 1.10) {
        throw new RuntimeException("Header pin $pin does not approximately match the wordmark height.");
    }
}

$header = file_get_contents(dirname(__DIR__, 2) . '/partials/header.php');
if (substr_count($header, 'class="site-header-pin"') !== 1
    || !str_contains($header, 'llama_header_pin_asset_url($siteUrl, $activeHeaderPin)')
    || !str_contains($header, '/images/brand/keyline-wordmark-green.svg')
    || !str_contains($header, '/images/brand/keyline-wordmark-white.svg')
    || str_contains($header, 'llama_brand_logo_dark_url()')) {
    throw new RuntimeException('The public header must use the same split wordmark for every pin.');
}

$adminHeader = file_get_contents(dirname(__DIR__, 2) . '/admin/_header.php');
$adminCss = file_get_contents(dirname(__DIR__, 2) . '/css/admin/core.css');
if (!str_contains($adminHeader, 'llama_active_header_pin(llama_site_setting(db(), LLAMA_HEADER_PIN_SETTING))')
    || !str_contains($adminHeader, 'llama_header_pin_asset_url($siteUrl, $adminActiveHeaderPin)')
    || !str_contains($adminHeader, '/images/brand/keyline-wordmark-green.svg')
    || !str_contains($adminHeader, '/images/brand/keyline-wordmark-white.svg')
    || !str_contains($adminHeader, 'class="admin-dashboard-pin"')
    || substr_count($adminHeader, 'moderation_e($adminActiveHeaderPinUrl)') !== 2
    || str_contains($adminHeader, 'llama_brand_logo_dark_url()')
    || !str_contains($adminCss, '.admin-dashboard-heading')
    || !str_contains($adminCss, '.admin-brand .site-header-pin')) {
    throw new RuntimeException('Admin sidebar and mobile dashboard must share the scheduled public pin.');
}

$santa = llama_header_pin_selection('santa-hat', '2026-12-21T22:57', '2026-12-28T07:00');
$legacyJson = json_encode($santa, JSON_THROW_ON_ERROR);
$boundary = llama_header_pin_utc('2026-12-28T07:00');
expect_pin('santa-hat', $legacyJson, $boundary - 1);
if (llama_header_pin_decode($legacyJson) !== [$santa]
    || llama_header_pin_as_local($santa['start']) !== '2026-12-21T15:57'
    || llama_header_pin_as_local($santa['end']) !== '2026-12-28T00:00'
    || llama_header_pin_local_as_utc('2026-12-28T00:00') !== '2026-12-28T07:00'
    || llama_header_pin_local_as_utc('2027-07-01T00:00') !== '2027-07-01T06:00') {
    throw new RuntimeException('The legacy Santa window, or its Mountain display, shifted.');
}
$newYear = llama_header_pin_selection('2027-festive', llama_header_pin_local_as_utc('2026-12-28T00:00'), llama_header_pin_local_as_utc('2027-01-01T00:00'));
$queue = llama_header_pin_normalize_windows([$newYear, ...llama_header_pin_decode($legacyJson)]);
if ($queue !== [$santa, $newYear]) {
    throw new RuntimeException('The queue did not preserve and sort the two windows.');
}
$queueJson = json_encode(['windows' => $queue], JSON_THROW_ON_ERROR);
expect_pin('santa-hat', $queueJson, $boundary - 1);
expect_pin('2027-festive', $queueJson, $boundary);
expect_pin('original', $queueJson, llama_header_pin_utc('2027-01-01T07:00'));

foreach (['2026-03-08T02:30', '2026-11-01T01:30'] as $dst) {
    try {
        llama_header_pin_local_as_utc($dst);
        throw new RuntimeException('An ambiguous or skipped local time was accepted.');
    } catch (InvalidArgumentException) {
        // Expected.
    }
}
if (llama_header_pin_local_as_utc('2026-11-01T01:30', '2026-11-01T08:30') !== '2026-11-01T08:30') {
    throw new RuntimeException('A stored UTC time in the repeated hour moved.');
}

try {
    llama_header_pin_normalize_windows([$santa, llama_header_pin_selection('2027-festive', '2026-12-28T06:59', '')]);
    throw new RuntimeException('Overlapping schedule windows were accepted.');
} catch (InvalidArgumentException) {
    // Expected.
}

echo "PASS: header pins, legacy window, Mountain time, schedule handoff and assets.\n";
