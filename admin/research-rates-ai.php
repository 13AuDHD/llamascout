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
$context=null; $saved=null; $budget=null; $error=''; $nonce=''; $canRun=false;
try {
    if ($runId!=='') {
        $saved=llama_research_run_get($db,$placeId,$runId);
        if (!$saved || $saved['model_id']!=='gpt-6-luna-rates') throw new InvalidArgumentException('Saved rates research not found for this Place.');
        $evidenceId=$saved['result']['rate_closure_evidence_run']??'';
    } else {
        $context=llama_research_rates_ai_context($db,$placeId,$evidenceId);
        $budget=llama_research_budget_snapshot($db);
        $canRun=$budget['model_id']==='gpt-6-luna' && $budget['available']>=llama_research_pilot_reservation()
            && llama_research_openai_key(app_config())!==null && function_exists('curl_init')
            && session_status()===PHP_SESSION_ACTIVE;
    }
} catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
catch (Throwable $e) { $error='Saved evidence, research storage or budget is unavailable.'; }
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    $pending=$_SESSION['research_rates_ai_nonce']??null;
    $submitted=$_POST['nonce']??null;
    if ($runId!=='' || !is_string($_POST['csrf_token']??null) || !moderation_verify_csrf($_POST['csrf_token'])
        || !is_string($submitted) || !is_array($pending) || !is_string($pending['token']??null)
        || !hash_equals($pending['token'],$submitted) || ($pending['actor']??0)!==(int)$adminUser['id']
        || ($pending['place']??0)!==$placeId || ($pending['evidence']??'')!==$evidenceId
        || ($pending['expires']??0)<time()) {
        $error='Research form expired or already submitted. Reload the preview.';
    } else {
        unset($_SESSION['research_rates_ai_nonce']);
        if (!$canRun || ($_POST['confirm_run']??'')!=='1'
            || !hash_equals($pending['hash'],llama_research_run_hash($context))) {
            $error='Evidence or budget changed. Review and confirm again.';
        } else {
            try {
                $id=llama_research_rates_ai_run($db,$placeId,(int)$adminUser['id'],$context);
                header('Location: /research-rates-ai.php?id='.$placeId.'&run='.$id,true,303);
                exit;
            } catch (Throwable $e) { $error='Research or saving did not complete. Check saved history and usage before retrying.'; }
        }
    }
    $canRun=false;
} elseif ($canRun) {
    $nonce=bin2hex(random_bytes(32));
    $_SESSION['research_rates_ai_nonce']=['token'=>$nonce,'actor'=>(int)$adminUser['id'],'place'=>$placeId,
        'evidence'=>$evidenceId,'hash'=>llama_research_run_hash($context),'expires'=>time()+900];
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
        <p>Extract structured proposals from a saved free evidence scan. These are not published prices, current closure status or booking availability. No questionnaire or rate card changes are made.</p>
        <?php if ($evidenceId!==''): ?><p><a href="/research-rates.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($evidenceId) ?>">View original saved evidence</a></p><?php endif; ?>
        <?php if ($context!==null): ?>
            <h3><?= moderation_e($context['name']) ?></h3>
            <p><?= count($context['sources']) ?> saved source passages. One local AI request; no web search. Check that the saved evidence is current before proceeding.</p>
            <?php if ($budget!==null): ?>
                <p>Remaining budget: $<?= number_format($budget['available']/1000000,4) ?>. Temporary maximum reservation: $<?= number_format(llama_research_pilot_reservation()/1000000,2) ?>.</p>
            <?php endif; ?>
            <details><summary>Evidence to send</summary>
                <?php foreach ($context['sources'] as $source): ?>
                    <h4><?= moderation_e($source['label']) ?></h4><p><?= nl2br(moderation_e($source['text'])) ?></p>
                <?php endforeach; ?>
            </details>
            <?php if ($canRun && $nonce!==''): ?>
                <form method="post" action="/research-rates-ai.php?id=<?= $placeId ?>&amp;evidence=<?= rawurlencode($evidenceId) ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="nonce" value="<?= moderation_e($nonce) ?>">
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
        <p><a href="/research-scout.php">Research Scout settings and usage</a></p>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
