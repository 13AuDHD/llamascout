<?php

declare(strict_types=1);

/* Answer state, parsing, completion, validation, persistence, and publishing. */

function llama_place_report_quick_warnings(array $data, ?float $calculatedCellRating = null): array
{
    $fields = llama_place_report_fields();
    $warnings = [];

    $applicabilityInput =
        llama_place_report_scoring_input_from_data(
            $data
        );

    $state = static function (
        string $key
    ) use (
        $data,
        $applicabilityInput
    ): string {
        if (
            !llama_place_report_question_applicable(
                $applicabilityInput,
                $key
            )
        ) {
            return 'unanswered';
        }

        return llama_place_report_answer_state(
            $data,
            $key
        );
    };

    $value = static function (string $key) use ($data, $fields): mixed {
        $field = $fields[$key] ?? null;

        if (!is_array($field)) {
            return null;
        }

        return llama_place_report_get_path(
            $data,
            (string) $field['storage']
        );
    };

    $isYes = static fn (mixed $raw): bool =>
        in_array($raw, [true, 1, '1'], true);

    $isNo = static fn (mixed $raw): bool =>
        in_array($raw, [false, 0, '0'], true);

    $add = static function (
        string $key,
        string $label,
        string $iconKey
    ) use (&$warnings, $fields): void {
        $warnings[$key] = [
            'label' => $label,
            'icon' => llama_place_report_field_icon(
                $iconKey,
                $fields[$iconKey] ?? []
            ),
        ];
    };

    /*
     * Only the unrounded calculated Site score may generate this warning.
     * Historical manually-entered overall scores are no longer evidence.
     */
    if (
        $calculatedCellRating !== null
        && llama_place_report_question_applicable($applicabilityInput, 'connectivity_overall', true)
        && $calculatedCellRating >= 0
        && $calculatedCellRating <= 1
    ) {
        $add(
            'warning_no_cell_service',
            $calculatedCellRating === 0.0 ? 'NO cell service' : 'Limited Cell Service',
            'warning_no_cell_service'
        );
    }

    /* Safety answers that become warnings when the answer is No. */
    foreach ([
        'felt_safe_daytime' => [
            'Did not feel safe during the day',
            'felt_safe_daytime',
        ],
        'felt_safe_nighttime' => [
            'Did not feel safe overnight',
            'felt_safe_nighttime',
        ],
        'emergency_access' => [
            'No emergency vehicle access',
            'emergency_access',
        ],
    ] as $key => [$label, $iconKey]) {
        if (
            $state($key) === 'answered'
            && $isNo($value($key))
        ) {
            $add(
                $key . '_warning',
                $label,
                $iconKey
            );
        }
    }

    /* Actual hazards that become warnings when the answer is Yes. */
    foreach ([
        'flash_flood_risk' => 'Flash-flood risk',
        'wildfire_risk' => 'Wildfire risk',
        'fall_hazard' => 'Trip/Fall Hazard',
        'cliff_exposure' => 'Cliff exposure',
        'rockfall_risk' => 'Rockfall risk',
        'wildlife_risk' => 'Wildlife risk',
        'traffic_hazard' => 'Traffic hazard',
        'warning_possible_downed_trees' => 'Downed trees possible at the campsite',
        'warning_blind_turn_traffic_nearby' => 'Blind-turn traffic nearby',
    ] as $key => $label) {
        if (
            $state($key) === 'answered'
            && $isYes($value($key))
        ) {
            $add(
                $key,
                $label,
                $key
            );
        }
    }

    return $warnings;
}

function llama_place_report_get_path(array $data, string $path): mixed
{
    $value = $data;

    foreach (explode('.', $path) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return null;
        }

        $value = $value[$part];
    }

    return $value;
}

function llama_place_report_set_path(array &$data, string $path, mixed $value): void
{
    $parts = explode('.', $path);
    $cursor =& $data;

    foreach ($parts as $index => $part) {
        if ($index === count($parts) - 1) {
            $cursor[$part] = $value;
            return;
        }

        if (!isset($cursor[$part]) || !is_array($cursor[$part])) {
            $cursor[$part] = [];
        }
        $cursor =& $cursor[$part];
    }
}

function llama_place_report_unknown_fields(array $data): array
{
    $raw = $data['_answer_state'] ?? [];

    if (!is_array($raw)) {
        return [];
    }

    $unknown = [];

    foreach ($raw as $key => $value) {
        if (is_int($key)) {
            $field = trim((string) $value);

            if ($field !== '') {
                $unknown[$field] = true;
            }

            continue;
        }

        if (
            (string) $value === 'unknown'
            || $value === true
            || $value === 1
        ) {
            $unknown[(string) $key] = true;
        }
    }

    return array_keys($unknown);
}

function llama_place_report_multiselect_values(mixed $value): array
{
    if (is_string($value)) {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return [];
        }

        $decoded = json_decode($trimmed, true);

        if (is_array($decoded)) {
            $value = $decoded;
        } else {
            return [];
        }
    }

    if (!is_array($value)) {
        return [];
    }

    $values = [];

    foreach ($value as $item) {
        if (!is_scalar($item)) {
            continue;
        }

        $item = trim((string) $item);

        if ($item !== '') {
            $values[$item] = true;
        }
    }

    return array_keys($values);
}

function llama_place_report_answer_state(array $data, string $fieldKey): string
{
    if (
        in_array(
            $fieldKey,
            llama_place_report_unknown_fields($data),
            true
        )
    ) {
        return 'unknown';
    }

    $field =
        llama_place_report_fields()[$fieldKey]
        ?? null;

    if (!$field) {
        return 'unanswered';
    }

    $value =
        llama_place_report_get_path(
            $data,
            (string) $field['storage']
        );

    if ((string) $field['type'] === 'checkbox') {
        return $value === null || $value === '' ? 'unanswered' : 'answered';
    }

    if ((string) $field['type'] === 'multiselect') {
        return is_array($value) || (is_string($value) && is_array(json_decode($value, true)))
            ? 'answered' : 'unanswered';
    }

    if ($value === null || $value === '') {
        return 'unanswered';
    }

    return 'answered';
}

function llama_place_report_form_value_from_data(array $data, string $fieldKey): mixed
{
    $field = llama_place_report_fields()[$fieldKey] ?? null;
    if (!$field) { return null; }
    return llama_place_report_answer_form_value($field,
        llama_place_report_get_path($data, (string) $field['storage']),
        llama_place_report_answer_state($data, $fieldKey) === 'unknown');
}

function llama_place_report_form_input_from_data(array $data): array
{
    $input = [];

    foreach (llama_report_questions() as $key => $field) {
        $value =
            llama_place_report_form_value_from_data(
                $data,
                $key
            );

        if ((string) $field['type'] === 'checkbox') {
            if ($value === '1') {
                $input[$key] = '1';
            }

            continue;
        }

        if ((string) $field['type'] === 'multiselect') {
            $input[$key] = $value === llama_place_report_unknown_token() ? $value
                : (is_array($value) ? array_values($value) : []);
            continue;
        }

        if ($value !== null) {
            $input[$key] = (string) $value;
        }
    }

    if (!in_array((string)($input['overnight_camping_allowed']??''),['0','1','2','3'],true)) {
        $default=llama_place_report_overnight_default($input);
        if ($default!==null) $input['overnight_camping_allowed']=$default;
    }
    return $input;
}

