<?php

declare(strict_types=1);

/* Canonical field registry assembled from smaller section files. */

/**
 * Temporary full-question inventory review.
 *
 * Do not use Place type, conditional parent answers, or selected Site as
 * reasons to hide questions during the owner's questionnaire audit.
 * The original applicability rules remain in their source modules and can
 * be reinstated by switching this off after review.
 *
 * This is a presentation/applicability switch, NOT a storage/scope migration.
 * Existing permission checks and Place/Area/Site write ownership still apply.
 */
function llama_place_report_full_inventory_review_enabled(): bool
{
    return false;
}

/**
 * Retired question keys remain readable in historical records but do not
 * appear in active forms, completion, or moderation question inventories.
 * Retire a question here without deleting its historical answer data.
 */
function llama_place_report_retired_question_keys(): array
{
    return [
        // Old length questions mixed distinct measurements. Do not reinterpret
        // their historical answers as one of the new precise limits.
        'max_vehicle_length_feet',
        'max_rv_length_feet',

        // Reservations link belongs to Basic; extra vehicles to Rates & Closures.
        'reservation_url',
        'extra_vehicle_fee',

        // Retired Getting There questions. Historical values remain readable
        // in old reports/storage, but these definitions are no longer active.
        'approach_width_restricted',
        'approach_narrowest_width_feet',
        'road_overall_difficulty',
        'road_stress',
        'access_summary',
        'approach_restriction_details',
        'approach_access_info_url',
        'approach_year_round',
        'approach_seasonal_closure',
        'approach_closure_month',
        'approach_closure_day',
        'approach_reopening_month',
        'approach_reopening_day',
        'approach_seasonal_restrictions',
        'approach_road_conditions_url',

        // Obsolete Place-level accessibility questions. Accessibility now
        // belongs only to Site questions in the approved questionnaire.
        'place_accessible',
        'shared_accessible_facilities',
        'shared_accessible_facility_types',
        'amenity_accessible_showers',

        // Retired unapproved Camping & Overnight Stays questions.
        'tent_camping_allowed',
        'rv_camping_allowed',
        'car_truck_camping',
        'overnight_restrictions',
        'camping_conditional_details',
        'overnight_vehicle_tent_permit_url',

        // Retired unapproved Rules & Restrictions helpers.
        'fire_activities_conditional_details',
        'camping_permit_url',

        // Retired unapproved Place amenity leftovers.
        'amenity_none',
        'amenity_recycling',
        'amenity_electricity',
        'amenity_water_filling_station',
        'amenity_trailhead_parking',

        // Retired unapproved Site parking leftovers.
        'double_driveway',
        'hike_in_distance_feet',
        'site_access_difficulty',
        'trailer_suitable',

        // Retired hidden Site hookup parent. The approved Hookups question now
        // owns Electrical Service, Water Hookup, and Sewer Hookup directly.
        'hookup_electric',

        // Retired unapproved sensory leftovers superseded by the approved
        // Daytime, Nighttime, and Specific Sensory questions.
        'sensory_road_noise',
        'sensory_human_activity',

        // Keep the approved Cliff Exposure safety observation active;
        // its historical answer key and warning rule are already canonical.
        'warning_motorized_recreation_traffic',

        // Retired unapproved Experience & Recommendations leftovers.
        'experience_night_sky',
        'experience_overnight_comfort',
        'experience_extended_stay_comfort',
        'experience_remote_work',
        'recommended_quiet_evening',
        'recommended_sensory_retreat',
        'recommended_stargazing',

        // Retired unsupported Getting There restriction summary.
        'approach_access_restrictions',
    ];
}

