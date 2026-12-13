<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/resource-address-batch.php';
moderation_require_admin();
$db=db();
$ready=llama_address_batch_ready($db);
if (($_SERVER['REQUEST_METHOD'] ?? '')==='POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    try {
        $action=(string)($_POST['action'] ?? '');
        if (!in_array($action,['start','poll','status'],true)) throw new RuntimeException('Invalid address repair action.');
        if (!moderation_verify_csrf((string)($_POST['csrf_token'] ?? ''))) throw new RuntimeException('Session expired. Reload Admin.');
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        $result=llama_address_batch_pilot($db,$action);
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
$view=$ready?llama_address_batch_public($db,$job,llama_address_batch_limit()):[];
require __DIR__.'/_header.php';
?>
<section class="admin-panel">
<header class="admin-panel-header"><div><p>Map Data</p><h2>Repair Resource Addresses</h2></div><a class="admin-button is-muted" href="/resources.php">Back to Resources</a></header>
<?php if (!$ready): ?>
<p>Run the database migration <code>20261213_resource_address_batch.sql</code> to enable address repair.</p>
<?php else: ?>
<p>Hawaii pilot: search up to five existing Resources, including the reported Paia restroom, through Geoapify's discounted batch reverse geocoding. Reliable address values are saved directly. Coordinates and protected manual edits are preserved.</p>
<p><strong>Daily bulk allowance:</strong> <span data-batch-limit><?= $e($view['limit']) ?></span> credits. <strong>Bulk credits used today (UTC):</strong> <span data-batch-spent><?= $e($view['spent']) ?></span>.</p>
<p>The five-record submission costs 3.5 credits; each result check costs one credit. Only one pilot submission is allowed. You can leave the page and return to retrieve the saved job.</p>
<div data-address-enrichment data-csrf="<?= $e(moderation_csrf_token()) ?>" data-status="<?= $e($view['status']) ?>">
<button type="button" class="admin-button" data-address-start <?= in_array($view['status'],['complete','blocked','submitting'],true)?'disabled':'' ?>><?= $view['status']==='idle'?'Repair 5 Hawaii addresses':($view['status']==='pending'?'Check saved batch':'View saved results') ?></button>
<p data-address-status role="status" aria-live="polite"><?= $e($view['message'] ?: 'Ready for the Hawaii pilot. No credits used until you start.') ?></p>
<div data-address-results></div>
<script type="application/json" data-address-initial><?= json_encode($view,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
</div>
<p>Address data: <a href="https://www.geoapify.com/">Geoapify</a> and <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>. Results are coordinate-derived and may be approximate.</p>
<script src="/js/admin-resource-address-enrichment.js?v=7" defer></script>
<?php endif; ?>
</section>
<?php require __DIR__.'/_footer.php'; ?>
