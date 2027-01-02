<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/pad-us-sync.php';
require_once dirname(__DIR__) . '/app/pad-us-review.php';
require_once __DIR__ . '/_dashboard.php';

$adminUser =
    moderation_require_admin();

$mainDb = db();
$referenceDb = reference_db();

$states =
    llama_pad_us_states();

$stateCode =
    strtoupper(
        trim(
            (string) (
                $_GET['state']
                ?? 'CO'
            )
        )
    );

if (
    $stateCode !== ''
    && !isset(
        $states[$stateCode]
    )
) {
    $stateCode = 'CO';
}

$rows =
    llama_pad_us_review_classifications(
        $referenceDb,
        $stateCode
    );

$propertyTypes =
    llama_pad_us_review_property_types(
        $mainDb
    );

$stats =
    admin_dashboard_stats(
        $mainDb
    );

$adminNavCounts = [
    'new_places' =>
        $stats['new_places'],
    'updates' =>
        $stats['updates'],
    'reports' =>
        $stats['reports'],
    'orders' =>
        $stats['orders'],
    'scout_reviews' =>
        $stats['scout_reviews'],
];

$adminPageTitle =
    'PAD-US Classifications';

$adminPageEyebrow =
    'Map Data';

$adminActiveNav =
    'pad-us';

$typeNames = array_column($propertyTypes,'name','slug');
$reviewedCount = count(array_filter($rows,static fn(array $row): bool => (int)($row['reviewed']??0)===1));
require __DIR__ . '/_header.php';
?>
<div class="pad-sync-root pad-review">
    <nav class="pad-sync-tabs" aria-label="PAD-US views">
        <a class="admin-button is-secondary" href="/pad-us-sync.php">PAD-US Sync</a>
        <a class="admin-button is-secondary" href="/pad-us-units.php?state=<?= rawurlencode($stateCode) ?>">Browse Reference Units</a>
        <a class="admin-button" aria-current="page" href="/pad-us-classifications.php?state=<?= rawurlencode($stateCode) ?>">Review Classifications</a>
    </nav>
    <?php if (isset($_GET['saved'])): ?><div class="admin-user-notice is-success" role="status">Classification saved.</div><?php endif; ?>
    <?php if (trim((string)($_GET['error']??'')) !== ''): ?><div class="admin-user-notice is-error" role="alert"><?= moderation_e((string)$_GET['error']) ?></div><?php endif; ?>
    <section class="admin-panel">
        <header class="admin-panel-header"><div><p>Reference taxonomy</p><h2>PAD-US Classifications</h2></div><span><?= number_format(count($rows)) ?> designations · <?= number_format($reviewedCount) ?> reviewed</span></header>
        <form class="pad-sync-controls pad-sync-control-row" method="get">
            <label><span>State</span><select name="state">
                <option value="">All states</option>
                <?php foreach ($states as $code=>$name): ?><option value="<?= moderation_e($code) ?>" <?= $stateCode === $code ? 'selected' : '' ?>><?= moderation_e($name) ?></option><?php endforeach; ?>
            </select></label>
            <button class="admin-button" type="submit">Filter</button>
        </form>
        <p class="pad-review-note">State filters limit the displayed reference units. Classification mappings apply to the designation across all states.</p>
    </section>
    <section class="admin-panel">
    <?php if (!$rows): ?><div class="admin-empty-state"><p>No PAD-US classifications found.</p></div><?php else: ?>
        <div class="pad-sync-table-wrap">
            <table class="pad-sync-table pad-review-classifications">
                <thead><tr><th>PAD-US designation</th><th>Units</th><th>Unmapped</th><th>Classification</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row):
                    $currentSlug=trim((string)($row['property_type_slug']??''));
                    $currentReviewed=(int)($row['reviewed']??0)===1;
                    $currentSurface=(int)($row['surface_in_place_form']??0)===1;
                    $currentMode=!$currentReviewed?'pending':($currentSlug!==''?'mapped':'reference_only');
                    $modeLabel=match($currentMode){'mapped'=>'Mapped','reference_only'=>'Reference only',default=>'Not reviewed'};
                    $designation=(string)($row['source_designation']??'');
                    $designationCode=trim((string)($row['source_designation_code']??''));
                ?>
                    <tr>
                        <th scope="row"><?= moderation_e($designation) ?><?php if ($designationCode!==''): ?><small>Code: <?= moderation_e($designationCode) ?></small><?php endif; ?></th>
                        <td data-label="Units"><?= number_format((int)($row['unit_count']??0)) ?></td>
                        <td data-label="Unmapped"><?= number_format((int)($row['unmapped_count']??0)) ?></td>
                        <td data-label="Classification">
                            <div class="pad-review-classification-summary">
                                <div><span class="pad-sync-pill <?= $currentReviewed?'is-completed':'is-working' ?>"><?= moderation_e($modeLabel) ?></span>
                                <?php if ($currentSlug!==''): ?><strong><?= moderation_e($typeNames[$currentSlug]??$currentSlug) ?></strong><?php endif; ?>
                                <small><?= $currentSurface?'Shown in Place form':'Not shown in Place form' ?></small></div>
                                <details class="pad-review-editor">
                                    <summary class="admin-button is-secondary">Edit</summary>
                                    <form method="post" action="/pad-us-classification-save.php" class="pad-review-edit-form">
                                        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                                        <input type="hidden" name="state" value="<?= moderation_e($stateCode) ?>">
                                        <input type="hidden" name="designation" value="<?= moderation_e($designation) ?>">
                                        <input type="hidden" name="designation_code" value="<?= moderation_e($designationCode) ?>">
                                        <label><span>Action</span><select name="mode">
                                            <option value="pending" <?= $currentMode==='pending'?'selected':'' ?>>Not reviewed</option>
                                            <option value="reference_only" <?= $currentMode==='reference_only'?'selected':'' ?>>Keep reference-only</option>
                                            <option value="mapped" <?= $currentMode==='mapped'?'selected':'' ?>>Map to Llama Scout property type</option>
                                        </select></label>
                                        <label><span>Property type</span><select name="property_type_slug">
                                            <option value="">Choose a property type...</option>
                                            <?php foreach ($propertyTypes as $type): ?><option value="<?= moderation_e((string)$type['slug']) ?>" <?= $currentSlug === (string)$type['slug'] ? 'selected' : '' ?>><?= moderation_e((string)$type['name']) ?></option><?php endforeach; ?>
                                        </select></label>
                                        <label class="pad-review-check"><input type="checkbox" name="surface_in_place_form" value="1" <?= $currentSurface?'checked':'' ?>> Allow this classification to surface in the Llama Scout Place form</label>
                                        <label class="pad-review-wide"><span>Notes</span><input type="text" name="notes" value="<?= moderation_e((string)($row['notes']??'')) ?>" placeholder="Optional internal note"></label>
                                        <p class="pad-review-note">Affects this PAD-US designation in every state.</p>
                                        <button class="admin-button" type="submit">Save classification</button>
                                    </form>
                                </details>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    </section>
</div>
<script defer src="<?= moderation_e($siteUrl . '/js/admin/pad-us-review-loading.js') ?>?v=<?= (int) filemtime(dirname(__DIR__) . '/js/admin/pad-us-review-loading.js') ?>"></script>
<?php require __DIR__ . '/_footer.php'; ?>
