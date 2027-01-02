<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/usfs-road-catalog-cache.php';
$admin=moderation_require_admin();
$actor=(int)$admin['id'];
$adminPageTitle='Forest Service Roads';
$adminPageEyebrow='Map Data';
$adminActiveNav='usfs-road-catalog';
$states=llama_osm_resource_states();
$state=(string)($_POST['state']??$_GET['state']??'');
if (!isset($states[$state])) $state='';
$page=max(1,(int)($_POST['page']??$_GET['page']??1));
$action=(string)($_POST['action']??'');
$road=trim((string)($_POST['road']??$_GET['road']??''));
$scopeKey=(string)($_POST['scope']??$_GET['scope']??'');
$catalog=null;$review=null;$result=null;$error='';$savedDates=null;$linked=[];$cacheReady=false;$pending=null;
$visible=[];$total=0;$pages=1;$scope=[];
$e=static fn($v)=>moderation_e((string)$v);
$url=static fn(int $p)=>'/usfs-road-catalog.php?'.http_build_query(['state'=>$state,'page'=>$p,'road'=>$road,'scope'=>$scopeKey],'','&',PHP_QUERY_RFC3986);
try {
    if (($_SERVER['REQUEST_METHOD']??'')==='POST' && !moderation_verify_csrf((string)($_POST['csrf_token']??''))) throw new InvalidArgumentException('Session expired. Reload this page.');
    $reference=reference_db();
    $cacheReady=llama_usfs_cache_ready($reference);
    if ($state!==''&&$cacheReady) {
        $active=llama_usfs_cache_run($reference,$state,'completed');
        $pending=llama_usfs_cache_run($reference,$state,'running');
        if ($active) {
            $runId=(int)$active['id'];
            $catalog=['run_id'=>$runId,'updated_at'=>$active['completed_at'],'geometry'=>json_decode((string)$active['geometry_json'],true,512,JSON_THROW_ON_ERROR),'scopes'=>llama_usfs_cache_scopes($reference,$runId)];
            if ($scopeKey!==''&&!isset($catalog['scopes'][$scopeKey])) throw new InvalidArgumentException('Choose a listed forest or district.');
            $scope=$catalog['scopes'][$scopeKey]??[];
            $browse=llama_usfs_cache_browse($reference,$runId,$road,$scope,$page);
            $visible=$browse['rows'];$total=$browse['total'];$page=$browse['page'];$pages=$browse['pages'];
            if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
                if ((int)($_POST['catalog_run']??0)!==$runId) throw new InvalidArgumentException('A newer catalog is available. Reload and inspect the road again.');
                if (in_array($action,['inspect','inspect_family'],true)) {
                    unset($_SESSION['usfs_road_catalog_review']);
                    $key=(string)($_POST['route']??'');
                    $row=llama_usfs_cache_route($reference,$runId,$key,$scope);
                    if (!$row) throw new InvalidArgumentException('Choose a listed official road.');
                    if (!llama_dispersed_road_ready(db())) throw new RuntimeException('Road storage is unavailable.');
                    $review=$action==='inspect_family'
                        ?llama_usfs_catalog_family_plan($state,$row,$catalog['geometry'],null,llama_usfs_cache_family($reference,$runId,$row))
                        :llama_usfs_catalog_plan($state,$row,$catalog['geometry']);
                    $review['conflicts']=llama_road_discovery_conflicts(db(),$review);
                    $review['token']=bin2hex(random_bytes(16));
                    $_SESSION['usfs_road_catalog_review']=['actor'=>$actor,'state'=>$state,'run_id'=>$runId,'expires'=>time()+1800,'plan'=>$review];
                } elseif ($action==='publish') {
                    $savedReview=$_SESSION['usfs_road_catalog_review']??[];
                    if (($savedReview['actor']??null)!==$actor||($savedReview['state']??null)!==$state||($savedReview['run_id']??null)!==$runId||($savedReview['expires']??0)<time()
                        ||!hash_equals((string)($savedReview['plan']['token']??''),(string)($_POST['token']??'')))
                        throw new InvalidArgumentException('Road review expired. Inspect the road again.');
                    $review=$savedReview['plan'];
                    $result=llama_road_discovery_publish(db(),$actor,$review,[],($_POST['confirm']??'')==='1',($_POST['distinct']??'')==='1',(string)($_POST['road_manual_sites']??'[]'));
                    $savedDates=$review['mvum']['season']??null;
                    unset($_SESSION['usfs_road_catalog_review']);$review=null;
                } else throw new InvalidArgumentException('Choose a road action.');
            }
        }
    }
} catch (Throwable $t) {
    $error=$t instanceof InvalidArgumentException||$t instanceof RuntimeException?$t->getMessage():'Road source unavailable. Try again.';
    if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($t,'admin.usfs_road_catalog');
}
if ($visible) {
    try {
        $hashes=[];
        foreach ($visible as $row) $hashes[hash('sha256','USFS road:'.$row['key'])]=$row['key'];
        $q=db()->prepare("SELECT s.source_external_id,p.id,p.name FROM place_external_sources s JOIN places p ON p.id=s.place_id
            WHERE s.source_provider='universal' AND s.source_external_id IN (".implode(',',array_fill(0,count($hashes),'?')).")");
        $q->execute(array_keys($hashes));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $linked[$hashes[$row['source_external_id']]]=$row;
        $keys=array_column($visible,'key');
        $q=db()->prepare("SELECT j.route_key,p.id,p.name FROM place_dispersed_roads r
            JOIN places p ON p.id=r.place_id
            JOIN JSON_TABLE(r.sections_json,'$[*]' COLUMNS (route_key VARCHAR(80) PATH '$.route_key')) j
            WHERE j.route_key IN (".implode(',',array_fill(0,count($keys),'?')).")");
        $q->execute($keys);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $linked[$row['route_key']]??=$row;
    } catch (Throwable $t) { /* The exact duplicate check on inspection is still authoritative. */ }
}
require __DIR__.'/_header.php';
?>
<section class="admin-panel usfs-road-panel">
    <header class="admin-panel-header"><div><h2>Forest Service Roads</h2></div></header>
    <form method="get" action="/usfs-road-catalog.php" class="admin-form usfs-road-filters">
        <label>State <select name="state" onchange="this.form.submit()"><option value="">Choose a state</option>
            <?php foreach ($states as $slug=>$name): ?><option value="<?= $e($slug) ?>" <?= $state===$slug?'selected':'' ?>><?= $e($name) ?></option><?php endforeach; ?>
        </select></label><noscript><button class="admin-button">Show roads</button></noscript>
    </form>
    <p><a href="https://data.fs.usda.gov/geodata/edw/datasets.php?xmlKeyword=Motor+vehicle+Use+Map" target="_blank" rel="noopener noreferrer">National MVUM data</a> · <a href="https://www.fs.usda.gov/visit/maps" target="_blank" rel="noopener noreferrer">Official forest maps</a></p>
    <?php if ($state!=='' && !$review): ?>
        <?php if (!$cacheReady): ?><p class="admin-user-notice is-error">Install the reference road catalog migration before downloading a state.</p>
        <?php else: ?>
            <div class="usfs-road-sync">
                <div><strong><?= $e($states[$state]) ?> local road catalog</strong>
                <p><?= $catalog?'Last complete snapshot: '.$e(llama_format_viewer_datetime((string)$catalog['updated_at'])):'No complete catalog downloaded yet.' ?></p>
                <?php if($pending): ?><p><?= number_format((int)$pending['rows_cached']) ?> roads saved in an unfinished download. Resume to continue.</p><?php endif; ?></div>
                <form data-usfs-cache-form data-run-id="<?= (int)($pending['id']??0) ?>">
                    <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>"><input type="hidden" name="state" value="<?= $e($state) ?>">
                    <button type="submit" class="admin-button" data-cache-start><?= $pending?'Resume catalog download':($catalog?'Refresh road catalog':'Download road catalog') ?></button>
                    <button type="button" class="admin-button is-secondary" data-cache-stop hidden>Stop after batch</button>
                    <p role="status" aria-live="polite" data-cache-progress></p>
                </form>
                <p class="usfs-road-sync-note">Downloads source road metadata only. Keep this page open while downloading; an interrupted download can resume. Existing complete catalogs stay available until the replacement is complete.</p>
            </div>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($catalog && !$review): ?>
        <form method="get" action="/usfs-road-catalog.php" class="admin-form usfs-road-filters">
            <input type="hidden" name="state" value="<?= $e($state) ?>">
            <label>Forest / ranger district <select name="scope"><option value="">All forests and districts</option>
                <?php foreach ($catalog['scopes']??[] as $key=>$s): ?><option value="<?= $e($key) ?>" <?= $scopeKey===$key?'selected':'' ?>><?= $e($s['forest'].($s['district']!==''?' · '.$s['district']:'')) ?></option><?php endforeach; ?>
            </select></label>
            <label>Road name or number <input name="road" maxlength="80" value="<?= $e($road) ?>" placeholder="591 or Lime Creek"></label>
            <button class="admin-button" type="submit">Apply filters</button>
        </form>
    <?php endif; ?>
    <?php if ($error!==''): ?><p class="admin-user-notice is-error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <?php if ($result): ?>
        <p class="admin-user-notice is-success"><a href="/place.php?id=<?= (int)$result['place_id'] ?>">Open imported Place</a> · <?= (int)$result['sites'] ?> Sites · <?= (int)$result['mvum']['answers'] ?> road answers saved.
            <?php if (($result['mvum']['season_status']??'')==='added'&&$savedDates): ?> Annual vehicle access <?= $e($savedDates['start_mmdd']) ?>–<?= $e($savedDates['end_mmdd']) ?> verified in the saved calendar.<?php else: ?> No new uniform access season saved (<?= $e(str_replace('_',' ',$result['mvum']['season_status']??'unknown')) ?>).<?php endif; ?>
        </p>
    <?php endif; ?>
    <?php if ($review): ?>
        <div class="usfs-road-review">
        <h3><?= $e($review['name']) ?></h3>
        <p><?= $e($review['row']['forest']) ?> · <?= $e($review['row']['district']) ?> · <?= number_format(llama_mvum_route_miles($review['sections']),2) ?> mi · <?= count($review['sections']) ?> sections</p>
        <?php if (!empty($review['mvum']['season'])): $season=$review['mvum']['season']; ?>
            <p><strong>Annual road access: <?= $e($season['start_mmdd']) ?>–<?= $e($season['end_mmdd']) ?></strong></p>
        <?php else: ?><p><strong>Road-wide access season not verified.</strong> Review individual vehicle dates.</p><?php endif; ?>
        <?php if (isset($review['family_included'])): ?>
            <h4><?= count($review['family_included']) ?> connected roads in this review</h4>
            <ul class="usfs-road-family"><?php foreach ($review['family_included'] as $member): ?><li>FR <?= $e($member['id']) ?><?= $member['name']!==''?' · '.$e($member['name']):'' ?> · <?= number_format($member['miles'],2) ?> mi<?= $member['via']!==null?' · connected':' · selected parent' ?></li><?php endforeach; ?></ul>
            <?php if ($review['family_held']): ?><details><summary><?= count($review['family_held']) ?> same-family roads held for review</summary><ul><?php foreach ($review['family_held'] as $member): ?><li>FR <?= $e($member['id']) ?><?= $member['name']!==''?' · '.$e($member['name']):'' ?> — <?= $e($member['reason']) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
            <p>Each official route retains its own identity. The map shows the verified connected group only; no gap is filled with invented geometry.</p>
        <?php endif; ?>
        <p><a href="<?= $e(isset($review['route_keys'])?llama_usfs_catalog_group_source_url($review['route_keys']):llama_usfs_catalog_source_url($review['route_key'])) ?>" target="_blank" rel="noopener noreferrer">Official road record</a></p>
        <?php if ($review['access_details']): ?><details><summary>Vehicle access dates by road section</summary>
            <div class="admin-table-wrap"><table class="admin-table"><thead><tr><?php if(isset($review['family_included'])): ?><th>Road</th><?php endif; ?><th>Miles</th><?php foreach (llama_mvum_vehicle_classes() as $label): ?><th><?= $e($label) ?></th><?php endforeach; ?></tr></thead><tbody>
            <?php foreach ($review['access_details'] as $section): ?><tr><?php if(isset($review['family_included'])): ?><td>FR <?= $e($section['road']??'') ?></td><?php endif; ?><td><?= $e($section['start'].'–'.$section['end']) ?></td>
                <?php foreach ($section['vehicles'] as $v): ?><td><?= $e(trim($v['status'].' '.$v['dates'])?:'Unknown') ?></td><?php endforeach; ?>
            </tr><?php endforeach; ?></tbody></table></div>
        </details><?php endif; ?>
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
        <div id="road-import-map" style="height:clamp(300px,48vh,560px);width:100%;border-radius:8px" aria-label="Official road geometry"></div>
        <script type="application/json" id="road-import-map-data"><?= json_encode(['sections'=>$review['sections'],'sites'=>[],'manual'=>json_decode((string)($_POST['road_manual_sites']??'[]'),true)],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
        <?php if ($review['conflicts']['linked']): $l=$review['conflicts']['linked']; ?><p><?= isset($review['family_included'])?'A road in this group is already imported:':'Already imported:' ?> <a href="/place.php?id=<?= (int)$l['id'] ?>"><?= $e($l['name']) ?></a></p>
        <?php else: ?>
            <form method="post" action="/usfs-road-catalog.php" class="admin-form" id="road-import-review">
                <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                <input type="hidden" name="state" value="<?= $e($state) ?>"><input type="hidden" name="catalog_run" value="<?= $catalog['run_id'] ?>"><input type="hidden" name="page" value="<?= $page ?>">
                <input type="hidden" name="token" value="<?= $e($review['token']) ?>">
                <input type="hidden" name="road" value="<?= $e($road) ?>"><input type="hidden" name="scope" value="<?= $e($scopeKey) ?>">
                <?php if ($review['conflicts']['near']): ?><details open><summary>Possible existing Places</summary>
                    <?php foreach ($review['conflicts']['near'] as $near): ?><p><a href="/place.php?id=<?= (int)$near['id'] ?>"><?= $e($near['name']) ?></a></p><?php endforeach; ?>
                    <label><input type="checkbox" name="distinct" value="1" required> This is a distinct Place.</label>
                </details><?php endif; ?>
                <details><summary>Optional campsite pins</summary>
                    <input type="hidden" name="road_manual_sites" value="[]" id="road-manual-sites">
                    <div class="admin-user-form-actions"><button type="button" class="admin-button" id="road-add-site" disabled>Add Site on map</button><button type="button" class="admin-button" id="road-undo-site" disabled>Undo</button></div>
                    <p id="road-map-status" role="status" aria-live="polite"></p><ul id="road-manual-list"></ul>
                </details>
                <label><input type="checkbox" required name="confirm" value="1"> I verified dispersed camping is appropriate here. Road access alone does not establish camping permission.</label>
                <button class="admin-button" name="action" value="publish"><?= count($review['route_keys']??[])>1?'Import connected road group':'Import road' ?></button>
            </form>
        <?php endif; ?>
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
        <script src="<?= $e(rtrim($siteUrl??'https://llamascout.com','/').'/js/road-import-review.js') ?>"></script>
        <p><a href="<?= $e($url($page)) ?>">Back to roads</a></p>
        </div>
    <?php elseif ($catalog): ?>
        <?php if (!$visible): ?><p><?= $road!==''||$scopeKey!==''?'No matching roads in the selected state.':'No designated Forest Service roads returned in this state by the national MVUM dataset. Check official forest maps for coverage gaps.' ?></p>
        <?php else: ?>
            <div class="usfs-road-results">
            <p><?= number_format($total) ?> matching cached roads · Page <?= number_format($page) ?> of <?= number_format($pages) ?> · 50 roads per page</p>
            <?php if ($pages>1): ?>
            <?php $numbers=array_values(array_unique(array_merge([1,$pages],range(max(1,$page-2),min($pages,$page+2)))));sort($numbers); ?>
            <nav class="admin-user-form-actions" aria-label="Road catalog pages">
                <?php if($page>1): ?><a class="admin-button is-secondary" href="<?= $e($url($page-1)) ?>">Previous</a><?php endif; ?>
                <?php $last=0;foreach($numbers as $number):if($last&&$number>$last+1): ?><span aria-hidden="true">…</span><?php endif; ?>
                    <?php if($number===$page): ?><span class="admin-button" aria-current="page"><?= $number ?></span><?php else: ?><a class="admin-button is-secondary" href="<?= $e($url($number)) ?>"><?= $number ?></a><?php endif; ?>
                <?php $last=$number;endforeach; ?>
                <?php if($page<$pages): ?><a class="admin-button is-secondary" href="<?= $e($url($page+1)) ?>">Next</a><?php endif; ?>
                <form method="get" action="/usfs-road-catalog.php"><input type="hidden" name="state" value="<?= $e($state) ?>"><input type="hidden" name="road" value="<?= $e($road) ?>"><input type="hidden" name="scope" value="<?= $e($scopeKey) ?>">
                    <label>Go to page <input type="number" name="page" min="1" max="<?= $pages ?>" value="<?= $page ?>" required style="width:6em"></label><button type="submit" class="admin-button is-secondary">Go</button>
                </form>
            </nav><?php endif; ?>
            <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Road</th><th>Forest / District</th><th></th></tr></thead><tbody>
            <?php foreach ($visible as $row): ?><tr>
                <td>FR <?= $e($row['id']?:'—') ?><?php if ($row['name']!==''): ?> · <?= $e($row['name']) ?><?php endif; ?></td>
                <td><?= $e($row['forest']) ?><br><small><?= $e($row['district']) ?><?php if((int)($row['scope_count']??1)>1): ?> · crosses scopes<?php endif; ?></small></td>
                <td><?php if (isset($linked[$row['key']])): ?><a href="/place.php?id=<?= (int)$linked[$row['key']]['id'] ?>">Imported</a><?php else: ?>
                    <form method="post" action="/usfs-road-catalog.php" class="usfs-road-row-actions">
                        <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>"><input type="hidden" name="state" value="<?= $e($state) ?>">
                        <input type="hidden" name="route" value="<?= $e($row['key']) ?>"><input type="hidden" name="catalog_run" value="<?= $catalog['run_id'] ?>"><input type="hidden" name="page" value="<?= $page ?>">
                        <input type="hidden" name="road" value="<?= $e($road) ?>"><input type="hidden" name="scope" value="<?= $e($scopeKey) ?>">
                        <button class="admin-button is-secondary" name="action" value="inspect">Inspect</button>
                        <?php if(preg_match('/^[0-9]+$/D',$row['id'])&&$row['forest']!==''&&$row['district']!==''): ?><button class="admin-button is-secondary" name="action" value="inspect_family">Review spurs</button><?php endif; ?>
                    </form><?php endif; ?></td>
            </tr><?php endforeach; ?></tbody></table></div>
            </div>

        <?php endif; ?>
    <?php endif; ?>
</section>
<script defer src="<?= $e(rtrim($siteUrl??'https://llamascout.com','/').'/js/admin/usfs-road-catalog-sync.js') ?>?v=<?= (int)filemtime(dirname(__DIR__).'/js/admin/usfs-road-catalog-sync.js') ?>"></script>
<?php require __DIR__.'/_footer.php'; ?>
