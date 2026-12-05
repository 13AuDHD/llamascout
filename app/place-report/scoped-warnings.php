<?php

declare(strict_types=1);


/**
 * Flatten published Scout Report data to field-key values while preserving
 * explicit Unknown answers. This is the input shape used by scoped answers.
 */
/**
 * Build nested Scout Report data from a flat effective answer set.
 *
 * Scoped answers are stored by field key, while the shared warning engine
 * reads the normal nested Scout Report structure. This adapter is the only
 * bridge needed between those two representations; warning rules themselves
 * remain in llama_place_report_quick_warnings().
 */
function llama_scoped_report_data_from_values(array $values): array
{
    $definitions =
        llama_place_report_fields();

    $data = [
        'details' => [],
        'amenities' => [],
        'connectivity' => [],
        'sensory' => [
            'daytime' => [],
            'nighttime' => [],
            'details' => [],
        ],
        'rules' => [],
        'experience' => [],
        'photos' => [],
    ];

    $unknownFields = [];
    $unknownToken =
        llama_place_report_unknown_token();

    foreach (
        $values
        as $fieldKey => $value
    ) {
        $fieldKey =
            (string) $fieldKey;

        $field =
            $definitions[$fieldKey]
            ?? null;

        if (!is_array($field)) {
            continue;
        }

        if ($value === $unknownToken) {
            $unknownFields[] =
                $fieldKey;

            continue;
        }

        llama_place_report_set_path(
            $data,
            (string) (
                $field['storage']
                ?? ''
            ),
            $value
        );
    }

    $data['_answer_state'] =
        array_values(
            array_unique(
                $unknownFields
            )
        );

    return $data;
}

/**
 * Run the shared Quick-warning rules against effective Place/Area/Site values.
 */
function llama_scoped_report_quick_warnings(array $values, ?string $verifiedPlaceType = null, ?float $calculatedCellRating = null): array
{
    // Production callers have a verified parent type even if a legacy or
    // seasonal answer projection omits it or carries a stale type value.
    if ($verifiedPlaceType !== null) { $values['type'] = $verifiedPlaceType; }
    return llama_place_report_quick_warnings(
        llama_scoped_report_data_from_values(
            $values
        ),
        $calculatedCellRating
    );
}
