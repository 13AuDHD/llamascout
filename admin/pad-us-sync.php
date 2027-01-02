<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/pad-us-sync.php';
require_once __DIR__ . '/_dashboard.php';

$adminUser = moderation_require_admin();
$mainDb = db();
$referenceDb = reference_db();
$states = llama_pad_us_states();
$source = llama_pad_us_source($referenceDb);
$issueCount = llama_pad_us_issue_count($referenceDb);
$tab = ($_GET['tab'] ?? '') === 'history' ? 'history' : 'states';
$stateFilter = strtoupper(trim((string) ($_GET['state'] ?? '')));
if (!isset($states[$stateFilter])) $stateFilter = '';
$stateRows = $tab === 'states' ? llama_pad_us_state_overview($referenceDb, (int) $source['id']) : [];
$history = $tab === 'history' ? llama_pad_us_run_history($referenceDb, (int) $source['id'], $stateFilter, (int) ($_GET['page'] ?? 1)) : ['rows'=>[], 'total'=>0, 'page'=>1, 'pages'=>1];
$complete = count(array_filter($stateRows, static fn(array $row): bool => ($row['latest']['status'] ?? '') === 'completed'));
$withUnits = count(array_filter($stateRows, static fn(array $row): bool => $row['units'] > 0));
$unitTotal = array_sum(array_column($stateRows, 'units'));
$historyUrl = static fn(int $page): string => '/pad-us-sync.php?' . http_build_query(['tab'=>'history','state'=>$stateFilter,'page'=>$page]);
$statusClass = static fn(string $status): string => match ($status) {
    'completed' => 'is-completed', 'running','partial' => 'is-working', 'failed' => 'is-failed', default => 'is-missing',
};
$statusLabel = static fn(string $status): string => $status === '' ? 'Never synced' : ucwords(str_replace('_',' ',$status));
$stats = admin_dashboard_stats($mainDb);
$adminNavCounts = [
    'new_places' => $stats['new_places'], 'updates' => $stats['updates'],
    'reports' => $stats['reports'], 'orders' => $stats['orders'], 'scout_reviews' => $stats['scout_reviews'],
];
$adminPageTitle = 'PAD-US Sync';
$adminPageEyebrow = 'Map Data';
$adminActiveNav = 'pad-us';
require __DIR__ . '/_header.php';
?>

<div class="pad-sync-root">
<nav class="pad-sync-tabs" aria-label="PAD-US views">
    <a class="admin-button <?= $tab === 'states' ? '' : 'is-secondary' ?>" href="/pad-us-sync.php" <?= $tab === 'states' ? 'aria-current="page"' : '' ?>>States</a>
    <a class="admin-button <?= $tab === 'history' ? '' : 'is-secondary' ?>" href="/pad-us-sync.php?tab=history" <?= $tab === 'history' ? 'aria-current="page"' : '' ?>>Run History</a>
    <a class="admin-button is-secondary" href="/pad-us-units.php?state=CO">Browse Reference Units</a>
    <a class="admin-button is-secondary" href="/pad-us-classifications.php?state=CO">Review Classifications</a>
</nav>
<?php if ($tab === 'states'): ?>
<div class="pad-sync-summary">
    <div><span>Saved source version</span><strong><?= moderation_e((string) ($source['version'] ?? 'PAD-US')) ?></strong>
        <button class="admin-button is-secondary pad-latest-button" type="button" data-pad-us-latest>PAD-US Latest</button>
        <small class="pad-latest-status" data-pad-us-latest-status role="status" aria-live="polite">Live source not checked.</small>
    </div>
    <div><span>States completed</span><strong><?= $complete ?> / <?= count($states) ?></strong></div>
    <div><span>States with reference units</span><strong><?= $withUnits ?> / <?= count($states) ?></strong></div>
    <div><span>Active reference units</span><strong><?= number_format($unitTotal) ?></strong></div>
