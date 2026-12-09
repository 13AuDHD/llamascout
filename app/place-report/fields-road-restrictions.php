<?php

declare(strict_types=1);

/** Restrictions on reaching the property, not the property's own entry gate. */
function llama_place_report_add_road_restriction_questions(callable $add): void
{
    $common = [
        'allow_unknown' => true,
        'points_categories' => ['road_access'],
    ];
    $add('approach_road_type', 'Access road type', 'road_access', 'select',
        'details.approach_road_type', $common + [
            'options' => [
                'public' => 'Public road',
                'usfs' => 'Forest Service road',
                'blm' => 'BLM road',
                'tribal' => 'Native/Tribal road',
                'private' => 'Private road',
                'other' => 'Other',
            ],
        ]);
    $add('approach_permit_required', 'Road access permit required?',
        'road_access', 'tri', 'details.approach_permit_required', $common);
    $add('approach_fee_required', 'Road access/Parking fee?',
        'road_access', 'tri', 'details.approach_fee_required', $common);
    $add('approach_road_fee', 'Road access/Parking fee ($)', 'road_access',
        'number', 'details.approach_road_fee', $common + [
            'step' => '.01',
            'min' => '0',
            'placeholder' => '0.00',
            'format' => 'currency',
            'applicable_if' => [[
                'field' => 'approach_fee_required', 'operator' => 'equals', 'value' => '1',
            ]],
        ]);
    $add('approach_gate_present', 'Road gated?', 'road_access',
        'tri', 'details.approach_gate_present', $common);

    $gateYes = ['applicable_if' => [[
        'field' => 'approach_gate_present', 'operator' => 'equals', 'value' => '1',
    ]]];
    $add('approach_gate_access_type', 'Gate access type', 'road_access',
        'select', 'details.approach_gate_access_type', $common + $gateYes + [
            'options' => [
                'always_open' => 'Always open',
                'scheduled' => 'Scheduled hours',
                'seasonally_closed' => 'Seasonally Closed',
                'unlocked' => 'Gate unlocked',
                'code_key' => 'Code or key required',
                'staff' => 'Staff-controlled',
            ],
            'help' => 'Choose Gate unlocked for a normally closed gate that authorized visitors can open themselves (for example, a livestock gate). Leave the gate as you found it.',
        ]);
    $scheduled = ['applicable_if' => [[
        'field' => 'approach_gate_access_type', 'operator' => 'equals', 'value' => 'scheduled',
    ]]];
    $hours = [];
    for ($hour = 0; $hour < 24; $hour++) {
        $hours[(string) $hour] = date('g A', mktime($hour, 0));
    }
    $add('approach_gate_opens', 'Gate opening time', 'road_access',
        'select', 'details.approach_gate_opens', $common + $scheduled + ['options' => $hours]);
    $add('approach_gate_closes', 'Gate closing time', 'road_access',
        'select', 'details.approach_gate_closes', $common + $scheduled + ['options' => $hours]);

}