function llama_place_report_fields(): array
{
    static $registry = null;
    if ($registry !== null) {
        return $registry;
    }
    $distance = llama_place_report_distance_options();
    $f = [];

    $add = static function (
        string $key,
        string $label,
        string $section,
        string $type,
        string $storage,
        array $extra = []
    ) use (&$f): void {
        // Retire a question once, by key. No interface gets to revive it
        // independently, and its historical answers stay untouched.
        if (in_array($key, llama_place_report_retired_question_keys(), true)
            || !empty($extra['retired'])) {
            return;
        }
        $f[$key] = array_merge(
            [
                'key' => $key,
                'label' => $label,
                'section' => $section,
                'type' => $type,
                'storage' => $storage,
                'points_categories' => [],
                'allow_unknown' => false,
                'counts_toward_completion' => true,
                'completion_group' => null,
                'min_characters' => 0,
                'applicable_if' => [],
                'derived' => false,
            ],
            $extra
        );
    };

    /*
     * ---------------------------------------------------------
     * 1. Register every canonical field first.
     * ---------------------------------------------------------
     *
     * Applicability must never depend on whether a field happened to be
     * registered before or after the applicability pass.
     */
    llama_place_report_add_basic_location_fields($add);
    llama_place_report_add_site_fields($add);
    llama_place_report_add_experience_fields($f, $add, $distance);

    require_once __DIR__ . '/fields-source-context.php';
    llama_place_report_add_source_context_fields($add);

    require_once __DIR__ . '/fields-road-conditions.php';
    llama_place_report_add_road_condition_questions($add);

    require_once __DIR__ . '/fields-road-access-additions.php';
    llama_place_report_add_road_access_questions($add);

    require_once __DIR__ . '/fields-road-seasonal.php';
    llama_place_report_add_road_seasonal_questions($add);

    require_once __DIR__ . '/fields-road-restrictions.php';
    llama_place_report_add_road_restriction_questions($add);

    require_once __DIR__ . '/fields-seasons.php';
    llama_place_report_add_season_fields($f, $add);

    llama_place_report_add_summary_fields($f, $add);

    require_once __DIR__ . '/flow-conditions.php';
    llama_place_report_add_flow_condition_fields($f, $add);

    require_once __DIR__ . '/flow-permissions.php';
    llama_place_report_add_permission_fields($f, $add);

    require_once __DIR__ . '/fields-place-overnight.php';
    llama_place_report_add_overnight_permission_fields($add);

    require_once __DIR__ . '/fields-place-shared-amenities.php';
    llama_place_report_add_shared_amenity_fields($f, $add);

    require_once __DIR__ . '/fields-place-rules.php';
    llama_place_report_add_place_rules_fields($add);

    require_once __DIR__ . '/fields-place-operating.php';
    llama_place_report_add_operating_fields($add);

    // Register custom questions last so they cannot be silently replaced
    // by a legacy module that happens to use the same key.
    require_once __DIR__ . '/question-custom.php';
    $registerCustom = static function (
        string $key,
        string $label,
        string $section,
        string $type,
        string $storage,
        array $extra = []
    ) use (&$f, $add): void {
        if (isset($f[$key])) {
            throw new LogicException('Duplicate Scout Report question key: ' . $key);
        }
        $add($key, $label, $section, $type, $storage, $extra);
    };
    llama_report_register_custom_questions($registerCustom);
    require_once __DIR__ . '/questions-area-approved.php';
    llama_report_register_approved_area_questions($registerCustom);
    /*
     * ---------------------------------------------------------
     * 2. Apply behavior only after the registry is complete.
     * ---------------------------------------------------------
     */
    llama_place_report_apply_applicability($f);

    llama_place_report_apply_flow_conditions($f);

    llama_place_report_apply_permission_applicability(
        $f
    );

    llama_place_report_apply_road_hazard_dependencies($f);

    require_once __DIR__ . '/flow-metadata.php';
    llama_place_report_apply_flow_metadata($f);

    require_once __DIR__ . '/flow-pricing.php';

    foreach (llama_place_report_pricing_semantics() as $key => $pricingMeta) {
        if (!isset($f[$key])) {
            continue;
        }

        $f[$key]['pricing'] = $pricingMeta;
    }

    require_once __DIR__ . '/flow-access-options.php';
    llama_place_report_apply_access_options($f);

    foreach (
        [
            'landscape_primary',
            'landscape_details',
            'landscape_views',
        ]
        as $key
    ) {
        if (isset($f[$key])) {
            $f[$key]['wide'] = false;
        }
    }

    foreach (
        [
            'entrance_facility_fee',
            'parking_fee',
        ]
        as $key
    ) {
        if (isset($f[$key])) {
            $f[$key]['display_section'] =
                'location';
        }
    }

    /*
     * ---------------------------------------------------------
     * 3. Apply presentation metadata.
     * -----------------------------------------------------------
     */
    require_once __DIR__ . '/flow-layout.php';
    llama_place_report_apply_layout_metadata($f);
    llama_place_report_apply_place_rules_metadata($f);
    llama_place_report_apply_operating_metadata($f);

    require_once __DIR__ . '/flow-site-selection.php';
    llama_place_report_apply_site_selection_metadata($f);

    require_once __DIR__ . '/flow-site-parking.php';
    llama_place_report_apply_site_parking_metadata($f);

    require_once __DIR__ . '/flow-site-equipment.php';
    llama_place_report_apply_site_equipment_metadata($f);

    require_once __DIR__ . '/flow-site-experience.php';
    llama_place_report_apply_site_experience_metadata($f);

    require_once __DIR__ . '/flow-site-accessibility.php';
    llama_place_report_apply_site_accessibility_metadata($f);

    require_once __DIR__ . '/flow-site-notes.php';
    llama_place_report_apply_site_notes_metadata($f);

    require_once __DIR__ . '/flow-form-cleanup.php';
    llama_place_report_apply_form_cleanup_metadata($f);

    // Site type applicability follows metadata so parent rules are not overwritten.
    llama_place_report_apply_camping_profiles($f);
    llama_place_report_apply_fee_rule_matrix($f);
    llama_place_report_apply_accessibility_safety_matrix($f);

    /*
     * The shared form consumes registry order directly. Reorder only after
     * every presentation-metadata pass has finished so every field-driven
     * consumer sees the same final sequence.
     */
    llama_place_report_reorder_layout_fields(
        $f
    );

    /*
     * ----------------------------------------------------------
     * 4. Apply ownership last.
     * ---------------------------------------------------------
     */
    require_once __DIR__ . '/flow-scopes.php';
    llama_place_report_apply_flow_scopes($f);

    /*
     * Publish the approved question identity and ordering only after all
     * registration, presentation, and ownership passes have completed.
     * Consumers must use these final values rather than recomputing them.
     * Legacy fields remain registered without an approved question slot.
     */
    $approvedQuestions = llama_place_report_approved_question_lookup();
    $approvedGroupPages = llama_place_report_approved_group_page_lookup();
    $approvedQuestionVisibility =
        llama_place_report_approved_question_visibility();
    $approvedCompoundComponents =
        llama_place_report_approved_compound_component_lookup();

    foreach ($f as $key => &$field) {
        $approved = $approvedQuestions[$key] ?? null;

        // New V3 questions can opt into an existing report group and
        // visibility directly in their registration metadata. Existing
        // PDF-approved questions retain their exact authoritative order.
        // No second question inventory or display file needs editing.
        if ($approved === null && isset($field['report_group'])) {
            $groupKey = (string) $field['report_group'];
            $visibility = (string) ($field['report_visibility'] ?? '');
            $groups = llama_place_report_approved_question_groups();
            if (!isset($groups[$groupKey])
                || !in_array($visibility, ['public', 'community'], true)) {
                throw new LogicException(
                    'Question ' . $key . ' needs an existing report group and valid report_visibility.'
                );
            }
            $approved = [
                'group' => $groupKey,
                'group_label' => (string) $groups[$groupKey][0],
                'position' => PHP_INT_MAX,
            ];
        }

        $page =
            $approved !== null
                ? ($approvedGroupPages[$approved['group']] ?? null)
                : null;

        $field['approved_question_group'] = $approved['group'] ?? null;
        $field['approved_question_group_label'] = $approved['group_label'] ?? null;
        $field['approved_question_position'] = $approved['position'] ?? null;
        $field['approved_question'] = $approved !== null;
        $field['approved_report_page'] = $page['page'] ?? null;
        $field['approved_report_page_label'] = $page['page_label'] ?? null;
        $field['approved_accent_role'] = $page['accent_role'] ?? null;
        $field['approved_visibility'] =
            $approved !== null
                ? ($approvedQuestionVisibility[$key] ?? $field['report_visibility'] ?? null)
                : null;

        $compound =
            $approvedCompoundComponents[$key]
            ?? null;

        $field['approved_compound_question'] =
            $compound['compound_key']
            ?? null;

        $field['approved_compound_question_label'] =
            $compound['compound_label']
            ?? null;

        $field['approved_compound_component_role'] =
            $compound['role']
            ?? null;

        $field['approved_compound_component_label'] =
            $compound['component_label']
            ?? null;
    }
    unset($field);

    // Existing SQL booleans retain 0/1. Active Yes/No questions also support
    // unanswered and explicit Unknown through the canonical answer-state list.
    foreach ($f as &$field) {
        if ($field['type'] === 'checkbox') {
            $field['legacy_checkbox'] = true;
            $field['type'] = 'tri';
            $field['allow_unknown'] = true;
        }
    }
    unset($field);
    // Taxonomy selectors intentionally support a typed Other value and
    // state-specific managers populated by the existing shared browser UI.
    $f['land_manager']['allow_custom'] = true;
    $f['land_type']['allow_custom'] = true;
    // Keep every approved question visible regardless of Place type or
    // conditional parent answers during the question inventory review.
    // Original rule definitions remain untouched in their individual modules.
    if (llama_place_report_full_inventory_review_enabled()) {
        foreach ($f as &$field) {
            $field['applicable_if'] = [];
        }
        unset($field);
    }

    // The rating scale is part of the versioned questionnaire schema.
    foreach ($f as &$field) {
        if ($field['type'] === 'rating') $field = llama_place_report_rating_metadata($field);
    }
    unset($field);
    require_once __DIR__ . '/precise-inputs.php';
    foreach ($f as $key => $field) {
        $f[$key] = llama_place_report_precise_metadata($field + ['key' => $key]);
    }
    // Never synthesize extra answers into retired storage columns.
    return $registry = $f;
}

