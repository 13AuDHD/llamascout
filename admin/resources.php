<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/mail.php';
require_once dirname(__DIR__) . '/app/admin-users.php';
require_once dirname(__DIR__) . '/app/resource-submissions.php';
require_once dirname(__DIR__) . '/app/place-report.php';
require_once dirname(__DIR__) . '/app/contribution-presentation.php';
require_once __DIR__ . '/_dashboard.php';
require_once dirname(__DIR__) . '/app/resource-address-enrichment.php';

$adminUser = moderation_require_admin();
$db = db();
$actorUserId = (int) ($adminUser['id'] ?? 0);

$tablesReady = admin_resources_tables_ready($db);
$submissionsReady = llama_resource_submissions_ready($db);
$reviewNotesReady = $submissionsReady && llama_resource_review_notes_ready($db);
$submissionId = max(0, (int) ($_GET['submission'] ?? $_POST['submission_id'] ?? 0));
$returnPlaceId = max(0, (int) ($_POST['return_place_id'] ?? 0));
$notice = '';
$error = '';
// Inventory actions return to a local, allowlisted filter URL, never a posted URL.
$inventoryArchive = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['resource_action'] ?? '') === 'deactivate'
    && ($_POST['inventory_archive'] ?? '') === '1';
$inventoryRestore = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['resource_action'] ?? '') === 'restore'
    && ($_POST['inventory_restore'] ?? '') === '1';
$inventoryReturnFilters = [];
foreach (['q', 'service', 'state', 'relationship', 'facilities', 'page'] as $filterKey) {
    if (isset($_GET[$filterKey]) && is_string($_GET[$filterKey]) && $_GET[$filterKey] !== '') {
        $inventoryReturnFilters[$filterKey] = $_GET[$filterKey];
    }
}
$resourceId =
    max(
        0,
        (int) (
            $_GET['id']
            ?? $_POST['resource_id']
            ?? 0
        )
    );

