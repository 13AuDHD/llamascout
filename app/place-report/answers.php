<?php

declare(strict_types=1);

/** Normalize known source spellings while keeping unrecognized historical text readable. */
function llama_place_report_site_use_value(string $value): string
{
    $token = trim(preg_replace('/[^A-Z]+/', ' ', strtoupper($value)) ?? '');
    return match ($token) {
        'OVERNIGHT', 'OVERNIGHT ONLY' => 'OVERNIGHT',
        'DAY', 'DAY USE', 'DAY USE ONLY', 'DAY ONLY' => 'DAY-USE',
        'DAY AND OVERNIGHT', 'DAY USE AND OVERNIGHT', 'DAY USE OVERNIGHT',
        'OVERNIGHT AND DAY USE', 'OVERNIGHT DAY USE' => 'DAY-USE AND OVERNIGHT',
        'MANAGEMENT', 'MANAGEMENT USE', 'MANAGEMENT STAFF USE', 'STAFF USE' => 'MANAGEMENT',
        'OTHER' => 'OTHER',
        default => $value,
    };
}

/** A positive overnight classification or a finite stay allowance supplies a
 * default permission, not evidence of unrestricted camping or a permit waiver.
 * Explicit local permission answers take precedence. */
function llama_place_report_overnight_default(array $values): ?string
{
    $use=llama_place_report_site_use_value((string)($values['site_type_of_use']??''));
    if (in_array($use,['OVERNIGHT','DAY-USE AND OVERNIGHT'],true)) return '1';
    if ($use==='DAY-USE') return '0';
    if ($use==='MANAGEMENT') return null;
    $limit=$values['stay_limit_days']??null;
    if (is_scalar($limit)&&preg_match('/^[1-9][0-9]*(?: nights?)?$/D',(string)$limit)) return '1';
    return null;
}

/** Normalize only unambiguous capacity spellings from official or legacy records.
 * Capacity is not equipment type, maximum occupants or number of vehicles.
 * Leave unrecognized values intact so new submissions still reject them.
 */
function llama_place_report_site_capacity_value(string $value): string
{
    $token = strtolower(trim(preg_replace('/[\s_-]+/', ' ', $value) ?? $value));
    return match ($token) {
        'single', 'single site', 'single campsite' => 'Single',
        'double', 'double site', 'double campsite' => 'Double',
        'triple', 'triple site', 'triple campsite' => 'Triple',
        'group', 'group site', 'group campsite' => 'Group',
        default => $value,
    };
}

/** Source classifications, not numerical Scout ratings. Normalize only
 * exact known choices (including their display labels), never guess a grade. */
function llama_place_report_site_classification_value(array $field,string $value): string
{
    if (($field['type']??'')!=='select'
        || !in_array($field['key']??'', ['site_rating','condition_rating','location_rating'],true)) return $value;
    $text=trim($value);
    foreach ((array)($field['options']??[]) as $key=>$label) {
        if (strcasecmp($text,(string)$key)===0 || strcasecmp($text,(string)$label)===0) return (string)$key;
    }
    return $value;
}

/** These selectors represent real clock times, not closed enumerations. */
function llama_place_report_is_clock_field(array $field): bool
{
    return ($field['precise_control'] ?? '') === 'time'
        || (($field['type'] ?? '') === 'select' && in_array($field['key'] ?? '', [
            'check_in_begins','checkout_ends','generator_quiet_hours_begin','generator_quiet_hours_end',
            'place_quiet_hours_begin','place_quiet_hours_end','place_opening_time','place_closing_time',
            'place_gate_opening_time','place_gate_closing_time','approach_gate_opens','approach_gate_closes',
            'service_laundry_last_load',
        ], true));
}

