<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-runs.php';
require_once dirname(__DIR__) . '/app/research-scout-append.php';
$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');
$db = db();
$placeId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
$context = null;
$budget = null;
$error = '';
$result = null;
$canRun = false;
$canBroad = false;
$history = [];
$selectedRun = null;
$storageReady = false;
$saveWarning = '';
try {
    $history = llama_research_run_history($db,$placeId);
    $storageReady = true;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        $selectedId = is_string($_GET['run'] ?? null) ? $_GET['run'] : '';
        if ($selectedId==='') {
            foreach ($history as $entry) {
                if (!in_array($entry['status'],['completed','partial'],true)
                    ||in_array($entry['model_id'],['ridb-rates','gpt-6-luna-rates'],true)) continue;
                $selectedId=$entry['run_id'];break;
            }
            if ($selectedId==='') $selectedId=$history[0]['run_id']??'';
        }
        if ($selectedId !== '') {
            $selectedRun = llama_research_run_get($db,$placeId,$selectedId);
            if (!$selectedRun) $error = 'Saved research run not found for this Place.';
            elseif (in_array($selectedRun['model_id'],['ridb-rates','gpt-6-luna-rates'],true)) {
                // Keep dedicated evidence runs out of questionnaire proposal rendering.
                if (isset($_GET['run'])) {
                    $path = $selectedRun['model_id'] === 'gpt-6-luna-rates' ? '/research-rates-ai.php' : '/research-rates.php';
                    header('Location: '.$path.'?id='.$placeId.'&run='.$selectedId,true,303);
                    exit;
                }
                $selectedRun = null;
                foreach ($history as $entry) {
                    if (in_array($entry['model_id'],['ridb-rates','gpt-6-luna-rates'],true)) continue;
                    $selectedRun = llama_research_run_get($db,$placeId,$entry['run_id']);
                    break;
                }
                $result = $selectedRun['result'] ?? null;
            } else $result = $selectedRun['result'];
        }
    }
} catch (Throwable $e) {
    $storageReady = false;
    $error = 'Saved research storage unavailable. Run the Research Scout runs migration before making paid requests.';
}
$refresh = $_SESSION['research_pilot_ridb_refresh'] ?? [];
if (!is_array($refresh) || ($refresh['actor'] ?? 0) !== (int)$adminUser['id']
    || ($refresh['place'] ?? 0) !== $placeId || ($refresh['expires'] ?? 0) < time()) $refresh = [];
