<?php
declare(strict_types=1);

// All three new contributions have independent targets; legacy pending Place
// bundles retain local Site controls until moderation is finished.
function tabs_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function tabs_render(string $context, int $draft = 0): string
{
    if (in_array($context, ['resource', 'facility', 'site'], true)) {
        $contributionPickerResourcePage = true;
        $contributionIsFacility = $context === 'facility';
        $contributionIsSite = $context === 'site';
        $contributionReturnDraft = $draft;
    } elseif (in_array($context, ['new-place', 'legacy-place'], true)) {
        $areaInitialTab = 'place';
        $draftId = $draft;
        $legacyPlaceBundle = $context === 'legacy-place';
    }
    ob_start();
    require dirname(__DIR__, 2) . '/partials/place-report/contribution-tabs.php';
    return (string) ob_get_clean();
}

$place = tabs_render('new-place', 17);
$site = tabs_render('site', 17);
$facility = tabs_render('facility', 17);
$resource = tabs_render('resource', 17);
$admin = tabs_render('admin');

foreach (['Place', 'Site', 'Resource'] as $label) {
    foreach ([$place, $site, $facility, $resource] as $html) {
        tabs_check(str_contains($html, '>' . $label . '<'),
            'Missing ' . $label . ' contribution choice.');
    }
}
tabs_check(str_contains($place, 'data-contribution-mode="place"')
    && str_contains($place, 'href="/add-site.php"')
    && !str_contains($place, 'data-contribution-mode="site"'),
    'New Place must navigate to independent Add Site, not share its save form.');
$legacy = tabs_render('legacy-place');
tabs_check(str_contains($legacy, 'data-contribution-mode="site"'),
    'Older bundled submissions must remain editable until approval.');
tabs_check(str_contains($site, 'aria-current="page">Site</span>'),
    'Independent Add Site must select the Site navigation tab.');
tabs_check(!str_contains($place, 'data-contribution-mode="area"'),
    'Facility must no longer be an Area panel in Add Place.');
foreach ([$place, $site, $facility, $resource] as $html) {
    tabs_check(!str_contains($html, '>Facility<'), 'New contributions must not expose a separate Facility tab.');
}
tabs_check(str_contains($place, '/resource-contribution.php?return_draft=17'),
    'Resource must retain the return draft link.');
tabs_check(str_contains($facility, 'aria-current="page">Resource</span>'),
    'Legacy Facility route must highlight Resource.');
tabs_check(str_contains($resource, 'aria-current="page">Resource</span>'),
    'Standalone Resource route must highlight Resource.');
tabs_check(str_contains($facility, '/add-site.php'),
    'Linked Resource to Site navigation remains independent.');
tabs_check(!str_contains($facility, 'data-contribution-mode'),
    'Resource must not render an embedded Place form.');
tabs_check(str_contains($admin, 'data-contribution-mode="area" aria-pressed="false">Resource</button>')
    && !str_contains($admin, '>Facility<'),
    'Existing Area report scope must display Resource without changing the scope key.');

$intros = [
    'place' => [$place, 'Add a Place', 'Describe a Place'],
    'site' => [$site, 'Add a Site', 'Describe a Site'],
    'linked-resource' => [$facility, 'Add a Resource', 'Describe a Resource'],
    'resource' => [$resource, 'Add a Resource', 'Describe a Resource'],
];
foreach ($intros as $mode => [$html, $name, $text]) {
    tabs_check(str_contains($html, 'data-contribution-intro-mode="' . ($mode === 'linked-resource' ? 'resource' : $mode) . '"')
        && !str_contains($html, $name) && str_contains($html, $text)
        && !str_contains($html, '<h2'),
        'Wrong description-only intro for ' . $name);
}
tabs_check(!str_contains($admin, 'contribution-type-intro'),
    'Admin reports must not show new-contribution intro cards.');

$root = dirname(__DIR__, 2);
$add = file_get_contents($root . '/add-place.php');
$update = file_get_contents($root . '/account/update-place.php');
$addSite = file_get_contents($root . '/add-site.php');
tabs_check(str_contains($update, 'data-add-site-to-place')
    && str_contains($update, 'add-site.php?place_id=<?= (int) $placeId ?>')
    && str_contains($update, 'target="_blank" rel="noopener">Add a Site</a>')
    && str_contains($update, "llama_contributor_can(\$db, \$userId, 'submit_place')")
    && strpos($update, 'data-add-site-to-place') < strpos($update, '<?php if ($isPendingUpdate): ?>'),
    'Update Place must offer an independent, permission-checked Add Site link even without Site targets or with a pending update.');
tabs_check(str_contains($addSite, "\$_GET['place_id']")
    && str_contains($addSite, 'llama_site_parent_reference($db, $selectedPlaceId, $userId)'),
    'Add Site must resolve and validate the incoming Place ID.');

$form = file_get_contents($root . '/partials/resources/fields.php');
$editor = file_get_contents($root . '/resource-contribution.php');
tabs_check(!str_contains($add, "require __DIR__ . '/partials/place-report/add-area-form.php'"),
    'Old bundled Facility form must not render on Add Place.');
tabs_check(str_contains($add, "http_build_query(\$query)"),
    'Legacy Facility URL must redirect to standalone Facility.');
tabs_check(str_contains($editor, "partials/place-report/contribution-tabs.php"),
    'Facility and Resource must share navigation.');
tabs_check(str_contains($form, 'data-facility-parent-picker')
    && str_contains($form, 'name="parent_place_id"'),
    'Facility must require an explicit Parent Place.');
tabs_check(str_contains($form, 'if (!$facilityForm || $unifiedRelationship)'),
    'New Resource forms retain optional address fields in either mode.');
echo "PASS: three contribution routes and legacy Place revision compatibility\n";
