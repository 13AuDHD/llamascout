<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/osm-resource-browser.php';
require_once dirname(__DIR__) . '/app/osm-resource-publication.php';
require_once dirname(__DIR__) . '/app/osm-state-statistics.php';
require_once dirname(__DIR__) . '/app/osm-published-property-cleanup.php';
require_once dirname(__DIR__) . '/app/osm-resource-local.php';
require_once dirname(__DIR__) . '/app/osm-campground-catalog.php';
require_once dirname(__DIR__) . '/app/osm-place-boundary.php';
require_once dirname(__DIR__) . '/app/resource-reconcile-jobs.php';

$adminUser = moderation_require_admin();
$adminPageTitle = 'Resources';
$adminPageEyebrow = 'Map Data';
$adminActiveNav = 'resource-map-data';
$db = db();
$ready = llama_osm_resource_ready($db);
$browserReady = $ready && llama_osm_resource_browser_ready($db);
$autoRun = false;
$catalogReady=llama_osm_campground_catalog_ready($db);
$fullQueueReady=$ready && $catalogReady && llama_osm_resource_full_queue_ready($db);
$catalogInventory=$catalogReady?llama_osm_campground_catalog_inventory($db):[];
$fullWorkerStatus=llama_osm_local_worker_status();
$fullWorkerAvailable=llama_osm_resource_worker_available($fullWorkerStatus);
$publicationReady = $ready && llama_osm_publication_ready($db);
$reviewReady=$publicationReady && llama_osm_publication_review_ready($db);
$states=llama_osm_resource_states();
$region=(string)($_GET['region'] ?? $_POST['publication_region'] ?? $_GET['publication_region'] ?? 'colorado');
if (!isset($states[$region])) $region='colorado';
$publicationRegion=$region;
$publicationRegions=$states;
$stateUrl='/resource-map-data.php?region='.rawurlencode($region);
$view=(string)($_GET['view']??'');
$actionView=match((string)($_POST['action']??'')) {
    'reconcile'=>'reconcile-review',
    'preview_publication','publish_resources'=>'publication',
    'preview_published_property','archive_published_property','archive_published_selected','archive_published_resource','archive_property_review','decide_review'=>'cleanup',
    'recover_boundary_baseline'=>'diagnostics',
    default=>'',
};
if ($actionView!=='') $view=$actionView;
if (!in_array($view,['','queue','cleanup','reconcile','reconcile-review','addresses','inventory','publication','source','diagnostics'],true)) $view='';
$cleanupSection=(string)($_GET['cleanup_section']??'all');
if (!in_array($cleanupSection,['all','published','water-trash','held'],true)) $cleanupSection='all';
if ($view==='cleanup' && ($_SERVER['REQUEST_METHOD']??'')==='POST') {
    $cleanupSection=match((string)($_POST['action']??'')){
        'preview_published_property','archive_published_property','archive_published_selected','archive_published_resource'=>'published',
        'archive_property_review','decide_review'=>'held',
        default=>$cleanupSection,
    };
}
$showPublished=$view==='cleanup'&&in_array($cleanupSection,['all','published'],true);
$showWaterTrash=$view==='cleanup'&&in_array($cleanupSection,['all','water-trash'],true);
$showHeld=$view==='cleanup'&&in_array($cleanupSection,['all','held'],true);
$publicationCategory = (string)($_POST['publication_category'] ?? $_GET['publication_category'] ?? $_GET['category'] ?? '');
if (!isset(llama_osm_publication_categories()[$publicationCategory])) $publicationCategory = '';
$notice = '';
$error = '';
$stateJob=null;
if ($ready) {
    $jobQuery=$db->prepare('SELECT * FROM osm_resource_import_jobs WHERE region=?');
    $jobQuery->execute([$region]); $stateJob=$jobQuery->fetch(PDO::FETCH_ASSOC) ?: null;
}
if ($view==='reconcile-review') require __DIR__.'/_state-reconciliation-controller.php';
$publishedPropertyReady=$publicationReady && $showPublished && llama_osm_published_property_ready($db);
$publishedPropertyPreview=null;
$previewProperty='';
if ($ready && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action']??'')!=='reconcile') {
    try {
        if (!moderation_verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
            throw new InvalidArgumentException('Session expired. Reload this page.');
        }
        $action = (string)($_POST['action'] ?? '');
        if ($action==='recover_boundary_baseline') {
            $notice=llama_osm_boundary_recover_baseline($db,(int)($_POST['feature_id']??0));
        } elseif ($action==='full_selected') {
            if (!$fullQueueReady) throw new RuntimeException('Run the campground catalog and full queue SQL migrations first.');
            $current=$stateJob;
            $upgrade=($current['status']??'')==='queued' && ($current['import_mode']??'')!=='full';
            $queued=llama_osm_resource_queue($db,[$region],false,true,(int)$adminUser['id'],false,$upgrade);
            $notice=$queued?'Full state import queued for the server worker.':'Existing active job retained.';
            $autoRun=true;
        } elseif ($action === 'preview_publication') {
            // Preview changes filters only; it never queues or publishes anything.
        } elseif ($action === 'preview_published_property' || $action === 'archive_published_property' || $action === 'archive_published_selected' || $action === 'archive_published_resource') {
            if (!$publishedPropertyReady) throw new RuntimeException('Resource cleanup protection tables are unavailable.');
            $previewProperty=(string)($_POST['property_id']??'');
            if ($action==='archive_published_resource') {
                $publishedPropertyPreview=llama_osm_published_property_archive_one($db,$region,$previewProperty,(int)($_POST['resource_id']??0),(int)($adminUser['id']??0));
                $notice='Resource archived. You can restore it from Archived Resources.';
            } elseif ($action==='archive_published_selected') {
                $selection=$_POST['selected_resource_ids']??[];
                if (!is_array($selection)) throw new InvalidArgumentException('Select Resources from this property preview.');
                $count=llama_osm_published_property_archive($db,$region,$previewProperty,(string)($_POST['preview_token']??''),(int)($adminUser['id']??0),$selection);
                $publishedPropertyPreview=llama_osm_published_property_preview($db,$region,$previewProperty);
                $notice=number_format($count).' selected Resources archived. You can restore them from Archived Resources.';
            } elseif ($action==='archive_published_property') {
                $count=llama_osm_published_property_archive($db,$region,$previewProperty,(string)($_POST['preview_token']??''),(int)($adminUser['id']??0));
                $notice=number_format($count).' published Resources archived. Protected records were left active.';
            } else {
                $publishedPropertyPreview=llama_osm_published_property_preview($db,$region,$previewProperty);
            }
        } elseif ($action === 'archive_property_review') {
            if (!$reviewReady) throw new RuntimeException('Run 20261213_osm_review_archive.sql first.');
            $total=llama_osm_property_review_archive($db,$region,(string)($_POST['property_id']??''),(int)($_POST['expected_count']??0),(int)($adminUser['id']??0));
            $notice=number_format($total).' unpublished source fixtures archived. No existing Resources changed.';
        } elseif ($action === 'decide_review') {
            if (!$reviewReady) throw new RuntimeException('Run 20261213_osm_review_archive.sql first.');
            $result=llama_osm_publication_review_decide($db,(string)($_POST['review_identity'] ?? ''),(string)($_POST['review_decision'] ?? ''),(int)($adminUser['id'] ?? 0));
            $notice=$result['disposition']==='published'?'Resource added successfully. It is eligible for address repair.':'Source archived. It will not be offered for publication again.';
        } elseif ($action === 'publish_resources') {
            if (!$publicationReady) throw new RuntimeException('Run the Resource publication SQL migration first.');
            $result = llama_osm_publication_publish($db,$publicationRegion,$publicationCategory,
                (array)($_POST['candidate_ids'] ?? []),(int)($adminUser['id'] ?? 0));
            $notice = $result['published'].' Resources published; '.$result['review'].' held for duplicate or Facility review.';
        } else {
        if (!in_array($action,['selected','restart'],true)) throw new InvalidArgumentException('Choose an import action.');
        if (!$browserReady) throw new RuntimeException('Run the browser import SQL migration first.');
        $current=$stateJob;
        $mode=llama_osm_resource_preferred_mode($fullQueueReady,$fullWorkerAvailable,$current);
        $upgrade=($current['status']??'')==='queued' && ($current['import_mode']??'')!==$mode;
        $savedProcessing=($current['status']??'')==='complete' && llama_osm_processing_ready($db)
            ?llama_osm_processing_status($db,$region):null;
        $resumeProcessing=$action==='selected' && ($current['status']??'')==='complete'
            && llama_osm_processing_ready($db) && ($savedProcessing['phase']??'')!=='complete';
        if ($resumeProcessing && ($current['import_mode']??'')==='full') {
            if (!llama_osm_resource_requester_ready($db)) throw new RuntimeException('Run 20261215_osm_import_requester.sql to authorize saved processing.');
            $db->prepare("UPDATE osm_resource_import_jobs SET requested_by=? WHERE region=? AND batch_id=? AND (requested_by IS NULL OR requested_by=0)")
                ->execute([(int)$adminUser['id'],$region,$current['batch_id']]);
        }
        $queued=$resumeProcessing?[]:llama_osm_resource_queue($db,[$region],$action==='restart',$mode==='full',(int)$adminUser['id'],$mode==='browser',$upgrade);
        $autoRun=true;
        $notice=$queued?($mode==='full'?'Full state import queued. Existing snapshots remain available during refresh.':'Browser point import queued. Existing snapshots remain available during refresh.')
            :($resumeProcessing?'Continuing saved processing. No download needed.':'Resuming the existing state import.');
        }
    } catch (PDOException $e) {
        llama_log_caught_exception($e,'admin.osm_resource_import');
        $error = 'The database could not complete this action. Existing committed data is unchanged.';
    } catch (InvalidArgumentException | RuntimeException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        llama_log_caught_exception($e,'admin.osm_resource_import');
        $error = 'The action could not be completed. Existing committed data is unchanged.';
    }
    $jobQuery->execute([$region]); $stateJob=$jobQuery->fetch(PDO::FETCH_ASSOC) ?: null;
}
$priorities = llama_osm_resource_priorities();
$category = (string)($_GET['category'] ?? $publicationCategory);
if ($category !== '' && !isset($priorities[$category])) $category = '';
$counts = [];
$candidates = [];
$inventoryTotal=0;$inventoryPages=1;$inventoryPage=max(1,min(100000,(int)($_GET['inventory_page']??1)));
$working=$ready?(int)$db->query("SELECT COUNT(*) FROM osm_resource_import_jobs WHERE status IN ('queued','importing')")->fetchColumn():0;
if ($ready && $view==='inventory') {
    $stmt = $db->prepare('SELECT service_type,COUNT(*) AS total FROM osm_nearest_services WHERE region=? GROUP BY service_type');
    $stmt->execute([$region]);
    $counts = array_column($stmt->fetchAll(PDO::FETCH_ASSOC),'total','service_type');
    $types = array_keys($priorities);
    $placeholders = implode(',',array_fill(0,count($types),'?'));
    $countParams=$category===''?[$region,...$types]:[$region,$category];
    $inventoryCountStmt=$db->prepare('SELECT COUNT(DISTINCT osm_type,osm_id) FROM osm_nearest_services WHERE region=? AND service_type IN ('.($category===''?$placeholders:'?').')');
    $inventoryCountStmt->execute($countParams);
    $inventoryTotal=(int)$inventoryCountStmt->fetchColumn();
    $inventoryPages=max(1,(int)ceil($inventoryTotal/50));
    $inventoryPage=min($inventoryPage,$inventoryPages);
    // A source identity is one candidate, even when several mapped services
    // belong to the same OSM feature. Do not automatically merge nearby
    // unrelated locations or create production Resource records.
    $query = 'SELECT osm_type,osm_id,MIN(name) AS name,MIN(latitude) AS latitude,MIN(longitude) AS longitude,
        GROUP_CONCAT(DISTINCT service_type ORDER BY service_type) AS services
        FROM osm_nearest_services WHERE region=? AND service_type IN (' . $placeholders . ')
        GROUP BY osm_type,osm_id';
    $params = [$region,...$types];
    if ($category !== '') {
        $query .= ' HAVING SUM(service_type=?)>0';
        $params[] = $category;
    }
    $query .= ' ORDER BY ' . ($category === '' ? "CASE
        WHEN SUM(service_type='potable_water')>0 THEN 1
        WHEN SUM(service_type='dump_station')>0 THEN 2
        WHEN SUM(service_type='shower')>0 THEN 3
        WHEN SUM(service_type='laundry')>0 THEN 4
        WHEN SUM(service_type='propane')>0 THEN 5
        WHEN SUM(service_type='toilet')>0 THEN 6
        WHEN SUM(service_type='trash')>0 THEN 7
        WHEN SUM(service_type='fuel')>0 THEN 8
        WHEN SUM(service_type='groceries')>0 THEN 9 ELSE 10 END, " : '') . 'name,osm_type,osm_id LIMIT 50 OFFSET '.(($inventoryPage-1)*50);
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
$stateSnapshot=$ready?llama_osm_state_snapshot($db,$region):null;
$hasSnapshot=!empty($stateSnapshot['snapshot_date']);
$preferredMode=llama_osm_resource_preferred_mode($fullQueueReady,$fullWorkerAvailable,$stateJob);
$serverJob=($stateJob['import_mode']??'')==='full' || (($stateJob['import_mode']??'')==='local' && ($stateJob['status']??'')==='importing');
$stateBoundary=$catalogInventory[$region] ?? null;
$processingReady=$browserReady && llama_osm_processing_ready($db);
$processing=$processingReady?llama_osm_processing_status($db,$region):null;
$publicationCounts=$publicationReady?llama_osm_state_publication_totals($db,$region):['published'=>null,'review'=>null,'archived'=>null,'missing'=>null];
$stateMetrics=$ready?llama_osm_state_metrics($db,$region,$stateSnapshot,$publicationCounts,$processing??[],$stateBoundary??[]):[];
$stateProgress=llama_osm_state_progress($stateJob,$processing,$processingReady);
$overview=$ready && in_array($view,['','queue'],true)?llama_osm_state_overview($db):null;

$publicationRows = $publicationReady && $view==='publication'
    ? llama_osm_publication_candidates($db,$publicationRegion,$publicationCategory) : [];
$reviewRows = [];
$propertyGroups=$publicationReady && $showHeld?llama_osm_property_review_groups($db,$region):[];
$publishedPropertySnapshot=$publishedPropertyReady && $showPublished?llama_osm_published_property_snapshot($db,$region):null;
$publishedPropertyGroups=$publishedPropertySnapshot?llama_osm_published_property_groups($db,$region):[];
$reviewPage=max(1,min(100000,(int)($_POST['review_page'] ?? $_GET['review_page'] ?? 1)));
$reviewTotal=0;
$reviewAllTotal=0;
$reviewFilters=[''=>'All held sources','campground'=>'Campground context or name','school'=>'Mapped schools and campuses','airport'=>'Mapped airports','mall'=>'Mapped malls','stadium'=>'Mapped stadiums','indoor'=>'Indoor fixture — venue unknown'];
$reviewFilter=(string)($_POST['review_filter']??$_GET['review_filter']??'');
if (!isset($reviewFilters[$reviewFilter])) $reviewFilter='';
if ($publicationReady && $showHeld) {
    $reviewWhere=" FROM osm_resource_publications WHERE disposition='review' AND resource_id IS NULL".($publicationRegion==='held'?'':' AND region=?');
    $reviewParams=$publicationRegion==='held'?[]:[$publicationRegion];
    $reviewCount=$db->prepare('SELECT COUNT(*)'.$reviewWhere);
    $reviewCount->execute($reviewParams);$reviewAllTotal=(int)$reviewCount->fetchColumn();
    $kind=<<<'SQL'
COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(source_snapshot,'$."source_tags"."llama:context:kind"')),'null'),'')
SQL;
    if ($reviewFilter==='campground') {
        $reviewWhere.=" AND ($kind='campground' OR LOWER(JSON_UNQUOTE(JSON_EXTRACT(source_snapshot,'$.name'))) LIKE '%campground%')";
    } elseif ($reviewFilter==='school') {
        $reviewWhere.=" AND $kind IN ('school','campus')";
    } elseif (in_array($reviewFilter,['airport','mall','stadium'],true)) {
        $reviewWhere.=" AND $kind=?";$reviewParams[]=$reviewFilter;
    } elseif ($reviewFilter==='indoor') {
        $reviewWhere.=" AND $kind='' AND reason='Indoor or institutional fixture; review standalone usefulness.'";
    }
    $reviewCount=$db->prepare('SELECT COUNT(*)'.$reviewWhere);
    $reviewCount->execute($reviewParams);$reviewTotal=(int)$reviewCount->fetchColumn();
    $reviewPage=min($reviewPage,max(1,(int)ceil($reviewTotal/100)));
    $reviewStmt=$db->prepare('SELECT osm_type,osm_id,region,reason,source_snapshot'.$reviewWhere.' ORDER BY created_at DESC,osm_type,osm_id LIMIT 100 OFFSET '.(($reviewPage-1)*100));
    $reviewStmt->execute($reviewParams);
    $reviewRows=$reviewStmt->fetchAll(PDO::FETCH_ASSOC);
}
$stateMarkers=$ready?llama_reconcile_state_markers($db,$states):[];
$e = static fn($value)=>moderation_e((string)$value);
require __DIR__ . '/_header.php';
?>
<div class="resource-map-layout">
<?php $heldAction=in_array($_POST['action']??'',['decide_review','archive_property_review'],true); ?>
<?php if (!$heldAction && $notice !== ''): ?><p class="admin-panel" role="status"><?= $e($notice) ?></p><?php endif; ?>
<?php if (!$heldAction && $error !== ''): ?><p class="admin-panel" role="alert"><?= $e($error) ?></p><?php endif; ?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>OpenStreetMap reference data</p><h2>Resources</h2></div></header>
    <form method="get" action="/resource-map-data.php" class="resource-map-state-form" data-resource-state-form>
        <?php if ($view!==''): ?><input type="hidden" name="view" value="<?= $e($view) ?>"><?php endif; ?>
        <?php if($view==='cleanup'&&$cleanupSection!=='all'): ?><input type="hidden" name="cleanup_section" value="<?= $e($cleanupSection) ?>"><?php endif; ?>
        <label for="resource-state">State
        <select id="resource-state" name="region" data-resource-state>
            <?php foreach ($states as $slug=>$name):
                $marker=$stateMarkers[$slug]??null; ?>
                <option value="<?= $e($slug) ?>" data-state-name="<?= $e($name) ?>" data-state-address-repaired="<?= !empty($marker['address_repaired'])?'1':'0' ?>" <?= $slug===$region?'selected':'' ?>><?= $e($name.($marker?' — '.$marker['label']:'')) ?></option>
            <?php endforeach; ?>
        </select></label>
        <noscript><button class="admin-button">View state</button></noscript>
        <?php if ($stateMarkers): ?><p><small>✓ Reconciled; property checks may still be pending.</small></p><?php endif; ?>
    </form>
    <nav class="resource-map-tabs" aria-label="Resource views">
        <?php foreach([''=>'State overview','queue'=>'Import queue','inventory'=>'Source inventory','publication'=>'Manual publication','diagnostics'=>'Diagnostics'] as $key=>$label):
            $selected=$view===$key||($key==='diagnostics'&&$view==='source'); ?>
            <a class="admin-button<?= $selected?' is-primary':' is-secondary' ?>" href="<?= $e($stateUrl.($key!==''?'&view='.$key:'')) ?>"<?= $selected?' aria-current="page"':'' ?>><?= $e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if (!$ready): ?>
        <p>Run the primary database migrations 20261127_osm_resource_import.sql and 20261213_osm_address_tags.sql first.</p>
    <?php else: ?>
        <?php
        $activeJob=in_array($stateJob['status']??'',['queued','importing'],true);
        $unfinishedProcessing=($stateJob['status']??'')==='complete' && $processingReady && ($processing['phase']??'')!=='complete';
        $automatic=$serverJob && (int)($stateJob['requested_by']??0)>0 && ($activeJob||$unfinishedProcessing);
        $primaryLabel=$automatic?'Server worker scheduled':($serverJob && $unfinishedProcessing?'Authorize publishing':(($activeJob||$unfinishedProcessing)?'Resume':(($stateJob['status']??'')==='error'?'Retry import':($hasSnapshot?'Refresh state':'Import state'))));
        ?>
        <?php if ($view===''): ?>
        <form method="post" action="<?= $e($stateUrl) ?>" data-state-sync-form>
            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
            <button class="admin-button is-primary resource-map-primary" data-osm-resume name="action" value="selected" <?= $browserReady && !$automatic?'':'disabled' ?>><?= $e($primaryLabel) ?></button>
        </form>
        <?php $metricLabels=['source'=>'Imported sources','published'=>'Published Resources','reconciled'=>'Matched','updated'=>'Updated','archived'=>'Archived','held'=>'Awaiting review','boundaries'=>'Campground outlines','missing'=>'Missing published records']; ?>
        <div class="resource-map-metrics">
            <?php foreach ($metricLabels as $key=>$label): $value=$stateMetrics[$key]??null;
                if ($key==='missing' && !$value) continue; ?>
                <div class="resource-map-metric"><small><?= $e($label) ?></small><div data-state-metric="<?= $e($key) ?>"><?= $value===null?'Not yet':number_format((int)$value) ?></div></div>
            <?php endforeach; ?>
        </div>
        <p class="resource-map-snapshot">Source updated: <strong data-state-snapshot><?= $e($stateSnapshot['snapshot_date']??'Not imported') ?></strong></p>
        <p class="resource-map-snapshot"><small><?= $preferredMode==='full'?($fullWorkerAvailable?'Full import available.':'Waiting for full import worker.'):'Browser import with property identification; full campground outline import unavailable.' ?> Campground outlines: <span data-state-boundary-snapshot><?= $e($stateBoundary['snapshot_date']??'Not imported') ?></span>.</small></p>
        <?php if (!$browserReady): ?><p role="alert">Import setup is incomplete. <a href="<?= $e($stateUrl.'&view=diagnostics') ?>">Setup details</a></p>
        <?php else: ?>
            <div data-osm-import-controls data-server-job="<?= $serverJob?'1':'0' ?>" data-processing-ready="<?= $processingReady?'1':'0' ?>" data-region="<?= $e($region) ?>" data-auto-run="<?= $autoRun?'1':'0' ?>" data-csrf="<?= $e(moderation_csrf_token()) ?>">
                <p role="status" aria-live="polite" data-osm-status><?= $e($overview['rows'][$region]['stage'].' · '.$overview['rows'][$region]['detail']) ?></p>
                <progress style="width:100%" data-osm-progress max="100" <?= $stateProgress['percent']===null?'hidden':'value="'.(int)$stateProgress['percent'].'"' ?> aria-label="Import progress"></progress>
                <button type="button" class="admin-button" data-osm-pause hidden disabled><?= $serverJob?'Pause monitoring':'Pause' ?></button>
                <?php if (!$processingReady): ?><p>Automatic processing is not installed. <a href="<?= $e($stateUrl.'&view=diagnostics') ?>">Setup details</a></p><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php endif; ?>
        <nav class="resource-map-workflow" aria-label="State workflow">
            <a class="admin-button<?= in_array($view,['reconcile','reconcile-review'],true)?' is-primary':'' ?>" href="<?= $e($stateUrl.'&view=reconcile#state-reconciliation') ?>">Reconcile</a>
            <a class="admin-button<?= $view==='cleanup'?' is-primary':'' ?>" href="<?= $e($stateUrl.'&view=cleanup&cleanup_section=published#resource-cleanup') ?>">Review &amp; clean up</a>
            <a class="admin-button<?= $view==='addresses'?' is-primary':'' ?>" href="<?= $e($stateUrl.'&view=addresses#state-address-repair') ?>">Repair addresses</a>
        </nav>
        <?php if ($view==='diagnostics'): ?>
        <details id="state-job-history">
            <summary>Job status and import options</summary>
            <p>Browser imports refresh points only. Full imports require the server CLI worker and include mapped areas and campground outlines.</p>
            <p>Current job: <?= $e($stateJob['status']??'Not queued') ?> · <?= $e($stateJob['updated_at']??'') ?> (UTC)</p>
            <p><?= $working ?> state jobs queued or importing nationally. Other states are not processed by the selected-state Resume button.</p>
            <form method="post" action="<?= $e($stateUrl) ?>">
                <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                <button class="admin-button" name="action" value="restart" <?= $browserReady?'':'disabled' ?>>Restart selected job</button>
                <?php if ($preferredMode!=='full'): ?><button class="admin-button" name="action" value="full_selected" <?= $fullQueueReady?'':'disabled' ?>>Request full state import</button><?php endif; ?>
                <a class="admin-button" href="<?= $e($stateUrl) ?>">Refresh status</a>
            </form>
            <p>Restart supersedes the selected state's previous job. Full jobs wait for the configured server worker. Pausing monitoring does not stop a running server job.</p>
            <?php if (!llama_osm_resource_requester_ready($db)): ?><p>Run <code>20261215_osm_import_requester.sql</code> to let new full jobs publish automatically even with this page closed.</p><?php endif; ?>
            <?php if ($fullWorkerStatus): ?><p>Server worker last reported: <?= $e($fullWorkerStatus['state']) ?> · <?= $e($fullWorkerStatus['message']) ?> (<?= $e($fullWorkerStatus['at']) ?>)</p>
            <?php else: ?><p>Server worker has not reported a status.</p><?php endif; ?>
        </details>
        <details id="campground-boundaries">
            <summary>Campground boundaries</summary>
            <p><?= $stateBoundary?number_format((int)$stateBoundary['feature_count']):'No imported' ?> source outlines for <?= $e($states[$region]) ?>.</p>
            <p>Full imports populate this catalog and match mapped institutional properties to Resource points. Existing hand-drawn Place boundaries remain unchanged.</p>
            <?php if (!$catalogReady): ?><p>Run <code>20261213_osm_campground_boundaries.sql</code> first.</p><?php endif; ?>
            <?php if (!$fullQueueReady): ?><p>Full imports require <code>20261213_osm_full_state_queue.sql</code> and the server worker.</p><?php endif; ?>
        </details>
        <p><a href="<?= $e($stateUrl.'&view=source#state-source-recovery') ?>">Legacy source recovery</a></p>
        <?php endif; ?>
    <?php endif; ?>
    <small><a href="https://www.openstreetmap.org/copyright">© OpenStreetMap contributors (ODbL)</a></small>
