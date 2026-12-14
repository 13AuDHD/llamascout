<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/public-lands-blm.php';
$adminUser=moderation_require_admin();
$actor=(int)$adminUser['id'];
$adminPageTitle='Public Lands Importer';
$adminPageEyebrow='Reference Data';
$adminActiveNav='public-lands-importer';
$error='';$notice='';$rows=[];$plan=null;$result=null;$more=false;$ready=false;
$provider=($_POST['provider']??$_GET['provider']??'usfs')==='blm'?'blm':'usfs';
$providerLabel=$provider==='blm'?'BLM':'USFS';
$query=mb_substr(trim((string)($_POST['q']??$_GET['q']??'')),0,100);
$id=trim((string)($_POST['id']??$_GET['id']??''));
$page=max(1,min(1000,(int)($_GET['page']??1)));
try {
    $cache=reference_db();$db=db();
    $cache->query('SELECT provider FROM public_lands_recreation_sources LIMIT 1');
    $ready=true;
    if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
        if (!moderation_verify_csrf((string)($_POST['csrf_token']??''))) throw new InvalidArgumentException('Session expired. Reload and try again.');
        $action=(string)($_POST['action']??'');
        if ($action==='search') {
            $response=$provider==='blm'?llama_public_lands_blm_search($query):llama_public_lands_usfs_search($query);
            $count=llama_nps_bulk_with_budget($cache,$db,static fn()=>($provider==='blm'?llama_public_lands_cache_blm($cache,$response['features']):llama_public_lands_cache_usfs($cache,$response['features'])));
            $returned=count($response['features']);
            $notice=$returned.' '.$providerLabel.' source records returned; '.$count.' camping records cached.'
                .($returned>$count?' '.($returned-$count).' records were not eligible for camping import.':'')
                .(!$returned && $provider==='blm'?' No matching polygons; try Search cached recreation areas.':'')
                .($response['more']?' Narrow your search for additional matches.':'');
            $id='';
        } elseif ($action==='search_recarea' && $provider==='blm') {
            $ridb=ridb_db();
            $response=llama_nps_bulk_with_budget($ridb,$db,static fn()=>llama_public_lands_blm_cached_recarea_search($ridb,$query));
            $count=llama_nps_bulk_with_budget($cache,$db,static fn()=>llama_public_lands_cache_blm($cache,$response['features']));
            $notice=$response['returned'].' cached RIDB recreation areas matched; '.$count.' eligible BLM LTVAs cached.'
                .($response['more']?' Narrow your search for additional matches.':'');
            $id='';
        } elseif ($action==='publish') {
            if (!is_string($_POST['target_id']??null) || !preg_match('/^(0|[1-9][0-9]{0,18})$/D',$_POST['target_id']))
                throw new InvalidArgumentException('Choose the import destination.');
            $result=llama_public_lands_publish($cache,$db,$id,$actor,(string)($_POST['signature']??''),
                ($_POST['confirmed']??'')==='1',(int)($_POST['target_id']??0),$provider,($_POST['boundary']??'')==='1');
            $notice=$result['created']?'Place imported.':'Source linked or already imported. Existing Place preserved.';
            if (!empty($result['osm_boundary'])) $notice.=' '.llama_osm_boundary_message($result['osm_boundary']);
        } else throw new InvalidArgumentException('Unknown importer action.');
    }
    if ($id!=='') $plan=llama_nps_bulk_with_budget($cache,$db,static fn()=>($provider==='blm'?llama_public_lands_blm_plan($cache,$db,$id):llama_public_lands_usfs_plan($cache,$db,$id)));
    $rows=llama_nps_bulk_with_budget($cache,$db,static function() use($cache,$query,$page,$provider):array {
        $q=$cache->prepare("SELECT source_id,source_name,source_type,
            JSON_UNQUOTE(JSON_EXTRACT(source_json,CASE WHEN provider='blm' THEN '$.attributes.ADMIN_ST' ELSE '$.attributes.states_spanned' END)) AS states_spanned
            FROM public_lands_recreation_sources WHERE provider=? AND source_name LIKE ?
            ORDER BY source_name,source_id LIMIT 26 OFFSET ".(($page-1)*25));
        $q->execute([$provider,'%'.$query.'%']);return $q->fetchAll(PDO::FETCH_ASSOC);
    });
    $more=count($rows)>25;$rows=array_slice($rows,0,25);
} catch (Throwable $e) {
    $error=!$ready?'Public Lands reference catalog unavailable. Install the reference database migration or check the connection.'
        :($e instanceof PDOException?'The source or Place database could not be read or saved. Check Admin Error Log.':$e->getMessage());
    if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'admin.public_lands.import');
}
require __DIR__.'/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Importer / Public Lands</p><h2><?= moderation_e($providerLabel) ?> Camping</h2></div></header>
    <?php if ($error!==''): ?><p role="alert" class="admin-user-notice is-error"><?= moderation_e($error) ?></p><?php endif; ?>
    <?php if ($notice!==''): ?><p role="status" class="admin-user-notice is-success"><?= moderation_e($notice) ?> <?php if ($result): ?><a href="/place.php?id=<?= (int)$result['place_id'] ?>">Manage Place</a><?php endif; ?></p><?php endif; ?>
    <?php if ($ready): ?>
    <div class="admin-user-form-actions"><a class="admin-button <?= $provider==='usfs'?'':'is-secondary' ?>" href="?provider=usfs">USFS</a> <a class="admin-button <?= $provider==='blm'?'':'is-secondary' ?>" href="?provider=blm">BLM</a></div>
    <form method="post" action="/public-lands-import.php" class="admin-form">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <input type="hidden" name="provider" value="<?= moderation_e($provider) ?>">
        <label>Camping area name <input name="q" value="<?= moderation_e($query) ?>" minlength="3" maxlength="100" required></label>
        <button class="admin-button" type="submit" name="action" value="search">Search <?= moderation_e($providerLabel) ?></button>
        <?php if ($provider==='blm'): ?><button class="admin-button is-secondary" type="submit" name="action" value="search_recarea">Search cached recreation areas</button><?php endif; ?>
    </form>
    <p>Search caches at most <?= $provider==='blm'?10:25 ?> official records. Inspect and import one Place at a time.</p>
    <?php endif; ?>
