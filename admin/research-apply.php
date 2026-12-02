<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-apply-place.php';

$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');
$db = db();
$placeId = filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$runId = is_string($_GET['run'] ?? null) ? $_GET['run'] : '';
$error = '';
$notice = '';
$place = null;
$plan = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])) {
        $error = 'Your session expired. Reload the application preview.';
    } elseif (!is_string($_POST['version'] ?? null)) {
        $error = 'Invalid application preview.';
    } else {
        try {
            $count = llama_research_apply_place($db,$placeId,$runId,(int)$adminUser['id'],
                $_POST['version'],($_POST['confirm_apply'] ?? '') === '1');
            header('Location: /research-apply.php?id='.$placeId.'&run='.$runId.'&applied='.$count,true,303);
            exit;
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = 'Application could not be completed. The batch was rolled back. Check the Research Scout application migration and the current questionnaire.';
        }
    }
}
try {
    $place = admin_place_get($db,$placeId);
    if (!$place) throw new InvalidArgumentException('Place not found.');
    $plan = llama_research_apply_place_preview($db,$placeId,$runId);
    if (isset($_GET['applied']) && filter_var($_GET['applied'],FILTER_VALIDATE_INT) !== false) {
        $notice = (int)$_GET['applied'].' approved Place answers applied to the questionnaire.';
    }
} catch (InvalidArgumentException $e) {
    if ($error === '') $error = $e->getMessage();
} catch (Throwable $e) {
    if ($error === '') $error = 'Application preview unavailable. Check the Research Scout application migration and canonical current-answer storage.';
}
$statusLabels = [
    'ready'=>'Ready to apply','applied'=>'Previously applied','already_recorded'=>'Skipped: already answered or Unknown',
    'not_eligible'=>'Skipped: no longer eligible or applicable','invalid_value'=>'Skipped: answer no longer valid',
    'conflicting'=>'Skipped: multiple proposals for this question','not_approved'=>'Not approved',
];
$adminPageTitle = 'Apply approved Place answers';
$adminPageEyebrow = 'Research Scout';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Questionnaire application</p><h2><?= moderation_e((string)($place['name'] ?? 'Choose a Place')) ?></h2></div>
        <a class="admin-button is-muted" href="/research-review.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">Back to review</a>
    </header>
    <div class="admin-panel-body">
        <?php if ($error !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <?php if ($notice !== ''): ?><div class="admin-user-notice is-success" role="status"><?= moderation_e($notice) ?></div><?php endif; ?>
        <p>Apply approved Place facts to the existing questionnaire. Previously recorded answers, including Unknown, are protected. Inapplicable or invalid answers are skipped. All Sites proposals, Resources and pricing records are not applied here.</p>
        <?php if ($plan !== null): ?>
            <h3><?= count($plan['input']) ?> approved Place answers ready to apply</h3>
            <p>Application uses the same save path as a manual Admin questionnaire edit. Applied facts become current published Place answers. No AI call is made.</p>
            <p>Recheck the source evidence in your saved review before applying, especially if the campground or source information has changed.</p>
            <div class="admin-integration-table-wrap">
                <table class="admin-integration-table">
                    <thead><tr><th>Question</th><th>Proposed answer</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($plan['rows'] as $row): ?>
                        <tr><td data-label="Question"><?= moderation_e($row['label']) ?></td>
                            <td data-label="Proposed answer"><?= moderation_e($row['answer_label']) ?></td>
                            <td data-label="Status"><?= moderation_e($statusLabels[$row['status']] ?? 'Unavailable') ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($plan['input']): ?>
                <form method="post" action="/research-apply.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="version" value="<?= moderation_e($plan['version']) ?>">
                    <p><label><input type="checkbox" name="confirm_apply" value="1" required>
                        I verified the approved evidence and want to save these <?= count($plan['input']) ?> answers to the Place questionnaire.</label></p>
                    <button class="admin-button" type="submit">Apply <?= count($plan['input']) ?> Place answers</button>
                </form>
            <?php else: ?>
                <p>No approved unanswered Place fields are currently eligible.</p>
            <?php endif; ?>
            <p><a href="/place.php?id=<?= $placeId ?>">Open Place questionnaire</a></p>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
