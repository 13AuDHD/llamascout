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

$filters =
    llama_pad_us_review_unit_filters(
        $_GET
    );

if (
    $filters['state'] === ''
    && !array_key_exists(
        'state',
        $_GET
    )
) {
    $filters['state'] = 'CO';
}

$result =
    llama_pad_us_review_units(
        $referenceDb,
        $filters
    );

$states =
    llama_pad_us_states();

$propertyTypes =
    llama_pad_us_review_distinct(
        $referenceDb,
        'property_type_slug',
        (string) $filters['state']
    );

$designations =
    llama_pad_us_review_distinct(
        $referenceDb,
        'source_designation',
        (string) $filters['state']
    );

$accessValues =
    llama_pad_us_review_distinct(
        $referenceDb,
        'public_access',
        (string) $filters['state']
    );

$organizations =
    llama_pad_us_review_organizations(
        $referenceDb,
        (string) $filters['state']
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
    'PAD-US Reference Units';

$adminPageEyebrow =
    'Map Data';

$adminActiveNav =
    'pad-us';

$page=(int)$result['page'];
$pages=(int)$result['pages'];
$pageUrl=static fn(int $number):string=>'/pad-us-units.php?'.http_build_query(array_replace($filters,['page'=>$number]));
$pageNumbers=array_values(array_unique(array_merge([1,$pages],range(max(1,$page-2),min($pages,$page+2)))));
sort($pageNumbers);
require __DIR__ . '/_header.php';
?>
<div class="pad-sync-root pad-review">
    <nav class="pad-sync-tabs" aria-label="PAD-US views">
        <a class="admin-button is-secondary" href="/pad-us-sync.php">PAD-US Sync</a>
        <a class="admin-button" aria-current="page" href="/pad-us-units.php?state=<?= rawurlencode((string)$filters['state']) ?>">Browse Reference Units</a>
        <a class="admin-button is-secondary" href="/pad-us-classifications.php?state=<?= rawurlencode((string)$filters['state']) ?>">Review Classifications</a>
    </nav>
    <section class="admin-panel">
        <header class="admin-panel-header"><div><p>Reference database</p><h2><?= number_format((int)$result['total']) ?> reference units</h2></div><span>Page <?= number_format($page) ?> of <?= number_format($pages) ?></span></header>
        <form class="pad-sync-controls" method="get">
            <div class="pad-review-filter-grid">
                <label><span>Search</span><input type="search" name="q" value="<?= moderation_e((string)$filters['q']) ?>" placeholder="Unit, manager, designation..."></label>
                <label><span>State</span><select name="state"><option value="">All states</option><?php foreach($states as $code=>$name): ?><option value="<?= moderation_e($code) ?>" <?= $filters['state']===$code?'selected':'' ?>><?= moderation_e($name) ?></option><?php endforeach; ?></select></label>
                <label><span>Llama Scout property type</span><select name="property_type_slug"><option value="">All mappings</option><?php foreach($propertyTypes as $slug): ?><option value="<?= moderation_e($slug) ?>" <?= $filters['property_type_slug']===$slug?'selected':'' ?>><?= moderation_e($slug) ?></option><?php endforeach; ?></select></label>
                <label><span>PAD-US designation</span><select name="designation"><option value="">All designations</option><?php foreach($designations as $designation): ?><option value="<?= moderation_e($designation) ?>" <?= $filters['designation']===$designation?'selected':'' ?>><?= moderation_e($designation) ?></option><?php endforeach; ?></select></label>
                <label><span>Manager</span><select name="organization_id"><option value="0">All managers</option><?php foreach($organizations as $organization): ?><option value="<?= (int)$organization['id'] ?>" <?= (int)$filters['organization_id']===(int)$organization['id']?'selected':'' ?>><?= moderation_e((string)$organization['name']) ?></option><?php endforeach; ?></select></label>
                <?php if ($accessValues): ?><label><span>Public access</span><select name="access"><option value="">All access values</option><?php foreach($accessValues as $access): ?><option value="<?= moderation_e($access) ?>" <?= $filters['access']===$access?'selected':'' ?>><?= moderation_e($access) ?></option><?php endforeach; ?></select></label><?php endif; ?>
                <label><span>Results per page</span><select name="limit"><?php foreach(array_unique([25,50,100,200,(int)$filters['limit']]) as $limit): ?><option value="<?= $limit ?>" <?= (int)$filters['limit']===$limit?'selected':'' ?>><?= $limit ?></option><?php endforeach; ?></select></label>
                <div class="pad-sync-actions"><button class="admin-button" type="submit">Apply filters</button><a class="admin-button is-secondary" href="/pad-us-units.php?state=CO">Reset to Colorado</a></div>
            </div>
        </form>
    </section>
    <section class="admin-panel">
    <?php if (!$result['rows']): ?><div class="admin-empty-state"><p>No matching PAD-US reference units.</p></div><?php else: ?>
        <?php for ($position=0;$position<2;$position++): ?>
        <?php if ($position===1): ?>
        <div class="pad-sync-table-wrap"><table class="pad-sync-table pad-review-units">
            <thead><tr><th>Reference unit</th><th>Designation &amp; mapping</th><th>Manager</th><th>Access &amp; size</th></tr></thead>
            <tbody>
            <?php foreach ($result['rows'] as $row):
                $local=trim((string)($row['source_local_name']??''));
                $name=trim((string)($row['name']??''));
                $code=trim((string)($row['source_designation_code']??''));
                $mapping=trim((string)($row['property_type_slug']??''));
                $access=trim((string)($row['public_access']??''));
            ?>
            <tr>
                <th scope="row"><strong><?= moderation_e($name) ?></strong><small><?= moderation_e((string)($row['state_code']??'')) ?></small>
                    <?php if ($local!==''&&$local!==$name): ?><small>Local name: <?= moderation_e($local) ?></small><?php endif; ?>
                    <details class="pad-review-source"><summary>Source details</summary><dl>
                        <dt>External ID</dt><dd><?= moderation_e((string)($row['external_id']??'')) ?></dd>
                        <dt>Local designation</dt><dd><?= moderation_e((string)($row['source_local_designation']??'')) ?></dd>
                        <dt>Category</dt><dd><?= moderation_e((string)($row['source_category']??'')) ?></dd>
                        <dt>Source manager</dt><dd><?= moderation_e((string)($row['source_manager_name']??'')) ?></dd>
                    </dl></details>
                </th>
                <td data-label="Designation &amp; mapping"><strong><?= moderation_e((string)($row['source_designation']??'Unknown')) ?></strong><?php if($code!==''): ?><small>Code: <?= moderation_e($code) ?></small><?php endif; ?><small><?= $mapping!==''?moderation_e($mapping):'<span class="pad-sync-pill is-working">Unmapped</span>' ?></small></td>
                <td data-label="Manager"><?= moderation_e((string)($row['organization_name']??$row['source_local_manager']??$row['source_manager_name']??'Unknown')) ?></td>
                <td data-label="Access &amp; size"><strong><?= moderation_e($access?:'Unknown access') ?></strong><small><?= $row['acreage']!==null?number_format((float)$row['acreage'],1).' acres':'Unknown size' ?></small></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
        <nav class="pad-sync-controls pad-sync-actions" aria-label="Reference unit pages">
            <span>Page <?= number_format($page) ?> of <?= number_format($pages) ?></span>
            <?php if($page>1): ?><a class="admin-button is-secondary" href="<?= moderation_e($pageUrl($page-1)) ?>">Previous</a><?php endif; ?>
            <?php $last=0;foreach($pageNumbers as $number): if($last&&$number>$last+1): ?><span aria-hidden="true">…</span><?php endif; ?>
                <?php if($number===$page): ?><span class="admin-button" aria-current="page"><?= $number ?></span><?php else: ?><a class="admin-button is-secondary" href="<?= moderation_e($pageUrl($number)) ?>"><?= $number ?></a><?php endif; ?>
            <?php $last=$number;endforeach; ?>
            <?php if($page<$pages): ?><a class="admin-button is-secondary" href="<?= moderation_e($pageUrl($page+1)) ?>">Next</a><?php endif; ?>
            <form method="get" class="pad-sync-actions pad-review-page-jump">
                <?php foreach($filters as $key=>$value): if($key==='page')continue; ?><input type="hidden" name="<?= moderation_e($key) ?>" value="<?= moderation_e((string)$value) ?>"><?php endforeach; ?>
                <label>Go to page <input type="number" name="page" min="1" max="<?= $pages ?>" value="<?= $page ?>" required></label><button class="admin-button is-secondary" type="submit">Go</button>
            </form>
        </nav>
        <?php endfor; ?>
    <?php endif; ?>
    </section>
</div>
<script defer src="<?= moderation_e($siteUrl . '/js/admin/pad-us-review-loading.js') ?>?v=<?= (int) filemtime(dirname(__DIR__) . '/js/admin/pad-us-review-loading.js') ?>"></script>
<?php require __DIR__ . '/_footer.php'; ?>
