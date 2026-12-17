<?php
declare(strict_types=1);

// Shared results view. The caller loads the authenticated, Place-bound saved
// run and its review state. All writes go through research-review.php.
$researchRows = $researchReviewReady ? $researchProposals : ($researchResult['proposals'] ?? []);
$available = ['place'=>[], 'all_sites'=>[], 'site'=>[]];
$archived = [];
$readOnly = [];
foreach ($researchRows as $hash=>$item) {
    if (!is_array($item) || !isset($available[$item['scope'] ?? ''])) continue;
    $state = $researchStates[$hash] ?? [];
    if (!$researchReviewReady) {
        $readOnly[] = $item;
    } elseif (!empty($state['applied_at']) || ($state['decision'] ?? '') === 'rejected') {
        $archived[$hash] = $item;
    } else {
        $available[$item['scope']][$hash] = $item;
    }
}
$remaining = array_sum(array_map('count',$available));
$found = $remaining + count($archived) + count($readOnly);
$applied = count(array_filter($archived, static fn(array $item,string $hash): bool =>
    !empty($researchStates[$hash]['applied_at']), ARRAY_FILTER_USE_BOTH));
$headings = ['place'=>'Place','all_sites'=>'All Sites','site'=>'Individual Sites'];
$saveActions = ['place'=>'save_place','all_sites'=>'save_all_sites','site'=>'save_individual_sites'];
$saveUrl = $researchRun !== null ? '/research-review.php?id='.$placeId.'&run='.rawurlencode($researchRun['run_id']) : '';
$renderFinding = static function(array $item): void {
    ?>
    <span class="research-finding-name">
        <?php if (($item['scope'] ?? '') === 'site'): ?><span class="research-site-label"><?= moderation_e((string)($item['site_label'] ?? 'Site')) ?></span><?php endif; ?>
        <?= moderation_e((string)($item['label'] ?? 'Answer')) ?>
    </span>
    <strong class="research-finding-value"><?= moderation_e((string)($item['answer_label'] ?? '')) ?></strong>
    <?php
};
$renderEvidence = static function(array $item): void {
    ?>
    <details class="research-evidence">
        <summary><?= !empty($item['supplied_evidence']) ? 'Supplied evidence · review' : (!empty($item['visitor_observation']) ? 'Visitor observation · verify' : (!empty($item['external']) ? 'Web source · verify' : 'View evidence')) ?></summary>
        <p><?= nl2br(moderation_e((string)($item['evidence'] ?? ''))) ?></p>
        <p class="research-secondary"><?= moderation_e((string)($item['source_label'] ?? '')) ?>
            <?php if (!empty($item['visitor_observation'])) require_once dirname(__DIR__,2).'/app/research-scout-visitor.php'; ?>
            <?php if (!empty($item['broad_research'])) require_once dirname(__DIR__,2).'/app/research-scout-broad.php'; ?>
            <?php if (!empty($item['visitor_observation']) && !empty($item['observation_date'])): ?> · Visit <?= moderation_e($item['observation_date']) ?><?php endif; ?>
            <?php if (!empty($item['external']) && (!empty($item['broad_research']) ? llama_research_broad_source_url($item['source_url'] ?? null) : (!empty($item['visitor_observation']) ? llama_research_visitor_source_url($item['source_url'] ?? null) : llama_research_pilot_web_url($item['source_url'] ?? null)))): ?>
                · <a href="<?= moderation_e($item['source_url']) ?>" target="_blank" rel="noopener noreferrer"><?= !empty($item['broad_research']) ? 'Open web source' : (!empty($item['visitor_observation']) ? 'Open visitor source' : 'Open official source') ?></a>
            <?php endif; ?>
        </p>
    </details>
    <?php
};
$rateOnly=$found===0&&!empty($researchResult['rate_screenshot_draft']);
?>
<?php if ($rateOnly): ?>
    <p class="research-secondary">Questionnaire: 0 findings · <?= (int)($researchResult['diagnostics']['supplied_images']??0) ?> screenshots<?= $researchRun!==null?' · '.moderation_e($researchRun['created_at']):'' ?></p>
<?php else: ?>
<div class="research-results-heading">
    <div><h2><?= $found ?> answers found</h2>
        <p class="research-secondary"><?= $researchReviewReady ? $remaining.' available to save · '.$applied.' saved · '.(count($archived)-$applied).' rejected' : 'Read-only findings' ?>
            <?php if ($researchRun !== null): ?> · <?= moderation_e($researchRun['created_at']) ?><?php endif; ?></p>
    </div>
</div>
<?php if (!empty($researchResult['unified_import'])): ?>
    <p class="research-secondary">Import · <?= (int)($researchResult['diagnostics']['supplied_images']??0) ?> screenshots · <?= (int)($researchResult['diagnostics']['images_acknowledged']??0) ?> acknowledged · <?= count($researchResult['rate_screenshot_draft']??[]) ?> rate/calendar rows.<?= !empty($researchResult['web_mode'])?' Web research enabled.':' No web search.' ?></p>
<?php elseif (is_array($researchResult['broad_research'] ?? null)): $broadSummary=$researchResult['broad_research']; ?>
    <p class="research-secondary">Broad web research · <?= (int)($broadSummary['source_count'] ?? 0) ?> eligible source URLs returned by search · <?= (int)($broadSummary['eligible_sites'] ?? 0) ?> Sites with missing eligible questions. Verify findings before saving; search coverage is limited.</p>
