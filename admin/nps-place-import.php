<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/nps.php';
require_once dirname(__DIR__).'/app/nps-place-import.php';

$adminUser=moderation_require_admin();
$adminPageTitle='Importer: NPS Campgrounds';
$adminPageEyebrow='Reference Data';
$adminActiveNav='reference-data';
$query=mb_substr(trim((string)($_GET['q'] ?? $_POST['q'] ?? '')),0,100);
$park=trim((string)($_GET['park'] ?? $_POST['park'] ?? ''));
$id=trim((string)($_GET['id'] ?? $_POST['id'] ?? ''));
$page=max(1,min(10000,(int)($_GET['page'] ?? 1)));
$error=''; $notice=''; $plan=null; $rows=[]; $more=false; $result=null;
try {
    $cache=nps_db(); $db=db();
    if (($_SERVER['REQUEST_METHOD'] ?? '')==='POST') {
        $action=(string)($_POST['action'] ?? '');
        if (!in_array($action,['import','import_photos','enrich'],true) || !moderation_verify_csrf((string)($_POST['csrf_token'] ?? '')))
            throw new InvalidArgumentException('Session expired. Reload before importing.');
        if ($action==='import_photos' || $action==='enrich') {
            $result=llama_nps_import_linked_photos($cache,$db,$park,$id,(int)($adminUser['id'] ?? 0),(string)($_POST['signature'] ?? ''),$action==='enrich');
            $notice='Added '.(int)$result['photos_added'].' credited NPS photos and '.(int)$result['answers_added'].' Scout Report answers, '.(int)$result['rates_added'].' rates and '.(int)$result['seasons_added'].' operating seasons, '.(int)$result['resources_added'].' Resources. '.(int)$result['resources_held'].' Resource candidates held for review. Existing data preserved.';
        } else {
            $result=llama_nps_import_create($cache,$db,$park,$id,(int)($adminUser['id'] ?? 0),
                (string)($_POST['signature'] ?? ''),($_POST['distinct'] ?? '')==='1');
            $notice=$result['created'] ? 'Place imported from the existing NPS cache. '.(int)($result['photos_added'] ?? 0).' credited photos and '.(int)($result['answers_added'] ?? 0).' Scout Report answers, '.(int)($result['rates_added'] ?? 0).' rates and '.(int)($result['seasons_added'] ?? 0).' operating seasons and '.(int)($result['resources_added'] ?? 0).' Resources added. '.(int)($result['resources_held'] ?? 0).' Resource candidates held for review.' : 'Source is already linked; existing Place preserved.';
        }
    }
    if ($id!=='') $plan=llama_nps_import_plan($cache,$db,$park,$id);
    $offset=($page-1)*30;
    $q=$cache->prepare("SELECT record_id,park_code,record_name FROM nps_raw_records
        WHERE resource_type='campgrounds' AND (record_name LIKE ? OR park_code=? OR record_id=?)
        ORDER BY record_name,record_id,park_code LIMIT 31 OFFSET ".$offset);
    $q->execute(['%'.$query.'%',strtolower($query),$query]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC); $more=count($rows)>30; $rows=array_slice($rows,0,30);
} catch (Throwable $e) {
    $error=$e instanceof PDOException ? 'The NPS cache or Place database could not be read or saved. Check the Admin Error Log.' : $e->getMessage();
    if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'admin.nps.place-import');
}
require __DIR__.'/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Importer / National Park Service</p><h2>Import NPS campgrounds</h2></div></header>
    <p>Search the existing NPS cache. Inspect and import an independently identified campground, without requiring a RIDB record.</p>
    <div class="admin-user-form-actions">
        <a class="admin-button is-secondary" href="/nps.php">NPS source explorer</a>
        <a class="admin-button is-secondary" href="/nps-ridb-matches.php">Review source matches</a>
        <a class="admin-button is-secondary" href="/nps-place-fill.php">Enrich linked Places</a>
        <a class="admin-button is-secondary" href="/ridb.php">RIDB catalog</a>
    </div>
    <?php if ($error!==''): ?><p role="alert" class="admin-user-notice is-error"><?= moderation_e($error) ?></p><?php endif; ?>
    <?php if ($notice!==''): ?><p role="status"><?= moderation_e($notice) ?> <a href="/place.php?id=<?= (int)$result['place_id'] ?>">Manage Place</a></p><?php endif; ?>
    <form method="get" action="/nps-place-import.php" class="admin-form">
        <label><span>Campground name, park code or source ID</span><input name="q" type="search" maxlength="100" value="<?= moderation_e($query) ?>"></label>
        <button class="admin-button" type="submit">Search</button>
    </form>
