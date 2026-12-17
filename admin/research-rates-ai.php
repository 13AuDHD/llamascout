<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-rates-ai.php';

$adminUser=moderation_require_admin();
header('Cache-Control: private, no-store');
$db=db();
$placeId=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$evidenceId=is_string($_GET['evidence']??null)?$_GET['evidence']:'';
$runId=is_string($_GET['run']??null)?$_GET['run']:'';
$screenshotMode=($_GET['screenshots']??'')==='1';
$context=null; $saved=null; $budget=null; $error=''; $nonce=''; $canRun=false;
try {
    if ($runId!=='') {
        $saved=llama_research_run_get($db,$placeId,$runId);
        if (!$saved || $saved['model_id']!=='gpt-6-luna-rates') throw new InvalidArgumentException('Saved rates research not found for this Place.');
        $evidenceId=$saved['result']['rate_closure_evidence_run']??'';
        $screenshotMode=$screenshotMode || isset($saved['result']['rate_screenshot_draft']);
    } else {
        if ($screenshotMode) {
            $place=admin_place_get($db,$placeId);
            if (!$place) throw new InvalidArgumentException('Choose a valid Place.');
            $context=['id'=>$placeId,'name'=>(string)$place['name'],'site_count'=>llama_research_rates_ai_site_count($db,$placeId),
                'rates_ai'=>true,'evidence_run'=>'','source'=>'Uploaded screenshots','fields'=>['rates_ai'=>true]];
        } else {
            $context=llama_research_rates_ai_context($db,$placeId,$evidenceId);
        }
        $budget=llama_research_budget_snapshot($db);
        $canRun=$budget['model_id']==='gpt-6-luna' && $budget['available']>=llama_research_pilot_reservation()
            && llama_research_openai_key(app_config())!==null && function_exists('curl_init')
            && session_status()===PHP_SESSION_ACTIVE;
    }
} catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
catch (Throwable $e) { $error='Saved evidence, research storage or budget is unavailable.'; }
$appliedMessage='';
$rateFeedback=[];$rateReceipt=$_SESSION['research_rate_feedback']??null;
if (is_array($rateReceipt)&&($rateReceipt['place']??0)===$placeId&&($rateReceipt['run']??'')===$runId
    &&($rateReceipt['actor']??0)===(int)$adminUser['id']&&($rateReceipt['expires']??0)>=time()) $rateFeedback=$rateReceipt;
