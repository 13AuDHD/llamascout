<?php

declare(strict_types=1);

/** Road access seasonality, separate from the property's operating season. */
function llama_place_report_add_road_seasonal_questions(callable $add): void
{
    $common = [
        'allow_unknown' => true,
        'points_categories' => ['road_access'],
    ];
    // Place-level official route facts use the canonical current-answer ledger.
    $dispersed = [
        'scope_group' => 'place',
        'scoped_only_storage' => true,
        'applicable_if' => [['field' => 'type', 'operator' => 'equals', 'value' => 'dispersed-camping']],
    ];
    $add('dispersed_road_length', 'Road Length (mi)', 'road_access',
        'number', 'road_reference.length_miles', $dispersed + [
            'min' => '0.01', 'max' => '10000', 'step' => 'any',
            'report_group' => 'road_conditions', 'report_visibility' => 'community',
            'layout_section' => 'getting_there', 'layout_group' => 'road_conditions',
        ]);
    $add('dispersed_road_seasonal_restrictions', 'Seasonal Restrictions', 'road_access',
        'textarea', 'road_reference.seasonal_restrictions', $dispersed + [
            'maxlength' => 3000, 'rows' => 3, 'wide' => true,
            'report_group' => 'seasonal_access', 'report_visibility' => 'community',
            'layout_section' => 'getting_there', 'layout_group' => 'seasonal_access',
            'help' => 'Official vehicle access dates and exceptions; not confirmation that camping is permitted.',
        ]);
    $add('approach_winter_maintenance', 'Winter Road Maintenance', 'road_access',
        'select', 'details.approach_winter_maintenance', $common + [
            'options' => [
                'not_applicable' => 'Not Applicable',
                'occasional' => 'Occasionally Plowed',
                'regular' => 'Frequently Plowed',
                'none' => 'Not Maintained',
            ],
        ]);
    $add('approach_snow_chains', 'Snow Chains', 'road_access',
        'select', 'details.approach_snow_chains', $common + [
            'options' => [
                'not_applicable' => 'Not Applicable',
                'no' => 'No',
                'conditional' => 'Recommended',
                'required' => 'Required',
            ],
        ]);
}

