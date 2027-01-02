<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/nps.php';
require_once dirname(__DIR__).'/app/nps-place-combine.php';
require_once dirname(__DIR__).'/app/nps-place-catalog.php';

$adminUser=moderation_require_admin();
$adminPageTitle='Importer: NPS Campgrounds';
$adminPageEyebrow='Map Data';
$adminActiveNav='nps-importer';
$query=mb_substr(trim((string)($_GET['q'] ?? $_POST['q'] ?? '')),0,100);
$park=trim((string)($_GET['park'] ?? $_POST['park'] ?? ''));
$id=trim((string)($_GET['id'] ?? $_POST['id'] ?? ''));
$page=max(1,min(10000,(int)($_GET['page'] ?? $_POST['page'] ?? 1)));
$stateFilter=strtoupper(trim((string)($_GET['state']??$_POST['state']??'')));
$states=llama_nps_catalog_states();
if($stateFilter!==''&&$stateFilter!=='UNKNOWN'&&!isset($states[$stateFilter]))$stateFilter='';
$error=''; $notice=''; $plan=null; $rows=[]; $total=0;$pages=1;$catalogTotal=0;$result=null;
$catalogUrl=static fn(int $p)=>'/nps-place-import.php?'.http_build_query(['state'=>$stateFilter,'q'=>$query,'page'=>$p]);
$actor=(int)$adminUser['id'];
$comparison=null;$selection=[];
$job=$_SESSION['nps_place_bulk_job'] ?? null;
if (!is_array($job) || ($job['actor']??null)!==$actor) $job=null;
try {
    $cache=nps_db(); $db=db();
    if (($_SERVER['REQUEST_METHOD'] ?? '')==='POST') {
        $action=(string)($_POST['action'] ?? '');
        if (!in_array($action,['import','import_photos','enrich','attach','bulk_start','bulk_clear','compare','combine'],true) || !moderation_verify_csrf((string)($_POST['csrf_token'] ?? '')))
            throw new InvalidArgumentException('Session expired. Reload before importing.');
        // Expected selection and confirmation errors are inline form validation.
        // Keep failures in database reads/publication on the normal logging path.
        $newJob=null;
        if ($action==='bulk_start' || $action==='compare' || $action==='combine') {
            $selection=(array)($_POST['selection']??[]);
            try {
                if ($action==='bulk_start') {
                    if (($_POST['bulk_confirm']??'')!=='1') throw new InvalidArgumentException('Confirm the selected bulk import.');
                    $newJob=llama_nps_bulk_new($selection,$actor);
                } else {
                    llama_nps_combine_selection($selection,$actor);
                }
            } catch (InvalidArgumentException $validation) {
                $error=$validation->getMessage();
                $action='';
            }
        }
        if ($action==='') {
            // No import or queue mutation; continue rendering the search results.
        } elseif ($action==='bulk_start' || $action==='bulk_clear') {
            if ($action==='bulk_start') {
                if ($job && $job['next']<count($job['items'])) throw new RuntimeException('Resume or clear the saved selection first.');
                $_SESSION['nps_place_bulk_job']=$newJob;
            } else unset($_SESSION['nps_place_bulk_job']);
            header('Location: /nps-place-import.php?'.http_build_query(['state'=>$stateFilter,'q'=>$query,'page'=>$page]),true,303);
            exit;
        }
        if ($action==='') {
            // Invalid selection was already reported above.
        } elseif ($action==='compare' || $action==='combine') {
            $selection=(array)($_POST['selection']??[]);
            if ($action==='compare') {
                $comparison=llama_nps_bulk_with_budget($cache,$db,static fn()=>llama_nps_combine_plan($cache,$db,$selection,$actor));
            } else {
                $result=llama_nps_combine_create($cache,$db,$selection,$actor,(string)($_POST['signature']??''),
                    (string)($_POST['combined_name']??''),(int)($_POST['primary']??-1),array_values((array)($_POST['scope']??[])),($_POST['same_property']??'')==='1',
                    (int)($_POST['target_place_id']??0),($_POST['replace_count']??'')==='1');
                $notice=($result['created']?'Combined Place imported. ':'Existing Place sources combined. ').(int)$result['core_fields_added'].' basic details, '.(int)$result['answers_added'].' answers, '.(int)$result['rates_added'].' rates, '.(int)$result['resources_added'].' Resources.'.($result['count_updated']?' Site total updated.':'');
            }
        } elseif ($action==='attach') {
            $result=llama_nps_import_attach($cache,$db,$park,$id,(int)($_POST['place_id']??0),$actor,(string)($_POST['signature']??''),($_POST['same_place']??'')==='1');
            $notice='NPS source attached to existing Place. Existing details preserved; fill missing facts below.';
        } elseif ($action==='import_photos' || $action==='enrich') {
            $result=llama_nps_import_linked_photos($cache,$db,$park,$id,(int)($adminUser['id'] ?? 0),(string)($_POST['signature'] ?? ''),$action==='enrich');
            $notice='Added '.(int)$result['photos_added'].' credited NPS photos and '.(int)$result['answers_added'].' Scout Report answers, '.(int)$result['rates_added'].' rates and '.(int)$result['seasons_added'].' operating seasons, '.(int)$result['resources_added'].' Resources. '.(int)$result['resources_held'].' Resource candidates held for review. Existing data preserved.';
        } else {
            $result=llama_nps_import_create($cache,$db,$park,$id,(int)($adminUser['id'] ?? 0),
                (string)($_POST['signature'] ?? ''),($_POST['distinct'] ?? '')==='1');
            $notice=$result['created'] ? 'Place imported from the existing NPS cache. '.(int)($result['photos_added'] ?? 0).' credited photos and '.(int)($result['answers_added'] ?? 0).' Scout Report answers, '.(int)($result['rates_added'] ?? 0).' rates and '.(int)($result['seasons_added'] ?? 0).' operating seasons and '.(int)($result['resources_added'] ?? 0).' Resources added. '.(int)($result['resources_held'] ?? 0).' Resource candidates held for review.' : 'Source is already linked; existing Place preserved.';
        }
    }
    if (!empty($result['osm_boundary'])) $notice.=' '.llama_osm_boundary_message($result['osm_boundary']);
    if ($id!=='') $plan=llama_nps_import_plan($cache,$db,$park,$id);
    if (!$plan&&!$comparison) {
        $catalog=llama_nps_catalog_browse($cache,$query,$stateFilter,$page);
        $rows=$catalog['rows'];$total=$catalog['total'];$pages=$catalog['pages'];$page=$catalog['page'];$catalogTotal=$catalog['catalog_total'];
    }
} catch (Throwable $e) {
    $error=$e instanceof PDOException ? 'The NPS cache or Place database could not be read or saved. Check the Admin Error Log.' : $e->getMessage();
    if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($e,'admin.nps.place-import');
}
require __DIR__.'/_header.php';
?>
<div class="nps-import-layout">
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Importer / National Park Service</p><h2>Import NPS campgrounds</h2></div></header>

    <div class="admin-user-form-actions">
        <a class="admin-button is-secondary" href="/nps.php">NPS source explorer</a>
        <a class="admin-button is-secondary" href="/nps-ridb-matches.php">Review source matches</a>
        <a class="admin-button is-secondary" href="/nps-place-fill.php">Enrich linked Places</a>
    </div>
    <?php if ($error!==''): ?><p role="alert" class="admin-user-notice is-error"><?= moderation_e($error) ?></p><?php endif; ?>
    <?php if ($notice!==''): ?><p role="status"><?= moderation_e($notice) ?> <a href="/place.php?id=<?= (int)$result['place_id'] ?>">Manage Place</a></p><?php endif; ?>
    <form method="get" action="/nps-place-import.php" class="admin-form nps-catalog-filters">
        <label>State <select name="state"><option value="">All states</option>
            <?php foreach($states as $code=>$name): ?><option value="<?= moderation_e($code) ?>" <?= $stateFilter===$code?'selected':'' ?>><?= moderation_e($name) ?></option><?php endforeach; ?>
            <option value="UNKNOWN" <?= $stateFilter==='UNKNOWN'?'selected':'' ?>>Unknown state</option>
        </select></label>
        <label>Campground name, park code or source ID <input name="q" type="search" maxlength="100" value="<?= moderation_e($query) ?>" placeholder="Optional search"></label>
        <button class="admin-button" type="submit">Apply filters</button>
        <?php if($stateFilter!==''||$query!==''): ?><a class="admin-button is-secondary" href="/nps-place-import.php">Clear</a><?php endif; ?>
    </form>
    <?php if($plan||$comparison): ?><p><a class="admin-button is-secondary" href="<?= moderation_e($catalogUrl($page)) ?>">Back to campgrounds</a></p><?php endif; ?>
