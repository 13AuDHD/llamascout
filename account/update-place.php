<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/place-update.php';
require_once dirname(__DIR__) . '/app/place-report/scoped-update-form-values.php';
require_once dirname(__DIR__) . '/app/place-report/site-identity-update.php';
require_once dirname(__DIR__) . '/app/place-report/update-all-sites.php';
require_once dirname(__DIR__) . '/app/contribution-presentation.php';

require_verified_email();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    llama_place_report_require_rating_version_page($_POST);
}


$user =
    current_user();


$userId =
    (int) (
        $user['id']
        ?? 0
    );


if (
    !llama_contributor_can(
        db(),
        $userId,
        'submit_update'
    )
) {
    http_response_code(403);
    exit('Your account is not eligible to submit Place updates.');
}


$slug =
    trim(
        (string) (
            $_GET['slug']
            ?? $_POST['slug']
            ?? ''
        )
    );


$place =
    $slug !== ''
        ? community_find_place_for_update(
            $slug
        )
        : null;


/*
 * =========================================================
 * PLACE NOT FOUND
 * =========================================================
 */

if (!$place) {
    http_response_code(404);

    $pageTitle =
        'Place not found | Llama Scout';


    require dirname(__DIR__)
        . '/partials/header.php';
    ?>

    <section class="contribution-page place-update-page">

        <header class="contribution-header">

            <h1>
                Place not found
            </h1>

            <p>
                This Place is not available for updates.
            </p>

        </header>

    </section>

    <?php

    require dirname(__DIR__)
        . '/partials/footer.php';

    exit;
}


$db =
    db();


$placeId =
    (int) (
        $place['id']
        ?? 0
    );


/*
 * =========================================================
 * COMPLETE ACCESS REQUIRED
 * =========================================================
 *
 * The report form shows complete current Place answers as reference
 * context, including information that is normally hidden behind Complete
 * Access. Those current answers are not preloaded as the Scout's report.
 *
 * Never render that reference context unless this user is entitled to see
 * the complete data for this specific Place.
 *
 * Free contributors retain access to Places they originally
 * contributed through user_has_place_complete_access().
 */
if (
    !user_has_place_complete_access(
        $placeId,
        $userId
    )
) {
    http_response_code(403);

    $pageTitle =
        'Complete Access Required | Llama Scout';

    require dirname(__DIR__)
        . '/partials/header.php';
    ?>

    <section class="contribution-page place-update-page">

        <header class="contribution-header">

            <p class="eyebrow">
                Place updates
            </p>

            <h1>
                Complete Access required
            </h1>

            <p>
                You do not have access to the complete information
                for this Place, so its report form cannot be opened.
            </p>

            <p>
                <a
                    class="contribution-submit"
                    href="<?= htmlspecialchars(
                        'https://llamascout.com/place.php?slug='
                        . rawurlencode($slug),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                >
                    Return to Place
                </a>
            </p>

        </header>

    </section>

    <?php

    require dirname(__DIR__)
        . '/partials/footer.php';

    exit;
}



