<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-apply-rates.php';
$adminUser=moderation_require_admin();
header('Cache-Control: private, no-store');
$db=db();
$placeId=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$runId=is_string($_GET['run']??null)?$_GET['run']:'';
$error=''; $plan=null;
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    if (!is_string($_POST['csrf_token']??null) || !moderation_verify_csrf($_POST['csrf_token'])
        || !is_string($_POST['version']??null) || !is_string($_POST['decision']??null)) {
        $error='Reload the review and try again.';
    } else {
        try {
            $decision=$_POST['decision'];
            if ($decision==='apply') {
                $hash=is_string($_POST['proposal']??null)?$_POST['proposal']:'';
                llama_research_rates_apply($db,$placeId,$runId,(int)$adminUser['id'],$hash,$_POST['version'],
                    ($_POST['confirm_apply']??'')==='1');
            } else {
                $selected=$_POST['selected']??[];
                if (!is_array($selected) || !in_array($decision,['approved','rejected','pending','approve_pending'],true))
                    throw new InvalidArgumentException('Choose a valid review decision.');
                $run=llama_research_run_get($db,$placeId,$runId);
                if (!$run || $run['model_id']!=='gpt-6-luna-rates' || $run['status']!=='completed')
                    throw new InvalidArgumentException('No saved structured rates research for this Place.');
                llama_research_review_save($db,$placeId,$runId,(int)$adminUser['id'],$selected,$decision,
                    ($_POST['confirm_review']??'')==='1',$_POST['version']);
            }
            header('Location: /research-rates-review.php?id='.$placeId.'&run='.$runId,true,303);
            exit;
        } catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
        catch (Throwable $e) { $error='Could not save the decision or application. Check storage and reload the preview.'; }
    }
}
try { $plan=llama_research_rates_apply_preview($db,$placeId,$runId); }
catch (InvalidArgumentException $e) { if ($error==='') $error=$e->getMessage(); }
catch (Throwable $e) { if ($error==='') $error='Rates review unavailable. Check pricing, season and review storage.'; }
$adminPageTitle='Review and apply Rates & Closures';
$adminPageEyebrow='Research Scout';
$adminActiveNav='research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Research Scout</p><h2>Review and apply Rates &amp; Closures</h2></div>
        <a class="admin-button is-muted" href="/research-rates-ai.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">Back to evidence</a>
    </header>
    <div class="admin-panel-body">
        <?php if ($error!==''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <p>Approve the evidence first. Approval does not publish anything. Apply eligible proposals individually after verifying the exact rate, Site coverage and dates. Existing rates, recorded answers and overlapping season definitions are protected.</p>
        <p>Creating an operating season changes the seasonal calendar; dates outside defined seasons can be treated as seasonally unavailable. Confirm that the proposed schedule is complete and accurate. For explicitly supported Site groups, use Apply to selected Sites to choose the exact Site records and an existing operating season. Mixed statements without a specific method, uncertain dates and complex fee conditions still require manual editing.</p>
        <p><a href="/campsite-pricing.php" target="_blank" rel="noopener noreferrer">Open Rates &amp; Closures editor</a></p>
        <?php if ($plan!==null): ?>
            <form method="post" action="/research-rates-review.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="version" value="<?= moderation_e(llama_research_review_version($plan['proposals'],$plan['states'])) ?>">
                <?php foreach ($plan['proposals'] as $hash=>$item): ?>
                    <?php $state=$plan['states'][$hash]??[]; ?>
                    <article class="admin-panel">
                        <h3><label><input type="checkbox" name="selected[]" value="<?= moderation_e($hash) ?>" <?= !empty($state['applied_at'])?'disabled':'' ?>>
                            <?= moderation_e(ucfirst(str_replace('_',' ',$item['kind']))) ?> · <?= moderation_e($item['target']?:$item['scope']) ?></label></h3>
                        <p>Decision: <?= moderation_e(!empty($state['applied_at'])?'Applied':ucfirst($state['decision']??'pending')) ?></p>
                        <?php if ($item['kind']==='rate'): ?>
                            <p><?= moderation_e($item['fee_kind']) ?> · <?= moderation_e($item['amount_min']===''?'Amount not stated':('$'.$item['amount_min'].($item['amount_min']!==$item['amount_max']?' to $'.$item['amount_max']:''))) ?> / <?= moderation_e($item['unit']) ?></p>
                        <?php elseif ($item['kind']==='reservation'): ?><p><?= moderation_e($item['reservation_method']) ?></p><?php endif; ?>
                        <?php if ($item['date_kind']!=='none'): ?><p><?= moderation_e($item['date_kind']) ?>: <?= moderation_e($item['start']) ?> to <?= moderation_e($item['end']) ?></p><?php endif; ?>
                        <?php if ($item['qualifiers']!==''): ?><p>Qualifiers: <?= moderation_e($item['qualifiers']) ?></p><?php endif; ?>
                        <p><?= moderation_e($item['source_label']) ?><?php if (!empty($item['source_url']) && llama_research_pilot_web_url($item['source_url'])): ?>
                            <a href="<?= moderation_e($item['source_url']) ?>" target="_blank" rel="noopener noreferrer">Open official source</a><?php endif; ?></p>
                        <p><?= nl2br(moderation_e($item['evidence'])) ?></p>
                        <p><strong><?= moderation_e($plan['rows'][$hash]['status']) ?></strong></p>
                        <?php if (($state['decision']??'')==='approved' && empty($state['applied_at'])
                            && in_array($item['kind'],['rate','reservation','closure'],true)): ?>
                            <p><a class="admin-button is-muted" href="/research-selected-rates.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>&amp;proposal=<?= rawurlencode($hash) ?>">Apply to selected Sites</a></p>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
                <?php if ($plan['proposals']): ?>
                    <p><label><input type="checkbox" name="confirm_review" value="1"> I verified the source wording, dates and scope for every proposal I am approving.</label></p>
                    <button class="admin-button" name="decision" value="approved">Approve selected</button>
                    <button class="admin-button is-muted" name="decision" value="rejected">Reject selected</button>
                    <button class="admin-button is-muted" name="decision" value="pending">Return selected to pending</button>
                    <button class="admin-button" name="decision" value="approve_pending">Approve all pending</button>
                <?php endif; ?>
            </form>
            <h3>Ready to apply</h3>
            <?php $ready=0; foreach ($plan['rows'] as $hash=>$row): if (!$row['action']) continue; $ready++; $action=$row['action']; $item=$plan['proposals'][$hash]; ?>
                <form method="post" action="/research-rates-review.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="version" value="<?= moderation_e($plan['version']) ?>">
                    <input type="hidden" name="proposal" value="<?= moderation_e($hash) ?>">
                    <p><strong><?= moderation_e($row['status']) ?></strong> · <?= moderation_e($item['target']?:$item['scope']) ?></p>
                    <?php if ($action['type']==='rate'): ?>
                        <p>$<?= moderation_e($item['amount_min']) ?> / night · <?= count($action['site_ids']) ?> currently matching Sites.</p>
                        <details><summary>Matching Site IDs</summary><?= moderation_e(implode(', ',$action['site_ids'])) ?></details>
                    <?php elseif ($action['type']==='season'): ?><p><?= moderation_e($item['start']) ?> to <?= moderation_e($item['end']) ?> (<?= moderation_e($item['date_kind']) ?>)</p><?php endif; ?>
                    <p><label><input type="checkbox" name="confirm_apply" value="1" required> I verified this proposal and confirm saving it to the current published records.</label></p>
                    <button class="admin-button" name="decision" value="apply">Apply this proposal</button>
                </form>
            <?php endforeach; if (!$ready): ?><p>No eligible approved proposals are ready. Review the status of each proposal above.</p><?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
