<?php
declare(strict_types=1);
$pendingGroups=array_filter($duplicateGroups,static fn(array $g):bool=>
    count($g)>1 && count(array_filter($g,static fn(array $r):bool=>!$r['retained']))>0);
if (!$pendingGroups) return;
$recommendations=[];
foreach ($pendingGroups as $g) {
    $keep=llama_ridb_reconciliation_recommend($g);
    $recommendations[]=[
        'id'=>$keep['id'],'name'=>$keep['name'],'loop'=>$keep['loop'],
        'source_count'=>count($g),'photos'=>array_sum(array_column($g,'photos')),
        'members'=>$g,
    ];
}
usort($recommendations,static fn($a,$b)=>strnatcasecmp($a['loop'].' '.$a['name'],$b['loop'].' '.$b['name']));
?>
<link rel="stylesheet" href="https://llamascout.com/css/admin/pages/ridb-reconciliation.css?v=<?= (int)filemtime(dirname(__DIR__,2).'/css/admin/pages/ridb-reconciliation.css') ?>">
<section class="admin-panel ridb-reconciliation" id="ridb-site-reconciliation"
    data-ridb-reconciliation data-endpoint="<?= moderation_e($inspectionReturn) ?>"
    data-csrf="<?= moderation_e(moderation_csrf_token()) ?>">
    <header class="admin-panel-header">
        <div><p>Site inventory cleanup</p><h2>Reconcile duplicate Sites</h2></div>
    </header>
    <div class="ridb-reconcile-stats">
        <div><strong><?= count($recommendations) ?></strong><span>Candidate groups</span></div>
        <div><strong data-count-ready>0</strong><span>Ready to merge</span></div>
        <div><strong data-count-blocked>0</strong><span>Needs attention</span></div>
        <div><strong data-count-merged>0</strong><span>Merged</span></div>
    </div>
    <?php if (!$sourceLinksReady || !$siteIdentityLoopReady): ?>
        <p>Existing Site identity migrations must be installed before merging.</p>
    <?php else: ?>
        <p>Check the entire inventory first. The system recommends a Site to keep, verifies GPS and stored data, and preserves all photos. Only verified groups can be merged together.</p>
        <div class="ridb-reconcile-policy">
            <label for="ridb-reconcile-policy"><strong>Which inventory is correct?</strong></label>
            <select id="ridb-reconcile-policy" data-policy>
                <option value="compare">Compare all source records</option>
                <option value="current_prefix">Keep letter-prefixed Sites (current listing verified)</option>
            </select>
            <p data-policy-help hidden>Use this only after checking the current campground listing. Matching older numeric and Electric records will be retired; their original data is retained in source history. Current Site answers and GPS stay unchanged. Unmatched Sites and protected records will not be removed.</p>
            <label data-policy-confirm-wrap hidden><input type="checkbox" data-policy-confirm> I verified that the letter-prefixed records are the current inventory for this campground.</label>
        </div>
        <div class="ridb-reconcile-actions">
            <button type="button" class="admin-button" data-scan>Check all groups</button>
            <button type="button" class="admin-button" data-apply disabled>Merge selected Sites</button>
            <button type="button" class="admin-button is-secondary" data-stop hidden>Stop after current group</button>
        </div>
        <progress data-progress value="0" max="<?= count($recommendations) ?>" aria-label="Reconciliation progress"></progress>
        <p role="status" aria-live="polite" data-status>Nothing has been changed.</p>
        <div class="ridb-reconcile-results" data-results hidden>
            <details open data-ready-panel>
                <summary><strong>Ready to merge</strong> <span data-ready-total></span></summary>
                <div class="ridb-reconcile-selection">
                    <button type="button" class="admin-button is-secondary" data-select-all>Select all</button>
                    <button type="button" class="admin-button is-secondary" data-clear>Clear selection</button>
                </div>
                <div class="ridb-reconcile-grid" data-ready></div>
            </details>
            <details data-blocked-panel>
                <summary><strong>Needs attention</strong> <span data-blocked-total></span></summary>
                <div class="ridb-reconcile-grid" data-blocked></div>
            </details>
            <details data-merged-panel>
                <summary><strong>Completed</strong> <span data-merged-total></span></summary>
                <div class="ridb-reconcile-grid" data-merged></div>
            </details>
        </div>
        <script type="application/json" data-groups><?= json_encode($recommendations,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
        <script defer src="https://llamascout.com/js/admin/ridb-reconciliation.js?v=<?= (int)filemtime(dirname(__DIR__,2).'/js/admin/ridb-reconciliation.js') ?>"></script>
    <?php endif; ?>
</section>