// Real Resource contributions have their own form and moderation target.
 // A separate GET view keeps its controls and photos out of the Place/Site POST.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && (($_GET['mode'] ?? '') === 'resource' || isset($_GET['resource_id']))) {
    require_once dirname(__DIR__).'/app/resource-submissions.php';
    $contributionResourceOptions = [];
    if (admin_resources_tables_ready($db) && llama_resource_parent_place_ready($db)) {
        $contributionResourceOptions = llama_resources($db, null, true, $placeId);
    }
    $contributionResourceId = filter_var($_GET['resource_id'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    $contributionResource = [];
    if ($contributionResourceId === false) {
        http_response_code(404); exit('Resource not found for this Place.');
    }
    foreach ($contributionResourceOptions as $option) {
        if ((int)$option['id'] === $contributionResourceId) { $contributionResource=$option; break; }
    }
    if ($contributionResourceId > 0 && !$contributionResource) {
        http_response_code(404); exit('Resource not found for this Place.');
    }
    $contributionReturnPlace = $slug;
    $contributionIsFacility = true;
    $contributionParentPlaceName = (string)$place['name'];
    $contributionResourceSnapshot = $contributionResource ? llama_resource_snapshot($contributionResource) : '';
    $contributionUpdatePlaceUrl = 'https://account.llamascout.com/update-place.php?slug='.rawurlencode($slug);
    $contributionUpdateResourceMode = true;
    $contributionPickerResourcePage = true;
    $standaloneResourceForm = true;
    $pageTitle = 'Suggest a Resource Update | Llama Scout';
    $pageStyles = ['site/pages/add-place.css','account/pages/update-place.css','site/features/place-report-form.css',
        'site/features/contribution-tabs.css','site/features/resource-form.css','photo-uploader.css'];
    $e = static fn(mixed $value):string => htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
    require dirname(__DIR__).'/partials/header.php';
    ?>
    <section class="contribution-page place-update-page">
        <header class="contribution-header place-update-header">
            <p class="eyebrow">Update this Place</p>
            <h1><?= $e($place['name']) ?></h1>
        </header>
        <?php require dirname(__DIR__).'/partials/place-report/contribution-tabs.php'; ?>
        <?php if (!$contributionResourceOptions): ?>
            <section class="contribution-section"><div class="contribution-section-body">
                <p>There are no Resources linked to this Place yet.</p>
            </div></section>
        <?php else: ?>
            <?php require dirname(__DIR__).'/partials/resources/contribution.php'; ?>
        <?php endif; ?>
    </section>
    <?php
    require dirname(__DIR__).'/partials/footer.php';
    exit;
}

/* Existing scoped answers and inherited Place/Area context for the report.
 * Auth and Complete Access are checked above. This is a read-only action.
 */
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['scoped_report_context'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    try {
        $scope = (string) ($_GET['scope'] ?? '');
        $source = (string) ($_GET['source'] ?? '');
        $targetId = (int) ($_GET['target_id'] ?? 0);

        if ($scope === 'place') {
            throw new InvalidArgumentException('Select a Resource or Site.');
        }
        if ($scope === 'site' && $source === 'all_sites') {
            if ($targetId !== $placeId || !llama_update_all_sites_allowed($userId)) {
                throw new InvalidArgumentException('Only Admin and Owner may update all Sites.');
            }
            echo json_encode(llama_update_all_sites_context($db,$placeId), JSON_THROW_ON_ERROR);
            exit;
        }

        $currentModel =
            llama_place_report_current_answer_model(
                $db,
                $placeId,
                [
                    'scope' =>
                        $scope,

                    'source' =>
                        $source,

                    'id' =>
                        $targetId,
                ]
            );

        $currentAnswers =
            (array) (
                $currentModel['answers']
                ?? []
            );

        /*
         * This response is context only. It must never become the Scout's
         * draft answers unless the Scout explicitly answers a question.
         *
         * Keep the historical "direct" response key for JavaScript
         * compatibility. It means current target-local values, including a
         * canonical campsite baseline where one exists.
         */
        $direct =
            llama_place_report_current_answer_values(
                $currentAnswers,
                'local'
            );

        $inherited = [];

        foreach ($currentAnswers as $key => $answer) {
            if (
                !is_array($answer)
                || empty($answer['recorded'])
                || empty($answer['inherited'])
            ) {
                continue;
            }

            $origin =
                (array) (
                    $answer['origin']
                    ?? []
                );

            $inherited[(string) $key] = [
                'value' =>
                    llama_place_report_current_answer_legacy_value(
                        $answer
                    ),

                'from' =>
                    (string) ($origin['scope'] ?? '') === 'area'
                        ? 'Resource'
                        : 'Place',
            ];
        }

        $siteIdentity = [];
        if ($scope === 'site') {
            // The current-answer loader has already verified this target.
            $verifiedSite = llama_report_verified_target(
                $db, $placeId, $scope, $source, $targetId
            );
            $siteIdentity = llama_update_site_identity_current(
                $db, $placeId, $verifiedSite
            );
        }

        echo json_encode(
            ['direct' => $direct, 'inherited' => $inherited,
             'site_identity' => $siteIdentity],
            JSON_HEX_TAG
                | JSON_HEX_AMP
                | JSON_HEX_APOS
                | JSON_HEX_QUOT
                | JSON_THROW_ON_ERROR
        );
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['error' => 'Could not load this reporting target.']);
    }
    exit;
}

$error =
    null;

/*
 * =========================================================
 * EXISTING OPEN UPDATE
 * =========================================================
 */

$openUpdate =
    community_open_update_for_user(
        $userId,
        $placeId
    );


$isNeedsChanges =
    $openUpdate
    && (
        (string) (
            $openUpdate['status']
            ?? ''
        )
        === 'needs-changes'
    );


$isPendingUpdate =
    $openUpdate
    && (
        (string) (
            $openUpdate['status']
            ?? ''
        )
        === 'pending'
    );


/*
 * =========================================================
 * EXISTING UPDATE DATA
 * =========================================================
 */

$editProposed =
    [];


$editPhotos =
    [];


$editVisitedAt =
    '';
$editVisitLength = '';


$editContributorNotes =
    '';


$editProposedUnknownFields =
    [];

$editScopedPayload =
    null;

$isScopedNeedsChanges =
    false;


