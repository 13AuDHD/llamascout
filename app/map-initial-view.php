<?php

declare(strict_types=1);

/**
 * Cloudflare's visitor-location headers describe an approximate IP location,
 * not GPS. Only use them as an untrusted display hint, never for access checks.
 * Round to a regional estimate and never store IP addresses or location server-side.
 */
function llama_approximate_map_location(array $server): ?array
{
    if (empty($server['HTTP_CF_RAY'])) {
        return null;
    }
    $lat = $server['HTTP_CF_IPLATITUDE'] ?? null;
    $lng = $server['HTTP_CF_IPLONGITUDE'] ?? null;
    if (!is_string($lat) || !is_string($lng) || !is_numeric($lat) || !is_numeric($lng)) {
        return null;
    }
    $lat = (float) $lat;
    $lng = (float) $lng;
    if (!is_finite($lat) || !is_finite($lng) || abs($lat) > 85.05 || abs($lng) > 180 || ($lat === 0.0 && $lng === 0.0)) {
        return null;
    }
    return ['lat' => min(85.05, max(-85.05, round($lat, 1))), 'lng' => round($lng, 1)];
}
