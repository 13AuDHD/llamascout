<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$read = static fn (string $path): string =>
    (string) file_get_contents($root . '/' . $path);
$expect = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $message);
};

$page = $read('admin/place.php');
$summary = $read('admin/partials/place-summary-report.php');
$picker = $read('admin/partials/place-report-area-selector.php');
$editor = $read('admin/partials/place-linked-facility-editor.php');
$save = $read('app/admin-place-actions.php');
$css = $read('css/admin/pages/place.css');
$siteJs = $read('js/contribution-tabs.js');
$areaJs = $read('js/admin/place-report-area.js');
$map = $read('admin/partials/place-map.php');
$mapJs = $read('js/admin/place-map.js');
$fields = $read('partials/resources/fields.php');

$expect(str_contains($page, "? 'new'")
    && str_contains($page, "\$creatingFacility = \$selectedFacility === 'new'"),
    'No Facility catalog must select Add Facility instead of an empty state.');
$expect(!str_contains($summary, 'No Resources to edit')
    && !str_contains($summary, 'data-contribution-area-empty')
    && str_contains($summary, "|| \$creatingFacility ? 'resource' : 'map_feature'"),
    'The empty-state map-editor dead end must be removed.');
$expect(str_contains($picker, 'data-admin-add-facility')
    && str_contains($picker, '<option value="new"')
    && !str_contains($picker, 'if (empty($adminFacilityCatalog))'),
    'Add Facility and the selector must exist with zero legacy Areas.');
$expect(str_contains($editor, "\$creatingFacility ? 'Add Resource' : 'Edit Resource'")
    && str_contains($editor, "name=\"selected_facility_id\"")
    && str_contains($editor, "name=\"facility_resource_id\"")
    && str_contains($editor, "name=\"parent_place_id\"")
    && str_contains($editor, "'/partials/resources/fields.php'")
    && str_contains($editor, "Create Resource' : 'Save Resource'"),
    'New Facilities must use the same form and save ownership as existing ones.');
$expect(str_contains($save, '$resourceId = admin_resource_save(')
    && str_contains($save, '$resourceId > 0')
    && str_contains($save, "\$facilityData['parent_place_id'] = \$placeId")
    && str_contains($save, "if (!empty(\$existing))"),
    'Facility creation must use existing transactional save, server-owned Place and no empty gallery rewrite.');
$expect(str_contains($fields, 'name="coordinates"')
    && str_contains($fields, "? '' : 'required'")
    && str_contains($fields, 'data-resource-locate')
    && str_contains($fields, '$unifiedRelationship = !$resourceStaffFields')
    && str_contains($fields, 'if (!$facilityForm || $unifiedRelationship)'),
    'Admin linked Resource creation must use GPS without address fields; the unified contributor form may include optional addresses.');
$pickerStyleStart = strpos($css, '.admin-place-shared-page .contribution-scope-picker {');
$expect($pickerStyleStart !== false, 'Admin picker style must exist.');
$pickerStyle = substr($css, $pickerStyleStart,
    strpos($css, '}', $pickerStyleStart) - $pickerStyleStart);
$expect(str_contains($pickerStyle, 'grid-template-columns: repeat(3, minmax(0, 1fr))')
    && !str_contains($pickerStyle, 'repeat(5'),
    'Admin tabs must have exactly three equal columns, not two empty slots.');
$expect(str_contains($siteJs, "modernFacilitySelected")
    && str_contains($areaJs, "String(value) === 'new'")
    && str_contains($areaJs, 'if (!controls.size) {'),
    'Switching Facilities must work with no legacy Area answers.');
$expect(str_contains($map, "'facilities' => \$mapFacilities")
    && str_contains($mapJs, "for (const facility of linkedFacilities)")
    && str_contains($mapJs, "const value = 'resource:' + id"),
    'Coordinates created in Admin must display as selectable purple Facility markers.');

$migration = $read('tools/migrations/20261115_facility_names_per_place.sql');
$expect(str_contains($migration, 'DROP INDEX uq_resources_name')
    && str_contains($migration, 'ADD INDEX idx_resources_name (name)'),
    'Different Places must be able to use the same Facility name.');
echo "PASS: Admin in-place Add/Edit Facility, GPS marker and three-column tabs.\n";
