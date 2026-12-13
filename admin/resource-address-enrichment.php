<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/resource-address-batch.php';
moderation_require_admin();
$db=db();
$ready=llama_address_batch_ready($db);
$state=mb_substr(trim((string)($_POST['state'] ?? $_GET['state'] ?? '')),0,120);
if (($_SERVER['REQUEST_METHOD'] ?? '')==='POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    try {
        $action=(string)($_POST['action'] ?? '');
        if (!in_array($action,['start','poll','status'],true)) throw new RuntimeException('Invalid address repair action.');
        if (!moderation_verify_csrf((string)($_POST['csrf_token'] ?? ''))) throw new RuntimeException('Session expired. Reload Admin.');
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        $result=llama_address_batch_run($db,$action,null,null,$state);
        echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['ok'=>false,'error'=>$e instanceof PDOException?'Database operation failed. The saved job has not been resubmitted.':$e->getMessage()],JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}
$adminPageTitle='Resource Addresses';$adminPageEyebrow='Map Data';$adminActiveNav='resource-map-data';
$e=static fn($v)=>moderation_e((string)$v);
$job=$ready?llama_address_batch_current($db):null;
$view=$ready?llama_address_batch_public($db,$job,llama_address_batch_limit(),$state):[];
$states=$ready?$db->query("SELECT DISTINCT state_region FROM resources WHERE is_active=1 AND parent_place_id IS NULL AND TRIM(COALESCE(state_region,''))<>'' ORDER BY state_region")->fetchAll(PDO::FETCH_COLUMN):[];
require __DIR__.'/_header.php';
?>
<section class="admin-panel">
<header class="admin-panel-header"><div><p>Map Data</p><h2>Repair Resource Addresses</h2></div><a class="admin-button is-muted" href="/resources.php">Back to Resources</a></header>
<?php if (!$ready): ?>
<p>Run the database migration <code>20261213_resource_address_batch.sql</code> to enable address repair.</p>
<?php else: ?>
<p>Repair existing Resource addresses using discounted Geoapify coordinate searches. Previously searched coordinates are skipped; protected manual edits and coordinates are preserved.</p>
<form method="get"><label>State <select name="state"><option value="">All states</option><?php foreach ($states as $name): ?><option value="<?= $e($name) ?>" <?= $state===$name?'selected':'' ?>><?= $e($name) ?></option><?php endforeach; ?></select></label> <button class="admin-button">Filter</button></form>
<p><strong>Daily bulk allowance:</strong> <span data-batch-limit><?= $e($view['limit']) ?></span> credits. <strong>Bulk credits used today (UTC):</strong> <span data-batch-spent><?= $e($view['spent']) ?></span>. <strong>Remaining Resources:</strong> <span data-batch-remaining><?= $e($view['remaining']) ?></span>.</p>
<p>Up to 1,000 coordinates per provider batch. The repair stops at the bulk credit limit or when all selected records have been searched. An existing saved job is finished before a new one begins. Keep this page open to continue automatically; pause or close it to stop starting new work.</p>
<div data-address-enrichment data-csrf="<?= $e(moderation_csrf_token()) ?>" data-state="<?= $e($state) ?>">
<button type="button" class="admin-button" data-address-start>Repair addresses</button>
<p data-address-status role="status" aria-live="polite"><?= $e($view['message'] ?: 'Ready to repair addresses.') ?></p>
<div data-batch-progress aria-label="Address repair progress">
    <p><strong data-batch-phase>Ready</strong> <span data-batch-timing></span></p>
    <p data-batch-counts></p>
    <progress hidden data-batch-bar aria-label="Current batch application progress" max="100" value="0" style="width:100%"></progress>
    <p data-batch-detail></p>
</div>
<div data-address-results></div>
<script type="application/json" data-address-initial><?= json_encode($view,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
</div>
<p>Address data: <a href="https://www.geoapify.com/">Geoapify</a> and <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>. Results are coordinate-derived and may be approximate.</p>
<script src="/js/admin-resource-address-enrichment.js?v=10" defer></script>
<?php endif; ?>
</section>
<?php require __DIR__.'/_footer.php'; ?>
