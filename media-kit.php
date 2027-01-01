<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

$pageTitle = 'Media Kit & Brand Guidelines | Llama Scout';
$pageDescription = 'Official Llama Scout logos, brand colors, typography and practical guidance for media, partners and creators.';
$canonicalUrl = 'https://llamascout.com/media-kit.php';
$pageStyles = ['media-kit.css'];

require __DIR__ . '/partials/header.php';
?>

<article class="media-kit" data-media-kit>
    <header class="mk-hero">
        <div class="mk-wrap mk-hero-grid">
            <div>
                <p class="mk-kicker">Llama Scout · Media kit</p>
                <h1>Know the place<br>before you go.</h1>
                <p class="mk-hero-description">Our official logos, colors, typography and brand guidance, all in one place. For the people helping more adventurers discover the outdoors on their own terms.</p>
                <div class="mk-hero-actions">
                    <a class="mk-button mk-primary" href="#logos">Explore brand assets <span aria-hidden="true">↓</span></a>
                    <a class="mk-button mk-outline" href="/images/media-kit/llama-scout-brand-guidelines.png" download="Llama-Scout-Brand-Guidelines.png">Download original brand sheet</a>
                </div>
            </div>
            <div class="mk-hero-mark">
                <span class="mk-mark-label">The official mark</span>
                <img src="/images/brand/keyline-primary-pin.png" width="1254" height="1254" alt="Llama Scout green map pin with a white llama wearing sunglasses">
                <span class="mk-mark-label">Made for every kind of adventure.</span>
            </div>
        </div>
    </header>
    <nav class="mk-nav mk-wrap" aria-label="Media kit sections">
        <a href="#about-brand">About</a>
        <a href="#logos">Logos</a>
        <a href="#usage">Usage</a>
        <a href="#colors">Colors</a>
        <a href="#type">Typography</a>
    </nav>

    <section id="about-brand" class="mk-section mk-wrap">
        <div class="mk-section-grid">
            <div>
                <p class="mk-index">01 / The brand</p>
                <h2>Adventure starts with knowing.</h2>
            </div>
            <div class="mk-intro">
                <p data-mk-boilerplate>Llama Scout is an outdoor discovery and planning platform that helps people explore campgrounds, dispersed camping, accessibility, road conditions, cell service, and nearby resources. Built for every kind of adventure, Llama Scout helps you know the place before you go.</p>
                <button type="button" class="mk-small-button" data-mk-copy-boilerplate>Copy company description</button>
                <a class="mk-text-link" href="/about.php">Learn more about Llama Scout <span aria-hidden="true">↗</span></a>
            </div>
        </div>
    </section>

    <section id="logos" class="mk-section mk-wrap">
        <div class="mk-section-grid">
            <div>
                <p class="mk-index">02 / Logos</p>
                <h2>Recognizable, wherever we roam.</h2>
            </div>
            <p>Use the full approved Llama Scout logo whenever there is room. For compact placements, use the original llama map pin. All three color variants use our exact Forest green (#0A3D25), with a fine white outline around the outer pin so it stays defined on dark backgrounds. Download the PNG or scalable SVG artwork below and keep its proportions intact.</p>
        </div>
        <div class="mk-assets">
            <article class="mk-asset">
                <div class="mk-art mk-light"><img src="/images/brand/keyline-full-logo-green.png" width="2800" height="1271" alt="Llama Scout logo with green lettering" loading="lazy"></div>
                <div class="mk-asset-info">
                    <div><h3>Full logo · Green</h3><p>For light backgrounds.</p></div>
                    <div class="mk-downloads">
                        <a class="mk-download" href="/images/brand/keyline-full-logo-green.png" download="Llama-Scout-Logo-Green.png">PNG <span aria-hidden="true">↓</span></a>
                        <a class="mk-download" href="/images/brand/keyline-full-logo-green.svg" download="Llama-Scout-Logo-Green.svg">SVG <span aria-hidden="true">↓</span></a>
                    </div>
                </div>
            </article>
            <article class="mk-asset">
                <div class="mk-art mk-dark"><img src="/images/brand/keyline-full-logo-white.png" width="2800" height="1271" alt="Llama Scout logo with white lettering and green pin" loading="lazy"></div>
                <div class="mk-asset-info">
                    <div><h3>Full logo · White</h3><p>For dark backgrounds. The white keyline keeps the green pin distinct.</p></div>
                    <div class="mk-downloads">
                        <a class="mk-download" href="/images/brand/keyline-full-logo-white.png" download="Llama-Scout-Logo-White.png">PNG <span aria-hidden="true">↓</span></a>
                        <a class="mk-download" href="/images/brand/keyline-full-logo-white.svg" download="Llama-Scout-Logo-White.svg">SVG <span aria-hidden="true">↓</span></a>
                    </div>
                </div>
            </article>
            <article class="mk-asset">
                <div class="mk-art mk-pin"><img src="/images/brand/keyline-primary-pin.png" width="1254" height="1254" alt="Official Llama Scout primary map pin" loading="lazy"></div>
                <div class="mk-asset-info">
                    <div><h3>Primary logo mark</h3><p>For avatars, small placements and digital use.</p></div>
                    <div class="mk-downloads">
                        <a class="mk-download" href="/images/brand/keyline-primary-pin.png" download="Llama-Scout-Primary-Pin.png">PNG <span aria-hidden="true">↓</span></a>
                        <a class="mk-download" href="/images/brand/keyline-primary-pin.svg" download="Llama-Scout-Primary-Pin.svg">SVG <span aria-hidden="true">↓</span></a>
                    </div>
                </div>
            </article>
            <article class="mk-asset">
                <div class="mk-art mk-vector"><img src="/images/media-kit/forest-monochrome-preview.svg" alt="Original monochrome Llama Scout vector artwork" loading="lazy"></div>
                <div class="mk-asset-info">
                    <div><h3>Original vector artwork</h3><p>For scalable and single-color applications.</p></div>
                    <a class="mk-download" href="/images/media-kit/llama-scout-original-vector.svg" download="Llama-Scout-Original-Vector.svg">SVG <span aria-hidden="true">↓</span></a>
                </div>
            </article>
        </div>
    </section>

    <section id="usage" class="mk-section mk-wrap">
        <div class="mk-section-grid">
            <div>
                <p class="mk-index">03 / Logo usage</p>
                <h2>Keep the llama looking like the llama.</h2>
            </div>
            <p>Keep every approved logo legible, upright, and proportional. Give the pin and wordmark room to breathe, and use a background with enough contrast.</p>
        </div>
        <div class="mk-rules">
            <article class="mk-rule"><span class="mk-rule-icon mk-good" aria-hidden="true">✓</span><h3>Give it space.</h3><p>Leave clear space around the entire logo, including the pin.</p></article>
            <article class="mk-rule"><span class="mk-rule-icon mk-good" aria-hidden="true">✓</span><h3>Choose contrast.</h3><p>Use the appropriate full logo for the background. Keep both the green pin and the wordmark visible.</p></article>
            <article class="mk-rule"><span class="mk-rule-icon mk-bad" aria-hidden="true">×</span><h3>Don't alter the mark.</h3><p>Don't stretch, rotate, recolor, crop or redraw the artwork.</p></article>
            <article class="mk-rule"><span class="mk-rule-icon mk-bad" aria-hidden="true">×</span><h3>Don't rebuild the wordmark.</h3><p>Use the supplied files. Preserve the map pin inside the “o” in Scout.</p></article>
        </div>
        <p class="mk-note">Use the assets to identify Llama Scout accurately. Avoid suggesting a sponsorship, endorsement, or affiliation where one does not exist.</p>
    </section>

    <?php
    $mkColors = [
        ['Forest', '#0A3D25', '10 / 61 / 37', '84 / 0 / 39 / 76', 'Primary brand color', 'forest'],
        ['Sand', '#EADFC7', '234 / 223 / 199', '0 / 5 / 15 / 8', 'Warm neutral', 'sand'],
        ['Slate', '#263344', '38 / 51 / 68', '44 / 25 / 0 / 73', 'Deep neutral', 'slate'],
        ['Amber', '#E59206', '229 / 146 / 6', '0 / 36 / 97 / 10', 'Accent color', 'amber'],
    ];
    ?>
    <section id="colors" class="mk-section mk-wrap">
        <div class="mk-section-grid">
            <div>
                <p class="mk-index">04 / Color palette</p>
                <h2>Rooted in the outdoors.</h2>
            </div>
            <p>Four official colors inspired by forest, trail and sky. Lead with Forest, use Sand and Slate for balance, and reserve Amber for emphasis. Copy the exact HEX values for your designs.</p>
        </div>
        <div class="mk-colors">
            <?php foreach ($mkColors as [$name, $hex, $rgb, $cmyk, $role, $class]): ?>
                <article class="mk-color">
                    <div class="mk-swatch mk-<?= $class ?>"><span><?= $name ?></span><span><?= $hex ?></span></div>
                    <div class="mk-color-info"><p><?= $role ?></p><p class="mk-rgb">RGB <?= $rgb ?></p><p class="mk-rgb">CMYK <?= $cmyk ?></p><button class="mk-small-button" type="button" data-mk-copy="<?= $hex ?>" aria-label="Copy <?= $name ?> hex color">Copy HEX</button></div>
                </article>
            <?php endforeach; ?>
        </div>
        <p class="mk-note">CMYK values are approximate percentages. Confirm color with your printer’s profile and proof.</p>
        <p class="mk-note">Choose accessible foreground and background combinations. Amber is best used with deep Slate or Forest text, not small white text.</p>
    </section>

    <section id="type" class="mk-section mk-wrap">
        <div class="mk-section-grid">
            <div>
                <p class="mk-index">05 / Typography</p>
                <h2>Manrope.</h2>
            </div>
            <p>Friendly, confident and easy to read. Our typeface is Manrope. Use Bold and ExtraBold for headlines, Medium and SemiBold for descriptions and interface labels, and Regular for comfortable reading.</p>
        </div>
        <div class="mk-type">
            <div class="mk-type-main">
                <span>Manrope · Variable</span>
                <p class="mk-type-large">Aa</p>
                <p class="mk-alphabet">ABCDEFGHIJKLMNOPQRSTUVWXYZ<br>abcdefghijklmnopqrstuvwxyz<br>0123456789</p>
                <div class="mk-type-actions"><a class="mk-small-button" href="/assets/fonts/manrope-latin-wght-normal.woff2" download>Download Latin webfont</a><a class="mk-text-link" href="/assets/fonts/manrope-OFL.txt" download>Font license</a></div>
            </div>
            <div class="mk-type-weights">
                <p class="mk-weight mk-w800"><small>800 / ExtraBold</small>Know the place.</p>
                <p class="mk-weight mk-w700"><small>700 / Bold</small>Explore with confidence.</p>
                <p class="mk-weight mk-w600"><small>600 / SemiBold</small>Find your next adventure.</p>
                <p class="mk-weight mk-w500"><small>500 / Medium</small>Details that matter.</p>
                <p class="mk-weight mk-w400"><small>400 / Regular</small>Built for every kind of adventure.</p>
            </div>
        </div>
    </section>

    <section class="mk-wrap mk-end" aria-labelledby="mk-contact">
        <div><p class="mk-kicker">Media & partnerships</p><h2 id="mk-contact">Heading somewhere together?</h2><p>Get in touch if you need additional brand assets or have a question about using Llama Scout in your project.</p></div>
        <a class="mk-button mk-primary" href="/contact.php">Contact Llama Scout <span aria-hidden="true">↗</span></a>
    </section>
    <p class="mk-copy-status" role="status" aria-live="polite" data-mk-copy-status></p>
</article>
<script src="/js/media-kit.js?v=<?= (int) filemtime(__DIR__ . '/js/media-kit.js') ?>" defer></script>
<?php require __DIR__ . '/partials/footer.php'; ?>
