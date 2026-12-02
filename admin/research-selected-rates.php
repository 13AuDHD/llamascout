<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-selected-rates.php';
$adminUser=moderation_require_admin();
header('Cache-Control: private, no-store');
$db=db();
$placeId=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$runId=is_string($_GET['run']??null)?$_GET['run']:'';
$hash=is_string($_GET['proposal']??null)?$_GET['proposal']:'';
$seasonId=filter_var($_POST['season_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$ids=[]; $review=null; $plan=null; $sites=[]; $seasons=[]; $error='';
$url='/research-selected-rates.php?id='.$placeId.'&run='.rawurlencode($runId).'&proposal='.rawurlencode($hash);
try {
    $review=llama_research_selected_rates_load($db,$placeId,$runId,$hash);
    $seasons=llama_seasons_for_place($db,$placeId);
    $sites=array_filter(llama_place_campsites($db,$placeId),static fn(array $site):bool=>
        !preg_match('/PICNIC|SHELTER|DAY USE/i',(string)($site['raw_site_type']??'')));
    if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
        if (!is_string($_POST['csrf_token']??null) || !moderation_verify_csrf($_POST['csrf_token']))
            throw new InvalidArgumentException('Session expired. Reload the selection.');
        $ids=llama_season_bulk_site_ids($_POST['site_ids']??null);
        $action=$_POST['action']??'';
        if ($action==='apply') {
            if (!is_string($_POST['version']??null)) throw new InvalidArgumentException('Preview the selection first.');
            llama_research_selected_rates_apply($db,$placeId,$runId,$hash,$seasonId,$ids,(int)$adminUser['id'],
                $_POST['version'],($_POST['confirm_apply']??'')==='1');
            header('Location: /research-rates-review.php?id='.$placeId.'&run='.$runId,true,303);
            exit;
        }
        if ($action!=='preview') throw new InvalidArgumentException('Choose a valid selection action.');
        $plan=llama_research_selected_rates_preview($db,$placeId,$runId,$hash,$seasonId,$ids);
    }
} catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
catch (Throwable $e) { $error='Selection or application could not complete. No partial application was committed. Check current pricing, season and review storage.'; }
$adminPageTitle='Apply to selected Sites';
$adminPageEyebrow='Research Scout';
$adminActiveNav='research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Rates &amp; Closures</p><h2>Apply to selected Sites</h2></div>
        <a class="admin-button is-muted" href="/research-rates-review.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">Back to proposal review</a>
    </header>
    <div class="admin-panel-body">
        <?php if ($error!==''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <?php if ($review!==null): ?>
            <?php $item=$review['item']; ?>
            <h3><?= moderation_e(ucfirst(str_replace('_',' ',$item['kind']))) ?>: <?= moderation_e($item['target']?:$item['scope']) ?></h3>
            <p><?= moderation_e($item['source_label']) ?></p>
            <p><?= nl2br(moderation_e($item['evidence'])) ?></p>
            <?php if ($item['kind']==='rate'): ?><p><?= moderation_e($item['fee_kind']) ?>: $<?= moderation_e($item['amount_min']) ?><?= $item['amount_max']!==$item['amount_min']?' to $'.moderation_e($item['amount_max']):'' ?> / <?= moderation_e($item['unit']) ?></p>
            <?php elseif ($item['kind']==='reservation'): ?><p>Method: <?= moderation_e($item['reservation_method']) ?></p><?php endif; ?>
            <p>Dates: <?= moderation_e($item['date_kind']) ?> <?= moderation_e($item['start']) ?> <?= moderation_e($item['end']) ?></p>
            <p>Select only the Sites explicitly supported by the evidence. A proposal is applied once; it will not be replayed for later Sites. Select the complete intended group now. No Site numbers or groups are inferred automatically. Resolve competing notices before applying.</p>
            <p>Choose an existing active operating season. Dated proposals must exactly match both season dates; undated fees or reservation statements require you to verify that they apply throughout the selected season. A closure records seasonal Site status only, not a verified live Place closure.</p>
            <form method="post" action="<?= moderation_e($url) ?>">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <label for="research-season">Operating season</label>
                <select id="research-season" name="season_id" required>
                    <option value="">Select a season</option>
                    <?php foreach ($seasons as $season): ?>
                        <option value="<?= (int)$season['id'] ?>" <?= $seasonId===(int)$season['id']?'selected':'' ?>>
                            <?= moderation_e($season['name']) ?> (<?= moderation_e((string)(!empty($season['is_recurring'])?$season['start_mmdd']:$season['starts_on'])) ?> to <?= moderation_e((string)(!empty($season['is_recurring'])?$season['end_mmdd']:$season['ends_on'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <fieldset><legend>Select 1 to 250 active overnight Sites</legend>
                    <?php foreach ($sites as $site): $id=(int)$site['id']; ?>
                        <label style="display:block"><input type="checkbox" name="site_ids[]" value="<?= $id ?>" <?= in_array($id,$ids,true)?'checked':'' ?>>
                            <?= moderation_e((string)($site['site_name']?:('Site #'.$id))) ?><?= !empty($site['site_code'])?' · '.moderation_e((string)$site['site_code']):'' ?> (#<?= $id ?>)</label>
                    <?php endforeach; ?>
                </fieldset>
                <button class="admin-button" name="action" value="preview">Preview selected Sites</button>
            </form>
            <?php if ($plan!==null): ?>
                <h3><?= count($plan['ids']) ?> selected Sites · <?= moderation_e($plan['season']['name']) ?></h3>
                <?php foreach ($plan['rows'] as $id=>$row): ?>
                    <p><?= moderation_e($row['label']) ?> (#<?= (int)$id ?>): <?= moderation_e($row['reason']?:'Ready') ?></p>
                <?php endforeach; ?>
                <?php if (!$plan['ready']): ?><p>Nothing will be applied while any selected Site has a conflict. Change the selection or resolve existing records manually.</p>
                <?php else: ?>
                    <form method="post" action="<?= moderation_e($url) ?>">
                        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                        <input type="hidden" name="season_id" value="<?= $seasonId ?>">
                        <input type="hidden" name="version" value="<?= moderation_e($plan['version']) ?>">
                        <?php foreach ($plan['ids'] as $id): ?><input type="hidden" name="site_ids[]" value="<?= (int)$id ?>"><?php endforeach; ?>
                        <p><label><input type="checkbox" name="confirm_apply" value="1" required> I checked the original evidence, resolved competing statements, and verified the exact Site selection and season. Save these published records.</label></p>
                        <button class="admin-button" name="action" value="apply">Apply to <?= count($plan['ids']) ?> selected Sites</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