</section>
<?php if ($overview!==null): ?>
<section class="admin-panel" data-osm-overview data-region="<?= $e($region) ?>" data-csrf="<?= $e(moderation_csrf_token()) ?>">
    <header class="admin-panel-header"><div><p>Live status</p><h2>State import queue</h2></div><?php if($view!=='queue'): ?><a class="admin-button is-secondary" href="<?= $e($stateUrl.'&view=queue') ?>">View queue</a><?php endif; ?></header>
    <p data-overview-worker role="status"><?= $e($overview['active']?'Server working on '.$states[$overview['active']].': '.$overview['rows'][$overview['active']]['stage']:($overview['running']?'Server worker active; checking job':'No active server worker detected')) ?></p>
    <p data-overview-summary><?php foreach (['complete'=>'Complete','active'=>'Working','queued'=>'Waiting','attention'=>'Needs attention','idle'=>'Not queued'] as $key=>$label): ?><?= $e($label) ?>: <?= (int)$overview['summary'][$key] ?> · <?php endforeach; ?></p>
    <p<?= $view!=='queue'?' hidden':'' ?>><small data-overview-report><?= $e($overview['worker']['message']??'No worker report yet') ?> · <?= $e($overview['worker']['at']??'') ?></small></p>
    <p data-overview-warning role="status"><?= !$overview['processing_ready']?'Resource processing setup is incomplete; saved sources cannot publish automatically.':(!$overview['requester_ready']?'Publication authorization migration is missing.':'') ?></p>
    <p<?= $view!=='queue'?' hidden':'' ?>><small data-overview-updated>Last checked <?= $e($overview['checked_at']) ?>. Updates automatically; closing this page does not stop server imports.</small></p>
    <?php if ($view==='queue'): ?>
    <div class="admin-table-wrap resource-map-queue-table">
        <table class="admin-table">
            <thead><tr><th>State</th><th>Status</th><th>Published</th><th>Archived</th><th>Review</th><th>Outlines</th><th>Last change (UTC)</th></tr></thead>
            <tbody><?php foreach ($overview['rows'] as $slug=>$row): ?>
                <tr data-overview-row="<?= $e($slug) ?>" data-overview-group="<?= $e($row['group']??'idle') ?>">
                    <td><a href="/resource-map-data.php?region=<?= $e($slug) ?>"><?= $e($row['name']) ?></a></td>
                    <td><strong data-overview-stage><?= $e($row['stage']) ?></strong><br><small data-overview-detail><?= $e($row['detail']) ?></small></td>
                    <?php foreach (['published','archived','held','outlines'] as $key): ?><td data-overview-count="<?= $e($key) ?>"><?= $row[$key]===null?'—':number_format($row[$key]) ?></td><?php endforeach; ?>
                    <td data-overview-change title="<?= $e($row['updated']??'') ?>"><?= $e(!empty($row['updated'])?substr((string)$row['updated'],0,10):'—') ?></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($view==='diagnostics'): ?>