if (($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_POST['action']??'')==='apply_screenshot_setup') {
    if (!is_string($_POST['csrf_token']??null)||!moderation_verify_csrf($_POST['csrf_token'])
        ||($_POST['form_complete']??'')!=='1'||($_POST['confirm_setup']??'')!=='1'||!is_string($_POST['setup_version']??null)) {
        $error='Confirm the calendar and Place-wide rules before saving.';
    } else {
        try {
            foreach (['seasons','events','rules','rule_events'] as $key) if (!is_array($_POST[$key]??[])) throw new InvalidArgumentException('Invalid review selection.');
            $applied=llama_research_screenshot_setup_apply($db,$placeId,$runId,(int)$adminUser['id'],$_POST['setup_version'],
                $_POST['seasons']??[],$_POST['events']??[],$_POST['rules']??[],$_POST['rule_events']??[],($_POST['confirm_holiday_impact']??'')==='1',is_string($_POST['stay_index']??null)?$_POST['stay_index']:'',($_POST['confirm_stay']??'')==='1',($_POST['confirm_rates_with_setup']??'')==='1'?(string)($_POST['setup_rate_version']??''):'');
            $_SESSION['screenshot_rate_saved']=['place'=>$placeId,'run'=>$runId,'message'=>$applied['seasons'].' seasons, '.$applied['holidays'].' holidays and '.$applied['rules'].' reservation rules saved.'.($applied['stay_limit_updated']?' Questionnaire Stay limit updated.':'').' '.$applied['rate_rows'].' nightly rate groups saved. Review any remaining rates below.'];
            header('Location: /research-rates-ai.php?id='.$placeId.'&run='.$runId.'&screenshots=1#screenshot-rate-review',true,303);exit;
        } catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
        catch (Throwable $e) { $error='Calendar or rule import failed. No partial changes were published. Reload to review.'; }
    }
} elseif (($_SERVER['REQUEST_METHOD']??'')==='POST' && (($_POST['action']??'')==='apply_screenshot_rates'||($_GET['review']??'')==='site-rates')) {
    $scope=['place'=>$placeId,'run'=>$runId,'actor'=>(int)$adminUser['id'],'expires'=>time()+900];
    try {
        $csrfValid=is_string($_POST['csrf_token']??null)&&moderation_verify_csrf($_POST['csrf_token']);
        $applied=llama_research_screenshot_rate_submission($db,$placeId,$runId,(int)$adminUser['id'],$_POST,$csrfValid);
        $_SESSION['research_rate_feedback']=$scope+['notice'=>$applied['rows'].' rate groups saved across '.$applied['assignments'].' Site-season assignments.'];
    } catch (Throwable $e) {
        llama_log_caught_exception($e,'research.screenshot_rate_review');
        $_SESSION['research_rate_feedback']=$scope+['error'=>$e instanceof InvalidArgumentException?$e->getMessage():'Database or rate verification failed; changes were rolled back. No AI request was sent.'];
    }
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    header('Location: /research-rates-ai.php?id='.$placeId.'&run='.rawurlencode($runId).'&screenshots=1#site-rate-review',true,303);exit;
} elseif (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    $pending=$_SESSION['research_rates_ai_nonce']??null;
    $submitted=$_POST['nonce']??null;
    if ($runId!=='' || !is_string($_POST['csrf_token']??null) || !moderation_verify_csrf($_POST['csrf_token'])
        || !is_string($submitted) || !is_array($pending) || !is_string($pending['token']??null)
        || !hash_equals($pending['token'],$submitted) || ($pending['actor']??0)!==(int)$adminUser['id']
        || ($pending['place']??0)!==$placeId || ($pending['evidence']??'')!==$evidenceId
        || ($pending['screenshots']??false)!==$screenshotMode || ($pending['expires']??0)<time()) {
        $error='Research form expired or already submitted. Reload the preview.';
    } else {
        unset($_SESSION['research_rates_ai_nonce']);
        if (!$canRun || ($_POST['confirm_run']??'')!=='1'
            || !hash_equals($pending['hash'],llama_research_run_hash($context))) {
            $error='Evidence or budget changed. Review and confirm again.';
        } else {
            try {
                if ($screenshotMode) $context['screenshot_images']=llama_research_rates_screenshot_images($_FILES['screenshots']??[]);
                $id=llama_research_rates_ai_run($db,$placeId,(int)$adminUser['id'],$context);
                header('Location: /research-rates-ai.php?id='.$placeId.'&run='.$id.($screenshotMode?'&screenshots=1':''),true,303);
                exit;
            } catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
            catch (Throwable $e) { $error='Research or saving did not complete. Check saved history and usage before retrying.'; }
        }
    }
    $canRun=false;
} elseif ($canRun) {
    $nonce=bin2hex(random_bytes(32));
    $_SESSION['research_rates_ai_nonce']=['token'=>$nonce,'actor'=>(int)$adminUser['id'],'place'=>$placeId,
        'evidence'=>$evidenceId,'screenshots'=>$screenshotMode,'hash'=>llama_research_run_hash($context),'expires'=>time()+900];
}
$flash=$_SESSION['screenshot_rate_saved']??null;
if (is_array($flash)&&($flash['place']??0)===$placeId&&($flash['run']??'')===$runId) {
    $appliedMessage=(string)$flash['message'];unset($_SESSION['screenshot_rate_saved']);
}
$matchPlan=null;$setupPlan=null;
$matchError='';
if ($saved!==null && $saved['status']==='completed' && isset($saved['result']['rate_screenshot_draft'])) {
    try {
        $draftRows=$saved['result']['rate_screenshot_draft'];
        $matchPlan=llama_research_screenshot_match_preview($db,$placeId,$draftRows);
        $setupPlan=llama_research_screenshot_setup_plan($draftRows,llama_seasons_for_place($db,$placeId,true),llama_pricing_document($db,['id'=>$placeId]),llama_place_report_current_place_answers($db,$placeId)['stay_limit_days']??[]);
    }
    catch (Throwable $e) { $matchError='Site matching is unavailable. The extracted draft is still saved; reload after checking Place inventory.'; }
}
$adminPageTitle='Rates & Closures AI research';
$adminPageEyebrow='Research Scout';
$adminActiveNav='research-scout';
require __DIR__ . '/_header.php';
$kindLabels=['rate'=>'Published fee','operating_season'=>'Operating season','closure'=>'Closure notice','reservation'=>'Reservation method'];
$label=static fn(string $value): string => ucfirst(str_replace('_',' ',$value));
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Structured evidence proposals</p><h2>Rates &amp; Closures</h2></div>
        <a class="admin-button is-muted" href="/research-place.php?id=<?= $placeId ?>">Back to Research Place</a>
    </header>
    <div class="admin-panel-body">
        <?php if ($error!==''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <?php if ($appliedMessage!==''): ?><p role="status"><strong><?= moderation_e($appliedMessage) ?></strong> <a href="/campsite-pricing.php?place_id=<?= $placeId ?>">View Rates &amp; Closures</a></p><?php endif; ?>
        <?php if ($screenshotMode): ?>
            <p><a href="/campsite-pricing.php?place_id=<?= $placeId ?>">Back to Rates &amp; Closures</a></p>
            <p>Upload screenshots of the published rate tables and reservation rules. The results are drafts for review; no live pricing or Site answers will change.</p>
        <?php else: ?>
            <p>Extract structured proposals from a saved free evidence scan. These are not published prices, current closure status or booking availability. No questionnaire or rate card changes are made.</p>
        <?php endif; ?>
        <?php if ($evidenceId!==''): ?><p><a href="/research-rates.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($evidenceId) ?>">View original saved evidence</a></p><?php endif; ?>
        <?php if ($context!==null): ?>
            <h3><?= moderation_e($context['name']) ?></h3>
            <p><?= $screenshotMode?'One to four screenshots.':count($context['sources']).' saved source passages.' ?> One AI request; no web search. Check that the evidence is current before proceeding.</p>
            <?php if ($budget!==null): ?>
                <p>Remaining budget: $<?= number_format($budget['available']/1000000,4) ?>. Temporary maximum reservation: $<?= number_format(llama_research_pilot_reservation()/1000000,2) ?>.</p>
            <?php endif; ?>
            <?php if (!$screenshotMode): ?><details><summary>Evidence to send</summary>
                <?php foreach ($context['sources'] as $source): ?>
                    <h4><?= moderation_e($source['label']) ?></h4><p><?= nl2br(moderation_e($source['text'])) ?></p>
                <?php endforeach; ?>
            </details><?php endif; ?>
            <?php if ($canRun && $nonce!==''): ?>
                <form method="post" enctype="multipart/form-data" action="/research-rates-ai.php?id=<?= $placeId ?>&amp;evidence=<?= rawurlencode($evidenceId) ?><?= $screenshotMode?'&amp;screenshots=1':'' ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="nonce" value="<?= moderation_e($nonce) ?>">
                    <?php if ($screenshotMode): ?>
                        <p><label>Screenshots <input type="file" name="screenshots[]" accept="image/png,image/jpeg" multiple required></label></p>
                        <p>PNG or JPEG. Up to four screenshots, 3 MB each and 6 MB combined. Images are sent to the configured AI provider for extraction, not saved in the research history.</p>
                    <?php endif; ?>
                    <p><label><input type="checkbox" name="confirm_run" value="1" required> Run one paid extraction request and save its proposals.</label></p>
                    <button class="admin-button" type="submit">Extract rates and closures</button>
                </form>
            <?php else: ?><p>Paid research unavailable. Check budget, configuration or reload this preview.</p><?php endif; ?>
        <?php endif; ?>
        <?php if ($saved!==null): ?>
            <p>Run saved <?= moderation_e($saved['created_at']) ?> · <?= moderation_e($saved['status']) ?> · GPT-6 Luna</p>
            <?php if (!is_array($saved['result'])): ?>
                <p>No saved results. Check usage before starting another request.</p>
            <?php else: ?>
                <?php if (isset($saved['result']['rate_screenshot_draft'])): ?>
                    <?php $rateReviewAction='/research-rates-ai.php?id='.$placeId.'&run='.rawurlencode($runId).'&screenshots=1'; require __DIR__.'/partials/research-rate-draft-results.php'; ?>
                    <script defer src="https://llamascout.com/js/admin/research-results.js?v=<?= (int)filemtime(dirname(__DIR__).'/js/admin/research-results.js') ?>"></script>
                    <p><a href="/research-rates-ai.php?id=<?= $placeId ?>&amp;screenshots=1">Extract another set of screenshots</a></p>
                <?php else: ?>
                <?php $items=$saved['result']['rate_closure_proposals']??[]; ?>
                <h3><?= count($items) ?> structured proposals</h3>
                <?php if ($items && $saved['status']==='completed'): ?><p><a class="admin-button" href="/research-rates-review.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>">Review and apply proposals</a></p><?php endif; ?>
                <p>Estimated upper-rate cost: $<?= number_format((int)($saved['result']['estimated_microusd']??0)/1000000,6) ?>.
                    <?= (int)($saved['result']['diagnostics']['unrecognized']??0) ?> rejected by validation.</p>
                <p>Conflicting statements may appear separately. Verify source scope, dates, fee units and exceptions before entering any values in Rates &amp; Closures. Review approved proposals separately before applying any eligible pricing or operating-season records.</p>
                <?php foreach ($items as $item): ?>
                    <article class="admin-panel">
                        <h3><?= moderation_e($kindLabels[$item['kind']]??$item['kind']) ?></h3>
                        <p>Scope: <?= moderation_e($label($item['scope'])) ?><?= $item['target']!==''?' · '.moderation_e($item['target']):'' ?></p>
                        <?php if ($item['kind']==='rate'): ?>
                            <p><?= moderation_e($label($item['fee_kind'])) ?>:
                                <?php if ($item['amount_min']===''): ?>Amount not stated
                                <?php else: ?>$<?= moderation_e($item['amount_min']) ?><?= $item['amount_max']!==$item['amount_min']?' to $'.moderation_e($item['amount_max']):'' ?><?php endif; ?>
                                · Unit: <?= moderation_e($label($item['unit'])) ?></p>
                        <?php elseif ($item['kind']==='reservation'): ?>
                            <p>Method: <?= moderation_e($label($item['reservation_method'])) ?></p>
                        <?php endif; ?>
                        <?php if ($item['date_kind']!=='none'): ?>
                            <p>Dates: <?= moderation_e($label($item['date_kind'])) ?> · <?= moderation_e($item['start']?:'Start unspecified') ?> to <?= moderation_e($item['end']?:'End unspecified') ?></p>
                        <?php endif; ?>
                        <?php if ($item['qualifiers']!==''): ?><p>Qualifiers: <?= moderation_e($item['qualifiers']) ?></p><?php endif; ?>
                        <p>Source: <?= moderation_e($item['source_label']) ?></p>
                        <p><?= nl2br(moderation_e($item['evidence'])) ?></p>
                    </article>
                <?php endforeach; ?>
                <?php if (!$items): ?><p>No supported structured proposals passed validation.</p><?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
        <p><a href="/research-scout.php">Research Scout settings and usage</a></p>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
