<?php

declare(strict_types=1);

/**
 * Central Llama Scout branding assets.
 *
 * Change logo filenames here, not in individual page templates.
 * Both images are served from the public site's /images directory.
 */
function llama_brand_logo_url(): string
{
    // Single-image fallback for emails and existing templates.
    return 'https://llamascout.com/images/brand/keyline-full-logo-white.png';
}

function llama_brand_logo_dark_url(): string
{
    // Dark lettering, intended for light backgrounds.
    return 'https://llamascout.com/images/brand/keyline-full-logo-green.png';
}

function llama_brand_logo_light_url(): string
{
    // White lettering, intended for dark backgrounds.
    return 'https://llamascout.com/images/brand/keyline-full-logo-white.png';
}

/** Preserve scheduled seasonal artwork; use the canonical outlined mark by default. */
function llama_header_pin_asset_url(string $siteUrl, string $pin): string
{
    $siteUrl = rtrim($siteUrl, '/');
    if ($pin === 'original' || !array_key_exists($pin, llama_header_pin_options())) {
        return $siteUrl . '/images/brand/keyline-primary-pin.svg';
    }
    return $siteUrl . '/images/header-pins/' . $pin . '.webp';
}

const LLAMA_HEADER_PIN_SETTING = 'public_header_pin_schedule';
const LLAMA_HEADER_PIN_TIMEZONE = 'America/Denver';
const LLAMA_HEADER_PIN_MAX_WINDOWS = 24;

function llama_header_pin_options(): array
{
    return [
        'original' => 'Original',
        'celebration' => 'Celebration',
        'launch-day' => 'Launch Day',
        'autism-month' => 'Autism Acceptance Month',
        'autism-infinity' => 'Autism Infinity',
        'breast-cancer' => 'Breast Cancer',
        'dark-sky' => 'Dark Sky',
        'earth-day' => 'Earth Day',
        'fall-autumn' => 'Fall Autumn',
        'halloween' => 'Halloween',
        'independence-day' => 'Independence Day',
        'indigenous-peoples-day' => 'Indigenous Peoples’ Day',
        'juneteenth-freedom' => 'Juneteenth Freedom',
        'memorial-day' => 'Memorial Day',
        'national-llama-day' => 'National Llama Day',
        'national-park-week' => 'National Park Week',
        'national-trails' => 'National Trails Day',
        '2027-festive' => 'New Year 2027',
        'overlanding' => 'Overlanding',
        'progress-pride' => 'Progress Pride',
        'public-lands-day' => 'Public Lands Day',
        'santa-hat' => 'Santa Hat',
        'springtime-floral' => 'Springtime Floral',
        'valentines-hearts' => 'Valentine’s Hearts',
    ];
}

function llama_header_pin_utc(string $input): ?int
{
    if ($input === '') {
        return null;
    }

    $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $input, new DateTimeZone('UTC'));
    if (!$time || $time->format('Y-m-d\TH:i') !== $input) {
        throw new InvalidArgumentException('Enter a valid UTC date and time.');
    }

    return $time->getTimestamp();
}

function llama_header_pin_selection(string $pin, string $start, string $end): array
{
    if (!array_key_exists($pin, llama_header_pin_options())) {
        throw new InvalidArgumentException('Choose a listed header pin.');
    }

    if ($pin === 'original') {
        return ['pin' => 'original', 'start' => '', 'end' => ''];
    }

    $start = trim($start);
    $end = trim($end);
    $startAt = llama_header_pin_utc($start);
    $endAt = llama_header_pin_utc($end);
    if ($startAt !== null && $endAt !== null && $endAt <= $startAt) {
        throw new InvalidArgumentException('The end must be after the start.');
    }

    return ['pin' => $pin, 'start' => $start, 'end' => $end];
}

function llama_header_pin_normalize_windows(array $rows): array
{
    if (!array_is_list($rows) || count($rows) > LLAMA_HEADER_PIN_MAX_WINDOWS) {
        throw new InvalidArgumentException('Save no more than 24 header pin windows.');
    }
    $windows = [];
    foreach ($rows as $row) {
        if (!is_array($row) || !is_string($row['pin'] ?? null)
            || !is_string($row['start'] ?? null) || !is_string($row['end'] ?? null)) {
            throw new InvalidArgumentException('A saved header pin window is invalid.');
        }
        $window = llama_header_pin_selection($row['pin'], $row['start'], $row['end']);
        if ($window['pin'] !== 'original') {
            $windows[] = $window;
        }
    }

    usort($windows, static fn (array $a, array $b): int => strcmp($a['start'], $b['start']));
    $previous = null;
    foreach ($windows as $window) {
        if ($previous !== null && ($previous['end'] === ''
            || $window['start'] === '' || $window['start'] < $previous['end'])) {
            throw new InvalidArgumentException(
                'Pin windows cannot overlap. An ending time can match the next starting time.'
            );
        }
        $previous = $window;
    }

    return $windows;
}

function llama_header_pin_decode(?string $state): array
{
    $decoded = json_decode($state ?? '', true);
    if (!is_array($decoded)) {
        return [];
    }

    try {
        // Read the live single-window setting as one UTC window without modifying it.
        $rows = array_key_exists('windows', $decoded) ? $decoded['windows'] : [$decoded];
        return is_array($rows) ? llama_header_pin_normalize_windows($rows) : [];
    } catch (InvalidArgumentException) {
        return [];
    }
}

function llama_header_pin_as_local(string $utc): string
{
    $timestamp = llama_header_pin_utc($utc);
    return $timestamp === null ? '' : (new DateTimeImmutable('@' . $timestamp))
        ->setTimezone(new DateTimeZone(LLAMA_HEADER_PIN_TIMEZONE))
        ->format('Y-m-d\TH:i');
}

function llama_header_pin_local_as_utc(string $local, string $unchangedUtc = ''): string
{
    $local = trim($local);
    if ($local === '') {
        return '';
    }
    if ($unchangedUtc !== '' && $local === llama_header_pin_as_local($unchangedUtc)) {
        return $unchangedUtc;
    }

    try {
        $naive = llama_header_pin_utc($local);
    } catch (InvalidArgumentException) {
        throw new InvalidArgumentException('Enter a valid Mountain date and time.');
    }
    $zone = new DateTimeZone(LLAMA_HEADER_PIN_TIMEZONE);
    $matches = [];
    foreach ($zone->getTransitions($naive - 86400, $naive + 86400) as $transition) {
        $candidate = $naive - $transition['offset'];
        if ((new DateTimeImmutable('@' . $candidate))->setTimezone($zone)->format('Y-m-d\TH:i') === $local) {
            $matches[$candidate] = true;
        }
    }
    if (count($matches) !== 1) {
        throw new InvalidArgumentException('That Mountain time is skipped or repeated for daylight saving. Choose another time.');
    }

    return gmdate('Y-m-d\TH:i', array_key_first($matches));
}

function llama_active_header_pin(?string $state, ?int $now = null): string
{
    $now ??= time();
    foreach (llama_header_pin_decode($state) as $selection) {
        $start = llama_header_pin_utc($selection['start']);
        $end = llama_header_pin_utc($selection['end']);
        if (($start === null || $now >= $start) && ($end === null || $now < $end)) {
            return $selection['pin'];
        }
    }
    return 'original';
}
