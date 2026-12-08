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
            <input type="hidden" name="inventory_unspecified" value="<?= $e($inventory['unspecified']??'') ?>">
            <p>Source: <a href="<?= $e($inventoryPlan['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($inventoryPlan['url']) ?></a></p>
            <div class="admin-table-wrap"><table class="admin-table">
                <thead><tr><th>Site</th><th>Type</th><th>Import status</th></tr></thead>
                <tbody><?php foreach ($inventoryPlan['rows'] as $row): ?>
                    <tr><td><?= $e($row['code']) ?></td><td><?= $row['type']==='rv_site'?'RV':($row['type']==='tent_site'?'Tent':'Not specified') ?></td>
                        <td><?= $row['matches']?'Possible existing Site; leave unchanged':'Create without coordinates' ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <label><input type="checkbox" name="inventory_confirm" value="1" required> I verified these guest Site identifiers or explicit ranges and any selected types against the source.</label>
            <button class="admin-button" type="submit">Import reviewed Sites</button>
            <a class="admin-button is-secondary" href="/place.php?id=<?= (int)$placeId ?>">Cancel</a>
        <?php else: ?>
            <label>Official map or inventory URL <input type="url" name="inventory_url" required maxlength="1024" value="<?= $e($inventory['url']??'') ?>"></label>
            <label>RV Site identifiers <textarea name="inventory_rv" rows="3" placeholder="A01, A02, A03"><?= $e($inventory['rv']??'') ?></textarea></label>
            <label>Tent Site identifiers <textarea name="inventory_tent" rows="3" placeholder="T01, T02"><?= $e($inventory['tent']??'') ?></textarea></label>
            <label>Site type not specified <textarea name="inventory_unspecified" rows="3" placeholder="001-013"><?= $e($inventory['unspecified']??'') ?></textarea></label>
            <p>Enter published guest Site identifiers or explicit numeric ranges, separated by commas or new lines. Do not generate numbers from a total count, include staff Sites, or guess Site types. GPS, rates and seasons are not inferred.</p>
            <button class="admin-button" type="submit">Review Sites</button>
        <?php endif; ?>
    </form>
</details>