/** Normalize SQL TIME and unambiguous clock spellings without rounding. */
function llama_place_report_clock_value(array $field, string $text): ?string
{
    if (!llama_place_report_is_clock_field($field)) {
        return null;
    }
    $text = trim($text);
    if (in_array($field['key'] ?? '', ['approach_gate_opens','approach_gate_closes'], true)
        && preg_match('/^(?:[0-9]|1[0-9]|2[0-3])$/D', $text)) return sprintf('%02d:00',(int)$text);
    $keyword = strtolower($text);
    if (in_array($keyword, ['anytime', 'sunrise', 'sunset'], true)
        && array_key_exists($keyword, (array) ($field['options'] ?? []))) {
        return $keyword;
    }
    if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/D', $text, $match)) {
        $hour = (int) $match[1];
        $minute = (int) $match[2];
        $second = (int) ($match[3] ?? 0);
    } elseif (preg_match('/^(\d{1,2})(?::(\d{2}))?\s*([ap])\.?m\.?$/iD', $text, $match)) {
        $hour = (int) $match[1];
        if ($hour < 1 || $hour > 12) return null;
        $hour = $hour % 12 + (strtolower($match[3]) === 'p' ? 12 : 0);
        $minute = (int) ($match[2] ?? 0);
        $second = 0;
    } else {
        return null;
    }
    if ($hour > 23 || $minute > 59 || $second > 59) return null;
    return sprintf('%02d:%02d', $hour, $minute)
        . ($second === 0 ? '' : sprintf(':%02d', $second));
}

