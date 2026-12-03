<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/resource-reconciliation.php';
require_once dirname(__DIR__).'/app/osm-resource-import.php';
$admin=moderation_require_admin();
$db=db();
header('Cache-Control: private, no-store');
$region=(string)($_GET['region']??'');
if ($region!=='' && !isset(llama_osm_resource_states()[$region])) $region='';
$after=max(0,(int)($_GET['after']??0));
$ready=llama_resource_reconcile_ready($db);
$error=''; $out=null;
$apply=false; $automatic=false;
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    try {
        if (!$ready || !moderation_verify_csrf((string)($_POST['csrf_token']??''))) throw new InvalidArgumentException('Reload Admin and verify the request.');
        $apply=($_POST['mode']??'')==='apply';
        $automatic=$apply && ($_POST['continue']??'')==='1';
        if ($apply && ($_POST['confirm']??'')!=='1') throw new InvalidArgumentException('Confirm automatic changes first.');
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        $out=llama_resource_reconcile_batch($db,(int)$admin['id'],$region,$after,$apply);
    } catch (Throwable $e) {
        llama_log_caught_exception($e,'admin.resource_reconciliation');
        $error='Reconciliation stopped. Previously saved changes are preserved. Retry the same batch.';
    }
}
$adminPageTitle='Resource Reconciliation';
$adminPageEyebrow='Research Scout';
$adminActiveNav='resource-map-data';
$e=static fn($v)=>moderation_e((string)$v);
$next=$out['after']??$after;
$url='/resource-reconciliation.php?region='.rawurlencode($region).'&after='.$next;
require __DIR__.'/_header.php';
?>
<section class="admin-panel">
<header class="admin-panel-header"><div><p>Research Scout</p><h2>Reconcile existing Resources</h2></div>
<a class="admin-button is-muted" href="/resource-enrichment.php">Back to Resource Enrichment</a></header>
<div class="admin-panel-body">
<p>Use the imported OSM record and saved source tags to improve generic names, add explicitly recorded Services, and link confirmed campground facilities. No paid API requests. Existing coordinates, service answers, photos and Scout Reports stay intact. Ambiguous records are left unchanged for review.</p>
<?php if (!$ready): ?><p>The existing OSM publication and enrichment tables must be installed.</p>
<?php else: ?>
<form method="get"><label>State <select name="region"><option value="">All imported states</option>
<?php foreach (llama_osm_resource_states() as $code=>$name): ?><option value="<?= $e($code) ?>" <?= $code===$region?'selected':'' ?>><?= $e($name) ?></option><?php endforeach; ?>
</select></label><button class="admin-button is-muted">Select / start over</button></form>
<?php if ($error!==''): ?><p role="alert"><?= $e($error) ?></p><?php endif; ?>
<?php if ($out!==null): ?>
<h3><?= $apply?'Saved batch':'Preview batch' ?> · <?= count($out['results']) ?> Resources</h3>
<div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Resource</th><th><?= $apply?'Changes saved':'Supported changes' ?></th><th>Review / remaining work</th></tr></thead><tbody>
<?php foreach ($out['results'] as $row): ?><tr><td><?= $e($row['name']) ?> (#<?= (int)$row['id'] ?>)</td>
<td><?= $e(implode('; ',$row['changes'])?:'None') ?></td><td><?= $e($row['reason']) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php if ($out['done']): ?><p>Reached the end of the selected inventory.</p><?php endif; ?>
<?php endif; ?>
<?php if (!$out || !$out['done']): ?>
<form id="reconciliation-next" method="post" action="<?= $e($url) ?>">
<input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
<label><input type="checkbox" name="confirm" value="1" <?= $automatic?'checked':'' ?>> Apply supported changes automatically</label>
<label><input type="checkbox" name="continue" value="1" <?= $automatic?'checked':'' ?>> Continue across selected state inventory</label>
<button class="admin-button" name="mode" value="apply" type="submit">Apply next batch</button>
<button class="admin-button is-muted" name="mode" value="preview" type="submit">Preview next batch</button>
<a class="admin-button is-muted" href="<?= $e($url) ?>">Pause / resume here</a>
</form>
<?php if ($automatic && $error===''): ?>
<script>window.setTimeout(function(){var f=document.getElementById('reconciliation-next');if(f&&f.elements.continue.checked&&f.elements.confirm.checked)f.requestSubmit(f.querySelector('[value="apply"]'));},1200);</script>
<?php endif; ?>
<?php endif; ?>
<?php if ($out!==null && !$apply): ?><p><a href="<?= $e('/resource-reconciliation.php?region='.rawurlencode($region).'&after='.$after) ?>">Return to the beginning of this preview batch to apply it.</a></p><?php endif; ?>
<p>Keep this tab open for continuous processing. The pause/resume link includes the current record cursor; bookmark it if needed. To revisit unresolved records, start over or use the existing Resource editor. A missing exact source name is not guessed from a nearby business.</p>
<?php endif; ?>
</div></section>
<?php require __DIR__.'/_footer.php'; ?>
