<?php
declare(strict_types=1);
if (empty($placeReportCanViewCommunity) || !is_array($rateDoc ?? null)) return;
require_once dirname(__DIR__,2).'/app/public-fee-details.php';
$feeDetails=llama_public_fee_details($rateDoc,llama_public_fee_report_values($placeReportData),
    null,isset($publicReportSeason['id'])?(int)$publicReportSeason['id']:null);
if (!$feeDetails['fees'] && !$feeDetails['discounts']) return;
?>
<details class="scout-reservation-requirements">
    <summary><strong>Place-wide additional fees and discounts</strong></summary>
    <div class="scout-reservation-requirements-body">
        <?php foreach (['fees'=>'Additional fees','discounts'=>'Potential discounts'] as $key=>$heading): ?>
            <?php if (!$feeDetails[$key]) continue; ?>
            <h4><?= $e($heading) ?></h4>
            <?php foreach ($feeDetails[$key] as $row): ?>
                <div class="scout-reservation-rule">
                    <strong><?= $e($row['name']) ?></strong>
                    <p><?= $e($row['amount_label']) ?></p>
                    <small><?= $e($row['status']) ?></small>
                    <?php foreach ($row['details'] as $detail): ?><small><?= $e($detail) ?></small><?php endforeach; ?>
                    <?php if ($row['condition']!==''): ?><p><?= $e($row['condition']) ?></p><?php endif; ?>
                    <?php if ($row['notes']!==''): ?><p><?= $e($row['notes']) ?></p><?php endif; ?>
                    <?php if ($row['source_url']!==''): ?><a href="<?= $e($row['source_url']) ?>" target="_blank" rel="noopener noreferrer">Official source</a><?php endif; ?>
                    <?php if ($row['verified_on']!==''): ?><small>Verified <?= $e($row['verified_on']) ?></small><?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endforeach; ?>
        <p class="pricing-caption">For the selected season or normal report. Site exceptions may differ. Unreported charges are not free; discounts require eligibility. Confirm all charges with the provider.</p>
    </div>
</details>
