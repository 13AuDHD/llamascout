<?php
// Rendered only by the authenticated New Submissions page.
if (!isset($tab, $adminUser) || $tab !== 'sites') {
    http_response_code(404);
    exit;
}
?>
<?php if (!$ready): ?>
    <div class="admin-notice is-error" role="alert">
        Install <code>tools/migrations/20261118_standalone_site_submissions.sql</code>
        before reviewing new Site submissions.
    </div>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <div class="admin-notice is-error" role="alert"><?= $e($error) ?></div>
<?php endif; ?>
<?php if (isset($_GET['reviewed'])): ?>
    <div class="admin-notice" role="status">
        Site review saved. <?= isset($_GET['site']) ? 'Published Site #' . (int) $_GET['site'] : '' ?>
    </div>
<?php endif; ?>

<?php if ($counts['sites'] > count($items) && $items): ?>
    <p class="admin-notice">Showing the oldest <?= count($items) ?> of <?= number_format($counts['sites']) ?> Sites awaiting review.</p>
<?php endif; ?>
<?php if (!$items): ?>
    <?php if ($ready): ?>
    <section class="admin-panel">
        <div class="admin-empty-state">
            <i aria-hidden="true"><?= llama_icon('circle-check') ?></i>
            <h2>Queue clear.</h2>
            <p>There are no new Site submissions waiting for review.</p>
        </div>
    </section>
    <?php endif; ?>
<?php else: ?>
    <?php foreach ($items as $item): ?>
        <?php
        $data = json_decode((string) $item['submission_data'], true);
        $data = is_array($data) ? $data : [];
        $answers = is_array($data['answers'] ?? null) ? $data['answers'] : [];
        $photos = llama_site_submission_photos($data, (int) $item['id']);
        ?>
        <article class="admin-panel" id="site-submission-<?= (int) $item['id'] ?>">
            <header class="admin-panel-header">
                <div>
                    <p>Site submission #<?= (int) $item['id'] ?>
                       · <?= $e($item['contributor_name'] ?? 'Member') ?></p>
                    <h2><?= $e($item['site_name']) ?></h2>
                    <p>Parent Place: <?= $e($item['place_name']) ?>
                       <?php if ((int) ($item['place_id'] ?? 0) > 0): ?>
                           (#<?= (int) $item['place_id'] ?>)
                       <?php else: ?>
                           (Place submission #<?= (int) ($item['parent_submission_id'] ?? 0) ?>)
                       <?php endif; ?>
                       · Visited <?= $e($data['visit_date'] ?? 'Unknown') ?></p>
                    <?php if ((int) ($item['place_id'] ?? 0) < 1): ?>
                        <p class="admin-notice" role="status">Parent Place: <?= $e(moderation_status_label((string) ($item['parent_submission_status'] ?? 'unavailable'))) ?>.
                            Approve the Parent Place before publishing this Site.</p>
                    <?php endif; ?>
                    <p><?= is_array($data['coordinates'] ?? null)
                        ? 'Site coordinates: ' . $e($data['coordinates']['latitude'] ?? '')
                            . ', ' . $e($data['coordinates']['longitude'] ?? '')
                        : 'No Site marker submitted; coordinates can be added later.' ?></p>
                </div>
            </header>
            <details>
                <summary>Review <?= count($answers) ?> Site answers</summary>
                <dl>
                    <?php foreach ($answers as $key => $value): ?>
                        <?php if (!isset($siteFields[$key])) continue; ?>
                        <dt><strong><?= $e($siteFields[$key]['label']) ?></strong></dt>
                        <dd><?= $e($value === llama_place_report_unknown_token()
                            ? '? Unknown'
                            : (is_array($value) ? implode(', ', array_map('strval', $value))
                                : (is_bool($value) ? ($value ? 'Yes' : 'No') : $value))) ?></dd>
                    <?php endforeach; ?>
                </dl>
            </details>
            <?php if ($photos): ?>
                <details>
                    <summary>Review <?= count($photos) ?> submitted Site photos</summary>
                    <div class="admin-site-review-photos">
                        <?php foreach ($photos as $photo): ?>
                            <figure>
                                <img src="<?= $e(llama_photo_public_url((string) $photo['path'])) ?>"
                                     alt="<?= $e($photo['alt'] ?? 'Submitted Site photo') ?>"
                                     loading="lazy" class="admin-site-review-photo">
                                <figcaption><?= $e($photo['alt'] ?? '') ?></figcaption>
                            </figure>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>
            <form method="post" action="/submissions.php?tab=sites#site-submission-<?= (int) $item['id'] ?>">
                <input type="hidden" name="_rating_scale_version" value="<?= llama_place_report_rating_scale_version() ?>">
                <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                <input type="hidden" name="submission_id" value="<?= (int) $item['id'] ?>">
                <label>
                    Review notes (required when rejecting or requesting changes)
                    <textarea name="review_notes" rows="3" maxlength="4000"></textarea>
                </label>
                <div class="admin-actions">
                    <button class="admin-button" type="submit"
                            name="site_decision" value="approved" <?= (int) ($item['place_id'] ?? 0) > 0 ? '' : 'disabled' ?>>Approve &amp; publish Site</button>
                    <button class="admin-button is-muted" type="submit"
                            name="site_decision" value="needs-changes">Request Changes</button>
                    <button class="admin-button is-muted" type="submit"
                            name="site_decision" value="rejected">Reject Site</button>
                </div>
            </form>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
