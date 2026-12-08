<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/state-park-probe.php';

$adminUser=moderation_require_admin();
$adminPageTitle='State Park source test';
$adminPageEyebrow='Reference Data';
$adminActiveNav='state-park-probe';
header('Cache-Control: private, no-store');
$today=(new DateTimeImmutable('today',new DateTimeZone('America/Phoenix')))->format('Y-m-d');
$query='Dead Horse Ranch';
$park=''; $facility=''; $date=$today;
$result=null; $request=null; $rows=[]; $error=''; $action='';
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    try {
        if (!is_string($_POST['csrf_token']??null) || !moderation_verify_csrf($_POST['csrf_token'])) {
            throw new InvalidArgumentException('Session expired. Reload this page.');
        }
        foreach (['query','park','facility','date','action'] as $field) {
            if (isset($_POST[$field]) && !is_string($_POST[$field])) throw new InvalidArgumentException('Invalid diagnostic input.');
        }
        $query=substr(trim($_POST['query']??$query),0,100);
        $park=trim($_POST['park']??'');
        $facility=trim($_POST['facility']??'');
        $date=$_POST['date']??$today;
        $action=$_POST['action']??'';
        if ($action==='facilities') llama_az_probe_id($park);
        if ($action==='parks' && $query==='') throw new InvalidArgumentException('Enter a park name to narrow the catalog.');
        $request=llama_az_probe_request($action,$park,$facility,$date);
        if (microtime(true)-(float)($_SESSION['az_probe_last']??0)<2) {
            throw new RuntimeException('Only one request every two seconds is allowed.');
        }
        $_SESSION['az_probe_last']=microtime(true);
        $result=llama_az_probe_fetch($request);
        $error=$result['error'];
        if ($error==='' && is_array($result['data'])) {
            if ($action==='units') {
                $returned=$result['data']['Facility']['FacilityId']??null;
                if ((string)$returned!==(string)llama_az_probe_id($facility)) {
                    throw new RuntimeException('Returned facility identity did not match the requested facility.');
                }
            }
            if ($action==='park_search' && (string)($result['data']['SelectedPlace']['PlaceId']??'')!==(string)llama_az_probe_id($park)) {
                throw new RuntimeException('Returned park identity did not match the requested park.');
            }
            $rows=llama_az_probe_rows($result['data'],$action,$query,(int)$park);
        }
    } catch (Throwable $exception) {
        $error=$exception->getMessage();
    }
}
$e=static fn(mixed $v): string => moderation_e((string)$v);
$csrf=moderation_csrf_token();
$actionLabels=['parks'=>'Find park','details'=>'Park details','park_search'=>'Park description and facilities',
    'facilities'=>'List facilities','filters'=>'Site type and amenity definitions','units'=>'Inspect individual Sites',
    'park_photo'=>'Check park photo','facility_photo'=>'Check facility photo'];
require __DIR__.'/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Reference Data / Arizona State Parks</p><h2>State Park source test</h2></div></header>
    <p>Read-only diagnostic. Each click makes one request. Nothing is imported or saved to the Place database.</p>
    <form method="post" class="admin-user-form">
        <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
        <label>Park name <input name="query" maxlength="100" value="<?= $e($query) ?>"></label>
        <label>Provider park ID <input name="park" inputmode="numeric" maxlength="9" value="<?= $e($park) ?>"></label>
        <label>Provider facility ID <input name="facility" inputmode="numeric" maxlength="9" value="<?= $e($facility) ?>"></label>
        <label>Sample date <input type="date" name="date" min="<?= $e($today) ?>" value="<?= $e($date) ?>"></label>
        <div class="admin-user-form-actions">
            <?php foreach ($actionLabels as $key=>$label): ?>
                <button class="admin-button<?= $key==='parks'?'':' is-secondary' ?>" type="submit" name="action" value="<?= $e($key) ?>"><?= $e($label) ?></button>
            <?php endforeach; ?>
        </div>
    </form>
    <?php if ($error!==''): ?><p role="alert" class="admin-user-notice is-error"><?= $e($error) ?></p><?php endif; ?>
    <?php if ($request && $result): ?>
        <h3><?= $e($actionLabels[$action]??$action) ?></h3>
        <p><?= $e($request['method']) ?> <code><?= $e($request['url']) ?></code></p>
        <p>HTTP <?= (int)$result['status'] ?> · <?= $e($result['content_type']) ?> · <?= $e(number_format($result['seconds'],2)) ?> s · <?= number_format($result['bytes']) ?> response bytes</p>
        <?php if ($request['method']==='HEAD' && $error===''): ?>
            <p><?= str_starts_with(strtolower($result['content_type']),'image/')?'Image content type reported. Photo is a candidate; actual content, attribution and reuse rights are unverified.':'Response did not advertise an image.' ?></p>
            <a href="<?= $e($request['url']) ?>" target="_blank" rel="noopener noreferrer">Open source photo</a>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($error==='' && $result && $request['method']!=='HEAD'): ?>
        <?php if ($action==='units'): ?>
            <p><strong><?= count($rows) ?> returned unit records.</strong> Sample date only; complete inventory is not established. Availability slices are excluded. Type IDs can be compared with the Site type and amenity definitions request.</p>
        <?php else: ?><p><strong><?= count($rows) ?> returned matching records.</strong> Empty results do not establish that a park or Site does not exist.</p><?php endif; ?>
        <?php foreach (array_slice($rows,0,300) as $row): ?>
            <details class="admin-panel">
                <summary><?= $e($row['Name']??$row['ShortName']??$row['SelectedPlace']['Name']??'Source fields') ?>
                    <?php foreach (['PlaceId','FacilityId','UnitId'] as $idKey): ?>
                        <?php if (isset($row[$idKey]) && is_scalar($row[$idKey])): ?> · <?= $e($idKey) ?> <?= $e($row[$idKey]) ?><?php endif; ?>
                    <?php endforeach; ?>
                </summary>
                <?php if (in_array($action,['parks','facilities'],true)): ?>
                    <form method="post" class="admin-user-form-actions">
                        <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="query" value="<?= $e($query) ?>">
                        <input type="hidden" name="park" value="<?= $e($row['PlaceId']??$park) ?>">
                        <input type="hidden" name="facility" value="<?= $e($row['FacilityId']??'') ?>">
                        <input type="hidden" name="date" value="<?= $e($date) ?>">
                        <?php foreach ($action==='parks'?['details','park_search','facilities','park_photo']:['units','facility_photo'] as $key): ?>
                            <button class="admin-button is-secondary" name="action" value="<?= $e($key) ?>"><?= $e($actionLabels[$key]) ?></button>
                        <?php endforeach; ?>
                    </form>
                <?php endif; ?>
                <pre style="white-space:pre-wrap;overflow-wrap:anywhere"><?= $e(json_encode($row,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)) ?></pre>
            </details>
        <?php endforeach; ?>
        <?php if (count($rows)>300): ?><p>Display limited to 300 records; total returned is shown above.</p><?php endif; ?>
    <?php endif; ?>
</section>
<?php require __DIR__.'/_footer.php'; ?>
