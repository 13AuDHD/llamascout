<section class="admin-panel admin-user-filter-panel">

<form class="admin-place-filters<?= !empty($inventorySwitch) ? ' has-inventory-switch' : '' ?>" method="get">
    <?php foreach (($inventoryHiddenFields ?? []) as $field => $value): ?>
        <input type="hidden" name="<?= moderation_e($field) ?>" value="<?= moderation_e($value) ?>">
    <?php endforeach; ?>
    <label class="admin-user-search">
        <span>Search <?= moderation_e($inventoryName) ?>s</span>
        <div>
            <i aria-hidden="true"><?= llama_icon('search') ?></i>
            <input type="search" name="q" value="<?= moderation_e($search) ?>"
                placeholder="<?= moderation_e($searchPlaceholder) ?>">
        </div>
    </label>

    <label>
        <span><?= moderation_e($filterLabel) ?></span>
        <select name="<?= moderation_e($filterName) ?>">
            <option value=""><?= moderation_e($filterPlaceholder) ?></option>
            <?php foreach ($filterOptions as $option => $label): ?>
                <option value="<?= moderation_e($option) ?>" <?= $filterValue === $option ? 'selected' : '' ?>>
                    <?= moderation_e($label) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>

    <label>
        <span>State</span>
        <select name="state">
            <option value="">All states</option>
            <?php foreach ($states as $option): ?>
                <option value="<?= moderation_e($option) ?>" <?= $state === $option ? 'selected' : '' ?>>
                    <?= moderation_e($option) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>

    <?php foreach (($inventoryExtraFilters ?? []) as $extraFilter): ?>
        <label>
            <span><?= moderation_e($extraFilter['label']) ?></span>
            <select name="<?= moderation_e($extraFilter['name']) ?>">
                <?php foreach ($extraFilter['options'] as $option => $label): ?>
                    <option value="<?= moderation_e($option) ?>" <?= $extraFilter['value'] === $option ? 'selected' : '' ?>><?= moderation_e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    <?php endforeach; ?>
    <div class="admin-user-filter-actions">
        <button class="admin-button" type="submit">Filter</button>
        <a class="admin-button is-muted" href="<?= moderation_e($inventoryUrl) ?>">Clear</a>
        <?php if (!empty($inventorySwitch)): ?>
            <a class="admin-button is-muted" href="<?= moderation_e($inventorySwitch['url']) ?>"><?= moderation_e($inventorySwitch['label']) ?></a>
        <?php endif; ?>
    </div>
</form>

</section>

<section class="admin-panel">

<header class="admin-panel-header">
    <div>
        <p>Canonical <?= moderation_e($inventoryName) ?> Database</p>
        <h2>
            <?php if ($inventoryRows && isset($inventoryPagination['total'])): ?>
                <?= number_format($inventoryPagination['offset'] + 1) ?>–<?= number_format($inventoryPagination['offset'] + count($inventoryRows)) ?>
                of <?= number_format($inventoryPagination['total']) ?> <?= moderation_e($inventoryName) ?>s
            <?php else: ?>
                <?= number_format(count($inventoryRows)) ?> <?= moderation_e($inventoryName) ?>s shown
            <?php endif; ?>
        </h2>
    </div>

    <a class="admin-button" href="<?= moderation_e($submissionsUrl) ?>">Review new submissions</a>
</header>

<?php if (!$inventoryRows): ?>

<div class="admin-empty-state">
    <i aria-hidden="true"><?= llama_icon('map') ?></i>
    <h3>No <?= moderation_e($inventoryName) ?>s found.</h3>
    <p>Try changing the current filters.</p>
</div>

<?php else: ?>

