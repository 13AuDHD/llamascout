<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-direct-save.php';

$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');
$db = db();
$placeId = filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$runId = is_string($_GET['run'] ?? null) ? $_GET['run'] : '';
$error = '';
$notice = '';
$run = null;
$place = null;
$proposals = [];
$states = [];
$ready = false;
$returnToPlace = ($_POST['return_to'] ?? '') === 'place';
$scopeActions = ['save_place'=>'place','save_all_sites'=>'all_sites','save_individual_sites'=>'site'];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])) {
        $error = 'Your session expired. Reload the review before submitting.';
    } elseif (!is_array($_POST['selected'] ?? []) || !is_string($_POST['decision'] ?? null)
        || !is_string($_POST['version'] ?? null)) {
        $error = 'Invalid review submission.';
    } else {
        try {
            if (!admin_place_get($db,$placeId)) throw new InvalidArgumentException('Place not found.');
            $decision = $_POST['decision'];
            if (in_array($decision,['save_selected','save_all'],true) || isset($scopeActions[$decision])) {
                $out=llama_research_direct_save($db,$placeId,$runId,(int)$adminUser['id'],$_POST['selected']??[],
                    $decision !== 'save_selected',$_POST['version'],$scopeActions[$decision] ?? null);
                $notice=$out['place'].' Place answers and '.$out['site_answers'].' Site answers saved to the questionnaires'
                    .($out['sites'] ? ' across '.$out['sites'].' Sites':'').'. '.$out['remaining'].' selected suggestions not saved.';
                if ($out['errors']) $error=implode(' ',$out['errors']);
                elseif ($out['remaining']) $notice.=' Existing answers, conflicting or inapplicable suggestions were protected.';
                if ($returnToPlace && session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION['research_results_feedback'] = ['place'=>$placeId,'run'=>$runId,
                        'actor'=>(int)$adminUser['id'],'notice'=>$notice,'error'=>$error];
                    header('Location: /research-place.php?id='.$placeId.'&run='.rawurlencode($runId).'#research-results',true,303);
                    exit;
                }
            } else {
            $count = llama_research_review_save($db,$placeId,$runId,(int)$adminUser['id'],$_POST['selected'] ?? [],
                $_POST['decision'],($_POST['confirm_review'] ?? '') === '1',$_POST['version']);
            if ($returnToPlace && session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['research_results_feedback'] = ['place'=>$placeId,'run'=>$runId,
                    'actor'=>(int)$adminUser['id'],'notice'=>$count.' review decisions saved. No questionnaire answers changed.','error'=>''];
                header('Location: /research-place.php?id='.$placeId.'&run='.rawurlencode($runId).'#research-results',true,303);
                exit;
            }
            header('Location: /research-review.php?id='.$placeId.'&run='.$runId.'&saved='.$count,true,303);
            exit;
            }
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = 'Could not complete the save. Reload to check which answers are already saved; no new research is needed.';
        }
    }
}
try {
    $place = admin_place_get($db,$placeId);
    if (!$place) throw new InvalidArgumentException('Place not found.');
    $run = llama_research_run_get($db,$placeId,$runId);
    if (!$run || !is_array($run['result']) || !in_array($run['status'],['completed','partial'],true)) {
        throw new InvalidArgumentException('No reviewable saved research for this Place.');
    }
    $proposals = llama_research_review_proposals($run['result']);
    $states = llama_research_review_states($db,$runId,$proposals);
    $ready = true;
    if (isset($_GET['saved']) && filter_var($_GET['saved'],FILTER_VALIDATE_INT) !== false) {
        $notice = (int)$_GET['saved'].' review decisions saved. No questionnaire answers were changed.';
    }
} catch (InvalidArgumentException $e) {
    if ($error === '') $error = $e->getMessage();
} catch (Throwable $e) {
    if ($error === '') $error = 'Research review unavailable. Verify the Research Scout reviews migration.';
}
$counts = ['pending'=>0,'approved'=>0,'rejected'=>0,'applied'=>0];
$placeApproved = 0;
$siteApproved = 0;
$placeApplied = 0;
$siteApplied = 0;
foreach ($proposals as $hash=>$item) {
    $decision = !empty($states[$hash]['applied_at']) ? 'applied' : ($states[$hash]['decision'] ?? 'pending');
    if ($item['scope'] === 'place' && $decision === 'approved') $placeApproved++;
    if (in_array($item['scope'],['all_sites','site'],true) && $decision === 'approved') $siteApproved++;
    if ($item['scope'] === 'place' && $decision === 'applied') $placeApplied++;
    if (in_array($item['scope'],['all_sites','site'],true) && $decision === 'applied') $siteApplied++;
    if (isset($counts[$decision])) $counts[$decision]++;
}
$adminPageTitle = 'Save research answers';
$adminPageEyebrow = 'Research Scout';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel research-workspace">
    <header class="admin-panel-header research-heading">
        <div><p>Research results</p><h2><?= moderation_e((string)($place['name'] ?? 'Choose a Place')) ?></h2></div>
        <a class="admin-button is-muted" href="/research-place.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($runId) ?>#research-results">Back to Research Place</a>
    </header>
    <div class="admin-panel-body">
        <?php if ($error !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <?php if ($notice !== ''): ?><div class="admin-user-notice is-success" role="status"><?= moderation_e($notice) ?></div><?php endif; ?>
        <?php if ($ready): ?>
            <?php
                $researchResult = $run['result'];
                $researchRun = $run;
                $researchProposals = $proposals;
                $researchStates = $states;
                $researchReviewReady = true;
                $researchReviewError = '';
                $researchReturnToPlace = false;
                require __DIR__ . '/partials/research-answer-results.php';
            ?>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
