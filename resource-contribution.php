<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/resource-submissions.php';
require_once __DIR__ . '/app/place-report.php';

require_verified_email();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    llama_place_report_require_rating_version_page($_POST);
}
$userId = (int) (current_user()['id'] ?? 0);
$db = db();
$posted = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$contributionRevisionId = max(0, (int) ($_POST['resource_revision_id'] ?? $_GET['revision'] ?? 0));
$contributionResourceId = max(0, (int) ($_POST['resource_record_id'] ?? $_GET['resource_id'] ?? 0));
$revision = null;
if ($contributionRevisionId > 0) {
    if (!llama_resource_review_notes_ready($db)) {
        http_response_code(404);
        exit('Resource revision unavailable.');
    }
    $statement = $db->prepare(
        "SELECT * FROM resource_submissions WHERE id = ? AND submitted_by = ? AND status = 'needs-changes'"
    );
    $statement->execute([$contributionRevisionId, $userId]);
    $revision = $statement->fetch(PDO::FETCH_ASSOC);
    if (!$revision) {
        http_response_code(404);
        exit('Resource revision unavailable.');
    }
    $contributionResourceId = (int) $revision['target_resource_id'];
}

$contributionReturnPlace = (string) ($_POST['return_place'] ?? '');
$contributionReturnDraft = max(0, (int) ($_POST['return_draft'] ?? $_GET['return_draft'] ?? 0));
$isUpdate = $contributionResourceId > 0;
if (!llama_contributor_can($db, $userId, $isUpdate ? 'submit_update' : 'submit_place')) {
    http_response_code(403);
    exit('Your account cannot submit this Resource contribution.');
}
if (!$isUpdate && $contributionReturnPlace !== '') {
    http_response_code(400);
    exit('Use Add a Place to submit a new Resource.');
}

$contributionResource = $isUpdate && admin_resources_tables_ready($db)
    ? llama_resource_active_record($db, $contributionResourceId)
    : [];