</section>
<?php if ($plan): $a=$plan['source']['raw']; ?>
<section class="admin-panel">
    <header class="admin-panel-header"><h2><?= moderation_e($plan['name']) ?></h2></header>
    <p><?= moderation_e($plan['record']['type']) ?> · <?= moderation_e((string)($a['states_spanned']??$a['ADMIN_ST']??'')) ?> · <?= moderation_e($providerLabel) ?> <?= moderation_e($id) ?></p>
    <p><?= $provider==='blm'?'Map reference point (not an entrance or campsite)':'Coordinates' ?>: <?= moderation_e((string)$plan['fields']['places']['latitude']) ?>, <?= moderation_e((string)$plan['fields']['places']['longitude']) ?></p>
    <p><a href="<?= moderation_e($plan['source']['source_url']) ?>" target="_blank" rel="noopener">Official source</a></p>
    <?php if ($plan['fields']['places']['description']): ?><p><?= moderation_e($plan['fields']['places']['description']) ?></p><?php endif; ?>
    <?php if ($provider==='blm'): ?>
        <?php if (str_starts_with($id,'ridb-recarea:')): ?><p>Source: RIDB recreation area. No official polygon supplied by this record.</p><?php else: ?><p>Official boundary: <?= (int)$plan['geometry']['rings'] ?> rings, <?= (int)$plan['geometry']['vertices'] ?> vertices. <?= moderation_e((string)($a['GIS_ACRES']??'')) ?> acres reported.</p><?php endif; ?>
        <?php if (!$plan['geometry']['polygon'] && !str_starts_with($id,'ridb-recarea:')): ?><p>Boundary retained in the source cache; this geometry is not supported by the current map editor.</p><?php endif; ?>
        <p>Administrative state is source context, not a verified physical address. Camping designation does not establish access to every point.</p>
    <?php endif; ?>
    <dl>
    <?php foreach (['recarea_name'=>'Recreation area','fee_description'=>'Fees','open_season'=>'Open season','season_description'=>'Season details','seasonal_operational_status'=>'Reported status','op_status_reason'=>'Status reason','operational_hours'=>'Hours','restrictions'=>'Restrictions','water_availability'=>'Water','restroom_availability'=>'Restrooms','service_type_list'=>'Services','operated_by'=>'Operator','closest_towns'=>'Closest towns','directions'=>'Directions'] as $key=>$label): ?>
        <?php if (trim((string)($a[$key]??''))!==''): ?><dt><?= moderation_e($label) ?></dt><dd><?= moderation_e((string)$a[$key]) ?></dd><?php endif; ?>
    <?php endforeach; ?>
    </dl>
    <?php if ($plan['linked']): ?>
        <p>Already linked: <a href="/place.php?id=<?= (int)$plan['linked']['id'] ?>"><?= moderation_e($plan['linked']['name']) ?></a></p>
    <?php else: ?>
        <?php if ($plan['ridbId']): ?><p>Recreation.gov source reference: <?= moderation_e($plan['ridbId']) ?>. Check RIDB before creating a duplicate.</p><?php endif; ?>
        <h3>Possible existing Places</h3>
        <?php if (!$plan['candidates']): ?><p>No matching or nearby Place found.</p><?php else: ?><ul>
            <?php foreach ($plan['candidates'] as $candidate): ?><li><a href="/place.php?id=<?= (int)$candidate['id'] ?>" target="_blank" rel="noopener"><?= moderation_e($candidate['name']) ?></a> (<?= moderation_e($candidate['status']) ?>)</li><?php endforeach; ?>
        </ul><?php endif; ?>
        <?php foreach ($plan['blockers'] as $blocker): ?><p role="alert"><?= moderation_e($blocker) ?></p><?php endforeach; ?>
        <?php if (!$plan['blockers']): ?>
            <form method="post" action="/public-lands-import.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="action" value="publish">
                <input type="hidden" name="provider" value="<?= moderation_e($provider) ?>">
                <input type="hidden" name="id" value="<?= moderation_e($id) ?>">
                <input type="hidden" name="q" value="<?= moderation_e($query) ?>">
                <input type="hidden" name="signature" value="<?= moderation_e($plan['signature']) ?>">
                <label>Import destination <select name="target_id" required>
                    <option value="">Choose destination</option>
                    <?php if (!$plan['ridb']): ?><option value="0">Create a new Place</option><?php endif; ?>
                    <?php foreach ($plan['candidates'] as $candidate):
                        if (!in_array($candidate['status'],['active','featured'],true) || !in_array($candidate['type'],['developed-campground','rv-park-resort','dispersed-camping'],true)
                            || ($plan['ridb'] && (int)$plan['ridb']['id']!==(int)$candidate['id'])) continue; ?>
                        <option value="<?= (int)$candidate['id'] ?>">Attach to <?= moderation_e($candidate['name']) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <?php if ($provider==='blm' && $plan['geometry']['polygon']): ?>
                    <label><input type="checkbox" name="boundary" value="1"> Import the official boundary (only if the destination has no active boundary).</label>
                <?php endif; ?>
                <label><input type="checkbox" name="confirmed" value="1" required> I verified this campground and the selected destination.</label>
                <button type="submit" class="admin-button">Import Place / Attach Source</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
    <p>Fee, season and closure text is retained for review, not automatically published as pricing or closure rules. Individual Sites are not generated from totals.</p>
