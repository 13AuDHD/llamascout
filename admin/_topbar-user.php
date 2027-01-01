<?php

declare(strict_types=1);

$adminProfileImage =
    $siteUrl
    . '/images/default-profile.png';

try {
    if (
        $adminUserId > 0
        && function_exists(
            'llama_primary_profile_image'
        )
        && function_exists(
            'llama_profile_image_url'
        )
    ) {
        $adminProfileImage =
            llama_profile_image_url(
                llama_primary_profile_image(
                    db(),
                    $adminUserId
                ),
                $siteUrl
            );
    }
} catch (Throwable $exception) {
    $adminProfileImage =
        $siteUrl
        . '/images/default-profile.png';
}
?>

<link
    rel="stylesheet"
    href="<?= moderation_e(
        $siteUrl
        . '/css/admin/features/topbar-user-menu.css?v=' . (int) filemtime(dirname(__DIR__) . '/css/admin/features/topbar-user-menu.css')
    ) ?>"
>

<div
    class="admin-topbar-user-menu"
    data-admin-user-menu
>
    <button
        class="admin-topbar-user-trigger"
        type="button"
        aria-expanded="false"
        aria-haspopup="menu"
        aria-controls="admin-user-dropdown"
        data-admin-user-menu-trigger
    >
        <span class="admin-user-avatar">
            <img
                src="<?= moderation_e(
                    $adminProfileImage
                ) ?>"
                alt=""
            >
        </span>

        <span class="admin-topbar-user-copy">
            <strong>
                <?= moderation_e(
                    $adminDisplayName
                ) ?>
            </strong>

            <?php if (
                $adminUsername !== ''
            ): ?>
                <small>
                    @<?= moderation_e(
                        $adminUsername
                    ) ?>
                </small>
            <?php endif; ?>
        </span>

        <i
            class="admin-topbar-user-chevron"
            aria-hidden="true"
        ><?= llama_icon('chevron-down') ?></i>
    </button>


    <div
        class="admin-topbar-user-dropdown"
        id="admin-user-dropdown"
        role="menu"
        hidden
        data-admin-user-menu-dropdown
    >
        <a
            href="<?= moderation_e(
                $accountUrl . '/'
            ) ?>"
            role="menuitem"
        >
            <i
                
                aria-hidden="true"
            ><?= llama_icon('user') ?></i>

            <span>My Account</span>
        </a>

        <div class="admin-topbar-theme-label" aria-hidden="true">Appearance</div>
        <?php foreach (['system' => 'System', 'light' => 'Light mode', 'dark' => 'Dark mode'] as $theme => $label): ?>
            <button
                type="button"
                role="menuitemradio"
                aria-checked="false"
                data-admin-theme="<?= moderation_e($theme) ?>"
            >
                <span class="admin-topbar-theme-check" aria-hidden="true">&#10003;</span>
                <span><?= moderation_e($label) ?></span>
            </button>
        <?php endforeach; ?>

        <a
            href="<?= moderation_e(
                $accountUrl . '/logout.php'
            ) ?>"
            role="menuitem"
            class="admin-topbar-user-signout"
        >
            <i
                
                aria-hidden="true"
            ><?= llama_icon('logout') ?></i>

            <span>Sign Out</span>
        </a>
    </div>
</div>

<script
    src="<?= moderation_e(
        $siteUrl
        . '/js/theme-preference.js?v=' . (int) filemtime(dirname(__DIR__) . '/js/theme-preference.js')
    ) ?>"
    defer
></script>
<script
    src="<?= moderation_e(
        $siteUrl
        . '/js/admin-user-menu.js?v=' . (int) filemtime(dirname(__DIR__) . '/js/admin-user-menu.js')
    ) ?>"
    defer
></script>