</section>
<?php if ($job): ?>
<section class="admin-panel" data-nps-place-bulk data-endpoint="/nps-place-bulk-step.php" data-job="<?= moderation_e(json_encode($job,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
    <h2>Saved bulk import</h2>

    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
    <p role="status" data-bulk-message><?= (int)$job['next'] ?> / <?= count($job['items']) ?> processed</p>
    <progress data-bulk-progress max="<?= count($job['items']) ?>" value="<?= (int)$job['next'] ?>"></progress>
    <div class="admin-user-form-actions">
        <button type="button" class="admin-button" data-bulk-run <?= $job['next']>=count($job['items'])?'disabled':'' ?>>Run / resume</button>
        <button type="button" class="admin-button is-secondary" data-bulk-pause disabled>Pause</button>
        <form method="post" action="/nps-place-import.php" data-bulk-clear>
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="action" value="bulk_clear">
            <input type="hidden" name="q" value="<?= moderation_e($query) ?>"><input type="hidden" name="state" value="<?= moderation_e($stateFilter) ?>"><input type="hidden" name="page" value="<?= $page ?>">
            <button type="submit" class="admin-button is-secondary">Clear selection</button>
        </form>
    </div>
    <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Campground</th><th>Status</th><th>Result</th><th></th></tr></thead><tbody>
        <?php foreach ($job['items'] as $i=>$item): ?>
        <tr data-bulk-row="<?= $i ?>"><td><?= moderation_e($item['name']) ?></td><td data-bulk-status><?= moderation_e($item['status']) ?></td><td data-bulk-result><?= moderation_e($item['message']) ?></td>
            <td><a href="/nps-place-import.php?<?= moderation_e(http_build_query(['state'=>$stateFilter,'park'=>$item['park'],'id'=>$item['id'],'q'=>$query,'page'=>$page])) ?>">Inspect</a>
                <a data-bulk-place <?= $item['place_id']?'href="/place.php?id='.(int)$item['place_id'].'"':'hidden' ?>>Manage Place</a></td></tr>
        <?php endforeach; ?>
    </tbody></table></div>
