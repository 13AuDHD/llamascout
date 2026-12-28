<?php
if (!isset($adminUser,$db,$region)) { http_response_code(404); exit; }
require_once dirname(__DIR__).'/app/resource-reconcile-jobs.php';
$reconcileInstalled=llama_reconcile_jobs_ready($db);
$reconcileJob=$reconcileInstalled?llama_reconcile_job_status($db,$region):null;
?>
<section class="admin-panel" id="state-reconciliation">
    <header class="admin-panel-header"><h2>Reconcile <?= $e($states[$region]) ?></h2></header>
    <p>Repair imported names, add supported Services, link confirmed campground facilities and remove explicitly restricted standalone fixtures using saved data. Uses saved data and attempts property identification. If the property provider is unavailable, reconciliation continues; unchecked properties remain pending. No state redownload or paid lookup. Clearly restricted, unverified imported fixtures may be archived; manually verified, Place-linked or contributed Resources are protected.</p>
    <?php if (!$reconcileInstalled): ?>
        <p role="alert">Install <code>20261215_resource_reconcile_jobs.sql</code> to enable resumable reconciliation.</p>
    <?php else: ?>
        <div data-state-reconcile data-region="<?= $e($region) ?>" data-csrf="<?= $e(moderation_csrf_token()) ?>"
            data-run="<?= $e($reconcileJob['run_id']??'') ?>" data-running-job="<?= ($reconcileJob['status']??'')==='running'?'1':'0' ?>">
            <button type="button" class="admin-button is-primary" data-reconcile-start><?= ($reconcileJob['status']??'')==='running'?'Resume reconciliation':'Reconcile state' ?></button>
            <button type="button" class="admin-button" data-reconcile-pause hidden disabled>Pause</button>
            <p role="status" aria-live="polite" data-reconcile-status><?= $reconcileJob?number_format((int)$reconcileJob['checked']).' checked · '.number_format((int)$reconcileJob['updated']).' updated · '.number_format((int)$reconcileJob['review_count']).' unchanged'.($reconcileJob['status']==='complete'?' · Complete':' · Resume available'):'Ready.' ?></p>
            <progress data-reconcile-progress style="width:100%" max="<?= max(1,(int)($reconcileJob['total']??0)) ?>" value="<?= ($reconcileJob['status']??'')==='complete'?max(1,(int)$reconcileJob['total']):(int)($reconcileJob['checked']??0) ?>"></progress>
        </div>
        <script src="/js/admin-resource-reconcile.js?v=20261228-state-markers" defer></script>
    <?php endif; ?>
    <p><a href="<?= $e($stateUrl.'&view=reconcile-review#state-reconciliation') ?>">Inspect or manually review individual changes</a></p>
</section>
