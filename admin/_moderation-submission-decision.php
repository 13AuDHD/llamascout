<?php

declare(strict_types=1);
?>

<div class="admin-moderation-detail">
    <h2>Decision</h2>

    <form
        method="post"
        class="admin-moderation-form admin-submission-decision-form"
    >
        <input
            type="hidden"
            name="id"
            value="<?= $submissionId ?>"
        >

        <input type="hidden" name="_rating_scale_version" value="<?= llama_place_report_rating_scale_version() ?>">
        <input
            type="hidden"
            name="csrf_token"
            value="<?= moderation_e($csrfToken) ?>"
        >

        <div class="admin-submission-publish-row">
            <label>
                Publish status

                <select
                    name="publish_status"
                    <?= $meetsMinimumApproval
                        ? ''
                        : 'disabled'
                    ?>
                >
                    <option value="active">Active</option>
                    <option value="featured">Featured</option>
                </select>
            </label>

            <button
                class="admin-moderation-button is-primary admin-submission-approve"
                type="submit"
                name="action"
                value="approve"
                <?= $meetsMinimumApproval
                    ? ''
                    : 'disabled aria-disabled="true"'
                ?>
            >
                <i aria-hidden="true">
                    <?= llama_icon('circle-check') ?>
                </i>

                <?= $meetsMinimumApproval
                    ? 'Approve and Publish'
                    : 'Below Minimum Completion'
                ?>
            </button>
        </div>

        <?php if (!$meetsMinimumApproval): ?>
            <div class="admin-moderation-notice">
                Approval is unavailable because this report is
                <?= number_format($completionPercent) ?>%
                complete. The configured minimum is
                <?= number_format(
                    $minimumApprovalPercent
                ) ?>%.
            </div>
        <?php endif; ?>

        <label>
            Review notes

            <textarea
                name="review_notes"
                rows="5"
                placeholder="Required when not approving. Also useful for documenting anything you corrected or verified."
            ></textarea>
        </label>

        <div class="admin-moderation-actions admin-submission-secondary-actions">
            <button
                class="admin-moderation-button is-warning"
                type="submit"
                name="action"
                value="needs-changes"
            >
                Request Changes
            </button>

            <button
                class="admin-moderation-button is-danger"
                type="submit"
                name="action"
                value="rejected"
            >
                Not Approved
            </button>

            <button
                class="admin-moderation-button admin-submission-delete"
                type="submit"
                name="action"
                value="delete"
                data-delete-submission
            >
                <i aria-hidden="true">
                    <?= llama_icon('trash') ?>
                </i>
                Delete Submission
            </button>
        </div>
    </form>
</div>
