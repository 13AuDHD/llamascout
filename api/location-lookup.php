<?php

declare(strict_types=1);

require_once
    dirname(__DIR__)
    . '/app/bootstrap.php';

require_once
    dirname(__DIR__)
    . '/app/geography.php';

require_once
    dirname(__DIR__)
    . '/app/pad-us-location.php';


require_once dirname(__DIR__) . '/app/location-engine.php';

header(
    'Content-Type: application/json; charset=UTF-8'
);

header(
    'Cache-Control: no-store, max-age=0'
);


$latRaw =
    trim(
        (string) (
            $_GET['lat']
            ?? ''
        )
    );

$lngRaw =
    trim(
        (string) (
            $_GET['lng']
            ?? ''
        )
    );


if (
    $latRaw === ''
    || $lngRaw === ''
    || !is_numeric($latRaw)
    || !is_numeric($lngRaw)
) {
    http_response_code(400);

    echo json_encode([
        'success' => false,
        'message' =>
            'Valid latitude and longitude are required.',
    ]);

    exit;
}


$lat =
    (float) $latRaw;

$lng =
    (float) $lngRaw;


if (
    $lat < -90
    || $lat > 90
    || $lng < -180
    || $lng > 180
) {
    http_response_code(400);

    echo json_encode([
        'success' => false,
        'message' =>
            'Coordinates are outside the valid range.',
    ]);

    exit;
}


if (($_GET['mode'] ?? '') === 'address') {
    require_once dirname(__DIR__) . '/app/address-autocomplete.php';

    try {
        $address = llama_location_resource_address(db(), $lat, $lng);
        echo json_encode(['success' => true, 'address' => $address], JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $exception) {
        llama_log_caught_exception($exception, 'api.resource_address_lookup', [], [RuntimeException::class]);
        http_response_code(503);
        echo json_encode(['success' => false, 'message' => 'Address lookup is temporarily unavailable.']);
    }
    exit;
}

require_once dirname(__DIR__) . '/app/place-location-lookup.php';
echo json_encode(
    llama_place_location_lookup(db(), $lat, $lng, ($_GET['nearest'] ?? '') === '1'),
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
);