/** Display valid times outside the original dropdown choices without guessing. */
function llama_place_report_clock_label(string $value): string
{
    if (!preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/D', $value, $match)) return $value;
    $hour = (int) $match[1];
    return sprintf('%d:%s', $hour % 12 ?: 12, $match[2])
        . (isset($match[3]) ? ':' . $match[3] : '')
        . ($hour < 12 ? ' AM' : ' PM');
}

/** Recognize retired transport/choice tokens without erasing free-text notes. */
function llama_place_report_is_retired_unknown_choice(array $field, mixed $raw): bool
{
    if ($raw === llama_place_report_unknown_token()) return true;
    if ($raw !== 'unknown') return false;
    return ($field['type'] ?? '') === 'tri'
        || (in_array($field['type'] ?? '', ['select', 'multiselect'], true)
            && (array_key_exists('unknown', (array) ($field['options'] ?? []))
                || array_key_exists('unknown', (array) ($field['legacy_values'] ?? []))));
}

/** Canonical answer contract. Transport tokens never become published facts. */
function llama_place_report_parse_answer(array $field, mixed $raw): array
{
    $key = (string) $field['key'];
    $type = (string) $field['type'];
    $label = rtrim((string) $field['label'], ' *');
    $invalid = static function (string $reason) use ($label): never {
        throw new InvalidArgumentException($label . ': ' . $reason);
    };
    // After the coordinated cutover, legacy Unknown transports are omissions,
    // never explicit observations. Keep pre-cutover compatibility for migration.
    $removeUnknown = llama_place_report_rating_min() === 0;
    if ($removeUnknown && llama_place_report_is_retired_unknown_choice($field, $raw)) {
        return ['state' => 'unanswered', 'value' => null];
    }
    if ($raw === llama_place_report_unknown_token()) {
        if (empty($field['allow_unknown'])) {
            $invalid('Unknown is not an available answer.');
        }
        return ['state' => 'unknown', 'value' => null];
    }
    if ($raw === null || $raw === '' || $raw === llama_place_report_unanswered_token()) {
        return ['state' => 'unanswered', 'value' => null];
    }
    if ($type === 'multiselect') {
        if (!is_array($raw) || !array_is_list($raw)) {
            $invalid('Choose a list of available answers.');
        }
        $values = [];
        $options = (array) ($field['options'] ?? []);
        foreach ($raw as $item) {
            if ($removeUnknown && llama_place_report_is_retired_unknown_choice($field, $item)) {
                continue;
            }
            if (!is_scalar($item) || !array_key_exists((string) $item, $options)) {
                $invalid('Choose only available answers.');
            }
            $values[(string) $item] = true;
        }
        if ($removeUnknown && $raw !== [] && $values === []) {
            return ['state' => 'unanswered', 'value' => null];
        }
        // An explicitly inapplicable guest setup cannot coexist with a
        // positive permitted setup. Validate on the server, not only via UI.
        if ($key === 'site_allowed_setups'
            && isset($values['not_applicable'])
            && count($values) > 1) {
            $invalid('Not applicable cannot be combined with camping setups.');
        }
        // An explicit empty set is a recorded scoped answer and stops inheritance.
        return ['state' => 'answered', 'value' => array_keys($values)];
    }
    if (!is_scalar($raw)) {
        $invalid('Enter one answer.');
    }
    $text = is_bool($raw) ? ($raw ? '1' : '0') : trim((string) $raw);
    if ($text === '') {
        return ['state' => 'unanswered', 'value' => null];
    }
    if ($key === 'place_rate_cards_json') {
        require_once dirname(__DIR__) . '/place-pricing.php';
        $value = json_encode(llama_pricing_validate($text), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } elseif (in_array($type, ['tri', 'checkbox'], true)) {
        if (!in_array($text, ['0', '1'], true)) {
            $invalid('Choose Yes or No.');
        }
        $value = $text === '1';
    } elseif ($type === 'rating' || $type === 'permission') {
        $allowed = $type === 'rating' ? llama_place_report_rating_values() : ['0','1','2','3'];
        if (!in_array($text, $allowed, true)) {
            $invalid('Choose an available answer.');
        }
        $value = (int) $text;
    } elseif (($field['precise_control'] ?? '') === 'time') {
        $value = llama_place_report_clock_value($field,$text);
        if ($value === null) $invalid('Enter a valid time or choose an available answer.');
    } elseif ($key==='stay_limit_days'&&preg_match('/^([1-9][0-9]{0,5}) nights?$/D',$text,$night)) {
        if ((int)$night[1]>100000) $invalid('Enter a number within the allowed range.');
        $value=$night[1].' nights';
    } elseif (($field['precise_control'] ?? '') === 'number'
        && llama_place_report_precise_legacy_value($field,$text)
        && !is_numeric(llama_place_report_precise_form_value($field,$text))) {
        $value = $text;
    } elseif ($type === 'number' || ($field['precise_control'] ?? '') === 'number') {
        if (!empty($field['precise_control'])) $text = llama_place_report_precise_form_value($field,$text);
        if (!is_numeric($text) || !is_finite((float) $text)) {
            $invalid('Enter a finite number.');
        }
        $value = (float) $text;
        if (isset($field['min']) && $value < (float) $field['min']
            || isset($field['max']) && $value > (float) $field['max']) {
            $invalid('Enter a number within the allowed range.');
        }
        if (($field['step'] ?? '') === '1' && floor($value) !== $value) {
            $invalid('Enter a whole number.');
        }
        if (isset($field['decimal_places']) && round($value, (int) $field['decimal_places']) !== $value) {
            $invalid('Enter no more than ' . (int) $field['decimal_places'] . ' decimal places.');
        }
        if (floor($value) === $value && abs($value) < PHP_INT_MAX) {
            $value = (int) $value;
        }
    } else {
        if ($key === 'site_type_of_use') {
            $text = llama_place_report_site_use_value($text);
        } elseif ($key === 'capacity_size_rating') {
            $text = llama_place_report_site_capacity_value($text);
        } elseif ($key === 'state') {
            $text = llama_place_report_state_value($text);
        }
        if ($type === 'select' && $key === 'type' && str_starts_with($text, 'Other: ')) {
            $text = 'other';
        }
        $text = llama_place_report_site_classification_value($field,$text);
        $clockValue = llama_place_report_clock_value($field, $text);
        if ($clockValue !== null) {
            $text = $clockValue;
        }
        if ($type === 'select' && $clockValue === null && empty($field['allow_custom'])
            && !array_key_exists($text, (array) ($field['options'] ?? []))
            && !array_key_exists($text, (array) ($field['legacy_values'] ?? []))) {
            // Imported physical measurements and group occupancy can fall
            // between preset dropdown increments. Preserve real counts,
            // including the 60-person capacity of a RIDB group shelter.
            $validMeasurement = str_ends_with($key, '_feet') && is_numeric($text)
                && is_finite((float) $text) && (float) $text >= 0 && (float) $text <= 10000;
            $validCapacity = $key === 'max_people' && ctype_digit($text)
                && (float) $text >= 1 && (float) $text <= 100000;
            if (!$validMeasurement && !$validCapacity) {
                $invalid('Choose an available answer.');
            }
        }
        if ($type === 'date') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
            if (!$date || $date->format('Y-m-d') !== $text) {
                $invalid('Enter a valid date.');
            }
        }
        if (in_array($key, ['season_begins', 'season_ends'], true)) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', '2000-' . $text);
            if (!$date || $date->format('m-d') !== $text) {
                $invalid('Enter a valid month and day as MM-DD.');
            }
        }
        if ($type === 'email' && !filter_var($text, FILTER_VALIDATE_EMAIL)) {
            $invalid('Enter a valid email address.');
        }
        if ($key === 'contact_phone') {
            if (preg_match('/[\x00-\x1F\x7F<>]/', $text) === 1
                || strlen(preg_replace('/\\D/', '', $text)) < 7) {
                $invalid('Enter a valid public phone number.');
            }
        }
        if ($key === 'contact_related_links') {
            $links = [];
            foreach (preg_split('/\\r\\n|\\r|\\n/', $text) ?: [] as $line) {
                $url = trim($line);
                if ($url === '') {
                    continue;
                }
                if (!filter_var($url, FILTER_VALIDATE_URL)
                    || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
                    || strlen($url) > 1000) {
                    $invalid('Enter one complete http or https URL per line.');
                }
                $links[$url] = true;
            }
            if (count($links) > 8) {
                $invalid('Enter no more than eight related links.');
            }
            $text = implode("\n", array_keys($links));
        }
        if ($type === 'url' && (!filter_var($text, FILTER_VALIDATE_URL)
            || !in_array(strtolower((string) parse_url($text, PHP_URL_SCHEME)), ['http','https'], true))) {
            $invalid('Enter a complete http or https URL.');
        }
        if (mb_strlen($text, 'UTF-8') > (int) ($field['maxlength'] ?? 5000)) {
            $invalid('The answer is too long.');
        }
        // Preserve old boolean answer envelopes and numeric SQL storage
        // while allowing the third, distinct seasonal water state.
        $value = in_array($key, ['amenity_potable_water','site_potable_water'], true)
            ? ($text === '2' ? 2 : $text === '1')
            : $text;
    }
    return ['state' => 'answered', 'value' => $value];
}