</section>
<script defer src="https://llamascout.com/js/admin-nps-place-bulk.js"></script>
<?php endif; ?>
<?php if ($comparison): ?>
<section class="admin-panel nps-review">
    <h2>Compare &amp; Combine</h2>
    <form method="post" action="/nps-place-import.php" class="admin-form">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <input type="hidden" name="action" value="combine">
        <input type="hidden" name="signature" value="<?= moderation_e($comparison['signature']) ?>">
        <input type="hidden" name="q" value="<?= moderation_e($query) ?>"><input type="hidden" name="state" value="<?= moderation_e($stateFilter) ?>"><input type="hidden" name="page" value="<?= $page ?>">
        <?php foreach ($selection as $selected): ?><input type="hidden" name="selection[]" value="<?= moderation_e($selected) ?>"><?php endforeach; ?>
        <?php if ($comparison['targets']): $target=reset($comparison['targets']); ?>
            <input type="hidden" name="target_place_id" value="<?= (int)$target['id'] ?>">
            <h3>Existing Place: <a href="/place.php?id=<?= (int)$target['id'] ?>"><?= moderation_e($target['name']) ?></a></h3>
            <p>Current Site total: <?= moderation_e($target['site_total']===null?'Not provided':(string)$target['site_total']) ?></p>
            <?php if ($target['site_total_recorded']): ?>
                <label><input type="checkbox" name="replace_count" value="1"> Replace existing Site total with reconciled total</label>
            <?php endif; ?>
            <?php if ($target['existing_rates']): ?><p>Existing rates retained. <a href="/campsite-pricing.php?place_id=<?= (int)$target['id'] ?>">Review Rates &amp; Closures</a></p><?php endif; ?>
        <?php else: ?>
            <label>Place name <input name="combined_name" maxlength="160" required value="<?= moderation_e($comparison['plans'][0]['name']) ?>"></label>
        <?php endif; ?>
        <div class="admin-table-wrap"><table class="admin-table">
            <thead><tr><th>Primary</th><th>Source</th><th>Reported Site total</th><th>Available data</th><th>Scope</th></tr></thead>
            <tbody><?php foreach ($comparison['plans'] as $i=>$item): $raw=$item['source']['raw']; ?>
                <tr><td><input type="radio" name="primary" value="<?= $i ?>" <?= $i===0?'checked':'' ?> required></td>
                    <td><strong><?= moderation_e($item['name']) ?></strong>
                        <small><?= moderation_e((string)$item['fields']['places']['latitude'].', '.(string)$item['fields']['places']['longitude']) ?></small>
                        <a href="/nps-place-import.php?<?= moderation_e(http_build_query(['park'=>$item['source']['park_code'],'id'=>$item['source']['record_id']])) ?>" target="_blank" rel="noopener">Inspect</a></td>
                    <td><?= moderation_e((string)($raw['campsites']['totalSites']??'Not provided')) ?></td>
                    <td><?= !empty($item['fields']['places']['description'])?'Description; ':'' ?><?= count(llama_nps_report_candidates($raw)) ?> mapped answers; <?= count(llama_nps_fill_images($raw)) ?> eligible photos; <?= count(llama_nps_rate_plan($raw)['rows']) ?> mapped rates</td>
                    <td><select name="scope[]" required><option value="">Choose</option><option value="duplicate">Overlapping record</option><option value="tent_site">Separate tent section</option><option value="rv_site">Separate RV section</option></select></td></tr>
            <?php endforeach; ?></tbody></table></div>
        <p>Source totals are not individual Site records. This import does not create numbered Sites. Conflicting or incomplete totals, rates and rules may be held for review.</p>
        <?php if ($comparison['blockers']): ?>
            <?php foreach ($comparison['blockers'] as $blocker): ?><p role="alert"><?= moderation_e($blocker) ?></p><?php endforeach; ?>
            <?php foreach ($comparison['matches'] as $candidate): ?><p><a href="/place.php?id=<?= (int)$candidate['id'] ?>"><?= moderation_e($candidate['name']) ?></a></p><?php endforeach; ?>
        <?php else: ?>
            <label><input type="checkbox" name="same_property" value="1" required> Same property; I have reviewed the selected inventory scopes.</label>
            <button type="submit" class="admin-button"><?= $comparison['targets']?'Combine into Existing Place':'Combine &amp; Import Place' ?></button>
        <?php endif; ?>
    </form>
