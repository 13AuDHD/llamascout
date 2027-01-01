<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/icons.php';

$config = llama_config();

$footerSiteBase = rtrim(
    (string) ($config['app']['url'] ?? 'https://llamascout.com'),
    '/'
);

$footerAccountBase = rtrim(
    (string) ($config['app']['account_url'] ?? 'https://account.llamascout.com'),
    '/'
);

$footerUser = current_user();
?>

</main>

<footer class="site-footer">

    <div class="footer-inner">

        <div class="footer-brand-block">

            <a
                class="footer-brand"
                href="<?= htmlspecialchars($footerSiteBase . '/', ENT_QUOTES, 'UTF-8') ?>"
                aria-label="Llama Scout home"
            >
                <img
                    src="<?= htmlspecialchars($footerSiteBase . '/images/brand/camp-llama-footer-detail.png', ENT_QUOTES, 'UTF-8') ?>"
                    alt="Llama Scout — know the place before you go."
                >
            </a>

            <p class="footer-tagline">
                Detailed, field-scouted information for outdoor travel.
            </p>

            <div
                class="social-links"
                aria-label="Follow Llama Scout"
            >

                <a
                    href="https://instagram.com/thellamascout"
                    aria-label="Llama Scout on Instagram"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <?= llama_icon('brand-instagram') ?>
                </a>

                <a
                    href="https://tiktok.com/@thellamascout"
                    aria-label="Llama Scout on TikTok"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <?= llama_icon('brand-tiktok') ?>
                </a>

                <a
                    href="https://x.com/thellamascout"
                    aria-label="Llama Scout on Twitter"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <?= llama_icon('brand-twitter') ?>
                </a>

                <a
                    href="https://bsky.app/profile/llamascout.com"
                    aria-label="Llama Scout on Bluesky"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <?= llama_icon('brand-bluesky') ?>
                </a>

                <a
                    href="https://facebook.com/thellamascout"
                    aria-label="Llama Scout on Facebook"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <?= llama_icon('brand-facebook') ?>
                </a>

            </div>

        </div>


        <div class="footer-link-columns">

            <nav
                class="footer-link-column"
                aria-label="Explore Llama Scout"
            >

                <h2>Explore Llama Scout</h2>

                <a href="<?= htmlspecialchars($footerSiteBase . '/', ENT_QUOTES, 'UTF-8') ?>">
                    Map
                </a>

                <a href="<?= htmlspecialchars($footerSiteBase . '/field-guides', ENT_QUOTES, 'UTF-8') ?>">
                    Field Guides
                </a>

                <a href="<?= htmlspecialchars($footerSiteBase . '/about.php', ENT_QUOTES, 'UTF-8') ?>">
                    About Llama Scout
                </a>

                <a href="<?= htmlspecialchars($footerSiteBase . '/media-kit.php', ENT_QUOTES, 'UTF-8') ?>">
                    Media Kit
                </a>

                <a href="<?= htmlspecialchars($footerSiteBase . '/contact.php', ENT_QUOTES, 'UTF-8') ?>">
                    Contact &amp; Support
                </a>

                <a href="<?= htmlspecialchars($footerSiteBase . '/membership', ENT_QUOTES, 'UTF-8') ?>">
                    Membership
                </a>

                <?php if ($footerUser): ?>
                    <a href="<?= htmlspecialchars($footerSiteBase . '/add-place.php', ENT_QUOTES, 'UTF-8') ?>">
                        Add a Place
                    </a>

                    <a href="<?= htmlspecialchars($footerAccountBase . '/', ENT_QUOTES, 'UTF-8') ?>">
                        My Account
                    </a>
                <?php else: ?>
                    <a href="<?= htmlspecialchars($footerAccountBase . '/register.php', ENT_QUOTES, 'UTF-8') ?>">
                        Create an Account
                    </a>

                    <a href="<?= htmlspecialchars(llama_sign_in_url($footerAccountBase), ENT_QUOTES, 'UTF-8') ?>">
                        Sign In
                    </a>
                <?php endif; ?>

            </nav>


            <nav
                class="footer-link-column"
                aria-label="Legal"
            >

                <h2>Legal</h2>

                <a href="<?= htmlspecialchars($footerSiteBase . '/privacy.php', ENT_QUOTES, 'UTF-8') ?>">
                    Privacy Policy
                </a>

                <a href="<?= htmlspecialchars($footerSiteBase . '/privacy-choices.php', ENT_QUOTES, 'UTF-8') ?>">
                    Privacy Choices
                </a>

                <a href="<?= htmlspecialchars($footerSiteBase . '/terms.php', ENT_QUOTES, 'UTF-8') ?>">
                    Terms of Use
                </a>

                <a href="<?= htmlspecialchars($footerSiteBase . '/terms.php#data-licenses', ENT_QUOTES, 'UTF-8') ?>">
                    Data licenses
                </a>

                <a href="<?= htmlspecialchars($footerSiteBase . '/returns.php', ENT_QUOTES, 'UTF-8') ?>">
                    Returns &amp; Refunds
                </a>

                <a href="<?= htmlspecialchars($footerSiteBase . '/accessibility.php', ENT_QUOTES, 'UTF-8') ?>">
                    Accessibility
                </a>

                <a href="<?= htmlspecialchars($footerSiteBase . '/disclaimer.php', ENT_QUOTES, 'UTF-8') ?>">
                    Outdoor Disclaimer
                </a>

            </nav>

        </div>

    </div>


    <div class="footer-bottom">

        <span>
            &copy; 2026<?= (int)date('Y') > 2026 ? '&ndash;'.date('Y') : '' ?> Llama Scout, LLC. All Rights Reserved.
        </span>

        <span>
            Know the place before you go.
        </span>

    </div>

</footer>

<script src="<?= htmlspecialchars($footerSiteBase . '/js/privacy.js?v=' . (int) filemtime(dirname(__DIR__) . '/js/privacy.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($footerSiteBase . '/js/accessibility.js?v='
    . (int) filemtime(dirname(__DIR__) . '/js/accessibility.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($footerSiteBase . '/js/mobile-menu.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($footerSiteBase . '/js/photo-uploader.js?v='
    . (int) filemtime(dirname(__DIR__) . '/js/photo-uploader.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($footerSiteBase . '/js/contributor-photo-sorter.js?v='
    . (int) filemtime(dirname(__DIR__) . '/js/contributor-photo-sorter.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($footerSiteBase . '/js/persistent-photo-manager.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($footerSiteBase . '/js/place-report-presentation.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($footerSiteBase . '/js/map-closure-marker.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($footerSiteBase . '/js/share.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($footerSiteBase . '/js/session-heartbeat.js', ENT_QUOTES, 'UTF-8') ?>"></script>

</body>
</html>
