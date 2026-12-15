<?php
require_once dirname(__DIR__).'/app/resource-address-batch.php';
$addressReady=llama_address_batch_ready($db);
$addressState=$states[$region];
$addressJob=$addressReady?llama_address_batch_current($db):null;
$addressView=$addressReady?llama_address_batch_public($db,$addressJob,llama_address_batch_limit(),$addressState):[];
?>
<details class="admin-panel" id="state-address-repair"><summary>Repair addresses (Geoapify)</summary>
<?php if (!$addressReady): ?>
<p>Run the database migration <code>20261213_resource_address_batch.sql</code> to enable address repair.</p>
<?php else: ?>
<p>Optional paid-provider repair for the selected state. Try local source processing first. Repair existing Resource addresses using discounted Geoapify coordinate searches. Previously searched coordinates are skipped; protected manual edits and coordinates are preserved.</p>

<p><strong>Daily bulk allowance:</strong> <span data-batch-limit><?= $e($addressView['limit']) ?></span> credits. <strong>Bulk credits used today (UTC):</strong> <span data-batch-spent><?= $e($addressView['spent']) ?></span>. <strong>Remaining Resources:</strong> <span data-batch-remaining><?= $e($addressView['remaining']) ?></span>.</p>
<p>Up to 1,000 coordinates per provider batch. The repair stops at the bulk credit limit or when all selected records have been searched. An existing saved job is finished before a new one begins. Keep this page open to continue automatically; pause or close it to stop starting new work.</p>
<div data-address-enrichment data-csrf="<?= $e(moderation_csrf_token()) ?>" data-state="<?= $e($addressState) ?>">
<button type="button" class="admin-button" data-address-start>Repair addresses</button>
<p data-address-status role="status" aria-live="polite"><?= $e($addressView['message'] ?: 'Ready to repair addresses.') ?></p>
<div data-batch-progress aria-label="Address repair progress">
    <p><strong data-batch-phase>Ready</strong> <span data-batch-timing></span></p>
    <p data-batch-counts></p>
    <progress hidden data-batch-bar aria-label="Current batch application progress" max="100" value="0" style="width:100%"></progress>
    <p data-batch-detail></p>
</div>
<div data-address-results></div>
<script type="application/json" data-address-initial><?= json_encode($addressView,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
</div>
<p>Address data: <a href="https://www.geoapify.com/">Geoapify</a> and <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>. Results are coordinate-derived and may be approximate.</p>
<script src="/js/admin-resource-address-enrichment.js?v=10" defer></script>
<?php endif; ?>
</details>