</section>
<?php endif; ?>
<?php if ($plan): ?>
<section class="admin-panel nps-review">
    <header class="admin-panel-header"><h2><?= moderation_e($plan['name'] ?? 'Unnamed campground') ?></h2><a class="admin-button is-secondary" href="<?= moderation_e($catalogUrl($page)) ?>">Back to campgrounds</a></header>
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
        <?php if (llama_nps_place_source_count($db,(int)$plan['linked']['id'])>1): ?><p>Combined Place. <a href="/place.php?id=<?= (int)$plan['linked']['id'] ?>">Manage Place</a></p><?php elseif (($plan['report_candidates'] || $plan['rate_plan']['rows'] || $plan['season_candidate'] || ($plan['resource_preview']['ready'] && $plan['resource_preview']['candidates']) || ($plan['photo_storage_ready'] && $plan['photos'])) && in_array($plan['linked']['status'],['active','featured'],true)): ?>
            <form method="post" action="/nps-place-import.php">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="action" value="enrich">
                <input type="hidden" name="park" value="<?= moderation_e($park) ?>">
                <input type="hidden" name="id" value="<?= moderation_e($id) ?>">
                <input type="hidden" name="q" value="<?= moderation_e($query) ?>"><input type="hidden" name="state" value="<?= moderation_e($stateFilter) ?>"><input type="hidden" name="page" value="<?= $page ?>">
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
        <?php if (!$plan['blockers'] && $plan['candidates']): ?>
            <form method="post" action="/nps-place-import.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="action" value="attach">
                <input type="hidden" name="park" value="<?= moderation_e($park) ?>">
                <input type="hidden" name="id" value="<?= moderation_e($id) ?>">
                <input type="hidden" name="q" value="<?= moderation_e($query) ?>"><input type="hidden" name="state" value="<?= moderation_e($stateFilter) ?>"><input type="hidden" name="page" value="<?= $page ?>">
                <input type="hidden" name="signature" value="<?= moderation_e($plan['signature']) ?>">
                <label>Match existing Place
                    <select name="place_id" required><option value="">Choose existing Place</option>
                        <?php foreach ($plan['candidates'] as $candidate): if (!in_array($candidate['status'],['active','featured'],true) || !in_array($candidate['type'],['developed-campground','rv-park-resort','dispersed-camping'],true)) continue; ?>
                            <option value="<?= (int)$candidate['id'] ?>"><?= moderation_e($candidate['name'].' (#'.$candidate['id'].')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label><input type="checkbox" name="same_place" value="1" required> I verified this is the same physical campground.</label>
                <button class="admin-button" type="submit">Attach NPS source to existing Place</button>
            </form>
        <?php endif; ?>
        <?php if ($plan['blockers']): ?>
            <ul><?php foreach ($plan['blockers'] as $blocker): ?><li><?= moderation_e($blocker) ?></li><?php endforeach; ?></ul>
        <?php else: ?>
            <form method="post" action="/nps-place-import.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="action" value="import">
                <input type="hidden" name="park" value="<?= moderation_e($park) ?>">
                <input type="hidden" name="id" value="<?= moderation_e($id) ?>">
                <input type="hidden" name="q" value="<?= moderation_e($query) ?>"><input type="hidden" name="state" value="<?= moderation_e($stateFilter) ?>"><input type="hidden" name="page" value="<?= $page ?>">
                <input type="hidden" name="signature" value="<?= moderation_e($plan['signature']) ?>">
                <label><input type="checkbox" name="distinct" value="1" required> I verified this is a distinct campground, not an existing Place.</label>
                <button class="admin-button" type="submit">Import Place</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php if(!$plan&&!$comparison): ?>
<section class="admin-panel nps-catalog-results">
    <header class="admin-panel-header"><h2>Cached campgrounds</h2></header>
    <p><?= number_format($total) ?> matching campground records · <?= number_format($catalogTotal) ?> cached · Page <?= $page ?> of <?= $pages ?> · 30 per page</p>
    <p><small>State uses the physical campground address when available. Park coverage is a fallback, not a verified campground location.</small></p>
    <?php if (!$rows): ?><p>No matching cached campgrounds.</p><?php else: ?>
    <form method="post" action="/nps-place-import.php" class="admin-form">
    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
    <!-- The selected submit button determines the action. -->
    <input type="hidden" name="q" value="<?= moderation_e($query) ?>"><input type="hidden" name="state" value="<?= moderation_e($stateFilter) ?>"><input type="hidden" name="page" value="<?= $page ?>">
    <div class="admin-table-wrap"><table class="admin-table">
        <thead><tr><th>Select</th><th>Campground</th><th>Park / state</th><th>Action</th></tr></thead>
        <tbody><?php foreach ($rows as $row): $rowSelection=json_encode([$row['park_code'],$row['record_id'],$row['source_hash'],$row['record_name']],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE); ?>
            <tr><td><input type="checkbox" name="selection[]" aria-label="<?= moderation_e('Select '.$row['record_name']) ?>" value="<?= moderation_e($rowSelection) ?>" <?= in_array($rowSelection,$selection,true)?'checked':'' ?>></td><td><?= moderation_e($row['record_name']) ?><br><small><?= moderation_e($row['record_id']) ?></small></td>
            <td><?= moderation_e(strtoupper($row['park_code'])) ?><?= $row['park_name']!==''?' · '.moderation_e($row['park_name']):'' ?><br><small><?= $row['states']?moderation_e(implode(', ',$row['states']).($row['basis']==='park'?' · park coverage':' · physical address')):'Unknown state' ?></small></td><td><a class="admin-button is-secondary" href="/nps-place-import.php?<?= moderation_e(http_build_query(['state'=>$stateFilter,'q'=>$query,'page'=>$page,'park'=>$row['park_code'],'id'=>$row['record_id']])) ?>">Inspect</a></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <button type="submit" name="action" value="compare" class="admin-button is-secondary" formnovalidate>Compare &amp; Combine</button>
    <label><input type="checkbox" name="bulk_confirm" value="1" required> Import selected new campgrounds; hold potential duplicates for review.</label>
    <button type="submit" name="action" value="bulk_start" class="admin-button" <?= $job && $job['next']<count($job['items'])?'disabled':'' ?>>Prepare selected bulk import</button>
    </form>
    <?php if($pages>1): ?><nav class="nps-catalog-pages" aria-label="Campground pages">
        <?php if($page>1): ?><a class="admin-button is-secondary" href="<?= moderation_e($catalogUrl($page-1)) ?>">Previous</a><?php endif; ?>
        <?php $numbers=array_values(array_unique(array_merge([1,$pages],range(max(1,$page-2),min($pages,$page+2)))));sort($numbers);$last=0;foreach($numbers as $num): ?>
            <?php if($last&&$num>$last+1): ?><span>…</span><?php endif; ?>
            <?php if($num===$page): ?><span class="admin-button is-primary" aria-current="page"><?= $num ?></span><?php else: ?><a class="admin-button is-secondary" href="<?= moderation_e($catalogUrl($num)) ?>"><?= $num ?></a><?php endif; ?><?php $last=$num; ?>
        <?php endforeach; ?>
        <?php if($page<$pages): ?><a class="admin-button is-secondary" href="<?= moderation_e($catalogUrl($page+1)) ?>">Next</a><?php endif; ?>
    </nav><?php endif; ?>
    <?php endif; ?>
</section>
<?php elseif($plan||$comparison): ?><p><a class="admin-button is-secondary" href="<?= moderation_e($catalogUrl($page)) ?>">Back to campgrounds</a></p><?php endif; ?>
</div>
<?php require __DIR__.'/_footer.php'; ?>