/**
 * Canonical answer envelope for a newly submitted report observation.
 *
 * This is deliberately independent of the current published answer. A Scout
 * may confirm the same value in a later report and that remains an Answered
 * observation. Unanswered is the only state that is omitted from a partial
 * report.
 *
 * @return array{
 *     state:string,
 *     value:mixed,
 *     recorded:bool,
 *     scoped_value:mixed
 * }
 */
function llama_place_report_submission_answer(
    array $field,
    mixed $raw
): array {
    $answer =
        llama_place_report_parse_answer(
            $field,
            $raw
        );

    $state =
        (string) $answer['state'];

    return [
        'state' =>
            $state,

        'value' =>
            $answer['value'],

        'recorded' =>
            $state !== 'unanswered',

        'scoped_value' =>
            $state === 'unknown'
                ? llama_place_report_unknown_token()
                : $answer['value'],
    ];
}

/** Convert a parsed answer to the existing scoped JSON representation. */
function llama_place_report_scoped_value(array $field, mixed $raw): mixed
{
    $answer =
        llama_place_report_submission_answer(
            $field,
            $raw
        );

    return $answer['scoped_value'];
}

/** Side-effect-free checks for the shared report-submission answer contract. */
function llama_place_report_submission_answer_contract_issues(): array
{
    $issues = [];

    $tri = [
        'key' => 'diagnostic_tri',
        'label' => 'Diagnostic Yes or No',
        'type' => 'tri',
        'allow_unknown' => true,
    ];

    $number = [
        'key' => 'diagnostic_number',
        'label' => 'Diagnostic Number',
        'type' => 'number',
        'min' => 0,
        'max' => 10,
    ];

    $multiselect = [
        'key' => 'diagnostic_list',
        'label' => 'Diagnostic List',
        'type' => 'multiselect',
        'options' => [
            'one' => 'One',
        ],
    ];

    $unanswered =
        llama_place_report_submission_answer(
            $tri,
            llama_place_report_unanswered_token()
        );

    if (
        $unanswered['state'] !== 'unanswered'
        || $unanswered['recorded'] !== false
        || $unanswered['value'] !== null
    ) {
        $issues[] =
            'Submission-answer Unanswered contract mismatch.';
    }

    $explicitNo =
        llama_place_report_submission_answer(
            $tri,
            '0'
        );

    if (
        $explicitNo['state'] !== 'answered'
        || $explicitNo['recorded'] !== true
        || $explicitNo['value'] !== false
    ) {
        $issues[] =
            'Submission-answer explicit No contract mismatch.';
    }

    $zero =
        llama_place_report_submission_answer(
            $number,
            '0'
        );

    if (
        $zero['state'] !== 'answered'
        || $zero['recorded'] !== true
        || $zero['value'] !== 0
    ) {
        $issues[] =
            'Submission-answer numeric zero contract mismatch.';
    }

    $unknown =
        llama_place_report_submission_answer(
            $tri,
            llama_place_report_unknown_token()
        );

    if (
        $unknown['state'] !== (llama_place_report_rating_min() === 0 ? 'unanswered' : 'unknown')
        || $unknown['recorded'] !== (llama_place_report_rating_min() !== 0)
        || $unknown['value'] !== null
        || $unknown['scoped_value'] !== (llama_place_report_rating_min() === 0
            ? null : llama_place_report_unknown_token())
    ) {
        $issues[] =
            'Submission-answer Unknown contract mismatch.';
    }

    $emptyList =
        llama_place_report_submission_answer(
            $multiselect,
            []
        );

    if (
        $emptyList['state'] !== 'answered'
        || $emptyList['recorded'] !== true
        || $emptyList['value'] !== []
    ) {
        $issues[] =
            'Submission-answer empty-list contract mismatch.';
    }

    return $issues;
}

