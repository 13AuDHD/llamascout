<?php

declare(strict_types=1);

// Place-owned Resources share the authorized Parent Place's visibility.
require_once dirname(__DIR__, 2) . '/app/resources.php';

$parentPlaceId = (int) ($place['id'] ?? 0);
$placeFacilities = $placeFacilities ?? llama_place_facilities($db, $parentPlaceId);
if (!$placeFacilities) {
    return;
}
?>
<section class="place-linked-facilities" aria-labelledby="place-linked-facilities-heading">
    <h3 id="place-linked-facilities-heading">Resources (<?= count($placeFacilities) ?>)</h3>
    <div class="place-linked-facilities-grid place-campsites-list" aria-label="Resources">
        <?php foreach ($placeFacilities as $facility): ?>
            <?php
            $facilityServices = array_values(array_filter(
                (array) ($facility['services'] ?? []),
                static fn (mixed $service): bool => is_array($service)
                    && !empty($service['is_active'])
            ));
            $facilityType = llama_resource_type_label((string) ($facility['resource_type'] ?? ''));
            $facilitySummary = array_values(array_unique(array_filter(array_merge(
                [$facilityType],
                array_map(
                    static fn (array $service): string =>
                        llama_resource_service_type_label((string) ($service['service_type'] ?? '')),
                    $facilityServices
                )
            ))));
            ?>
            <a class="place-campsite-row place-linked-facility"
                id="linked-facility-<?= (int) $facility['id'] ?>"
                data-explorer-resource="<?= place_h((string) $facility['slug']) ?>"
                href="/place.php?slug=<?= rawurlencode((string) $place['slug']) ?>&amp;resource=<?= rawurlencode((string) $facility['slug']) ?>">
                <span class="place-campsite-row-name"><?= place_h((string) $facility['name']) ?></span>
                <?php if ($facilitySummary): ?>
                    <span class="place-campsite-row-summary"><?= place_h(implode(' · ', $facilitySummary)) ?></span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </div>
</section>
