<?php

declare(strict_types=1);

/**
 * Contributor location galleries share a 15-photo limit; staff curation is uncapped.
 *
 * Photo staging is deliberately separate: Update and Report attachments may
 * use smaller per-submission limits and do not redefine a location gallery.
 */
const LLAMA_LOCATION_GALLERY_PHOTO_LIMIT = 15;

function llama_location_gallery_photo_limit(string $scope): int
{
    if (!in_array($scope, ['place', 'site', 'area', 'resource'], true)) {
        throw new InvalidArgumentException('Unsupported location photo gallery.');
    }

    return LLAMA_LOCATION_GALLERY_PHOTO_LIMIT;
}


/** Contributor capacity, including existing imported or staff-added photos. */
function llama_location_gallery_assert_room(string $scope, int $existing, int $incoming): void
{
    $remaining = max(0, llama_location_gallery_photo_limit($scope) - $existing);
    if ($incoming > $remaining) {
        throw new InvalidArgumentException('This gallery has room for only ' . $remaining . ' more contributor photo(s).');
    }
}