if ($isNeedsChanges) {

    $editProposed =
        llama_place_update_decode_json(
            $openUpdate['proposed_changes']
            ?? '{}'
        );


    $editPhotos =
        llama_place_update_decode_json(
            $openUpdate['photos']
            ?? '[]'
        );


    $editVisitedAt =
        !empty(
            $openUpdate['visited_at']
        )
            ? substr(
                (string) $openUpdate['visited_at'],
                0,
                10
            )
            : '';


    $editContributorNotes =
        (string) (
            $openUpdate['contributor_notes']
            ?? ''
        );


    /*
     * The proposed value itself can be NULL for both:
     *
     * 1. explicitly Unknown
     * 2. blank / not provided
     *
     * Revision history preserves which one the contributor
     * actually submitted.
     */
    $editHistoryRow =
        llama_place_update_fetch_row(
            $db,
            (int) $openUpdate['id']
        );


    if ($editHistoryRow) {
        $editVisitLength = llama_place_update_visit_length_from_history($editHistoryRow) ?? '';
        $editProposedUnknownFields =
            llama_place_update_latest_unknown_fields(
                $editHistoryRow
            );
    }

    $candidateScopedPayload =
        $editProposed[
            '__scoped_report__'
        ]
        ?? null;

    if (is_array($candidateScopedPayload)) {
        $candidateScope =
            trim((string) ($candidateScopedPayload['scope'] ?? ''));

        $candidateSource =
            trim((string) ($candidateScopedPayload['source'] ?? ''));

        $candidateId =
            (int) ($candidateScopedPayload['id'] ?? 0);

        if (
            in_array($candidateScope, ['area', 'site'], true)
            && $candidateSource !== ''
            && $candidateId > 0
        ) {
            $editScopedPayload =
                $candidateScopedPayload;

            $isScopedNeedsChanges =
                true;
        }
    }
}


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $reportTargetScope =
        trim((string) ($_POST['report_target_scope'] ?? 'place'));

    $reportTargetSource =
        trim((string) ($_POST['report_target_source'] ?? 'place'));

    $reportTargetId =
        (int) ($_POST['report_target_id'] ?? $placeId);
} elseif (
    $isScopedNeedsChanges
    && is_array($editScopedPayload)
) {
    $reportTargetScope =
        (string) $editScopedPayload['scope'];

    $reportTargetSource =
        (string) $editScopedPayload['source'];

    $reportTargetId =
        (int) $editScopedPayload['id'];
} elseif (
    $_SERVER['REQUEST_METHOD'] === 'GET' && !$isNeedsChanges
    && (string) ($_GET['report_scope'] ?? '') === 'area'
) {
    // Legacy links must not interpret a map feature ID as a Resource ID.
    header('Location: /update-place.php?slug='.rawurlencode($slug).'&mode=resource',true,303);
    exit;
} elseif (
    $_SERVER['REQUEST_METHOD'] === 'GET' && !$isNeedsChanges
    && (string) ($_GET['mode'] ?? '') === 'site'
) {
    require_once dirname(__DIR__).'/app/place-report/report-targets.php';
    $siteTargets = array_values(array_filter(llama_report_targets($db,$placeId),
        static fn(array $target):bool => $target['scope']==='site'));
    if (!$siteTargets) {
        header('Location: /update-place.php?slug='.rawurlencode($slug),true,303);
        exit;
    }
    $requestedSite = $_GET['report_target'] ?? null;
    $requestedSource = $_GET['report_source'] ?? 'campsite_record';
    $selectedSite = $siteTargets[0];
    if ($requestedSite !== null) {
        if (!is_string($requestedSite) || !ctype_digit($requestedSite)
            || (int)$requestedSite < 1 || !is_string($requestedSource)
            || !in_array($requestedSource, ['campsite_record', 'map_feature'], true)) {
            http_response_code(400);
            exit('Invalid Site reporting target.');
        }
        try {
            $selectedSite = llama_report_verified_target(
                $db, $placeId, 'site', $requestedSource, (int)$requestedSite
            );
        } catch (InvalidArgumentException $e) {
            http_response_code(404);
            exit('The requested Site is not available for this Place.');
        }
    }
    $reportTargetScope='site';
    $reportTargetSource=(string)$selectedSite['source'];
    $reportTargetId=(int)$selectedSite['id'];
} else {
    $reportTargetScope =
        'place';

    $reportTargetSource =
        'place';

    $reportTargetId =
        $placeId;
}

$reportTargetIsScoped =
    $reportTargetScope !== 'place'
    || $reportTargetSource !== 'place'
    || $reportTargetId !== $placeId;