<?php require __DIR__ . '/inventory-pagination.php'; ?>
<div class="admin-place-list">
<?php foreach ($inventoryRows as $row): ?>
    <?php
    $services = $row['services'] ?? [];
    $location = implode(' · ', array_filter($row['location']));
    ?>
    <article class="admin-place-list-card<?= $services ? ' has-service-pills' : '' ?>"<?= isset($row['archive_url']) ? ' id="resource-row-' . (int) $row['id'] . '"' : '' ?>>
        <?php $imageStatus = is_array($row['image_status'] ?? null) ? $row['image_status'] : null; ?>
        <div class="admin-place-list-image<?= $imageStatus ? ' is-' . moderation_e($imageStatus['state']) : '' ?>"
             <?= $imageStatus ? 'title="' . moderation_e($imageStatus['title']) . '"' : '' ?>
             <?= $imageStatus && $imageStatus['partner_id'] > 0
                ? 'data-partner-id="' . (int) $imageStatus['partner_id'] . '"' : '' ?>
             <?= $imageStatus && $imageStatus['partner_color'] !== ''
                ? 'data-partner-color="' . moderation_e($imageStatus['partner_color']) . '"' : '' ?>>
            <?php if ($row['image_url'] !== ''): ?>
                <img src="<?= moderation_e($row['image_url']) ?>" alt="" loading="lazy">
            <?php else: ?>
                <i aria-hidden="true"><?= llama_icon('photo') ?></i>
            <?php endif; ?>
            <?php if ($imageStatus && $imageStatus['badge'] !== ''): ?>
                <span class="admin-place-image-badge" aria-label="<?= moderation_e($imageStatus['title']) ?>">
                    <?= moderation_e($imageStatus['badge']) ?>
                </span>
            <?php endif; ?>
        </div>

        <div class="admin-place-list-main">
            <div class="admin-place-list-heading">
                <div>
                    <span><?php if (isset($row['resource_relationship'])): ?><i aria-hidden="true" style="color:<?= $row['resource_relationship'] === 'linked' ? '#9765cb' : '#147f83' ?>"><?= llama_icon('map-pin') ?></i> <?php endif; ?><?= moderation_e($inventoryName) ?> #<?= (int) $row['id'] ?></span>
                    <h2><?= moderation_e($row['name']) ?></h2>
                </div>
                <?php if ($services): ?>
                    <div class="admin-resource-list-badges">
                <?php endif; ?>
                <span class="admin-status-pill" data-status-tone="<?= moderation_e($row['status_tone']) ?>">
                    <?= moderation_e($row['status']) ?>
                </span>
                <?php if ($services): ?>
                        <ul class="admin-resource-list-services" aria-label="Services">
                            <?php foreach ($services as $service): ?>
                                <li title="<?= moderation_e($service) ?>"><?= moderation_e($service) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </div>

            <p<?= $services && $location !== '' ? ' title="' . moderation_e($location) . '"' : '' ?>><?= moderation_e($location) ?></p>

            <div class="admin-place-list-facts">
                <?php foreach ($row['facts'] as $fact): ?>
                    <span<?= !empty($fact['alert']) ? ' class="has-alert"' : '' ?>>
                        <?php if (!empty($fact['icon'])): ?>
                            <i aria-hidden="true"><?= llama_icon($fact['icon']) ?></i>
                        <?php endif; ?>
                        <?= moderation_e($fact['text']) ?>
                    </span>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="admin-place-list-actions">
            <a class="admin-button" href="<?= moderation_e($row['manage_url']) ?>">Manage</a>
            <?php if ($row['view_url'] !== ''): ?>
                <a class="admin-button is-muted" href="<?= moderation_e($row['view_url']) ?>" target="_blank" rel="noopener">View</a>
            <?php endif; ?>
            <?php if (!empty($row['rates_closures_url'])): ?>
                <a class="admin-button is-muted" href="<?= moderation_e($row['rates_closures_url']) ?>">Rates &amp; Closures</a>
            <?php endif; ?>
            <?php if (!empty($row['restore_url'])): ?>
                <form method="post" action="<?= moderation_e($row['restore_url']) ?>"
                    onsubmit="return confirm('Unarchive this Resource and return it to active inventory?');">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="resource_action" value="restore">
                    <input type="hidden" name="resource_id" value="<?= (int) $row['id'] ?>">
                    <input type="hidden" name="inventory_restore" value="1">
                    <button class="admin-button is-muted" type="submit"
                        aria-label="Unarchive <?= moderation_e($row['name']) ?>">Unarchive</button>
                </form>
            <?php endif; ?>
            <?php if (!empty($row['archive_url'])): ?>
                <form method="post" action="<?= moderation_e($row['archive_url']) ?>"
                    onsubmit="return confirm('Archive this Resource? You can restore it from Archived Resources.');">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="resource_action" value="deactivate">
                    <input type="hidden" name="resource_id" value="<?= (int) $row['id'] ?>">
                    <input type="hidden" name="inventory_archive" value="1">
                    <input type="hidden" name="return_resource_id" value="<?= (int) ($row['return_resource_id'] ?? 0) ?>">
                    <button class="admin-button is-muted" type="submit"
                        aria-label="Archive <?= moderation_e($row['name']) ?>">Archive</button>
                </form>
            <?php endif; ?>
        </div>
    </article>
<?php endforeach; ?>
</div>
<?php require __DIR__ . '/inventory-pagination.php'; ?>

<?php endif; ?>

</section>