<details class="admin-panel" id="boundary-baselines">
    <summary>Boundary source provenance (nationwide)</summary>
    <header class="admin-panel-header"><div><p>OpenStreetMap source provenance</p></div>
        <a class="admin-button" href="https://llamascout.com/api/osm-boundary-baselines.php">Source download (public site)</a>
    </header>
    <?php if (!llama_osm_boundary_baselines_ready($db)): ?>
        <p>Run <code>20261213_osm_boundary_source_baselines.sql</code> before importing more OSM boundaries.</p>
    <?php else: $baselineRows=llama_osm_boundary_baseline_review($db);
        $needsReview=array_filter($baselineRows,static fn($row)=>empty($row['baseline_hash'])||$row['geometry_edited']==='true'||$row['geometry_edited']==='1');
    ?>
        <p><?= count($baselineRows) ?> active OSM-tagged boundaries · <?= count($needsReview) ?> need provenance or edit review.</p>
        <p>Recover source only when its current OSM geometry exactly matches the saved outline. Edited or changed outlines are not automatically released as source data. Independent hand-drawn boundaries are not included.</p>
        <?php if ($needsReview): ?>
            <div class="admin-table-wrap"><table class="admin-table">
                <thead><tr><th>Place</th><th>OSM source</th><th>Status</th><th>Action</th></tr></thead>
                <tbody><?php foreach (array_slice($needsReview,0,100) as $row): ?>
                    <tr><td><?= $e($row['name']) ?></td><td><?= $e($row['identity']) ?></td>
                        <td><?= empty($row['baseline_hash'])?'Source copy missing':'Geometry edited; review derivative obligations' ?></td>
                        <td><?php if (empty($row['baseline_hash'])): ?>
                            <form method="post" action="<?= $e($stateUrl) ?>#boundary-baselines">
                                <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                                <input type="hidden" name="feature_id" value="<?= (int)$row['id'] ?>">
                                <button class="admin-button" name="action" value="recover_boundary_baseline">Recover matching source</button>
                            </form>
                        <?php endif; ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php if (count($needsReview)>100): ?><p>Showing the first 100 review records.</p><?php endif; ?>
        <?php else: ?><p>No explicitly tagged active boundaries require review.</p><?php endif; ?>
    <?php endif; ?>
