<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/osm-resource-browser.php';
require_once dirname(__DIR__) . '/app/osm-resource-publication.php';
require_once dirname(__DIR__) . '/app/osm-resource-local.php';
require_once dirname(__DIR__) . '/app/osm-campground-catalog.php';
require_once dirname(__DIR__) . '/app/osm-place-boundary.php';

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
$publicationReady = $ready && llama_osm_publication_ready($db);
$reviewReady=$publicationReady && llama_osm_publication_review_ready($db);
$selectedRegions=(array)($_POST['regions'] ?? []);
$selectedRegion=count($selectedRegions)===1 ? (string)reset($selectedRegions) : 'colorado';
$publicationRegion = (string)($_POST['publication_region'] ?? $_GET['publication_region'] ?? $_GET['region'] ?? $selectedRegion);
$publicationRegions=['held'=>'Previously held · nationwide']+llama_osm_resource_states();
if (!isset($publicationRegions[$publicationRegion])) $publicationRegion = 'colorado';
$publicationCategory = (string)($_POST['publication_category'] ?? $_GET['publication_category'] ?? $_GET['category'] ?? '');
if (!isset(llama_osm_publication_categories()[$publicationCategory])) $publicationCategory = '';
$notice = '';
$error = '';
$inventory = $ready ? llama_osm_resource_inventory($db) : [];
if ($ready && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        if (!moderation_verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
            throw new InvalidArgumentException('Session expired. Reload this page.');
        }
        $action = (string)($_POST['action'] ?? '');
        if ($action==='classify_boundary_origin') {
            $count=llama_boundary_origin_classify($db,(array)($_POST['boundary_tokens']??[]),(string)($_POST['boundary_origin']??''),(int)($adminUser['id']??0));
            $notice=$count.' boundary origin(s) recorded. No polygons changed or exported.';
        } elseif ($action==='recover_boundary_baseline') {
            $notice=llama_osm_boundary_recover_baseline($db,(int)($_POST['feature_id']??0));
        } elseif (in_array($action,['full_selected','full_missing'],true)) {
            if (!$fullQueueReady) throw new RuntimeException('Run the campground catalog and full queue SQL migrations first.');
            $regions=$action==='full_missing'
                ? array_keys(array_diff_key(llama_osm_resource_states(),$catalogInventory))
                : (array)($_POST['regions']??[]);
            if (!$regions && $action==='full_selected') throw new InvalidArgumentException('Select at least one state.');
            $queued=$regions?llama_osm_resource_queue($db,$regions,false,true):[];
            $notice=$queued?count($queued).' state(s) queued for the full server worker. Browser point imports will not consume these jobs.'
                : 'No additional full states queued. Existing active jobs were left untouched.';
            // No auto-run: a web request cannot start the full extractor.
        } elseif ($action === 'preview_publication') {
            // Preview changes filters only; it never queues or publishes anything.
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
        $regions = (array)($_POST['regions'] ?? []);
        if ($action === 'missing') {
            $regions = array_keys(array_filter($inventory,static fn($state)=>$state['snapshot'] === null));
        } elseif ($action === 'refresh') {
            $regions = array_keys(array_filter($inventory,static fn($state)=>$state['snapshot'] !== null));
        } elseif (!in_array($action,['selected','restart'],true)) {
            throw new InvalidArgumentException('Choose an import action.');
        }
        if (!$browserReady) throw new RuntimeException('Run the browser import SQL migration first.');
        if (!$regions && in_array($action,['selected','restart'],true)) throw new InvalidArgumentException('Select at least one state.');
        $queued = $regions ? llama_osm_resource_queue($db,$regions,$action === 'restart') : [];
        $autoRun = true;
        $notice = $queued ? count($queued) . ' state(s) queued. Existing snapshots remain available during refresh.'
            : 'No additional states to queue. Select a state for a selected-state action; existing queued or importing states were left untouched.';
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
    $inventory = llama_osm_resource_inventory($db);
}
$priorities = llama_osm_resource_priorities();
$region = (string)($_GET['region'] ?? $publicationRegion);
if (!isset(llama_osm_resource_states()[$region])) $region = 'colorado';
$category = (string)($_GET['category'] ?? $publicationCategory);
if ($category !== '' && !isset($priorities[$category])) $category = '';
$counts = [];
$candidates = [];
$imported = count(array_filter($inventory,static fn($state)=>$state['snapshot'] !== null));
$working = count(array_filter($inventory,static fn($state)=>in_array($state['job']['status'] ?? '',['queued','importing'],true)));
if ($ready) {
    $stmt = $db->prepare('SELECT service_type,COUNT(*) AS total FROM osm_nearest_services WHERE region=? GROUP BY service_type');
    $stmt->execute([$region]);
    $counts = array_column($stmt->fetchAll(PDO::FETCH_ASSOC),'total','service_type');
    // A source identity is one candidate, even when several mapped services
    // belong to the same OSM feature. Do not automatically merge nearby
    // unrelated locations or create production Resource records.
    $types = array_keys($priorities);
    $placeholders = implode(',',array_fill(0,count($types),'?'));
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
        WHEN SUM(service_type='groceries')>0 THEN 9 ELSE 10 END, " : '') . 'name,osm_type,osm_id LIMIT 100';
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
$publicationCounts = $publicationReady ? llama_osm_publication_counts($db) : ['published'=>0,'review'=>0];
$publicationRows = $publicationReady
    ? llama_osm_publication_candidates($db,$publicationRegion,$publicationCategory) : [];
$reviewRows = [];
$reviewPage=max(1,min(100000,(int)($_POST['review_page'] ?? $_GET['review_page'] ?? 1)));
$reviewTotal=0;
if ($publicationReady) {
    $reviewWhere=" FROM osm_resource_publications WHERE disposition='review' AND resource_id IS NULL".($publicationRegion==='held'?'':' AND region=?');
    $reviewParams=$publicationRegion==='held'?[]:[$publicationRegion];
    $reviewCount=$db->prepare('SELECT COUNT(*)'.$reviewWhere);
    $reviewCount->execute($reviewParams);$reviewTotal=(int)$reviewCount->fetchColumn();
    $reviewPage=min($reviewPage,max(1,(int)ceil($reviewTotal/50)));
    $reviewStmt=$db->prepare('SELECT osm_type,osm_id,region,reason,source_snapshot'.$reviewWhere.' ORDER BY created_at DESC,osm_type,osm_id LIMIT 50 OFFSET '.(($reviewPage-1)*50));
    $reviewStmt->execute($reviewParams);
    $reviewRows=$reviewStmt->fetchAll(PDO::FETCH_ASSOC);
}
$e = static fn($value)=>moderation_e((string)$value);
require __DIR__ . '/_header.php';
?>
<?php if ($notice !== ''): ?><p class="admin-panel" role="status"><?= $e($notice) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="admin-panel" role="alert"><?= $e($error) ?></p><?php endif; ?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>OpenStreetMap reference data</p><h2>State imports and refreshes</h2></div>
        <a class="admin-button" href="#campground-boundaries">Campground boundaries</a>
        <a class="admin-button" href="/resource-enrichment.php">Resource Enrichment</a>
        <a class="admin-button" href="/resource-map-data.php">Refresh status</a>
    </header>
    <?php if (!$ready): ?>
        <p>Run the primary database migrations 20261127_osm_resource_import.sql and 20261213_osm_address_tags.sql first. Existing imported regions will be retained.</p>
    <?php else: ?>
        <p><?= $imported ?> of <?= count($inventory) ?> regions imported. <?= $working ?> queued or importing. Existing Colorado and Oregon snapshots are recognized automatically.</p>
        <p>Keep this page open while imports run. The browser scans up to 8 MiB per request and saves up to 500 matching records in one SQL batch. Only one state is processed at a time. You can pause, leave, or resume without starting over. No cron or API key required.</p>
        <p>Shared-host mode imports mapped points. Previously imported mapped areas are retained; a future full server import will refresh both points and areas.</p>
        <?php if (!$browserReady): ?>
            <p role="alert"><strong>One SQL update required:</strong> run <code>20261127_osm_browser_import.sql</code> in the primary database and reload this page.</p>
        <?php else: ?>
            <div data-osm-import-controls data-auto-run="<?= $autoRun?'1':'0' ?>" data-csrf="<?= $e(moderation_csrf_token()) ?>">
                <button type="button" class="admin-button is-primary" data-osm-resume>Resume queued imports</button>
                <button type="button" class="admin-button" data-osm-pause disabled>Pause</button>
                <p role="status" aria-live="polite" data-osm-status>Ready. Select states or resume queued imports.</p>
                <progress data-osm-progress max="100" value="0" aria-label="Current state scan progress"></progress>
                <noscript>JavaScript is required to run the paced browser import.</noscript>
            </div>
        <?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
            <div class="admin-panel-header">
                <button class="admin-button is-primary" name="action" value="missing" <?= $browserReady?'':'disabled' ?>>Import all missing states</button>
                <button class="admin-button" name="action" value="refresh" <?= $browserReady?'':'disabled' ?>>Refresh imported states</button>
                <button class="admin-button" name="action" value="selected" <?= $browserReady?'':'disabled' ?>>Import / refresh selected</button>
                <button class="admin-button" name="action" value="restart" <?= $browserReady?'':'disabled' ?>>Restart selected jobs</button>
            </div>
            <p>Restart selected supersedes previous jobs for those states; use only for stuck or failed jobs.</p>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Select</th><th>State</th><th>Imported snapshot</th><th>Reference rows</th><th>Job status</th><th>Received</th><th>Updated (UTC)</th><th></th></tr></thead>
                    <tbody><?php foreach ($inventory as $slug=>$state): $job=$state['job']; $snapshot=$state['snapshot']; ?>
                        <tr data-osm-region="<?= $e($slug) ?>">
                            <td><input type="checkbox" name="regions[]" value="<?= $e($slug) ?>" aria-label="Select <?= $e($state['name']) ?>"></td>
                            <td><?= $e($state['name']) ?></td>
                            <td><?= $e($snapshot['snapshot_date'] ?? 'Not imported') ?></td>
                            <td><?= number_format((int)($snapshot['service_rows'] ?? 0)) ?></td>
                            <td data-osm-job-status><?= $e(ucfirst((string)($job['status'] ?? ($snapshot?'Imported':'Missing'))).(($job['import_mode']??'')==='full'?' (full worker)':'')) ?>
                                <?php if (!empty($job['message'])): ?><small><?= $e($job['message']) ?></small><?php endif; ?></td>
                            <td data-osm-received><?= $job ? number_format((int)$job['received_rows']) : '' ?></td>
                            <td><?= $e($job['updated_at'] ?? '') ?></td>
                            <td><a href="?region=<?= $e($slug) ?>&amp;category=<?= $e($category) ?>&amp;publication_region=<?= $e($slug) ?>&amp;publication_category=<?= $e($publicationCategory) ?>#resource-publication">View candidates</a></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table>
            </div>
        </form>
    <?php endif; ?>
</section>
<section class="admin-panel" id="campground-boundaries">
    <header class="admin-panel-header"><div><p>OpenStreetMap reference data</p><h2>Campground boundaries</h2></div>
        <a class="admin-button" href="/resource-map-data.php#campground-boundaries">Refresh status</a>
    </header>
    <?php if (!$catalogReady): ?>
        <p>Run <code>20261213_osm_campground_boundaries.sql</code> to enable the campground reference catalog.</p>
    <?php else: ?>
        <?php $coverage=array_intersect_key($catalogInventory,llama_osm_resource_states()); ?>
        <p><strong><?= number_format(count($coverage)) ?> of <?= count(llama_osm_resource_states()) ?> regions imported</strong> · <?= number_format(array_sum(array_column($coverage,'feature_count'))) ?> stored source outlines (state records; border features may occur twice).</p>
        <p>These are source polygons available for local Place matching, not published Places. A completed point-only Resource import does not populate this catalog. Previously saved Place boundaries are never changed by a refresh.</p>
        <?php if ($fullWorkerStatus): ?>
            <p>Full worker last reported: <?= $e(ucfirst($fullWorkerStatus['state'])) ?> · <?= $e($fullWorkerStatus['message']) ?> (<?= $e($fullWorkerStatus['at']) ?>). This is a recorded status, not a live worker check.</p>
        <?php else: ?>
            <p>Full worker has not reported a status. Full imports require the server CLI worker; they cannot run in this browser. Queued jobs wait until that worker is configured.</p>
        <?php endif; ?>
        <?php if (!$fullQueueReady): ?><p>Run <code>20261213_osm_full_state_queue.sql</code> (and the existing Resource import migrations if missing) to enable full-state queue controls.</p><?php endif; ?>
        <form method="post" action="/resource-map-data.php#campground-boundaries">
            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
            <div class="admin-panel-header">
                <button class="admin-button is-primary" name="action" value="full_selected" <?= $fullQueueReady?'':'disabled' ?>>Import / refresh selected states (full)</button>
                <button class="admin-button" name="action" value="full_missing" <?= $fullQueueReady?'':'disabled' ?>>Queue all missing boundary states</button>
            </div>
            <p>Full imports refresh Resources and campground outlines from the same state download. The server processes one state at a time. Existing queued/importing states are not restarted.</p>
            <div class="admin-table-wrap"><table class="admin-table">
                <thead><tr><th>Select</th><th>State</th><th>Boundary snapshot</th><th>Stored outlines</th><th>Full job status</th></tr></thead>
                <tbody><?php foreach (llama_osm_resource_states() as $slug=>$name):
                    $snapshot=$catalogInventory[$slug]??null;$job=$inventory[$slug]['job']??null;
                    $isFull=($job['import_mode']??'')==='full';
                ?>
                    <tr>
                        <td><input type="checkbox" name="regions[]" value="<?= $e($slug) ?>" aria-label="Select <?= $e($name) ?> for full import"></td>
                        <td><?= $e($name) ?></td>
                        <td><?= $e($snapshot['snapshot_date']??'Not imported') ?></td>
                        <td><?= $snapshot?number_format((int)$snapshot['feature_count']):'—' ?></td>
                        <td><?php if ($isFull): ?>
                            <?= $e(ucfirst((string)$job['status'])) ?>
                            <?php if (!empty($job['message'])): ?><small><?= $e($job['message']) ?></small><?php endif; ?>
                        <?php elseif (in_array($job['status']??'',['queued','importing'],true)): ?>Other state import active
                        <?php else: ?>Not queued<?php endif; ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
        </form>
        <small><a href="https://www.openstreetmap.org/copyright">© OpenStreetMap contributors (ODbL)</a></small>
    <?php endif; ?>
</section>
<section class="admin-panel" id="boundary-baselines">
    <header class="admin-panel-header"><div><p>OpenStreetMap source provenance</p><h2>Imported boundary sources</h2></div>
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
                            <form method="post" action="/resource-map-data.php#boundary-baselines">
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
</section>
<section class="admin-panel" id="boundary-origin-review">
    <header class="admin-panel-header"><div><p>Boundary source review</p><h2>Hand-drawn and other boundaries</h2></div></header>
    <?php
        $originOptions=llama_boundary_origin_options();
        $originFilter=(string)($_GET['boundary_origin_filter']??'unknown');
        if ($originFilter!=='all'&&!isset($originOptions[$originFilter])) $originFilter='unknown';
        $originAfter=max(0,(int)($_GET['boundary_after']??0));
        $originRows=llama_boundary_origin_rows($db,$originFilter,$originAfter);
        $originMore=count($originRows)>100;
        $originRows=array_slice($originRows,0,100);
    ?>
    <p>Classify only outlines whose origin you know. Select several at once if they came from the same source. Untagged outlines are unknown by default, not assumed to be independently mapped. This records provenance only; nothing is released or redrawn.</p>
    <form method="get" action="/resource-map-data.php#boundary-origin-review">
        <label>Show <select name="boundary_origin_filter">
            <option value="all" <?= $originFilter==='all'?'selected':'' ?>>All untagged boundaries</option>
            <?php foreach ($originOptions as $key=>$label): ?>
                <option value="<?= $e($key) ?>" <?= $originFilter===$key?'selected':'' ?>><?= $e($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <button class="admin-button" type="submit">Filter</button>
    </form>
    <?php if ($originRows): ?>
        <form method="post" action="/resource-map-data.php#boundary-origin-review" data-boundary-origin-form>
            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
            <div class="admin-panel-header">
                <label>Selected boundaries came from <select name="boundary_origin" required>
                    <option value="">Choose known source</option>
                    <?php foreach ($originOptions as $key=>$label): ?><option value="<?= $e($key) ?>"><?= $e($label) ?></option><?php endforeach; ?>
                </select></label>
                <button class="admin-button is-primary" name="action" value="classify_boundary_origin">Save selected origins</button>
            </div>
            <div class="admin-table-wrap"><table class="admin-table">
                <thead><tr><th><input type="checkbox" data-boundary-origin-all aria-label="Select all displayed boundaries"> Select</th><th>Place</th><th>Boundary</th><th>Recorded origin</th></tr></thead>
                <tbody><?php foreach ($originRows as $row): ?>
                    <tr>
                        <td><input type="checkbox" name="boundary_tokens[]" value="<?= $e($row['id'].':'.$row['geometry_hash']) ?>" aria-label="Select boundary for <?= $e($row['name']) ?>"></td>
                        <td><a href="/place.php?id=<?= (int)$row['place_id'] ?>"><?= $e($row['name']) ?></a></td>
                        <td><?= $e($row['label']??'') ?></td>
                        <td><?= $e($originOptions[$row['origin']]??$originOptions['unknown']) ?><?php if (in_array($row['needs_review'],['true','1'],true)): ?> · Edited; review again<?php endif; ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
        </form>
        <?php if ($originMore): ?><p><a class="admin-button" href="?boundary_origin_filter=<?= $e(rawurlencode($originFilter)) ?>&amp;boundary_after=<?= (int)end($originRows)['id'] ?>#boundary-origin-review">Next 100 boundaries</a></p><?php endif; ?>
    <?php else: ?><p>No matching boundaries on this page.</p><?php endif; ?>
    <?php if ($originAfter>0): ?><a href="?boundary_origin_filter=<?= $e(rawurlencode($originFilter)) ?>#boundary-origin-review">Return to first page</a><?php endif; ?>
</section>
<?php if ($ready): ?>
<section class="admin-panel" id="resource-publication">
    <header class="admin-panel-header"><div><p>OpenStreetMap</p><h2>Resource Publication</h2></div></header>
    <?php if (!$publicationReady): ?>
        <p>Run <code>20261127_osm_resource_publication.sql</code> in the primary database to enable publication. Existing imports are preserved.</p>
    <?php else: ?>
        <p><strong><?= number_format($publicationCounts['published']) ?> Resources published</strong> · <?= number_format($publicationCounts['review']) ?> held for review.</p>
        <p>Standalone OSM drinking-water points and unspecified-access waste stay in reference data. Refresh source snapshots to discover mapped Water Fill, Bottle Refill and explicitly public waste disposal. Existing published Resources are unchanged.</p>
        <p>Publish up to 25 selected candidates at a time. Each source feature becomes one editable Resource with its mapped priority services. Existing Resources and Places are never overwritten. Choose Previously held · nationwide to recheck old proximity holds against the current imported snapshots. Previously published identities and archived Resources are not republished.</p>
        <form method="post" action="/resource-map-data.php#resource-publication" data-publication-preview>
            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
            <input type="hidden" name="action" value="preview_publication">
            <label>Scope <select name="publication_region"><?php foreach ($publicationRegions as $slug=>$name): ?>
                <option value="<?= $e($slug) ?>" <?= $slug===$publicationRegion?'selected':'' ?>><?= $e($name) ?></option>
            <?php endforeach; ?></select></label>
            <label>Service <select name="publication_category"><option value="" <?= $publicationCategory===''?'selected':'' ?>>All publishable services</option>
                <?php foreach (llama_osm_publication_categories() as $key=>$type): ?>
                    <option value="<?= $e($key) ?>" <?= $publicationCategory===$key?'selected':'' ?>><?= $e($key==='potable_water'?'Potable water (attached to another service)':$priorities[$key]) ?></option>
                <?php endforeach; ?>
            </select></label>
            <button class="admin-button">Preview candidates</button>
        </form>
        <p>Showing <?= $e($publicationRegions[$publicationRegion]) ?> / <?= $e($priorities[$publicationCategory] ?? 'all publishable services') ?>.</p>
        <?php if ($publicationRows): ?>
        <form method="post" action="/resource-map-data.php#resource-publication">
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
        <h3>Imported water and trash cleanup</h3>
        <div data-osm-cleanup data-csrf="<?= $e(moderation_csrf_token()) ?>">
            <label>State <select data-cleanup-region><?php foreach (llama_osm_resource_states() as $slug=>$name): ?>
                <option value="<?= $e($slug) ?>" <?= $slug===$publicationRegion?'selected':'' ?>><?= $e($name) ?></option>
            <?php endforeach; ?></select></label>
            <label><input type="checkbox" data-cleanup-missing> Also archive untouched Resources missing from the refreshed source</label>
            <button type="button" class="admin-button" data-cleanup-refresh disabled>Refresh state</button>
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
        <section id="held-review">
            <h3>Held for review (<?= number_format($reviewTotal) ?>)</h3>
            <p>Add distinct Resources even when another matching service is nearby, or archive an unwanted source so future imports skip it. Neither action changes an existing Resource. Exact source duplicates remain protected.</p>
            <?php if (!$reviewReady): ?><p>Run <code>20261213_osm_review_archive.sql</code> to enable review actions.</p><?php endif; ?>
            <?php if ($reviewRows): ?>
            <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Source</th><th>Reason</th><th>Action</th></tr></thead><tbody>
            <?php foreach ($reviewRows as $row): $baseline=json_decode($row['source_snapshot'],true); $identity=$row['osm_type'].'/'.$row['osm_id']; ?>
                <tr>
                    <td><a href="https://www.openstreetmap.org/<?= $e($row['osm_type']) ?>/<?= $e($row['osm_id']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($baseline['name'] ?? 'OSM feature') ?></a><br><small><?= $e(llama_osm_resource_states()[$row['region']] ?? $row['region']) ?><?php if (isset($baseline['latitude'],$baseline['longitude'])): ?> · <?= $e($baseline['latitude']) ?>, <?= $e($baseline['longitude']) ?><?php endif; ?></small></td>
                    <td><?= $e($row['reason']) ?></td>
                    <td><?php if ($reviewReady): ?>
                        <form method="post" action="/resource-map-data.php#held-review" data-held-review>
                            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                            <input type="hidden" name="action" value="decide_review">
                            <input type="hidden" name="publication_region" value="<?= $e($publicationRegion) ?>">
                            <input type="hidden" name="publication_category" value="<?= $e($publicationCategory) ?>">
                            <input type="hidden" name="review_page" value="<?= $reviewPage ?>">
                            <input type="hidden" name="review_identity" value="<?= $e($identity) ?>">
                            <button class="admin-button is-primary" name="review_decision" value="publish">Add Resource</button>
                            <button class="admin-button is-muted" name="review_decision" value="archive">Archive</button>
                        </form>
                    <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <p>Showing <?= number_format(($reviewPage-1)*50+1) ?> to <?= number_format(min($reviewPage*50,$reviewTotal)) ?> of <?= number_format($reviewTotal) ?>.</p>
            <?php if ($reviewPage>1): ?><a class="admin-button" href="?publication_region=<?= $e(rawurlencode($publicationRegion)) ?>&amp;publication_category=<?= $e(rawurlencode($publicationCategory)) ?>&amp;review_page=<?= $reviewPage-1 ?>#held-review">Previous</a><?php endif; ?>
            <?php if ($reviewPage*50<$reviewTotal): ?><a class="admin-button" href="?publication_region=<?= $e(rawurlencode($publicationRegion)) ?>&amp;publication_category=<?= $e(rawurlencode($publicationCategory)) ?>&amp;review_page=<?= $reviewPage+1 ?>#held-review">Next</a><?php endif; ?>
            <?php else: ?><p>No held sources in this scope.</p><?php endif; ?>
        </section>
        <small><a href="https://www.openstreetmap.org/copyright">© OpenStreetMap contributors (ODbL)</a></small>
    <?php endif; ?>
</section>
<section class="admin-panel" id="resource-candidates">
    <header class="admin-panel-header"><div><p>Imported reference inventory</p><h2>Resource candidates</h2></div></header>
    <form method="get" action="/resource-map-data.php#resource-candidates" data-inventory-preview>
        <label>State <select name="region"><?php foreach (llama_osm_resource_states() as $slug=>$name): ?>
            <option value="<?= $e($slug) ?>" <?= $slug===$region?'selected':'' ?>><?= $e($name) ?></option>
        <?php endforeach; ?></select></label>
        <label>Service <select name="category"><option value="" <?= $category===''?'selected':'' ?>>All priority services</option><?php foreach ($priorities as $key=>$name): ?>
            <option value="<?= $e($key) ?>" <?= $key===$category?'selected':'' ?>><?= $e($name) ?> (<?= number_format((int)($counts[$key] ?? 0)) ?>)</option>
        <?php endforeach; ?></select></label>
        <button class="admin-button">View</button>
    </form>
    <p>First 100 source candidates, grouped by OpenStreetMap feature identity. Counts are mapped services, not verified Resources. Use Resource Publication above to publish eligible priority candidates.</p>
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
    <small><a href="https://www.openstreetmap.org/copyright">© OpenStreetMap contributors (ODbL)</a></small>
</section>
<?php endif; ?>
<?php if ($browserReady): ?>
<script src="/js/admin-osm-resource-import.js?v=20261127-2" defer></script>
<?php endif; ?>
<?php if ($publicationReady): ?>
<script src="/js/admin-osm-resource-publication.js?v=20261213-boundary-origin" defer></script>
<?php endif; ?>
<?php require __DIR__ . '/_footer.php'; ?>
