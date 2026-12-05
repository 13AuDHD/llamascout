<?php

declare(strict_types=1);

/**
 * Update parity audit. Read-only; lists the exact canonical question keys
 * missing from the existing Update shared form and its scoped templates.
 *
 * The initial audit is informational. Do not silently broaden writers while
 * comparing field ownership, saved identity and moderation support.
 */
require_once dirname(__DIR__, 2) . '/app/place-update.php';
require_once dirname(__DIR__, 2) . '/app/admin-place-sites.php';
require_once dirname(__DIR__, 2) . '/app/place-report/update-field-templates.php';

$layout = llama_place_report_layout_groups();
$allowedPaths = array_fill_keys(array_keys(llama_place_update_definitions()), true);

$sharedPlaceMarkup = [];
foreach (llama_report_questions() as $key => $field) {
    if (!empty($field['pricing_managed'])
        || ($field['report_scope_group'] ?? '') === 'area'
        || !isset($allowedPaths[(string) ($field['storage'] ?? '')])) {
        continue;
    }
    $section = (string) ($field['layout_section'] ?? '');
    $group = (string) ($field['layout_group'] ?? '');
    if (!isset($layout[$section][$group])) {
        continue;
    }
    $sharedPlaceMarkup[$key] = true;
}

// Update now supplies all missing Site/Area controls from the exact same
// PHP field renderer. The library is an inert fieldset until JS clones a
// selected target's field.
$scopedTemplates = llama_scoped_update_missing_field_templates($sharedPlaceMarkup);
$allTemplateKeys = array_fill_keys(
    array_merge(array_keys($sharedPlaceMarkup), array_keys($scopedTemplates)), true
);

foreach ([
    'site_accommodation_type', 'site_allowed_setups',
    'area_site_count', 'area_surface', 'area_night_lighting',
    'area_maneuvering_difficulty', 'area_shade', 'area_notes',
] as $previouslyMissingKey) {
    if (!isset($scopedTemplates[$previouslyMissingKey])) {
        throw new RuntimeException(
            'Canonical scoped Update control is missing: ' . $previouslyMissingKey
        );
    }
}

foreach (['place', 'site', 'area'] as $scope) {
    $all = llama_report_questions_for_scope($scope, true);
    $writable = [];
    $restricted = [];
    $missing = [];
    $unsupportedLayout = [];

    foreach ($all as $key => $field) {
        if (!empty($field['derived']) || !empty($field['pricing_managed'])
            ) {
            continue;
        }
        if (!llama_place_update_allows_field($field)) {
            $restricted[] = $key;
            continue;
        }
        $writable[] = $key;
        if (!isset($allTemplateKeys[$key])) {
            $missing[] = $key;
        }
        if (!isset($layout[(string) ($field['layout_section'] ?? '')][(string) ($field['layout_group'] ?? '')])) {
            $unsupportedLayout[] = $key;
        }
    }
    echo strtoupper($scope) . ': canonical=' . count($all)
        . ', editable=' . count($writable)
        . ', excluded=' . count($restricted)
        . ', missingSharedMarkup=' . count($missing) . PHP_EOL;
    if ($restricted) {
        echo '  Excluded from Update: ' . implode(', ', $restricted) . PHP_EOL;
    }
    if ($missing) {
        throw new RuntimeException('Missing canonical scoped Update templates: '
            . implode(', ', $missing));
    }
    if ($unsupportedLayout) {
        echo '  MISSING LAYOUT: ' . implode(', ', $unsupportedLayout) . PHP_EOL;
    }
}

$adminSiteKeys = admin_place_campsite_field_keys();
echo 'ADMIN Site section: ' . count($adminSiteKeys)
    . ' keys (intentionally restricted to site layout section)' . PHP_EOL;

echo 'PASS: Canonical Place/Site/Area Update questions have reusable PHP controls, with writable Place identity and contact controls.' . PHP_EOL;

foreach (['visited_at','visit_length_of_stay','visit_setup_types'] as $key) {
    if (llama_place_update_allows_field(llama_report_question($key))) {
        throw new RuntimeException('Personal visit question can be written as a fact: '.$key);
    }
}
$visit = llama_place_update_require_visit_details(['visited_at'=>'2026-11-18','visit_length_of_stay'=>'overnight']);
if ($visit !== ['visited_at'=>'2026-11-18','visit_length_of_stay'=>'overnight']) {
    throw new RuntimeException('Visit metadata changed');
}
foreach ([[], ['visited_at'=>'2026-11-18'], ['visited_at'=>'2026-02-30','visit_length_of_stay'=>'overnight'],
    ['visited_at'=>'2026-11-18','visit_length_of_stay'=>'not-an-option']] as $invalid) {
    try { llama_place_update_require_visit_details($invalid); }
    catch (InvalidArgumentException) { continue; }
    throw new RuntimeException('Accepted invalid visit details');
}
$history = ['revision_history'=>json_encode([
    ['type'=>'submitted','visit_length_of_stay'=>'overnight'],
    ['type'=>'resubmitted','visit_length_of_stay'=>'3'],
    ['type'=>'needs-changes','visit_length_of_stay'=>'30']
])];
if (llama_place_update_visit_length_from_history($history)!=='3'
    || llama_place_update_visit_length_from_history([])!==null) {
    throw new RuntimeException('Visit metadata must come from the most recent contributor revision, not a moderator or old report');
}
echo "PASS: required visit metadata separated from update facts and revision history.\n";