/** Compare persisted representations without changing historical records. */
function llama_place_report_values_equal(mixed $left, mixed $right, ?array $field = null): bool
{
    if ($left === llama_place_report_unknown_token() || $right === llama_place_report_unknown_token()) {
        return $left === $right;
    }
    if ($left === null || $right === null) {
        return $left === $right;
    }
    $type = (string) ($field['type'] ?? '');
    if ($type === 'multiselect') {
        $left = llama_place_report_multiselect_values($left);
        $right = llama_place_report_multiselect_values($right);
        sort($left, SORT_STRING);
        sort($right, SORT_STRING);
        return $left === $right;
    }
    if (is_array($left) || is_array($right)) {
        return $left === $right;
    }
    if (($field['precise_control'] ?? '') === 'number') {
        $left = llama_place_report_precise_form_value($field, (string) $left);
        $right = llama_place_report_precise_form_value($field, (string) $right);
    }
    if ((in_array($type, ['number','rating','permission'], true)
        || ($field['precise_control'] ?? '') === 'number'
        || ($type === 'select' && str_ends_with((string) ($field['key'] ?? ''), '_feet')))
        && is_numeric($left) && is_numeric($right)) {
        return (float) $left === (float) $right;
    }
    if (is_bool($left)) { $left = $left ? '1' : '0'; }
    if (is_bool($right)) { $right = $right ? '1' : '0'; }
    if (($field['key'] ?? '') === 'site_type_of_use') {
        return llama_place_report_site_use_value((string) $left) === llama_place_report_site_use_value((string) $right);
    }
    if (($field['key'] ?? '') === 'capacity_size_rating') {
        return llama_place_report_site_capacity_value((string) $left) === llama_place_report_site_capacity_value((string) $right);
    }
    if (($field['key'] ?? '') === 'state') {
        return llama_place_report_state_value((string) $left) === llama_place_report_state_value((string) $right);
    }
    if ($field !== null && is_string($left) && is_string($right)) {
        $left=llama_place_report_site_classification_value($field,$left);
        $right=llama_place_report_site_classification_value($field,$right);
    }
    if ($field !== null && llama_place_report_is_clock_field($field)) {
        $leftClock = llama_place_report_clock_value($field, (string) $left);
        $rightClock = llama_place_report_clock_value($field, (string) $right);
        if ($leftClock !== null && $rightClock !== null) return $leftClock === $rightClock;
    }
    return (string) $left === (string) $right;
}

