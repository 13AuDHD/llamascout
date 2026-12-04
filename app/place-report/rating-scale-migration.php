<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/place-report.php';
require_once dirname(__DIR__) . '/resource-experience.php';

/**
 * Issue #367 pre-launch migration contract.
 *
 * Do not apply this conversion to a live answer after enabling the new scale.
 * Old 1 means the former minimum; new 1 is a distinct, valid rating.
 * Only an explicitly identified legacy dataset may enter the conversion.
 */
function llama_rating_scale_migration_inventory(): array
{
    $questions = [];
    $paths = [];
    $columns = [];
    foreach (llama_place_report_fields() as $key => $field) {
        if (($field['type'] ?? '') !== 'rating' || !empty($field['derived'])) {
            continue;
        }
        $path = (string) $field['storage'];
        $questions[$key] = $path;
        if ($path !== '') {
            $paths[$path] = $key;
        }
        if (!empty($field['scoped_only_storage'])) {
            continue;
        }
        $storage = llama_place_report_storage_definition($field);
        if (!$storage) {
            continue;
        }
        $id = $storage['table'] . '.' . $storage['column'] . ':' . ($storage['period'] ?? '');
        $columns[$id] = $storage;
    }

    // Fail closed if a rating shares a storage path with an unrelated
    // non-rating field. Never silently migrate a Yes/No or a measurement.
    foreach (llama_place_report_fields() as $field) {
        if (($field['type'] ?? '') !== 'rating' && isset($paths[$field['storage'] ?? ''])) {
            throw new LogicException('Rating migration has a mixed-type storage path: ' . $field['storage']);
        }
    }

    $resources = [];
    foreach (llama_resource_experience_manifest() as $service => $groups) {
        foreach ($groups as $group => $definition) {
            foreach ($definition['questions'] as $key => $field) {
                if (($field['type'] ?? '') === 'rating') {
                    $resources[$service][$group][$key] = true;
                }
            }
        }
    }
    return [
        'questions' => $questions,
        'paths' => $paths,
        'columns' => $columns,
        'resource_occurrences' => $resources,
    ];
}

/** Explicitly versioned choices; existing writers keep their legacy scale until cutover. */
function llama_rating_scale_choices(bool $legacy): array
{
    return $legacy ? ['1', '2', '3', '4', '5'] : ['0', '1', '2', '3', '4', '5'];
}

/** Preserve the string form used by legacy scoped and Resource JSON. */
function llama_rating_scale_convert_legacy_value(mixed $value, bool $isRating): mixed
{
    if (!$isRating) {
        return $value;
    }
    if ($value === 1 || $value === 1.0) {
        return 0;
    }
    if (is_string($value) && preg_match('/^1(?:\.0+)?$/D', $value) === 1) {
        return '0';
    }
    return $value;
}

/**
 * Convert a flat, explicitly legacy key-addressed or storage-path-addressed
 * answer map. This is not a recursive search/replace over arbitrary JSON.
 * The special Unknown token is removed only for a registered answer.
 */
function llama_rating_scale_convert_legacy_map(array $values, array $fields, array $ratingKeys): array
{
    foreach ($values as $key => $value) {
        if (!isset($fields[$key])) {
            continue;
        }
        if ($value === llama_place_report_unknown_token()) {
            unset($values[$key]);
            continue;
        }
        $values[$key] = llama_rating_scale_convert_legacy_value($value, isset($ratingKeys[$key]));
    }
    return $values;
}

/**
 * Convert old Resource Experience service/group/question maps using the
 * exact manifest occurrence. A free-text note saying "unknown" is not an
 * Unknown choice and must not be erased.
 */
function llama_rating_scale_convert_legacy_resource(array $experience, array $manifest): array
{
    foreach ($experience as $service => &$groups) {
        if (!is_array($groups)) continue;
        foreach ($groups as $group => &$answers) {
            if (!is_array($answers)) continue;
            foreach ($answers as $key => $value) {
                $field = $manifest[$service][$group]['questions'][$key] ?? null;
                if (!$field) continue;
                if (($field['type'] ?? '') === 'tri' && $value === 'unknown') {
                    unset($answers[$key]);
                    continue;
                }
                $answers[$key] = llama_rating_scale_convert_legacy_value(
                    $value, ($field['type'] ?? '') === 'rating'
                );
            }
        }
        unset($answers);
    }
    unset($groups);
    return $experience;
}

/**
 * Typed historical definitions come from the schema snapshot, not today's
 * active inventory. This also identifies retired rating questions without
 * interpreting any categorical field whose name happens to contain rating.
 */
function llama_rating_scale_snapshot_rating_keys(array $schema): array
{
    $keys = [];
    foreach (($schema['fields'] ?? []) as $key => $field) {
        if (is_array($field) && ($field['type'] ?? '') === 'rating') {
            $keys[$key] = true;
        }
    }
    return $keys;
}

/** Legacy submission payloads carry a nested storage tree and Unknown keys. */
function llama_rating_scale_convert_legacy_report_data(array $data, array $fields): array
{
    $unknown = array_fill_keys(llama_place_report_unknown_fields($data), true);
    foreach ($unknown as $key => $_) {
        if (!isset($fields[$key]) || empty($fields[$key]['storage'])) {
            throw new LogicException('Unknown answer without a verified schema definition: ' . $key);
        }
    }
    foreach ($fields as $key => $field) {
        $path = (string) ($field['storage'] ?? '');
        if ($path === '') continue;
        $value = llama_place_report_get_path($data, $path);
        if (isset($unknown[$key]) || $value === llama_place_report_unknown_token()) {
            llama_place_report_set_path($data, $path, null);
        } elseif ($value !== null && ($field['type'] ?? '') === 'rating') {
            llama_place_report_set_path($data, $path, llama_rating_scale_convert_legacy_value($value, true));
        }
    }
    unset($data['_answer_state']);
    return $data;
}

/** Row-based canonical current/history ledgers have explicit answer state.
 * The caller must handle removal and recompute any immutable report digest
 * as part of the eventual transactional migration. Never write these here.
 */
function llama_rating_scale_convert_legacy_answer(string $state, mixed $value, bool $isRating): ?array
{
    if ($state === 'unknown' || $state === 'unanswered') return null;
    if ($state !== 'answered') {
        throw new InvalidArgumentException('Unrecognized legacy answer state: ' . $state);
    }
    return ['state' => 'answered', 'value' => llama_rating_scale_convert_legacy_value($value, $isRating)];
}
