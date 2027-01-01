<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/resource-experience.php';

$manifest = llama_resource_experience_manifest();
$requiredServices = [
    'shower', 'water_fill', 'potable_water', 'toilet', 'laundry',
    'fuel', 'ice', 'dump_station', 'propane', 'ev_charging',
    'air', 'trash', 'recycling', 'firewood', 'groceries', 'pool', 'other',
];
foreach ($requiredServices as $service) {
    if (empty($manifest[$service])) {
        throw new RuntimeException('Missing Experience service: ' . $service);
    }
}
$poolKeys = ['facility_pool_heated', 'facility_pool_lifeguard', 'facility_pool_depth'];
if (array_keys($manifest['pool']['general']['questions']) !== $poolKeys) {
    throw new RuntimeException('Pool must use the three existing canonical questions.');
}
foreach ($poolKeys as $key) {
    $field = llama_report_question($key);
    foreach (['place', 'site'] as $scope) {
        if (in_array($scope, $field['report_scopes'], true)) {
            throw new RuntimeException('Pool question leaked into Place or Site.');
        }
    }
    foreach ($manifest as $service => $groups) {
        if ($service === 'pool') continue;
        foreach ($groups as $group) {
            if (isset($group['questions'][$key])) {
                throw new RuntimeException('Pool question leaked into unrelated Service.');
            }
        }
    }
}
$poolAnswers = ['pool' => ['general' => [
    'facility_pool_heated' => 'yes', 'facility_pool_lifeguard' => 'no',
    'facility_pool_depth' => '3 to 6 ft',
]], 'shower' => ['general' => ['facility_hot_water' => 'yes']]];
if (llama_resource_experience_clean($poolAnswers, ['pool', 'shower']) !== $poolAnswers) {
    throw new RuntimeException('Pool and shower answers must remain independently scoped.');
}
$shower = $manifest['shower']['general']['questions'];
$areaShower = llama_report_question('facility_hot_water');
if (($shower['facility_hot_water']['label'] ?? null) !== $areaShower['label']
    || ($shower['facility_hot_water']['type'] ?? null) !== $areaShower['type']) {
    throw new RuntimeException('Area and Resource/Facility shower questions drifted.');
}
foreach (['men', 'women', 'all_gender'] as $group) {
    if (!isset($manifest['toilet'][$group]['questions']['facility_cleanliness'])) {
        throw new RuntimeException('Missing independent restroom Experience group: ' . $group);
    }
}

$laundry = $manifest['laundry']['general']['questions'];
$lastLoad = $laundry['service_laundry_last_load'];
if ($lastLoad['type'] !== 'select' || count($lastLoad['options']) !== 96
    || $lastLoad['options']['00:00'] !== '12:00 AM'
    || $lastLoad['options']['12:00'] !== '12:00 PM'
    || $lastLoad['options']['21:45'] !== '9:45 PM') {
    throw new RuntimeException('Laundry last load dropdown must cover the full day in 15-minute increments.');
}
foreach (['service_laundry_wifi', 'service_laundry_bill_changer', 'service_laundry_staff'] as $key) {
    if (($laundry[$key]['type'] ?? null) !== 'tri' || isset($manifest['shower']['general']['questions'][$key])) {
        throw new RuntimeException('Laundry question missing or leaked across services: ' . $key);
    }
}
if ($laundry['service_laundry_bill_changer']['help'] !== 'A device that converts cash into another accepted form of payment'
    || $laundry['facility_payment_methods']['options']['card'] !== 'Laundry card'
    || $laundry['facility_payment_methods']['options']['credit_card'] !== 'Credit card') {
    throw new RuntimeException('Laundry help or payment choices are incorrect.');
}
$laundryAnswers = ['laundry' => ['general' => [
    'service_laundry_last_load' => '21:45',
    'service_laundry_wifi' => 'yes',
    'service_laundry_bill_changer' => 'no',
    'service_laundry_staff' => 'unknown',
    'facility_payment_methods' => ['card', 'credit_card'],
]]];
if (llama_resource_experience_clean($laundryAnswers, ['laundry']) != $laundryAnswers) {
    throw new RuntimeException('Laundry answers must survive validation, including the existing card key.');
}
$laundryAnswers['laundry']['general']['service_laundry_last_load'] = '25:00';
try {
    llama_resource_experience_clean($laundryAnswers, ['laundry']);
    throw new RuntimeException('Invalid last load time accepted.');
} catch (InvalidArgumentException) {
    // Correct: only times from the dropdown are accepted.
}

