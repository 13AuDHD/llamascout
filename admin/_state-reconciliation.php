<?php
if (!isset($adminUser,$db,$region)) { http_response_code(404); exit; }
$next=$out['after']??$after;
$url='/resource-map-data.php?region='.rawurlencode($region).'&service='.rawurlencode($service).'&after='.$next.'#state-reconciliation';

?>
<details class="admin-panel" id="state-reconciliation" <?= ($_POST['action']??'')==='reconcile'?'open':'' ?>><summary>Reconcile existing Resources</summary><div class="admin-panel-body">
<p>Use the imported OSM record and saved source tags to improve generic names, add explicitly recorded Services, and link confirmed campground facilities. No paid API requests. Existing coordinates, service answers, photos and Scout Reports stay intact. Ambiguous records are left unchanged for review.</p>
<?php if (!$reconcileReady): ?><p>The existing OSM publication and enrichment tables must be installed.</p>
<?php else: ?>
<form method="get" action="/resource-map-data.php#state-reconciliation"><input type="hidden" name="region" value="<?= $e($region) ?>"><label>Service <select name="service"><option value="">All Services</option>
<?php foreach (llama_resource_service_types() as $key=>$label): ?><option value="<?= $e($key) ?>" <?= $service===$key?'selected':'' ?>><?= $e($label) ?></option><?php endforeach; ?>
</select></label><button class="admin-button is-muted">Select / start over</button></form>
<?php if ($reconcileError!==''): ?><p role="alert"><?= $e($reconcileError) ?></p><?php endif; ?>
<?php if ($out!==null): ?>
<h3><?= $apply?'Saved batch':'Preview batch' ?> · <?= count($out['results']) ?> Resources</h3>
<?php if ($reconcileNotice!==''): ?><p role="status"><?= $e($reconcileNotice) ?></p><?php endif; ?>
<?php
$groups=[];
foreach ($out['results'] as $row) $groups[$row['category']][]=$row;
?>
<div class="admin-user-form-actions">
<?php foreach ($groups as $category=>$items): ?><span><?= $e($category) ?>: <?= count($items) ?></span><?php endforeach; ?>
</div>
<?php if (!$apply): ?>
<form method="post" action="<?= $e('/resource-map-data.php?region='.rawurlencode($region).'&service='.rawurlencode($service).'&after='.$after.'#state-reconciliation') ?>" id="cleanup-archive-form">
<input type="hidden" name="action" value="reconcile">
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
<input type="hidden" name="action" value="reconcile">
<input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
<label><input type="checkbox" name="confirm" value="1" <?= $automatic?'checked':'' ?>> Apply supported changes automatically</label>
<label><input type="checkbox" name="continue" value="1" <?= $automatic?'checked':'' ?>> Continue across selected state inventory</label>
<button class="admin-button" name="mode" value="apply" type="submit">Apply next batch</button>
<button class="admin-button is-muted" name="mode" value="preview" type="submit">Preview next batch</button>
<a class="admin-button is-muted" href="<?= $e($url) ?>">Pause / resume here</a>
</form>
<script>
document.getElementById('reconciliation-next')?.addEventListener('submit',function(event){
    var confirm=this.elements.namedItem('confirm');
    if(event.submitter?.value==='apply'&&!confirm.checked){
        event.preventDefault();
        confirm.setCustomValidity('Confirm automatic changes first.');
        confirm.reportValidity();
        confirm.setCustomValidity('');
        confirm.focus();
    }
});
</script>
<?php if ($automatic && $reconcileError===''): ?>
<script>window.setTimeout(function(){var f=document.getElementById('reconciliation-next');if(f&&f.elements.namedItem('continue').checked&&f.elements.namedItem('confirm').checked)f.requestSubmit(f.querySelector('[value="apply"]'));},1200);</script>
<?php endif; ?>
<?php endif; ?>
<?php if ($out!==null && !$apply): ?><p><a href="<?= $e('/resource-map-data.php?region='.rawurlencode($region).'&service='.rawurlencode($service).'&after='.$after.'#state-reconciliation') ?>">Return to the beginning of this preview batch to apply it.</a></p><?php endif; ?>
<p>Keep this tab open for continuous processing. The pause/resume link includes the current record cursor; bookmark it if needed. To revisit unresolved records, start over or use the existing Resource editor. A missing exact source name is not guessed from a nearby business.</p>
<?php endif; ?>
</div></details>
