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
                <?php if ($requirement['seasons']): ?><small>Seasons: <?= $e(implode(', ', $requirement['seasons'])) ?></small><?php endif; ?>
                <?php if ($requirement['replaces']): ?><small>Replaces: <?= $e(implode(', ', $requirement['replaces'])) ?></small><?php endif; ?>
                <?php if ($requirement['notes'] !== ''): ?><p><?= $e($requirement['notes']) ?></p><?php endif; ?>
                <?php if ($requirement['source_url'] !== ''): ?><a href="<?= $e($requirement['source_url']) ?>" target="_blank" rel="noopener noreferrer">Official source</a><?php endif; ?>
                <?php if ($requirement['verified_on'] !== ''): ?><small>Verified <?= $e($requirement['verified_on']) ?></small><?php endif; ?>
            </div>
        <?php endforeach; ?>
        <p class="pricing-caption">Individual Sites may have exceptions. Confirm requirements with the reservation provider; this is not live booking availability.</p>
    </div>
</details>
