<?php

declare(strict_types=1);

/** Approved road-condition facts, using the existing road-access scoring group. */
function llama_place_report_add_road_condition_questions(callable $add): void
{
    $common = [
        'allow_unknown' => true,
        'points_categories' => ['road_access'],
    ];

    // One stored pill selection controls which existing severity fields appear.
    // Unknown is intentionally an option pill here, so do not also render the
    // generic multiselect Unknown checkbox.
    $hazardCommon = $common;
    $hazardCommon['allow_unknown'] = false;

    $add('approach_road_hazards', 'Road Hazards Present', 'road_access',
        'multiselect', 'details.approach_road_hazards', $hazardCommon + [
            'options' => [
                'approach_deep_ruts' => 'Deep ruts',
                'rocks' => 'Rocks',
                'washboards' => 'Washboards',
                'potholes' => 'Potholes',
                'mud_risk' => 'Mud',
                'sand_depth' => 'Sand',
                'steep_grades' => 'Steep grades',
                'drop_off_exposure' => 'Drop-offs',
                'water_crossings' => 'Water crossings',
                'downed_tree_risk' => 'Downed Tree Risk',
                'none' => 'None',
                'unknown' => 'Unknown',
            ],
            'summary' => 'Select hazards',
            'wide' => true,
        ]);

    $add('approach_road_condition', 'Road condition', 'road_access', 'rating',
        'details.approach_road_condition', $common + [
            'low' => 'Very poor',
            'high' => 'Excellent',
        ]);

    foreach ([
        'sand_depth' => ['Sand depth', 'Shallow', 'Very deep'],
        'water_crossing_depth' => ['Water crossing depth', 'Shallow', 'Very deep'],
        'downed_tree_severity' => ['Downed tree severity', 'Minor', 'Severe'],
    ] as $key => [$label, $low, $high]) {
        $add($key, $label, 'road_access', 'rating', 'details.' . $key,
            $common + ['low' => $low, 'high' => $high]);
    }

    $add('approach_deep_ruts', 'Deep ruts', 'road_access', 'rating',
        'details.approach_deep_ruts', $common + [
            'low' => 'None',
            'high' => 'Severe',
        ]);
}

/**
 * Use the same canonical applicability rules for the form, live completion,
 * server completion, and scoring eligibility. The selection is authoritative;
 * an unselected severity is not an unanswered required question.
 *
 * Existing answers remain in their original storage paths. Changing the
 * hazard selector does not erase them; reselecting a hazard exposes its
 * previously recorded detail.
 */
function llama_place_report_apply_road_hazard_dependencies(array &$fields): void
{
    $hazards = [
        'rocks',
        'washboards',
        'potholes',
        'mud_risk',
        'steep_grades',
        'drop_off_exposure',
        'water_crossings',
        'downed_tree_risk',
        'approach_deep_ruts',
        'sand_depth',
        'water_crossing_depth',
        'downed_tree_severity',
    ];

    foreach ($hazards as $key) {
        if (!isset($fields[$key])) {
            continue;
        }

        $existing = (array) ($fields[$key]['applicable_if'] ?? []);
        $existing[] = [
            'field' => 'approach_road_hazards',
            'operator' => 'in',
            'value' => [match ($key) {
                'water_crossing_depth' => 'water_crossings',
                'downed_tree_severity' => 'downed_tree_risk',
                default => $key,
            }],
        ];
        $fields[$key]['applicable_if'] = $existing;
    }
}
