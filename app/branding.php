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
    return 'https://llamascout.com/images/logo-lt.png';
}

function llama_brand_logo_dark_url(): string
{
    // Dark lettering, intended for light backgrounds.
    return 'https://llamascout.com/images/logo-dk.png';
}

function llama_brand_logo_light_url(): string
{
    // White lettering, intended for dark backgrounds.
    return 'https://llamascout.com/images/logo-lt.png';
}

const LLAMA_HEADER_PIN_SETTING = 'public_header_pin_schedule';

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

function llama_header_pin_decode(?string $state): array
{
    $original = ['pin' => 'original', 'start' => '', 'end' => ''];
    $decoded = json_decode($state ?? '', true);
    if (!is_array($decoded) || !is_string($decoded['pin'] ?? null)
        || !is_string($decoded['start'] ?? null) || !is_string($decoded['end'] ?? null)) {
        return $original;
    }

    try {
        return llama_header_pin_selection($decoded['pin'], $decoded['start'], $decoded['end']);
    } catch (InvalidArgumentException) {
        return $original;
    }
}

function llama_active_header_pin(?string $state, ?int $now = null): string
{
    $selection = llama_header_pin_decode($state);
    $now ??= time();
    $start = llama_header_pin_utc($selection['start']);
    $end = llama_header_pin_utc($selection['end']);

    return ($start === null || $now >= $start) && ($end === null || $now < $end)
        ? $selection['pin'] : 'original';
}
