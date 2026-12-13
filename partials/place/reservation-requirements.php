<?php
declare(strict_types=1);

// This panel uses the rate document already read by pricing.php. Complete
// Access is required for these additional reservation details.
if (empty($placeReportCanViewCommunity) || !is_array($rateDoc ?? null)) return;
$placeReservationRequirements = llama_reservation_public_requirements($rateDoc, $publicReportSeasons ?? []);
if (!$placeReservationRequirements) return;
?>
<details class="scout-reservation-requirements">
    <summary><strong>Place-wide reservation requirements</strong></summary>
    <div class="scout-reservation-requirements-body">
        <?php foreach ($placeReservationRequirements as $requirement): ?>
            <div class="scout-reservation-rule">
                <strong><?= $e($requirement['name']) ?></strong>
                <p><?= $e($requirement['description']) ?></p>
                <?php if ($requirement['seasons']): ?><small>Applies during: <?= $e(implode(', ', $requirement['seasons'])) ?></small><?php endif; ?>
                <?php if ($requirement['replaces']): ?><small>Applies instead of: <?= $e(implode(', ', $requirement['replaces'])) ?></small><?php endif; ?>
                <?php if ($requirement['holidays'] || $requirement['effective_from'] !== '' || $requirement['effective_through'] !== '' || $requirement['source_url'] !== ''): ?>
                    <details>
                        <summary><?= $requirement['holidays'] ? 'Applicable holidays and details' : 'Rule details' ?></summary>
                        <?php if ($requirement['holidays']): ?><p><?= $e(implode(', ', $requirement['holidays'])) ?></p><?php endif; ?>
                        <?php if ($requirement['effective_from'] !== ''): ?><small>Starts <?= $e(date('M j, Y',strtotime($requirement['effective_from'].'T12:00:00'))) ?></small><?php endif; ?>
                        <?php if ($requirement['effective_through'] !== ''): ?><small>Through <?= $e(date('M j, Y',strtotime($requirement['effective_through'].'T12:00:00'))) ?></small><?php endif; ?>
                        <?php if ($requirement['source_url'] !== ''): ?><a href="<?= $e($requirement['source_url']) ?>" target="_blank" rel="noopener noreferrer">Official source</a><?php endif; ?>
                    </details>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <p class="pricing-caption">Individual sites may have exceptions. Confirm requirements with the reservation provider.</p>
    </div>
</details>