</details>
<?php endif; ?>
<?php if ($ready && in_array($view,['publication','cleanup'],true)): ?>
<section class="admin-panel" id="resource-publication">
    <header class="admin-panel-header"><div><p>OpenStreetMap</p><h2><?= $view==='cleanup'?'Review &amp; clean up':'Resource Publication' ?></h2></div></header>
    <?php if (!$publicationReady): ?>
        <p>Run <code>20261127_osm_resource_publication.sql</code> in the primary database to enable publication. Existing imports are preserved.</p>
    <?php else: ?>
        <?php if ($view==='publication'): ?>
        <p><strong><?= number_format((int)$publicationCounts['published']) ?> active Resources published in <?= $e($states[$region]) ?></strong> · <?= number_format((int)$publicationCounts['review']) ?> held for review.</p>
        <p>Standalone OSM drinking-water points and unspecified-access waste stay in reference data. Refresh source snapshots to discover mapped Water Fill, Bottle Refill and explicitly public waste disposal. Existing published Resources are unchanged.</p>
        <p>Publish up to 25 selected candidates at a time. Each source feature becomes one editable Resource with its mapped priority services. Existing Resources and Places are never overwritten. Previously published identities and archived Resources are not republished.</p>
        <form method="post" action="<?= $e($stateUrl) ?>#resource-publication" data-publication-preview>
            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
            <input type="hidden" name="action" value="preview_publication">
            <input type="hidden" name="publication_region" value="<?= $e($region) ?>">
            <label>Service <select name="publication_category"><option value="" <?= $publicationCategory===''?'selected':'' ?>>All publishable services</option>
                <?php foreach (llama_osm_publication_categories() as $key=>$type): ?>
                    <option value="<?= $e($key) ?>" <?= $publicationCategory===$key?'selected':'' ?>><?= $e($key==='potable_water'?'Potable water (attached to another service)':$priorities[$key]) ?></option>
                <?php endforeach; ?>
            </select></label>
            <button class="admin-button">Preview candidates</button>
        </form>
        <p>Showing <?= $e($publicationRegions[$publicationRegion]) ?> / <?= $e($priorities[$publicationCategory] ?? 'all publishable services') ?>.</p>
        <?php if ($publicationRows): ?>
        <form method="post" action="<?= $e($stateUrl) ?>#resource-publication">
            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
            <input type="hidden" name="publication_region" value="<?= $e($publicationRegion) ?>">
            <input type="hidden" name="publication_category" value="<?= $e($publicationCategory) ?>">
            <div class="admin-table-wrap"><table class="admin-table">
                <thead><tr><th>Publish</th><th>Source name</th><th>Services</th><th>Coordinates</th><th>Source</th></tr></thead>
                <tbody><?php foreach ($publicationRows as $row): $identity=$row['osm_type'].'/'.$row['osm_id']; ?>
                    <tr>
                        <td><input type="checkbox" checked name="candidate_ids[]" value="<?= $e($identity) ?>" aria-label="Publish <?= $e($row['name']) ?>"></td>
                        <td><?= $e($row['name']) ?></td>
                        <td><?= $e(implode(', ',array_map(static fn($type)=>$priorities[$type],$row['services']))) ?></td>
                        <td><?= $e($row['latitude']) ?>, <?= $e($row['longitude']) ?></td>
                        <td><a href="https://www.openstreetmap.org/<?= $e($identity) ?>" target="_blank" rel="noopener noreferrer">View source</a></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <button class="admin-button is-primary" name="action" value="publish_resources">Publish selected eligible Resources</button>
        </form>
        <?php else: ?>
            <p>No undecided candidates match <?= $e($publicationRegions[$publicationRegion]) ?> / <?= $e($priorities[$publicationCategory] ?? 'all publishable services') ?>.</p>
        <?php endif; ?>
        <?php if ($publicationRows): ?>
            <div data-resource-bulk-publication data-region="<?= $e($publicationRegion) ?>" data-category="<?= $e($publicationCategory) ?>" data-csrf="<?= $e(moderation_csrf_token()) ?>">
                <p>Publish all eligible candidates for this scope and service in batches of 25. Keep this page open; pause and resume without losing published records.</p>
                <button type="button" class="admin-button is-primary" data-publication-start>Publish all matching candidates</button>
                <button type="button" class="admin-button" data-publication-pause disabled>Pause publication</button>
                <p role="status" aria-live="polite" data-publication-status></p>
            </div>
        <?php endif; ?>
        <?php endif; ?>
        <?php if ($view==='cleanup'): ?>
        <nav id="resource-cleanup" class="resource-map-tabs" aria-label="Cleanup views">
            <?php foreach(['published'=>'Published by property','water-trash'=>'Water &amp; trash','held'=>'Held for review'] as $key=>$label): ?>
                <a class="admin-button<?= $cleanupSection===$key?' is-primary':' is-secondary' ?>" href="<?= $e($stateUrl.'&view=cleanup&cleanup_section='.$key.'#resource-cleanup') ?>"<?= $cleanupSection===$key?' aria-current="page"':'' ?>><?= $label ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($showPublished): ?>
        <h4 id="published-property-cleanup">Published Resources by property</h4>
        <p>Archive a whole unwanted property group from this list, or preview individual Resources first. All archives are reversible. The group action requires explicit confirmation, including any protected Resources.</p>
        <p data-property-group-status role="status" aria-live="polite"></p>
        <?php if (!$publishedPropertyReady): ?>
            <p>Resource cleanup protection tables are unavailable.</p>
        <?php elseif (!$publishedPropertySnapshot): ?>
            <p>Complete a state import with property checks. Browser imports now identify mapped properties before publication.</p>
        <?php elseif (!$publishedPropertyGroups): ?>
            <p>No active published fixtures with institutional property context in this completed snapshot. Run Reconcile to identify properties in older saved records.</p>
        <?php else: ?>
            <div class="admin-table-wrap"><table class="admin-table">
                <thead><tr><th>Property</th><th>Published fixtures</th><th>Action</th></tr></thead>
                <tbody><?php foreach ($publishedPropertyGroups as $group): ?>
                    <tr>
                        <td><a target="_blank" rel="noopener noreferrer" href="https://www.openstreetmap.org/<?= $e($group['property_id']) ?>"><?= $e($group['property_name']?:ucfirst((string)$group['property_kind']).' '.$group['property_id']) ?></a><br><small><?= $e(ucfirst((string)$group['property_kind'])) ?></small></td>
                        <td><?= number_format((int)$group['total']) ?></td>
                        <td><form method="post" action="<?= $e($stateUrl) ?>#published-property-preview">
                            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                            <input type="hidden" name="property_id" value="<?= $e($group['property_id']) ?>">
                            <button type="button" class="admin-button" data-property-group-archive hidden data-region="<?= $e($region) ?>" data-name="<?= $e($group['property_name']?:$group['property_id']) ?>">Archive group</button>
                            <button class="admin-button is-muted" name="action" value="preview_published_property">Preview cleanup</button>
                        </form></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>
        <div id="published-property-preview" data-property-id="<?= $e($previewProperty) ?>">
        <?php if (($_POST['action']??'')==='archive_published_resource' && $error!==''): ?><p role="alert"><?= $e($error) ?></p><?php endif; ?>
        <?php if ($publishedPropertyPreview!==null):
            $eligibleCount=count($publishedPropertyPreview['eligible']); ?>
            <h4>Cleanup preview: <?= $e($previewProperty) ?></h4>
            <?php if (in_array($_POST['action']??'',['archive_published_resource','archive_published_selected'],true) && $notice!==''): ?><p role="status"><?= $e($notice) ?></p><?php endif; ?>
            <p><strong><?= number_format($eligibleCount) ?> eligible for automatic cleanup</strong> · <?= number_format(count($publishedPropertyPreview['rows'])-$eligibleCount) ?> protected from automatic cleanup.</p>
            <?php if ($publishedPropertyPreview['rows']): ?>
            <form id="published-property-selection" method="post" action="<?= $e($stateUrl) ?>#published-property-preview" data-published-property-selected>
                <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                <input type="hidden" name="property_id" value="<?= $e($previewProperty) ?>">
                <input type="hidden" name="preview_token" value="<?= $e($publishedPropertyPreview['token']) ?>">
                <div class="admin-user-form-actions">
                    <button type="button" class="admin-button is-muted" data-property-select-all>Select all shown</button>
                    <button type="button" class="admin-button is-muted" data-property-clear>Clear selection</button>
                    <button class="admin-button" name="action" value="archive_published_selected" data-property-archive-selected>Archive selected</button>
                </div>
                <small data-property-selection-count role="status">0 selected. Protected records require explicit selection.</small>
            </form>
            <?php endif; ?>
            <div class="admin-table-wrap"><table class="admin-table">
                <thead><tr><th>Select</th><th>Resource</th><th>Proposed action</th><th>Action</th></tr></thead>
                <tbody><?php foreach ($publishedPropertyPreview['rows'] as $row): ?>
                    <tr><td><input type="checkbox" name="selected_resource_ids[]" value="<?= (int)$row['id'] ?>" form="published-property-selection" data-property-resource-select data-protected="<?= $row['reason']!==''?'1':'0' ?>" aria-label="Select <?= $e($row['name']) ?>"></td><td><a href="/resources.php?id=<?= (int)$row['id'] ?>"><?= $e($row['name']) ?></a></td><td><?= $row['reason']===''?'Archive':$e('Preserve: '.$row['reason']) ?></td>
                        <td><form method="post" action="<?= $e($stateUrl) ?>#published-property-preview" onsubmit="return confirm('Archive this Resource? You can restore it from Archived Resources.');">
                            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                            <input type="hidden" name="property_id" value="<?= $e($previewProperty) ?>">
                            <input type="hidden" name="resource_id" value="<?= (int)$row['id'] ?>">
                            <button class="admin-button is-muted" name="action" value="archive_published_resource" aria-label="Archive <?= $e($row['name']) ?>">Archive</button>
                        </form></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php if ($eligibleCount): ?><form method="post" action="<?= $e($stateUrl) ?>#published-property-cleanup" data-published-property-archive>
                <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                <input type="hidden" name="property_id" value="<?= $e($previewProperty) ?>">
                <input type="hidden" name="preview_token" value="<?= $e($publishedPropertyPreview['token']) ?>">
                <button class="admin-button is-muted" name="action" value="archive_published_property">Archive <?= number_format($eligibleCount) ?> eligible Resources</button>
            </form><?php endif; ?>
        <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if ($showWaterTrash): ?>
        <h4>Imported water and trash cleanup</h4>
        <div data-osm-cleanup data-csrf="<?= $e(moderation_csrf_token()) ?>">
            <select data-cleanup-region hidden style="display:none" aria-hidden="true" tabindex="-1"><option value="<?= $e($region) ?>"><?= $e($states[$region]) ?></option></select>
            <label><input type="checkbox" data-cleanup-missing> Also archive untouched Resources missing from the refreshed source</label>
            <p>Use the main Import or Refresh controls above if a newer source snapshot is needed.</p>
            <button type="button" class="admin-button" data-cleanup-preview disabled>Preview cleanup</button>
            <button type="button" class="admin-button is-primary" data-cleanup-apply disabled>Apply cleanup</button>
            <button type="button" class="admin-button" data-cleanup-pause disabled>Pause</button>
            <p role="status" aria-live="polite" data-cleanup-status></p>
            <details data-cleanup-review hidden>
                <summary data-cleanup-review-summary>Preserved Resources</summary>
                <div data-cleanup-reasons></div>
                <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Resource</th><th>Reason</th></tr></thead>
                    <tbody data-cleanup-review-rows></tbody></table></div>
            </details>
        </div>
        <?php endif; ?>
        <?php if ($showHeld): ?>
        <section id="held-review">
            <h3>Held for review (<?= number_format($reviewAllTotal) ?>)</h3>
            <?php if ($heldAction && $notice !== ''): ?><p role="status"><?= $e($notice) ?></p><?php endif; ?>
            <?php if ($heldAction && $error !== ''): ?><p role="alert"><?= $e($error) ?></p><?php endif; ?>
            <p>Add distinct Resources even when another matching service is nearby, or archive an unwanted source so future imports skip it. Neither action changes an existing Resource. Exact source duplicates remain protected.</p>
            <?php if (!$reviewReady): ?><p>Run <code>20261213_osm_review_archive.sql</code> to enable review actions.</p><?php endif; ?>
            <?php if ($propertyGroups): ?>
                <h4>Grouped by mapped property</h4>
                <p>These fixtures were held because their mapped point falls inside the named property's outline. Archiving a group skips its unpublished sources in future imports; existing Resources are not changed.</p>
                <div class="admin-table-wrap"><table class="admin-table">
                    <thead><tr><th>Property</th><th>Held fixtures</th><th>Action</th></tr></thead>
                    <tbody><?php foreach ($propertyGroups as $group): ?>
                        <tr>
                            <td><a target="_blank" rel="noopener noreferrer" href="https://www.openstreetmap.org/<?= $e($group['property_id']) ?>"><?= $e($group['property_name']?:ucfirst((string)$group['property_kind']).' '.$group['property_id']) ?></a><br><small><?= $e(ucfirst((string)$group['property_kind'])) ?> · <?= $e($group['property_id']) ?></small></td>
                            <td><?= number_format((int)$group['total']) ?></td>
                            <td><?php if ($reviewReady): ?>
                                <form method="post" action="<?= $e($stateUrl) ?>#held-review" data-property-archive data-region="<?= $e($region) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                                    <input type="hidden" name="property_id" value="<?= $e($group['property_id']) ?>">
                                    <input type="hidden" name="expected_count" value="<?= (int)$group['total'] ?>">
                                    <button class="admin-button is-muted" name="action" value="archive_property_review">Archive group</button>
                                </form>
                            <?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
            <form method="get" action="/resource-map-data.php#held-review">
                <input type="hidden" name="region" value="<?= $e($region) ?>">
                <input type="hidden" name="view" value="cleanup"><input type="hidden" name="cleanup_section" value="held">
                <label>Filter held sources <select name="review_filter"><?php foreach ($reviewFilters as $key=>$label): ?>
                    <option value="<?= $e($key) ?>" <?= $reviewFilter===$key?'selected':'' ?>><?= $e($label) ?></option>
                <?php endforeach; ?></select></label>
                <button class="admin-button">Filter</button>
                <small><?= number_format($reviewTotal) ?> matching sources. A campground name is a hint, not confirmed containment.</small>
            </form>
            <?php if ($reviewRows): ?>
            <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Source</th><th>Reason</th><th>Action</th></tr></thead><tbody>
            <?php foreach ($reviewRows as $row): $baseline=json_decode($row['source_snapshot'],true); $identity=$row['osm_type'].'/'.$row['osm_id']; ?>
                <tr>
                    <td><a href="https://www.openstreetmap.org/<?= $e($row['osm_type']) ?>/<?= $e($row['osm_id']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($baseline['name'] ?? 'OSM feature') ?></a><br><small><?= $e(llama_osm_resource_states()[$row['region']] ?? $row['region']) ?><?php if (isset($baseline['latitude'],$baseline['longitude'])): ?> · <?= $e($baseline['latitude']) ?>, <?= $e($baseline['longitude']) ?><?php endif; ?></small></td>
                    <td><?= $e($row['reason']) ?>
                        <?php $sourceTags=is_array($baseline['source_tags']??null)?$baseline['source_tags']:[]; ?>
                        <?php if (!empty($sourceTags['llama:context:id'])): ?>
                            <br><small>Mapped property: <?= $e(($sourceTags['llama:context:name']??'')?:$sourceTags['llama:context:id']) ?> (<?= $e($sourceTags['llama:context:kind']??'unknown') ?>)</small>
                        <?php endif; ?>
                        <?php foreach (['operator'=>'Operator','official_name'=>'Official name','brand'=>'Brand','building'=>'Building','access'=>'Access','drinking_water'=>'Drinking water'] as $tag=>$label): ?>
                            <?php if (!empty($sourceTags[$tag])): ?><br><small><?= $e($label) ?>: <?= $e($sourceTags[$tag]) ?></small><?php endif; ?>
                        <?php endforeach; ?>
                    </td>
                    <td><?php if ($reviewReady): ?>
                        <form method="post" action="<?= $e($stateUrl) ?>#held-review" data-held-review data-region="<?= $e($row['region']) ?>">
                            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                            <input type="hidden" name="action" value="decide_review">
                            <input type="hidden" name="publication_region" value="<?= $e($publicationRegion) ?>">
                            <input type="hidden" name="publication_category" value="<?= $e($publicationCategory) ?>">
                            <input type="hidden" name="review_page" value="<?= $reviewPage ?>">
                            <input type="hidden" name="review_filter" value="<?= $e($reviewFilter) ?>">
                            <input type="hidden" name="review_identity" value="<?= $e($identity) ?>">
                            <button class="admin-button is-primary" name="review_decision" value="publish">Add Resource</button>
                            <button class="admin-button is-muted" name="review_decision" value="archive">Archive</button>
                        </form>
                        <?php if (($_POST['action']??'')==='decide_review' && ($_POST['review_identity']??'')===$identity && $error!==''): ?><p role="alert" class="admin-panel"><?= $e($error) ?></p><?php endif; ?>
                    <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <p>Showing <?= number_format(($reviewPage-1)*100+1) ?> to <?= number_format(min($reviewPage*100,$reviewTotal)) ?> of <?= number_format($reviewTotal) ?>.</p>
            <?php if ($reviewPage>1): ?><a class="admin-button" href="?view=cleanup&amp;cleanup_section=held&amp;publication_region=<?= $e(rawurlencode($publicationRegion)) ?>&amp;publication_category=<?= $e(rawurlencode($publicationCategory)) ?>&amp;review_filter=<?= $e(rawurlencode($reviewFilter)) ?>&amp;review_page=<?= $reviewPage-1 ?>#held-review">Previous</a><?php endif; ?>
            <?php if ($reviewPage*100<$reviewTotal): ?><a class="admin-button" href="?view=cleanup&amp;cleanup_section=held&amp;publication_region=<?= $e(rawurlencode($publicationRegion)) ?>&amp;publication_category=<?= $e(rawurlencode($publicationCategory)) ?>&amp;review_filter=<?= $e(rawurlencode($reviewFilter)) ?>&amp;review_page=<?= $reviewPage+1 ?>#held-review">Next</a><?php endif; ?>
            <?php else: ?><p>No held sources in this scope.</p><?php endif; ?>
        </section>
        <?php endif; ?>
        <?php endif; ?>
        <small><a href="https://www.openstreetmap.org/copyright">© OpenStreetMap contributors (ODbL)</a></small>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($ready && $view==='inventory'): ?>
