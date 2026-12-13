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
} elseif (($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_POST['action']??'')==='apply_screenshot_rates') {
    if (!is_string($_POST['csrf_token']??null)||!moderation_verify_csrf($_POST['csrf_token'])
        ||($_POST['form_complete']??'')!=='1'||($_POST['confirm_apply']??'')!=='1'
        ||!is_array($_POST['selected']??null)||!is_array($_POST['choices']??null)||!is_string($_POST['match_version']??null)) {
        $error='Select rates, confirm the changes and reload if the form was incomplete.';
    } else {
        try {
            $applied=llama_research_screenshot_apply($db,$placeId,$runId,(int)$adminUser['id'],$_POST['match_version'],$_POST['selected'],$_POST['choices']);
            $_SESSION['screenshot_rate_saved']=['place'=>$placeId,'run'=>$runId,'message'=>$applied['rows'].' rate groups saved across '.$applied['assignments'].' Site-season assignments.'];
            header('Location: /research-rates-ai.php?id='.$placeId.'&run='.$runId.'&screenshots=1',true,303);
            exit;
        } catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
        catch (Throwable $e) { $error='The rate batch could not be saved. No partial changes were published. Reload to review.'; }
    }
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
                    <?php $draft=$saved['result']['rate_screenshot_draft']; $events=llama_calendar_events(); ?>
                    <h3><?= count($draft) ?> extracted draft rows</h3>
                    <p>Estimated cost: $<?= number_format((int)($saved['result']['estimated_microusd']??0)/1000000,6) ?>. <?= (int)($saved['result']['diagnostics']['unrecognized']??0) ?> rows rejected by validation.</p>
                    <p>Check the screenshots against these results. Blank amounts are unreported. Comparable single and double rates are classified automatically where supported; inferred capacity is identified separately from published capacity. Site matches are proposed from the current listed inventory. Review and save selected rates together. Existing rates are protected. Blank weekend or holiday totals use the existing pricing fallback; fill them in if a different amount applies.</p>
                    <?php if ($matchError!==''): ?><p role="alert"><?= moderation_e($matchError) ?></p><?php endif; ?>
                    <?php if ($setupPlan!==null&&!$setupPlan['blocked']): ?>
                        <section class="admin-panel">
                            <h3>Seasons, holidays &amp; reservation requirements</h3>
                            <form method="post" action="/research-rates-ai.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>&amp;screenshots=1">
                                <input type="hidden" name="action" value="apply_screenshot_setup">
                                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                                <input type="hidden" name="setup_version" value="<?= moderation_e($setupPlan['version']) ?>">
                                <h4>Operating seasons</h4>
                                <p>Confirm the operating schedule before saving. Rate dates alone do not prove when camping is open; dates outside a managed schedule may be treated as closed.</p>
                                <?php foreach ($setupPlan['seasons'] as $key=>$option): ?>
                                    <p><label><input type="checkbox" name="seasons[]" value="<?= moderation_e($key) ?>" <?= $option['status']!=='available'?'disabled':'' ?>>
                                        <?= moderation_e($option['season']['name'].' · '.$option['start'].' to '.$option['end']) ?> <?= $option['season']['is_recurring']?' (annual)':'' ?> · <?= $option['kind']==='rate'?'Rate dates; confirm operating season':'Published operating season' ?><?= $option['status']==='existing'?' · Already exists':($option['status']==='overlap'?' · Overlaps existing season':'') ?></label></p>
                                <?php endforeach; ?>
                                <?php if (!$setupPlan['seasons']): ?><p>No supported season dates extracted.</p><?php endif; ?>
                                <h4>Named holidays (actual dates)</h4>
                                <p>Choose only holidays this Place uses. Suggested names come from the screenshots; verify them. Existing selections are retained.</p>
                                <?php foreach ($events as $id=>$event): ?>
                                    <label style="display:inline-block;margin:4px 12px 4px 0"><input type="checkbox" name="events[]" value="<?= moderation_e($id) ?>" <?= isset($setupPlan['holiday_ids'][$id])?'checked disabled':(in_array($id,$setupPlan['suggested'],true)?'checked':'') ?>> <?= moderation_e($event['name']) ?></label>
                                <?php endforeach; ?>
                                <?php if ($setupPlan['has_holiday_rates']): ?><p><label><input type="checkbox" name="confirm_holiday_impact" value="1"> I understand adding holidays may change dates charged existing holiday prices.</label></p><?php endif; ?>
                                <?php if ($setupPlan['stay_limits']): ?>
                                    <h4>Questionnaire Stay limit</h4>
                                    <?php $stay=$setupPlan['stay_answer']; $current=($stay['state']??'')==='answered'?($stay['value']??''):''; ?>
                                    <p>Current: <?= moderation_e($current!==''?(is_numeric($current)?$current.' days':(string)$current):(($stay['state']??'')==='unknown'?'Unknown':'Not reported')) ?>. Select the normal Place-wide limit to update the existing questionnaire answer.</p>
                                    <p><label><input type="radio" name="stay_index" value="" checked> Leave unchanged</label></p>
                                    <?php foreach ($setupPlan['stay_limits'] as $i=>$candidate): ?>
                                        <p><label><input type="radio" name="stay_index" value="<?= $i ?>"> <strong><?= moderation_e($candidate['value']) ?></strong></label> <?= moderation_e($candidate['evidence']) ?> <?= moderation_e($candidate['target']) ?> <?= moderation_e($candidate['notes']) ?></p>
                                        <?php if ($candidate['effective_from']!==''||$candidate['effective_through']!==''): ?><p>Source effective dates: <?= moderation_e($candidate['effective_from']?:'Unspecified') ?> to <?= moderation_e($candidate['effective_through']?:'Unspecified') ?>. The questionnaire stores the normal limit, not its expiration; do not select a temporary restriction as a permanent limit.</p><?php endif; ?>
                                    <?php endforeach; ?>
                                    <p><label><input type="checkbox" name="confirm_stay" value="1"> Confirm the selected limit is the normal Place-wide policy and may replace the existing questionnaire answer.</label></p>
                                <?php endif; ?>
                                <h4>Reservation requirements</h4>
                                <?php foreach ($setupPlan['rules'] as $i=>$item): $rule=$item['rule']; ?>
                                    <div class="admin-panel">
                                        <p><label><input type="checkbox" name="rules[]" value="<?= $i ?>"> <strong><?= moderation_e($rule['name']) ?></strong> (Entire Place)</label></p>

                                        <?php if (!empty($rule['weekdays'])): ?><p>Required nights: <?= moderation_e(implode(', ',array_map(static fn($d)=>['Mon','Tue','Wed','Thu','Fri','Sat','Sun'][$d-1],$rule['weekdays']))) ?></p><?php endif; ?>
                                        <?php if ($rule['when']==='holiday'): ?>
                                            <p>Friday/Saturday holiday: Thursday to Saturday nights. Sunday/Monday holiday: Friday to Sunday nights. Choose the applicable holidays below; add any missing ones above.</p>
                                            <?php foreach ($events as $id=>$event): ?><label style="display:inline-block;margin:4px 12px 4px 0"><input type="checkbox" name="rule_events[<?= $i ?>][]" value="<?= moderation_e($id) ?>" <?= in_array($id,$item['events'],true)?'checked':'' ?>> <?= moderation_e($event['name']) ?></label><?php endforeach; ?>
                                        <?php endif; ?>
                                        <?php if ($rule['effective_from']!==''||$rule['effective_through']!==''): ?><p>Effective: <?= moderation_e($rule['effective_from']?:'Not specified') ?> to <?= moderation_e($rule['effective_through']?:'Not specified') ?></p><?php endif; ?>
                                        <?php if ($item['target']!==''): ?><p>Source scope: <?= moderation_e($item['target']) ?></p><?php endif; ?>
                                        <p><?= moderation_e($rule['notes']) ?> <?= moderation_e($item['notes']) ?></p>
                                    </div>
                                <?php endforeach; ?>
                                <p>Transaction reservation limits and other unsupported restrictions remain in the extracted draft for manual review.</p>
                                <p><label><input type="checkbox" name="confirm_setup" value="1" required> I verified the operating schedule, holiday dates and Place-wide scope of the selected rules.</label></p>
                                <?php if ($matchPlan!==null&&$matchPlan['rows']): ?>
                                    <h4>Nightly prices</h4>
                                    <?php foreach ($matchPlan['rows'] as $index=>$match): $rate=$draft[$index]; ?>
                                        <p><?= moderation_e($rate['target'].' · '.$match['capacity']) ?>: $<?= moderation_e($rate['weekday_total']??'Not reported') ?> / $<?= moderation_e($rate['weekend_total']??'Not reported') ?> / $<?= moderation_e($rate['holiday_total']??'Not reported') ?> · <?= count($match['matched']) ?> confirmed Sites (weekday / weekend / holiday)</p>
                                    <?php endforeach; ?>
                                    <input type="hidden" name="setup_rate_version" value="<?= moderation_e($matchPlan['version']) ?>">
                                    <p><label><input type="checkbox" name="confirm_rates_with_setup" value="1"> Also save the displayed nightly rates to their confirmed Site matches after creating the selected seasons. Leave uncertain, overlapping and previously priced Sites unchanged. Blank weekend or holiday totals use the existing pricing fallback.</label></p>
                                <?php endif; ?>
                                <input type="hidden" name="form_complete" value="1">
                                <button type="submit" class="admin-button">Save selected calendar, rules &amp; confirmed prices</button>
                            </form>
                        </section>
                    <?php endif; ?>
                    <h3 id="screenshot-rate-review">Step 2: Review &amp; save nightly prices</h3>
                    <p>Calendar and rule selections do not save prices. The extracted rates remain in this saved draft; no new AI request is needed.</p>
                    <?php if (!array_filter($draft,static fn($r)=>($r['kind']??'')==='rate')): ?><p role="alert">No rate rows were extracted from these screenshots. Check the saved draft before submitting another image.</p><?php endif; ?>
                    <?php if ($matchPlan!==null): ?>
                        <p><strong><?= count($matchPlan['ready_rows']) ?> rate rows with confirmed matches ready to save</strong> · <?= $matchPlan['inventory_count'] ?> listed overnight Sites · <?= count($matchPlan['unmatched']) ?> Sites without a definite rate match.</p>
                        <?php if ($matchPlan['invalid_pricing']): ?><p>Existing pricing must be reviewed or changed to Detailed before applying rates. <a href="/campsite-pricing.php?place_id=<?= $placeId ?>" target="_blank" rel="noopener">Open Rates &amp; Closures</a></p><?php endif; ?>
                        <?php if ($matchPlan['rows']&&!array_filter($matchPlan['rows'],static fn($r)=>$r['saveable'])): ?><p role="alert">No price rows can be saved yet. See the reason beneath each extracted rate. <a href="/campsite-pricing.php?place_id=<?= $placeId ?>" target="_blank" rel="noopener">Open Rates &amp; Closures</a>, then reload this saved review.</p><?php endif; ?>
                        <?php if ($matchPlan['unmatched']): ?><details><summary>Sites without a definite rate match</summary><p><?= moderation_e(implode(', ',array_map(static fn($id)=>$matchPlan['labels'][$id],$matchPlan['unmatched']))) ?></p></details><?php endif; ?>
                    <?php endif; ?>
                    <?php if ($matchPlan!==null): ?>
                        <form method="post" action="/research-rates-ai.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>&amp;screenshots=1">
                            <input type="hidden" name="action" value="apply_screenshot_rates">
                            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                            <input type="hidden" name="match_version" value="<?= moderation_e($matchPlan['version']) ?>">
                    <?php endif; ?>
                    <?php foreach ($draft as $index=>$row): ?>
                        <article class="admin-panel">
                            <h3><?= moderation_e($label($row['kind'])) ?><?= $row['target']!==''?' · '.moderation_e($row['target']):'' ?></h3>
                            <?php if ($row['kind']==='rate'): ?>
                                <p>Base: <?= moderation_e($row['weekday_total']??'Not reported') ?> · Weekend: <?= moderation_e($row['weekend_total']??'Not reported') ?> · Holiday: <?= moderation_e($row['holiday_total']??'Not reported') ?> USD / <?= moderation_e($row['unit']) ?></p>
                                <p>Weekend source amount: <?= moderation_e($row['weekend']!==''?$row['weekend']:'Not reported') ?> (<?= moderation_e($row['weekend_mode']) ?>); holiday source amount: <?= moderation_e($row['holiday']!==''?$row['holiday']:'Not reported') ?> (<?= moderation_e($row['holiday_mode']) ?>). Capacity: <strong><?= moderation_e(ucfirst($row['capacity']==='unspecified'?'Needs review':$row['capacity'])) ?></strong><?= ($row['capacity_source']??'')==='inferred_rate_pair'?' (inferred from rates)':'' ?>.</p>
                                <?php if (!empty($row['capacity_reason'])): ?><p><?= moderation_e($row['capacity_reason']) ?></p><?php endif; ?>
                                <?php if (isset($matchPlan['rows'][$index])): $match=$matchPlan['rows'][$index]; ?>
                                    <?php if ($match['capacity_source']==='inventory'): ?><p>Suggested capacity: <strong><?= moderation_e(ucfirst($match['capacity'])) ?></strong> (all confirmed matching Sites have this capacity).</p><?php endif; ?>
                                    <p><strong><?= $match['ready']?'Ready for review':'Needs review' ?></strong> · <?= count($match['matched']) ?> matched Sites · <?= count($match['uncertain']) ?> uncertain · <?= count($match['existing']) ?> with existing rates · <?= count($match['overlap']) ?> overlapping draft matches.</p>
                                    <?php if ($match['reason']!==''): ?><p><?= moderation_e($match['reason']) ?></p><?php endif; ?>
                                    <?php if ($match['saveable']): ?>
                                        <p><label><input type="checkbox" name="selected[]" value="<?= $index ?>" <?= $match['ready']?'checked':'' ?>> <strong>Save this rate</strong></label></p>
                                        <fieldset><legend>Nightly totals (USD)</legend>
                                            <?php foreach (['weekday'=>'Weekday','weekend'=>'Weekend','holiday'=>'Holiday'] as $key=>$heading): ?>
                                                <label><?= moderation_e($heading) ?> <input type="number" inputmode="decimal" min="0" max="999999.99" step="0.01" name="choices[<?= $index ?>][<?= $key ?>]" value="<?= moderation_e((string)($row[$key.'_total']??'')) ?>"></label>
                                            <?php endforeach; ?>
                                        </fieldset>
                                        <?php if ($match['eligible_matched']): ?>
                                            <p><label><input type="checkbox" name="choices[<?= $index ?>][matched]" value="1" checked> Include <?= count($match['eligible_matched']) ?> confirmed matches</label></p>
                                            <details><summary>Exclude individual matched Sites</summary>
                                                <?php foreach ($match['eligible_matched'] as $id): ?><label><input type="checkbox" name="choices[<?= $index ?>][exclude][]" value="<?= $id ?>"> <?= moderation_e($matchPlan['labels'][$id]) ?></label> <?php endforeach; ?>
                                            </details>
                                        <?php endif; ?>
                                        <?php if ($match['eligible_uncertain']): ?>
                                            <details><summary>Manually include uncertain Sites (<?= count($match['eligible_uncertain']) ?>)</summary>
                                                <?php foreach ($match['eligible_uncertain'] as $id): ?><label><input type="checkbox" name="choices[<?= $index ?>][include][]" value="<?= $id ?>"> <?= moderation_e($matchPlan['labels'][$id]) ?></label> <?php endforeach; ?>
                                            </details>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php foreach (['matched'=>'Matched Sites','uncertain'=>'Possible Sites with missing or ambiguous attributes','existing'=>'Sites with existing pricing','overlap'=>'Sites covered by another draft row'] as $key=>$heading): ?>
                                        <?php if ($match[$key]): ?><details><summary><?= moderation_e($heading) ?> (<?= count($match[$key]) ?>)</summary><p><?= moderation_e(implode(', ',array_map(static fn($id)=>$matchPlan['labels'][$id],$match[$key]))) ?></p></details><?php endif; ?>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($row['season_name']!==''||$row['start']!==''||$row['end']!==''): ?><p><?= moderation_e($row['season_name']) ?> · <?= moderation_e($row['start']) ?> to <?= moderation_e($row['end']) ?> (<?= moderation_e($row['date_kind']) ?>)</p><?php endif; ?>
                            <?php if ($row['maximum_nights']!==null): ?><p>Maximum nights: <?= (int)$row['maximum_nights'] ?></p><?php endif; ?>
                            <?php if ($row['maximum_reservations']!==null): ?><p>Maximum reservations: <?= (int)$row['maximum_reservations'] ?></p><?php endif; ?>
                            <?php if ($row['weekdays']): ?><p>Required nights: <?= moderation_e(implode(', ',array_map(static fn($d)=>['Mon','Tue','Wed','Thu','Fri','Sat','Sun'][$d-1],$row['weekdays']))) ?></p><?php endif; ?>
                            <?php if ($row['holiday_events']): ?><p>Holidays: <?= moderation_e(implode(', ',array_map(static fn($id)=>$events[$id]['name']??$id,$row['holiday_events']))) ?> · <?= moderation_e($label($row['holiday_block'])) ?></p><?php endif; ?>
                            <?php if ($row['effective_from']!==''||$row['effective_through']!==''): ?><p>Effective: <?= moderation_e($row['effective_from']?:'Not reported') ?> to <?= moderation_e($row['effective_through']?:'Not reported') ?></p><?php endif; ?>
                            <p><?= moderation_e($row['source_label']) ?>: <?= nl2br(moderation_e($row['evidence'])) ?></p>
                            <?php if ($row['notes']!==''): ?><p><?= nl2br(moderation_e($row['notes'])) ?></p><?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                    <?php if ($matchPlan!==null): ?>
                        <?php if (array_filter($matchPlan['rows'],static fn($r)=>$r['saveable'])): ?>
                            <p>Only the checked rate rows and eligible selected Sites will be saved. Holiday prices use the Place's saved holiday calendar. Save calendar and reservation requirements above first if necessary.</p>
                            <p><label><input type="checkbox" name="confirm_apply" value="1" required> I reviewed the selected Site groups, season dates and nightly totals.</label></p>
                            <input type="hidden" name="form_complete" value="1">
                            <button type="submit" class="admin-button">Save selected rates</button>
                        <?php endif; ?>
                        </form>
                    <?php endif; ?>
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
