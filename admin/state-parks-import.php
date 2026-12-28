<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/state-park-source-import.php';
require_once dirname(__DIR__).'/app/state-park-official-details.php';
require_once dirname(__DIR__).'/app/universal-import-workspace.php';
require_once dirname(__DIR__).'/app/osm-resource-import.php';
$admin=moderation_require_admin();
$actor=(int)$admin['id'];
$adminPageTitle='State Parks Importer';
$adminPageEyebrow='Map Data';
$adminActiveNav='state-parks-importer';
$states=llama_osm_resource_states();
$sources=llama_state_park_sources();
$state=(string)($_POST['state']??$_GET['state']??'colorado');
if (!isset($states[$state])) $state='colorado';
$source=$sources[$state]??null;
$query=trim((string)($_POST['query']??''));
$results=[];$inspection=null;$error='';
$e=static fn($value)=>moderation_e((string)$value);
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    try {
        if (!moderation_verify_csrf((string)($_POST['csrf_token']??''))) throw new InvalidArgumentException('Session expired. Reload this page.');
        $action=(string)($_POST['action']??'');
        if ($action==='search') {
            $results=llama_state_park_search($state,$query);
        } elseif ($action==='inspect') {
            $park=(string)($_POST['park_id']??'');
            $inspection=llama_state_park_inspect($state,$park);
            if ($state==='colorado') {
                try {$inspection['official']=llama_state_park_cpw_official_details($inspection['name']);}
                catch (Throwable $e) {$inspection['warnings'][]='Official park-page facts unavailable. GIS source remains usable.';}
            }
            $_SESSION['state_park_import_review']=['actor'=>$actor,'state'=>$state,'expires'=>time()+1800,'inspection'=>$inspection];
        } elseif ($action==='review') {
            $saved=$_SESSION['state_park_import_review']??[];
            if (($saved['actor']??null)!==$actor || ($saved['state']??null)!==$state || ($saved['expires']??0)<time())
                throw new InvalidArgumentException('State Park review expired. Search again.');
            $inspection=$saved['inspection'];
            $reference=filter_var($_POST['reference']??null,FILTER_VALIDATE_INT);
            $offset=filter_var($_POST['offset']??0,FILTER_VALIDATE_INT);
            if ($reference===false || $reference< -1 || $offset===false) throw new InvalidArgumentException('Choose a Place reference and Site batch.');
            $preview=llama_state_park_preview($state,$inspection,$reference,$offset);
            $workspace=llama_import_workspace_load($_SESSION['universal_import_workspace']??null,$actor);
            $extra=llama_state_park_official_previews($inspection['name'],$inspection['official']??[]);
            if (!empty($inspection['official']['description'])) {
                foreach ($preview['rows'] as &$row) {
                    if (($row['kind']??'')==='place') $row['state_park_description']=$inspection['official']['description'];
                }
                unset($row);
                $preview['sha256']=hash('sha256',json_encode($preview['rows'],JSON_THROW_ON_ERROR));
            }
            // Replace only this adapter's previous review of the same park.
            // Do not discard other sources or any saved database records.
            foreach ($workspace['sources'] as $id=>$old) {
                if (($old['kind']??'')==='State park GIS' && ($old['label']??'')===$preview['label']) unset($workspace['sources'][$id]);
            }
            $savedWorkspace=llama_import_workspace_add($workspace,$preview);
            $workspace=$savedWorkspace['workspace'];
            foreach ($extra as $factSource) {
                foreach ($workspace['sources'] as $id=>$old) {
                    if (($old['kind']??'')==='State park official facts' && ($old['label']??'')===$factSource['label']) unset($workspace['sources'][$id]);
                }
                $workspace=llama_import_workspace_add($workspace,$factSource)['workspace'];
            }
            $workspace['focus_name']=$inspection['name'];
            $_SESSION['universal_import_workspace']=$workspace;
            header('Location: /universal-import.php?'.http_build_query(['focus_name'=>$inspection['name'],'focus_type'=>'camping-area','focus_url'=>$preview['label']],'','&',PHP_QUERY_RFC3986));
            exit;
        } else throw new InvalidArgumentException('Choose a State Park action.');
    } catch (Throwable $t) {
        $error=$t instanceof InvalidArgumentException || $t instanceof RuntimeException ? $t->getMessage() : 'State Park source unavailable. Please try again.';
        if (function_exists('llama_log_caught_exception')) llama_log_caught_exception($t,'admin.state_park_import');
    }
}
require __DIR__.'/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Official state sources</p><h2>State Parks Importer</h2></div></header>
    <?php if ($error!==''): ?><p class="admin-user-notice is-error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <form method="get" action="/state-parks-import.php" class="admin-form">
        <label for="state-park-state">State</label>
        <select id="state-park-state" name="state" onchange="this.form.submit()">
            <?php foreach ($states as $slug=>$name): ?>
                <option value="<?= $e($slug) ?>" <?= $state===$slug?'selected':'' ?>><?= $e($name.(isset($sources[$slug])?'':' — source not connected')) ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button class="admin-button">Choose state</button></noscript>
    </form>
    <?php if (!$source): ?>
        <p>No verified automatic source is connected for <?= $e($states[$state]) ?> yet.</p>
        <?php if ($state==='arizona'): ?><a class="admin-button is-muted" href="/state-park-probe.php">Arizona source diagnostic</a><?php endif; ?>
        <a class="admin-button" href="/universal-import.php">Use an official website or map</a>
    <?php else: ?>
        <p><?= $e($source['agency']) ?> · <a href="<?= $e($source['catalog']) ?>" target="_blank" rel="noopener noreferrer">Official catalog</a></p>
        <form method="post" action="/state-parks-import.php" class="admin-form">
            <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
            <input type="hidden" name="state" value="<?= $e($state) ?>">
            <label>Park name <input name="query" value="<?= $e($query) ?>" maxlength="100" required></label>
            <button class="admin-button" name="action" value="search">Find parks</button>
        </form>
        <?php if ($results): ?>
            <form method="post" action="/state-parks-import.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                <input type="hidden" name="state" value="<?= $e($state) ?>">
                <label>Matching park <select name="park_id" required>
                    <?php foreach ($results as $item): ?><option value="<?= $e($item['id']) ?>"><?= $e($item['name']) ?></option><?php endforeach; ?>
                </select></label>
                <button class="admin-button" name="action" value="inspect">Inspect park inventory</button>
            </form>
        <?php elseif (($_POST['action']??'')==='search' && $error===''): ?><p>No matching mapped camping records found.</p><?php endif; ?>
        <?php if ($inspection): ?>
            <h3><?= $e($inspection['name']) ?></h3>
            <?php $officialSites=$inspection['official']['site_rows']??[]; $mappedCodes=array_column($inspection['sites'],'Site number'); $allCodes=array_unique(array_merge($mappedCodes,array_map('strval',array_keys($officialSites)))); ?>
            <p>One campground Place · <?= number_format(count($inspection['places'])) ?> mapped campground/loop references · <?= number_format(count($allCodes)) ?> individually identified guest Sites · <?= number_format(count($inspection['held'])) ?> held</p>
            <?php if ($officialSites): ?><p><?= number_format(count($officialSites)) ?> officially numbered Sites (coordinates not supplied by the official page). Loop assignments will be reviewed with the Sites.</p><?php endif; ?>
            <?php if (!empty($inspection['official']['reported_total'])): ?><p>Campground-wide reported individual Site total: <?= number_format($inspection['official']['reported_total']) ?>. This is not a generated inventory.</p><?php endif; ?>
            <?php foreach ($inspection['warnings'] as $warning): ?><p role="status"><?= $e($warning) ?></p><?php endforeach; ?>
            <?php if (!empty($inspection['official']['sources'])): ?>
                <h4>Verified official park details</h4>
                <?php foreach ($inspection['official']['sources'] as $page): ?>
                    <p><a href="<?= $e($page['url']) ?>" target="_blank" rel="noopener noreferrer">Official source</a></p>
                    <ul><?php foreach ($page['fields'] as $label=>$value): ?><li><?= $e($label.': '.$value) ?></li><?php endforeach; ?></ul>
                <?php endforeach; ?>
                <?php foreach ($inspection['official']['notes'] as $note): ?><p><?= $e($note) ?></p><?php endforeach; ?>
                <?php if ($inspection['official']['description']!==''): ?><p><strong>Proposed description:</strong> <?= $e($inspection['official']['description']) ?></p><?php endif; ?>
                <p><small>Photos are not copied automatically; review image reuse permission before adding a hero.</small></p>
            <?php endif; ?>
            <?php if ($inspection['places']): ?>
                <div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Source campground / loop</th><th>Reference only</th></tr></thead>
                    <tbody><?php foreach ($inspection['places'] as $place): ?><tr><td><?= $e($place['label']) ?></td><td>Mapped point; not a separate Place</td></tr><?php endforeach; ?></tbody></table></div>
            <?php endif; ?>
            <form method="post" action="/state-parks-import.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
                <input type="hidden" name="state" value="<?= $e($state) ?>">
                <label>Choose one campground Place pin <select name="reference">
                    <option value="-1">Existing Place only (keep its pin)</option>
                    <?php if ($inspection['places']): ?>
                        <?php foreach ($inspection['places'] as $i=>$place): ?><option value="<?= $i ?>"><?= $e($place['label']) ?> — reference point for the entire campground</option><?php endforeach; ?>
                    <?php else: ?>
                        <?php foreach ($inspection['sites'] as $i=>$site): ?><option value="<?= $i ?>">Site <?= $e($site['Site number']) ?> — provisional Place reference</option><?php endforeach; ?>
                    <?php endif; ?>
                </select></label>
                <p><small>Loops are reference records, not additional Places. A chosen loop locates the single campground; it is not a verified entrance pin.</small></p>
                <?php if (count($inspection['sites'])>250): ?><label>Site batch <select name="offset">
                    <?php for ($offset=0;$offset<count($inspection['sites']);$offset+=250): ?><option value="<?= $offset ?>"><?= $offset+1 ?>–<?= min($offset+250,count($inspection['sites'])) ?></option><?php endfor; ?>
                </select></label><?php endif; ?>
                <button class="admin-button" name="action" value="review">Review Place and Sites</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php require __DIR__.'/_footer.php'; ?>