if ($isUpdate && !$contributionResource) {
    http_response_code(404);
    exit('Resource not found.');
}
// Linked Resource visibility is checked before displaying or accepting its
// form; navigation is derived from the actual saved parent, never a URL slug.
if ($isUpdate && (int)($contributionResource['parent_place_id'] ?? 0) > 0) {
    $parentId = (int)$contributionResource['parent_place_id'];
    $parentNavigation = $db->prepare('SELECT slug FROM places p WHERE p.id=? AND p.status IN ("active","featured")
        AND '.llama_place_visibility_sql('p',$userId).' LIMIT 1');
    $parentNavigation->execute([$parentId]);
    $parentSlug = $parentNavigation->fetchColumn();
    if (!$parentSlug) { http_response_code(404); exit('Resource not found.'); }
    $contributionReturnPlace = (string)$parentSlug;
    $contributionUpdatePlaceUrl = 'https://account.llamascout.com/update-place.php?slug='.rawurlencode($contributionReturnPlace);
    $contributionUpdateResourceMode = true;
} elseif ($isUpdate) {
    $contributionResourceUpdateOnly = true;
}
// Only new contributions can choose their relationship here. Existing records
// and revisions retain their reviewed target until the Admin relationship workflow.
$unifiedResourceRelationship = !$isUpdate && !$revision;
$resourceParentChoice = $posted
    ? (string) ($_POST['resource_parent_choice'] ?? (($_POST['contribution_kind'] ?? '') === 'facility' ? 'yes' : 'no'))
    : ((($_GET['kind'] ?? '') === 'facility' || (int) ($_GET['parent_place_id'] ?? 0) > 0) ? 'yes' : 'no');
$contributionIsFacility = $resourceParentChoice === 'yes';
if ($revision) {
    $revisionValues = json_decode((string) $revision['form_data'], true);
    $contributionIsFacility = (int) ($revisionValues['parent_place_id'] ?? 0) > 0 || llama_resource_pending_parent_id($revisionValues['parent_place_id'] ?? null) > 0;
}
if ($isUpdate) {
    $contributionIsFacility = (int) ($contributionResource['parent_place_id'] ?? 0) > 0;
}
$contributionResourceSnapshot = (string) (
    $revision['base_snapshot'] ?? $_POST['resource_snapshot']
    ?? ($contributionResource ? llama_resource_snapshot($contributionResource) : '')
);
if ($revision) {
    $contributionResourceInput = json_decode($revision['form_data'], true, 512, JSON_THROW_ON_ERROR);
}
$resourcePartialObservation = $isUpdate && (!$revision || isset($contributionResourceInput['_resource_observation']));
if ($resourcePartialObservation && $revision) {
    $resourceObservationDraft=$contributionResourceInput['_resource_observation'];
}
$error = '';

if ($posted) {
    try {
        if (!community_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
            throw new InvalidArgumentException('Your session expired. Reload the page and try again.');
        }
        // Preserve the original reviewed photo evidence when a contributor
        // resubmits a corrected Resource form after validation errors.
        if ($resourcePartialObservation) {
            // A new POST replaces the contributor draft, including cleared controls.
            $resourceObservationDraft=llama_resource_submission_input($_POST);
            $contributionResourceInput=array_replace((array)($contributionResourceInput??[]),$resourceObservationDraft);
        } else {
            $contributionResourceInput = array_replace(
                (array) ($contributionResourceInput ?? []),
                llama_resource_submission_input($_POST)
            );
        }
        if ($unifiedResourceRelationship && !in_array($resourceParentChoice, ['yes', 'no'], true)) {
            throw new InvalidArgumentException('Choose whether this Resource belongs to a Place.');
        }
        if ($contributionIsFacility && llama_resource_pending_parent_id($_POST['parent_place_id'] ?? null) === 0 && filter_var($_POST['parent_place_id'] ?? '', FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]) === false) {
            throw new InvalidArgumentException('Search for and select a Parent Place first.');
        }
        if (!$contributionIsFacility) {
            $_POST['parent_place_id'] = 0;
            $contributionResourceInput['parent_place_id'] = 0;
        }

        // Published photo IDs may be reordered by a contributor, but
        // the public gallery changes only after an Admin approves the update.
        $publishedOrderJson = trim((string) ($_POST['resource_published_photo_order'] ?? ''));
        try {
            $publishedOrder = $publishedOrderJson === ''
                ? [] : json_decode($publishedOrderJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Invalid published Resource photo order. Reload and try again.');
        }
        if (!is_array($publishedOrder) || !array_is_list($publishedOrder)
            || count($publishedOrder) > llama_location_gallery_photo_limit('resource')) {
            throw new InvalidArgumentException('Invalid published Resource photo order.');
        }
        $contributionResourceInput['_published_photo_order'] = $publishedOrder;
        llama_resource_submit(
            $db,
            $userId,
            $resourcePartialObservation ? $resourceObservationDraft : $contributionResourceInput,
            $contributionResourceId,
            $contributionResourceSnapshot,
            $contributionRevisionId,
            trim((string) ($_POST['resource_photo_stage_token'] ?? '')),
            llama_photo_decode_form_photos($_POST['resource_photos_json'] ?? '[]'),
            is_array($_POST['resource_remove_photos'] ?? null)
                ? $_POST['resource_remove_photos']
                : [],
            $publishedOrder,
            $resourcePartialObservation
        );
        $kind = $revision ? 'resource-resubmitted' : ($isUpdate ? 'resource-update' : 'resource');
        header('Location: https://account.llamascout.com/contributions.php?submitted=' . $kind, true, 303);
        exit;
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        llama_log_caught_exception($exception, 'resource.contribution');
        $error = 'The Resource could not be submitted. Try again later.';
    }
}

// Render a confirmed Parent Place name, never trust typed search text as identity.
if ($posted && $unifiedResourceRelationship && !$contributionIsFacility) {
    $contributionResourceInput['parent_place_id'] = 0;
}
if ($contributionIsFacility && !$isUpdate && !isset($contributionResourceInput['parent_place_id'])) {
    $contributionResourceInput['parent_place_id'] = (string) ($_POST['parent_place_id'] ?? $_GET['parent_place_id'] ?? 0);
}
$contributionParentPlaceName = '';
$pendingParentId = llama_resource_pending_parent_id($contributionResourceInput['parent_place_id'] ?? null);
if ($contributionIsFacility && $pendingParentId > 0) {
    $parent = llama_resource_pending_parent($db, $pendingParentId, $userId);
    $contributionParentPlaceName = (string) ($parent['place_name'] ?? '');
    if (!$parent || !in_array($parent['status'], ['pending','needs-changes','approved'], true)) {
        $error = $error ?: 'The selected Parent Place is no longer available.';
    }
}
$parentPlaceId = (int) ($contributionResourceInput['parent_place_id']
    ?? $contributionResource['parent_place_id'] ?? 0);
if ($contributionIsFacility && $parentPlaceId > 0) {
    $parentLookup = $db->prepare('SELECT p.name FROM places p
        WHERE p.id = ? AND p.status IN ("active", "featured")
        AND ' . llama_place_visibility_sql('p', $userId) . ' LIMIT 1');
    $parentLookup->execute([$parentPlaceId]);
    $contributionParentPlaceName = (string) ($parentLookup->fetchColumn() ?: '');
}
$resourceContributionLevel = llama_user_contribution_level($db, $userId);
$resourceContributionShortLabel = llama_contribution_level_short_label($resourceContributionLevel);
$resourceLabel = 'Resource';
$pageTitle = $revision ? 'Revise ' . $resourceLabel . ' Submission' : ($isUpdate ? 'Update ' . $resourceLabel : 'Add a ' . $resourceLabel);
$pageStyles = ['site/pages/add-place.css', 'site/features/place-report-form.css', 'site/features/contribution-tabs.css', 'site/features/resource-form.css', 'photo-uploader.css'];
$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
require __DIR__ . '/partials/header.php';
?>
<section class="contribution-page">
    <header class="contribution-header">
        <p class="eyebrow"><?= $revision
            ? 'Changes requested'
            : $e($resourceContributionShortLabel . ' contribution') ?></p>
        <h1><?= $e($pageTitle) ?></h1>
    </header>
    <?php $contributionPickerResourcePage = true; ?>
    <?php require __DIR__ . '/partials/place-report/contribution-tabs.php'; ?>
    <?php if (!$revision && isset($contributionUpdatePlaceUrl)): ?>
        <p><a href="<?= $e($contributionUpdatePlaceUrl.'&mode=resource') ?>">Choose another Resource at this Place</a></p>
    <?php endif; ?>
    <?php if ($revision && !empty($revision['review_notes'])): ?>
        <p class="contribution-message"><?= nl2br($e($revision['review_notes'])) ?></p>
    <?php endif; ?>
    <?php if ($error !== ''): ?><p class="contribution-message is-error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <?php $standaloneResourceForm = true; require __DIR__ . '/partials/resources/contribution.php'; ?>
</section>
<?php require __DIR__ . '/partials/footer.php'; ?>