if (
    $tablesReady
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
) {
    if (
        !moderation_verify_csrf(
            (string) (
                $_POST['csrf_token']
                ?? ''
            )
        )
    ) {
        $error =
            'Your session token expired. Reload and try again.';
    } else {
        try {
            $action =
                trim(
                    (string) (
                        $_POST['resource_action']
                        ?? ''
                    )
                );

            if (in_array($action, ['save', 'approve_submission', 'request_changes', 'reject_submission'], true)) {
                llama_place_report_require_rating_version_page($_POST);
            }
            $decision = match ($action) {
                'approve_submission' => 'approved',
                'reject_submission' => 'rejected',
                'request_changes' => 'needs-changes',
                default => null,
            };
            if ($decision !== null) {
                if (!$submissionsReady || $submissionId < 1) {
                    throw new InvalidArgumentException('Choose a pending Resource submission.');
                }
                $notes = mb_substr(trim((string) ($_POST['review_notes'] ?? '')), 0, 4000);
                if ($reviewNotesReady && $decision !== 'approved' && $notes === '') {
                    throw new InvalidArgumentException('Add review notes explaining your decision.');
                }
                $reviewedSubmission = $db->prepare(
                    'SELECT submitted_by, target_resource_id, name FROM resource_submissions WHERE id = ?'
                );
                $reviewedSubmission->execute([$submissionId]);
                $submission = $reviewedSubmission->fetch(PDO::FETCH_ASSOC);
                $resourceId = llama_resource_review(
                    $db,
                    $actorUserId,
                    $submissionId,
                    $decision === 'approved' ? $_POST : null,
                    $notes,
                    $decision === 'needs-changes',
                    (string) ($_POST['review_form'] ?? ''),
                    is_array($_POST['exclude_resource_photos'] ?? null)
                        ? $_POST['exclude_resource_photos']
                        : []
                );

                try {
                    admin_users_audit(
                        $db,
                        $actorUserId,
                        (int) $submission['submitted_by'],
                        'resource.submission_' . str_replace('-', '_', $decision),
                        'Reviewed Resource submission #' . $submissionId,
                        ['submission_id' => $submissionId, 'decision' => $decision, 'review_notes' => $notes]
                    );
                } catch (Throwable $exception) {
                    llama_log_caught_exception($exception, 'admin.resource_review_audit', ['submission_id' => $submissionId]);
                }

                try {
                    $published = $resourceId > 0 ? admin_resource_get($db, $resourceId) : [];
                    send_contribution_review_email(
                        $db,
                        (int) $submission['submitted_by'],
                        $decision,
                        $submission['target_resource_id'] ? 'Resource update' : 'new Resource submission',
                        $submissionId,
                        (string) $submission['name'],
                        $notes,
                        0,
                        'https://account.llamascout.com/contributions.php',
                        !empty($published['slug']) ? 'https://llamascout.com/resource.php?slug=' . rawurlencode($published['slug']) : ''
                    );
                } catch (Throwable $exception) {
                    llama_log_caught_exception($exception, 'email.resource_review', ['submission_id' => $submissionId]);
                }

                $queue = $submission['target_resource_id'] ? '/updates.php?tab=resources&resource_review=' : '/submissions.php?tab=resources&resource_review=';
                header('Location: ' . $queue . $decision, true, 303);
                exit;
            }

            if ($action === 'save') {
                if ($resourceId < 1) {
                    throw new InvalidArgumentException('Use Add a Place to submit a new Resource.');
                }

                $newPhotos = llama_photo_decode_form_photos(
                    $_POST['resource_photos_json'] ?? '[]'
                );
                $photoToken = trim((string) ($_POST['resource_photo_stage_token'] ?? ''));
                $committedPhotoPaths = [];
                $deferredPhotoDeletes = [];

                // The Resource fields, services, and new gallery photos must
                // succeed or fail as one database transaction.
                $db->beginTransaction();
                try {
                    // Saving an archived listing must not silently republish it.
                    $parentReady = llama_resource_parent_place_ready($db);
                    $activeCheck = $db->prepare('SELECT is_active, ' . ($parentReady ? 'parent_place_id' : 'NULL AS parent_place_id') . ' FROM resources WHERE id = ? FOR UPDATE');
                    $activeCheck->execute([$resourceId]);
                    $lockedResource = $activeCheck->fetch(PDO::FETCH_ASSOC);
                    if (!$lockedResource || (int) $lockedResource['is_active'] !== 1) {
                        throw new InvalidArgumentException('Restore this archived Resource before editing it.');
                    }
                    $lockedParent = (int) $lockedResource['parent_place_id'];
                    if (array_key_exists('parent_place_id', $_POST) && (int) $_POST['parent_place_id'] !== $lockedParent) {
                        throw new InvalidArgumentException('The Parent Place changed. Reload this Resource before saving other edits.');
                    }
                    // Only the dedicated relationship action can change ownership.
                    $_POST['parent_place_id'] = $lockedParent;
                    $resourceId = admin_resource_save(
                        $db,
                        $actorUserId,
                        $resourceId,
                        $_POST
                    );
                    $deferredPhotoDeletes = admin_resource_apply_gallery_edits(
                        $db,
                        $resourceId,
                        $actorUserId,
                        trim((string) ($_POST['resource_gallery_json'] ?? '')),
                        $_POST['resource_remove_photo_ids'] ?? []
                    );
                    if ($newPhotos) {
                        admin_resource_attach_staged_photos(
                            $db,
                            $actorUserId,
                            $resourceId,
                            $photoToken,
                            $newPhotos,
                            $committedPhotoPaths
                        );
                    }
                    $db->commit();
                    foreach (array_unique($deferredPhotoDeletes) as $path) {
                        if ($path !== '' && !llama_photo_gallery_path_in_use($db, $path)) {
                            if (!llama_photo_delete_owned_permanent_path($path, ['uploads/resources'])) {
                                error_log('Resource photo file could not be cleaned up: ' . $path);
                            }
                        }
                    }
                } catch (Throwable $exception) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    foreach ($committedPhotoPaths as $photo) {
                        llama_photo_delete_owned_permanent_path(
                            (string) ($photo['path'] ?? ''),
                            ['uploads/resources']
                        );
                    }
                    throw $exception;
                }

                $location = $returnPlaceId > 0
                    ? '/place.php?id=' . $returnPlaceId . '&mode=resource&resource_id=' . $resourceId . '&resource_saved=1'
                    : '/resources.php?id=' . $resourceId . '&saved=1';
                if ($returnPlaceId === 0 && !empty($_POST['save_next_address'])) {
                    $next = $db->prepare("SELECT r.id FROM resources r WHERE r.id>? AND r.is_active=1 AND r.parent_place_id IS NULL AND ".llama_resource_address_missing()." ORDER BY r.id LIMIT 1");
                    $next->execute([$resourceId]);
                    $nextId = (int)$next->fetchColumn();
                    $location = $nextId > 0 ? '/resources.php?id='.$nextId.'&address_queue=1&saved=1' : '/resource-address-enrichment.php';
                }
                header('Location: ' . $location, true, 303);

                exit;
            }

            if ($action === 'set_parent_place') {
                $parent = filter_var($_POST['relationship_parent_place_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                $expected = filter_var($_POST['relationship_expected_parent_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($parent === false || $expected === false) {
                    throw new InvalidArgumentException('Select a valid Parent Place relationship.');
                }
                admin_resource_set_parent($db, $actorUserId, $resourceId, $parent, $expected);
                header('Location: /resources.php?id=' . $resourceId . '&parent_saved=1', true, 303);
                exit;
            }

            if ($action === 'convert_facility') {
                admin_resource_convert_to_facility($db, $actorUserId, $resourceId, (int) ($_POST['conversion_parent_place_id'] ?? 0));
                header('Location: /resources.php?id=' . $resourceId . '&converted=1', true, 303);
                exit;
            }

            if ($action === 'restore') {
                admin_resource_restore($db, $actorUserId, $resourceId);
                $restoreReturn = '/resources.php?' . http_build_query(
                    ['restored' => '1'] + ($inventoryRestore ? ['archived' => '1'] + $inventoryReturnFilters : [])
                );
                header('Location: ' . $restoreReturn, true, 303);
                exit;
            }

            if ($action === 'deactivate') {
                admin_resource_deactivate(
                    $db,
                    $actorUserId,
                    $resourceId
                );

                $archiveReturn = '/resources.php?' . http_build_query(
                    ['deactivated' => '1'] + ($inventoryArchive ? $inventoryReturnFilters : [])
                );
                $nextResourceId = $inventoryArchive ? max(0, (int) ($_POST['return_resource_id'] ?? 0)) : 0;
                if ($nextResourceId > 0) {
                    $archiveReturn .= '#resource-row-' . $nextResourceId;
                }
                header('Location: ' . $archiveReturn, true, 303);

                exit;
            }

            if ($action === 'upload_photos') {
                $added =
                    admin_resource_add_photos(
                        $db,
                        $actorUserId,
                        $resourceId,
                        $_FILES['resource_photos']
                        ?? []
                    );

                header(
                    'Location: /resources.php?id='
                    . $resourceId
                    . '&photos_added='
                    . $added
                );

                exit;
            }

            if ($action === 'delete_photo') {
                admin_resource_delete_photo(
                    $db,
                    $resourceId,
                    (int) (
                        $_POST['image_id']
                        ?? 0
                    )
                );

                header(
                    'Location: /resources.php?id='
                    . $resourceId
                    . '&photo_deleted=1'
                );

                exit;
            }

            if ($action === 'make_hero') {
                admin_resource_make_hero(
                    $db,
                    $resourceId,
                    (int) (
                        $_POST['image_id']
                        ?? 0
                    )
                );

                header(
                    'Location: /resources.php?id='
                    . $resourceId
                    . '&hero_updated=1'
                );

                exit;
            }

            throw new InvalidArgumentException(
                'Choose a valid Resource action.'
            );

        } catch (Throwable $exception) {
            $reference =
                llama_log_caught_exception(
                    $exception,
                    'admin.resources',
                    [
                        'resource_id' =>
                            $resourceId,
                    ],
                    [
                        InvalidArgumentException::class,
                        RuntimeException::class,
                    ]
                );

            $error =
                $reference === null
                    ? $exception->getMessage()
                    : llama_error_message_with_reference(
                        'The Resource could not be saved.',
                        $reference
                    );
        }
    }
}

if (
    $tablesReady
    && (string) ($_GET['saved'] ?? '') === '1'
) {
    $notice = 'Resource saved.';
}

if (
    $tablesReady
    && (string) ($_GET['deactivated'] ?? '') === '1'
) {
    $notice = 'Resource removed from the active inventory. You can restore it from Archived Resources.';
}

if ($tablesReady && (($_GET['converted'] ?? '') === '1' || ($_GET['parent_saved'] ?? '') === '1')) {
    $notice = 'Parent Place relationship saved. Existing Resource information has been retained.';
}
if ($tablesReady && ($_GET['restored'] ?? '') === '1') {
    $notice = 'Resource restored.';
}

if (
    $tablesReady
    && (int) ($_GET['photos_added'] ?? 0) > 0
) {
    $count = (int) $_GET['photos_added'];

    $notice =
        $count
        . ' Resource photo'
        . ($count === 1 ? '' : 's')
        . ' added.';
}

if (
    $tablesReady
    && (string) ($_GET['photo_deleted'] ?? '') === '1'
) {
    $notice = 'Resource photo deleted.';
}

if (
    $tablesReady
    && (string) ($_GET['hero_updated'] ?? '') === '1'
) {
    $notice = 'Resource hero photo updated.';
}

// On a failed row action, retain the inventory and display the existing error.
if ($inventoryArchive) {
    $resourceId = 0;
}
$resource =
    $tablesReady
    && $resourceId > 0
        ? admin_resource_get(
            $db,
            $resourceId
        )
        : [];

$resourceSubmission = null;
if ($submissionsReady && $submissionId > 0) {
    $lookup = $db->prepare("SELECT * FROM resource_submissions WHERE id = ? AND status IN ('pending', 'needs-changes')");
    $lookup->execute([$submissionId]);
    $resourceSubmission = $lookup->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($resourceSubmission === null && $error === '') {
        $error = 'That Resource submission is no longer in the moderation queue.';
    }
}
$waitingForChanges = ($resourceSubmission['status'] ?? '') === 'needs-changes';

$submittedResource = [];
$resourceReviewPhotos = [];
if ($resourceSubmission) {
    $reviewDocument = json_decode(
        (string) ($resourceSubmission['form_data'] ?? '{}'),
        true
    );
    if (is_array($reviewDocument)) {
        $resourceReviewPhotos = llama_resource_submission_photos(
            $reviewDocument,
            (int) $resourceSubmission['id']
        );
    }
}
if ($resourceSubmission && (int) $resourceSubmission['target_resource_id'] > 0) {
    $submittedResource = admin_resource_get($db, (int) $resourceSubmission['target_resource_id']);
}
$editing =
    !empty($resource);

$showInventory = $tablesReady && !$editing && !$resourceSubmission;
if ($showInventory) {
    $search = trim((string) ($_GET['q'] ?? ''));
    $filterValue = trim((string) ($_GET['service'] ?? ''));
    $state = trim((string) ($_GET['state'] ?? ''));
    $inventoryName = 'Resource';
    $inventoryUrl = '/resources.php';
    $submissionsUrl = '/submissions.php?tab=resources';
    $searchPlaceholder = 'Name, address, city, state, or ID';
    $filterName = 'service';
    $filterLabel = 'Service';
    $filterPlaceholder = 'All services';
    $filterOptions = llama_resource_service_types();
    if (!isset($filterOptions[$filterValue])) {
        $filterValue = '';
    }
    $states = admin_resources_states($db);
    $archivedInventory = ($_GET['archived'] ?? '') === '1';
    $relationshipFilter = (string) ($_GET['relationship'] ?? (($_GET['facilities'] ?? '') === '1' ? 'linked' : ''));
    if (!in_array($relationshipFilter, ['', 'standalone', 'linked'], true)) $relationshipFilter = '';
    $inventoryHiddenFields = $archivedInventory ? ['archived' => '1'] : [];
    $inventoryUrl = $archivedInventory ? '/resources.php?archived=1' : '/resources.php';
    $inventoryExtraFilters = [[
        'name' => 'relationship', 'label' => 'Parent Place', 'value' => $relationshipFilter,
        'options' => ['' => 'All Resources', 'standalone' => 'Standalone Resources', 'linked' => 'Resources within Places'],
    ]];
    $searchPlaceholder = 'Name, Parent Place, address, city, state, or ID';
    $ownership = match ($relationshipFilter) { 'linked' => true, 'standalone' => false, default => null };
    $inventoryPagination = ['page' => $_GET['page'] ?? 1];
    $inventoryPath = '/resources.php';
    $inventoryPageQuery = array_filter([
        'q' => $search, 'service' => $filterValue, 'state' => $state,
        'relationship' => $relationshipFilter, 'archived' => $archivedInventory ? '1' : '',
    ], static fn (string $value): bool => $value !== '');
    $resources = admin_resources_list($db, $search, '', $state, $filterValue, $archivedInventory, $ownership, $inventoryPagination);
    $inventoryReturnFilters['page'] = (string) $inventoryPagination['page'];
    $stockImage = $resources ? llama_contribution_photo_url($db) : '';
    $statuses = array_replace(llama_resource_statuses(), ['closed' => 'Unavailable']);

    $inventoryRows = array_map(static fn (array $row): array => [
        'id' => $row['id'],
        'name' => (string) $row['name'],
        'resource_relationship' => (int) $row['parent_place_id'] > 0 ? 'linked' : 'standalone',
        'status' => !empty($row['is_active']) ? ($statuses[$row['status']] ?? 'Unknown') : 'Inactive',
        'status_tone' => empty($row['is_active']) ? 'red' : match ($row['status']) {
            'available' => 'green',
            'temporarily_unavailable', 'seasonal' => 'yellow',
            'closed' => 'red',
            default => 'neutral',
        },
        'services' => array_map('llama_resource_service_type_label', array_slice(array_values(array_unique(array_filter([$filterValue, $row['first_service'], $row['second_service']]))), 0, 2)),
        'image_url' => trim((string) ($row['featured_image'] ?? '')) === ''
            ? $stockImage
            : llama_photo_public_url((string) $row['featured_image']),
        'location' => [$row['parent_place_name'] ? 'Parent Place: ' . $row['parent_place_name'] : '', $row['street_address'], $row['city'], $row['state_region']],
        'facts' => [
            ['icon' => 'photo', 'text' => number_format((int) $row['image_count'])],
            ['text' => llama_resource_type_label($row['resource_type'])],
            ['text' => 'Last checked: ' . (!empty($row['verified_at'])
                ? llama_format_viewer_datetime((string) $row['verified_at'])
                : 'Never')],
        ],
        'manage_url' => '/resources.php?id=' . (int) $row['id'],
        'archive_url' => !empty($row['is_active'])
            ? '/resources.php' . ($inventoryReturnFilters ? '?' . http_build_query($inventoryReturnFilters) : '')
            : '',
        'restore_url' => empty($row['is_active'])
            ? '/resources.php?' . http_build_query(['archived' => '1'] + $inventoryReturnFilters)
            : '',
        'view_url' => empty($row['is_active'])
            ? 'https://llamascout.com/resource.php?archived_preview=1&id=' . (int) $row['id']
            : (!empty($row['slug']) ? 'https://llamascout.com/resource.php?slug=' . rawurlencode($row['slug']) : ''),
    ], $resources);
    // Return near the row just archived instead of starting at the top.
    foreach ($inventoryRows as $index => &$inventoryRow) {
        $inventoryRow['return_resource_id'] = (int) (
            $inventoryRows[$index + 1]['id'] ?? $inventoryRows[$index - 1]['id'] ?? 0
        );
    }
    unset($inventoryRow);
}

$pendingResourceParent = [];
$pendingResourceParentId = 0;
$resourceParentBlocked = false;
$adminFacilityForm = (int) ($resource['parent_place_id'] ?? 0) > 0;
if ($resourceSubmission) {
    $submissionForm = json_decode((string) $resourceSubmission['form_data'], true);
    $pendingResourceParentId = llama_resource_pending_parent_id($submissionForm['parent_place_id'] ?? null);
    $adminFacilityForm = (int) ($submissionForm['parent_place_id'] ?? 0) > 0 || $pendingResourceParentId > 0;
    if ($pendingResourceParentId > 0) {
        $pendingResourceParent = llama_resource_pending_parent($db, $pendingResourceParentId, (int) $resourceSubmission['submitted_by']);
        $resourceParentBlocked = ($pendingResourceParent['status'] ?? '') !== 'approved'
            || (int) ($pendingResourceParent['place_id'] ?? 0) < 1;
        $contributionParentPlaceName = (string) ($pendingResourceParent['place_name'] ?? 'Unavailable Parent Place');
    }
}
$adminResourceLabel = 'Resource';
$postedReviewMatches = !$resourceSubmission
    || hash_equals(hash('sha256', $resourceSubmission['form_data']), (string) ($_POST['review_form'] ?? ''));
$form = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $error !== '' && $postedReviewMatches
    && in_array($_POST['resource_action'] ?? '', ['save', 'approve_submission'], true)
    ? $_POST
    : ($resourceSubmission
        ? array_replace($submittedResource, json_decode($resourceSubmission['form_data'], true, 512, JSON_THROW_ON_ERROR))
        : $resource);

if ($pendingResourceParentId > 0) {
    // Preserve the original typed reference in a review after validation errors.
    $form['parent_place_id'] = $submissionForm['parent_place_id'];
}
$stats = admin_dashboard_stats($db);

$adminNavCounts = [
    'new_places' => $stats['new_places'],
    'updates' => $stats['updates'],
    'reports' => $stats['reports'],
    'orders' => $stats['orders'],
    'scout_reviews' => $stats['scout_reviews'],
];

$adminPageTitle =
    $editing
        ? 'Edit ' . $adminResourceLabel
        : 'Resources';

$adminPageEyebrow =
    'Places';

$adminActiveNav =
    'resources';
$adminNeedsPhotoUploader = true;

require __DIR__ . '/_header.php';

$e =
    static fn (mixed $value): string =>
        moderation_e(
            (string) $value
        );

?>

<?php if ($notice !== ''): ?>
<div class="admin-user-notice is-success">
    <?= $e($notice) ?>
</div>
<?php endif; ?>

<?php if ($error !== ''): ?>
<div class="admin-user-notice is-error">
    <?= $e($error) ?>
</div>
<?php endif; ?>

<?php if (!$tablesReady): ?>

<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Setup</p>
            <h2>Resource database migration required</h2>
        </div>
    </header>

    <div class="admin-user-action-box">
        <p>
            Run
            <code>tools/migrations/20261101_v3_003_resources.sql</code>
            against the Llama Scout database, then reload this page.
        </p>
    </div>
</section>

<?php else: ?>

<?php if ($editing || $resourceSubmission): ?>
<section class="admin-panel admin-resource-panel<?= $resourceSubmission ? ' admin-resource-review' : '' ?>">
    <header class="admin-panel-header">
        <div>
            <p><?= $resourceSubmission
                ? ($resourceSubmission['target_resource_id'] ? $adminResourceLabel . ' Update' : 'New ' . $adminResourceLabel . ' Submission')
                : $adminResourceLabel . ' Management' ?></p>

            <h2>
                <?= $resourceSubmission
                    ? 'Review ' . $e($resourceSubmission['name'])
                    : 'Edit ' . $e($resource['name'] ?? $adminResourceLabel) ?>
            </h2>
        </div>

        <?php if ($editing && !$resourceSubmission): ?>
            <a class="admin-button is-muted" href="<?= !empty($_GET['address_queue']) ? '/resource-address-enrichment.php' : '/resources.php' ?>"><?= !empty($_GET['address_queue']) ? 'Back to missing addresses' : 'Back to Resources' ?></a>
        <?php endif; ?>
    </header>

    <?php if ($editing && !$resourceSubmission && $adminFacilityForm): ?>
        <div class="admin-user-form-actions">
            <a class="admin-button" href="/place.php?id=<?= (int) $resource['parent_place_id'] ?>&amp;facility=resource%3A<?= (int) $resourceId ?>">Manage at Parent Place</a>
            <a class="admin-button is-muted" href="/resources.php?relationship=linked">Resources within Places</a>
        </div>
    <?php endif; ?>
    <?php if ($returnPlaceId > 0): ?>
        <p><a href="/place.php?id=<?= $returnPlaceId ?>&amp;mode=resource">Back to the Place editor</a></p>
    <?php endif; ?>
    <?php if ($resourceSubmission): ?>
        <p>
            Resource submission #<?= (int) $resourceSubmission['id'] ?> from Member #<?= (int) $resourceSubmission['submitted_by'] ?>
            <?php if (isset($reviewDocument['_resource_observation'])): ?>
                <details><summary>Contributor's explicit observations</summary>
                    <p>The complete editor below includes preserved existing information. Only the following fields were answered in this submission.</p>
                    <pre class="admin-resource-review-observations"><?= moderation_e(json_encode($reviewDocument['_resource_observation'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) ?></pre>
                </details>
            <?php endif; ?>
            · <a href="<?= $resourceSubmission['target_resource_id'] ? '/updates.php?tab=resources' : '/submissions.php?tab=resources' ?>">Back to moderation queue</a>
        </p>
    <?php endif; ?>
    <?php if ($pendingResourceParentId > 0): ?>
        <div class="admin-user-action-box">
            <h3>Parent Place: <?= $e($contributionParentPlaceName) ?></h3>
            <?php if ($resourceParentBlocked): ?>
                <p>This Resource cannot be published until its Parent Place is approved. You may still request changes or reject this submission.</p>
                <?php if (in_array($pendingResourceParent['status'] ?? '', ['pending','needs-changes'], true)): ?>
                    <a class="admin-button is-muted" href="/moderate-submission.php?id=<?= $pendingResourceParentId ?>">Review Parent Place</a>
                <?php endif; ?>
            <?php else: ?>
                <p>Parent Place approved. This Resource will be attached when published.</p>
                <a class="admin-button is-muted" href="/place.php?id=<?= (int) $pendingResourceParent['place_id'] ?>">Manage Parent Place</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($waitingForChanges): ?>
        <div class="admin-user-action-box">
            <h3>Waiting for contributor changes</h3>
            <p><?= nl2br($e($resourceSubmission['review_notes'] ?? '')) ?></p>
        </div>
    <?php else: ?>
    <form
        class="admin-user-action-box resource-editor<?= $adminFacilityForm ? ' resource-facility-theme' : '' ?>"
        method="post" data-resource-editor
    >
        <input
            type="hidden"
            name="csrf_token"
            value="<?= $e(moderation_csrf_token()) ?>"
        >

        <input type="hidden" name="_rating_scale_version" value="<?= llama_place_report_rating_scale_version() ?>">
        <input type="hidden" name="resource_action" value="<?= $resourceSubmission ? 'approve_submission' : 'save' ?>">
        <input type="hidden" name="submission_id" value="<?= (int) ($resourceSubmission['id'] ?? 0) ?>">
        <?php if ($resourceSubmission): ?>
            <input type="hidden" name="review_form" value="<?= hash('sha256', $resourceSubmission['form_data']) ?>">
        <?php endif; ?>
        <input type="hidden" name="return_place_id" value="<?= $returnPlaceId ?>">

        <input
            type="hidden"
            name="resource_id"
            value="<?= (int) $resourceId ?>"
        >

        <?php if ($editing && !$resourceSubmission
            && empty($resource['parent_place_id'])
            && ($resource['source_provider'] ?? '') === 'OpenStreetMap'
            && preg_match('~^(node|way|relation)/[1-9][0-9]{0,18}$~D', (string) ($resource['source_external_id'] ?? ''))): ?>
            <?php
            $lookupCoordinates = (string) $resource['latitude'] . ',' . (string) $resource['longitude'];
            $lookupName = (string) ($resource['name'] ?? '');
            $lookupOsmUrl = 'https://www.openstreetmap.org/' . $resource['source_external_id'];
            ?>
            <section class="contribution-section" data-resource-lookup
                data-resource-id="<?= (int) $resourceId ?>"
                data-resource-coordinates="<?= $e($lookupCoordinates) ?>">
                <div class="contribution-section-body">
                    <h3>Look up missing Resource details</h3>
                    <p>Fill empty fields from the original OpenStreetMap record and a coordinate-based address lookup. Review the results before saving.</p>
                    <div class="admin-user-form-actions">
                        <button class="admin-button" type="button" data-resource-lookup-button>Autofill missing details</button>
                        <a class="admin-button is-muted" href="<?= $e($lookupOsmUrl) ?>" target="_blank" rel="noopener noreferrer">OpenStreetMap</a>
                        <a class="admin-button is-muted" href="<?= $e('https://www.google.com/maps/search/?api=1&query=' . rawurlencode($lookupCoordinates)) ?>" target="_blank" rel="noopener noreferrer">Google Maps</a>
                        <a class="admin-button is-muted" href="<?= $e('https://www.google.com/search?q=' . rawurlencode($lookupName . ' ' . ($resource['city'] ?? '') . ' ' . ($resource['state_region'] ?? '') . ' ' . $lookupCoordinates)) ?>" target="_blank" rel="noopener noreferrer">Search business</a>
                    </div>
                    <p data-resource-lookup-status role="status" aria-live="polite"></p>
                    <?php
                    $bulkFacts = false;
                    try {
                        [$osmType, $osmId] = explode('/', $resource['source_external_id'], 2);
                        $factsStmt = $db->prepare('SELECT snapshot_date,tags,applied_fields,review_reason FROM osm_resource_enrichment_facts WHERE osm_type=? AND osm_id=?');
                        $factsStmt->execute([$osmType,$osmId]);
                        $bulkFacts = $factsStmt->fetch(PDO::FETCH_ASSOC);
                    } catch (PDOException $exception) {
                        // Optional enrichment migration is not required for ordinary editing.
                    }
                    ?>
                    <?php if ($bulkFacts): ?>
                        <details>
                            <summary>Bulk enrichment source details (<?= $e($bulkFacts['snapshot_date']) ?>)</summary>
                            <?php if ($bulkFacts['review_reason']): ?><p><?= $e($bulkFacts['review_reason']) ?></p><?php endif; ?>
                            <dl><?php foreach ((array) json_decode($bulkFacts['tags'],true) as $key=>$value): ?>
                                <dt><?= $e($key) ?></dt><dd><?= $e($value) ?></dd>
                            <?php endforeach; ?></dl>
                        </details>
                    <?php endif; ?>

                    <p>Sources: <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">© OpenStreetMap contributors</a> and <a href="https://www.geoapify.com/" target="_blank" rel="noopener noreferrer">Geoapify</a>.</p>
                </div>
            </section>
        <?php endif; ?>

        <?php
        $resourceStaffFields = true;
        $unifiedAdminResourceLabels = true;
        require dirname(__DIR__) . '/partials/resources/fields.php';
        if ($editing && !$resourceSubmission) {
            require dirname(__DIR__) . '/partials/resources/photo-uploader.php';
        }
        ?>

        <?php
        // Resource reorder requests use existing published image IDs.
        // Preview the order submitted for moderation; do not alter the
        // public gallery until the submission is explicitly approved.
        $proposedPhotoIds = $resourceSubmission
            && is_array($form['_published_photo_order'] ?? null)
            ? array_values(array_map('intval', (array) $form['_published_photo_order']))
            : [];
        $proposedPublishedPhotos = [];
        if ($proposedPhotoIds && (int) ($resourceSubmission['target_resource_id'] ?? 0) > 0) {
            $publishedById = array_column(
                llama_resource_images($db, (int) $resourceSubmission['target_resource_id']),
                null,
                'id'
            );
            foreach ($proposedPhotoIds as $imageId) {
                if (isset($publishedById[$imageId])) {
                    $proposedPublishedPhotos[] = $publishedById[$imageId];
                }
            }
        }
        ?>
        <?php if ($resourceSubmission && $proposedPublishedPhotos): ?>
            <section class="contribution-section admin-resource-review-photos">
                <h3>Proposed published-photo order</h3>
                <p>Approving this submission will change the published Resource
                   gallery to this order. The first photo becomes Hero.</p>
                <div class="add-place-existing-photo-grid admin-photo-gallery">
                    <?php foreach ($proposedPublishedPhotos as $position => $photo): ?>
                        <article class="add-place-existing-photo admin-attached-photo">
                            <div class="admin-attached-photo-preview">
                                <img src="<?= $e(llama_photo_public_url((string) $photo['src'])) ?>"
                                     alt="<?= $e((string) ($photo['alt_text'] ?? 'Resource photo')) ?>"
                                     loading="lazy">
                                <?php if ($position === 0): ?>
                                    <span class="admin-attached-photo-hero">Hero</span>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($resourceSubmission && $resourceReviewPhotos): ?>
            <section class="contribution-section admin-resource-review-photos">
                <h3>Submitted Resource photos (<?= count($resourceReviewPhotos) ?>)</h3>
                <p>Only approved pictures will be published. Uncheck any inappropriate
                   or irrelevant photos before approving this Resource.</p>
                <div class="add-place-existing-photo-grid">
                    <?php foreach ($resourceReviewPhotos as $reviewPhoto): ?>
                        <label class="add-place-existing-photo">
                            <img src="<?= $e(llama_photo_public_url($reviewPhoto['path'])) ?>"
                                 alt="<?= $e($reviewPhoto['alt']) ?>" loading="lazy">
                            <span>
                                <input type="checkbox" name="exclude_resource_photos[]"
                                       value="<?= $e($reviewPhoto['path']) ?>">
                                Exclude from public gallery
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($resourceSubmission && $reviewNotesReady): ?>
            <label>
                <span>Review notes (optional for approval)</span>
                <textarea name="review_notes" rows="3" maxlength="4000"><?= $e($_POST['review_notes'] ?? '') ?></textarea>
            </label>
        <?php endif; ?>

        <div class="admin-user-form-actions<?= $resourceSubmission ? ' admin-resource-review-actions' : '' ?>">
            <button
                class="admin-button"
                type="submit"
                <?= $resourceParentBlocked ? 'disabled' : '' ?>
            >
                <?= $resourceSubmission ? 'Approve and Publish' : 'Save ' . $adminResourceLabel ?>
            </button>
            <?php if (!$resourceSubmission && !$adminFacilityForm && !empty($_GET['address_queue'])): ?>
                <button class="admin-button" type="submit" name="save_next_address" value="1">Save &amp; next incomplete Resource</button>
            <?php endif; ?>
        </div>
    </form>

    <?php if ($resourceSubmission): ?>
        <form method="post" class="admin-user-action-box">
            <input type="hidden" name="_rating_scale_version" value="<?= llama_place_report_rating_scale_version() ?>">
            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
            <input type="hidden" name="submission_id" value="<?= (int) $resourceSubmission['id'] ?>">
            <input type="hidden" name="review_form" value="<?= hash('sha256', $resourceSubmission['form_data']) ?>">
            <?php if ($reviewNotesReady): ?>
                <label>
                    <span>Review notes</span>
                    <textarea name="review_notes" rows="3" maxlength="4000" required><?= $e($_POST['review_notes'] ?? '') ?></textarea>
                </label>
                <button class="admin-button is-muted" type="submit" name="resource_action" value="request_changes">Request Changes</button>
            <?php endif; ?>
            <button class="admin-button is-muted" type="submit" name="resource_action" value="reject_submission">Reject Submission</button>
        </form>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($editing && !$resourceSubmission && !empty($resource['is_active']) && llama_resource_parent_place_ready($db)): ?>
    <?php
        $currentParentId = (int) ($resource['parent_place_id'] ?? 0);
        $currentParentName = '';
        if ($currentParentId > 0) {
            $parentLookup = $db->prepare('SELECT name FROM places WHERE id = ?');
            $parentLookup->execute([$currentParentId]);
            $currentParentName = (string) ($parentLookup->fetchColumn() ?: 'Unknown Place');
        }
    ?>
    <section class="admin-user-action-box">
        <h3>Parent Place</h3>
        <p><?= $currentParentId > 0 ? 'Current Parent Place: ' . $e($currentParentName) : 'This is a standalone Resource.' ?></p>
        <p>Attach, move or detach this Resource without losing its coordinates, Services, photographs or historical reports. Changing its Parent Place changes its public URL. Save any other edits first.</p>
        <form method="post" data-resource-conversion>
            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
            <input type="hidden" name="resource_action" value="set_parent_place">
            <input type="hidden" name="resource_id" value="<?= (int) $resourceId ?>">
            <input type="hidden" name="relationship_expected_parent_id" value="<?= $currentParentId ?>">
            <label><span>Does this Resource belong to a Place?</span>
                <select data-relationship-choice>
                    <option value="yes" <?= $currentParentId > 0 ? 'selected' : '' ?>>Yes</option>
                    <option value="no" <?= $currentParentId === 0 ? 'selected' : '' ?>>No, standalone Resource</option>
                </select>
            </label>
            <div data-relationship-picker <?= $currentParentId === 0 ? 'hidden' : '' ?>>
                <label><span>Find Parent Place</span>
                    <input type="search" data-conversion-search autocomplete="off" placeholder="Search by Place name, city, or ID">
                </label>
                <button class="admin-button is-muted" type="button" data-conversion-find>Search Places</button>
            </div>
            <label data-relationship-parent-select <?= $currentParentId === 0 ? 'hidden' : '' ?>><span>Parent Place</span>
                <select name="relationship_parent_place_id" data-conversion-select required>
                    <?php if ($currentParentId > 0): ?>
                        <option value="<?= $currentParentId ?>" selected><?= $e($currentParentName) ?></option>
                    <?php else: ?>
                        <option value="0" selected>Standalone Resource</option>
                    <?php endif; ?>
                </select>
            </label>
            <p data-conversion-status role="status" aria-live="polite"></p>
            <button class="admin-button" type="submit" data-conversion-submit disabled>Save Parent Place</button>
        </form>
    </section>
    <script src="/js/admin-resource-conversion.js?v=<?= (int) filemtime(__DIR__ . '/js/admin-resource-conversion.js') ?>" defer></script>
    <?php endif; ?>

    <?php if ($editing && !$resourceSubmission && empty($resource['is_active'])): ?>
    <form class="admin-user-action-box" method="post">
        <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
        <input type="hidden" name="resource_action" value="restore">
        <input type="hidden" name="resource_id" value="<?= (int) $resourceId ?>">
        <button class="admin-button" type="submit">Restore Resource</button>
    </form>
    <?php endif; ?>

    <?php if ($editing && !$resourceSubmission && !empty($resource['is_active'])): ?>
    <form
        class="admin-user-action-box"
        method="post"
        onsubmit="return confirm('Remove this listing from active use? Its data will be retained.');"
    >
        <input
            type="hidden"
            name="csrf_token"
            value="<?= $e(moderation_csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="resource_action"
            value="deactivate"
        >

        <input
            type="hidden"
            name="resource_id"
            value="<?= (int) $resourceId ?>"
        >

        <button
            class="admin-button is-muted"
            type="submit"
        >
            Archive Resource
        </button>
    </form>
    <?php endif; ?>

</section>
<?php endif; ?>

<?php // Resource photos are managed only in the shared Resource editor above. ?>

<?php if ($showInventory): ?>
    <?php $inventorySwitch = ['url' => $archivedInventory ? '/resources.php' : '/resources.php?archived=1',
        'label' => $archivedInventory ? 'Active Resources' : 'Archived Resources']; ?>
    <?php if ($archivedInventory): ?><p>Archived Resources are hidden from the public map and active inventory. View opens a private preview; Unarchive returns the Resource to active inventory.</p><?php endif; ?>
    <?php require __DIR__ . '/partials/place-inventory.php'; ?>
<?php endif; ?>

<?php endif; ?>

<?php require __DIR__ . '/_footer.php'; ?>