</section>
<?php if ($plan): ?>
<section class="admin-panel">
    <header class="admin-panel-header"><h2><?= moderation_e($plan['name'] ?? 'Unnamed campground') ?></h2></header>
    <p>NPS <?= moderation_e($park.' / '.$id) ?></p>
    <?php $url=(string)$plan['source']['source_url']; if (preg_match('~^https://[^\s]+$~i',$url)): ?>
        <p><a href="<?= moderation_e($url) ?>" target="_blank" rel="noopener">Official source</a></p>
    <?php endif; ?>
    <dl><?php foreach ($plan['fields'] as $table=>$fields): foreach ($fields as $key=>$value): if ($value===null || $value==='' || str_starts_with($key,'public_')) continue; ?>
        <dt><?= moderation_e(ucfirst(str_replace('_',' ',$key))) ?></dt><dd><?= moderation_e((string)$value) ?></dd>
    <?php endforeach; endforeach; ?></dl>
    <h3>Official Scout Report facts</h3>
    <p><?= count($plan['report_candidates']) ?> supported Place questions. Only missing, applicable answers are added. Individual Sites are not generated from totals.</p>
    <?php if ($plan['report_candidates']): ?><dl><?php foreach ($plan['report_candidates'] as $item): ?>
        <dt><?= moderation_e($item['label']) ?></dt><dd><?= moderation_e(is_array($item['evidence']) ? implode('; ',array_map('strval',$item['evidence'])) : (string)$item['evidence']) ?> <small><?= moderation_e($item['path']) ?></small></dd>
    <?php endforeach; ?></dl><?php endif; ?>
    <h3>Rates &amp; operating seasons</h3>
    <?php if ($plan['rate_plan']['entries']): ?>
        <p><?= count($plan['rate_plan']['rows']) ?> supported rate rows. <?= $plan['rate_plan']['held'] ? 'Ambiguous or conflicting fees require review; no rates will be automatically published.' : 'Existing pricing is preserved.' ?></p>
        <dl><?php foreach ($plan['rate_plan']['entries'] as $fee): ?>
            <dt><?= moderation_e($fee['title']) ?> · <?= moderation_e($fee['cost']) ?></dt>
            <dd><?= moderation_e($fee['description']) ?> <?= $fee['candidate'] ? '' : '(Review required)' ?></dd>
        <?php endforeach; ?></dl>
    <?php else: ?><p>No published fees in the source record.</p><?php endif; ?>
    <?php if ($plan['season_candidate']): ?>
        <p>Explicit annual operating season: <?= moderation_e($plan['season_candidate']['start_mmdd'].' to '.$plan['season_candidate']['end_mmdd']) ?>. Existing seasons are preserved.</p>
    <?php else: ?><p>No unambiguous recurring operating season found. Weekly hours are not seasonal dates.</p><?php endif; ?>
    <?php foreach ((array)($plan['source']['raw']['operatingHours'] ?? []) as $hours): if (!is_array($hours)) continue; ?>
        <p><strong><?= moderation_e((string)($hours['name'] ?? 'Official operating hours')) ?></strong> <?= moderation_e((string)($hours['description'] ?? '')) ?></p>
        <?php if (!empty($hours['exceptions'])): ?><p>Source exceptions require review; no closures are generated automatically.</p><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($plan['linked']): ?><p><a href="/campsite-pricing.php?place_id=<?= (int)$plan['linked']['id'] ?>">Manage Rates &amp; Closures</a></p><?php endif; ?>
    <h3>Linked Resources</h3>
    <p>Confirmed shared amenities can create linked Resources without GPS pins. Existing Resources and nearby potential duplicates are preserved. Exact locations, quantity, access and fees are not inferred.</p>
    <?php if (!$plan['resource_preview']['ready']): ?><p>Existing linked/unmapped Resource migrations are required before creating these Resources.</p><?php endif; ?>
    <?php if (!$plan['resource_preview']['candidates']): ?><p>No supported positive shared amenities in this source.</p><?php else: ?>
        <ul><?php foreach ($plan['resource_preview']['candidates'] as $candidate): ?>
            <li><?= moderation_e($candidate['name']) ?><?= $candidate['status']==='seasonal'?' (Seasonal)':'' ?>
                <?php if (!empty($candidate['mapped_matches'])): ?> · Possible mapped duplicate; held for review:
                    <?php foreach ($candidate['mapped_matches'] as $match): ?>
                        <a href="/resources.php?id=<?= (int)$match['id'] ?>"><?= moderation_e($match['name']) ?></a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if (!empty($result['resource_outcomes'])): ?><dl><?php foreach ($result['resource_outcomes'] as $key=>$message): ?>
        <dt><?= moderation_e(llama_research_resource_definitions()[$key]['name'] ?? $key) ?></dt><dd><?= moderation_e($message) ?></dd>
    <?php endforeach; ?></dl><?php endif; ?>
    <h3>Place photos</h3>
    <p><?= count($plan['photos']) ?> eligible NPS photos of <?= (int)$plan['photos_source_count'] ?> source images. Unclear or third-party credits are not imported.</p>
    <?php if (!$plan['photo_storage_ready']): ?><p>Photo attribution migration required. Place import can continue without photos.</p><?php endif; ?>
    <?php if ($plan['photos']): ?><ul><?php foreach ($plan['photos'] as $photo): ?>
        <li><a href="<?= moderation_e($photo['url']) ?>" target="_blank" rel="noopener"><?= moderation_e($photo['caption'] ?: ($photo['alt'] ?: 'NPS photo')) ?></a> · <?= moderation_e($photo['credit']) ?></li>
    <?php endforeach; ?></ul><?php endif; ?>
    <?php if ($plan['linked']): ?>
        <p>Already linked: <a href="/place.php?id=<?= (int)$plan['linked']['id'] ?>"><?= moderation_e($plan['linked']['name']) ?></a> (<?= moderation_e($plan['linked']['status']) ?>).</p>
        <?php if (($plan['report_candidates'] || $plan['rate_plan']['rows'] || $plan['season_candidate'] || ($plan['resource_preview']['ready'] && $plan['resource_preview']['candidates']) || ($plan['photo_storage_ready'] && $plan['photos'])) && in_array($plan['linked']['status'],['active','featured'],true)): ?>
            <form method="post" action="/nps-place-import.php">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="action" value="enrich">
                <input type="hidden" name="park" value="<?= moderation_e($park) ?>">
                <input type="hidden" name="id" value="<?= moderation_e($id) ?>">
                <input type="hidden" name="q" value="<?= moderation_e($query) ?>">
                <input type="hidden" name="signature" value="<?= moderation_e($plan['signature']) ?>">
                <button class="admin-button" type="submit">Fill missing NPS facts, photos, rates and Resources</button>
            </form>
        <?php endif; ?>
    <?php else: ?>
        <h3>Possible existing Places</h3>
        <?php if (!$plan['candidates']): ?><p>No exact-name or nearby candidates found in the Place database.</p><?php else: ?>
            <ul><?php foreach ($plan['candidates'] as $candidate): ?>
                <li><a href="/place.php?id=<?= (int)$candidate['id'] ?>" target="_blank" rel="noopener"><?= moderation_e($candidate['name']) ?></a>
                (<?= moderation_e($candidate['status']) ?>; <?= moderation_e(trim((string)$candidate['city'].' '.(string)$candidate['state'])) ?>)</li>
            <?php endforeach; ?></ul>
        <?php endif; ?>
        <?php if ($plan['blockers']): ?>
            <ul><?php foreach ($plan['blockers'] as $blocker): ?><li><?= moderation_e($blocker) ?></li><?php endforeach; ?></ul>
        <?php else: ?>
            <form method="post" action="/nps-place-import.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="action" value="import">
                <input type="hidden" name="park" value="<?= moderation_e($park) ?>">
                <input type="hidden" name="id" value="<?= moderation_e($id) ?>">
                <input type="hidden" name="q" value="<?= moderation_e($query) ?>">
                <input type="hidden" name="signature" value="<?= moderation_e($plan['signature']) ?>">
                <label><input type="checkbox" name="distinct" value="1" required> I verified this is a distinct campground, not an existing Place.</label>
                <button class="admin-button" type="submit">Import Place</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