$valid = [
    'shower' => ['general' => [
        'facility_hot_water' => 'yes',
        'facility_shower_stalls' => '4',
        'facility_cleanliness' => '5',
    ]],
    'fuel' => ['general' => [
        'service_fuel_grades' => ['85', 'diesel'],
        'service_fuel_pumps' => '8',
    ]],
    'toilet' => [
        'men' => ['facility_cleanliness' => '3', 'service_toilet_stalls' => '2'],
        'women' => ['facility_cleanliness' => '5', 'service_toilet_stalls' => '3'],
    ],
    'ice' => ['general' => ['service_ice_types' => ['cubed', 'pellet']]],
];
$selectedServices = $valid;
unset($selectedServices['ice']);
$clean = llama_resource_experience_clean($selectedServices, ['shower', 'toilet', 'fuel']);
if (isset($clean['ice']) || $clean['toilet']['men']['facility_cleanliness'] !== '3'
    || $clean['toilet']['women']['facility_cleanliness'] !== '5'
    || $clean['fuel']['general']['service_fuel_pumps'] !== '8') {
    throw new RuntimeException('Experience answers were mixed across Services or restrooms.');
}

$invalid = $valid;
$invalid['fuel']['general']['service_fuel_grades'] = ['diesel', 'rocket_fuel'];
try {
    llama_resource_experience_clean($invalid, ['fuel']);
    throw new RuntimeException('Unknown fuel choices were accepted.');
} catch (InvalidArgumentException) {
    // Correct: answer must match the single canonical list.
}

$invalid = $valid;
$invalid['fuel']['general']['service_fuel_grades'] = [['nested' => 'attack']];
try {
    llama_resource_experience_clean($invalid, ['fuel']);
    throw new RuntimeException('Nested multiselect input was accepted.');
} catch (InvalidArgumentException) {
    // Correct: only an array of listed scalar choices is valid.
}

$invalid = $valid;
$invalid['shower']['general']['facility_shower_stalls'] = '3.5';
try {
    llama_resource_experience_clean($invalid, ['shower']);
    throw new RuntimeException('Fractional stall counts were accepted.');
} catch (InvalidArgumentException) {
    // Correct.
}