try {
    $context = llama_research_pilot_context($db,$placeId,$refresh);
    $budget = llama_research_budget_snapshot($db);
    $canRun = $storageReady && $budget['model_id'] === 'gpt-6-luna'
        && $budget['available'] >= llama_research_pilot_reservation()
        && llama_research_openai_key(app_config()) !== null
        && function_exists('curl_init') && $context['fields']
        && ($context['source'] !== '' || $budget['available'] >= llama_research_pilot_reservation(true))
        && session_status() === PHP_SESSION_ACTIVE;
    $canBroad = $storageReady && $budget['model_id'] === 'gpt-6-luna'
        && $budget['available'] >= llama_research_pilot_reservation(true)
        && llama_research_openai_key(app_config()) !== null && function_exists('curl_init')
        && session_status() === PHP_SESSION_ACTIVE;
} catch (Throwable $e) {
    if ($error === '') $error = 'Place or research budget unavailable. Check the Place and the budget migration.';
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['research_action'] ?? '') === 'refresh_ridb') {
    $refreshId = is_string($_POST['ridb_id'] ?? null) ? $_POST['ridb_id'] : '';
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])) {
        $error = 'Your session expired. Reload and try again.';
    } elseif (!$context || !in_array($refreshId,$context['ridb_ids'],true)
        || session_status() !== PHP_SESSION_ACTIVE) {
        $error = 'No linked RIDB facility is available to refresh.';
    } else {
        try {
            $fresh = llama_research_pilot_refresh_ridb($refreshId);
            $records = [];
            foreach ($context['ridb_ids'] as $linkedId) {
                $entry = $refresh['records'][$linkedId] ?? null;
                if (is_array($entry) && ($entry['expires'] ?? 0) >= time() && is_array($entry['record'] ?? null)) {
                    $records[$linkedId] = $entry;
                }
            }
            $records[$refreshId] = ['record'=>$fresh,'expires'=>time()+1800];
            $_SESSION['research_pilot_ridb_refresh'] = ['place'=>$placeId,'actor'=>(int)$adminUser['id'],
                'expires'=>time()+1800,'records'=>$records];
            unset($_SESSION['research_pilot_nonce']);
            header('Location: /research-place.php?id=' . $placeId, true, 303);
            exit;
        } catch (Throwable $e) {
            $error = 'The official RIDB record could not be refreshed. Existing sources are still available.';
        }
    }

} elseif (($_SERVER['REQUEST_METHOD'] ?? '')==='POST' && ($_POST['research_action']??'')==='refresh_provider_rates') {
    $runId=is_string($_GET['run']??null)?$_GET['run']:'';
    $facility=is_string($_POST['facility']??null)?$_POST['facility']:'';
    $feedback=['place'=>$placeId,'run'=>$runId,'actor'=>(int)$adminUser['id'],'expires'=>time()+900,'provider_sync'=>true];
    try {
        if (!is_string($_POST['csrf_token']??null)||!moderation_verify_csrf($_POST['csrf_token'])
            || !in_array($facility,$context['ridb_ids']??[],true)
            || !llama_research_run_get($db,$placeId,$runId)) throw new InvalidArgumentException('Reload the review and verify the linked campground.');
        require_once dirname(__DIR__).'/app/recreation-refresh.php';
        if (!llama_rec_enqueue($db,$facility,(int)$adminUser['id'])) throw new InvalidArgumentException('No uniquely linked campground with imported Sites.');
        $receipt=null;
        llama_rec_refresh($db,1,$facility,$receipt,'llama_rec_fetch',true);
        $feedback['notice']=$receipt===null
            ? 'Recreation.gov sync queued; maintenance will retry. Reload matches later. No AI credits used.'
            : sprintf('Recreation.gov: %d Sites matched, %d seasons and %d Site-season prices added. %d periods or groups held. No AI credits used.',
                $receipt['matched'],$receipt['seasons'],$receipt['prices'],$receipt['held']);
    } catch (Throwable $e) {
        llama_log_caught_exception($e,'research.provider_rates');
        $feedback['error']=$e instanceof InvalidArgumentException?$e->getMessage():'Recreation.gov sync could not finish. Existing data is preserved.';
    }
    $_SESSION['research_rate_feedback']=$feedback;
    header('Location: /research-place.php?id='.$placeId.'&run='.rawurlencode($runId).'#screenshot-rate-review',true,303);exit;
} elseif (($_SERVER['REQUEST_METHOD'] ?? '')==='POST' && (in_array($_POST['action']??'', ['apply_screenshot_setup','apply_screenshot_rates'],true)||($_GET['review']??'')==='site-rates')) {
    $runId=is_string($_GET['run']??null)?$_GET['run']:'';
    $isRateReview=($_GET['review']??'')==='site-rates'||($_POST['action']??'')==='apply_screenshot_rates';
    $feedbackKey=$isRateReview?'research_rate_feedback':'research_results_feedback';
    $returnAnchor=$isRateReview?'#site-rate-review':'#research-results';
    $feedbackScope=['place'=>$placeId,'run'=>$runId,'actor'=>(int)$adminUser['id'],'expires'=>time()+900];
    try {
        require_once dirname(__DIR__).'/app/research-scout-unified.php';
        $saved=llama_research_run_get($db,$placeId,$runId);
        if (!$saved || empty($saved['result']['unified_import']) || !is_array($saved['result']['rate_screenshot_draft']??null))
            throw new InvalidArgumentException('Saved import draft not found.');
        $csrfValid=is_string($_POST['csrf_token']??null)&&moderation_verify_csrf($_POST['csrf_token']);
        if (!$isRateReview) {
            if (!$csrfValid||($_POST['form_complete']??'')!=='1')
                throw new InvalidArgumentException('Reload the complete review form before saving.');
            if (($_POST['confirm_setup']??'')!=='1'||!is_string($_POST['setup_version']??null)) throw new InvalidArgumentException('Confirm the calendar and rules before saving.');
            foreach (['seasons','events','rules','rule_events'] as $key) if (!is_array($_POST[$key]??[])) throw new InvalidArgumentException('Invalid review selection.');
            $applied=llama_research_screenshot_setup_apply($db,$placeId,$runId,(int)$adminUser['id'],$_POST['setup_version'],
                $_POST['seasons']??[],$_POST['events']??[],$_POST['rules']??[],$_POST['rule_events']??[],($_POST['confirm_holiday_impact']??'')==='1',is_string($_POST['stay_index']??null)?$_POST['stay_index']:'',($_POST['confirm_stay']??'')==='1',($_POST['confirm_rates_with_setup']??'')==='1'?(string)($_POST['setup_rate_version']??''):'');
            $notice=$applied['seasons'].' seasons, '.$applied['holidays'].' holidays, '.$applied['rules'].' reservation rules and '.$applied['rate_rows'].' rate groups saved.'.($applied['stay_limit_updated']?' Stay limit updated.':'');
        } else {
            $applied=llama_research_screenshot_rate_submission($db,$placeId,$runId,(int)$adminUser['id'],$_POST,$csrfValid);
            $notice=$applied['rows'].' rate groups saved across '.$applied['assignments'].' Site-season assignments.';
        }
        $_SESSION[$feedbackKey]=$feedbackScope+['notice'=>$notice];
    } catch (Throwable $e) {
        llama_log_caught_exception($e,'research.unified_rate_review');
        $_SESSION[$feedbackKey]=$feedbackScope+['error'=>$e instanceof InvalidArgumentException?$e->getMessage():'Database or rate verification failed; changes were rolled back. No AI request was sent.'];
    }
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    header('Location: /research-place.php?id='.$placeId.'&run='.rawurlencode($runId).$returnAnchor,true,303);exit;
} elseif (($_SERVER['REQUEST_METHOD'] ?? '')==='POST' && ($_POST['research_action']??'')==='unified_import') {
    $pending=$_SESSION['research_unified_nonce']??null;
    unset($_SESSION['research_unified_nonce']);
    if ($storageReady&&is_array($pending)&&($pending['place']??0)===$placeId&&($pending['actor']??0)===(int)$adminUser['id']&&!empty($pending['prior_run'])) {
        try {
            $selectedRun=llama_research_run_get($db,$placeId,(string)$pending['prior_run']);
            $result=$selectedRun['result']??null;
        } catch (Throwable $e) { $error='Previous review unavailable. Reload before importing.'; }
    }
    if (!is_string($_POST['csrf_token']??null)||!moderation_verify_csrf($_POST['csrf_token'])
        ||!is_array($pending)||!is_string($_POST['unified_nonce']??null)||!hash_equals($pending['token'],$_POST['unified_nonce'])
        ||$pending['place']!==$placeId||$pending['actor']!==(int)$adminUser['id']||$pending['expires']<time()
        ||!$context||!$storageReady||(!empty($pending['prior_run'])&&!llama_research_appendable($selectedRun))
        ||!hash_equals($pending['hash'],llama_research_run_hash($context))) {
        $error='The import form expired or changed. Reload before importing. No credits were used.';
    } else {
        try {
            require_once dirname(__DIR__).'/app/research-scout-unified.php';
            $mode=is_string($_POST['import_mode']??null)?$_POST['import_mode']:'';
            $sourceText=is_string($_POST['source_text']??null)?$_POST['source_text']:'';
            $sourceUrl=is_string($_POST['source_url']??null)?$_POST['source_url']:'';
            $scan=llama_research_unified_run($db,$placeId,(int)$adminUser['id'],$context,$refresh,$mode,$sourceText,$sourceUrl,$_FILES['screenshots']??[],(string)($pending['prior_run']??''));
            $_SESSION['research_results_feedback']=['place'=>$placeId,'run'=>$scan['run_id'],'actor'=>(int)$adminUser['id'],'notice'=>$scan['notice']];
            header('Location: /research-place.php?id='.$placeId.'&run='.$scan['run_id'].'#research-results',true,303);exit;
        } catch (Throwable $e) {
            llama_log_caught_exception($e,'research.unified_import');
            $error=$e instanceof InvalidArgumentException?$e->getMessage():'Import stopped. Check saved history and usage before retrying.';
        }
    }
 } elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['research_action'] ?? '') === 'free_source_scan') {
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])) {
        $error='Your session expired. Reload and try again.';
    } elseif (!$storageReady || !$context) {
        $error='Saved research storage or Place unavailable.';
    } else {
        try {
            require_once dirname(__DIR__).'/app/research-scout-free.php';
            $freeContext=llama_research_broad_context($db,$context);
            $url=is_string($_POST['source_url']??null)?$_POST['source_url']:'';
            $text=is_string($_POST['source_text']??null)?$_POST['source_text']:'';
            $scan=llama_research_free_run($db,$placeId,(int)$adminUser['id'],$freeContext,$url,trim($text));
            $_SESSION['research_results_feedback']=['place'=>$placeId,'run'=>$scan['run_id'],'actor'=>(int)$adminUser['id'],
                'notice'=>'Free scan: '.$scan['applied'].' questionnaire findings and '.$scan['prices']['applied'].' Base Pricing groups saved. No AI credits used.'];
            header('Location: /research-place.php?id='.$placeId.'&run='.$scan['run_id'],true,303);exit;
        } catch (Throwable $e) {
            llama_log_caught_exception($e,'research.free_source_scan');
            $error=$e instanceof InvalidArgumentException?$e->getMessage():'Free extraction stopped. Check saved findings; no AI credits were used.';
        }
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $mode = $_POST['research_mode'] ?? 'local';
    $web = $mode === 'web';
    $nonce = $_POST['pilot_nonce'] ?? null;
    $pending = $_SESSION['research_pilot_nonce'] ?? null;
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])
        || !is_string($nonce) || !is_array($pending) || !is_string($pending['token'] ?? null)
        || !hash_equals($pending['token'],$nonce) || $pending['place'] !== $placeId
        || ($pending['actor'] ?? 0) !== (int)$adminUser['id']) {
        $error = 'The research form expired or was already submitted. Review the preview before running again.';
    } else {
        unset($_SESSION['research_pilot_nonce']);
        if (($web ? !$canBroad : !$canRun) || !in_array($mode,['local','web'],true)
            || (!$web && $context['source'] === '')
            || $budget['available'] < llama_research_pilot_reservation($web)
            || ($pending['hash'] ?? '') !== llama_research_run_hash($context)) {
            $error = 'The Place, eligible questions or budget changed. Review the current preview.';
        } else {
            $runId = null;
            $cachedApplied = 0;
            $stage = 'building research inventory';
            try {
                if ($web) {
                    require_once dirname(__DIR__).'/app/research-scout-enrichment.php';
                    $stage = 'saving free cached Site facts';
                    $cachedApplied=llama_research_enrichment_cached_sites($db,$placeId,(int)$adminUser['id']);
                    $stage = 'building remaining research inventory';
                    $context=llama_research_pilot_context($db,$placeId,$refresh);
                    $context=llama_research_broad_context($db,$context);
                    $stage = 'saving free cached facility facts';
                    $facilityApplied=llama_research_enrichment_cached_facility($db,$placeId,(int)$adminUser['id'],$context);
                    $cachedApplied+=$facilityApplied;
                    if ($facilityApplied) {
                        $context=llama_research_pilot_context($db,$placeId,$refresh);
                        $context=llama_research_broad_context($db,$context);
                    }
                }
                $stage = 'creating saved research run';
                $runId = llama_research_run_start($db,$placeId,(int)$adminUser['id'],$web ? 'web':'local',$context);
                $stage = 'executing research request';
                $result = llama_research_run_execute($db,$placeId,$runId,$context,$web);
                try {
                    $status = !empty($result['web_error']) ? 'partial' : 'completed';
                    llama_research_run_save($db,$placeId,$runId,$result,$status);
                    if ($web) {
                        try {
                            $applied=llama_research_enrichment_apply($db,$placeId,(int)$adminUser['id'],$runId);
                            $pricingMessage='';
                            if (!empty($result['base_rate_proposals'])) {
                                try {
                                    $prices=llama_research_apply_base_rates($db,$placeId,(int)$adminUser['id'],$runId,$context,$result['base_rate_proposals']);
                                    $pricingMessage=' '.$prices['applied'].' Base Pricing groups saved; '.$prices['remaining'].' pricing findings need review in Saved research history.';
                                } catch (Throwable $pricingException) {
                                    llama_log_caught_exception($pricingException,'research.automatic_base_pricing');
                                    $pricingMessage=' Pricing findings were preserved, but automatic pricing did not complete. Check research history before retrying.';
                                }
                            }
                            $_SESSION['research_results_feedback']=['place'=>$placeId,'run'=>$runId,'actor'=>(int)$adminUser['id'],
                                'notice'=>$cachedApplied.' free cached findings and '.$applied.' research findings automatically saved. Other supported findings are available for review.'.$pricingMessage];
                        } catch (Throwable $e) {
                            llama_log_caught_exception($e,'research.automatic_application');
                            $_SESSION['research_results_feedback']=['place'=>$placeId,'run'=>$runId,'actor'=>(int)$adminUser['id'],
                                'error'=>'Research findings are saved. Automatic application did not fully complete. Review the saved findings; do not repeat the paid search.'];
                        }
                    }
                    header('Location: /research-place.php?id='.$placeId.'&run='.$runId,true,303);
                    exit;
                } catch (Throwable $e) {
                    $saveWarning = 'Research returned, but the final snapshot could not be saved. Results below may be lost on leaving this page. Check saved history and usage before retrying.';
                }
            } catch (Throwable $e) {
                if ($runId !== null) {
                    try { llama_research_run_fail($db,$placeId,$runId); } catch (Throwable $ignored) {}
                }
                $error = $e instanceof LlamaResearchRequestException
                    || ($e instanceof InvalidArgumentException && ($runId===null || $e->getMessage()==='Research input exceeds its safe size limit. No provider request was sent.'))
                    ? $e->getMessage()
                    : 'Research stopped while '.$stage.'. '.($runId===null ? 'No paid request was started.' : 'Check saved history and the usage ledger before retrying.');
                // Refresh after POST, rather than showing the pre-request count.
                try { $history=llama_research_run_history($db,$placeId); } catch (Throwable $ignored) {}
                if ($cachedApplied>0) $error.=' '.$cachedApplied.' free cached Site answers were already saved.';
                if ($runId!==null) $error.=' Run: '.$runId.'.';
            }
            // No automatic paid retries. Successful cached writes are durable.
            try { $budget = llama_research_budget_snapshot($db); }
            catch (Throwable $e) { $budget = null; }
            $canRun = false;
        }
    }
}
$nonce = '';
if (($canRun || $canBroad) && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $nonce = bin2hex(random_bytes(32));
    $_SESSION['research_pilot_nonce'] = ['token'=>$nonce,'place'=>$placeId,'actor'=>(int)$adminUser['id'],
        'hash'=>llama_research_run_hash($context)];
}
// Loading a saved result or submitting a review never calls OpenAI.
$researchProposals = []; $researchStates = []; $researchReviewReady = false;
$researchReviewError = '';
$researchNotice = ''; $researchSaveError = '';
$feedback = $_SESSION['research_results_feedback'] ?? null;
if (is_array($feedback) && ($feedback['place'] ?? 0) === $placeId
    && ($feedback['run'] ?? '') === ($selectedRun['run_id'] ?? null)
    && ($feedback['actor'] ?? 0) === (int)$adminUser['id']) {
    $researchNotice = (string)($feedback['notice'] ?? '');
    $researchSaveError = (string)($feedback['error'] ?? '');
    unset($_SESSION['research_results_feedback']);
}
if ($selectedRun !== null && is_array($result)
    && in_array($selectedRun['status'],['completed','partial'],true)) {
    try {
        require_once dirname(__DIR__).'/app/research-scout-reviews.php';
        $researchProposals = llama_research_review_proposals($result);
        $researchStates = llama_research_review_states($db,$selectedRun['run_id'],$researchProposals);
        $researchReviewReady = true;
    } catch (Throwable $e) {
        llama_log_caught_exception($e,'research.results_review');
        $researchReviewError = 'These saved findings cannot be selected yet. The saved review could not be loaded; no answers have been changed.';
    }
}
$unifiedNonce='';
if ($context!==null && $storageReady && session_status()===PHP_SESSION_ACTIVE) {
    $unifiedNonce=bin2hex(random_bytes(32));
    $_SESSION['research_unified_nonce']=['token'=>$unifiedNonce,'place'=>$placeId,'actor'=>(int)$adminUser['id'],'hash'=>llama_research_run_hash($context),'expires'=>time()+900,
        'prior_run'=>llama_research_appendable($selectedRun)?$selectedRun['run_id']:''];
}
$rateFeedback=[];$rateReceipt=$_SESSION['research_rate_feedback']??null;
if (is_array($rateReceipt)&&($rateReceipt['place']??0)===$placeId&&($rateReceipt['run']??'')===($selectedRun['run_id']??null)
    &&($rateReceipt['actor']??0)===(int)$adminUser['id']&&($rateReceipt['expires']??0)>=time()) $rateFeedback=$rateReceipt;