<section class="admin-panel">
    <h2>Cached campgrounds</h2>
    <?php if (!$rows): ?><p>No matching cached campgrounds.</p><?php else: ?>
    <div class="admin-table-wrap"><table class="admin-table">
        <thead><tr><th>Campground</th><th>Park</th><th>Source ID</th><th></th></tr></thead>
        <tbody><?php foreach ($rows as $row): ?>
            <tr><td><?= moderation_e($row['record_name']) ?></td><td><?= moderation_e($row['park_code']) ?></td>
            <td><?= moderation_e($row['record_id']) ?></td><td><a class="admin-button is-secondary" href="/nps-place-import.php?<?= moderation_e(http_build_query(['q'=>$query,'page'=>$page,'park'=>$row['park_code'],'id'=>$row['record_id']])) ?>">Inspect</a></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <div class="admin-user-form-actions">
        <?php if ($page>1): ?><a class="admin-button is-secondary" href="?<?= moderation_e(http_build_query(['q'=>$query,'page'=>$page-1])) ?>">Previous</a><?php endif; ?>
        <span>Page <?= $page ?></span>
        <?php if ($more): ?><a class="admin-button is-secondary" href="?<?= moderation_e(http_build_query(['q'=>$query,'page'=>$page+1])) ?>">Next</a><?php endif; ?>
    </div>
    <?php endif; ?>
</section>
<?php require __DIR__.'/_footer.php'; ?>
