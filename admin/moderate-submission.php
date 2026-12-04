<?php

declare(strict_types=1);

require_once dirname(__DIR__)
    . '/app/bootstrap.php';

require_once dirname(__DIR__)
    . '/app/mail.php';

require_once dirname(__DIR__)
    . '/app/admin-users.php';

require_once dirname(__DIR__)
    . '/app/place-report.php';

require_once dirname(__DIR__)
    . '/app/place-submission-history.php';

require_once dirname(__DIR__)
    . '/app/points.php';

$adminUser =
    moderation_require_admin();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    llama_place_report_require_rating_version_page($_POST);
}

$db = db();

$csrfToken =
    moderation_csrf_token();

require_once __DIR__
    . '/_dashboard.php';

$stats =
    admin_dashboard_stats(
        $db
    );

$adminNavCounts = [
    'new_places' =>
        $stats['new_places'],
    'updates' =>
        $stats['updates'],
    'reports' =>
        $stats['reports'],
    'orders' =>
        $stats['orders'],
    'scout_reviews' =>
        $stats['scout_reviews'],
];

$submissionId =
    (int) (
        $_GET['id']
        ?? $_POST['id']
        ?? 0
    );

$adminPageTitle =
    'Review New Place';

$adminPageEyebrow =
    'Moderation';

$adminActiveNav =
    'submissions';

$adminPageActions =
    '<a class="admin-button" href="/edit-submission.php?id='
    . $submissionId
    . '">'
    . '<i aria-hidden="true">'
    . llama_icon('edit')
    . '</i> '
    . 'Edit Submission'
    . '</a>';

$item =
    moderation_submission(
        $db,
        $submissionId
    );

$error = '';

if (!$item) {
    http_response_code(404);

    require __DIR__
        . '/_header.php';

    echo '<div class="admin-moderation-notice">Submission not found.</div>';

    require __DIR__
        . '/_footer.php';

    exit;
}

