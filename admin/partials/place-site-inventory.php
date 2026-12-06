<?php
declare(strict_types=1);
$inventoryPlan=$inventory['plan']??null;
?>
<details class="admin-panel"<?= $inventory?' open':'' ?>>
    <summary>Import Site inventory</summary>
    <form class="admin-form" method="post" action="/place.php?id=<?= (int)$placeId ?>">
        <input type="hidden" name="csrf_token" value="<?= $e(moderation_csrf_token()) ?>">
        <input type="hidden" name="place_id" value="<?= (int)$placeId ?>">
        <input type="hidden" name="place_admin_action" value="<?= $inventoryPlan?'import-site-inventory':'preview-site-inventory' ?>">
        <?php if ($inventoryPlan): ?>
            <input type="hidden" name="inventory_signature" value="<?= $e($inventoryPlan['signature']) ?>">
            <input type="hidden" name="inventory_url" value="<?= $e($inventory['url']) ?>">
            <input type="hidden" name="inventory_rv" value="<?= $e($inventory['rv']) ?>">
            <input type="hidden" name="inventory_tent" value="<?= $e($inventory['tent']) ?>">
            <p>Source: <a href="<?= $e($inventoryPlan['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($inventoryPlan['url']) ?></a></p>
            <div class="admin-table-wrap"><table class="admin-table">
                <thead><tr><th>Site</th><th>Type</th><th>Import status</th></tr></thead>
                <tbody><?php foreach ($inventoryPlan['rows'] as $row): ?>
                    <tr><td><?= $e($row['code']) ?></td><td><?= $row['type']==='rv_site'?'RV':'Tent' ?></td>
                        <td><?= $row['matches']?'Possible existing Site; leave unchanged':'Create without coordinates' ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <label><input type="checkbox" name="inventory_confirm" value="1" required> I verified these individual guest Site identifiers and types against the source.</label>
            <button class="admin-button" type="submit">Import reviewed Sites</button>
            <a class="admin-button is-secondary" href="/place.php?id=<?= (int)$placeId ?>">Cancel</a>
        <?php else: ?>
            <label>Official map or inventory URL <input type="url" name="inventory_url" required maxlength="1024" value="<?= $e($inventory['url']??'') ?>"></label>
            <label>RV Site identifiers <textarea name="inventory_rv" rows="3" placeholder="A01, A02, A03"><?= $e($inventory['rv']??'') ?></textarea></label>
            <label>Tent Site identifiers <textarea name="inventory_tent" rows="3" placeholder="T01, T02"><?= $e($inventory['tent']??'') ?></textarea></label>
            <p>Enter actual Site identifiers separated by commas or new lines. Do not include staff Sites or number ranges.</p>
            <button class="admin-button" type="submit">Review Sites</button>
        <?php endif; ?>
    </form>
</details>