</section>
<?php endif; ?>
<?php if ($ready): ?>
<section class="admin-panel">
    <h2>Cached <?= moderation_e($providerLabel) ?> Camping Areas</h2>
    <form method="get" action="/public-lands-import.php" class="admin-form">
        <input type="hidden" name="provider" value="<?= moderation_e($provider) ?>">
        <label>Filter cached names <input name="q" value="<?= moderation_e($query) ?>"></label>
        <button class="admin-button is-secondary">Filter</button>
    </form>
    <?php if (!$rows): ?><p>No matching cached campgrounds. Search <?= moderation_e($providerLabel) ?> above.</p><?php else: ?>
    <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Campground</th><th>State</th><th>Type</th><th></th></tr></thead><tbody>
        <?php foreach ($rows as $row): ?><tr><td><?= moderation_e($row['source_name']) ?></td><td><?= moderation_e((string)$row['states_spanned']) ?></td><td><?= moderation_e($row['source_type']) ?></td>
        <td><a class="admin-button is-secondary" href="/public-lands-import.php?<?= moderation_e(http_build_query(['provider'=>$provider,'q'=>$query,'page'=>$page,'id'=>$row['source_id']])) ?>">Inspect</a></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <div class="admin-user-form-actions">
        <?php if ($page>1): ?><a class="admin-button is-secondary" href="?<?= moderation_e(http_build_query(['provider'=>$provider,'q'=>$query,'page'=>$page-1])) ?>">Previous</a><?php endif; ?>
        <span>Page <?= $page ?></span>
        <?php if ($more): ?><a class="admin-button is-secondary" href="?<?= moderation_e(http_build_query(['provider'=>$provider,'q'=>$query,'page'=>$page+1])) ?>">Next</a><?php endif; ?>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php require __DIR__.'/_footer.php'; ?>