<section class="admin-panel" id="resource-candidates">
    <header class="admin-panel-header"><div><p>Imported reference inventory</p><h2>Resource candidates</h2></div></header>
    <form method="get" action="/resource-map-data.php#resource-candidates" data-inventory-preview>
        <input type="hidden" name="region" value="<?= $e($region) ?>">
        <input type="hidden" name="view" value="inventory">
        <label>Service <select name="category"><option value="" <?= $category===''?'selected':'' ?>>All priority services</option><?php foreach ($priorities as $key=>$name): ?>
            <option value="<?= $e($key) ?>" <?= $key===$category?'selected':'' ?>><?= $e($name) ?> (<?= number_format((int)($counts[$key] ?? 0)) ?>)</option>
        <?php endforeach; ?></select></label>
        <button class="admin-button">View</button>
    </form>
    <p><a href="<?= $e($stateUrl.'&view=publication#resource-publication') ?>">Manually publish eligible sources</a></p>
    <p><?= number_format($inventoryTotal) ?> matching source features · Page <?= number_format($inventoryPage) ?> of <?= number_format($inventoryPages) ?> · 50 per page. Counts are mapped services, not verified Resources.</p>
    <div class="admin-table-wrap">
        <table class="admin-table"><thead><tr><th>Name</th><th>Services</th><th>Coordinates</th><th>Source</th></tr></thead><tbody>
        <?php foreach ($candidates as $candidate): ?>
            <tr><td><?= $e($candidate['name']) ?></td>
                <td><?= $e(implode(', ',array_map(static fn($type)=>$priorities[$type] ?? $type,explode(',',$candidate['services'])))) ?></td>
                <td><?= $e($candidate['latitude']) ?>, <?= $e($candidate['longitude']) ?></td>
                <td><a href="https://www.openstreetmap.org/<?= $e($candidate['osm_type']) ?>/<?= (int)$candidate['osm_id'] ?>" target="_blank" rel="noopener noreferrer">OSM <?= $e($candidate['osm_type']) ?> <?= (int)$candidate['osm_id'] ?></a></td></tr>
        <?php endforeach; ?>
        <?php if (!$candidates): ?><tr><td colspan="4">No matching reference candidates. Import or refresh this state first.</td></tr><?php endif; ?>
        </tbody></table>
    </div>
    <?php if ($inventoryPages>1): ?>
    <nav class="resource-map-pages" aria-label="Source inventory pages">
        <?php $inventoryUrl=static fn(int $p)=>$stateUrl.'&view=inventory&category='.rawurlencode($category).'&inventory_page='.$p.'#resource-candidates';
        $numbers=array_values(array_unique(array_merge([1,$inventoryPages],range(max(1,$inventoryPage-2),min($inventoryPages,$inventoryPage+2)))));sort($numbers);$last=0; ?>
        <?php if($inventoryPage>1): ?><a class="admin-button is-secondary" href="<?= $e($inventoryUrl($inventoryPage-1)) ?>">Previous</a><?php endif; ?>
        <?php foreach($numbers as $num): ?><?php if($last&&$num>$last+1): ?><span>…</span><?php endif; ?><?php if($num===$inventoryPage): ?><span class="admin-button is-primary" aria-current="page"><?= $num ?></span><?php else: ?><a class="admin-button is-secondary" href="<?= $e($inventoryUrl($num)) ?>"><?= $num ?></a><?php endif; ?><?php $last=$num; ?><?php endforeach; ?>
        <?php if($inventoryPage<$inventoryPages): ?><a class="admin-button is-secondary" href="<?= $e($inventoryUrl($inventoryPage+1)) ?>">Next</a><?php endif; ?>
    </nav>
    <?php endif; ?>
    <small><a href="https://www.openstreetmap.org/copyright">© OpenStreetMap contributors (ODbL)</a></small>
</section>
<?php endif; ?>
<?php if ($ready && $view==='reconcile') require __DIR__.'/_state-reconcile-run.php'; ?>
<?php if ($ready && $view==='reconcile-review') require __DIR__.'/_state-reconciliation.php'; ?>
<?php if ($ready && $view==='addresses') require __DIR__.'/_state-address-repair.php'; ?>
<?php if ($ready && $view==='source') require __DIR__.'/_state-source-recovery.php'; ?>
</div>
<script src="/js/admin-osm-resource-import.js?v=20270102-compact" defer></script>
<?php if ($publicationReady): ?>
<script src="/js/admin-osm-resource-publication.js?v=20261231-campground" defer></script>
<?php endif; ?>
<?php require __DIR__ . '/_footer.php'; ?>
