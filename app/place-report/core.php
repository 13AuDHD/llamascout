<?php

declare(strict_types=1);

/* Core tokens and configurable form requirements. */

function llama_place_report_unknown_token(): string
{
    return '__LLAMA_UNKNOWN__';
}

function llama_place_report_unanswered_token(): string
{
    return '__LLAMA_UNANSWERED__';
}

function llama_place_report_requirement_int(
    string $settingKey,
    int $default,
    int $minimum = 0,
    int $maximum = 10000
): int {
    static $cache = [];

    $minimum = max(0, $minimum);
    $maximum = max($minimum, $maximum);
    $default = max($minimum, min($maximum, $default));

    if (array_key_exists($settingKey, $cache)) {
        return $cache[$settingKey];
    }

    $value = null;

    /*
     * place-report.php is also loaded by CLI/tests before the full
     * application bootstrap in some workflows. In those contexts,
     * retain the canonical default instead of requiring a database.
     */
    if (function_exists('db')) {
        try {
            $statement = db()->prepare(
                'SELECT setting_value
                 FROM site_settings
                 WHERE setting_key = ?
                 LIMIT 1'
            );

            $statement->execute([$settingKey]);

            $stored = $statement->fetchColumn();

            if (
                $stored !== false
                && is_numeric($stored)
            ) {
                $value = (int) $stored;
            }
        } catch (Throwable) {
            $value = null;
        }
    }

    if ($value === null) {
        $value = $default;
    }

    $cache[$settingKey] =
        max(
            $minimum,
            min(
                $maximum,
                $value
            )
        );

    return $cache[$settingKey];
}

function llama_place_report_form_requirements(): array
{
    return [
        'description_min_characters' =>
            llama_place_report_requirement_int(
                'place_report_description_min_characters',
                1500
            ),

        'access_summary_min_characters' =>
            llama_place_report_requirement_int(
                'place_report_access_summary_min_characters',
                1500
            ),

        'sensory_summary_min_characters' =>
            llama_place_report_requirement_int(
                'place_report_sensory_summary_min_characters',
                1500
            ),
    ];
}


/**
 * The migration completion marker is the single cutover switch.
 * No request can opt into the new interpretation by sending a form value.
 * Legacy remains the default until the database migration has succeeded.
 */
function llama_place_report_rating_scale_version(): int
{
    return llama_place_report_requirement_int('place_report_rating_scale_version', 1, 1, 2);
}

function llama_place_report_rating_min(): int
{
    return llama_place_report_rating_scale_version() === 2 ? 0 : 1;
}

/** Unversioned forms and drafts predate cutover. Never reinterpret old 1. */
function llama_place_report_rating_version_matches(array $input): bool
{
    $version = array_key_exists('_rating_scale_version', $input)
        ? $input['_rating_scale_version'] : '1';
    return $version === (string) llama_place_report_rating_scale_version()
        || $version === llama_place_report_rating_scale_version();
}

function llama_place_report_rating_version_message(): string
{
    return 'The rating scale changed. Nothing was saved. Open a fresh form and review your answers before submitting. Saved drafts must be migrated before reopening.';
}

/** Do not re-render a stale POST with a new version, which would bypass the guard. */
function llama_place_report_require_rating_version_page(array $input): void
{
    if (!llama_place_report_rating_version_matches($input)) {
        http_response_code(409);
        header('Cache-Control: no-store');
        header('Content-Type: text/plain; charset=UTF-8');
        exit(llama_place_report_rating_version_message());
    }
}

function llama_place_report_rating_values(): array
{
    return array_map('strval', range(llama_place_report_rating_min(), 5));
}

/** Endpoints describe the direction of each individual question, not
 * universally good/bad. Zero is silence for noise and absence for privacy. */
function llama_place_report_rating_metadata(array $field, ?int $minimum = null): array
{
    $field['rating_min'] = $minimum ?? llama_place_report_rating_min();
    $field['rating_max'] = 5;
    if ($field['rating_min'] === 0) {
        $key = (string) ($field['key'] ?? '');
        $zeroLabels = [
            'connectivity_overall'=>'No service', 'connectivity_att'=>'No service',
            'connectivity_verizon'=>'No service', 'connectivity_t_mobile'=>'No service',
            'connectivity_other_cell'=>'No service', 'connectivity_satellite'=>'No service',
            'site_wifi_rating'=>'No signal',
            'daytime_noise'=>'Silent', 'nighttime_noise'=>'Silent',
            'daytime_social_interaction'=>'None', 'nighttime_social_interaction'=>'None',
            'daytime_light_pollution'=>'No natural light', 'nighttime_light_pollution'=>'Dark',
            'sand_depth'=>'None', 'water_crossing_depth'=>'None', 'downed_tree_severity'=>'None',
            'mud_risk'=>'None', 'facility_cleanliness'=>'Extremely dirty',
            'facility_condition'=>'Extremely poor', 'facility_shower_pressure'=>'No pressure',
            'facility_lighting'=>'No light', 'facility_restroom_privacy'=>'None',
            'facility_restroom_ventilation'=>'None', 'area_night_lighting'=>'None',
            'area_shade'=>'None', 'area_maneuvering_difficulty'=>'No difficulty',
        ];
        $field['low'] = $zeroLabels[$key] ?? match ($field['low'] ?? 'Poor') {
            'Low', 'Very low' => 'None',
            'Poor' => 'Extremely poor',
            default => $field['low'] ?? 'Extremely poor',
        };
        if ($key === 'connectivity_overall') {
            $field['help'] = 'Calculated from reported AT&T, T-Mobile and Verizon ratings on this Site. A result of 0/5 displays NO cell service; a positive result of 1/5 or below displays Limited Cell Service.';
        } elseif ($key === 'site_wifi_rating') {
            $field['help'] = 'Rate WiFi at this specific Site. 0 means no signal; 1 means very poor or intermittent service.';
        } elseif (in_array($key, ['facility_condition','facility_cleanliness'], true)) {
            $field['help'] = 'Rate from 0 (' . strtolower($field['low']) . ') to 5 (excellent). Skip if not assessed.';
        }
    }
    $field['low'] ??= 'Poor';
    $field['high'] ??= 'Excellent';
    return $field;
}

function llama_place_report_rating_options(array $field): array
{
    $field = llama_place_report_rating_metadata($field);
    $options = [];
    foreach (llama_place_report_rating_values() as $value) {
        $number = (int) $value;
        $options[$value] = $value . ($number === $field['rating_min']
            ? ' · ' . $field['low'] : ($number === 5 ? ' · ' . $field['high'] : ''));
    }
    return $options;
}
