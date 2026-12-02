<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-apply-sites.php';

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
            $result = llama_research_apply_sites($db,$placeId,$runId,(int)$adminUser['id'],
                $_POST['version'],($_POST['confirm_apply'] ?? '') === '1');
            header('Location: /research-apply-sites.php?id='.$placeId.'&run='.$runId
                .'&answers='.$result['answers'].'&sites='.$result['sites'],true,303);
            exit;
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = 'Site application could not complete. The batch was rolled back. Check current answers and the application migration.';
        }
    }
}
try {
    $place = admin_place_get($db,$placeId);
    if (!$place) throw new InvalidArgumentException('Place not found.');
    $plan = llama_research_apply_site_preview($db,$placeId,$runId);
    if (isset($_GET['answers'],$_GET['sites']) && filter_var($_GET['answers'],FILTER_VALIDATE_INT) !== false
        && filter_var($_GET['sites'],FILTER_VALIDATE_INT) !== false) {
        $notice = (int)$_GET['answers'].' answers applied across '.(int)$_GET['sites'].' Sites.';
    }
} catch (InvalidArgumentException $e) {
    if ($error === '') $error = $e->getMessage();
} catch (Throwable $e) {
    if ($error === '') $error = 'Site application preview unavailable. Check the Site inventory and canonical answer storage.';
}
$statusLabels = [
    'ready'=>'Ready to apply','applied'=>'Previously applied','not_approved'=>'Not approved',
    'invalid_value'=>'Skipped: no longer valid or editable','conflicting'=>'Skipped: multiple proposals',
    'no_targets'=>'No eligible unanswered Sites','target_changed'=>'Skipped: Site source identity changed',
];
$adminPageTitle = 'Apply approved Site answers';
$adminPageEyebrow = 'Research Scout';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Site questionnaire application</p><h2><?= moderation_e((string)($place['name'] ?? 'Choose a Place')) ?></h2></div>
        <a class="admin-button is-muted" href="/research-review.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">Back to review</a>
    </header>
    <div class="admin-panel-body">
        <?php if ($error !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <?php if ($notice !== ''): ?><div class="admin-user-notice is-success" role="status"><?= moderation_e($notice) ?></div><?php endif; ?>
        <p>Apply approved campground-wide or individual Site facts only to unanswered fields on active campsite records. Existing imported, inherited and individual answers, including Unknown and No, are protected. No map-only Sites, Place answers, Resources or pricing records are changed.</p>
        <?php if ($plan !== null): ?>
            <h3><?= (int)$plan['write_count'] ?> Site answers ready across <?= count($plan['writes']) ?> Sites</h3>
            <p><?= (int)$plan['site_count'] ?> active campsite records now; <?= (int)$plan['original_site_count'] ?> at research time.</p>
            <?php if ($plan['site_count'] !== $plan['original_site_count']): ?>
                <p><strong>The Site count has changed since research.</strong> Recheck the evidence against the current inventory before applying.</p>
            <?php endif; ?>
            <p>Only the current eligible Sites shown in this preview will receive answers. Verify the evidence applies to those Sites; a previously applied proposal will not automatically populate new Sites later.</p>
            <div class="admin-integration-table-wrap">
                <table class="admin-integration-table">
                    <thead><tr><th>Question</th><th>Answer</th><th>Ready</th><th>Recorded</th><th>Inapplicable</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($plan['rows'] as $row): ?>
                        <tr><td data-label="Question"><?= moderation_e($row['scope'] === 'site' ? $row['target_label'].': '.$row['label'] : $row['label']) ?></td>
                            <td data-label="Answer"><?= moderation_e($row['answer_label']) ?></td>
                            <td data-label="Ready"><?= (int)$row['ready'] ?>
                                <?php if ($row['sites']): ?><details><summary>Eligible Sites</summary><ul><?php foreach ($row['sites'] as $siteId): ?><li><?= moderation_e($plan['site_labels'][$siteId]) ?> (#<?= (int)$siteId ?>)</li><?php endforeach; ?></ul></details><?php endif; ?></td>
                            <td data-label="Recorded"><?= (int)$row['recorded'] ?></td>
                            <td data-label="Inapplicable"><?= (int)$row['inapplicable'] ?></td>
                            <td data-label="Status"><?= moderation_e($statusLabels[$row['status']] ?? 'Unavailable') ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($plan['write_count'] > 5000): ?>
                <p>Batch exceeds 5,000 answers. Return some approved proposals to pending and apply a smaller batch.</p>
            <?php elseif ($plan['write_count']): ?>
                <form method="post" action="/research-apply-sites.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="version" value="<?= moderation_e($plan['version']) ?>">
                    <p><label><input type="checkbox" name="confirm_apply" value="1" required>
                        I verified that the approved facts apply to the current eligible Sites and want to save these answers.</label></p>
                    <button class="admin-button" type="submit">Apply <?= (int)$plan['write_count'] ?> Site answers</button>
                </form>
            <?php else: ?><p>No approved unanswered Site fields are ready.</p><?php endif; ?>
            <p><a href="/place.php?id=<?= $placeId ?>">Open Place questionnaire</a></p>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