/** Visit metadata uses the same numeric input contract as every submission. */
function llama_place_report_visit_length_value(mixed $raw): ?string
{
    $answer = llama_place_report_parse_answer(llama_report_question('visit_length_of_stay'), $raw);
    return $answer['state'] === 'answered' && is_scalar($answer['value'])
        ? (string) $answer['value'] : null;
}

/** One form-value adapter for published data, proposals and scoped answers. */
function llama_place_report_answer_form_value(array $field, mixed $value, bool $unknown = false): mixed
{
    if ($unknown || $value === llama_place_report_unknown_token()) {
        return llama_place_report_unknown_token();
    }
    if (($field['type'] ?? '') === 'multiselect') {
        return llama_place_report_multiselect_values($value);
    }
    if ($value === null) {
        return in_array($field['type'], ['tri','permission','rating'], true)
            ? llama_place_report_unanswered_token() : '';
    }
    if (($field['key'] ?? '') === 'site_type_of_use') {
        return llama_place_report_site_use_value((string) $value);
    }
    if (($field['key'] ?? '') === 'state' && is_scalar($value)) {
        return llama_place_report_state_value((string) $value);
    }
    if (($field['key'] ?? '') === 'capacity_size_rating' && is_scalar($value)) {
        return llama_place_report_site_capacity_value((string) $value);
    }
    if (is_string($value)) $value=llama_place_report_site_classification_value($field,$value);
    if (!empty($field['precise_control']) && is_scalar($value)) {
        return llama_place_report_precise_form_value($field,(string)$value);
    }
    if (is_string($value) && llama_place_report_is_clock_field($field)) {
        return llama_place_report_clock_value($field, $value) ?? $value;
    }
    return is_bool($value) ? ($value ? '1' : '0') : (string) $value;
}

/** Registered writable fields for an existing reporting target. */
function llama_place_report_fields_for_scope(string $scope): array
{
    if (!in_array($scope, ['place','area','site'], true)) {
        throw new InvalidArgumentException('Invalid reporting scope.');
    }
    return array_filter(llama_report_questions(), static fn(array $field): bool =>
        empty($field['derived']) && in_array($scope, (array) $field['report_scopes'], true));
}

/** Adapt the former path-based update form without duplicating its workflow. */
function llama_place_report_legacy_update_input(array $input): array
{
    if (!isset($input['change_fields'])) { return $input; }
    foreach ((array) $input['change_fields'] as $path) {
        if (!is_string($path)) { throw new InvalidArgumentException('Invalid update field.'); }
        $field = llama_place_report_field_by_storage($path);
        if (!$field) { throw new InvalidArgumentException('Unsupported update field.'); }
        $raw = $input['field_value'][$path] ?? null;
        $input[$field['key']] = $raw === '__NULL__' ? llama_place_report_unanswered_token() : $raw;
    }
    return $input;
}

