<?php
declare(strict_types=1);
if (!isset($newPlacePointEstimate) || !is_array($newPlacePointEstimate)) return;
?>
<link rel="stylesheet" href="https://llamascout.com/css/admin/features/moderation-points.css">
<section class="admin-moderation-detail admin-moderation-points" aria-labelledby="new-place-points-heading">
    <header class="admin-moderation-points-header">
        <div><p class="admin-moderation-eyebrow">Internal points</p><h2 id="new-place-points-heading">Contribution points</h2>
            <p>One point per applicable, directly answered question. Blank and automatic values do not earn points.</p></div>
        <strong class="admin-moderation-points-total"><?= number_format((int) ($newPlacePointEstimate['estimated_points'] ?? 0)) ?></strong>
    </header>
</section>
