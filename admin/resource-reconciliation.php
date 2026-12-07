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
$service=(string)($_GET['service']??'');
if (!isset(llama_resource_service_types()[$service])) $service='';
$after=max(0,(int)($_GET['after']??0));
$ready=llama_resource_reconcile_ready($db);
$error=''; $out=null; $notice='';
$apply=false; $automatic=false;
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    try {
        if (!$ready || !moderation_verify_csrf((string)($_POST['csrf_token']??''))) throw new InvalidArgumentException('Reload Admin and verify the request.');
        $archive=($_POST['mode']??'')==='archive';
        $apply=($_POST['mode']??'')==='apply';
        // Missing confirmation is ordinary form validation, not a system fault.
        if ($apply && ($_POST['confirm']??'')!=='1') {
            $error='Confirm automatic changes first.';
        } elseif ($archive && ($_POST['archive_confirm']??'')!=='1') {
            $error='Confirm the selected Resources.';
        } else {
            $automatic=$apply && ($_POST['continue']??'')==='1';
            if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
            $out=llama_resource_reconcile_batch($db,(int)$admin['id'],$region,$after,$apply,$service);
            if ($archive) {
                $count=llama_resource_cleanup_archive($db,(int)$admin['id'],(array)($_POST['selected']??[]),$out);
                $notice=$count.' Resources archived.';
                $out=llama_resource_reconcile_batch($db,(int)$admin['id'],$region,$after,false,$service);
            }
        }
    } catch (Throwable $e) {
        llama_log_caught_exception($e,'admin.resource_reconciliation');
        $error=$e instanceof InvalidArgumentException?$e->getMessage():'Reconciliation stopped. Previously saved changes are preserved. Review the same batch again.';
    }
}
$adminPageTitle='Resource Reconciliation';
$adminPageEyebrow='Research Scout';
$adminActiveNav='resource-map-data';
$e=static fn($v)=>moderation_e((string)$v);
$next=$out['after']??$after;
$url='/resource-reconciliation.php?region='.rawurlencode($region).'&service='.rawurlencode($service).'&after='.$next;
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
</select></label> <label>Service <select name="service"><option value="">All Services</option>
<?php foreach (llama_resource_service_types() as $key=>$label): ?><option value="<?= $e($key) ?>" <?= $service===$key?'selected':'' ?>><?= $e($label) ?></option><?php endforeach; ?>
</select></label><button class="admin-button is-muted">Select / start over</button></form>
<?php if ($error!==''): ?><p role="alert"><?= $e($error) ?></p><?php endif; ?>
<?php if ($out!==null): ?>
<h3><?= $apply?'Saved batch':'Preview batch' ?> · <?= count($out['results']) ?> Resources</h3>
<?php if ($notice!==''): ?><p role="status"><?= $e($notice) ?></p><?php endif; ?>
<?php
$groups=[];
foreach ($out['results'] as $row) $groups[$row['category']][]=$row;
?>
<div class="admin-user-form-actions">
<?php foreach ($groups as $category=>$items): ?><span><?= $e($category) ?>: <?= count($items) ?></span><?php endforeach; ?>
</div>
<?php if (!$apply): ?>
<form method="post" action="<?= $e('/resource-reconciliation.php?region='.rawurlencode($region).'&service='.rawurlencode($service).'&after='.$after) ?>" id="cleanup-archive-form">
<input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
<?php endif; ?>

<div class="admin-table-wrap"><table class="admin-table"><thead><tr><?php if (!$apply): ?><th>Archive</th><?php endif; ?><th>Resource</th><th><?= $apply?'Changes saved':'Supported changes' ?></th><th>Review / remaining work</th></tr></thead><tbody>
<?php foreach (['Archive review','Place match','Supported cleanup','Place review','Needs location research','Needs review'] as $category):
    foreach ($groups[$category]??[] as $row): ?>
<tr><?php if (!$apply): ?><td><?php if ($row['archive_token']): ?><input type="checkbox" name="selected[]" value="<?= $e($row['id'].':'.$row['archive_token']) ?>" data-archive-review="<?= $category==='Archive review'?'1':'0' ?>" aria-label="<?= $e('Archive '.$row['name']) ?>"><?php endif; ?></td><?php endif; ?>
<td><?= $e($row['name']) ?><?php if ($row['road']): ?><br><small>Road: <?= $e($row['road']) ?></small><?php endif; ?><br><a href="/resources.php?id=<?= (int)$row['id'] ?>" target="_blank" rel="noopener">Manage</a>
<?php if (preg_match('~^(node|way|relation)/[1-9][0-9]{0,19}$~D',(string)$row['source_external_id'])): ?>
 · <a href="https://www.openstreetmap.org/<?= $e($row['source_external_id']) ?>" target="_blank" rel="noopener">OSM</a><?php endif; ?>
<?php if (is_numeric($row['latitude']) && is_numeric($row['longitude'])): ?>
 · <a href="https://www.google.com/maps/search/?api=1&amp;query=<?= $e(rawurlencode($row['latitude'].','.$row['longitude'])) ?>" target="_blank" rel="noopener">Map</a><?php endif; ?>
</td><td><?= $e(implode('; ',$row['changes'])?:'None') ?></td><td><strong><?= $e($category) ?></strong><br><?= $e($row['reason']) ?></td></tr>
<?php endforeach; endforeach; ?>
</tbody></table></div>
<?php if (!$apply): ?>
<div class="admin-user-form-actions"><button class="admin-button is-muted" type="button" id="select-archive-review">Select flagged Resources</button>
<button class="admin-button is-muted" type="button" id="clear-archive-review">Clear selection</button></div>
<label><input type="checkbox" name="archive_confirm" value="1" required> Archive only the selected Resources</label>
<button class="admin-button" type="submit" name="mode" value="archive">Archive selected</button>
</form>
<script>
document.getElementById('select-archive-review')?.addEventListener('click',function(){document.querySelectorAll('#cleanup-archive-form input[name="selected[]"]').forEach(function(c){c.checked=c.dataset.archiveReview==='1';});});
document.getElementById('clear-archive-review')?.addEventListener('click',function(){document.querySelectorAll('#cleanup-archive-form input[name="selected[]"]').forEach(function(c){c.checked=false;});});
</script>
<?php endif; ?>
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
<script>
document.getElementById('reconciliation-next')?.addEventListener('submit',function(event){
    var confirm=this.elements.confirm;
    if(event.submitter?.value==='apply'&&!confirm.checked){
        event.preventDefault();
        confirm.setCustomValidity('Confirm automatic changes first.');
        confirm.reportValidity();
        confirm.setCustomValidity('');
        confirm.focus();
    }
});
</script>
<?php if ($automatic && $error===''): ?>
<script>window.setTimeout(function(){var f=document.getElementById('reconciliation-next');if(f&&f.elements.continue.checked&&f.elements.confirm.checked)f.requestSubmit(f.querySelector('[value="apply"]'));},1200);</script>
<?php endif; ?>
<?php endif; ?>
<?php if ($out!==null && !$apply): ?><p><a href="<?= $e('/resource-reconciliation.php?region='.rawurlencode($region).'&service='.rawurlencode($service).'&after='.$after) ?>">Return to the beginning of this preview batch to apply it.</a></p><?php endif; ?>
<p>Keep this tab open for continuous processing. The pause/resume link includes the current record cursor; bookmark it if needed. To revisit unresolved records, start over or use the existing Resource editor. A missing exact source name is not guessed from a nearby business.</p>
<?php endif; ?>
</div></section>
<?php require __DIR__.'/_footer.php'; ?>