// Neither Add nor Update nor Admin may silently discard a submitted
// Experience field that does not belong to the selected Resource/Facility.
$mustReject = static function (array $answers, array $services, string $why): void {
    try {
        llama_resource_experience_clean($answers, $services);
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Expected Experience rejection: ' . $why);
};

$mustReject($valid, ['shower', 'toilet', 'fuel'], 'unselected Ice service');
$mustReject($poolAnswers, ['shower'], 'unselected Pool service');
$mustReject([
    'invented_service' => ['general' => ['service_access_notes' => 'text']],
], ['shower'], 'unregistered Service');
$mustReject([
    'shower' => ['men' => ['facility_hot_water' => 'yes']],
], ['shower'], 'foreign group');
$mustReject([
    'shower' => ['general' => ['service_fuel_pumps' => '5']],
], ['shower'], 'cross-Service question');
$mustReject([
    'toilet' => ['men' => ['invented_question' => 'yes']],
], ['toilet'], 'unknown question key');
$mustReject([
    'shower' => ['general' => 'invalid'],
], ['shower'], 'non-array group answers');

// Both Resource and Resource-backed Facility forms use the exact same
// service manifest. Canonical Area question definitions supply all reused
// labels, types and option choices.
foreach ($manifest as $service => $groups) {
    foreach ($groups as $group) {
        foreach ($group['questions'] as $key => $definition) {
            $canonical = llama_report_question($key);
            if (!$canonical) {
                continue; // Service-specific questions stay in this manifest.
            }
            if ($definition['label'] !== $canonical['label']
                || $definition['type'] !== $canonical['type']
                || $definition['options'] !== ($canonical['options'] ?? [])) {
                throw new RuntimeException('Canonical Area/Resource question drift: ' . $key);
            }
        }
    }
}

// The shared form sends an explicit presence marker even when all services
// are removed. Needs-changes revisions must clear, not preserve old answers.
require_once dirname(__DIR__, 2) . '/app/resource-submissions.php';
$cleared = llama_resource_submission_input(['experience_present' => '1']);
if (!array_key_exists('experience', $cleared) || $cleared['experience'] !== []) {
    throw new RuntimeException('Removing every Service must clear old pending Experience.');
}
$legacyNoMarker = llama_resource_submission_input(['name' => 'Legacy source']);
if (array_key_exists('experience', $legacyNoMarker)) {
    throw new RuntimeException('Legacy import without presence marker must retain existing Experience.');
}
$no = llama_resource_experience_clean([
    'shower' => ['general' => ['facility_hot_water' => 'no']],
    'fuel' => ['general' => ['service_fuel_pumps' => '0']],
], ['shower', 'fuel']);
if (($no['shower']['general']['facility_hot_water'] ?? null) !== 'no'
    || ($no['fuel']['general']['service_fuel_pumps'] ?? null) !== '0') {
    throw new RuntimeException('No and numeric zero must survive Resource/Facility Experience saves.');
}

// Moderators may explicitly correct a Facility's parent, but the pending
// contribution cannot silently change between Facility and off-site Resource.
foreach ([
    [['parent_place_id'=>'13'], ['parent_place_id'=>'27'], [], 27],
    [['parent_place_id'=>'0'], ['parent_place_id'=>'0'], [], 0],
    [[], ['parent_place_id'=>'13'], ['parent_place_id'=>13], 13],
    [[], [], ['parent_place_id'=>null], 0],
] as [$pending, $approved, $current, $expected]) {
    if (llama_resource_review_parent_id($pending, $approved, $current) !== $expected) {
        throw new RuntimeException('Resource/Facility review lost its verified contribution kind.');
    }
}
foreach ([
    [['parent_place_id'=>'13'], [], []],
    [['parent_place_id'=>'13'], ['parent_place_id'=>'0'], []],
    [['parent_place_id'=>'0'], ['parent_place_id'=>'13'], []],
    [[], [], ['parent_place_id'=>13]],
    [['parent_place_id'=>'13'], ['parent_place_id'=>'13invalid'], []],
    [['parent_place_id'=>'13'], ['parent_place_id'=>['13']], []],
] as [$pending, $approved, $current]) {
    $rejected = false;
    try { llama_resource_review_parent_id($pending, $approved, $current); }
    catch (InvalidArgumentException) { $rejected = true; }
    if (!$rejected) {
        throw new RuntimeException('Invalid or cross-kind Resource/Facility approval was accepted.');
    }
}

echo "PASS: Shared Facility and Resource Experience catalog, service isolation, input validation and moderation target kind.\n";

$previewSource = file_get_contents(dirname(__DIR__, 2) . '/resource.php');
$resourceController = file_get_contents(dirname(__DIR__, 2) . '/admin/resources.php');
$inventoryTemplate = file_get_contents(dirname(__DIR__, 2) . '/admin/partials/place-inventory.php');
$guard = strpos($previewSource, 'moderation_require_admin();');
$privateRead = strpos($previewSource, 'llama_resources(db(), $previewId, false)');
if ($guard === false || $privateRead === false || $guard >= $privateRead
    || !str_contains($previewSource, 'Cache-Control: private, no-store, max-age=0')
    || !str_contains($previewSource, 'X-Robots-Tag: noindex, nofollow, noarchive')
    || !str_contains($previewSource, 'llama_resource_by_slug(db(), $slug)')
    || !str_contains($previewSource, 'Archived Resource not found.')
    || !str_contains($resourceController, 'admin_resource_restore($db, $actorUserId, $resourceId)')
    || !str_contains($inventoryTemplate, 'name="inventory_restore" value="1"')
    || !str_contains($inventoryTemplate, 'name="resource_action" value="restore"')) {
    throw new RuntimeException('Archived Resource preview must stay authenticated and uncached; inventory restore uses the existing guarded action.');
}
echo "PASS: archived Resource preview guard and restore action.\n";
