<?php
declare(strict_types=1);

/** Shared vocabulary; profile preferences and historical visit answers are distinct. */
function llama_camping_setup_options(): array
{
    return [
        'tent' => 'Tent',
        'motorhome' => 'Motorhome',
        'trailer' => 'Trailer',
        'truck_camper' => 'Truck Camper',
        'car_camping' => 'Car Camping',
        'hammock' => 'Hammock',
    ];
}

function llama_camping_setup_validate(mixed $raw): array
{
    $options = llama_camping_setup_options();
    if (!is_array($raw) || !array_is_list($raw) || count($raw) > count($options)) {
        throw new InvalidArgumentException('Choose available camping setups.');
    }
    foreach ($raw as $key) {
        if (!is_string($key) || !array_key_exists($key, $options)) {
            throw new InvalidArgumentException('Choose available camping setups.');
        }
    }
    return array_values(array_intersect(array_keys($options), $raw));
}

function llama_camping_setup_decode(mixed $json): array
{
    if (!is_string($json) || $json === '') return [];
    try {
        return llama_camping_setup_validate(json_decode($json,true,16,JSON_THROW_ON_ERROR));
    } catch (JsonException | InvalidArgumentException $e) {
        return [];
    }
}

/** Only intentionally shared profile preferences are eligible for public display. */
function llama_public_camping_setup_labels(array $profile): array
{
    if (empty($profile['is_public'])) return [];
    return array_values(array_intersect_key(llama_camping_setup_options(),
        array_fill_keys(llama_camping_setup_decode($profile['camping_setups'] ?? null), true)));
}
