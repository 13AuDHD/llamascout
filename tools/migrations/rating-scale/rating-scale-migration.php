<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__,3) . '/app/place-report.php';
require_once dirname(__DIR__,3) . '/app/resource-experience.php';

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
        if (($field['type'] ?? '') !== 'rating' || (!empty($field['derived']) && empty($field['historical_rating']))) {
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

/**
 * Migration-only catalog of retired question identities. Never expose
 * these as active questions. Paths are the original storage paths, not
 * replacements with superficially similar names. The 2026-12-04
 * production structure export confirms the physical columns.
 */
function llama_rating_migration_retired_fields(): array
{
    $definitions = [
        'max_vehicle_length_feet'=>['select','details.max_vehicle_length_feet'],
        'max_rv_length_feet'=>['select','details.max_rv_length_feet'],
        'reservation_url'=>['url','rules.reservation_url'],
        'extra_vehicle_fee'=>['number','rules.extra_vehicle_fee'],
        'approach_width_restricted'=>['tri','details.approach_width_restricted'],
        'approach_narrowest_width_feet'=>['select','details.approach_narrowest_width_feet'],
        'road_overall_difficulty'=>['rating','details.road_overall_difficulty'],
        'road_stress'=>['rating','details.road_stress'],
        'access_summary'=>['textarea','access_summary'],
        'approach_restriction_details'=>['textarea','details.approach_restriction_details'],
        'approach_access_info_url'=>['url','details.approach_access_info_url'],
        'approach_year_round'=>['tri','details.approach_year_round'],
        'approach_seasonal_closure'=>['tri','details.approach_seasonal_closure'],
        'approach_closure_month'=>['select','details.approach_closure_month'],
        'approach_closure_day'=>['select','details.approach_closure_day'],
        'approach_reopening_month'=>['select','details.approach_reopening_month'],
        'approach_reopening_day'=>['select','details.approach_reopening_day'],
        'approach_seasonal_restrictions'=>['textarea','details.approach_seasonal_restrictions'],
        'approach_road_conditions_url'=>['url','details.approach_road_conditions_url'],
        'place_accessible'=>['tri','details.place_accessible'],
        'shared_accessible_facilities'=>['tri','amenities.shared_accessible_facilities'],
        'shared_accessible_facility_types'=>['multiselect','amenities.shared_accessible_facility_types'],
        'amenity_accessible_showers'=>['tri','amenities.accessible_showers'],
        'tent_camping_allowed'=>['tri','rules.tent_camping_allowed'],
        'rv_camping_allowed'=>['tri','rules.rv_camping_allowed'],
        'car_truck_camping'=>['tri','rules.car_truck_camping'],
        'overnight_restrictions'=>['textarea','rules.overnight_restrictions'],
        'camping_conditional_details'=>['textarea','rules.camping_conditional_details'],
        'overnight_vehicle_tent_permit_url'=>['url','rules.overnight_vehicle_tent_permit_url'],
        'fire_activities_conditional_details'=>['textarea','rules.fire_activities_conditional_details'],
        'camping_permit_url'=>['url','rules.camping_permit_url'],
        'amenity_none'=>['tri','amenities.none'],
        'amenity_recycling'=>['tri','amenities.recycling'],
        'amenity_electricity'=>['tri','amenities.electricity'],
        'amenity_water_filling_station'=>['tri','amenities.water_filling_station'],
        'amenity_trailhead_parking'=>['tri','amenities.trailhead_parking'],
        'double_driveway'=>['tri','details.double_driveway'],
        'hike_in_distance_feet'=>['select','details.hike_in_distance_feet'],
        'site_access_difficulty'=>['rating','details.site_access_difficulty'],
        'trailer_suitable'=>['tri','details.trailer_suitable'],
        'hookup_electric'=>['tri','details.hookup_electric'],
        'sensory_road_noise'=>['rating','sensory.details.road_noise'],
        'sensory_human_activity'=>['rating','sensory.details.human_activity'],
        'warning_motorized_recreation_traffic'=>['tri','details.warning_motorized_recreation_traffic'],
        'experience_night_sky'=>['rating','experience.night_sky'],
        'experience_overnight_comfort'=>['rating','experience.overnight_comfort'],
        'experience_extended_stay_comfort'=>['rating','experience.extended_stay_comfort'],
        'experience_remote_work'=>['rating','experience.remote_work'],
        'recommended_quiet_evening'=>['tri','experience.recommended_quiet_evening'],
        'recommended_sensory_retreat'=>['tri','experience.recommended_sensory_retreat'],
        'recommended_stargazing'=>['tri','experience.recommended_stargazing'],
        'approach_access_restrictions'=>['textarea','details.approach_access_restrictions'],
    ];
    $fields=[];
    foreach (llama_place_report_retired_question_keys() as $key) {
        if (!isset($definitions[$key])) throw new LogicException('Retired question requires a migration definition: '.$key);
        [$type,$path]=$definitions[$key];
        $fields[$key]=['key'=>$key,'label'=>$key,'type'=>$type,'storage'=>$path,
            'allow_unknown'=>true,'migration_retired'=>true];
        if ($key==='amenity_none') $fields[$key]['scoped_only_storage']=true;
    }
    return $fields;
}

function llama_rating_migration_fields(): array
{
    return llama_place_report_fields()+llama_rating_migration_retired_fields();
}