/*
 * =========================================================
 * SUBMIT
 * =========================================================
 */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && !$isPendingUpdate
) {

    if (
        !community_verify_csrf(
            (string) (
                $_POST['csrf_token']
                ?? ''
            )
        )
    ) {
        $error =
            'Your session expired. Refresh the page and try again.';

    } else {

        try {
            if ($isScopedNeedsChanges) {
                require_once dirname(__DIR__) . '/app/place-report/scoped-update-review.php';

                llama_scoped_update_resubmit(
                    $userId,
                    $place,
                    (int) $openUpdate['id'],
                    $_POST
                );

                header(
                    'Location: https://account.llamascout.com/contributions.php?submitted=update-resubmitted',
                    true,
                    303
                );

                exit;
            }

            if ($reportTargetScope === 'site' && $reportTargetSource === 'all_sites') {
                if ($isNeedsChanges || $reportTargetId !== $placeId || !llama_update_all_sites_allowed($userId)) {
                    throw new InvalidArgumentException('Only Admin and Owner may bulk edit Sites on an unlocked report.');
                }
                llama_update_all_sites_save($db,$userId,$placeId,$_POST);
                header('Location: /update-place.php?slug='.rawurlencode($slug).'&bulk_saved=1',true,303);
                exit;
            }
            if ($reportTargetScope === 'area') {
                throw new InvalidArgumentException('Select a real Resource using the Resource tab. Legacy Area reports are no longer accepted as new updates.');
            }
            if ($reportTargetIsScoped) {
                require_once dirname(__DIR__) . '/app/place-report/scoped-update-review.php';

                llama_scoped_update_submit(
                    $userId,
                    $place,
                    $_POST
                );

                header(
                    'Location: https://account.llamascout.com/contributions.php?submitted=update',
                    true,
                    303
                );

                exit;
            }

            if ($isNeedsChanges) {

                llama_place_update_resubmit(
                    $userId,
                    $place,
                    (int) $openUpdate['id'],
                    $_POST
                );


                header(
                    'Location: https://account.llamascout.com/contributions.php?submitted=update-resubmitted',
                    true,
                    303
                );


                exit;
            }


            llama_place_update_submit(
                $userId,
                $place,
                $_POST
            );


            header(
                'Location: https://account.llamascout.com/contributions.php?submitted=update',
                true,
                303
            );


            exit;

        } catch (Throwable $exception) {

            $reference =
                llama_log_caught_exception(
                    $exception,
                    'account.place_update_submit',
                    [
                        'place_id' =>
                            $placeId,

                        'user_id' =>
                            $userId,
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
                        'The update could not be submitted. Please try again.',
                        $reference
                    );
        }
    }
}


/*
 * =========================================================
 * CURRENT PUBLISHED PLACE
 * =========================================================
 */

$currentValues =
    llama_place_update_current_values(
        $db,
        $placeId
    );


$publishedUnknownFields =
    llama_place_report_published_answer_state(
        $db,
        $placeId
    );


/*
 * =========================================================
 * CURRENT ANSWERS FOR EDITING
 * =========================================================
 *
 * Place facts are loaded into their editable controls, as requested.
 * They are NOT automatically submitted as new observations. Only fields
 * the contributor actually changes acquire _report_touched markers.
 */

$placeCurrentAnswerModel =
    llama_place_report_current_answer_model(
        $db,
        $placeId,
        [
            'scope' =>
                'place',

            'source' =>
                'place',

            'id' =>
                $placeId,
        ]
    );

$placeCurrentAnswers =
    (array) (
        $placeCurrentAnswerModel['answers']
        ?? []
    );

$placeReportReferenceValues =
    llama_scoped_report_display_values(
        llama_place_report_current_answer_values(
            $placeCurrentAnswers,
            'effective'
        )
    );


/*
 * =========================================================
 * REPORT DRAFT VALUES
 * =========================================================
 *
 * Facts carry forward; fresh observations remain unanswered. Revisions
 * overlay the contributor's own answers on the factual baseline.
 */
$placeReportValues = llama_place_update_shared_form_values(
    llama_place_update_fact_baseline($currentValues),
    $publishedUnknownFields,
    $isNeedsChanges ? $editProposed : [],
    $isNeedsChanges ? $editProposedUnknownFields : []
);

// The shared renderer previously treated every nonempty initial value as a
// touched answer. Decouple displayed Place facts from proposed changes.
$placeReportInitiallyTouchedKeys = [];
if ($isNeedsChanges) {
    foreach (llama_place_update_definitions() as $storage => $definition) {
        if (array_key_exists($storage, $editProposed)) {
            $placeReportInitiallyTouchedKeys[] =
                (string) ($definition['shared']['key'] ?? '');
        }
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $error !== null) {
    $placeReportInitiallyTouchedKeys = array_keys(
        (array) ($_POST['_report_touched'] ?? [])
    );
}
$placeReportInitiallyTouchedKeys = array_values(array_filter(
    array_unique($placeReportInitiallyTouchedKeys)
));


/*
 * =========================================================
 * PRESERVE FAILED POST
 * =========================================================
 *
 * The Scout's posted draft must be restored after an unsuccessful
 * submission. Current published answers remain reference-only.
 *
 * Checkbox inputs require special handling because unchecked
 * boxes do not appear in $_POST.
 */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && $error !== null
) {

    foreach (
        llama_place_update_definitions()
        as $definition
    ) {
        $field =
            $definition['shared']
            ?? null;


        if (!is_array($field)) {
            continue;
        }


        $fieldKey =
            (string) (
                $field['key']
                ?? ''
            );


        if ($fieldKey === '') {
            continue;
        }


        $fieldType =
            (string) (
                $field['type']
                ?? ''
            );

        $fieldTouched =
            !empty(
                $_POST['_report_touched'][$fieldKey]
            );

        if (!$fieldTouched) {
            // Keep the original factual context on a recoverable error.
            // Never restore a previous visit observation as a fresh answer.
            continue;
        }

        if (
            !empty(
                $_POST['_report_unknown'][$fieldKey]
            )
        ) {
            $placeReportValues[$fieldKey] =
                llama_place_report_unknown_token();

            continue;
        }

        if ($fieldType === 'checkbox') {
            $placeReportValues[$fieldKey] =
                !empty(
                    $_POST[$fieldKey]
                )
                    ? '1'
                    : '0';

            continue;
        }

        if (
            $fieldType === 'multiselect'
        ) {
            $postedValues =
                $_POST[$fieldKey]
                ?? [];

            $placeReportValues[$fieldKey] =
                is_array($postedValues)
                    ? array_values(
                        array_map(
                            'strval',
                            $postedValues
                        )
                    )
                    : [];

            continue;
        }

        if (
            array_key_exists(
                $fieldKey,
                $_POST
            )
        ) {
            $postedValue =
                $_POST[$fieldKey];

            if (
                is_scalar(
                    $postedValue
                )
                || $postedValue === null
            ) {
                $placeReportValues[$fieldKey] =
                    (string) $postedValue;
            }
        }
    }
}


/*
 * =========================================================
 * SHARED FORM FIELD ALLOW-LIST
 * =========================================================
 */

$placeReportAllowedStoragePaths = array_keys(array_filter(
    llama_place_update_definitions(),
    static fn(array $definition): bool => empty($definition['ledger_only'])
        || llama_report_current_store_available($db)
));


/*
 * =========================================================
 * SHARED PLACE REPORT CONFIG
 * =========================================================
 */

/*
 * Observation metadata is rendered once in "Your observation" below.
 * Do not also render the Add Place date field inside the Place questions:
 * its empty required control would block native browser submission.
 */
$placeReportExternalFieldKeys = ['visited_at','visit_length_of_stay','visit_setup_types'];
if (!$isNeedsChanges) {
    foreach (llama_place_report_fields() as $key => $field) {
        if (!in_array($key, $placeReportExternalFieldKeys, true) && !llama_place_update_allows_field($field)) {
            $placeReportExternalFieldKeys[] = $key;
        }
    }
}


$placeReportMode =
    'update-report';
$placeReportOnlyScope = 'place';
$placeReportShowFieldHelp = true;
// The editable Place type drives dependencies; the published type remains
// fallback context when the contributor has not changed it.
$placeReportContextKeys = ['type'];
$placeReportUpdateContext = ['type' => (string) ($currentValues['type'] ?? '')];


$placeReportShowLocate = true;


$placeReportShowNameSuggestion =
    false;


/*
 * Updates use their own evidence-photo section below.
 */
$placeReportShowPhotos =
    false;


$placeReportExistingPhotos =
    [];


$placeReportPhotoContext =
    'update-place';


$placeReportPhotoMax =
    5;


$placeReportPhotoCsrf =
    llama_photo_csrf_token();


/*
 * =========================================================
 * UPDATE-SPECIFIC VALUES
 * =========================================================
 */

$visitedAtValue =
    (string) (
        $_POST['visited_at']
        ?? $editVisitedAt
    );


$visitLengthValue = (string) ($_POST['visit_length_of_stay'] ?? $editVisitLength);

$contributorNotesValue =
    (string) (
        $_POST['contributor_notes']
        ?? $editContributorNotes
    );


/*
 * =========================================================
 * PAGE
 * =========================================================
 */

$pageTitle =
    $isNeedsChanges
        ? 'Revise Update | Llama Scout'
        : 'Suggest an Update | Llama Scout';


$pageStyles = [
    'account/pages/update-place.css',
    'site/features/place-report-form.css',
    'site/features/contribution-tabs.css',
    'site/features/resource-form.css',
];


require dirname(__DIR__)
    . '/partials/header.php';


$e =
    static fn (mixed $value): string =>
        htmlspecialchars(
            (string) $value,
            ENT_QUOTES,
            'UTF-8'
        );

?>


<section class="contribution-page place-update-page">


    <header class="contribution-header place-update-header">


        <p class="eyebrow"><?= $isNeedsChanges ? 'Changes requested' : 'Update this Place' ?></p>
        <h1><?= $e((string) ($place['name'] ?? '')) ?></h1>
        <?php if (llama_contributor_can($db, $userId, 'submit_place')): ?>
            <a class="contribution-submit" data-add-site-to-place
                href="https://llamascout.com/add-site.php?place_id=<?= (int) $placeId ?>"
                target="_blank" rel="noopener">Add a Site</a>
        <?php endif; ?>

    </header>


    <?php if ($isPendingUpdate): ?>


        <div class="contribution-message">

            <i
                aria-hidden="true"
            ><?= llama_icon('clock') ?></i>


            <div>

                <strong>
                    This update is already in review.
                </strong>

                <span>
                    You can track its status from My Contributions.
                </span>

            </div>

        </div>


        <p>

            <a
                class="contribution-submit"
                href="/contributions.php"
            >
                View my contributions
            </a>

        </p>


    <?php else: ?>


        <?php if ($isNeedsChanges): ?>


            <section class="place-update-request-card">


                <div class="place-update-request-heading">

                    <i
                        aria-hidden="true"
                    ><?= llama_icon('alert-triangle') ?></i>


                    <div>

                        <span>
                            Moderator request
                        </span>

                        <strong>
                            Changes are needed before this update can be approved.
                        </strong>

                    </div>

                </div>


                <?php if (
                    !empty(
                        $openUpdate['review_notes']
                    )
                ): ?>

                    <p>
                        <?= nl2br(
                            $e(
                                $openUpdate['review_notes']
                            )
                        ) ?>
                    </p>

                <?php endif; ?>


            </section>


        <?php endif; ?>


        <?php if ($error): ?>


            <div
                class="contribution-message is-error"
                role="alert"
            >
                <?= $e(
                    $error
                ) ?>
            </div>


        <?php endif; ?>


        <div class="contribution-tab-shell" data-contribution-tabs
            data-contribution-initial="<?= $reportTargetIsScoped ? ((string) $reportTargetScope === 'area' ? 'area' : 'site') : 'place' ?>">
            <?php if (!$isScopedNeedsChanges): ?>
                <?php $contributionUpdatePlaceUrl = 'https://account.llamascout.com/update-place.php?slug='.rawurlencode($slug); ?>
                <?php require dirname(__DIR__) . '/partials/place-report/contribution-tabs.php'; ?>
            <?php endif; ?>
        <?php
            // Resolve public section identity through the canonical registry.
            // Section is presentation only; it never selects a writer or target.
            $updateGroups = llama_report_public_question_groups();
            $requestedSection = is_string($_GET['section'] ?? null) ? $_GET['section'] : '';
            $startFields = (array) ($updateGroups[$requestedSection][1] ?? []);
            if ($requestedSection === 'basic') $startFields = array_values(array_unique(['name','type',...$startFields,'activities','description']));
            if ($requestedSection === 'location') $startFields = array_values(array_diff($startFields,['activities']));
        ?>
        <form
            id="update-place-main-form"
            method="post"
            data-scout-start-fields="<?= $e(json_encode(array_values($startFields), JSON_THROW_ON_ERROR)) ?>"
            class="contribution-form add-place-form place-report-form place-update-form" data-contribution-report
            data-report-context="<?= $e(json_encode($placeReportUpdateContext, JSON_THROW_ON_ERROR)) ?>"
        >


        <div class="scout-card-navigation" data-scout-card-navigation hidden>
            <div class="scout-card-toolbar">
                <div class="scout-card-progress" data-scout-card-progress-wrap>
                    <progress data-scout-card-meter max="100" value="0" aria-label="Questionnaire progress"></progress>
                    <span data-scout-card-progress role="status" aria-live="polite">0%</span>
                </div>
                <button class="scout-card-view-link" type="button" data-scout-card-toggle aria-pressed="false">Full questionnaire</button>
            </div>
            <h2 data-scout-card-heading tabindex="-1" class="scout-card-heading"></h2>
        </div>
            <input type="hidden" name="_rating_scale_version" value="<?= llama_place_report_rating_scale_version() ?>">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= $e(
                    community_csrf_token()
                ) ?>"
            >


            <input
                type="hidden"
              name="slug"
                value="<?= $e(
                    $slug
                ) ?>"
            >


            <input
                type="hidden"
                name="photo_stage_token"
                value="<?= $e(
                    $_POST['photo_stage_token']
                    ?? ''
                ) ?>"
            >


            <input
                type="hidden"
                name="photos_json"
                value="<?= $e(
                    $_POST['photos_json']
                    ?? '[]'
                ) ?>"
            >


            <?php

            /*
             * Shared Place Report form.
             *
             * This is the same field definition and rendering
             * system used by the rest of the Place workflow.
             */
            /* Reporting target is displayed inside the established report form. */
            require_once dirname(__DIR__) . '/app/place-report/report-targets.php';
            $availableReportTargets = array_values(array_filter(llama_report_targets($db, $placeId),
                static fn(array $target):bool => $target['scope'] !== 'area'
                    || ($isScopedNeedsChanges && $reportTargetScope === 'area')));
            if (!$isNeedsChanges && llama_update_all_sites_allowed($userId)
                && array_filter($availableReportTargets, static fn(array $t):bool => $t['scope']==='site')) {
                $availableReportTargets[] = ['scope'=>'site','source'=>'all_sites','id'=>$placeId,
                    'label'=>'All Sites (Admin / Owner)'];
            }

            // Capacity is target-specific; read each gallery class once for this Place.
            $photoCounts = ['place' => [], 'site' => [], 'area' => []];
            $q = $db->prepare('SELECT COUNT(*) FROM place_images WHERE place_id=?');
            $q->execute([$placeId]);
            $photoCounts['place'][$placeId] = (int)$q->fetchColumn();
            foreach (['site'=>['place_campsite_images','campsite_id'],'area'=>['place_area_images','area_feature_id']] as $photoScope => [$table,$column]) {
                if (!array_filter($availableReportTargets,static fn($t)=>$t['scope']===$photoScope)) continue;
                $q = $db->prepare('SELECT '.$column.',COUNT(*) FROM '.$table.' WHERE place_id=? GROUP BY '.$column);
                $q->execute([$placeId]);
                $photoCounts[$photoScope] = $q->fetchAll(PDO::FETCH_KEY_PAIR);
            }
            foreach ($availableReportTargets as &$photoTarget) {
                $scope = $photoTarget['scope'];
                $source = $photoTarget['source'];
                $supported = ($scope==='place' && $source==='place') || ($scope==='site' && $source==='campsite_record') || ($scope==='area' && $source==='map_feature');
                $used = (int)($photoCounts[$scope][$photoTarget['id']] ?? 0);
                $pending = $isNeedsChanges && $scope===$reportTargetScope && $source===$reportTargetSource && (int)$photoTarget['id']===$reportTargetId ? count($editPhotos ?? []) : 0;
                $photoTarget['photo_remaining'] = $supported ? max(0,min(5-$pending,llama_location_gallery_photo_limit($scope)-$used-$pending)) : 0;
            }
            unset($photoTarget);

            // Preserve canonical typed answers when a moderator requests
            // changes or a POST fails validation. Multi-select sets (including
            // []), explicit No/0 and Unknown must not disappear on re-render.
            $initialScopedAnswers = [];
            if (in_array($reportTargetScope, ['site', 'area'], true)) {
                if ($_SERVER['REQUEST_METHOD'] === 'POST' && $reportTargetIsScoped) {
                    $postedScopedAnswers = json_decode(
                        (string) ($_POST['scoped_answers_json'] ?? '[]'), true
                    );
                    $postedDraft = [];
                    if (is_array($postedScopedAnswers) && array_is_list($postedScopedAnswers)) {
                        foreach ($postedScopedAnswers as $answer) {
                            if (!is_array($answer)
                                || !is_string($answer['key'] ?? null)
                                || !array_key_exists('value', $answer)) {
                                continue;
                            }
                            $postedDraft[$answer['key']] = $answer['value'];
                        }
                    }
                    $initialScopedAnswers = llama_scoped_update_form_values(
                        $reportTargetScope, $postedDraft
                    );
                } elseif ($isScopedNeedsChanges && is_array($editScopedPayload)) {
                    $initialScopedAnswers = llama_scoped_update_form_values(
                        $reportTargetScope, (array) ($editScopedPayload['answers'] ?? [])
                    );
                }
            }

            $initialReportTarget = [
                'scope' => $reportTargetScope,
                'source' => $reportTargetSource,
                'id' => $reportTargetId,
                'answers' => $initialScopedAnswers,
                'locked' => $isScopedNeedsChanges,
                'site_identity' => $isScopedNeedsChanges
                    ? (array) ($editScopedPayload['site_identity'] ?? []) : [],
            ];
            ?>
            <div class="contribution-update-content" data-contribution-update>
            <?php if (($_GET['bulk_saved'] ?? '') === '1' && llama_update_all_sites_allowed($userId)): ?>
                <p role="status">All Sites update saved.</p>
            <?php endif; ?>
            <input type="hidden" name="confirm_all_sites" value="" data-confirm-all-sites>
            <section class="contribution-section place-update-report-target" data-scout-card-step="Reporting target">
                <div class="contribution-section-body">
                    <div class="contribution-field contribution-field-wide">
                        <label for="place-update-report-target" data-contribution-target-label>Reporting target</label>
                        <select
                            id="place-update-report-target"
                            class="contribution-input"
                            data-report-target-search
                            <?= $isScopedNeedsChanges ? 'disabled' : '' ?>
                        >
                            <?php foreach (['place' => 'Entire Place', 'area' => 'Legacy Area (revision only)', 'site' => 'Sites'] as $targetGroup => $targetGroupLabel): ?>
                                <?php
                                $groupTargets = array_values(array_filter(
                                    $availableReportTargets,
                                    static fn (array $target): bool =>
                                        (string) ($target['scope'] ?? '') === $targetGroup
                                ));
                                if (!$groupTargets) {
                                    continue;
                                }
                                ?>
                                <optgroup label="<?= $e($targetGroupLabel) ?>">
                                    <?php foreach ($groupTargets as $target): ?>
                                        <?php
                                        $targetKey =
                                            (string) $target['scope'] . ':'
                                            . (string) $target['source'] . ':'
                                            . (int) $target['id'];
                                        $isSelected =
                                            (string) $target['scope'] === (string) $reportTargetScope
                                            && (string) $target['source'] === (string) $reportTargetSource
                                            && (int) $target['id'] === (int) $reportTargetId;
                                        ?>
                                        <option
                                            value="<?= $e($targetKey) ?>"
                                            <?= $isSelected ? 'selected' : '' ?>
                                        ><?= $e((string) $target['label']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <input type="hidden" name="report_target_scope" value="<?= $e($reportTargetScope) ?>" data-report-target-scope>
                    <input type="hidden" name="report_target_source" value="<?= $e($reportTargetSource) ?>" data-report-target-source>
                    <input type="hidden" name="report_target_id" value="<?= (int) $reportTargetId ?>" data-report-target-id>
                    <p class="place-update-report-target-status" data-report-target-status role="status">
                        Entire Place reports use the same review process.
                    </p>
                </div>
            </section>
            <script type="application/json" id="place-update-report-target-data"><?= json_encode(
                $availableReportTargets,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
            ) ?></script>
            <script type="application/json" id="place-update-report-initial-data"><?= json_encode(
                $initialReportTarget,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
            ) ?></script>
            <script defer src="<?= $e($siteUrl . '/js/place-update-report-target.js?v=' . filemtime(dirname(__DIR__) . '/js/place-update-report-target.js')) ?>"></script>
            <div data-place-update-place-fields>
            <?php require dirname(__DIR__) . '/partials/place-report/form.php'; ?>
            <?php
            /*
             * The Place form uses Place persistence paths, but scoped Site and
             * Area edits have their own verified writer. Supply any missing
             * canonical PHP controls as inert templates, never as an extra
             * Place form or additional POST answers. JS clones only the
             * selected target's controls into the scoped report section.
             */
            require_once dirname(__DIR__) . '/app/place-report/update-field-templates.php';
            // Build an independent library from the scoped inventory, not
            // from Place markup (which can contain compound controls).
            $scopedUpdateTemplates = llama_scoped_update_missing_field_templates([]);
            ?>
            <?php if ($scopedUpdateTemplates): ?>
                <fieldset data-scoped-field-templates hidden disabled aria-hidden="true">
                    <?php foreach ($scopedUpdateTemplates as $scopedField): ?>
                        <?php $renderField($scopedField, 'scoped-template-'); ?>
                    <?php endforeach; ?>
                </fieldset>
            <?php endif; ?>
            </div>
            <details class="contribution-section" data-place-update-scoped-fields
                <?= $initialScopedAnswers ? 'open' : '' ?> hidden>
                <summary><span data-contribution-scoped-title>Site details</span></summary>
                <div class="contribution-section-body">
                    <details class="contribution-section place-update-site-identity" data-place-update-site-identity data-scout-card-step="Site name, type &amp; location" hidden>
                        <summary><span>Site name, type &amp; location</span></summary>
                        <div class="contribution-section-body">
                            <div class="contribution-grid">
                                <label class="contribution-field">
                                    <span>Site name</span>
                                    <input type="text" maxlength="160" autocomplete="off"
                                           data-site-identity-name>
                                </label>
                                <label class="contribution-field">
                                    <span>Type of camping / Site</span>
                                    <select data-site-identity-type>
                                        <option value="">Not recorded</option>
                                        <?php foreach (llama_update_site_identity_types() as $typeKey => $typeLabel): ?>
                                            <option value="<?= $e($typeKey) ?>"><?= $e($typeLabel) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label class="contribution-field contribution-field-wide">
                                    <span>Site coordinates (latitude, longitude)</span>
                                    <input type="text" inputmode="decimal" autocomplete="off"
                                           placeholder="37.2522200, -107.2192000"
                                           data-site-identity-coordinates>
                                </label>
                            </div>
                            <input type="hidden" name="site_identity_json" value=""
                                   data-site-identity-json>
                        </div>
                    </details>
                    <div data-scoped-report-questions></div>
                    <input type="hidden" name="scoped_answers_json" value="" data-scoped-answers-json>
                </div>
            </details>
            <?php
            /* Use the same final layout definitions as the shared report form. */
            $scopedReportLayoutGroups = llama_place_report_layout_groups();
            $scopedReportLayoutGroups['legacy_review'] = [
                'review' => 'Questions for Review',
            ];
            $scopedReportLayoutSections = [
                'getting_there' => 'Getting There',
                'place' => 'Place',
                'site' => 'Site',
                'legacy_review' => 'Legacy Review',
            ];
            $scopedReportFieldData = array_values(array_map(
                static function (array $field) use (
                    $scopedReportLayoutGroups,
                    $scopedReportLayoutSections,
                    $placeReportExternalFieldKeys
                ): array {
                    $layoutSection = (string) ($field['layout_section'] ?? '');
                    $layoutGroup = (string) ($field['layout_group'] ?? '');

                    if (
                        !isset($scopedReportLayoutGroups[$layoutSection])
                        || !array_key_exists(
                            $layoutGroup,
                            $scopedReportLayoutGroups[$layoutSection]
                        )
                    ) {
                        $layoutSection = 'legacy_review';
                        $layoutGroup = 'review';
                    }

                    return [
                        'key' => (string) $field['key'],
                        'label' => (string) $field['label'],
                        'approved_group' => (string) ($field['approved_question_group'] ?? ''),
                        'prefill_fact' => llama_place_update_prefill_fact($field),
                        'layout_section' => $layoutSection,
                        'layout_group' => $layoutGroup,
                        'layout_section_label' => $scopedReportLayoutSections[$layoutSection],
                        'layout_group_label' => $scopedReportLayoutGroups[$layoutSection][$layoutGroup],
                        'applicable_if' => (array) ($field['applicable_if'] ?? []),
                        'min_characters' => max(0, (int) ($field['min_characters'] ?? 0)),
                        'type' => (string) $field['type'],
                        'rating_min' => $field['rating_min'] ?? null,
                        'scopes' => array_values((array) ($field['report_scopes'] ?? ['place'])),
                        'options' => (array) ($field['options'] ?? []),
                        'facility_kinds' => array_values((array) ($field['facility_kinds'] ?? [])),
                        // Match the server-side verified Area feature-type rules.
                        // Null = unrestricted; [] = no eligible feature types.
                        'area_feature_types' => array_key_exists('area_feature_types', $field)
                            ? array_values((array) $field['area_feature_types']) : null,
                        'unknown' => !empty($field['allow_unknown']),
                        'derived' => !empty($field['derived']),
                        'location' => !empty($field['location_field']),
                        'excluded' => in_array($field['key'], $placeReportExternalFieldKeys, true)
                            || !empty($field['pricing_managed'])
                            || !llama_place_update_allows_field($field),
                    ];
                },
                llama_report_questions()
            ));
            ?>
            <script type="application/json" id="place-update-scoped-fields-data"><?= json_encode(
                $scopedReportFieldData,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
            ) ?></script>


            <?php require dirname(__DIR__) . '/partials/place-report/update-visit-details.php'; ?>

            <section class="contribution-section place-update-photo-section" id="contribution-photos" data-update-evidence-section data-scout-card-step="Photos">
                <div class="photo-fallback-card">
                    <img src="<?= $e(llama_contribution_photo_url($db)) ?>" alt="" loading="lazy">
                    <div>
                        <p>Illustration</p>
                        <h2 data-contribution-photo-title>Place photos</h2>
                        <button type="button" class="photo-fallback-card-action" data-contribution-photo-button hidden>
                            <?= llama_icon('camera') ?> Add photos
                        </button>
                    </div>
                </div>
                <div class="contribution-section-body">


                    <?php if (
                        $isNeedsChanges
                        && $editPhotos
                    ): ?>


                        <div class="place-update-existing-photos">


                            <strong>
                                Already attached
                            </strong>


                            <p>
                                These photos remain attached to this update.
                                Add more evidence below if moderation requested it.
                            </p>


                            <div class="place-update-photo-grid">


                                <?php foreach (
                                    $editPhotos
                                    as $photo
                                ): ?>


                                    <?php

                                    $src =
                                        llama_place_report_photo_path(
                                            $photo
                                        );


                                    $photoUrl =
                                        llama_place_report_photo_url(
                                            $photo
                                        );

                                    ?>


                                    <?php if (
                                        $src !== ''
                                        && $photoUrl !== ''
                                    ): ?>


                                        <img
                                            src="<?= $e(
                                                $photoUrl
                                            ) ?>"
                                            alt="<?= $e(
                                                is_array($photo)
                                                    ? (
                                                        $photo['alt']
                                                        ?? ''
                                                    )
                                                    : ''
                                            ) ?>"
                                            loading="lazy"
                                        >


                                    <?php endif; ?>


                                <?php endforeach; ?>


                            </div>


                        </div>


                    <?php endif; ?>


                    <div
                        data-photo-uploader
                        data-photo-context="update-place"
                        data-photo-max="5"
                        data-photo-dynamic-cap="1"
                        data-photo-csrf="<?= $e(
                            llama_photo_csrf_token()
                        ) ?>"
                        data-photo-title="Photos from this visit"
                        data-photo-help="Add current photos showing what changed, up to the available gallery space (5 per update). Signs, gates, roads, closures, amenities, and obstructions are especially useful."
                    ></div>


                </div>


            </section>
            </div>


        <div class="scout-card-controls" data-scout-card-controls hidden>
            <span class="scout-card-gesture" data-scout-card-gesture-help aria-hidden="true">← Swipe →</span>
            <div class="scout-card-buttons">
                <button type="button" data-scout-card-back>Back</button>
                <button type="button" data-scout-card-next>Next</button>
            </div>
        </div>
            <div class="contribution-actions add-place-submit-bar" data-contribution-actions>
                <span data-scoped-field-notice role="status" aria-live="polite" hidden></span>


                <button
                    class="contribution-submit"
                    type="submit"
                    data-update-visit-submit
                >

                    <i
                        aria-hidden="true"
                    ><?= llama_icon('send') ?></i>


                    <span data-update-submit-label><?= $isNeedsChanges
                        ? 'Resubmit Update'
                        : 'Submit Update' ?></span>

                </button>


            </div>


        </form>


        </div>


    <?php endif; ?>


</section>


<script
    src="https://llamascout.com/js/add-place-location.js?v=<?= (int) filemtime(dirname(__DIR__) . '/js/add-place-location.js') ?>"
></script>

<script
    src="https://llamascout.com/js/place-report-form.js?v=<?= is_file(dirname(__DIR__) . '/js/place-report-form.js')
        ? (int) filemtime(dirname(__DIR__) . '/js/place-report-form.js')
        : 1 ?>"
></script>


<?php

require dirname(__DIR__)
    . '/partials/footer.php';

?>