</div>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Reference data</p><h2>PAD-US Synchronization</h2></div><span><?= number_format($issueCount) ?> unresolved sync issues</span></header>
    <form class="pad-sync-controls" data-pad-us-sync-form>
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <div class="pad-sync-control-row">
            <label><span>State</span><select name="state_code" required data-pad-us-state>
                <option value="">Choose a state...</option>
                <option value="ALL">All 50 states</option>
                <?php foreach ($states as $code => $name): ?><option value="<?= moderation_e($code) ?>"><?= moderation_e($name) ?></option><?php endforeach; ?>
            </select></label>
            <button class="admin-button" type="submit" data-pad-us-start>Start synchronization</button>
            <button class="admin-button is-secondary" type="button" data-pad-us-stop hidden>Stop after this batch</button>
        </div>
        <p class="pad-sync-muted">Reference data only; no Llama Scout Places are created. Keep this page open during synchronization.</p>
        <div data-pad-us-progress hidden>
            <p><strong data-pad-us-progress-title>Preparing synchronization...</strong></p>
            <progress value="0" max="100" data-pad-us-progress-bar></progress>
            <p data-pad-us-progress-text>Waiting...</p>
        </div>
        <div class="admin-user-notice is-error" role="alert" data-pad-us-error hidden></div>
        <div class="admin-user-notice is-success" role="status" data-pad-us-success hidden></div>
    </form>
</section>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>State coverage</p><h2>PAD-US Dataset Status</h2></div><span>All <?= count($states) ?> states · A–Z</span></header>
    <div class="pad-sync-table-wrap">
        <table class="pad-sync-table pad-sync-states">
            <thead><tr><th>State</th><th>Status</th><th>Source rows</th><th>Active units</th><th>Last completed</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($stateRows as $row): $code=$row['state_code']; $run=$row['latest']; $status=(string)($run['status']??''); ?>
                <tr>
                    <th scope="row"><?= moderation_e($row['name']) ?> <small><?= moderation_e($code) ?></small></th>
                    <td data-label="Status"><span class="pad-sync-pill <?= $statusClass($status) ?>"><?= moderation_e($statusLabel($status)) ?></span></td>
                    <td data-label="Source rows"><?php if ($run): ?><?= number_format((int)$run['rows_processed']) ?> / <?= number_format((int)$run['source_rows']) ?><?php if ((int)$run['rows_skipped'] > 0): ?><small><?= number_format((int)$run['rows_skipped']) ?> skipped</small><?php endif; ?><?php else: ?>—<?php endif; ?></td>
                    <td data-label="Active units"><?= number_format($row['units']) ?></td>
                    <td data-label="Last completed"><?= $row['last_completed'] ? moderation_e(llama_format_viewer_datetime((string)$row['last_completed'])) : '—' ?></td>
                    <td data-label="Actions"><div class="pad-sync-actions">
                        <a class="admin-button is-secondary" href="/pad-us-units.php?state=<?= rawurlencode($code) ?>">Browse</a>
                        <?php if ($run && in_array($status,['running','partial','failed'],true)): ?>
                            <button class="admin-button is-secondary" type="button" data-pad-us-resume data-run-id="<?= (int)$run['id'] ?>" data-state-code="<?= moderation_e($code) ?>">Resume</button>
                        <?php endif; ?>
                        <a class="admin-button is-secondary" href="/pad-us-sync.php?tab=history&amp;state=<?= rawurlencode($code) ?>">History</a>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<script defer src="<?= moderation_e($siteUrl . '/js/admin/pad-us-sync.js') ?>?v=<?= (int) filemtime(dirname(__DIR__).'/js/admin/pad-us-sync.js') ?>"></script>