/**
 * Resolve a canonical question from its published storage path.
 *
 * Preserve the first registered definition when legacy keys share a path,
 * matching the existing Suggest an Update lookup behavior.
 */
function llama_place_report_field_by_storage(string $storage): ?array
{
    static $index = null;
    if ($index === null) {
        $index = [];
        foreach (llama_place_report_fields() as $field) {
            if (empty($field['approved_question']) || !empty($field['derived'])) {
                continue;
            }
            $path = (string) ($field['storage'] ?? '');
            if ($path !== '' && !array_key_exists($path, $index)) {
                $index[$path] = $field;
            }
        }
    }
    return $index[$storage] ?? null;
}


/**
 * Resolve canonical report storage to its published Place table/column.
 * Submission-only metadata intentionally has no published Place target.
 * This is shared mapping metadata, not a database write.
 */
function llama_place_report_storage_definition(array $field): ?array
{
    $storage = (string) ($field['storage'] ?? '');
    if (in_array($storage, ['name','type','description','latitude','longitude','elevation_feet',
        'road','city','county','state','region','land_manager','land_type','access_summary','sensory_summary'], true)) {
        return ['table' => 'places', 'column' => $storage];
    }
    foreach (['daytime','nighttime'] as $period) {
        $prefix = 'sensory.' . $period . '.';
        if (str_starts_with($storage, $prefix)) {
            return ['table' => 'place_sensory', 'column' => substr($storage, strlen($prefix)), 'period' => $period];
        }
    }
    foreach (['details.' => 'place_details', 'amenities.' => 'place_amenities',
        'connectivity.' => 'place_connectivity', 'sensory.details.' => 'place_sensory_details',
        'rules.' => 'place_rules', 'experience.' => 'place_experience'] as $prefix => $table) {
        if (str_starts_with($storage, $prefix)) {
            return ['table' => $table, 'column' => substr($storage, strlen($prefix))];
        }
    }
    return null;
}


/** Canonical index of publishable Place answer definitions. */
function llama_place_report_published_definitions(): array
{
    $definitions = [];

    foreach (
        llama_place_report_fields()
        as $key => $field
    ) {
        if (empty($field['approved_question']) || !empty($field['derived'])) {
            continue;
        }

        $storageDefinition =
            llama_place_report_storage_definition(
                $field
            );

        if (!$storageDefinition) {
            continue;
        }


        $storage =
            (string) $field['storage'];


        // Preserve the first definition for shared legacy storage paths.
        if (array_key_exists($storage, $definitions)) {
            continue;
        }

        $definitions[$storage] =
            array_merge(
                $storageDefinition,
                [
                    'shared' =>
                        $field,

                    'key' =>
                        (string) $key,

                    'label' =>
                        (string) (
                            $field['label']
                            ?? $key
                        ),

                    'section' =>
                        (string) (
                            $field['section']
                            ?? 'other'
                        ),

                    'type' =>
                        (string) (
                            $field['type']
                            ?? 'text'
                        ),
                ]
            );
    }


    return $definitions;
}

