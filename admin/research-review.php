<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-reviews.php';

$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');
$db = db();
$placeId = filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$runId = is_string($_GET['run'] ?? null) ? $_GET['run'] : '';
$error = '';
$notice = '';
$run = null;
$place = null;
$proposals = [];
$states = [];
$ready = false;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])) {
        $error = 'Your session expired. Reload the review before submitting.';
    } elseif (!is_array($_POST['selected'] ?? []) || !is_string($_POST['decision'] ?? null)
        || !is_string($_POST['version'] ?? null)) {
        $error = 'Invalid review submission.';
    } else {
        try {
            if (!admin_place_get($db,$placeId)) throw new InvalidArgumentException('Place not found.');
            $count = llama_research_review_save($db,$placeId,$runId,(int)$adminUser['id'],$_POST['selected'] ?? [],
                $_POST['decision'],($_POST['confirm_review'] ?? '') === '1',$_POST['version']);
            header('Location: /research-review.php?id='.$placeId.'&run='.$runId.'&saved='.$count,true,303);
            exit;
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = 'Review decisions could not be saved. No partial batch was committed. Verify the reviews migration.';
        }
    }
}
try {
    $place = admin_place_get($db,$placeId);
    if (!$place) throw new InvalidArgumentException('Place not found.');
    $run = llama_research_run_get($db,$placeId,$runId);
    if (!$run || !is_array($run['result']) || !in_array($run['status'],['completed','partial'],true)) {
        throw new InvalidArgumentException('No reviewable saved research for this Place.');
    }
    $proposals = llama_research_review_proposals($run['result']);
    $states = llama_research_review_states($db,$runId,$proposals);
    $ready = true;
    if (isset($_GET['saved']) && filter_var($_GET['saved'],FILTER_VALIDATE_INT) !== false) {
        $notice = (int)$_GET['saved'].' review decisions saved. No questionnaire answers were changed.';
    }
} catch (InvalidArgumentException $e) {
    if ($error === '') $error = $e->getMessage();
} catch (Throwable $e) {
    if ($error === '') $error = 'Research review unavailable. Verify the Research Scout reviews migration.';
}
$counts = ['pending'=>0,'approved'=>0,'rejected'=>0,'applied'=>0];
$placeApproved = 0;
$siteApproved = 0;
$placeApplied = 0;
$siteApplied = 0;
foreach ($proposals as $hash=>$item) {
    $decision = !empty($states[$hash]['applied_at']) ? 'applied' : ($states[$hash]['decision'] ?? 'pending');
    if ($item['scope'] === 'place' && $decision === 'approved') $placeApproved++;
    if (in_array($item['scope'],['all_sites','site'],true) && $decision === 'approved') $siteApproved++;
    if ($item['scope'] === 'place' && $decision === 'applied') $placeApplied++;
    if (in_array($item['scope'],['all_sites','site'],true) && $decision === 'applied') $siteApplied++;
    if (isset($counts[$decision])) $counts[$decision]++;
}
$adminPageTitle = 'Review research proposals';
$adminPageEyebrow = 'Research Scout';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Research review</p><h2><?= moderation_e((string)($place['name'] ?? 'Choose a Place')) ?></h2></div>
        <a class="admin-button is-muted" href="/research-place.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">Back to saved research</a>
    </header>
    <div class="admin-panel-body">
        <?php if ($error !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <?php if ($notice !== ''): ?><div class="admin-user-notice is-success" role="status"><?= moderation_e($notice) ?></div><?php endif; ?>
        <p>Review the exact saved answer and evidence. Approval records your decision only. Use the separate Place and Site application previews to save approved, still-unanswered facts. Neither action makes an AI request.</p>
        <?php if ($ready): ?>
            <p><?= (int)$counts['pending'] ?> pending · <?= (int)$counts['approved'] ?> approved · <?= (int)$counts['rejected'] ?> rejected · <?= (int)$counts['applied'] ?> applied</p>
            <?php if ($placeApproved || $placeApplied): ?>
                <p><a class="admin-button" href="/research-apply.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">Apply approved Place answers</a></p>
            <?php endif; ?>
            <?php if ($siteApproved || $siteApplied): ?>
                <p><a class="admin-button" href="/research-apply-sites.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">Apply approved Site answers</a></p>
            <?php endif; ?>
            <p>Research saved <?= moderation_e($run['created_at']) ?>; <?= (int)$run['site_count'] ?> Sites at research time.
                <?php if ($run['status'] === 'partial'): ?>Partial snapshot: a later research pass may add proposals.<?php endif; ?></p>
            <p>Check official web sources directly. All Sites proposals must apply to every eligible Site, not merely a subset. The Site application preview checks current individual, imported and inherited answers and applicability before any writes.</p>
            <?php if (!$proposals): ?><p>No proposals to review.</p><?php else: ?>
                <form method="post" action="/research-review.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="version" value="<?= moderation_e(llama_research_review_version($proposals,$states)) ?>">
                    <?php foreach (['place'=>'Place proposals','all_sites'=>'All Sites proposals','site'=>'Individual Site proposals'] as $scope=>$heading): ?>
                        <h3><?= moderation_e($heading) ?></h3>
                        <?php foreach ($proposals as $hash=>$item): ?>
                            <?php if ($item['scope'] !== $scope) continue; $state = $states[$hash] ?? []; ?>
                            <article class="admin-panel">
                                <p><label><input type="checkbox" name="selected[]" value="<?= moderation_e($hash) ?>" <?= !empty($state['applied_at']) ? 'disabled' : '' ?>>
                                    <?php if ($scope === 'site'): ?><strong><?= moderation_e($item['site_label']) ?> (#<?= (int)$item['site_id'] ?>):</strong> <?php endif; ?>
                                    <strong><?= moderation_e($item['label']) ?>:</strong> <?= moderation_e($item['answer_label']) ?></label></p>
                                <p>Status: <?= moderation_e(!empty($state['applied_at']) ? 'Applied' : ucfirst($state['decision'] ?? 'pending')) ?>
                                    <?php if ($state): ?> · Admin #<?= (int)$state['reviewer_user_id'] ?> · <?= moderation_e($state['reviewed_at']) ?><?php endif; ?>
                                    <?php if (!empty($state['applied_at'])): ?> · Applied by Admin #<?= (int)$state['applied_by_user_id'] ?> on <?= moderation_e($state['applied_at']) ?><?php endif; ?></p>
                                <p><?= nl2br(moderation_e($item['evidence'])) ?></p>
                                <p>Source: <?= moderation_e($item['source_label']) ?>
                                    <?php if ($item['external']): ?>
                                        <a href="<?= moderation_e($item['source_url']) ?>" target="_blank" rel="noopener noreferrer">Open official source</a>
                                    <?php endif; ?></p>
                            </article>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    <p><label><input type="checkbox" name="confirm_review" value="1">
                        I reviewed the evidence and scope of every proposal I am approving, including any web sources.</label></p>
                    <div class="admin-user-form-actions">
                        <button class="admin-button" type="submit" name="decision" value="approved">Approve selected</button>
                        <button class="admin-button is-secondary" type="submit" name="decision" value="rejected">Reject selected</button>
                        <button class="admin-button is-secondary" type="submit" name="decision" value="pending">Return selected to pending</button>
                        <?php if ($counts['pending'] > 0): ?>
                            <button class="admin-button" type="submit" name="decision" value="approve_pending">Approve all <?= (int)$counts['pending'] ?> pending</button>
                        <?php endif; ?>
                    </div>
                    <p>Approve all pending ignores the individual checkboxes and approves every pending proposal shown above. Previously rejected proposals are not included.</p>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
