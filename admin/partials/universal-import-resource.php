<details class="admin-panel"<?= $resourcePlan?' open':'' ?>>
    <summary>Create or reconcile Resource</summary>
    <?php if ($createdResourceId): ?><p><a href="/resources.php?id=<?= (int)$createdResourceId ?>">Open Resource #<?= (int)$createdResourceId ?></a></p><?php endif; ?>
    <?php if ($resourcePlan): $input=$resourcePlan['input']; ?>
        <p><strong><?= moderation_e($input['name']) ?></strong> · <?= moderation_e(llama_resource_types()[$input['resource_type']]) ?></p>
        <p>Parent: <?= moderation_e($resourcePlan['parent']['name']??'Standalone') ?> · <?= moderation_e($input['coordinates']?:'Unmapped; no GPS pin') ?></p>
        <p>Services: <?= moderation_e(implode(', ',array_map(static fn($s)=>llama_resource_service_types()[$s],array_keys($input['services'])))) ?></p>
        <p>Source: <?= moderation_e($input['source_url']) ?> · <?= moderation_e($resourcePlan['row']['location']) ?></p>
        <details open><summary>Source evidence</summary><dl>
            <?php foreach ($resourcePlan['row']['fields'] as $key=>$value): ?><dt><?= moderation_e((string)$key) ?></dt><dd><?= moderation_e((string)$value) ?></dd><?php endforeach; ?>
            <?php foreach ($resourcePlan['row']['text_evidence']??[] as $key=>$quotes): ?><dt><?= moderation_e((string)$key) ?></dt><?php foreach ($quotes as $quote): ?><dd><?= moderation_e($quote) ?></dd><?php endforeach; ?><?php endforeach; ?>
        </dl><?php if (!empty($resourcePlan['row']['visual_evidence'])): ?><p>Unverified visual reading: <?= moderation_e($resourcePlan['row']['visual_evidence']) ?></p><?php endif; ?></details>
        <?php if ($resourcePlan['linked']): ?>
            <p>Already linked to <a href="/resources.php?id=<?= (int)$resourcePlan['linked']['id'] ?>"><?= moderation_e($resourcePlan['linked']['name']) ?></a>. No duplicate created.</p>
        <?php else: ?>
            <?php foreach ($resourcePlan['blockers'] as $blocker): ?><p role="alert"><?= moderation_e($blocker) ?></p><?php endforeach; ?>
            <?php if ($resourcePlan['candidates']): ?>
                <h3>Possible existing Resources</h3><p>Open matching records to review or attach using the existing Resource editor. No automatic attachment or overwrite.</p>
                <ul><?php foreach ($resourcePlan['candidates'] as $candidate): ?><li>
                    <a href="/resources.php?id=<?= (int)$candidate['id'] ?>"><?= moderation_e($candidate['name']) ?></a>
                    · <?= !empty($candidate['is_active'])?'Active':'Archived/inactive' ?> · <?= !empty($candidate['parent_place_id'])?'Place #'.(int)$candidate['parent_place_id']:'Standalone' ?>
                    · <?= moderation_e($candidate['latitude']===null?'Unmapped':$candidate['latitude'].', '.$candidate['longitude']) ?>
                </li><?php endforeach; ?></ul>
            <?php else: ?><p>No candidates found in the bounded duplicate scan. Verify the source identity.</p><?php endif; ?>
            <?php if (!$resourcePlan['blockers']): ?><form method="post" action="/universal-import.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="new_resource_ref" value="<?= moderation_e($resourcePlan['ref']) ?>">
                <input type="hidden" name="new_resource_parent" value="<?= (int)$input['parent_place_id'] ?>">
                <input type="hidden" name="new_resource_type" value="<?= moderation_e($input['resource_type']) ?>">
                <input type="hidden" name="new_resource_url" value="<?= moderation_e($input['source_url']) ?>">
                <input type="hidden" name="new_resource_signature" value="<?= moderation_e($resourcePlan['signature']) ?>">
                <?php foreach (array_keys($input['services']) as $service): ?><input type="hidden" name="new_resource_services[]" value="<?= moderation_e($service) ?>"><?php endforeach; ?>
                <?php if ($resourcePlan['candidates']): ?><label><input type="checkbox" name="new_resource_distinct" value="1" required> I checked all possible matches; this is a distinct facility.</label><?php endif; ?>
                <label><input type="checkbox" name="new_resource_confirm" value="1" required> I verified the physical facility, its services, ownership and location against the source. Hours, fees and access remain unknown.</label>
                <button class="admin-button" name="action" value="publish_resource">Create reviewed Resource</button>
            </form><?php endif; ?>
        <?php endif; ?>
        <a href="/universal-import.php">Choose another Resource</a>
    <?php else: ?>
        <form method="post" action="/universal-import.php" class="admin-form">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <label>Source Resource <select name="new_resource_ref" required><option value="">Choose a Resource</option>
                <?php foreach ($workspace['sources'] as $id=>$saved): foreach ($saved['rows'] as $i=>$row): if (($row['kind']??'')!=='resource') continue; ?>
                    <option value="<?= moderation_e($id.':'.$i) ?>"><?= moderation_e($row['name'].' · '.$saved['label']) ?></option>
                <?php endforeach; endforeach; ?>
            </select></label>
            <label>Parent Place ID (0 for standalone) <input type="number" name="new_resource_parent" min="0" inputmode="numeric" required value="<?= (int)($focusDestination??0)?:'' ?>"></label>
            <label>Verified Resource type <select name="new_resource_type" required><option value="">Choose type</option>
                <?php foreach (llama_resource_types() as $id=>$label): ?><option value="<?= moderation_e($id) ?>"><?= moderation_e($label) ?></option><?php endforeach; ?>
            </select></label>
            <fieldset><legend>Documented services at this physical Resource</legend>
                <?php foreach (llama_resource_service_types() as $id=>$label): ?><label><input type="checkbox" name="new_resource_services[]" value="<?= moderation_e($id) ?>"> <?= moderation_e($label) ?></label><?php endforeach; ?>
            </fieldset>
            <label>Source website or document URL <input name="new_resource_url" type="url" maxlength="1000" required></label>
            <p>Only explicitly identified facilities. A linked Resource may be unmapped; standalone Resources require source coordinates. Select only services documented at this facility.</p>
            <button class="admin-button" name="action" value="preview_resource">Review Resource</button>
        </form>
    <?php endif; ?>
</details>
