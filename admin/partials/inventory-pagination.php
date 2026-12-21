<?php if (($inventoryPagination['pages'] ?? 1) > 1): ?>
    <?php
    $currentPage = $inventoryPagination['page'];
    $lastPage = $inventoryPagination['pages'];
    $visiblePages = array_unique(array_merge([1], range(max(1, $currentPage - 2), min($lastPage, $currentPage + 2)), [$lastPage]));
    sort($visiblePages);
    $pageUrl = static fn (int $number): string => admin_inventory_page_url($inventoryPath, $inventoryPageQuery, $number);
    ?>
    <nav class="admin-user-filter-actions" aria-label="<?= moderation_e($inventoryName) ?> inventory pages">
        <?php if ($currentPage > 1): ?>
            <a class="admin-button is-muted" href="<?= moderation_e($pageUrl($currentPage - 1)) ?>" rel="prev">Previous</a>
        <?php endif; ?>
        <?php $previousShownPage = 0; ?>
        <?php foreach ($visiblePages as $pageNumber): ?>
            <?php if ($pageNumber > $previousShownPage + 1): ?><span aria-hidden="true">&hellip;</span><?php endif; ?>
            <?php if ($pageNumber === $currentPage): ?>
                <span class="admin-button" aria-current="page" aria-label="Page <?= $pageNumber ?>"><?= $pageNumber ?></span>
            <?php else: ?>
                <a class="admin-button is-muted" href="<?= moderation_e($pageUrl($pageNumber)) ?>" aria-label="Page <?= $pageNumber ?>"><?= $pageNumber ?></a>
            <?php endif; ?>
            <?php $previousShownPage = $pageNumber; ?>
        <?php endforeach; ?>
        <?php if ($currentPage < $lastPage): ?>
            <a class="admin-button is-muted" href="<?= moderation_e($pageUrl($currentPage + 1)) ?>" rel="next">Next</a>
        <?php endif; ?>
    </nav>
<?php endif; ?>