<?php else: ?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>History</p><h2>PAD-US Runs</h2></div><span><?= number_format($history['total']) ?> runs · Page <?= $history['page'] ?> of <?= $history['pages'] ?></span></header>
    <form class="pad-sync-controls pad-sync-control-row" method="get" action="/pad-us-sync.php">
        <input type="hidden" name="tab" value="history">
        <label><span>State</span><select name="state"><option value="">All states</option><?php foreach ($states as $code=>$name): ?><option value="<?= moderation_e($code) ?>" <?= $stateFilter === $code ? 'selected' : '' ?>><?= moderation_e($name) ?></option><?php endforeach; ?></select></label>
        <button class="admin-button" type="submit">Filter</button><a class="admin-button is-secondary" href="/pad-us-sync.php?tab=history">Clear</a>
    </form>
    <?php if (!$history['rows']): ?><div class="admin-empty-state"><p>No matching PAD-US synchronization runs.</p></div><?php else: ?>
    <div class="pad-sync-table-wrap"><table class="pad-sync-table pad-sync-history"><thead><tr><th>State / run</th><th>Status</th><th>Source rows</th><th>Reference units</th><th>Last message</th></tr></thead><tbody>
    <?php foreach ($history['rows'] as $run): $code=(string)$run['state_code']; $status=(string)$run['status']; $message=trim((string)($run['last_message']??'')); if ($status==='completed' && preg_match('/^PAD-US (?:reference )?synchronization completed\.?$/i',$message)) $message='Completed'; $short=mb_strimwidth($message,0,90,'…'); ?>
        <tr>
            <th scope="row"><?= moderation_e($states[$code]??$code) ?><small>Run #<?= (int)$run['id'] ?> · <?= moderation_e(llama_format_viewer_datetime((string)$run['started_at'])) ?></small></th>
            <td data-label="Status"><span class="pad-sync-pill <?= $statusClass($status) ?>"><?= moderation_e($statusLabel($status)) ?></span></td>
            <td data-label="Source rows"><?= number_format((int)$run['rows_processed']) ?> / <?= number_format((int)$run['source_rows']) ?><small><?= number_format((int)$run['rows_skipped']) ?> skipped</small></td>
            <td data-label="Reference units"><?= number_format((int)$run['units_created']) ?> new<small><?= number_format((int)$run['units_updated']) ?> updated</small></td>
            <td data-label="Last message"><?php if ($short !== $message): ?><details><summary><?= moderation_e($short) ?></summary><p><?= moderation_e($message) ?></p></details><?php else: ?><?= moderation_e($message ?: '—') ?><?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <nav class="pad-sync-controls pad-sync-actions" aria-label="PAD-US run pages">
        <?php if ($history['page'] > 1): ?><a class="admin-button is-secondary" href="<?= moderation_e($historyUrl($history['page'] - 1)) ?>">Previous</a><?php endif; ?>
        <?php for ($page=1; $page <= $history['pages']; $page++): ?>
            <?php if ($page === $history['page']): ?><span class="admin-button" aria-current="page"><?= $page ?></span><?php elseif ($page === 1 || $page === $history['pages'] || abs($page-$history['page']) <= 2): ?><a class="admin-button is-secondary" href="<?= moderation_e($historyUrl($page)) ?>"><?= $page ?></a><?php elseif ($page === $history['page'] - 3 || $page === $history['page'] + 3): ?><span aria-hidden="true">…</span><?php endif; ?>
        <?php endfor; ?>
        <?php if ($history['page'] < $history['pages']): ?><a class="admin-button is-secondary" href="<?= moderation_e($historyUrl($history['page'] + 1)) ?>">Next</a><?php endif; ?>
    </nav>
    <?php endif; ?>
</section>
<?php endif; ?>
</div>
<script defer src="<?= moderation_e($siteUrl . '/js/admin/pad-us-review-loading.js') ?>?v=<?= (int) filemtime(dirname(__DIR__) . '/js/admin/pad-us-review-loading.js') ?>"></script>
<?php require __DIR__ . '/_footer.php'; ?>