if (
    $_SERVER['REQUEST_METHOD']
    === 'POST'
) {
    $approvalPhotoCopies =
        [];

    try {
        if (
            !moderation_verify_csrf(
                (string) (
                    $_POST['csrf_token']
                    ?? ''
                )
            )
        ) {
            throw new RuntimeException(
                'Your session could not be verified. Reload the page and try again.'
            );
        }

        $action =
            (string) (
                $_POST['action']
                ?? ''
            );

        $notes =
            trim(
                (string) (
                    $_POST['review_notes']
                    ?? ''
                )
            );

        if ($action === 'delete') {
            $db->beginTransaction();

            $deletedSubmission =
                llama_place_submission_delete_unpublished(
                    $db,
                    $submissionId
                );

            admin_users_audit(
                $db,
                (int) $adminUser['id'],
                (int) $deletedSubmission['user_id'],
                'place.submission_deleted',
                'Deleted new Place submission #'
                . $submissionId
                . '.',
                [
                    'submission_id' =>
                        $submissionId,
                    'place_name' =>
                        (string) (
                            $deletedSubmission['place_name']
                            ?? ''
                        ),
                    'status' =>
                        (string) (
                            $deletedSubmission['status']
                            ?? ''
                        ),
                ]
            );

            $db->commit();

            llama_place_submission_remove_files(
                $submissionId
            );

            header(
                'Location: /submissions.php?deleted=1'
            );

            exit;
        }

        $currentData =
            is_array(
                $item['data']
                ?? null
            )
                ? $item['data']
                : [];

        $pointInput =
            llama_place_report_scoring_input_from_data(
                $currentData
            );

        $pointEstimate =
            llama_points_estimate_new_place(
                $db,
                $pointInput,
                count(
                    is_array(
                        $currentData['photos']
                        ?? null
                    )
                        ? $currentData['photos']
                        : []
                ),
                ($currentData['_submission_target_kind'] ?? '') === 'place'
            );

        $points =
            (int) (
                $pointEstimate[
                    'estimated_points'
                ]
                ?? 0
            );

        $minimumApprovalPercent =
            llama_points_policy_required(
                $db,
                'new_place_minimum_approval_percent'
            );

        $actionCompletionPercent =
            (int) (
                $pointEstimate[
                    'completion_percent'
                ]
                ?? 0
            );

        if (
            $action === 'approve'
            && $actionCompletionPercent
                < $minimumApprovalPercent
        ) {
            throw new RuntimeException(
                'This Place is only '
                . $actionCompletionPercent
                . '% complete. It must be at least '
                . $minimumApprovalPercent
                . '% complete before approval.'
            );
        }

        $db->beginTransaction();

        if ($action === 'approve') {
            $status =
                (string) (
                    $_POST['publish_status']
                    ?? 'active'
                );

            llama_place_submission_record_terminal_review(
                $db,
                $submissionId,
                (int) $adminUser['id'],
                'approved',
                $notes
            );

            $approvalPhotoCopies =
                [];

            $placeId =
                moderation_approve_new_place(
                    $db,
                    $submissionId,
                    (int) $adminUser['id'],
                    $status,
                    $notes,
                    $points,
                    $approvalPhotoCopies
                );

            /*
             * The published Place needs the explicit Unknown list
             * because normalized SQL columns use NULL for both an
             * untouched question and an explicit Unknown answer.
             */


            admin_users_audit(
                $db,
                (int) $adminUser['id'],
                (int) $item['user_id'],
                'place.submission_approved',
                'Approved new Place submission #'
                . $submissionId
                . '.',
                [
                    'submission_id' =>
                        $submissionId,
                    'place_id' =>
                        $placeId,
                    'publish_status' =>
                        $status,
                    'points_awarded' =>
                        $points,
                ]
            );

            $db->commit();

            /*
             * The approval is now durable in the database.
             * It is finally safe to remove the original submission files.
             */
            llama_place_submission_remove_files(
                $submissionId
            );

            try {
                $publishedPlaceStmt =
                    $db->prepare(
                        'SELECT name, slug
                         FROM places
                         WHERE id = ?
                         LIMIT 1'
                    );

                $publishedPlaceStmt->execute([
                    $placeId,
                ]);

                $publishedPlace =
                    $publishedPlaceStmt->fetch(
                        PDO::FETCH_ASSOC
                    )
                    ?: [];

                $placeName = trim(
                    (string) (
                        $publishedPlace['name']
                        ?? $currentData['name']
                        ?? 'this Place'
                    )
                );

                $placeSlug = trim(
                    (string) (
                        $publishedPlace['slug']
                        ?? ''
                    )
                );

                send_contribution_review_email(
                    $db,
                    (int) $item['user_id'],
                    'approved',
                    'new Place submission',
                    $submissionId,
                    $placeName,
                    $notes,
                    $points,
                    'https://account.llamascout.com/submissions.php',
                    $placeSlug !== ''
                        ? 'https://llamascout.com/place.php?place='
                            . rawurlencode($placeSlug)
                        : 'https://llamascout.com/map.php'
                );
            } catch (Throwable $emailException) {
                llama_log_caught_exception(
                    $emailException,
                    'email.contribution_review',
                    [
                        'submission_id' =>
                            $submissionId,
                        'review_status' =>
                            'approved',
                    ]
                );
            }

            header(
                'Location: /submissions.php?approved='
                . $placeId
            );

            exit;
        }

        if (
            in_array(
                $action,
                [
                    'needs-changes',
                    'rejected',
                ],
                true
            )
        ) {
            if ($notes === '') {
                throw new InvalidArgumentException(
                    $action === 'needs-changes'
                        ? 'Add clear review notes explaining what the contributor needs to change.'
                        : 'Add review notes explaining why the submission was not approved.'
                );
            }

            if ($action === 'needs-changes') {
                llama_place_submission_record_change_request(
                    $db,
                    $submissionId,
                    (int) $adminUser['id'],
                    $notes,
                    $currentData
                );
            } else {
                llama_place_submission_record_terminal_review(
                    $db,
                    $submissionId,
                    (int) $adminUser['id'],
                    'rejected',
                    $notes
                );
            }

            moderation_set_submission_status(
                $db,
                $submissionId,
                (int) $adminUser['id'],
                $action,
                $notes
            );

            $auditAction =
                $action === 'needs-changes'
                    ? 'place.submission_changes_requested'
                    : 'place.submission_rejected';

            $auditSummary =
                $action === 'needs-changes'
                    ? 'Requested changes to new Place submission #'
                        . $submissionId
                        . '.'
                    : 'Rejected new Place submission #'
                        . $submissionId
                        . '.';

            admin_users_audit(
                $db,
                (int) $adminUser['id'],
                (int) $item['user_id'],
                $auditAction,
                $auditSummary,
                [
                    'submission_id' =>
                        $submissionId,
                    'review_notes' =>
                        $notes,
                ]
            );

            $db->commit();

            if ($action === 'rejected') {
                /*
                 * The rejected status, review history, and Admin audit
                 * are now durable. It is finally safe to remove the
                 * contributor's source submission files.
                 */
                llama_place_submission_remove_files(
                    $submissionId
                );
            }

            try {
                send_contribution_review_email(
                    $db,
                    (int) $item['user_id'],
                    $action,
                    'new Place submission',
                    $submissionId,
                    trim(
                        (string) (
                            $currentData['name']
                            ?? 'this Place'
                        )
                    ),
                    $notes,
                    0,
                    'https://account.llamascout.com/submissions.php',
                    ''
                );
            } catch (Throwable $emailException) {
                llama_log_caught_exception(
                    $emailException,
                    'email.contribution_review',
                    [
                        'submission_id' =>
                            $submissionId,
                        'review_status' =>
                            $action,
                    ]
                );
            }

            header(
                'Location: /submissions.php?updated=1'
            );

            exit;
        }

        throw new InvalidArgumentException(
            'Choose a moderation action.'
        );

    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        if ($approvalPhotoCopies) {
            moderation_cleanup_copied_place_photos(
                $approvalPhotoCopies
            );

            $approvalPhotoCopies =
                [];
        }

        $reference =
            llama_log_caught_exception(
                $exception,
                'admin.moderate_submission',
                [
                    'submission_id' =>
                        $submissionId,
                    'action' =>
                        $action
                        ?? '',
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
                    'The moderation action could not be completed.',
                    $reference
                );
    }

    $item =
        moderation_submission(
            $db,
            $submissionId
        );
}

try {
    llama_place_submission_capture_resubmission_if_needed(
        $db,
        $submissionId,
        $item
    );
} catch (Throwable $historyException) {
    llama_log_caught_exception(
        $historyException,
        'admin.moderate_submission.history_capture',
        [
            'submission_id' =>
                $submissionId,
        ]
    );
}

require __DIR__
    . '/_header.php';

$data =
    is_array(
        $item['data']
        ?? null
    )
        ? $item['data']
        : [];

$photos =
    is_array(
        $data['photos']
        ?? null
    )
        ? $data['photos']
        : [];

$sitePhotos = llama_place_report_first_site_photos($data, $submissionId);

$pointInput =
    llama_place_report_scoring_input_from_data(
        $data
    );

$newPlacePointEstimate =
    llama_points_estimate_new_place(
        $db,
        $pointInput,
        count($photos),
        ($data['_submission_target_kind'] ?? '') === 'place'
    );

$completionSummary =
    llama_new_place_completion_summary(
        $pointInput,
        count($photos),
        ($data['_submission_target_kind'] ?? '') === 'place'
    );

$answered =
    (int) (
        $completionSummary['answered']
        ?? 0
    );

$totalFields =
    (int) (
        $completionSummary['total']
        ?? 0
    );

$completionPercent =
    (int) (
        $completionSummary['percent']
        ?? 0
    );

$minimumApprovalPercent =
    llama_points_policy_required(
        $db,
        'new_place_minimum_approval_percent'
    );

$meetsMinimumApproval =
    $completionPercent
    >= $minimumApprovalPercent;

$missingQuestions =
    array_values(
        (array) (
            $completionSummary['missing']
            ?? []
        )
    );

$unknownCount =
    count(
        llama_place_report_unknown_fields(
            $data
        )
    );

$placeReportData =
    $data;

$placeReportReadMode =
    'moderation';
?>

<link
    rel="stylesheet"
    href="https://llamascout.com/css/scout-report-cards.css"
>

<link
    rel="stylesheet"
    href="https://llamascout.com/css/site/features/place-report-form.css"
>

<?php if ($error !== ''): ?>
    <div class="admin-moderation-notice">
        <?= moderation_e($error) ?>
    </div>
<?php endif; ?>

<div class="admin-moderation-detail">
    <h2>
        <?= moderation_e(
            $item['place_name']
        ) ?>
    </h2>

    <p>
        Submitted by

        <strong>
            <?= moderation_e(
                $item['display_name']
                ?: $item['username']
            ) ?>
        </strong>

        on

        <?= moderation_e(
            llama_format_viewer_datetime(
                (string) $item['submitted_at']
            )
        ) ?>.
    </p>
</div>

<?php
require __DIR__
    . '/_moderation-submission-history.php';
?>

<section
    class="admin-moderation-detail admin-moderation-review-readiness"
>
    <header class="admin-moderation-section-header">
        <div>
            <p class="admin-moderation-eyebrow">
                <i aria-hidden="true">
                    <?= llama_icon('clipboard-check') ?>
                </i>

                Review Readiness
            </p>

            <h2>
                Place Report Completeness
            </h2>

            <p>
                This uses the canonical Place Report completion engine.
                Only applicable questions are counted. Known and Unknown responses count as addressed.
                Unanswered questions do not.
            </p>
        </div>
    </header>

    <div class="admin-moderation-readiness-grid">
        <div>
            <span>Report completion</span>

            <strong>
                <?= number_format($completionPercent) ?>%
            </strong>
        </div>

        <div>
            <span>Minimum to approve</span>

            <strong>
                <?= number_format(
                    $minimumApprovalPercent
                ) ?>%
            </strong>
        </div>

        <div>
            <span>Approval readiness</span>

            <strong>
                <?= $meetsMinimumApproval
                    ? 'Ready'
                    : 'Below minimum'
                ?>
            </strong>
        </div>

        <div>
            <span>Questions addressed</span>

            <strong>
                <?= number_format($answered) ?>
                /
                <?= number_format($totalFields) ?>
            </strong>
        </div>

        <div>
            <span>Still unanswered</span>

            <strong>
                <?= number_format(
                    count($missingQuestions)
                ) ?>
            </strong>
        </div>

        <div>
            <span>Explicit Unknown</span>

            <strong>
                <?= number_format(
                    $unknownCount
                ) ?>
            </strong>
        </div>

        <div>
            <span>Submitted Place photos</span>

            <strong>
                <?= number_format(
                    count($photos)
                ) ?>
            </strong>
        </div>

        <div>
            <span>Submitted first Site photos</span>
            <strong><?= number_format(count($sitePhotos)) ?></strong>
        </div>
    </div>

    <?php if (!$meetsMinimumApproval): ?>
        <div class="admin-moderation-notice">
            This report is
            <?= number_format($completionPercent) ?>%
            complete. New Places must be at least
            <?= number_format(
                $minimumApprovalPercent
            ) ?>%
            complete before approval. Request changes from the
            contributor before publishing this Place.
        </div>
    <?php endif; ?>
</section>

<?php if (is_array($data['_first_area'] ?? null)): ?>
    <?php
        $pendingArea = $data['_first_area'];
        require_once dirname(__DIR__) . '/app/area-submissions.php';
        $areaTarget = [
            'scope' => 'area', 'source' => 'map_feature',
            'feature_type' => $pendingArea['feature_type'] ?? '',
            'facility_kind' => $pendingArea['facility_kind'] ?? '',
        ];
        $areaQuestions = llama_report_questions_for_area_target($areaTarget);
        $areaAnswers = is_array($pendingArea['answers'] ?? null)
            ? $pendingArea['answers'] : [];
    ?>
    <section class="admin-panel">
        <h2>First Area included with this new Place</h2>
        <p><strong><?= moderation_e((string) ($pendingArea['area_name'] ?? 'Area')) ?></strong>
            · <?= moderation_e(str_replace('_', ' ', (string) ($pendingArea['feature_type'] ?? ''))) ?>
            <?= !empty($pendingArea['facility_kind'])
                ? ' · ' . moderation_e((string) $pendingArea['facility_kind']) : '' ?>
        </p>
        <p>
            <?php if (!empty($pendingArea['coordinates'])): ?>
                Location: <?= moderation_e((string) $pendingArea['coordinates']) ?>.
                Approval will create this Area's own purple map point.
            <?php else: ?>
                No location provided. Approval will publish an unmapped Area.
            <?php endif; ?>
        </p>
        <dl>
            <?php foreach ($areaAnswers as $key => $value): ?>
                <?php if (!isset($areaQuestions[$key])) continue; ?>
                <dt><strong><?= moderation_e((string) $areaQuestions[$key]['label']) ?></strong></dt>
                <dd><?= moderation_e($value === llama_place_report_unknown_token()
                    ? '? Unknown'
                    : (is_array($value) ? implode(', ', array_map('strval',$value)) : (string) $value)) ?></dd>
            <?php endforeach; ?>
        </dl>
    </section>
<?php endif; ?>

<section class="scout-report">
    <header class="scout-report-header">
        <p class="admin-moderation-eyebrow">
            Shared Place Report
        </p>

        <h2>
            Questions and answers
        </h2>
    </header>

    <?php
    require dirname(__DIR__)
        . '/partials/place-report/read-only.php';
    ?>
</section>

<?php if ($photos): ?>
    <div class="admin-moderation-detail">
        <h2>Submitted Photos</h2>

        <div class="admin-moderation-photo-grid">
            <?php foreach ($photos as $photo): ?>
                <?php
                $src =
                    llama_place_report_photo_path(
                        $photo
                    );

                $photoUrl =
                    function_exists(
                        'llama_place_report_photo_url'
                    )
                        ? llama_place_report_photo_url(
                            $photo
                        )
                        : (
                            preg_match(
                                '#^https?://#i',
                                $src
                            )
                                ? $src
                                : 'https://llamascout.com/'
                                    . ltrim(
                                        $src,
                                        '/'
                                    )
                        );
                ?>

                <?php if ($src !== ''): ?>
                    <img
                        src="<?= moderation_e($photoUrl) ?>"
                        alt="<?= moderation_e(
                            is_array($photo)
                                ? ($photo['alt'] ?? '')
                                : ''
                        ) ?>"
                    >
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($sitePhotos): ?>
    <div class="admin-moderation-detail">
        <h2>First Site Photos</h2>
        <p>These photos belong to the first Site, not the Place gallery.
           They are published to that Site only when the Place is approved.</p>
        <div class="admin-moderation-photo-grid">
            <?php foreach ($sitePhotos as $sitePhoto): ?>
                <img src="<?= moderation_e(llama_place_report_photo_url($sitePhoto)) ?>"
                     alt="<?= moderation_e((string) ($sitePhoto['alt'] ?? 'First Site photo')) ?>"
                     loading="lazy">
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php
require __DIR__
    . '/_moderation-new-place-points.php';
?>

<?php
require __DIR__
    . '/_moderation-submission-decision.php';
?>

<link
    rel="stylesheet"
    href="https://llamascout.com/css/admin/pages/moderate-submission-history.css"
>

<script src="https://llamascout.com/js/admin/moderate-submission.js"></script>

<?php
require __DIR__
    . '/_footer.php';
?>
