<?php
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
require_once __DIR__.'/app/place-dispersed-roads.php';
require_once __DIR__.'/app/place-road-mvum.php';
require_verified_email();
$user=current_user();$userId=(int)($user['id']??0);
if ($userId<1||(!user_is_admin($userId)&&!user_is_owner($userId))) {http_response_code(403);exit('Admin or Owner access required.');}
$slug=trim((string)($_GET['slug']??''));
$place=$slug!==''?place_member_by_slug($slug):null;
if (!$place||($place['type']??'')!=='dispersed-camping'||!is_numeric($place['latitude']??null)||!is_numeric($place['longitude']??null)) {http_response_code(404);exit('A dispersed camping Place with coordinates is required.');}
$db=db();$placeId=(int)$place['id'];$ready=llama_dispersed_road_ready($db);
$record=llama_dispersed_road_read($db,$placeId);$error='';
$today=llama_closure_local_today((string)($place['state']??''));
$roadSeasons=['current_id'=>0,'place_open'=>false,'seasons'=>[]];$roadPlaceFacts=[];
try {$roadSeasons=llama_road_season_context($db,$placeId,$today);}
catch(Throwable $seasonError){llama_log_caught_exception($seasonError,'place.road.seasons',['place_id'=>$placeId]);}
$roadQuestions=llama_road_question_manifest();
$placeClosed=!empty($roadSeasons['place_closed']);
try {
    require_once __DIR__.'/app/place-report/season-public.php';
    $placeClosed=$placeClosed||llama_public_place_verified_closed($db,$placeId);
    if($record['sections'])$roadPlaceFacts=llama_road_place_popup_facts($db,$placeId,(int)$roadSeasons['current_id']);
} catch (Throwable $e) {llama_log_caught_exception($e,'place.road.closure_context',['place_id'=>$placeId]);}
$return='/place-map-editor.php?slug='.rawurlencode($slug).(($_GET['from']??'')==='admin'?'&from=admin':'');
$action='/place-road-editor.php?slug='.rawurlencode($slug).(($_GET['from']??'')==='admin'?'&from=admin':'');
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        if (!community_verify_csrf((string)($_POST['csrf_token']??''))) throw new RuntimeException('Session expired. Reload before saving.');
        if (($_POST['action']??'')==='import_road') {
            require_once __DIR__.'/app/osm-place-boundary.php';
            require_once __DIR__.'/app/place-road-import.php';
            $result=llama_road_import_missing($db,$placeId,$userId);
            if ($result['state']==='road_imported') {header('Location: '.$action.'&saved=1',true,303);exit;}
            throw new RuntimeException(llama_osm_boundary_message($result)?:'No reliable road match found.');
        }
        if (($_POST['action']??'')==='import_road_facts') {
            $plan=llama_mvum_lookup_existing($place,$record['sections']);
            if (!$plan) throw new RuntimeException('No unique, complete USFS access road could be verified for these sections. Existing roads, answers and dates are unchanged.');
            $db->beginTransaction();
            try {
                $lock=$db->prepare('SELECT id FROM places WHERE id=? FOR UPDATE');$lock->execute([$placeId]);$lock->fetchColumn();
                if (!hash_equals($record['revision'],llama_dispersed_road_read($db,$placeId)['revision'])) throw new RuntimeException('Road changed. Reload and try again.');
                $result=llama_mvum_apply($db,$placeId,$userId,$plan);
                $db->commit();
            } catch(Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
            header('Location: '.$action.'&road_facts='.$result['answers'].'&road_seasons='.$result['seasons'].'&season_status='.$result['season_status'],true,303);exit;
        }
        if (($_POST['action']??'')==='number_imported_sites') {
            require_once __DIR__.'/app/site-creation-guard.php';
            require_once __DIR__.'/app/site-inventory-import.php';
            $db->beginTransaction();
            try {
                llama_site_creation_lock($db,$placeId);
                $q=$db->prepare('SELECT id,site_code,site_name,source_provider,is_active FROM place_campsites WHERE place_id=? ORDER BY id FOR UPDATE');
                $q->execute([$placeId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
                $source=$db->prepare("SELECT 1 FROM place_campsite_facts WHERE campsite_id=? AND source_provider='Universal Importer' AND source_url=? LIMIT 1");
                $update=$db->prepare('UPDATE place_campsites SET site_code=?,site_name=? WHERE id=? AND place_id=?');
                $used=[];$legacy=[];
                foreach ($rows as $row) {
                    if ((int)$row['is_active']===1 && $row['source_provider']==='Universal Importer' && $row['site_code']===$row['site_name'] && preg_match('/^OSM ([1-9][0-9]{0,18})$/D',(string)$row['site_code'],$m)) {
                        $source->execute([$row['id'],'https://www.openstreetmap.org/node/'.$m[1]]);
                        if ($source->fetchColumn()) {$legacy[]=$row;continue;}
                    }
                    foreach ([$row['site_code'],$row['site_name']] as $label) $used[llama_site_inventory_label((string)$label)]=true;
                }
                $n=0;
                foreach ($legacy as $row) {
                    do {$code=sprintf('%02d',++$n);$key=llama_site_inventory_label($code);} while(isset($used[$key]));
                    $update->execute([$code,$code,$row['id'],$placeId]);$used[$key]=true;
                }
                if ($legacy) admin_users_audit($db,$userId,null,'place.road_sites_numbered','Assigned local numbers to previously imported OSM Sites.',['place_id'=>$placeId,'count'=>count($legacy)]);
                $db->commit();
            } catch(Throwable $e) {if($db->inTransaction())$db->rollBack();throw $e;}
            header('Location: '.$action.'&numbered='.count($legacy),true,303);exit;
        }
        $raw=(string)($_POST['sections']??'');
        if (strlen($raw)>2000000) throw new InvalidArgumentException('Road data exceeds size limit.');
        $sections=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if (!is_array($sections)) throw new InvalidArgumentException('Invalid road sections.');
        $sections=llama_dispersed_road_validate($sections);
        require_once __DIR__.'/app/place-road-land.php';
        $sections=llama_road_land_editor_save($sections,$record['sections']);
        llama_dispersed_road_save($db,$placeId,$userId,$sections,(string)($_POST['revision']??''));
        header('Location: '.$action.'&saved=1',true,303);exit;
    } catch (Throwable $e) {
        $error=$e instanceof InvalidArgumentException||$e instanceof RuntimeException?$e->getMessage():'Unable to save road. Reload and try again.';
        if (isset($sections)&&is_array($sections)) {try {$record['sections']=llama_dispersed_road_validate($sections);}catch(Throwable $ignored) {}}
        // Preserve submitted revision so a stale draft cannot silently overwrite.
        if (!in_array($_POST['action']??'',['import_road','import_road_facts','number_imported_sites'],true)) $record['revision']=(string)($_POST['revision']??'');
    }
}
$sites=[];
try {
    $q=$db->prepare('SELECT site_code,latitude,longitude FROM place_campsites WHERE place_id=? AND is_active=1 AND latitude IS NOT NULL AND longitude IS NOT NULL LIMIT 5000');
    $q->execute([$placeId]);$sites=$q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {llama_log_caught_exception($e,'place.road.site_context',['place_id'=>$placeId]);}
$e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');
$pageTitle='Dispersed camping road | '.$place['name'].' | Llama Scout';
$pageStyles=['site/pages/place-map-editor.css'];
$selectedSection=filter_var($_GET['section']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
$selectedSection=$selectedSection===false?-1:$selectedSection-1;
require __DIR__.'/partials/header.php';
?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<section class="mapped-area-editor" id="dispersed-road-editor" data-latitude="<?= $e($place['latitude']) ?>" data-longitude="<?= $e($place['longitude']) ?>" data-unsaved="<?= $error!==''&&!in_array($_POST['action']??'',['import_road','import_road_facts','number_imported_sites'],true)?'1':'0' ?>">
    <header class="mapped-area-editor-header"><div><p class="eyebrow">Dispersed camping</p><h1><?= $e($place['name']) ?></h1><p>Mark separate sections of the road. Green: road scheduled open. Red: road closed. Grey: road status unknown. Camping permission and conditions are separate.</p></div><a class="mapped-area-editor-back" href="<?= $e($return) ?>">Back to Place map</a></header>
    <?php if ($placeClosed): ?><p role="status" class="mapped-area-editor-status">The road schedule or a verified Place closure currently closes all sections.</p><?php endif; ?>
    <?php if (!$ready): ?><p>Install <code>20261213_place_dispersed_roads.sql</code> first.</p><?php else: ?>
    <?php if ($error!==''): ?><p role="alert"><?= $e($error) ?></p><?php elseif (isset($_GET['saved'])): ?><p role="status">Road sections saved.</p><?php endif; ?>
    <?php if (!$record['sections'] && $record['revision']===hash('sha256','[]')): ?>
    <form method="post" action="<?= $e($action) ?>">
        <input type="hidden" name="csrf_token" value="<?= $e(community_csrf_token()) ?>">
        <button type="submit" name="action" value="import_road" data-auto-road-import>Import matching USFS road</button>
    </form>
    <?php endif; ?>
    <?php if (isset($_GET['road_facts'])): ?><p role="status"><?= (int)$_GET['road_facts'] ?> missing road answers and <?= (int)($_GET['road_seasons']??0) ?> road access seasons imported. Existing answers and seasons were preserved. <?= match ($_GET['season_status']??'') {'already_imported'=>'Official road access dates are already saved in Rates & Closures.','road_schedule_preserved'=>'Existing dated Road Access season retained.','archived_schedule'=>'Road Access was archived; restore it in Rates & Closures to use it.','added'=>'Annual road access dates saved in Rates & Closures.','source_uncertain'=>'No uniform official vehicle access dates were verified.',default=>''} ?></p><?php endif; ?>
    <?php if ($record['sections']): ?>
    <form method="post" action="<?= $e($action) ?>">
        <input type="hidden" name="csrf_token" value="<?= $e(community_csrf_token()) ?>">
        <button type="submit" name="action" value="import_road_facts">Import USFS road details and access dates</button>
    </form>
    <?php endif; ?>
    <?php if(isset($_GET['numbered'])): ?><p role="status"><?= (int)$_GET['numbered'] ?> imported Sites numbered.</p><?php endif; ?>
    <?php if(array_filter($sites,static fn($s)=>preg_match('/^OSM [0-9]+$/D',(string)$s['site_code']))): ?>
    <form method="post" action="<?= $e($action) ?>">
        <input type="hidden" name="csrf_token" value="<?= $e(community_csrf_token()) ?>">
        <button type="submit" name="action" value="number_imported_sites">Number imported Sites</button>
    </form>
    <?php endif; ?>
    <div class="dispersed-road-toolbar" role="group" aria-label="Road editing controls">
        <button type="button" class="is-primary" data-road-new disabled>Draw section</button>
        <button type="button" data-road-finish hidden disabled>Finish section</button>
        <button type="button" data-road-undo hidden disabled>Undo point</button>
        <button type="button" data-road-cancel hidden disabled>Cancel drawing</button>
        <button type="button" data-road-split-cancel hidden>Cancel split</button>
        <button type="button" data-road-find data-road-provider="usfs" disabled>Find USFS roads</button>
        <button type="button" data-road-find data-road-provider="blm" disabled>Find BLM roads</button>
        <button type="button" data-road-clear-candidates disabled>Clear reference roads</button>
    </div>
    <p class="mapped-area-editor-status" data-road-status role="status" aria-live="polite">Loading road editor…</p>
    <div id="road-editor-map" class="dispersed-road-map" aria-label="Road section map"></div>
    <noscript><p>Enable JavaScript to draw or import road sections.</p></noscript>
    <form method="post" action="<?= $e($action) ?>" data-road-form>
        <input type="hidden" name="csrf_token" value="<?= $e(community_csrf_token()) ?>">
        <input type="hidden" name="revision" value="<?= $e($record['revision']) ?>">
        <input type="hidden" name="sections" value="">
        <div class="mapped-area-editor-card">
            <label for="road-land-all"><strong>Land management for all road sections</strong></label>
            <div class="dispersed-road-toolbar">
                <select id="road-land-all" data-road-land-all disabled>
                    <option value="">Choose land management</option>
                    <option value="blm">BLM land</option>
                    <option value="usfs">USFS land</option>
                    <option value="private_unknown">Private / not suitable for camping</option>
                    <option value="automatic">Use automatic land lookup only</option>
                </select>
                <button type="button" data-road-land-apply disabled>Apply to all sections</button>
            </div>
            <p>Use this if you know the land management. Known conflicting parcel data still takes priority. You can also set individual sections below.</p>
        </div>
        <div data-road-sections></div>
        <p>New or changed road geometry is checked against surface-management boundaries. You can record land management manually if automatic lookup is unavailable. Tap Edit on a section to name it, set high clearance or 4WD requirements, or manage its closure. Use Split here to change conditions partway along the road. Use the Place's seasons to close individual sections, or set a temporary or permanent closure. Line colors show scheduled road status only. An open road is not necessarily passable or legal for camping; check land management, camping status, and current conditions separately.</p>
        <button type="submit" class="is-primary" data-road-save disabled>Save road sections</button>
    </form>
    <script type="application/json" id="road-editor-data"><?= json_encode(['sections'=>$record['sections'],'sites'=>$sites,'today'=>$today,'place_closed'=>$placeClosed,'selected_section'=>$selectedSection,'seasons'=>$roadSeasons['seasons'],'current_season_id'=>$roadSeasons['current_id'],'active_season_ids'=>$roadSeasons['active_ids']??[],'place_open'=>$roadSeasons['place_open'],'place_facts'=>$roadPlaceFacts,'questions'=>$roadQuestions],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
    <?php endif; ?>
</section>
<?php if ($ready): ?>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="/js/dispersed-road-state.js?v=<?= (int)filemtime(__DIR__.'/js/dispersed-road-state.js') ?>"></script>
<script src="/js/place-road-editor.js?v=<?= (int)filemtime(__DIR__.'/js/place-road-editor.js') ?>"></script>
<?php endif; ?>
<?php require __DIR__.'/partials/footer.php'; ?>

