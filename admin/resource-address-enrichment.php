<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/resource-address-enrichment.php';
moderation_require_admin();
$db=db();
$state=mb_substr(trim((string)($_GET['state'] ?? $_POST['state'] ?? '')),0,120);
$ready=llama_resource_address_ready($db);
if (($_SERVER['REQUEST_METHOD'] ?? '')==='POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    try {
        if (($_POST['action'] ?? '')!=='step') throw new RuntimeException('Invalid address completion action.');
        if (!moderation_verify_csrf((string)($_POST['csrf_token'] ?? ''))) throw new RuntimeException('Session expired. Reload Admin.');
        $cursor=filter_var($_POST['after_id'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if ($cursor===false) throw new RuntimeException('Invalid completion cursor.');
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        echo json_encode(['ok'=>true]+llama_resource_address_step($db,$state,$cursor),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['ok'=>false,'error'=>$e instanceof PDOException?'Database lookup failed.':$e->getMessage()],JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}
$adminPageTitle='Resource Addresses';$adminPageEyebrow='Map Data';$adminActiveNav='resource-map-data';
$states=[];$rows=[];$total=0;$page=max(1,min(100000,(int)($_GET['page'] ?? 1)));
if ($ready) {
    $states=$db->query("SELECT DISTINCT state_region FROM resources WHERE is_active=1 AND parent_place_id IS NULL AND TRIM(COALESCE(state_region,''))<>'' ORDER BY state_region")->fetchAll(PDO::FETCH_COLUMN);
    $where='r.is_active=1 AND r.parent_place_id IS NULL AND '.llama_resource_address_missing();
    $params=[];
    if ($state!=='') {$where.=' AND r.state_region=?';$params[]=$state;}
    $join=' FROM resources r LEFT JOIN resource_address_enrichment e ON e.resource_id=r.id AND e.latitude=r.latitude AND e.longitude=r.longitude WHERE '.$where;
    $stmt=$db->prepare('SELECT COUNT(*)'.$join);$stmt->execute($params);$total=(int)$stmt->fetchColumn();
    $stmt=$db->prepare('SELECT r.*,e.candidate'.$join.' ORDER BY r.id LIMIT 50 OFFSET '.(($page-1)*50));
    $stmt->execute($params);$rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
}
$e=static fn($v)=>moderation_e((string)$v);
require __DIR__.'/_header.php';
?>
<section class="admin-panel">
<header class="admin-panel-header"><div><p>Map Data</p><h2>Complete missing addresses</h2></div><a class="admin-button is-muted" href="/resources.php">Back to Resources</a></header>
<?php if (!$ready): ?><p>Address enrichment storage is unavailable. Apply the address-tag migration 20261213_osm_address_tags.sql (and the existing enrichment schema if missing).</p>
<?php else: ?>
<p>Complete all available address fields using saved source addresses, ZIP codes and mapped towns. Existing address values and coordinates are preserved. No external requests are made.</p>
<form method="get"><label>State <select name="state"><option value="">All states</option><?php foreach ($states as $name): ?><option value="<?= $e($name) ?>" <?= $state===$name?'selected':'' ?>><?= $e($name) ?></option><?php endforeach; ?></select></label><button class="admin-button">Filter</button></form>
<p data-address-missing><?= number_format($total) ?> Resources with incomplete addresses.</p>
<div data-address-enrichment data-csrf="<?= $e(moderation_csrf_token()) ?>" data-state="<?= $e($state) ?>" data-total="<?= $total ?>">
<button type="button" class="admin-button" data-address-start>Fill missing addresses</button>
<p data-address-status role="status" aria-live="polite">Uses the shared local location engine. No API credits required.</p>
</div>
<div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Resource</th><th>Saved address</th><th>Address completion</th><th>Action</th></tr></thead><tbody>
<?php foreach ($rows as $r): $candidate=json_decode((string)($r['candidate'] ?? ''),true);$result=$candidate['address_completion'] ?? []; ?>
<tr><td><?= $e($r['name']) ?><br><?= $e($r['latitude']) ?>, <?= $e($r['longitude']) ?></td>
<td><?= $e(implode(', ',array_filter([trim((string)$r['street_address']),trim((string)$r['city']),trim((string)$r['county']),trim((string)$r['state_region']),trim((string)$r['postal_code']),trim((string)$r['country_code'])],static fn($v)=>$v!==''))) ?></td>
<td><?= $e($result['reason'] ?? 'Not checked with the shared location engine') ?><br><small>Missing: <?= $e(implode(', ',array_map(static fn($key)=>str_replace('_',' ',$key),array_keys(array_filter(llama_location_address_fields(),static fn($max,$key)=>trim((string)($r[$key] ?? ''))==='',ARRAY_FILTER_USE_BOTH))))) ?></small></td>
<td><a class="admin-button" href="/resources.php?id=<?= (int)$r['id'] ?>&amp;address_queue=1">Edit Resource</a></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php if (!$rows): ?><p>No Resources with incomplete addresses in this selection.</p><?php endif; ?>
<?php if ($page>1): ?><a class="admin-button" href="?state=<?= $e(rawurlencode($state)) ?>&amp;page=<?= $page-1 ?>">Previous</a><?php endif; ?>
<?php if ($page*50<$total): ?><a class="admin-button" href="?state=<?= $e(rawurlencode($state)) ?>&amp;page=<?= $page+1 ?>">Next</a><?php endif; ?>
<p>ZIP reference: <a href="https://github.com/pseudosavant/usps-zip-codes">USPS ZIP Codes by Paul Ellis</a> and <a href="https://github.com/ReadyAPIs-com/curated-us-zips">Ready APIs curated US ZIPs</a> (including SimpleMaps, CC BY 4.0). A geographic locality is not a verified mailing address. Settlement data: <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>.</p>
<script src="/js/admin-resource-address-enrichment.js?v=6" defer></script>
<?php endif; ?>
</section>
<?php require __DIR__.'/_footer.php'; ?>
