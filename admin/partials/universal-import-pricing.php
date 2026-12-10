<details class="admin-panel"<?= $pricingPlan?' open':'' ?>>
    <summary>Review accommodation rates</summary>
    <?php if ($pricingPlan): ?>
        <p>Destination: <?= moderation_e($pricingPlan['place']['name']) ?> · <?= count($pricingPlan['rates']) ?> rate proposals</p>
        <p>All saved source tables and explicit price statements are compared. Verify that each source belongs to this Place and that the complete source establishes the rate, Site selection and conditions. Existing prices are not overwritten.</p>
        <?php foreach ($pricingPlan['rates'] as $rate): ?>
            <details open><summary><?= moderation_e($rate['name']) ?> · <?= moderation_e(isset($rate['schedule'])?'Rate schedule':llama_pricing_money($rate['amount']).'/'.$rate['unit']) ?> · <?= count($rate['ids']) ?> Sites · <?= moderation_e($rate['status']) ?></summary>
                <?php if (isset($rate['schedule'])): ?><dl><?php foreach (llama_import_pricing_schedule_display($rate['schedule'],$pricingPlan['seasons'],$pricingPlan['document']['holidays']) as $line): ?>
                    <dt><?= moderation_e($line['period']) ?></dt><dd><?= moderation_e(llama_pricing_money($line['amount']).'/'.$rate['unit']) ?></dd>
                <?php endforeach; ?></dl><?php endif; ?>
                <?php if ($rate['season_id']!==null): ?><p>Existing operating season: <?php foreach ($pricingPlan['seasons'] as $season) if ((int)$season['id']===$rate['season_id']): ?><?= moderation_e($season['name']) ?><?php endif; ?></p><?php endif; ?>
                <p>Sites: <?= moderation_e(implode(', ',array_column(array_filter($pricingPlan['inventory'],static fn($s)=>in_array((int)$s['id'],$rate['ids'],true)),'site_code'))) ?></p>
                <?php foreach ($rate['evidence'] as $e): ?><p><?= moderation_e($e['source'].' · '.$e['record']) ?></p><dl>
                    <?php foreach ($e['fields'] as $key=>$value): ?><dt><?= moderation_e((string)$key) ?></dt><dd><?= moderation_e((string)$value) ?></dd><?php endforeach; ?>
                </dl><?php if (isset($e['excerpt'])): ?><p><?= moderation_e($e['excerpt']) ?></p><?php endif; ?><?php endforeach; ?>
                <?php if ($rate['map_evidence']): ?><details><summary>Map category evidence for <?= count($rate['map_evidence']) ?> Sites</summary><ul>
                    <?php foreach ($rate['map_evidence'] as $e): ?><li><?= moderation_e($e['code'].' · '.$e['legend'].' · '.$e['source']) ?></li><?php endforeach; ?>
                </ul></details><?php endif; ?>
                <?php if ($rate['status']==='ready'): ?><form method="post" action="/universal-import.php" class="admin-form">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="pricing_place" value="<?= (int)$pricingPlan['place']['id'] ?>">
                    <input type="hidden" name="pricing_rate" value="<?= moderation_e($rate['id']) ?>">
                    <input type="hidden" name="pricing_version" value="<?= moderation_e($pricingPlan['version']) ?>">
                    <label>Source URL <input type="url" name="pricing_url" required maxlength="1000" value="<?= moderation_e(str_starts_with($rate['evidence'][0]['source'],'https://')?$rate['evidence'][0]['source']:'') ?>"></label>
                    <label><input type="checkbox" name="pricing_confirm" value="1" required> I verified the complete price schedule, source ownership, currency, date conditions and every selected Site.</label>
                    <button class="admin-button" name="action" value="publish_pricing">Save reviewed rate</button>
                </form><?php endif; ?>
            </details>
        <?php endforeach; ?>
        <?php foreach ($pricingPlan['discounts'] as $discount): ?>
            <details open><summary><?= moderation_e($discount['policy']['name']??'Discount observation') ?> · <?= moderation_e($discount['status']) ?></summary>
                <?php foreach ($discount['evidence'] as $e): ?><p><?= moderation_e($e['source'].' · '.$e['record']) ?></p><dl>
                    <?php foreach ($e['fields'] as $key=>$value): ?><dt><?= moderation_e((string)$key) ?></dt><dd><?= moderation_e((string)$value) ?></dd><?php endforeach; ?>
                </dl><?php if (isset($e['excerpt'])): ?><p><?= moderation_e($e['excerpt']) ?></p><?php endif; ?><?php endforeach; ?>
                <?php if ($discount['status']==='ready'): ?><form method="post" action="/universal-import.php" class="admin-form">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="pricing_place" value="<?= (int)$pricingPlan['place']['id'] ?>">
                    <input type="hidden" name="pricing_rate" value="<?= moderation_e($discount['id']) ?>">
                    <input type="hidden" name="pricing_version" value="<?= moderation_e($pricingPlan['version']) ?>">
                    <label>Source URL <input type="url" name="pricing_url" required maxlength="1000"></label>
                    <label><input type="checkbox" name="pricing_confirm" value="1" required> I verified the discount eligibility, conditions, charge and amount against the complete source.</label>
                    <button class="admin-button" name="action" value="publish_pricing">Save reviewed discount terms</button>
                </form><?php endif; ?>
            </details>
        <?php endforeach; ?>
        <?php if ($pricingPlan['held']): ?><details open><summary><?= count($pricingPlan['held']) ?> pricing observations held for manual review</summary>
            <?php foreach ($pricingPlan['held'] as $e): ?><p><?= moderation_e($e['source'].' · '.$e['record'].' · '.$e['reason']) ?></p><dl>
                <?php foreach ($e['fields'] as $key=>$value): ?><dt><?= moderation_e((string)$key) ?></dt><dd><?= moderation_e((string)$value) ?></dd><?php endforeach; ?>
            </dl><?php if (isset($e['excerpt'])): ?><p><?= moderation_e($e['excerpt']) ?></p><?php endif; ?><?php endforeach; ?>
        </details><?php endif; ?>
        <?php if ($pricingPlan['text_findings']): ?><details><summary>Original pricing text (up to 60 excerpts)</summary>
            <?php foreach ($pricingPlan['text_findings'] as $finding): ?><p><?= moderation_e($finding['source'].': '.$finding['excerpt']) ?></p><?php endforeach; ?>
        </details><?php endif; ?>
        <p><a href="/campsite-pricing.php?place_id=<?= (int)$pricingPlan['place']['id'] ?>">Open Campsite Pricing</a> · <a href="/universal-import.php">Choose another Place</a></p>
    <?php else: ?>
        <form method="post" action="/universal-import.php" class="admin-form">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <label>Existing Place ID <input type="number" min="1" name="pricing_place" required inputmode="numeric" value="<?= (int)($focusDestination??0)?:'' ?>"></label>
            <p>Reads explicit accommodation rates from saved tables, matching exact Site numbers or map legend categories. Explicit text rates, weekday/weekend/holiday schedules, existing season windows, occupancy tiers, extra vehicle rates and conditional discount terms are supported. Unresolved conditions remain held.</p>
            <button class="admin-button" name="action" value="preview_pricing">Review pricing sources</button>
        </form>
    <?php endif; ?>
</details>
