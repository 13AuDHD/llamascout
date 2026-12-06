<?php

declare(strict_types=1);

// Issue #41: every authorized viewer receives this same Place-gallery
// position. Access changes interaction and visibility, not page structure.
// Site gallery rules remain separate.
if ($canPreviewPlacePhotos && $galleryImages):
?>
    <section
        class="place-photo-gallery-section"
        data-explorer-place-photos
        aria-labelledby="place-photo-gallery-heading"
    >
        <div class="place-photo-gallery-heading">
            <div>
                <p class="place-detail-eyebrow">Photos</p>
                <h2 id="place-photo-gallery-heading">Place Gallery</h2>
            </div>
            <span><?= count($galleryImages) ?> <?= count($galleryImages) === 1 ? 'photo' : 'photos' ?></span>
        </div>

        <div
            class="place-photo-gallery<?= $canOpenPlaceGallery ? '' : ' is-preview' ?>"
            <?= $canOpenPlaceGallery ? 'data-place-gallery' : '' ?>
        >
            <?php foreach ($galleryImages as $index => $image): ?>
                <?php if ($canOpenPlaceGallery): ?>
                    <button
                        class="place-photo-thumb<?= !empty($image['is_featured']) ? ' is-featured' : '' ?>"
                        type="button"
                        data-gallery-open="<?= (int) $index ?>"
                        data-photo-caption="<?= place_h((string)($image['photo_caption'] ?? '')) ?>"
                        data-photo-credit="<?= place_h((string)($image['photo_credit'] ?? '')) ?>"
                        aria-label="Open photo <?= (int) $index + 1 ?> of <?= count($galleryImages) ?>"
                    >
                        <img
                            src="<?= place_h(place_image_url($image['src'] ?? '')) ?>"
                            alt="<?= place_h(($image['alt_text'] ?? '') ?: $place['name']) ?>"
                            loading="lazy"
                            decoding="async"
                        >
                        <?php if (!empty($image['is_featured'])): ?>
                            <span class="place-photo-featured-label">Hero</span>
                        <?php endif; ?>
                    </button>
                <?php else: ?>
                    <div class="place-photo-thumb is-preview">
                        <img
                            src="<?= place_h(place_image_url($image['src'] ?? '')) ?>"
                            alt="<?= place_h(($image['alt_text'] ?? '') ?: $place['name']) ?>"
                            loading="lazy"
                            decoding="async"
                        >
                        <?php if (!empty($image['is_featured'])): ?>
                            <span class="place-photo-featured-label">Hero</span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php $photoCredits = array_values(array_unique(array_filter(array_map(
            static fn(array $image): string => trim((string)($image['photo_credit'] ?? '')), $galleryImages)))); ?>
        <?php if ($photoCredits): ?>
            <p class="place-photo-gallery-help">Photo credits: <?= place_h(implode(' · ', $photoCredits)) ?></p>
        <?php endif; ?>
        <p class="place-photo-gallery-help">
            <?= $canOpenPlaceGallery
                ? 'Tap a photo to see it larger.'
                : 'Sign in with a free account to enlarge and browse these photos.' ?>
        </p>
    </section>
<?php elseif ($canPreviewPlacePhotos && !empty($placePhotoFallback)): ?>
    <section class="place-photo-gallery-section" data-explorer-place-photos aria-labelledby="place-photo-gallery-heading">
        <div class="place-photo-gallery-heading">
            <div>
                <p class="place-detail-eyebrow">Photos</p>
                <h2 id="place-photo-gallery-heading">Place Gallery</h2>
            </div>
        </div>
        <div class="photo-fallback-card">
            <img src="<?= place_h($placePhotoFallback) ?>" alt="" loading="lazy" decoding="async">
            <div>
                <p>Illustration</p>
                <strong>Place photo needed</strong>
                <?php if ($canSuggestUpdate): ?>
                    <a class="photo-fallback-card-action" href="https://account.llamascout.com/update-place.php?slug=<?= rawurlencode((string) $place['slug']) ?>#contribution-photos">
                        Submit a photo
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php if ($canOpenPlaceGallery && ($galleryImages || !empty($placeFacilities))): ?>
        <dialog class="place-gallery-lightbox" id="place-gallery-lightbox" aria-label="Photo viewer">
            <div class="place-gallery-lightbox-inner">
                <div class="place-gallery-lightbox-top">
                    <span id="place-gallery-counter"></span>
                    <button type="button" class="place-gallery-close" id="place-gallery-close" aria-label="Close photo viewer">
                        <i aria-hidden="true"><?= llama_icon('x') ?></i>
                    </button>
                </div>
                <div class="place-gallery-stage">
                    <button type="button" class="place-gallery-arrow is-previous" id="place-gallery-previous" aria-label="Previous photo">
                        <i aria-hidden="true"><?= llama_icon('chevron-left') ?></i>
                    </button>
                    <img id="place-gallery-large-image" src="" alt="">
                    <button type="button" class="place-gallery-arrow is-next" id="place-gallery-next" aria-label="Next photo">
                        <i aria-hidden="true"><?= llama_icon('chevron-right') ?></i>
                    </button>
                </div>
                <p class="place-gallery-caption" id="place-gallery-caption"></p>
                <div class="place-gallery-lightbox-thumbs" id="place-gallery-lightbox-thumbs"></div>
            </div>
        </dialog>
<?php endif; ?>