$matchPlan=null;$setupPlan=null;$matchError='';
if ($selectedRun!==null && !empty($result['unified_import']) && !empty($result['rate_screenshot_draft'])) {
    try {
        require_once dirname(__DIR__).'/app/research-scout-unified.php';
        $matchPlan=llama_research_screenshot_match_preview($db,$placeId,$result['rate_screenshot_draft']);
        $setupPlan=llama_research_screenshot_setup_plan($result['rate_screenshot_draft'],llama_seasons_for_place($db,$placeId,true),llama_pricing_document($db,['id'=>$placeId]),llama_place_report_current_place_answers($db,$placeId)['stay_limit_days']??[]);
    } catch (Throwable $e) {$matchError='Site matching is unavailable. The extracted draft is saved; reload after checking Place inventory.';}
}
$adminPageTitle = 'Research Place';
$adminPageEyebrow = 'Research Scout';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel research-workspace">
    <header class="admin-panel-header research-heading">
        <div><p>Research Scout</p><h2><?= moderation_e($context['name'] ?? 'Choose a Place') ?></h2></div>
        <?php if ($placeId > 0): ?><a class="admin-button is-muted" href="/place.php?id=<?= $placeId ?>">Back to Place</a><?php endif; ?>
    </header>
    <div class="admin-panel-body">
        <?php if ($error !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <div class="research-overview">
            <div class="research-stat"><span>Available research budget</span>
                <strong><?= $budget !== null ? moderation_e('$'.number_format($budget['available']/1000000,2)) : 'N/A' ?></strong>
                <a href="/research-scout.php">Budget &amp; usage</a>
            </div>
            <?php if ($context !== null): ?>
                <?php $placeCount = count(array_filter($context['fields'], static fn(array $field): bool => $field['scope'] === 'place')); ?>
                <div class="research-stat"><span>Existing Sites</span><strong><?= (int)$context['site_count'] ?></strong><span><?= $placeCount ?> unanswered Place questions</span></div>
            <?php endif; ?>
            <?php if (is_array($result)): ?>
                <div class="research-stat"><span>Last research cost (est.)</span><strong><?= moderation_e('$'.number_format((int)($result['estimated_microusd'] ?? 0)/1000000,4)) ?></strong><a href="<?= !empty($result['rate_screenshot_draft'])?'#screenshot-rate-review':'#research-results' ?>">View results</a></div>
            <?php endif; ?>
        </div>
        <?php if ($context !== null && (int) ($context['site_count'] ?? 0) > 0): ?>
            <div class="admin-user-action-box">
                <strong>Research entire campground</strong>
                <p>Queue the campground and its individual Sites for background Scouts, or run a free cached review.</p>
                <a class="admin-button" href="/research-campground.php?id=<?= $placeId ?>">Research entire campground</a>
            </div>
        <?php endif; ?>
        <?php if ($context !== null): ?>
        <?php if ($storageReady && $unifiedNonce!==''): ?>
            <?php require_once dirname(__DIR__).'/app/research-scout-unified.php'; ?>
            <details class="research-action research-action-primary research-import" <?= !is_array($result)?'open':'' ?>>
                <summary><?= llama_research_appendable($selectedRun)?'Import more information':'Import missing information' ?></summary>
                <form method="post" enctype="multipart/form-data" action="/research-place.php?id=<?= $placeId ?><?= llama_research_appendable($selectedRun)?'&amp;run='.rawurlencode($selectedRun['run_id']):'' ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="unified_nonce" value="<?= moderation_e($unifiedNonce) ?>">
                    <input type="hidden" name="research_action" value="unified_import">
                    <label class="research-field" for="research-source-text">Paste information<textarea id="research-source-text" name="source_text" rows="4" maxlength="60000" placeholder="Details, rules, rates, seasons…"></textarea></label>
                    <div class="research-input-grid">
                        <label class="research-field">Text source <select name="source_url"><option value="">Mixed / N/A</option>
                        <?php foreach (llama_research_free_source_pages($context) as $url=>$label): ?><option value="<?= moderation_e($url) ?>"><?= moderation_e($label) ?></option><?php endforeach; ?>
                        </select></label>
                        <label class="research-field">Screenshots <input type="file" name="screenshots[]" accept="image/png,image/jpeg" multiple></label>
                    </div>
                    <p class="research-secondary">4 PNG/JPEG max · 3 MB each · 6 MB total. Sent to AI; not retained.</p>
                    <fieldset class="research-method-grid"><legend>Research method</legend>
                        <label><input type="radio" name="import_mode" value="free" checked><span><strong>Free scan</strong><small>$0 · Existing data + text</small></span></label>
                        <label><input type="radio" name="import_mode" value="ai"><span><strong>AI extraction</strong><small>Free scan + AI · $<?= number_format(llama_research_pilot_reservation(false)/1000000,2) ?> hold</small></span></label>
                        <label><input type="radio" name="import_mode" value="web"><span><strong>AI + web</strong><small>Free scan + AI + ≤3 web calls · $<?= number_format(llama_research_pilot_reservation(true)/1000000,2) ?> hold</small></span></label>
                    </fieldset>
                    <p class="research-secondary">Existing answers protected. Unused holds released.</p>
                    <button type="submit" class="admin-button"><?= llama_research_appendable($selectedRun)?'Import more information':'Import missing information' ?></button>
                </form>
            </details>
        <?php else: ?><p>Import unavailable. Reload the page and check saved research storage.</p><?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php if (is_array($result)): ?>
<section class="admin-panel research-workspace" id="research-results">
    <div class="admin-panel-body">
        <?php if ($researchNotice !== ''): ?><div class="admin-user-notice is-success" role="status"><?= moderation_e($researchNotice) ?></div><?php endif; ?>
        <?php if ($researchSaveError !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($researchSaveError) ?></div><?php endif; ?>
        <?php if ($saveWarning !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($saveWarning) ?></div><?php endif; ?>
        <?php if ($selectedRun !== null && $selectedRun['status'] === 'partial'): ?><p class="research-secondary">Partial results. Check saved usage before retrying an interrupted request.</p><?php endif; ?>
        <?php if (!empty($result['append_parent'])): ?><p class="research-secondary">Combined review · <a href="/research-place.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($result['append_parent']) ?>#research-results">Previous review</a></p><?php endif; ?>
        <?php if (!empty($result['append_conflicts'])): ?>
            <details class="research-disclosure"><summary>Conflicting answers (<?= count($result['append_conflicts']) ?>)</summary>
                <p>Not auto-saved. Check the source before editing the report.</p>
                <?php foreach ($result['append_conflicts'] as $conflict): ?>
                    <p><?= moderation_e(($conflict['site_label']??($conflict['scope']==='all_sites'?'All Sites':'Place')).' · '.$conflict['label'].': '.$conflict['answer_label']) ?><br>
                    <small><?= moderation_e($conflict['source_label'].': '.$conflict['evidence']) ?></small></p>
                <?php endforeach; ?>
            </details>
        <?php endif; ?>
        <?php if (!empty($result['web_error'])): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($result['web_error']) ?></div><?php endif; ?>
        <?php if (!empty($result['campground_batch']) && $selectedRun !== null): ?>
            <p><a class="admin-button" href="/research-campground.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($selectedRun['run_id']) ?>">Open campground progress &amp; results</a></p>
        <?php endif; ?>
        <?php
            $researchResult = $result;
            $researchRun = $selectedRun;
            $researchReturnToPlace = true;
            require __DIR__ . '/partials/research-answer-results.php';
        ?>
        <?php if ($selectedRun!==null && !empty($result['unified_import']) && !empty($result['rate_screenshot_draft'])):
            $saved=$selectedRun;$runId=$selectedRun['run_id'];$rateReviewAction='/research-place.php?id='.$placeId.'&run='.rawurlencode($runId);
            $label=static fn(string $value):string=>ucfirst(str_replace('_',' ',$value));
            require __DIR__.'/partials/research-rate-draft-results.php';
        endif; ?>
        <?php if ($selectedRun!==null && !empty($result['unified_import']) && !empty($result['rate_closure_evidence_run'])): ?>
            <?php if (empty($result['append_parent'])): ?><p><a href="/research-place.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($result['rate_closure_evidence_run']) ?>#research-results">View free scan findings</a></p><?php endif; ?>
        <?php endif; ?>

        <?php if ($selectedRun !== null && empty($result['campground_batch']) && empty($result['site_target'])
            && $selectedRun['model_id'] !== 'ridb-structured' && empty($result['broad_research'])
            && ($context === null || !hash_equals($selectedRun['context_hash'],llama_research_run_hash($context)))): ?>
            <p class="research-secondary">Place data has changed since this research. Current answers and targets are rechecked when saving.</p>
        <?php endif; ?>
        <?php if (isset($result['broad_research'])): ?>
            <details class="research-disclosure" <?= (empty($result['proposals']) && empty($result['base_rate_proposals']) && empty($result['rate_screenshot_draft']))?'open':'' ?>><summary>Extraction diagnostics</summary>
            <div class="research-secondary">
                <?php if (!empty($result['free_source_scan'])): ?><p>Free deterministic scan; no provider request.</p><?php endif; ?>
                <?php if (isset($result['diagnostics']['supplied_images'])): ?><p>Images supplied: <?= (int)$result['diagnostics']['supplied_images'] ?> · Acknowledged: <?= (int)$result['diagnostics']['images_acknowledged'] ?> · Nonempty table captures: <?= (int)$result['diagnostics']['captured_tables'] ?> · Carrier rows recovered: <?= (int)$result['diagnostics']['captured_carriers'] ?> · Nightly price rows recovered: <?= (int)$result['diagnostics']['captured_rate_rows'] ?> · Detailed rate rows returned: <?= (int)($result['diagnostics']['rate_rows_returned']??0) ?> · Rejected: <?= (int)($result['diagnostics']['rate_rows_rejected']??0) ?>.</p><?php endif; ?>
                <p>Proposals received: <?= (int)($result['diagnostics']['returned']??0) ?> · Validation rejected: <?= (int)($result['diagnostics']['unrecognized']??0) ?> · Questionnaire findings: <?= count($result['proposals']??[]) ?> · Pricing findings: <?= count($result['base_rate_proposals']??[]) ?>.</p>
                <?php if (array_key_exists('exact_seasons_source_returned',$result['broad_research']) && empty($result['free_source_scan'])): ?>
                    <p>Exact Seasons tab URL returned: <?= $result['broad_research']['exact_seasons_source_returned']?'Yes':'No' ?> · Exact Ratings tab URL returned: <?= $result['broad_research']['exact_ratings_source_returned']?'Yes':'No' ?>. A URL alone does not prove that its table was readable.</p>
                <?php endif; ?>
                <?php if (!empty($result['diagnostics']['rejection_reasons'])): ?>
                    <p>Rejection reasons: <?php foreach ($result['diagnostics']['rejection_reasons'] as $reason=>$count): ?><?= moderation_e(str_replace('_',' ',$reason)) ?> (<?= (int)$count ?>); <?php endforeach; ?></p>
                <?php endif; ?>
                <?php if (empty($result['proposals']) && empty($result['base_rate_proposals']) && empty($result['rate_screenshot_draft'])): ?><p>No usable findings. Do not repeat this paid search just to troubleshoot. Try the free scan or supply source text.</p><?php endif; ?>
            </div></details>
        <?php endif; ?>
        <details class="research-disclosure"><summary>Run details &amp; unanswered questions</summary>
            <?php if ($selectedRun !== null): ?><p>Run <?= moderation_e($selectedRun['run_id']) ?> · <?= moderation_e($selectedRun['model_id']) ?> · <?= moderation_e($selectedRun['created_at']) ?></p><?php endif; ?>
            <p>Estimated cost: <?= moderation_e('$'.number_format((int)($result['estimated_microusd'] ?? 0)/1000000,6)) ?>;
            <?= (int)($result['input_tokens'] ?? 0) ?> input tokens; <?= (int)($result['output_tokens'] ?? 0) ?> output tokens; <?= (int)($result['web_calls'] ?? 0) ?> web calls.</p>
            <?php if (isset($result['local_count'])): ?><p>Imported: <?= (int)$result['local_count'] ?> findings. Web: <?= (int)$result['web_count'] ?> additional findings.</p><?php endif; ?>
            <?php $diagnosticLabels = [
                'accepted'=>'Found','web_review'=>'Web finding: verify source','unsupported'=>'Insufficient or ambiguous evidence',
                'omitted'=>'Not answered','supplied_review'=>'Supplied evidence: review','invalid_format'=>'Invalid result','evidence_rejected'=>'Evidence did not match source',
                'choice_rejected'=>'Answer not in choices','canonical_rejected'=>'Failed question validation','conflicting'=>'Conflicting findings',
            ]; ?>
            <ul><?php foreach (($result['diagnostics']['questions'] ?? []) as $question): ?>
                <li><?= moderation_e(($question['scope'] === 'all_sites' ? 'All Sites: ' : ($question['scope'] === 'place' ? 'Place: ' : '')) . $question['label']) ?>: <?= moderation_e($diagnosticLabels[$question['status']] ?? 'Not available') ?></li>
            <?php endforeach; ?></ul>
        </details>
    </div>
</section>
<?php elseif ($selectedRun !== null): ?><section class="admin-panel research-workspace"><div class="admin-panel-body"><p>This run has no saved result. Check usage before starting another request.</p></div></section><?php endif; ?>

<section class="admin-panel research-workspace">
    <div class="admin-panel-body">
        <details class="research-disclosure"><summary>Saved research history (<?= count($history) ?>)</summary>
            <?php if (!$storageReady): ?><p>Saved research is unavailable.</p><?php elseif (!$history): ?><p>No saved runs yet.</p><?php endif; ?>
            <?php foreach ($history as $saved): ?>
                <p><a href="/research-place.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($saved['run_id']) ?>#research-results"><?= moderation_e($saved['created_at']) ?></a> ·
                <?= moderation_e(match ($saved['model_id']) { 'ridb-rates'=>'Rates & Closures evidence','gpt-6-luna-rates'=>'Rates & Closures AI','ridb-structured'=>'Free Site scan',default=>$saved['research_mode'] === 'web' ? 'Web research' : 'Imported only' }) ?> ·
                <?= moderation_e(match ($saved['status']) {'completed'=>'Completed','partial'=>'Partial','failed'=>'Failed','running'=>'In progress',default=>'Status unavailable'}) ?> · <?= (int)$saved['proposal_count'] ?> findings</p>
            <?php endforeach; ?><p>Opening a saved run does not use AI funds.</p>
        </details>
        <?php if ($context !== null): ?>
            <details class="research-disclosure"><summary>Source records &amp; eligible questions</summary>
                <p><?= moderation_e($context['cache_status']) ?></p>
                <?php if ($context['ridb_statuses']): ?>
                    <ul><?php foreach ($context['ridb_statuses'] as $sourceStatus): ?>
                        <li>RIDB #<?= moderation_e($sourceStatus['id']) ?>: <?= moderation_e($sourceStatus['status']) ?> <a href="/ridb-facility.php?id=<?= rawurlencode($sourceStatus['id']) ?>" target="_blank" rel="noopener noreferrer">Inspect</a></li>
                    <?php endforeach; ?></ul>
                    <form method="post" action="/research-place.php?id=<?= $placeId ?>">
                        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                        <input type="hidden" name="research_action" value="refresh_ridb">
                        <label for="refresh-ridb-id">Facility to refresh</label>
                        <select id="refresh-ridb-id" name="ridb_id"><?php foreach ($context['ridb_ids'] as $linkedId): ?><option value="<?= moderation_e($linkedId) ?>">RIDB #<?= moderation_e($linkedId) ?></option><?php endforeach; ?></select>
                        <button class="admin-button is-muted" type="submit">Refresh official RIDB data (free)</button>
                    </form>
                <?php endif; ?>
                <details><summary>Source passages (<?= count($context['sources']) ?>)</summary><?php foreach ($context['sources'] as $source): ?><h3><?= moderation_e($source['label']) ?></h3><p><?= nl2br(moderation_e($source['text'])) ?></p><?php endforeach; ?></details>
                <details><summary>Eligible questions</summary><ul><?php foreach ($context['fields'] as $field): ?><li><?= moderation_e(($field['scope'] === 'all_sites' ? 'All Sites: ' : 'Place: ').$field['label']) ?></li><?php endforeach; ?></ul></details>
            </details>
        <?php endif; ?>
        <details class="research-disclosure"><summary>Research settings &amp; cost details</summary>
            <?php if ($budget !== null): ?><p>Exact available application budget: <?= moderation_e('$'.number_format($budget['available']/1000000,6)) ?>. This is not the provider account balance.</p><?php endif; ?>
            <p>Paid research reserves a conservative maximum before requests. Unused holds are released when usage is returned; uncertain requests may retain their hold. Web research may use up to three tool calls plus token charges. Confirm official web evidence before saving.</p>
            <a href="/research-scout.php">Research Scout settings and usage ledger</a>
        </details>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
