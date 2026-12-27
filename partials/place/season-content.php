<?php declare(strict_types=1); ?>
<div data-place-season-content style="display:contents">
    <div
        data-place-campsites-mount
        data-place-slug="<?= place_h((string) $place['slug']) ?>"
        data-complete-access="<?= $hasCompleteAccess ? '1' : '0' ?>"
    ></div>

    <?php require __DIR__ . '/partials/place/operating-calendar.php'; ?>

    <?php
    require
        __DIR__
        . '/partials/place/member-content.php';
    ?>

</div>
