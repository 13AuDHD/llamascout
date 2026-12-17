<?php

declare(strict_types=1);

require_once __DIR__ . '/ridb-import.php';
require_once __DIR__ . '/ridb-canonical.php';
require_once __DIR__ . '/ridb-public-presentation.php';
require_once __DIR__ . '/ridb-complete-import.php';
require_once __DIR__ . '/ridb-facility-details.php';
require_once __DIR__ . '/ridb-linked-sync.php';

function llama_ridb_safe_decode(mixed $json): array
{
    if (!is_string($json) || trim($json) === '') {
        return [];
    }

    $decoded = json_decode($json, true);

    return is_array($decoded)
        ? $decoded
        : [];
}

function llama_ridb_safe_related_rows(
    PDO $ridbDb,
    string $table,
    string $facilityId
): array {
    $allowed = [
        'ridb_facility_addresses',
        'ridb_media',
        'ridb_links',
        'ridb_activities',
    ];

    if (!in_array($table, $allowed, true)) {
        throw new InvalidArgumentException(
            'Unsupported RIDB related-record table.'
        );
    }

    $stmt = $ridbDb->prepare(
        'SELECT source_json
         FROM ' . $table . '
         WHERE ridb_facility_id = ?
         ORDER BY source_record_id ASC'
    );

    $stmt->execute([$facilityId]);

    $rows = [];

    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $json) {
        $record = llama_ridb_safe_decode($json);

        if ($record) {
            $rows[] = $record;
        }
    }

    return $rows;
}

function llama_ridb_safe_cached_facility(
    PDO $ridbDb,
    string $facilityId
): array {
    $stmt = $ridbDb->prepare(
        'SELECT source_json
         FROM ridb_facilities
         WHERE ridb_facility_id = ?
         LIMIT 1'
    );

    $stmt->execute([$facilityId]);

    return llama_ridb_safe_decode(
        $stmt->fetchColumn()
    );
}

function llama_ridb_safe_cached_campsites(
    PDO $ridbDb,
    string $facilityId
): array {
    $stmt = $ridbDb->prepare(
        'SELECT
            ridb_campsite_id,
            source_json
         FROM ridb_campsites
         WHERE ridb_facility_id = ?
         ORDER BY ridb_campsite_id ASC'
    );

    $stmt->execute([$facilityId]);

    $rows = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $siteId = trim(
            (string) (
                $row['ridb_campsite_id']
                ?? ''
            )
        );

        $record = llama_ridb_safe_decode(
            $row['source_json']
            ?? ''
        );

        if ($siteId !== '' && $record) {
            /*
             * PHP converts numeric-string array keys to integers. Prefixing
             * prevents that coercion; the sync loop removes the prefix.
             */
            $rows['site:' . $siteId] = $record;
        }
    }

    return $rows;
}

function llama_ridb_safe_cached_attributes(
    PDO $ridbDb,
    string|int $siteId
): array {
    $siteId = trim((string) $siteId);

    if ($siteId === '') {
        return [];
    }

    $stmt = $ridbDb->prepare(
        'SELECT
            source_record_id,
            attribute_name,
            attribute_value,
            source_json
         FROM ridb_campsite_attributes
         WHERE ridb_campsite_id = ?
         ORDER BY id ASC'
    );

    $stmt->execute([$siteId]);

    $rows = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $decoded = llama_ridb_safe_decode(
            $row['source_json']
            ?? ''
        );

        if ($decoded) {
            // A partial provider JSON record must not conceal the normalized
            // cache name/value. The payload collector deduplicates both.
            $rows[] = $decoded;
        }

        $rows[] = [
            'AttributeID' =>
                (string) (
                    $row['source_record_id']
                    ?? ''
                ),
            'AttributeName' =>
                (string) (
                    $row['attribute_name']
                    ?? ''
                ),
            'AttributeValue' =>
                (string) (
                    $row['attribute_value']
                    ?? ''
                ),
        ];
    }

    return array_map(static fn($row)=>[
        'AttributeName'=>$row['attribute_name'],'AttributeValue'=>$row['attribute_value'],
    ],llama_ridb_site_attribute_rows([],$rows));
}

function llama_ridb_safe_fill_place_core(
    PDO $mainDb,
    int $placeId,
    array $facility,
    array $address
): int {
    // Share the same fill-only policy with the direct importer.
    llama_ridb_import_update_place($mainDb,$placeId,$facility,$address);
    [$latitude, $longitude] = llama_ridb_import_coordinate_pair(
        llama_ridb_record_value($facility,['FacilityLatitude','facilityLatitude']),
        llama_ridb_record_value($facility,['FacilityLongitude','facilityLongitude'])
    );
    $values = [
        llama_ridb_import_text(llama_ridb_record_value($facility,['FacilityName','facilityName'])),
        llama_ridb_import_text(llama_ridb_record_value($facility,['FacilityDescription','facilityDescription'])),
        $latitude, $longitude,
        llama_ridb_import_text($address['city'] ?? ''),
        llama_ridb_import_text($address['state'] ?? ''),
    ];
    return count(array_filter($values, static fn($value): bool => $value !== null && $value !== ''));
}

