<?php
$page=max(1,(int)($catalog['page']??1));
$pages=max(1,(int)($catalog['pages']??1));
$pageUrl=static fn(int $number):string=>llama_ridb_status_catalog_url(array_replace($filters,['page'=>$number]));
?>
<nav aria-label="RIDB catalog pages" class="admin-user-form-actions" style="flex-wrap:wrap;gap:4px">
    <span>Page <?= number_format($page) ?> of <?= number_format($pages) ?></span>
    <?php if ($page>1): ?><a class="admin-button is-secondary" href="<?= moderation_e($pageUrl($page-1)) ?>">Previous</a><?php endif; ?>
    <?php $last=0; foreach (llama_ridb_browse_page_numbers($page,$pages) as $number): ?>
        <?php if ($last && $number>$last+1): ?><span aria-hidden="true">…</span><?php endif; ?>
        <?php if ($number===$page): ?><span class="admin-button" aria-current="page"><?= $number ?></span>
        <?php else: ?><a class="admin-button is-secondary" href="<?= moderation_e($pageUrl($number)) ?>" aria-label="Page <?= $number ?>"><?= $number ?></a><?php endif; ?>
    <?php $last=$number; endforeach; ?>
    <?php if ($page<$pages): ?><a class="admin-button is-secondary" href="<?= moderation_e($pageUrl($page+1)) ?>">Next</a><?php endif; ?>
    <form method="get" action="/ridb.php" class="admin-user-form-actions">
        <?php foreach (['q','state','type','reservable','status','letter','per_page','show_hidden','with_sites'] as $key): ?>
            <?php if (!empty($filters[$key])): ?><input type="hidden" name="<?= moderation_e($key) ?>" value="<?= moderation_e((string)$filters[$key]) ?>"><?php endif; ?>
        <?php endforeach; ?>
        <label>Go to page <input type="number" name="page" min="1" max="<?= $pages ?>" value="<?= $page ?>" required style="width:6em"></label>
        <button class="admin-button is-secondary" type="submit">Go</button>
    </form>
</nav>
