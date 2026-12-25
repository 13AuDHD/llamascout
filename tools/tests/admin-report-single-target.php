<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/place-report/admin-save-routing.php';

$expected = [
    'place' => ['place'],
    'site' => ['site'],
    'facility' => ['area'],
    'area' => ['area'], // legacy mapped-Area editor, not a second target
];

foreach ($expected as $mode => $writers) {
    $actual = llama_admin_report_save_targets($mode);
    if ($actual !== $writers) {
        throw new RuntimeException("Unexpected Admin write target for {$mode}.");
    }
    if (count($actual) !== 1) {
        throw new RuntimeException("Admin save {$mode} must have only one writer.");
    }
}

if (llama_admin_report_save_targets('', true) !== []) {
    throw new RuntimeException('Photo-only saves must not update report answers.');
}

foreach (['', 'all', 'resource', 'site,place'] as $invalid) {
    try {
        llama_admin_report_save_targets($invalid);
        throw new RuntimeException("Invalid report mode was accepted: {$invalid}");
    } catch (InvalidArgumentException) {
        // A stale form must not fall back to multi-target writes.
    }
}

echo "PASS: Admin report save routes to exactly one target type.\n";

// The dedicated Save Photos request intentionally has no rating version.
$photoPayload = ['admin_photo_only'=>'1','photos_json'=>'[]','admin_photo_owner'=>'place:place:12'];
if (!llama_admin_report_is_photo_only('save-report', true, $photoPayload)
    || llama_admin_report_save_targets('place', true) !== []) {
    throw new RuntimeException('A gallery-only background save must skip questionnaire writers.');
}
foreach ([
    ['save-report', false, $photoPayload],
    ['save-linked-facility', true, $photoPayload],
    ['save-report', true, []],
    ['save-report', true, ['admin_photo_only'=>'0']],
    ['save-report', true, ['admin_photo_only'=>['1']]],
] as [$action,$background,$input]) {
    if (llama_admin_report_is_photo_only($action,$background,$input)) {
        throw new RuntimeException('Non-photo questionnaire save cannot bypass its rating guard.');
    }
}
$source=file_get_contents(dirname(__DIR__,2).'/app/admin-place-actions.php');
if (!str_contains($source,'$photoOnly = llama_admin_report_is_photo_only($action, $backgroundPlaceSave, $_POST);')
    || !str_contains($source,'&& !$photoOnly && !llama_place_report_rating_version_matches($_POST)')
    || !str_contains($source,'llama_admin_report_save_targets($reportMode, $photoOnly)')) {
    throw new RuntimeException('Rating guard and writer routing must share exactly the same photo-only classification.');
}
echo "PASS: dedicated photo save bypasses stale rating validation without a report writer.\n";