<?php endif; ?>
<?php endif; ?>
<?php if (is_array($researchResult['visitor_coverage'] ?? null)): $coverage=$researchResult['visitor_coverage']; ?>
    <p class="research-secondary">Visitor research: <?= moderation_e(match ($coverage['status'] ?? '') {
        'review_text_read'=>!empty($coverage['supplied_text']) ? 'Supplied text processed; original website coverage not verified.' : 'Provider reports reading comment text; complete page coverage not verified.',
        'partial'=>'Partial evidence only; some comments or findings may be missing.',
        default=>'No accessible visitor comment bodies confirmed.',
    }) ?> <?= (int)($coverage['eligible_sites'] ?? 0) ?> eligible Sites; <?= (int)($coverage['excluded_sites'] ?? 0) ?> without eligible unambiguous missing fields. Verify each observation before saving.</p>
<?php endif; ?>
<?php if ($researchReviewError !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($researchReviewError) ?></div><?php endif; ?>
<?php if (!$researchReviewReady && $readOnly): ?>
    <p>These findings are not currently available to save. Open a saved, reviewable run before applying them.</p>
    <?php foreach ($readOnly as $item): ?>
        <article class="research-row"><div class="research-secondary"><?= moderation_e($headings[$item['scope']]) ?></div><div class="research-finding"><?php $renderFinding($item); ?></div><?php $renderEvidence($item); ?></article>
    <?php endforeach; ?>
<?php elseif ($remaining > 0): ?>
    <p class="research-secondary">Review the answers. Existing answers are protected.</p>
    <form method="post" action="<?= moderation_e($saveUrl) ?>" data-research-selection>
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <input type="hidden" name="version" value="<?= moderation_e(llama_research_review_version($researchProposals,$researchStates)) ?>">
        <?php if ($researchReturnToPlace): ?><input type="hidden" name="return_to" value="place"><?php endif; ?>
        <div class="research-savebar">
            <div class="research-selection-tools">
                <strong data-research-count aria-live="polite">0 selected</strong>
                <button type="button" class="research-text-button" data-research-select="all" hidden>Select all</button>
                <button type="button" class="research-text-button" data-research-select="none" hidden>Clear</button>
            </div>
            <div class="research-save-actions">
                <button type="submit" class="admin-button is-muted" name="decision" value="save_selected" data-research-save-selected>Save selected</button>
                <button type="submit" class="admin-button" name="decision" value="save_all">Save all <?= $remaining ?> answers</button>
            </div>
        </div>
        <?php foreach ($available as $scope=>$items): if (!$items) continue; ?>
            <section class="research-group research-group-<?= $scope ?>">
                <header class="research-group-heading">
                    <div><h3><?= moderation_e($headings[$scope]) ?> <span class="research-count"><?= count($items) ?></span></h3>
                        <?php if ($scope === 'all_sites'): ?><p class="research-secondary"><?= (int)$researchRun['site_count'] ?> Sites at research time; only eligible missing answers will be filled.</p><?php endif; ?></div>
                    <button type="submit" class="admin-button is-muted" name="decision" value="<?= $saveActions[$scope] ?>">Save <?= moderation_e($headings[$scope]) ?> answers</button>
                </header>
                <?php foreach ($items as $hash=>$item): ?>
                    <article class="research-row">
                        <label class="research-finding">
                            <input type="checkbox" name="selected[]" value="<?= moderation_e($hash) ?>" data-research-choice>
                            <?php $renderFinding($item); ?>
                        </label>
                        <?php $renderEvidence($item); ?>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
        <details class="research-disclosure"><summary>Other review actions</summary>
            <button class="admin-button is-muted" type="submit" name="decision" value="rejected" data-research-requires-selection>Reject selected answers</button>
            <p class="research-secondary">Rejected findings stay in history.</p>
        </details>
    </form>
<?php elseif (!$found): ?>
    <?php if (!$rateOnly): ?><p>No questionnaire answers found.</p><?php endif; ?>
<?php else: ?>
    <p>All findings reviewed.</p>
<?php endif; ?>
<?php if ($archived): ?>
    <details class="research-disclosure"><summary>Saved and rejected answers (<?= count($archived) ?>)</summary>
        <form method="post" action="<?= moderation_e($saveUrl) ?>">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="version" value="<?= moderation_e(llama_research_review_version($researchProposals,$researchStates)) ?>">
            <?php if ($researchReturnToPlace): ?><input type="hidden" name="return_to" value="place"><?php endif; ?>
            <?php foreach ($archived as $hash=>$item): $saved = !empty($researchStates[$hash]['applied_at']); ?>
                <article class="research-row"><label class="research-finding">
                    <?php if (!$saved): ?><input type="checkbox" name="selected[]" value="<?= moderation_e($hash) ?>"><?php endif; ?>
                    <?php $renderFinding($item); ?>
                </label>
                <span class="research-secondary"><?= moderation_e($headings[$item['scope']]) ?> · <?= $saved ? 'Saved to questionnaire' : 'Rejected' ?></span>
                <?php $renderEvidence($item); ?></article>
            <?php endforeach; ?>
            <?php if ($applied < count($archived)): ?><button class="admin-button is-muted" type="submit" name="decision" value="pending">Restore selected rejected answers</button><?php endif; ?>
        </form>
    </details>
<?php endif; ?>
<?php if ($researchReviewReady && $found): ?>
    <details class="research-disclosure"><summary>Advanced save details</summary>
        <p>View individual save eligibility.</p>
        <p><a href="/research-apply.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($researchRun['run_id']) ?>">Place application details</a> · <a href="/research-apply-sites.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($researchRun['run_id']) ?>">Site application details</a></p>
    </details>
<?php endif; ?>
<script defer src="https://llamascout.com/js/admin/research-results.js?v=<?= (int)filemtime(dirname(__DIR__,2).'/js/admin/research-results.js') ?>"></script>