function llama_ridb_safe_replace_activities(
    PDO $mainDb,
    int $placeId,
    string $facilityId,
    array $activities
): int {
    if (!$activities) return 0;
    $delete = $mainDb->prepare(
        'DELETE FROM place_facility_features
         WHERE place_id = ?
           AND source_provider = ?
           AND feature_key = ?'
    );

    $delete->execute([
        $placeId,
        'Recreation.gov / RIDB',
        'activity',
    ]);

    if (!$activities) {
        return 0;
    }

    $insert = $mainDb->prepare(
        'INSERT INTO place_facility_features
        (
            place_id,
            feature_key,
            feature_value,
            qualifier,
            source_provider,
            source_external_id,
            sort_order,
            is_active
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
    );

    $count = 0;
    $sort = 10;

    foreach ($activities as $index => $activity) {
        $name = llama_ridb_import_text(
            llama_ridb_record_value(
                $activity,
                ['ActivityName', 'activityName']
            )
        );

        if ($name === null) {
            continue;
        }

        $externalId = trim(
            (string) llama_ridb_record_value(
                $activity,
                ['ActivityID', 'activityID'],
                ''
            )
        );

        if ($externalId === '') {
            $externalId =
                $facilityId
                . ':activity:'
                . ($index + 1);
        }

        $insert->execute([
            $placeId,
            'activity',
            $name,
            null,
            'Recreation.gov / RIDB',
            $externalId,
            $sort,
        ]);

        $sort += 10;
        $count++;
    }

    return $count;
}

function llama_ridb_safe_replace_links(
    PDO $mainDb,
    int $placeId,
    string $facilityId,
    array $links
): int {
    if (!$links) return 0;
    $delete = $mainDb->prepare(
        'DELETE FROM place_facility_features
         WHERE place_id = ?
           AND source_provider = ?
           AND feature_key = ?'
    );

    $delete->execute([
        $placeId,
        'Recreation.gov / RIDB',
        'source_link',
    ]);

    if (!$links) {
        return 0;
    }

    $insert = $mainDb->prepare(
        'INSERT INTO place_facility_features
        (
            place_id,
            feature_key,
            feature_value,
            qualifier,
            source_provider,
            source_external_id,
            sort_order,
            is_active
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
    );

    $count = 0;
    $sort = 1000;

    foreach ($links as $index => $link) {
        $url = trim(
            (string) llama_ridb_record_value(
                $link,
                ['URL', 'Url', 'LinkURL', 'linkURL', 'url'],
                ''
            )
        );

        if (
            $url === ''
            || preg_match('#^https?://#i', $url) !== 1
        ) {
            continue;
        }

        $title = trim(
            (string) llama_ridb_record_value(
                $link,
                ['Title', 'LinkTitle', 'LinkType', 'linkType', 'title'],
                ''
            )
        );

        $externalId = trim(
            (string) llama_ridb_record_value(
                $link,
                ['LinkID', 'linkID', 'id'],
                ''
            )
        );

        if ($externalId === '') {
            $externalId =
                $facilityId
                . ':link:'
                . ($index + 1);
        }

        $insert->execute([
            $placeId,
            'source_link',
            $url,
            $title !== ''
                ? $title
                : null,
            'Recreation.gov / RIDB',
            $externalId,
            $sort,
        ]);

        $sort += 10;
        $count++;
    }

    return $count;
}

function llama_ridb_safe_add_place_media(
    PDO $mainDb,
    int $placeId,
    int $userId,
    string $placeName,
    array $media
): int {
    if (!$media) {
        return 0;
    }

    $existingStmt = $mainDb->prepare(
        'SELECT src
         FROM place_images
         WHERE place_id = ?'
    );

    $existingStmt->execute([$placeId]);

    $existing = array_fill_keys(
        array_map(
            'strval',
            $existingStmt->fetchAll(PDO::FETCH_COLUMN)
            ?: []
        ),
        true
    );

    $featuredStmt = $mainDb->prepare(
        'SELECT COUNT(*)
         FROM place_images
         WHERE place_id = ?
           AND is_featured = 1'
    );

    $featuredStmt->execute([$placeId]);

    $hasFeatured =
        (int) $featuredStmt->fetchColumn()
        > 0;

    $sortStmt = $mainDb->prepare(
        'SELECT COALESCE(MAX(sort_order), -1)
         FROM place_images
         WHERE place_id = ?'
    );

    $sortStmt->execute([$placeId]);

    $sort =
        (int) $sortStmt->fetchColumn()
        + 1;

    $insert = $mainDb->prepare(
        'INSERT INTO place_images
        (
            place_id,
            src,
            alt_text,
            is_featured,
            sort_order,
            uploaded_by
        )
        VALUES (?, ?, ?, ?, ?, ?)'
    );

    $count = 0;

    foreach ($media as $item) {
        if (!is_array($item)) {
            continue;
        }

        $url = llama_ridb_public_media_url($item);

        if (
            $url === null
            || isset($existing[$url])
            || !llama_ridb_public_media_is_image(
                $item,
                $url
            )
        ) {
            continue;
        }

        $title = llama_ridb_public_smart_name(
            llama_ridb_record_value(
                $item,
                ['Title', 'MediaTitle', 'Subtitle'],
                ''
            )
        );

        $isFeatured =
            !$hasFeatured
            && $count === 0;

        $insert->execute([
            $placeId,
            $url,
            $title !== ''
                ? $title
                : $placeName,
            $isFeatured ? 1 : 0,
            $sort,
            $userId > 0
                ? $userId
                : null,
        ]);

        $existing[$url] = true;

        if ($isFeatured) {
            $hasFeatured = true;
        }

        $sort++;
        $count++;
    }

    return $count;
}

function llama_ridb_safe_canonical_sync(
    PDO $mainDb,
    PDO $ridbDb,
    int $placeId,
    string $facilityId
): array {
    $amenityStmt = $mainDb->prepare(
        'SELECT *
         FROM place_amenities
         WHERE place_id = ?
         LIMIT 1'
    );

    $amenityStmt->execute([$placeId]);

    $amenitySnapshot = $amenityStmt->fetch(
        PDO::FETCH_ASSOC
    );

    $result = llama_ridb_canonical_sync_place(
        $mainDb,
        $ridbDb,
        $placeId,
        $facilityId,
        true
    );

    if (
        !is_array($amenitySnapshot)
        || !$amenitySnapshot
    ) {
        $result['answer_count'] += llama_ridb_canonical_fill_shared_amenities(
            $mainDb,$placeId,$result['shared_amenity_values']??[]
        );
        return $result;
    }

    unset($amenitySnapshot['place_id']);

    $columns = [];
    $values = [];

    foreach ($amenitySnapshot as $column => $value) {
        if (
            !preg_match(
                '/^[a-z0-9_]+$/',
                (string) $column
            )
        ) {
            continue;
        }

        $columns[] =
            '`'
            . $column
            . '` = ?';

        $values[] = $value;
    }

    if ($columns) {
        $values[] = $placeId;

        $restore = $mainDb->prepare(
            'UPDATE place_amenities
             SET '
            . implode(', ', $columns)
            . '
             WHERE place_id = ?'
        );

        $restore->execute($values);
    }

    $result['answer_count'] += llama_ridb_canonical_fill_shared_amenities(
        $mainDb,$placeId,$result['shared_amenity_values']??[]
    );
    return $result;
}

function llama_ridb_safe_sync_facility(
    PDO $mainDb,
    PDO $ridbDb,
    int $userId,
    string $facilityId
): array {
    $facilityId = trim($facilityId);

    if ($facilityId === '') {
        throw new InvalidArgumentException(
            'A RIDB facility ID is required.'
        );
    }

    $placeId = llama_ridb_import_find_place(
        $mainDb,
        $facilityId
    );

    if ($placeId === null) {
        throw new RuntimeException(
            'This RIDB facility has not been imported into Llama Scout yet.'
        );
    }

    if (llama_ridb_import_source_count($mainDb,$placeId) > 1) {
        return llama_ridb_link_sync($mainDb,$ridbDb,$userId,$placeId,$facilityId);
    }

    $facility = llama_ridb_safe_cached_facility(
        $ridbDb,
        $facilityId
    );

    if (!$facility) {
        throw new RuntimeException(
            'The local RIDB mirror does not contain this facility.'
        );
    }

    $addresses = llama_ridb_safe_related_rows(
        $ridbDb,
        'ridb_facility_addresses',
        $facilityId
    );

    $activities = llama_ridb_safe_related_rows(
        $ridbDb,
        'ridb_activities',
        $facilityId
    );

    $links = llama_ridb_safe_related_rows(
        $ridbDb,
        'ridb_links',
        $facilityId
    );

    $media = llama_ridb_safe_related_rows(
        $ridbDb,
        'ridb_media',
        $facilityId
    );

    $sites = llama_ridb_safe_cached_campsites(
        $ridbDb,
        $facilityId
    );

    $address = llama_ridb_import_address(
        $addresses
    );

    $coreFillCount = llama_ridb_safe_fill_place_core(
        $mainDb,
        $placeId,
        $facility,
        $address
    );

    llama_ridb_import_link_source(
        $mainDb,
        $placeId,
        $facilityId,
        $facility
    );

    llama_ridb_import_facility_facts(
        $mainDb,
        $placeId,
        $facilityId,
        $facility,
        $address
    );

    $activityCount = llama_ridb_safe_replace_activities(
        $mainDb,
        $placeId,
        $facilityId,
        $activities
    );

    $linkCount = llama_ridb_safe_replace_links(
        $mainDb,
        $placeId,
        $facilityId,
        $links
    );

    // A cached mirror can be empty or partial. Absence is not a closure.

    $camp=llama_ridb_import_camp_defaults($mainDb,$placeId,$facility);
    $loopFacility = llama_ridb_site_loop_storage_ready($mainDb) ? $facilityId : null;
    $mainDb->beginTransaction();
    try {
    llama_ridb_site_lock_place($mainDb, $placeId);
    $screen = llama_ridb_site_import_screen($mainDb,$placeId,$sites,$facilityId);
    $review = $screen['review'];
    $retained = $screen['retained'];
    $siteCount = 0;
    $attributeCount = 0;

    foreach ($sites as $siteKey => $site) {
        $siteId = str_starts_with(
            (string) $siteKey,
            'site:'
        )
            ? substr(
                (string) $siteKey,
                5
            )
            : (string) $siteKey;

        $siteId = trim($siteId);

        if ($siteId === '' || isset($review['site:' . $siteId]) || isset($retained['site:' . $siteId])) {
            continue;
        }

        $attributes =
            llama_ridb_safe_cached_attributes(
                $ridbDb,
                $siteId
            );

        $payload =
            llama_ridb_import_site_payload(
                $site,
                $attributes,
                $camp
            );

        $campsiteId =
            llama_ridb_import_upsert_site(
                $mainDb,
                $placeId,
                $siteId,
                $payload,
                $loopFacility,
                $site
            );

        llama_ridb_import_upsert_site_facts(
            $mainDb,
            $campsiteId,
            $siteId,
            $payload['facts']
            ?? []
        );

        llama_ridb_import_replace_site_features(
            $mainDb,
            $campsiteId,
            $siteId,
            $payload['features']
            ?? []
        );

        $siteCount++;
        $attributeCount +=
            count($attributes);
    }

    $mainDb->commit();
    } catch (Throwable $siteError) {
        if ($mainDb->inTransaction()) $mainDb->rollBack();
        throw $siteError;
    }

    $canonical = llama_ridb_safe_canonical_sync(
        $mainDb,
        $ridbDb,
        $placeId,
        $facilityId
    );

    $complete = llama_ridb_complete_campsite_import(
        $mainDb,
        $ridbDb,
        $userId,
        $placeId,
        $facilityId
    );

    $nameStmt = $mainDb->prepare(
        'SELECT
            name,
            slug
         FROM places
         WHERE id = ?
         LIMIT 1'
    );

    $nameStmt->execute([$placeId]);

    $placeRow =
        $nameStmt->fetch(PDO::FETCH_ASSOC)
        ?: [];

    $placeMediaCount = llama_ridb_safe_add_place_media(
        $mainDb,
        $placeId,
        $userId,
        (string) (
            $placeRow['name']
            ?? 'Llama Scout Place'
        ),
        $media
    );

    // Do not normalize existing Site names again; they may be curated.
    llama_ridb_log_sync_run(
        $ridbDb,
        'production_safe_sync',
        'success',
        1 + $siteCount + $attributeCount,
        1 + $siteCount + $attributeCount,
        'Safely synchronized facility '
        . $facilityId
        . ' to Place #'
        . $placeId
        . ' from the local RIDB mirror.'
    );

    return [
        'place_id' => $placeId,
        'slug' =>
            (string) (
                $placeRow['slug']
                ?? ''
            ),
        'created' => false,
        'sync_mode' => 'safe',
        'campsites' => $siteCount,
        'review_sites' => count($review),
        'linked_source_records' => count($retained),
        'site_identity_review' => array_values($review),
        'attributes' => $attributeCount,
        'canonical_answers' =>
            (int) (
                $canonical['answer_count']
                ?? 0
            ),
        'core_fields_imported' => $coreFillCount,
        'media_imported' => $placeMediaCount,
        'facility_links_imported' => $linkCount,
        'facility_activities_imported' => $activityCount,
        'sites_enriched' =>
            (int) (
                $complete['sites_enriched']
                ?? 0
            ),
        'site_metadata_imported' =>
            (int) (
                $complete['site_metadata_imported']
                ?? 0
            ),
        'site_media_imported' =>
            (int) (
                $complete['site_media_imported']
                ?? 0
            ),
    ];
}