function llama_place_report_parse_field(array $field, mixed $raw, array &$unknownFields): mixed
{
    $answer = llama_place_report_parse_answer($field, $raw);
    unset($unknownFields[$field['key']]);
    if ($answer['state'] === 'unknown') {
        $unknownFields[$field['key']] = true;
    }
    return $answer['value'];
}

function llama_place_report_build_data(
    array $input,
    ?array $baseData = null
): array {
    $input = llama_place_report_expand_presence($input);
    $data =
        is_array($baseData)
            ? $baseData
            : [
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

    foreach (llama_report_questions() as $key => $field) {
        $type = (string) $field['type'];
        if (!empty($field['derived'])) { continue; }

        if (!array_key_exists($key, $input)) {
            continue;
        }

        if ($type === 'multiselect' && $input[$key] === []
            && llama_place_report_get_path($data, (string) $field['storage']) === null
            && empty($input['_report_touched'][$key])) { continue; }
        if ($baseData !== null && $input[$key] !== llama_place_report_unknown_token()
            && $input[$key] !== llama_place_report_unanswered_token()
            && llama_place_report_answer_state($baseData, $key) !== 'unknown'
            && llama_place_report_values_equal($input[$key],
                llama_place_report_get_path($baseData, (string) $field['storage']), $field)) {
            continue;
        }
        $value = llama_place_report_parse_field($field, $input[$key], $unknownFields);

        llama_place_report_set_path(
            $data,
            (string) $field['storage'],
            $value
        );
    }

    $data = llama_place_report_derive_compatibility($data, array_keys($input));

    /*
     * Preserve existing explicit Unknown answers when a moderator edits
     * only some fields. Then apply the current submitted state over them.
     */
    if ($baseData !== null) {
        foreach (llama_place_report_unknown_fields($baseData) as $existingUnknown) {
            if (!array_key_exists($existingUnknown, $input)) {
                $unknownFields[$existingUnknown] = true;
            }
        }
    }

    $data['_answer_state'] =
        array_values(
            array_keys($unknownFields)
        );

    $name = trim((string) ($data['name'] ?? ''));

    if ($name === '') {
        throw new InvalidArgumentException(
            'Place name is required.'
        );
    }

    $lat = $data['latitude'] ?? null;
    $lng = $data['longitude'] ?? null;

    if (($lat === null) !== ($lng === null)) {
        throw new InvalidArgumentException(
            'Enter both latitude and longitude, or leave both blank.'
        );
    }

    return $data;
}

function llama_place_report_scoring_input_from_data(array $data): array
{
    $input =
        llama_place_report_form_input_from_data(
            $data
        );

    foreach ($input as $key => $value) {
        if ($value === llama_place_report_unanswered_token()
            || llama_place_report_completion_unknown($key, $value)) {
            $input[$key] = '';
        }
    }

    return $input;
}

/** Free text containing the literal word "unknown" is not a choice. */
function llama_place_report_completion_unknown(string $key, mixed $value): bool
{
    if ($value === llama_place_report_unknown_token()) return true;
    if ($value !== 'unknown') return false;
    $field = llama_place_report_fields()[$key] ?? [];
    return !in_array($field['type'] ?? '', ['text','textarea'], true);
}

function llama_place_report_is_answered_input(
    array $input,
    string $fieldKey
): bool {
    if (!array_key_exists($fieldKey, $input)) {
        return false;
    }

    $value = $input[$fieldKey];

    if (is_array($value)) {
        foreach ($value as $item) {
            if (
                is_scalar($item)
                && trim((string) $item) !== '' && !llama_place_report_completion_unknown($fieldKey, $item)
            ) {
                return true;
            }
        }

        return false;
    }

    if ($value === llama_place_report_unanswered_token()
        || llama_place_report_completion_unknown($fieldKey, $value)) {
        return false;
    }

    return is_bool($value) || trim((string) $value) !== '';
}

/*
 * =========================================================
 * PLACE REPORT COMPLETION MODEL
 *
 * Completion is intentionally separate from Scout points.
 * These helpers derive applicability and answer state from
 * the canonical Place Report field registry every time.
 * =========================================================
 */


function llama_place_report_normalized_text_length(
    mixed $value
): int {
    if (!is_scalar($value) && $value !== null) {
        return 0;
    }

    $text =
        preg_replace(
            '/\\s+/u',
            ' ',
            trim((string) $value)
        );

    if (!is_string($text)) {
        return 0;
    }

    if (function_exists('mb_strlen')) {
        return mb_strlen($text, 'UTF-8');
    }

    $matched =
        preg_match_all(
            '/./us',
            $text,
            $characters
        );

    return $matched !== false
        ? count($characters[0])
        : strlen($text);
}

function llama_place_report_applicability_rule_matches(
    array $input,
    array $rule
): bool {
    $operator =
        (string) (
            $rule['operator']
            ?? 'equals'
        );

    if (
        in_array(
            $operator,
            [
                'any',
                'all',
            ],
            true
        )
    ) {
        $nestedRules =
            array_values(
                array_filter(
                    (array) (
                        $rule['rules']
                        ?? []
                    ),
                    'is_array'
                )
            );

        if (!$nestedRules) {
            return false;
        }

        if ($operator === 'any') {
            foreach ($nestedRules as $nestedRule) {
                if (
                    llama_place_report_applicability_rule_matches(
                        $input,
                        $nestedRule
                    )
                ) {
                    return true;
                }
            }

            return false;
        }

        foreach ($nestedRules as $nestedRule) {
            if (
                !llama_place_report_applicability_rule_matches(
                    $input,
                    $nestedRule
                )
            ) {
                return false;
            }
        }

        return true;
    }

    $dependsOn =
        trim(
            (string) (
                $rule['field']
                ?? ''
            )
        );

    if ($dependsOn === '') {
        return false;
    }

    /*
     * A stored Yes on an inapplicable parent must not activate children.
     * Example: generator restrictions and quiet hours from an older
     * report must not become active when overnight use is disallowed.
     */
    if (
        $dependsOn !== 'type'
        && isset(llama_place_report_fields()[$dependsOn])
        && !llama_place_report_question_applicable(
            $input,
            $dependsOn
        )
    ) {
        return false;
    }

    $actual =
        $input[$dependsOn]
        ?? null;

    $expected =
        $rule['value']
        ?? null;

    $actualValues =
        is_array($actual)
            ? array_map('strval', $actual)
            : [(string) ($actual ?? '')];

    $expectedValues =
        array_map(
            'strval',
            (array) $expected
        );

    $primaryExpected =
        $expectedValues[0]
        ?? '';

    $specialFalseValues = [
        '',
        '0',
        'false',
        llama_place_report_unanswered_token(),
        llama_place_report_unknown_token(),
    ];

    $specialFalseLookup =
        array_map(
            'strtolower',
            $specialFalseValues
        );

    $actualTruthy =
        count($actualValues) > 0
        && array_filter(
            $actualValues,
            static fn (string $value): bool =>
                !in_array(
                    strtolower($value),
                    $specialFalseLookup,
                    true
                )
        ) !== [];

    return match ($operator) {
        'equals' =>
            in_array(
                $primaryExpected,
                $actualValues,
                true
            ),

        'not_equals' =>
            !in_array(
                $primaryExpected,
                $actualValues,
                true
            ),

        'in' =>
            array_intersect(
                $actualValues,
                $expectedValues
            ) !== [],

        'not_in' =>
            array_intersect(
                $actualValues,
                $expectedValues
            ) === [],

        'truthy' =>
            $actualTruthy,

        'falsy' =>
            !$actualTruthy,

        'answered' =>
            llama_place_report_question_answered(
                $input,
                $dependsOn
            ),

        default =>
            false,
    };
}

function llama_place_report_question_applicable(
    array $input,
    string $fieldKey,
    bool $includeDisplayDerived = false
): bool {
    $field =
        llama_place_report_fields()[$fieldKey]
        ?? null;

    if (!is_array($field)) {
        return false;
    }

    if (!empty($field['derived']) && (!$includeDisplayDerived || empty($field['public_derived']))) {
        return false;
    }

    $rules =
        (array) (
            $field['applicable_if']
            ?? []
        );

    if (!$rules) {
        return true;
    }

    foreach ($rules as $rule) {
        if (
            !is_array($rule)
            || !llama_place_report_applicability_rule_matches(
                $input,
                $rule
            )
        ) {
            return false;
        }
    }

    return true;
}

function llama_place_report_question_answered(
    array $input,
    string $fieldKey
): bool {
    $field =
        llama_place_report_fields()[$fieldKey]
        ?? null;

    if (!is_array($field)) {
        return false;
    }

    if (
        !llama_place_report_question_applicable(
            $input,
            $fieldKey
        )
    ) {
        return false;
    }

    if (!array_key_exists($fieldKey, $input)) {
        return false;
    }

    $value =
        $input[$fieldKey];

    if (
        $value
        === llama_place_report_unanswered_token()
    ) {
        return false;
    }

    if (
        $value
        === llama_place_report_unknown_token()
    ) {
        return false;
    }

    /*
     * Checkbox questions are affirmative observations. An unchecked
     * checkbox may be serialized as 0 by moderator/admin forms, but
     * that must not turn a grouped checkbox section into an answered
     * completion item. Only an explicitly checked value answers it.
     */
    if (
        (string) ($field['type'] ?? '')
        === 'checkbox'
    ) {
        return in_array(
            $value,
            [
                true,
                1,
                '1',
            ],
            true
        );
    }

    $minimumCharacters =
        max(
            0,
            (int) (
                $field['min_characters']
                ?? 0
            )
        );

    if ($minimumCharacters > 0) {
        return
            llama_place_report_normalized_text_length(
                $value
            )
            >= $minimumCharacters;
    }

    return llama_place_report_is_answered_input(
        $input,
        $fieldKey
    );
}

function llama_place_report_completion_items(
    array $input,
    array $excludedFieldKeys = []
): array {
    $items = [];

    $excludedFieldLookup =
        array_fill_keys(
            array_map(
                'strval',
                $excludedFieldKeys
            ),
            true
        );

    foreach (
        llama_report_questions()
        as $fieldKey => $field
    ) {
        $fieldKey =
            (string) $fieldKey;

        if (isset($excludedFieldLookup[$fieldKey])) {
            continue;
        }

        if (
            !llama_place_report_question_applicable(
                $input,
                $fieldKey
            )
        ) {
            continue;
        }

        if (
            array_key_exists(
                'counts_toward_completion',
                $field
            )
            && !$field['counts_toward_completion']
        ) {
            continue;
        }

        $group =
            trim(
                (string) (
                    $field['completion_group']
                    ?? ''
                )
            );

        $itemKey =
            $group !== ''
                ? 'group:' . $group
                : 'field:' . $fieldKey;

        if (!isset($items[$itemKey])) {
            $items[$itemKey] = [
                'key' =>
                    $itemKey,

                'label' =>
                    $group !== ''
                        ? ucfirst(
                            str_replace(
                                '_',
                                ' ',
                                $group
                            )
                        )
                        : (string) (
                            $field['label']
                            ?? $fieldKey
                        ),

                'fields' =>
                    [],

                'answered' =>
                    false,
            ];
        }

        $items[$itemKey]['fields'][] =
            $fieldKey;

        if (
            llama_place_report_question_answered(
                $input,
                $fieldKey
            )
        ) {
            $items[$itemKey]['answered'] =
                true;
        }
    }

    return array_values($items);
}

/** Live Place completion excludes child-owned questions, not their context. */
function llama_place_report_published_place_completion(array $data, int $photoCount): array
{
    $excluded = ['visited_at'];
    foreach (llama_report_questions() as $key => $field) {
        if (!in_array('place', (array) ($field['report_scopes'] ?? []), true)) {
            $excluded[] = $key;
        }
    }
    return llama_place_report_question_completion_summary(
        llama_place_report_scoring_input_from_data($data), $photoCount, $excluded
    );
}

function llama_place_report_question_completion_summary(
    array $input,
    int $photoCount = 0,
    array $excludedFieldKeys = []
): array {
    $items =
        llama_place_report_completion_items(
            $input,
            $excludedFieldKeys
        );

    /*
     * Keep current Llama Scout behavior: current photo evidence
     * contributes one completion item, but it is not a question
     * definition and does not receive Scout points here.
     */
    $items[] = [
        'key' => 'evidence:photo',
        'label' => '1 current photo',
        'fields' => [],
        'answered' => $photoCount > 0,
    ];

    $answered = 0;
    $missing = [];

    foreach ($items as $item) {
        if (!empty($item['answered'])) {
            $answered++;
            continue;
        }

        $missing[] = [
            'key' =>
                (string) (
                    $item['key']
                    ?? ''
                ),

            'label' =>
                (string) (
                    $item['label']
                    ?? ''),

            'fields' =>
                array_values(
                    (array) (
                        $item['fields']
                        ?? []
                    )
                ),
        ];
    }

    $total =
        count($items);

    $missingMinimum = [];

    if (
        !llama_place_report_question_answered(
            $input,
            'name'
        )
    ) {
        $missingMinimum[] =
            'Place name';
    }

    if (
    !llama_place_report_question_answered(
        $input,
        'type'
    )
    ) {
        $missingMinimum[] =
            'Place type';
    }
    
    if (
        !llama_place_report_question_answered(
            $input,
            'visited_at'
        )
    ) {
        $missingMinimum[] =
            'Date visited';
    }
    
    if (
        !llama_place_report_question_answered(
            $input,
            'description'
        )
    ) {
        $missingMinimum[] =
            'Description';
    }
    
    if (
        !llama_place_report_question_answered(
            $input,
            'latitude'
        )
        || !llama_place_report_question_answered(
            $input,
            'longitude'
        )
    ) {
        $missingMinimum[] =
            'Exact location';
    }

    if ($photoCount < 1) {
        $missingMinimum[] =
            '1 current photo';
    }

    return [
        'answered' =>
            $answered,

        'total' =>
            $total,

        'percent' =>
            $total > 0
                ? (int) round(
                    100
                    * (
                        $answered
                        / $total
                    )
                )
                : 0,

        'missing' =>
            $missing,

        'missing_minimum' =>
            $missingMinimum,

        'minimum_met' =>
            !$missingMinimum,

        'over_limit' =>
            $total > 200,
    ];
}


function llama_place_report_display_value(
    array $data,
    string $fieldKey
): ?string {
    $field = llama_report_question($fieldKey);

    if (!$field) {
        return null;
    }

    $state =
        llama_place_report_answer_state(
            $data,
            $fieldKey
        );

    if ($state === 'unknown') {
        return 'Unknown';
    }

    if ($state === 'unanswered') {
        return null;
    }

    $value =
        llama_place_report_get_path(
            $data,
            (string) $field['storage']
        );

    if ($fieldKey === 'place_rate_cards_json') {
        require_once dirname(__DIR__) . '/place-pricing.php';
        return llama_pricing_place_summary(llama_pricing_decode($value)) ?: 'See Site pricing';
    }

   $type = (string) $field['type'];

    if ($type === 'tri') {
        return $value ? 'Yes' : 'No';
    }

    if ($type === 'permission') {
        return match ((int) $value) {
            1 => 'Yes',
            2 => 'With Permit',
            default => 'No',
        };
    }

    if ($type === 'rating') {
        return (int) $value . '/5';
    }

    if ($type === 'checkbox') {
        return $value ? 'Yes' : 'No';
    }

    if ($type === 'multiselect') {
        $options = (array) ($field['options'] ?? []);
        $labels = [];

        foreach (llama_place_report_multiselect_values($value) as $selected) {
            $selectedKey = (string) $selected;

            if (array_key_exists($selectedKey, $options)) {
                $labels[] = (string) $options[$selectedKey];
            }
        }

        return $labels ? implode(', ', $labels) : 'None selected';
    }

    if ($fieldKey==='stay_limit_days'&&is_string($value)&&preg_match('/^([1-9][0-9]*) nights?$/D',$value,$night)) return $night[1].((int)$night[1]===1?' night':' nights');
    if (($field['precise_control'] ?? '') === 'number' && is_numeric($value)) {
        $unit = (string) ($field['measurement_unit'] ?? '');
        if ($fieldKey === 'vehicle_capacity') return (string)$value . ((float)$value === 1.0 ? ' vehicle' : ' vehicles');
        if ($fieldKey === 'max_people') return (string)$value . ((float)$value === 1.0 ? ' person' : ' people');
        return (string)$value . ($unit === '' ? '' : ' '.$unit);
    }
    if ($type === 'select') {
        $options = (array) ($field['options'] ?? []);
        $legacyValues = (array) ($field['legacy_values'] ?? []);
        $key = $fieldKey === 'site_type_of_use'
            ? llama_place_report_site_use_value((string) $value)
            : (string) $value;

        $clockValue = llama_place_report_clock_value($field, $key);
        if ($clockValue !== null) {
            return (string) ($options[$clockValue] ?? llama_place_report_clock_label($clockValue));
        }

        if (array_key_exists($key, $options)) {
            return (string) $options[$key];
        }

        if (array_key_exists($key, $legacyValues)) {
            return (string) $legacyValues[$key];
        }
    }

    if ($type === 'select' && str_ends_with($fieldKey, '_feet') && is_numeric($value)) {
        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.') . ' ft';
    }

    if (($field['format'] ?? '') === 'currency') {
        return '$' . number_format((float) $value, 2);
    }

    return (string) $value;
}

/** Present documented daily hours without making a live opening/closure claim.
 * The caller supplies the applicable, visible components of the card.
 * Return source keys only for answers actually used in the summary.
 */
function llama_place_report_daily_hours_card(array $data, array $componentFields): array
{
    $modeKey='place_open_24_hours';
    $mode=isset($componentFields[$modeKey])
        ? llama_place_report_display_value($data,$modeKey) : null;
    if ($mode==='Yes') return ['state'=>'answered','value'=>'Open 24 hours','keys'=>[$modeKey]];
    if ($mode!=='No') return ['state'=>$mode==='Unknown'?'unknown':'unanswered',
        'value'=>$mode==='Unknown'?'Unknown':'Not provided','keys'=>$mode==='Unknown'?[$modeKey]:[]];

    return llama_place_report_hours_range_card($data,$componentFields,'place_opening_time','place_closing_time',
        [$modeKey],'Limited hours; times not provided');
}

/** Reuse the range summary for daily hours and gate hours. */
function llama_place_report_hours_range_card(array $data, array $componentFields,
    string $startKey, string $endKey, array $keys, string $emptyLabel): array
{
    $start=isset($componentFields[$startKey])?llama_place_report_display_value($data,$startKey):null;
    $end=isset($componentFields[$endKey])?llama_place_report_display_value($data,$endKey):null;
    return llama_place_report_hours_range_summary($start,$end,$startKey,$endKey,$keys,$emptyLabel);
}

/** The same range formatter accepts already authorized, formatted Site values. */
function llama_place_report_hours_range_summary(?string $start, ?string $end,
    string $startKey, string $endKey, array $keys, string $emptyLabel,
    string $startLabel='Opening time', string $endLabel='Closing time',
    string $startVerb='Opens', string $endVerb='Closes'): array
{
    if ($start!==null) $keys[]=$startKey;
    if ($end!==null) $keys[]=$endKey;
    $knownStart=$start!==null && $start!=='' && $start!=='Unknown';
    $knownEnd=$end!==null && $end!=='' && $end!=='Unknown';
    if ($knownStart && $knownEnd) {
        return ['state'=>'answered','value'=>$start.' to '.$end,'keys'=>$keys];
    }
    $state=($start==='Unknown'||$end==='Unknown')?'unknown':'unanswered';
    $parts=[];
    if ($knownStart) $parts[]=$startVerb.' '.$start;
    elseif ($start==='Unknown') $parts[]=$startLabel.' unknown';
    if ($knownEnd) $parts[]=$endVerb.' '.$end;
    elseif ($end==='Unknown') $parts[]=$endLabel.' unknown';
    if ($knownStart && $end===null) $parts[]=$endLabel.' not provided';
    if ($knownEnd && $start===null) array_unshift($parts,$startLabel.' not provided');
    return ['state'=>$state,'value'=>$parts?implode(' · ',$parts):$emptyLabel,'keys'=>$keys];
}

/** Posted quiet hours and generator quiet hours share a range summary. */
function llama_place_report_quiet_hours_card(array $values, array $definition): array
{
    $roles=[];
    foreach ($definition['components'] as $key=>$component) $roles[$component['role']]=$key;
    $modeKey=$roles['mode'];
    $mode=$values[$modeKey]??null;
    if ($mode==='No') return ['state'=>'answered','value'=>$definition['no_hours_label'],'keys'=>[$modeKey]];
    if ($mode!=='Yes') return ['state'=>$mode==='Unknown'?'unknown':'unanswered',
        'value'=>$mode==='Unknown'?'Unknown':'Not provided','keys'=>$mode==='Unknown'?[$modeKey]:[]];
    return llama_place_report_hours_range_summary($values[$roles['start']]??null,$values[$roles['end']]??null,
        $roles['start'],$roles['end'],[$modeKey],'Quiet hours apply; times not provided',
        'Start time','End time','Begins','Ends');
}

/** Summarize a documented arrival/departure requirement, not a Scout check-in. */
function llama_place_report_required_time_card(array $values, array $definition): array
{
    $roles=[];
    foreach ($definition['components'] as $key=>$component) $roles[$component['role']]=$key;
    $modeKey=$roles['mode'];
    $timeKey=$roles['time'];
    $mode=$values[$modeKey]??null;
    if ($mode==='No') return ['state'=>'answered','value'=>'Not required','keys'=>[$modeKey]];
    if ($mode!=='Yes') return ['state'=>$mode==='Unknown'?'unknown':'unanswered',
        'value'=>$mode==='Unknown'?'Unknown':'Not provided','keys'=>$mode==='Unknown'?[$modeKey]:[]];
    $time=$values[$timeKey]??null;
    if ($time===null || $time==='') return ['state'=>'unanswered',
        'value'=>'Required; '.$definition['time_label'].' not provided','keys'=>[$modeKey]];
    if ($time==='Unknown') return ['state'=>'unknown',
        'value'=>'Required; '.$definition['time_label'].' unknown','keys'=>[$modeKey,$timeKey]];
    return ['state'=>'answered','value'=>'Required · '.($time==='Anytime'?$time:$definition['time_prefix'].$time),
        'keys'=>[$modeKey,$timeKey]];
}

/** Physical dimensions use the canonical display values, length first. */
function llama_place_report_dimensions_card(array $values, array $definition): array
{
    $roles=[];
    foreach ($definition['components'] as $key=>$component) $roles[$component['role']]=$key;
    $keys=[];
    $parts=[];
    foreach (['length'=>'L','width'=>'W'] as $role=>$label) {
        $key=$roles[$role];
        $value=$values[$key]??null;
        if (is_string($value) && preg_match('/^(\d+(?:\.\d+)?)\s+ft$/D',$value,$match)
            && (float)$match[1]>0) {
            $parts[]=$match[1].'′ '.$label;
            $keys[]=$key;
        } else {
            $parts[]='?′ '.$label;
        }
    }
    // A partial measurement is still a displayed answer. Completion and
    // scoring continue to use the independent canonical fields.
    return ['state'=>$keys?'answered':'unanswered',
        'value'=>$keys?implode(' × ',$parts):'Not provided','keys'=>$keys];
}

/** Only already-whitelisted official catalog facts may unlock a dimension card. */
function llama_place_report_catalog_dimension_cards(array $values, string $placeType): array
{
    $input=['type'=>$placeType];
    if (($values['tent_pad']??null)==='Available') $input['tent_pad']='1';
    $cards=[];
    foreach (llama_place_report_approved_compound_questions() as $key=>$definition) {
        if (($definition['summary']??'')!=='dimensions') continue;
        $eligible=[];
        foreach ($definition['components'] as $componentKey=>$component) {
            if (isset($values[$componentKey])
                && llama_place_report_question_applicable($input,$componentKey,true)) {
                $eligible[$componentKey]=$values[$componentKey];
            }
        }
        $card=llama_place_report_dimensions_card($eligible,$definition);
        if ($card['keys']) $cards[$key]=$card;
    }
    return $cards;
}

/** Shared scoped summaries consume only applicable, formatted answers. */
function llama_place_report_scoped_compound_card(array $values, array $definition): ?array
{
    return match ($definition['summary']??'') {
        'quiet_hours' => llama_place_report_quiet_hours_card($values,$definition),
        'required_time' => llama_place_report_required_time_card($values,$definition),
        'dimensions' => llama_place_report_dimensions_card($values,$definition),
        default => null,
    };
}

/** Documented gate access at the Place or on its approach road, not live gate status. */
function llama_place_report_gate_access_card(array $data, array $componentFields, array $definition): array
{
    $roles=[];
    foreach ($definition['components'] as $key=>$component) $roles[$component['role']]=$key;
    $presenceKey=$roles['presence'];
    $modeKey=$roles['mode'];
    $presence=isset($componentFields[$presenceKey])
        ? llama_place_report_display_value($data,$presenceKey) : null;
    if ($presence==='No') return ['state'=>'answered','value'=>$definition['no_gate_label'],'keys'=>[$presenceKey]];
    if ($presence!=='Yes') return ['state'=>$presence==='Unknown'?'unknown':'unanswered',
        'value'=>$presence==='Unknown'?'Unknown':'Not provided','keys'=>$presence==='Unknown'?[$presenceKey]:[]];
    $keys=[$presenceKey];
    $mode=isset($componentFields[$modeKey])
        ? llama_place_report_display_value($data,$modeKey) : null;
    if ($mode===null || $mode==='') {
        return ['state'=>'unanswered','value'=>'Gated; access type not provided','keys'=>$keys];
    }
    $keys[]=$modeKey;
    if ($mode==='Unknown') return ['state'=>'unknown','value'=>'Gated; access type unknown','keys'=>$keys];
    // The registry defines the allowed access methods. Only scheduled
    // access activates the time components; never display dormant times.
    $raw=llama_place_report_get_path($data,(string)$componentFields[$modeKey]['storage']);
    if ($raw==='scheduled') {
        return llama_place_report_hours_range_card($data,$componentFields,
            $roles['start'],$roles['end'],$keys,'Scheduled hours; times not provided');
    }
    if (!array_key_exists((string)$raw,(array)($componentFields[$modeKey]['options']??[]))) {
        return ['state'=>'unanswered','value'=>'Gated; access type not provided','keys'=>[$presenceKey]];
    }
    return ['state'=>'answered','value'=>$mode,'keys'=>$keys];
}

function llama_place_report_normalize_committed_photos(array $photos): array
{
    foreach ($photos as &$photo) {
        if (!is_array($photo)) {
            continue;
        }

        $path =
            trim(
                (string) (
                    $photo['path']
                    ?? $photo['src']
                    ?? ''
                )
            );

        if ($path !== '') {
            $photo['path'] = $path;
            $photo['src'] = $path;
        }
    }
    unset($photo);

    return array_values(
        array_filter(
            $photos,
            'is_array'
        )
    );
}

function llama_place_report_photo_url(mixed $photo): string
{
    $path =
        llama_place_report_photo_path(
            $photo
        );

    if ($path === '') {
        return '';
    }

    if (
        preg_match(
            '#^https?://#i',
            $path
        )
    ) {
        return $path;
    }

    return
        'https://llamascout.com/'
        . ltrim(
            $path,
            '/'
        );
}

function llama_place_report_photo_path(mixed $photo): string
{
    if (!is_array($photo)) {
        return '';
    }

    return trim(
        (string) (
            $photo['src']
            ?? $photo['path']
            ?? $photo['url']
            ?? ''
        )
    );
}

function llama_place_report_validate_new_place_minimum(
    array $data,
    int $photoCount
): void {
    $missing = [];

    if (trim((string) ($data['name'] ?? '')) === '') {
        $missing[] = 'a Place name';
    }

    if (trim((string) ($data['type'] ?? '')) === '') {
        $missing[] = 'a Place type';
    }
    
    if (trim((string) ($data['visited_at'] ?? '')) === '') {
        $missing[] = 'the date visited';
    }
    
    if (trim((string) ($data['description'] ?? '')) === '') {
        $missing[] = 'a description';
    }
    
    if (
        !is_numeric($data['latitude'] ?? null)
        || !is_numeric($data['longitude'] ?? null)
    ) {
        $missing[] = 'the exact map location';
    }

    if ($photoCount < 1) {
        $missing[] = 'at least one current photo';
    }

    if (!$missing) {
        return;
    }

    throw new InvalidArgumentException(
        'Before submitting a new Place, add '
        . implode(', ', $missing)
        . '. Everything else may be left unanswered when you did not observe it.'
    );
}


function llama_place_report_validate_scout_submission(
    PDO $db,
    int $userId,
    array $data
): void {
    if ($userId < 1) {
        return;
    }

    $level = llama_user_contribution_level(
        $db,
        $userId
    );

    if (
        llama_contribution_level_rank($level)
        < llama_contribution_level_rank(
            LLAMA_CONTRIBUTION_LEVEL_SCOUT
        )
    ) {
        return;
    }

    if (trim((string) ($data['visited_at'] ?? '')) === '') {
        throw new InvalidArgumentException(
            'Scout and Master Scout new Place submissions require the date you personally visited the Place.'
        );
    }
}


require_once __DIR__ . '/site-submission-photos.php';

function llama_place_report_submit_new_place(
    int $userId,
    array $input
): int {
    if (
        $userId < 1
        || !llama_contributor_can(
            db(),
            $userId,
            'submit_place'
        )
    ) {
        throw new RuntimeException(
            'Your account is not eligible to submit new Places.'
        );
    }

    unset($input['visit_setup_types']);
    $data =
        llama_place_report_build_data(
            $input
        );

    // New Place-only reports are explicit. Unmarked pending submissions keep
    // their legacy first-Site bundle until their review has finished.
    $submissionKind = llama_new_place_submission_kind($input);
    if ($submissionKind === 'place') {
        llama_new_place_assert_single_target_input($input);
        $data['_submission_target_kind'] = 'place';
        llama_new_place_assert_single_target($data);
        $data = llama_new_place_normalize_pending_applicability($data);
        llama_new_place_require_visit_length($data);
    }

    // First Site GPS is optional Site metadata, never a parent Place answer.
    $siteCoordinates = llama_place_report_parse_first_site_coordinates(
        $input['site_coordinates'] ?? ''
    );
    if ($siteCoordinates !== null) {
        $data['_first_site_coordinates'] = $siteCoordinates;
    }

    // Optional first Area is part of the same pending Place bundle as the
    // first Site. Do not save a mapped feature until the Place is approved.
    $areaJson = trim((string) ($input['area_bundle_json'] ?? ''));
    if ($areaJson !== '') {
        if (strlen($areaJson) > 60000) {
            throw new InvalidArgumentException('The Area report is too large.');
        }
        require_once dirname(__DIR__) . '/area-submissions.php';
        $areaInput = json_decode($areaJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($areaInput)) {
            throw new InvalidArgumentException('The attached Area is invalid.');
        }
        if (!llama_area_submissions_ready(db())) {
            throw new RuntimeException('Install the unmapped Areas SQL migration before submitting a Place with an Area.');
        }
        $data['_first_area'] = llama_area_submission_prepare_bundle($areaInput);
    }

    $photoToken =
        trim(
            (string) (
                $input['photo_stage_token']
                ?? ''
            )
        );

    $submittedPhotos =
        llama_photo_decode_form_photos(
            $input['photos_json']
            ?? '[]'
        );

    llama_location_gallery_assert_room('place', 0, count($submittedPhotos));
    if ($submittedPhotos && $photoToken === '') {
        throw new InvalidArgumentException(
            'The photo upload session is missing. Please upload the photos again.'
        );
    }

    $sitePhotoToken = trim((string) ($input['site_photo_stage_token'] ?? ''));
    $submittedSitePhotos = llama_photo_decode_form_photos($input['site_photos_json'] ?? '[]');
    if ($submittedSitePhotos && $sitePhotoToken === '') {
        throw new InvalidArgumentException(
            'The first Site photo session is missing. Upload the Site photos again.'
        );
    }
    if (count($submittedSitePhotos) > llama_location_gallery_photo_limit('site')) {
        throw new InvalidArgumentException('The first Site can have up to 15 photos.');
    }

    llama_place_report_validate_new_place_minimum(
        $data,
        count($submittedPhotos)
    );

    $db = db();

    llama_place_report_validate_scout_submission(
        $db,
        $userId,
        $data
    );
    $submissionId = 0;

    try {
        $db->beginTransaction();

        $stmt = $db->prepare(
            'INSERT INTO place_submissions
                (
                    user_id,
                    role_at_submission,
                    place_name,
                    source_type,
                    status,
                    submission_data
                )
             VALUES (?, ?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $userId,
            community_role_at_submission($userId),
            (string) $data['name'],
            'community-scouted',
            'pending',
            json_encode(
                $data,
                JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
                | JSON_THROW_ON_ERROR
            ),
        ]);

        $submissionId =
            (int) $db->lastInsertId();

        if ($photoToken !== '') {
            $data['photos'] =
                llama_place_report_normalize_committed_photos(
                    llama_photo_commit_stage(
                        'add-place',
                        $userId,
                        $photoToken,
                        $submittedPhotos,
                        '/uploads/place-submissions/'
                        . $submissionId
                    )
                );

            $stmt = $db->prepare(
                'UPDATE place_submissions
                 SET submission_data = ?
                 WHERE id = ?'
            );

            $stmt->execute([
                json_encode(
                    $data,
                    JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_UNICODE
                    | JSON_THROW_ON_ERROR
                ),
                $submissionId,
            ]);
        }

        if ($submittedSitePhotos) {
            $data['site_photos'] = llama_place_report_normalize_committed_photos(
                llama_photo_commit_stage(
                    'add-site',
                    $userId,
                    $sitePhotoToken,
                    $submittedSitePhotos,
                    '/uploads/place-submissions/' . $submissionId . '/site-photos'
                )
            );
            $data['site_photos'] = llama_place_report_first_site_photos($data, $submissionId);
            $save = $db->prepare(
                'UPDATE place_submissions SET submission_data = ? WHERE id = ?'
            );
            $save->execute([
                json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $submissionId,
            ]);
        }

        $db->commit();

        return $submissionId;

    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        if ($submissionId > 0) {
            llama_photo_remove_tree(
                dirname(__DIR__, 2)
                . '/uploads/place-submissions/'
                . $submissionId
            );
        }

        throw $exception;
    }
}

function llama_place_report_resubmit_new_place(
    int $userId,
    int $submissionId,
    array $input
): int {
    if (
        $userId < 1
        || !llama_contributor_can(
            db(),
            $userId,
            'submit_place'
        )
    ) {
        throw new RuntimeException(
            'Your account is not longer available for resubmission.'
       );
    }

    $existing =
        community_new_place_submission_for_user(
            $userId,
            $submissionId
        );

    if (
        !$existing
        || (string) ($existing['status'] ?? '') !== 'needs-changes'
    ) {
        throw new RuntimeException(
            'This new Place submission is no longer available for resubmission.'
        );
    }

    $existingData = is_array($existing['data'] ?? null) ? $existing['data'] : [];
    $submissionKind = llama_new_place_submission_kind($input, $existingData);
    if ($submissionKind === 'place') {
        llama_new_place_assert_single_target_input($input);
    }
    unset($input['visit_setup_types']);
    $data = llama_place_report_build_data($input, $existingData);
    if ($submissionKind === 'place') {
        $data['_submission_target_kind'] = 'place';
        llama_new_place_assert_single_target($data);
        $data = llama_new_place_normalize_pending_applicability($data);
        llama_new_place_require_visit_length($data);
    }
    if (array_key_exists('site_coordinates', $input)) {
        $siteCoordinates = llama_place_report_parse_first_site_coordinates(
            $input['site_coordinates']
        );
        if ($siteCoordinates !== null) {
            $data['_first_site_coordinates'] = $siteCoordinates;
        } else {
            unset($data['_first_site_coordinates']);
        }
    }
    $areaJson = trim((string) ($input['area_bundle_json'] ?? ''));
    if (strlen($areaJson) > 60000) {
        throw new InvalidArgumentException('The Area report is too large.');
    }
    $bundle = $areaJson !== ''
        ? json_decode($areaJson, true, 512, JSON_THROW_ON_ERROR)
        : ($existingData['_first_area'] ?? null);
    if ($bundle !== null) {
        if (!is_array($bundle)) {
            throw new InvalidArgumentException('The attached Area is invalid.');
        }
        require_once dirname(__DIR__) . '/area-submissions.php';
        if (!llama_area_submissions_ready(db())) {
            throw new RuntimeException('Install the unmapped Areas SQL migration before resubmitting a Place with an Area.');
        }
        $data['_first_area'] = llama_area_submission_prepare_bundle($bundle);
    }

    $existingPhotos =
        is_array($existingData['photos'] ?? null)
            ? $existingData['photos']
            : [];

    $removePhotos =
        is_array($input['remove_existing_photos'] ?? null)
            ? array_values(
                array_filter(
                    array_map(
                        static fn (mixed $value): string =>
                            trim((string) $value),
                        $input['remove_existing_photos']
                    ),
                    static fn (string $value): bool =>
                        $value !== ''
                )
            )
            : [];

    $knownPlacePhotoPaths = array_values(array_filter(array_map(
        'llama_place_report_photo_path',
        $existingPhotos
    )));
    foreach ($removePhotos as $path) {
        if (!in_array($path, $knownPlacePhotoPaths, true)) {
            throw new InvalidArgumentException(
                'A selected Place photo does not belong to this Place submission.'
            );
        }
    }
    $keptPhotos = [];

    foreach ($existingPhotos as $photo) {
        $path =
            llama_place_report_photo_path(
                $photo
            );

        if (
            $path !== ''
            && in_array(
                $path,
                $removePhotos,
                true
            )
        ) {
            continue;
        }

        if (is_array($photo)) {
            $keptPhotos[] = $photo;
        }
    }

    $photoToken =
        trim(
            (string) (
                $input['photo_stage_token']
                ?? ''
            )
        );

    $submittedPhotos =
        llama_photo_decode_form_photos(
            $input['photos_json']
            ?? '[]'
        );

    $existingSitePhotos = llama_place_report_first_site_photos($existingData, $submissionId);
    $removeSitePhotos = is_array($input['remove_existing_site_photos'] ?? null)
        ? array_values(array_map('strval', $input['remove_existing_site_photos']))
        : [];
    $sitePhotoPaths = array_column($existingSitePhotos, 'path');
    foreach ($removeSitePhotos as $path) {
        if (!in_array($path, $sitePhotoPaths, true)) {
            throw new InvalidArgumentException('A selected Site photo does not belong to this submission.');
        }
    }
    $keptSitePhotos = array_values(array_filter(
        $existingSitePhotos,
        static fn (array $photo): bool => !in_array($photo['path'], $removeSitePhotos, true)
    ));
    $sitePhotoToken = trim((string) ($input['site_photo_stage_token'] ?? ''));
    $submittedSitePhotos = llama_photo_decode_form_photos($input['site_photos_json'] ?? '[]');
    if ($submittedSitePhotos && $sitePhotoToken === '') {
        throw new InvalidArgumentException('The first Site photo session is missing. Upload the Site photos again.');
    }
    if (count($keptSitePhotos) + count($submittedSitePhotos) > llama_location_gallery_photo_limit('site')) {
        throw new InvalidArgumentException('The first Site can have up to 15 photos.');
    }

    if (count($keptPhotos) + count($submittedPhotos) > llama_location_gallery_photo_limit('place')) {
        throw new InvalidArgumentException('This Place can have up to 15 photos.');
    }

    llama_place_report_validate_new_place_minimum(
        $data,
        count($keptPhotos) + count($submittedPhotos)
    );

    $newPhotos = [];
    $newSitePhotos = [];
    $db = db();

    llama_place_report_validate_scout_submission(
        $db,
        $userId,
        $data
    );

    try {
        $db->beginTransaction();

        if ($photoToken !== '') {
            $newPhotos =
                llama_place_report_normalize_committed_photos(
                    llama_photo_commit_stage(
                        'add-place',
                        $userId,
                        $photoToken,
                        $submittedPhotos,
                        '/uploads/place-submissions/'
                        . $submissionId
                    )
                );
        }

        $data['photos'] =
            array_values(
                array_merge(
                    $keptPhotos,
                    $newPhotos
                )
            );

        if ($submittedSitePhotos) {
            $newSitePhotos = llama_place_report_normalize_committed_photos(
                llama_photo_commit_stage(
                    'add-site',
                    $userId,
                    $sitePhotoToken,
                    $submittedSitePhotos,
                    '/uploads/place-submissions/' . $submissionId . '/site-photos'
                )
            );
        }
        $data['site_photos'] = llama_place_report_first_site_photos(
            ['site_photos' => array_merge($keptSitePhotos, $newSitePhotos)],
            $submissionId
        );

        $stmt = $db->prepare(
            'UPDATE place_submissions
             SET
                place_name = ?,
                role_at_submission = ?,
                status = "pending",
                submission_data = ?,
                submitted_at = CURRENT_TIMESTAMP,
                reviewed_at = NULL,
                reviewed_by = NULL,
                review_notes = NULL
             WHERE id = ?
               AND user_id = ?
               AND status = "needs-changes"'
        );

        $stmt->execute([
            (string) $data['name'],
            community_role_at_submission($userId),
            json_encode(
                $data,
                JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
                | JSON_THROW_ON_ERROR
            ),
            $submissionId,
            $userId,
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'The Place submission changed before it could be resubmitted.'
            );
        }

        $db->commit();

    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        foreach ($newSitePhotos as $photo) {
            $path = llama_place_report_photo_path($photo);
            if (str_starts_with($path, '/uploads/place-submissions/' . $submissionId . '/site-photos/')) {
                llama_photo_delete_owned_permanent_path($path, ['uploads/place-submissions/' . $submissionId . '/site-photos']);
            }
        }

        foreach ($newPhotos as $photo) {
            $path =
                llama_place_report_photo_path(
                    $photo
                );

            if ($path !== '') {
                $absolute =
                    dirname(__DIR__, 2)
                    . $path;

                if (is_file($absolute)) {
                    @unlink($absolute);
                }
            }
        }

        throw $exception;
    }

    foreach ($removeSitePhotos as $path) {
        llama_photo_delete_owned_permanent_path(
            $path,
            ['uploads/place-submissions/' . $submissionId . '/site-photos']
        );
    }

    foreach ($removePhotos as $path) {
        if (
            !str_starts_with(
                $path,
                '/uploads/place-submissions/'
                . $submissionId
                . '/'
            )
        ) {
            continue;
        }

        $absolute =
            dirname(__DIR__, 2)
            . $path;

        if (is_file($absolute)) {
            @unlink($absolute);
        }
    }

    return $submissionId;
}


function llama_place_report_data_from_published_place(
    array $place,
    array $unknownFields = []
): array {
    $data = $place;

    if (!isset($data['details']) || !is_array($data['details'])) {
        $data['details'] = [];
    }

    if (!isset($data['amenities']) || !is_array($data['amenities'])) {
        $data['amenities'] = [];
    }

    if (!isset($data['connectivity']) || !is_array($data['connectivity'])) {
        $data['connectivity'] = [];
    }

    if (!isset($data['rules']) || !is_array($data['rules'])) {
        $data['rules'] = [];
    }

    if (!isset($data['experience']) || !is_array($data['experience'])) {
        $data['experience'] = [];
    }

    $sensory =
        is_array($data['sensory'] ?? null)
            ? $data['sensory']
            : [];

    $sensory['details'] =
        is_array($data['sensory_details'] ?? null)
            ? $data['sensory_details']
            : (
                is_array($sensory['details'] ?? null)
                    ? $sensory['details']
                    : []
            );

    $data['sensory'] = $sensory;
    $data = llama_place_report_normalize_data($data);

    $data = llama_place_report_derive_compatibility($data);

    $data['_answer_state'] = array_values($unknownFields);

    return $data;
}


function llama_place_report_publish_answer_state(
    PDO $db,
    int $placeId,
    array $submissionData
): void {
    $unknown =
        llama_place_report_unknown_fields(
            $submissionData
        );

    $stmt = $db->prepare(
        'UPDATE places
         SET place_report_answer_state = ?
         WHERE id = ?'
    );

    $stmt->execute([
        json_encode(
            $unknown,
            JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
            | JSON_THROW_ON_ERROR
        ),
        $placeId,
    ]);
}

function llama_place_report_published_answer_state(PDO $db, int $placeId): array
{
    $stmt = $db->prepare('SELECT place_report_answer_state FROM places WHERE id = ? LIMIT 1');
    $stmt->execute([$placeId]);
    $raw = $stmt->fetchColumn();
    return llama_place_report_unknown_fields(['_answer_state' =>
        is_string($raw) ? (json_decode($raw, true) ?? []) : []]);
}


/** Canonical Place-answer publication, shared with moderation. */
function llama_place_report_valid_storage_identifier(
    string $value
): bool {
    return preg_match(
        '/^[a-z0-9_]+$/',
        $value
    ) === 1;
}

function llama_place_report_apply_published_field(
    PDO $db,
    int $placeId,
    string $path,
    mixed $value
): void {
    if (!$db->inTransaction()) { throw new RuntimeException('Place answer writes require an active transaction.'); }
    $definitions =
        llama_place_report_published_definitions();


    if (
        !isset(
            $definitions[$path]
        )
    ) {
        throw new RuntimeException(
            'Unsupported Place update field: '
            . $path
        );
    }


    $definition =
        $definitions[$path];

    $table =
        (string) $definition['table'];

    $column =
        (string) $definition['column'];


    if (
        !llama_place_report_valid_storage_identifier(
            $table
        )
        || !llama_place_report_valid_storage_identifier(
            $column
        )
    ) {
        throw new RuntimeException(
            'Invalid Place update storage definition.'
        );
    }


    $storedValue = llama_place_report_database_value($definition['shared'], $value);

    if ($table === 'places') {

        $stmt =
            $db->prepare(
                "UPDATE places
                 SET `$column` = ?
                 WHERE id = ?"
            );


        $stmt->execute([
            $storedValue,
            $placeId,
        ]);


        if ($path === 'latitude') {

            $db->prepare(
                'UPDATE places
                 SET public_latitude = ?
                 WHERE id = ?'
            )->execute([
                $storedValue !== null
                    ? round(
                        (float) $storedValue,
                        1
                    )
                    : null,

                $placeId,
            ]);
        }


        if ($path === 'longitude') {

            $db->prepare(
                'UPDATE places
                 SET public_longitude = ?
                 WHERE id = ?'
            )->execute([
                $storedValue !== null
                    ? round(
                        (float) $storedValue,
                        1
                    )
                    : null,

                $placeId,
            ]);
        }


        return;
    }


    if (
        $table === 'place_sensory'
    ) {
        $period =
            (string) (
                $definition['period']
                ?? ''
            );


        $exists =
            $db->prepare(
                'SELECT id
                 FROM place_sensory
                 WHERE place_id = ?
                   AND period = ?
                 LIMIT 1'
            );


        $exists->execute([
            $placeId,
            $period,
        ]);


        if (
            $exists->fetchColumn()
        ) {
            $stmt =
                $db->prepare(
                    "UPDATE place_sensory
                     SET `$column` = ?
                     WHERE place_id = ?
                       AND period = ?"
                );


            $stmt->execute([
                $storedValue,
                $placeId,
                $period,
            ]);

        } else {
            $stmt =
                $db->prepare(
                    "INSERT INTO place_sensory
                        (
                            place_id,
                            period,
                            `$column`
                        )
                     VALUES (?, ?, ?)"
                );


            $stmt->execute([
                $placeId,
                $period,
                $storedValue,
            ]);
        }


        return;
    }


    $exists =
        $db->prepare(
            "SELECT place_id
             FROM `$table`
             WHERE place_id = ?
             LIMIT 1"
        );


    $exists->execute([
        $placeId,
    ]);


    if (
        $exists->fetchColumn()
    ) {
        $stmt =
            $db->prepare(
                "UPDATE `$table`
                 SET `$column` = ?
                 WHERE place_id = ?"
            );


        $stmt->execute([
            $storedValue,
            $placeId,
        ]);

    } else {
        $stmt =
            $db->prepare(
                "INSERT INTO `$table`
                    (
                        place_id,
                        `$column`
                    )
                 VALUES (?, ?)"
            );


        $stmt->execute([
            $placeId,
            $storedValue,
        ]);
    }
    llama_place_report_publish_mirror($db, $placeId, $definition['shared'], $value);
}


/*
 * =========================================================
 * ANSWER STATE
 * =========================================================
 */


function llama_place_report_apply_published_answer_state(
    PDO $db,
    int $placeId,
    array $proposed,
    array $explicitUnknownFields
): void {
    $publishedUnknownFields =
        llama_place_report_published_answer_state(
            $db,
            $placeId
        );


    $unknownLookup =
        array_fill_keys(
            array_map(
                'strval',
                $publishedUnknownFields
            ),
            true
        );


    $submittedUnknownLookup =
        array_fill_keys(
            array_map(
                'strval',
                $explicitUnknownFields
            ),
            true
        );


    $definitions =
        llama_place_report_published_definitions();


    foreach (
        $proposed
        as $path => $_value
    ) {
        $definition =
            $definitions[$path]
            ?? null;


        if (!$definition) {
            continue;
        }


        $fieldKey =
            (string) (
                $definition['key']
                ?? ''
            );


        if ($fieldKey === '') {
            continue;
        }


        /*
         * A changed field gets a fresh answer state.
         */
        unset(
            $unknownLookup[$fieldKey]
        );


        if (
            isset(
                $submittedUnknownLookup[
                    $fieldKey
                ]
            )
        ) {
            $unknownLookup[$fieldKey] =
                true;
        }
    }


    llama_place_report_publish_answer_state(
        $db,
        $placeId,
        [
            '_answer_state' =>
                array_values(
                    array_keys(
                        $unknownLookup
                    )
                ),
        ]
    );
}





/** Normalize canonical storage values for reads and update comparisons. */
function llama_place_report_normalize_storage_value(mixed $value, array $definition): mixed
{
    $field = $definition['shared'] ?? $definition;
    $type = (string) ($field['type'] ?? '');
    if ($type === 'multiselect') { return $value === null || $value === '' ? null : llama_place_report_multiselect_values($value); }
    if ($value === null || $value === '') { return $value; }
    if (in_array($type, ['tri','checkbox'], true) && in_array($value, [true,false,0,1,'0','1'], true)) {
        return $value === true || $value === 1 || $value === '1';
    }
    if (in_array($type, ['rating','permission'], true) && is_numeric($value)) { return (int) $value; }
    if ($type === 'number' && is_numeric($value)) { return (float) $value; }
    return $value;
}