function llama_scoped_report_values_from_data(array $data): array
{
    $values = [];

    foreach (
        llama_report_questions()
        as $fieldKey => $field
    ) {
        $fieldKey =
            (string) $fieldKey;

        $state =
            llama_place_report_answer_state(
                $data,
                $fieldKey
            );

        if ($state === 'unknown') {
            $values[$fieldKey] =
                llama_place_report_unknown_token();

            continue;
        }

        if ($state !== 'answered') {
            continue;
        }

        $values[$fieldKey] =
            llama_place_report_form_value_from_data(
                $data,
                $fieldKey
            );
    }

    return $values;
}


/** HTML checkboxes and sets omit unchecked controls; only declared controls clear. */
function llama_place_report_expand_presence(array $input): array
{
    foreach ((array) ($input['_report_present'] ?? []) as $key => $present) {
        $field = llama_report_question((string) $key);
        if (!$field || array_key_exists($key, $input) || (string) $present !== '1') { continue; }
        if ($field['type'] === 'checkbox') { $input[$key] = '0'; }
        if ($field['type'] === 'multiselect') { $input[$key] = []; }
    }
    foreach ((array) ($input['_report_unknown'] ?? []) as $key => $selected) {
        $field = llama_report_question((string) $key);
        if ($field && !empty($field['allow_unknown']) && (string) $selected === '1') {
            $input[$key] = llama_place_report_unknown_token();
        }
    }
    return $input;
}

function llama_place_report_metadata(array $input, string $key): mixed
{
    $field = llama_place_report_fields()[$key] ?? null;
    if (!$field) { throw new InvalidArgumentException('Invalid report metadata.'); }
    return llama_place_report_parse_answer($field, $input[$key] ?? null)['value'];
}

function llama_place_report_mirror_value(mixed $value, string $transform): mixed
{
    if ($transform === 'identity') {
        return $value;
    }

    if ($transform === 'toilet_presence') {
        if (in_array($value, ['pit', 'flush', 'portable', 'present_unknown_type'], true)) {
            return true;
        }

        if ($value === 'no') {
            return false;
        }

        return null;
    }

    if (!is_numeric($value)) {
        return null;
    }

    return (float) $value >= 4
        ? true
        : ((float) $value <= 2 && (float) $value >= llama_place_report_rating_min()
            ? false
            : null);
}

function llama_place_report_derive_compatibility(array $data, ?array $changedKeys = null): array
{
    foreach (llama_place_report_fields() as $key => $field) {
        if (empty($field['compatibility_mirror'])) { continue; }
        if ($changedKeys !== null && !in_array($key, $changedKeys, true)) { continue; }
        if (!llama_place_report_has_path($data, $field['storage'])) { continue; }
        $value = llama_place_report_get_path($data, $field['storage']);
        if ($changedKeys === null && $value === null) { continue; }
        $mirror = $field['compatibility_mirror'];
        llama_place_report_set_path($data, $mirror['storage'],
            llama_place_report_mirror_value($value, $mirror['transform']));
    }
    return $data;
}

/** Compare canonical values and explicit Unknown, preserving untouched legacy mirrors. */
function llama_place_report_changed_keys(array $before, array $after, array $keys): array
{
    $changed = [];
    foreach ($keys as $key) {
        $field = llama_report_question((string) $key);
        if (!$field) { continue; }
        if (llama_place_report_answer_state($before, $key) !== llama_place_report_answer_state($after, $key)
            || !llama_place_report_values_equal(llama_place_report_get_path($before, $field['storage']),
                llama_place_report_get_path($after, $field['storage']), $field)) {
            $changed[] = $key;
        }
    }
    return $changed;
}
