<?php

declare(strict_types=1);

require_once __DIR__ . '/place-map-area-details.php';
require_once __DIR__ . '/place-map-pricing.php';
require_once __DIR__ . '/place-map-site-classes.php';

const LLAMA_PLACE_MAP_FEATURE_GEOMETRY_POLYGON = 'polygon';
const LLAMA_PLACE_MAP_FEATURE_GEOMETRY_POINT = 'point';
const LLAMA_PLACE_MAP_FEATURE_GEOMETRY_UNMAPPED = 'unmapped';
const LLAMA_PLACE_MAP_FEATURE_SRID = 4326;
const LLAMA_PLACE_MAP_FEATURE_CRS = 'EPSG:4326';

function llama_place_map_feature_types(): array
{
    return [
        'place_boundary' => 'Place boundary',
        'camping_area' => 'Camping area',
        'parking_area' => 'Parking area',
        'facility_area' => 'Resource / amenity',
        'camping_site' => 'Individual campsite',
    ];
}


/**
 * Facility types are shared by editor choices, save validation and map labels.
 * Specific amenity questions belong in the canonical Area report, not here.
 */
function llama_place_facility_kind_options(): array
{
    return [
        'restroom' => 'Restroom / bathhouse',
        'shower' => 'Shower facility',
        'water' => 'Water spigot / fill',
        'dump' => 'Dump station',
        'laundry' => 'Laundry',
        'pool' => 'Swimming pool',
        'playground' => 'Playground',
        'trash' => 'Trash / recycling',
        'firewood' => 'Firewood',
        'propane' => 'Propane',
        'recreation' => 'Recreation facility',
        'other' => 'Other resource',
    ];
}

function llama_place_map_camping_site_type_options(): array
{
    return [
        'rv_site' => 'RV site',
        'tent_site' => 'Tent site',
        'mixed_site' => 'Mixed-use campsite',
        'equestrian_site' => 'Equestrian',
        'picnic_site' => 'Picnic site',
        'vehicle_site' => 'Vehicle campsite',
        'group_site' => 'Group site',
        'other' => 'Other',
    ];
}

function llama_place_map_camping_site_parking_style_options(): array
{
    return [
        'pull_through' => 'Pull-through',
        'back_in' => 'Back-in',
        'pull_in' => 'Pull-in',
        'parallel' => 'Parallel',
        'other' => 'Other',
        'unknown' => 'Unknown',
    ];
}

function llama_place_map_camping_site_hookup_options(): array
{
    return [
        'full' => 'Full hookups',
        'electric_water' => 'Electric + water',
        'electric_only' => 'Electric only',
        'water_only' => 'Water only',
        'none' => 'No hookups',
        'varies' => 'Varies',
        'unknown' => 'Unknown',
    ];
}

function llama_place_map_camping_site_accessible_options(): array
{
    return [
        'yes' => 'Yes',
        'no' => 'No',
        'unknown' => 'Unknown',
    ];
}

function llama_place_map_feature_validate_site_details(
    PDO $db,
    int $placeId,
    string $featureType,
    mixed $details
): array {
    if ($featureType !== 'camping_site') {
        return [];
    }

    if (!is_array($details)) {
        $details = [];
    }

    $parentFeatureId =
        max(
            0,
            (int) (
                $details['camping_area_feature_id']
                ?? 0
            )
        );

    // Sites may be mapped without an enclosing Area. An Area is a separate
    // optional reporting parent, not a prerequisite for a Site boundary.
    $parentFeatureType = '';

    if ($parentFeatureId > 0) {
        $parentStmt = $db->prepare(
            'SELECT feature_type
             FROM place_map_features
             WHERE id = ?
               AND place_id = ?
               AND feature_type IN ("camping_area", "parking_area")
               AND is_active = 1
             LIMIT 1'
        );

        $parentStmt->execute([
            $parentFeatureId,
            $placeId,
        ]);

        $parentFeatureType =
            (string) ($parentStmt->fetchColumn() ?: '');

        if ($parentFeatureType === '') {
            throw new InvalidArgumentException(
                'The selected parent Area is not available.'
            );
        }
    }

    $siteClassId =
        max(
            0,
            (int) (
                $details['site_class_id']
                ?? 0
            )
        );

    if (
        $siteClassId > 0
        && $parentFeatureType !== 'camping_area'
    ) {
        throw new InvalidArgumentException(
            'Site pricing classes are only available for Sites inside a Camping area.'
        );
    }

    if (
        $siteClassId > 0
        && !llama_place_map_site_class_belongs_to_area(
            $db,
            $siteClassId,
            $parentFeatureId
        )
    ) {
        throw new InvalidArgumentException(
            'The selected Site pricing class does not belong to this Area.'
        );
    }

    $siteCode =
        trim(
            (string) (
                $details['site_code']
                ?? ''
            )
        );

    if (mb_strlen($siteCode) > 60) {
        throw new InvalidArgumentException(
            'Site identifiers can be up to 60 characters.'
        );
    }

    $siteType =
        trim(
            (string) (
                $details['site_type']
                ?? ''
            )
        );

    if (
        $siteType !== ''
        && !array_key_exists(
            $siteType,
            llama_place_map_camping_site_type_options()
        )
    ) {
        throw new InvalidArgumentException(
            'Choose a valid Site type.'
        );
    }

    $parkingStyle =
        trim(
            (string) (
                $details['parking_style']
                ?? ''
            )
        );

    if (
        $parkingStyle !== ''
        && !array_key_exists(
            $parkingStyle,
            llama_place_map_camping_site_parking_style_options()
        )
    ) {
        throw new InvalidArgumentException(
            'Choose a valid Site parking style.'
        );
    }

    $hookupStatus =
        trim(
            (string) (
                $details['hookup_status']
                ?? ''
            )
        );

    if (
        $hookupStatus !== ''
        && !array_key_exists(
            $hookupStatus,
            llama_place_map_camping_site_hookup_options()
        )
    ) {
        throw new InvalidArgumentException(
            'Choose a valid Site hookup status.'
        );
    }

    $accessibleStatus =
        trim(
            (string) (
                $details['accessible_status']
                ?? ''
            )
        );

    if (
        $accessibleStatus !== ''
        && !array_key_exists(
            $accessibleStatus,
            llama_place_map_camping_site_accessible_options()
        )
    ) {
        throw new InvalidArgumentException(
            'Choose a valid accessibility status.'
        );
    }

    return [
        'camping_area_feature_id' =>
            $parentFeatureId > 0 ? $parentFeatureId : null,

        'site_class_id' =>
            $siteClassId > 0
                ? $siteClassId
                : null,

        'site_code' =>
            $siteCode !== ''
                ? $siteCode
                : null,

        'site_type' =>
            $siteType !== ''
                ? $siteType
                : null,

        'parking_style' =>
            $parkingStyle !== ''
                ? $parkingStyle
                : null,

        'hookup_status' =>
            $hookupStatus !== ''
                ? $hookupStatus
                : null,

        'accessible_status' =>
            $accessibleStatus !== ''
                ? $accessibleStatus
                : null,
    ];
}

function llama_place_map_feature_site_details_save(
    PDO $db,
    int $featureId,
    int $userId,
    string $featureType,
    array $details
): void {
    if ($featureType !== 'camping_site') {
        $stmt = $db->prepare(
            'DELETE FROM place_map_camping_sites
             WHERE feature_id = ?'
        );

        $stmt->execute([$featureId]);

        return;
    }

    $stmt = $db->prepare(
        'INSERT INTO place_map_camping_sites
        (
            feature_id,
            camping_area_feature_id,
            site_class_id,
            site_code,
            site_type,
            parking_style,
            hookup_status,
            accessible_status,
            created_by,
            updated_by,
            created_at,
            updated_at
        )
        VALUES
        (
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            UTC_TIMESTAMP(),
            UTC_TIMESTAMP()
        )
        ON DUPLICATE KEY UPDATE
            camping_area_feature_id =
                VALUES(camping_area_feature_id),
            site_class_id =
                VALUES(site_class_id),
            site_code =
                VALUES(site_code),
            site_type =
                VALUES(site_type),
            parking_style =
                VALUES(parking_style),
            hookup_status =
                VALUES(hookup_status),
            accessible_status =
                VALUES(accessible_status),
            updated_by =
                VALUES(updated_by),
            updated_at =
                UTC_TIMESTAMP()'
    );

    $stmt->execute([
        $featureId,
        $details['camping_area_feature_id'],
        $details['site_class_id'],
        $details['site_code'],
        $details['site_type'],
        $details['parking_style'],
        $details['hookup_status'],
        $details['accessible_status'],
        $userId,
        $userId,
    ]);
}

function llama_place_map_feature_source_types(): array
{
    return [
        'manual',
        'gps',
        'mixed',
    ];
}

function llama_place_map_feature_type_is_valid(string $type): bool
{
    return array_key_exists(
        strtolower(trim($type)),
        llama_place_map_feature_types()
    );
}

/** Facility Areas are points; existing Place/Area boundaries stay polygons. */
function llama_place_map_feature_validate_point(array $geometry): array
{
    if (strtolower((string) ($geometry['type'] ?? '')) !== 'point') {
        throw new InvalidArgumentException('Resource markers require Point geometry.');
    }
    $coords = $geometry['coordinates'] ?? null;
    if (!is_array($coords) || count($coords) !== 2
        || !is_numeric($coords[0]) || !is_numeric($coords[1])) {
        throw new InvalidArgumentException('Provide longitude and latitude.');
    }
    $lng = round((float) $coords[0], 7);
    $lat = round((float) $coords[1], 7);
    if (!is_finite($lng) || !is_finite($lat)
        || $lng < -180 || $lng > 180 || $lat < -90 || $lat > 90
        || ($lng == 0 && $lat == 0)) {
        throw new InvalidArgumentException('Invalid facility Area coordinates.');
    }
    return ['type' => 'Point', 'coordinates' => [$lng, $lat]];
}

function llama_place_map_feature_point_wkt(array $geometry): string
{
    [$lng, $lat] = llama_place_map_feature_validate_point($geometry)['coordinates'];
    return sprintf('POINT(%.7F %.7F)', $lng, $lat);
}

function llama_place_map_feature_validate_polygon(array $geometry): array
{
    if (
        strtolower((string) ($geometry['type'] ?? ''))
        !== 'polygon'
    ) {
        throw new InvalidArgumentException(
            'Mapped Areas V1 accepts polygon geometry only.'
        );
    }

    $coordinates = $geometry['coordinates'] ?? null;

    if (
        !is_array($coordinates)
        || count($coordinates) !== 1
        || !is_array($coordinates[0])
    ) {
        throw new InvalidArgumentException(
            'Polygon geometry must contain one outer boundary.'
        );
    }

    $ring = array_values($coordinates[0]);

    if (count($ring) < 3) {
        throw new InvalidArgumentException(
            'A mapped area needs at least three points.'
        );
    }

    if (count($ring) > 500) {
        throw new InvalidArgumentException(
            'This mapped area has too many points.'
        );
    }

    $normalized = [];

    foreach ($ring as $point) {
        if (
            !is_array($point)
            || count($point) < 2
            || !is_numeric($point[0])
            || !is_numeric($point[1])
        ) {
            throw new InvalidArgumentException(
                'Every mapped-area point needs a valid longitude and latitude.'
            );
        }

        /*
         * GeoJSON coordinate order is longitude, latitude.
         * Seven decimal places preserves more precision than normal
         * consumer GPS can provide while keeping output deterministic.
         */
        $longitude = round((float) $point[0], 7);
        $latitude = round((float) $point[1], 7);

        if (
            $longitude < -180
            || $longitude > 180
            || $latitude < -90
            || $latitude > 90
        ) {
            throw new InvalidArgumentException(
                'A mapped-area point is outside the valid coordinate range.'
            );
        }

        $normalized[] = [
            $longitude,
            $latitude,
        ];
    }

    $first = $normalized[0];
    $last = $normalized[count($normalized) - 1];

    if (
        abs($first[0] - $last[0]) > 0.0000001
        || abs($first[1] - $last[1]) > 0.0000001
    ) {
        $normalized[] = $first;
    }

    if (count($normalized) < 4) {
        throw new InvalidArgumentException(
            'A mapped area needs at least three distinct points.'
        );
    }

    return [
        'type' => 'Polygon',
        'coordinates' => [
            $normalized,
        ],
    ];
}

function llama_place_map_feature_polygon_wkt(array $geometry): string
{
    $geometry =
        llama_place_map_feature_validate_polygon(
            $geometry
        );

    $ring =
        (array) (
            $geometry['coordinates'][0]
            ?? []
        );

    $pairs = [];

    foreach ($ring as $point) {
        $pairs[] =
            number_format(
                (float) $point[0],
                7,
                '.',
                ''
            )
            . ' '
            . number_format(
                (float) $point[1],
                7,
                '.',
                ''
            );
    }

    return
        'POLYGON(('
        . implode(',', $pairs)
        . '))';
}

function llama_place_map_feature_validate_source_type(
    string $sourceType
): string {
    $sourceType =
        strtolower(
            trim($sourceType)
        );

    if (
        !in_array(
            $sourceType,
            llama_place_map_feature_source_types(),
            true
        )
    ) {
        return 'manual';
    }

    return $sourceType;
}

function llama_place_map_feature_validate_accuracy(
    mixed $accuracy
): ?float {
    if (
        $accuracy === null
        || $accuracy === ''
    ) {
        return null;
    }

    if (!is_numeric($accuracy)) {
        throw new InvalidArgumentException(
            'GPS accuracy must be numeric.'
        );
    }

    $accuracy = round((float) $accuracy, 2);

    if (
        $accuracy < 0
        || $accuracy > 100000
    ) {
        throw new InvalidArgumentException(
            'GPS accuracy is outside the supported range.'
        );
    }

    return $accuracy;
}

function llama_place_map_feature_validate_metadata(
    mixed $metadata,
    int $vertexCount
): array {
    if (!is_array($metadata)) {
        return [];
    }

    $clean = [
        'coordinate_system' =>
            LLAMA_PLACE_MAP_FEATURE_CRS,
    ];

    $vertices =
        $metadata['vertices']
        ?? [];

    if (is_array($vertices)) {
        $cleanVertices = [];

        foreach (
            array_slice(
                array_values($vertices),
                0,
                $vertexCount
            )
            as $vertex
        ) {
            if (!is_array($vertex)) {
                $cleanVertices[] = [
                    'source' => 'manual',
                ];

                continue;
            }

            $source =
                strtolower(
                    trim(
                        (string) (
                            $vertex['source']
                            ?? 'manual'
                        )
                    )
                );

            if (
                !in_array(
                    $source,
                    [
                        'manual',
                        'gps',
                    ],
                    true
                )
            ) {
                $source = 'manual';
            }

            $cleanVertex = [
                'source' => $source,
            ];

            if (
                isset($vertex['accuracy_m'])
                && is_numeric($vertex['accuracy_m'])
            ) {
                $accuracy =
                    round(
                        (float) $vertex['accuracy_m'],
                        2
                    );

                if (
                    $accuracy >= 0
                    && $accuracy <= 100000
                ) {
                    $cleanVertex['accuracy_m'] =
                        $accuracy;
                }
            }

            $capturedAt =
                trim(
                    (string) (
                        $vertex['captured_at']
                        ?? ''
                    )
                );

            if ($capturedAt !== '') {
                $cleanVertex['captured_at'] =
                    mb_substr(
                        $capturedAt,
                        0,
                        40
                    );
            }

            if (
                !empty(
                    $vertex['adjusted']
                )
            ) {
                $cleanVertex['adjusted'] =
                    true;

                $adjustedAt =
                    trim(
                        (string) (
                            $vertex['adjusted_at']
                            ?? ''
                        )
                    );

                if ($adjustedAt !== '') {
                    $cleanVertex['adjusted_at'] =
                        mb_substr(
                            $adjustedAt,
                            0,
                            40
                        );
                }
            }

            $cleanVertices[] =
                $cleanVertex;
        }

        while (
            count($cleanVertices)
            < $vertexCount
        ) {
            $cleanVertices[] = [
                'source' => 'manual',
            ];
        }

        $clean['vertices'] =
            $cleanVertices;
    }

    $gpsSummary =
        $metadata['gps_summary']
        ?? null;

    if (is_array($gpsSummary)) {
        $summary = [];

        foreach (
            [
                'average_accuracy_m',
                'best_accuracy_m',
                'worst_accuracy_m',
            ]
            as $key
        ) {
            if (
                isset($gpsSummary[$key])
                && is_numeric($gpsSummary[$key])
            ) {
                $value =
                    round(
                        (float) $gpsSummary[$key],
                        2
                    );

                if (
                    $value >= 0
                    && $value <= 100000
                ) {
                    $summary[$key] =
                        $value;
                }
            }
        }

        if ($summary) {
            $clean['gps_summary'] =
                $summary;
        }
    }

    // Preserve the precise source identity for imported OSM geometry.
    // Never accept an arbitrary URL as an OSM source.
    $osm=$metadata['osm_source'] ?? null;
    if (is_array($osm) && ($osm['provider'] ?? '')==='OpenStreetMap'
        && preg_match('~^(way|relation)/[1-9][0-9]{0,19}$~D',(string)($osm['identity'] ?? ''))) {
        $clean['osm_source']=['provider'=>'OpenStreetMap','identity'=>$osm['identity'],
            'url'=>'https://www.openstreetmap.org/'.$osm['identity']];
        if (preg_match('/^[a-f0-9]{64}$/D',(string)($osm['baseline_hash']??''))) $clean['osm_source']['baseline_hash']=$osm['baseline_hash'];
        if (!empty($osm['geometry_edited'])) $clean['osm_source']['geometry_edited']=true;
        if (is_string($osm['snapshot_date']??null) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$osm['snapshot_date'])) $clean['osm_source']['snapshot_date']=$osm['snapshot_date'];
    }
    $boundary=$metadata['boundary_source']??null;
    if (is_array($boundary)) {
        require_once __DIR__.'/campground-boundary-fallback.php';
        $provider=is_string($boundary['provider']??null)?$boundary['provider']:'';
        if (in_array($provider,['Site GPS estimate','CPW Site estimate'],true) && ($boundary['site_count']??0)>=3 && ($boundary['site_count']??0)<=5000) {
            $clean['boundary_source']=['provider'=>$provider,'site_count'=>(int)$boundary['site_count'],'buffer_m'=>15];
            if ($provider==='CPW Site estimate') $clean['boundary_source']['url']=llama_boundary_cpw_url();
        } elseif (isset(llama_boundary_agencies()[$provider]) && preg_match('/^[1-9][0-9]{0,18}$/D',(string)($boundary['identity']??''))) {
            $clean['boundary_source']=['provider'=>$provider,'identity'=>(string)$boundary['identity'],'url'=>llama_boundary_agencies()[$provider]['url']];
        }
        if (isset($clean['boundary_source'])&&!empty($boundary['geometry_edited'])) $clean['boundary_source']['geometry_edited']=true;
    }
    return $clean;
}

function llama_place_map_features(
    PDO $db,
    int $placeId,
    bool $activeOnly = true,
    bool $linkedSitesOnly = false
): array {
    if ($placeId < 1) {
        return [];
    }

    $sql =
        'SELECT
            place_map_features.id AS id,
            place_map_features.place_id AS place_id,
            place_map_features.feature_type AS feature_type,
            place_map_features.label AS label,
            place_map_features.geometry_type AS geometry_type,
            place_map_features.source_type AS source_type,
            place_map_features.accuracy_m AS accuracy_m,
            place_map_features.metadata_json AS metadata_json,

            area_details.area_use AS area_use,
            area_details.fee_status AS fee_status,
            area_details.overnight_status AS overnight_status,

            site_details.camping_area_feature_id
                AS camping_area_feature_id,
            site_details.site_class_id
                AS site_class_id,
            site_details.site_code AS site_code,
            site_details.site_type AS site_type,
            site_details.parking_style AS parking_style,
            site_details.hookup_status AS hookup_status,
            site_details.accessible_status
                AS accessible_status,

            parent_area.label AS parent_area_label,

            place_map_features.created_by AS created_by,
            place_map_features.updated_by AS updated_by,
            place_map_features.verified_at AS verified_at,
            place_map_features.created_at AS created_at,
            place_map_features.updated_at AS updated_at,
            place_map_features.is_active AS is_active,

            ST_SRID(place_map_features.geometry)
                AS geometry_srid,

            ST_NumPoints(
                ST_ExteriorRing(
                    place_map_features.geometry
                )
            ) AS geometry_point_count,

            CASE
                WHEN place_map_features.geometry IS NULL THEN NULL
                WHEN place_map_features.geometry_type = "point"
                    THEN ST_AsGeoJSON(place_map_features.geometry, 7)
                WHEN ST_NumPoints(
                    ST_ExteriorRing(
                        place_map_features.geometry
                    )
                ) <= 501
                THEN ST_AsGeoJSON(
                    place_map_features.geometry,
                    7
                )
                ELSE NULL
            END AS geometry_geojson

         FROM place_map_features

         LEFT JOIN place_map_area_details AS area_details
            ON area_details.feature_id =
                place_map_features.id

         LEFT JOIN place_map_camping_sites AS site_details
            ON site_details.feature_id =
                place_map_features.id

         LEFT JOIN place_map_features AS parent_area
            ON parent_area.id =
                site_details.camping_area_feature_id

         WHERE place_map_features.place_id = ?';

    if ($activeOnly) {
        $sql .=
            ' AND place_map_features.is_active = 1';
    }

    /*
     * The production map editor works with the unified Site identity. A
     * camping_site polygon is part of that Site only when an active
     * place_campsites row points at it. Historical orphan map-only Site
     * geometry is deliberately excluded from the normal editor before any
     * GeoJSON conversion or pricing hydration occurs.
     */
    if ($linkedSitesOnly) {
        $sql .=
            ' AND (
                place_map_features.feature_type <> "camping_site"
                OR EXISTS (
                    SELECT 1
                    FROM place_campsites AS linked_site
                    WHERE linked_site.place_id =
                        place_map_features.place_id
                      AND linked_site.map_feature_id =
                        place_map_features.id
                      AND linked_site.is_active = 1
                )
            )';
    }

    $sql .=
        ' ORDER BY
            place_map_features.sort_order ASC,
            place_map_features.id ASC';

    $stmt = $db->prepare($sql);
    $stmt->execute([$placeId]);

    $features = [];

    foreach (
        $stmt->fetchAll(PDO::FETCH_ASSOC)
        ?: []
        as $row
    ) {
        $geometryPointCount =
            max(
                0,
                (int) (
                    $row['geometry_point_count']
                    ?? 0
                )
            );

        if ($geometryPointCount > 501) {
            error_log(
                'Llama Scout skipped oversized map feature #'
                . (int) ($row['id'] ?? 0)
                . ' with '
                . $geometryPointCount
                . ' polygon points.'
            );

            continue;
        }

        $geometry =
            json_decode(
                (string) (
                    $row['geometry_geojson']
                    ?? ''
                ),
                true
            );

        $unmappedArea = $row['geometry_type'] === LLAMA_PLACE_MAP_FEATURE_GEOMETRY_UNMAPPED
            && $row['geometry_geojson'] === null
            && in_array((string) ($row['feature_type'] ?? ''), [
                'camping_area', 'parking_area', 'facility_area'
            ], true);
        if (!is_array($geometry) && !$unmappedArea) {
            continue;
        }

        /*
         * Historical geometry should never be allowed to crash the editor.
         * Validate each stored polygon before it reaches Leaflet; skip a bad
         * record and leave the rest of the Place layout usable.
         */
        try {
            if (!$unmappedArea) {
                $geometry = (string) ($row['geometry_type'] ?? '')
                    === LLAMA_PLACE_MAP_FEATURE_GEOMETRY_POINT
                        ? llama_place_map_feature_validate_point($geometry)
                        : llama_place_map_feature_validate_polygon($geometry);
            } else {
                $geometry = null;
            }
        } catch (InvalidArgumentException $exception) {
            error_log(
                'Llama Scout skipped invalid map feature #'
                . (int) ($row['id'] ?? 0)
                . ': '
                . $exception->getMessage()
            );

            continue;
        }

        $metadata =
            json_decode(
                (string) (
                    $row['metadata_json']
                    ?? ''
                ),
                true
            );

        $features[] = [
            'id' =>
                (int) $row['id'],

            'place_id' =>
                (int) $row['place_id'],

            'feature_type' =>
                (string) $row['feature_type'],

            'label' =>
                (string) (
                    $row['label']
                    ?? ''
                ),

            'geometry_type' =>
                (string) $row['geometry_type'],

            'crs' =>
                LLAMA_PLACE_MAP_FEATURE_CRS,

            'srid' =>
                (int) (
                    $row['geometry_srid']
                    ?? 0
                ),

            'source_type' =>
                (string) (
                    $row['source_type']
                    ?? 'manual'
                ),

            'accuracy_m' =>
                $row['accuracy_m'] === null
                    ? null
                    : (float) $row['accuracy_m'],

            'metadata' =>
                is_array($metadata)
                    ? $metadata
                    : [],

            'area_details' =>
                llama_place_map_feature_area_details_for_read(
                    (string) $row['feature_type'],
                    [
                        'area_use' =>
                            $row['area_use']
                            ?? null,

                        'fee_status' =>
                            $row['fee_status']
                            ?? null,

                        'overnight_status' =>
                            $row['overnight_status']
                            ?? null,
                    ]
                ),

            'site_details' =>
                array_filter(
                    [
                        'camping_area_feature_id' =>
                            $row[
                                'camping_area_feature_id'
                            ]
                            === null
                                ? null
                                : (int) $row[
                                    'camping_area_feature_id'
                                ],

                        'parent_area_label' =>
                            $row['parent_area_label']
                            ?? null,

                        'site_class_id' =>
                            $row['site_class_id']
                            === null
                                ? null
                                : (int) $row['site_class_id'],

                        'site_code' =>
                            $row['site_code']
                            ?? null,

                        'site_type' =>
                            $row['site_type']
                            ?? null,

                        'parking_style' =>
                            $row['parking_style']
                            ?? null,

                        'hookup_status' =>
                            $row['hookup_status']
                            ?? null,

                        'accessible_status' =>
                            $row['accessible_status']
                            ?? null,
                    ],
                    static fn (
                        mixed $value
                    ): bool =>
                        $value !== null
                        && $value !== ''
                ),

            'created_by' =>
                $row['created_by'] === null
                    ? null
                    : (int) $row['created_by'],

            'updated_by' =>
                $row['updated_by'] === null
                    ? null
                    : (int) $row['updated_by'],

            'verified_at' =>
                $row['verified_at'],

            'created_at' =>
                $row['created_at'],

            'updated_at' =>
                $row['updated_at'],

            'is_active' =>
                (int) $row['is_active']
                === 1,

            'geometry' =>
                $geometry,
            'is_mapped' =>
                $geometry !== null,
        ];
    }

    if (!$features) {
        return [];
    }

    $featureIds =
        array_values(
            array_map(
                static fn (array $feature): int =>
                    (int) $feature['id'],
                $features
            )
        );

    $rateGroups = [];

    if ($featureIds) {
        $placeholders =
            implode(
                ',',
                array_fill(
                    0,
                    count($featureIds),
                    '?'
                )
            );

        $rateStmt = $db->prepare(
            'SELECT
                id,
                feature_id,
                rate_type,
                label,
                amount,
                currency,
                season_start,
                season_end,
                notes,
                sort_order
             FROM place_map_feature_rates
             WHERE is_active = 1
               AND feature_id IN ('
             . $placeholders
             . ')
             ORDER BY feature_id ASC, sort_order ASC, id ASC'
        );

        $rateStmt->execute($featureIds);

        foreach (
            $rateStmt->fetchAll(PDO::FETCH_ASSOC)
            ?: []
            as $rateRow
        ) {
            $featureId =
                (int) $rateRow['feature_id'];

            $rateGroups[$featureId][] = [
                'id' => (int) $rateRow['id'],
                'rate_type' => (string) $rateRow['rate_type'],
                'label' => (string) ($rateRow['label'] ?? ''),
                'amount' => (float) $rateRow['amount'],
                'currency' => (string) ($rateRow['currency'] ?? 'USD'),
                'season_start' => $rateRow['season_start'],
                'season_end' => $rateRow['season_end'],
                'notes' => (string) ($rateRow['notes'] ?? ''),
            ];
        }
    }

    foreach ($features as &$feature) {
        $featureId =
            (int) $feature['id'];

        $feature['rates'] =
            array_values(
                $rateGroups[$featureId]
                ?? []
            );

        $feature['rate_summary'] =
            llama_place_map_feature_rate_summary(
                $feature['rates']
            );

        if ($feature['feature_type'] === 'camping_site') {
            $parentId =
                (int) (
                    $feature['site_details']['camping_area_feature_id']
                    ?? 0
                );

            $feature['parent_rates'] =
                array_values(
                    $rateGroups[$parentId]
                    ?? []
                );

            /*
             * Effective Site pricing is hydrated once, after Site pricing
             * classes are loaded. That layer owns Area -> class -> Site
             * precedence and canonical rate-identity matching.
             */
            $feature['effective_rates'] = [];
            $feature['effective_rate_source'] = '';
            $feature['effective_rate_summary'] = [];
        } else {
            $feature['parent_rates'] = [];
            $feature['effective_rates'] =
                $feature['rates'];

            $feature['effective_rate_source'] =
                $feature['rates']
                    ? 'feature'
                    : '';

            $feature['effective_rate_summary'] =
                $feature['rate_summary'];
        }
    }
    unset($feature);

    llama_place_map_hydrate_site_classes(
        $db,
        $features
    );

    return $features;
}

function llama_place_map_feature(
    PDO $db,
    int $featureId,
    int $placeId
): ?array {
    foreach (
        llama_place_map_features(
            $db,
            $placeId,
            false
        )
        as $feature
    ) {
        if ((int) $feature['id'] === $featureId) {
            return $feature;
        }
    }

    return null;
}

function llama_place_map_feature_save(
    PDO $db,
    int $placeId,
    int $userId,
    string $featureType,
    string $label,
    array $geometry,
    int $featureId = 0,
    string $sourceType = 'manual',
    mixed $accuracyM = null,
    mixed $metadata = [],
    mixed $areaDetails = [],
    mixed $siteDetails = [],
    mixed $rates = [],
    mixed $siteClasses = []
): int {
    if ($placeId < 1 || $userId < 1) {
        throw new InvalidArgumentException(
            'A valid Place and user are required.'
        );
    }

    $featureType =
        strtolower(
            trim($featureType)
        );

    if (
        !llama_place_map_feature_type_is_valid(
            $featureType
        )
    ) {
        throw new InvalidArgumentException(
            'Choose a valid mapped-area type.'
        );
    }

    $label = trim($label);

    if (mb_strlen($label) > 120) {
        throw new InvalidArgumentException(
            'Mapped-area labels can be up to 120 characters.'
        );
    }

    $isPointArea = $featureType === 'facility_area';
    $geometry = $isPointArea
        ? llama_place_map_feature_validate_point($geometry)
        : llama_place_map_feature_validate_polygon($geometry);
    $geometryType = $isPointArea
        ? LLAMA_PLACE_MAP_FEATURE_GEOMETRY_POINT
        : LLAMA_PLACE_MAP_FEATURE_GEOMETRY_POLYGON;
    $vertexCount = $isPointArea
        ? 1
        : max(0, count((array) ($geometry['coordinates'][0] ?? [])) - 1);
    if ($isPointArea && $label === '') {
        throw new InvalidArgumentException('Name the facility Area.');
    }

    $sourceType =
        llama_place_map_feature_validate_source_type(
            $sourceType
        );

    $accuracyM =
        llama_place_map_feature_validate_accuracy(
            $accuracyM
        );

    $facilityKind = $isPointArea
        ? strtolower(trim((string) (
            is_array($metadata) ? ($metadata['facility_kind'] ?? '') : ''
        )))
        : '';
    if ($isPointArea && $facilityKind !== ''
        && !array_key_exists($facilityKind, llama_place_facility_kind_options())) {
        throw new InvalidArgumentException('Choose a valid facility type.');
    }
    $metadata =
        llama_place_map_feature_validate_metadata(
            $metadata,
            $vertexCount
        );
    if ($isPointArea && $facilityKind !== '') {
        $metadata['facility_kind'] = $facilityKind;
    }

    $areaDetails =
        llama_place_map_feature_validate_area_details(
            $featureType,
            $areaDetails
        );

    $siteDetails =
        llama_place_map_feature_validate_site_details(
            $db,
            $placeId,
            $featureType,
            $siteDetails
        );

    $rates =
        llama_place_map_feature_validate_rates(
            $featureType,
            $rates
        );

    $siteClasses =
        $featureType === 'camping_area'
            ? llama_place_map_validate_site_classes(
                $siteClasses
            )
            : [];

    $metadataJson =
        $metadata
            ? json_encode(
                $metadata,
                JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
                | JSON_THROW_ON_ERROR
            )
            : null;

    $geometryWkt = $isPointArea
        ? llama_place_map_feature_point_wkt($geometry)
        : llama_place_map_feature_polygon_wkt($geometry);

    if ($featureId > 0) {
        // Saving one feature needs its own provenance and geometry, not the
        // full map, area details, Site classes or pricing hydration.
        $prior=$db->prepare('SELECT metadata_json,
            CASE WHEN geometry_type="polygon" AND ST_NumPoints(ST_ExteriorRing(geometry))<=501
                 THEN ST_AsGeoJSON(geometry,7) ELSE NULL END AS geometry_json
            FROM place_map_features WHERE id=? AND place_id=?');
        $prior->execute([$featureId,$placeId]);
        $existing=$prior->fetch(PDO::FETCH_ASSOC);
        $prior->closeCursor();

        if (!$existing) {
            throw new RuntimeException(
                'That mapped area could not be found.'
            );
        }

        // Imported geometry remains attributed even after a manual edit. Never accept a replacement source tag from the editor.
        unset($metadata['osm_source'],$metadata['boundary_source']);
        $previousMetadata=json_decode((string)($existing['metadata_json']??''),true);
        $previousSource=$previousMetadata['osm_source']??null;
        if (is_array($previousSource)) {
            require_once __DIR__.'/osm-boundary-baselines.php';
            $metadata['osm_source']=$previousSource;
            $oldGeometry=json_decode((string)($existing['geometry_json']??''),true);
            $oldKey=llama_osm_boundary_ring_key((array)$oldGeometry);
            if ($oldKey===null || $oldKey!==llama_osm_boundary_ring_key($geometry)) $metadata['osm_source']['geometry_edited']=true;
        }
        if (is_array($previousMetadata['boundary_source']??null)) {
            require_once __DIR__.'/osm-boundary-baselines.php';
            $metadata['boundary_source']=$previousMetadata['boundary_source'];
            $oldGeometry=json_decode((string)($existing['geometry_json']??''),true);
            $oldKey=llama_osm_boundary_ring_key((array)$oldGeometry);
            if ($oldKey===null||$oldKey!==llama_osm_boundary_ring_key($geometry)) $metadata['boundary_source']['geometry_edited']=true;
        }
        $metadataJson=$metadata?json_encode($metadata,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR):null;

        $stmt = $db->prepare(
            'UPDATE place_map_features
             SET
                feature_type = ?,
                label = ?,
                geometry_type = ?,
                geometry = ST_GeomFromText(?, ?),
                source_type = ?,
                accuracy_m = ?,
                metadata_json = ?,
                updated_by = ?,
                verified_at = UTC_TIMESTAMP(),
                updated_at = UTC_TIMESTAMP()
             WHERE id = ?
               AND place_id = ?
             LIMIT 1'
        );

        $stmt->execute([
            $featureType,
            $label !== '' ? $label : null,
            $geometryType,
            $geometryWkt,
            LLAMA_PLACE_MAP_FEATURE_SRID,
            $sourceType,
            $accuracyM,
            $metadataJson,
            $userId,
            $featureId,
            $placeId,
        ]);

        llama_place_map_feature_area_details_save(
            $db,
            $featureId,
            $userId,
            $featureType,
            $areaDetails
        );

        llama_place_map_feature_site_details_save(
            $db,
            $featureId,
            $userId,
            $featureType,
            $siteDetails
        );

        llama_place_map_feature_rates_save(
            $db,
            $featureId,
            $userId,
            $featureType,
            $rates
        );

        llama_place_map_site_classes_save(
            $db,
            $featureId,
            $userId,
            $featureType,
            $siteClasses
        );

        return $featureId;
    }

    $sortStmt = $db->prepare(
        'SELECT
            COALESCE(
                MAX(sort_order),
                0
            ) + 10
         FROM place_map_features
         WHERE place_id = ?'
    );

    $sortStmt->execute([
        $placeId,
    ]);

    $sortOrder =
        (int) $sortStmt->fetchColumn();

    $stmt = $db->prepare(
        'INSERT INTO place_map_features
        (
            place_id,
            feature_type,
            label,
            geometry_type,
            geometry,
            source_type,
            accuracy_m,
            metadata_json,
            created_by,
            updated_by,
            verified_at,
            sort_order,
            is_active,
            created_at,
            updated_at
        )
        VALUES
        (
            ?,
            ?,
            ?,
            ?,
            ST_GeomFromText(?, ?),
            ?,
            ?,
            ?,
            ?,
            ?,
            UTC_TIMESTAMP(),
            ?,
            1,
            UTC_TIMESTAMP(),
            UTC_TIMESTAMP()
        )'
    );

    $stmt->execute([
        $placeId,
        $featureType,
        $label !== ''
            ? $label
            : null,
        $geometryType,
        $geometryWkt,
        LLAMA_PLACE_MAP_FEATURE_SRID,
        $sourceType,
        $accuracyM,
        $metadataJson,
        $userId,
        $userId,
        $sortOrder,
    ]);

    $newFeatureId =
        (int) $db->lastInsertId();

    llama_place_map_feature_area_details_save(
        $db,
        $newFeatureId,
        $userId,
        $featureType,
        $areaDetails
    );

    llama_place_map_feature_site_details_save(
        $db,
        $newFeatureId,
        $userId,
        $featureType,
        $siteDetails
    );

    llama_place_map_feature_rates_save(
        $db,
        $newFeatureId,
        $userId,
        $featureType,
        $rates
    );

    llama_place_map_site_classes_save(
        $db,
        $newFeatureId,
        $userId,
        $featureType,
        $siteClasses
    );

    return $newFeatureId;
}

function llama_place_map_feature_delete(
    PDO $db,
    int $placeId,
    int $featureId,
    int $userId
): void {
    if (
        $placeId < 1
        || $featureId < 1
        || $userId < 1
    ) {
        throw new InvalidArgumentException(
            'A valid mapped area is required.'
        );
    }

    $stmt = $db->prepare(
        'UPDATE place_map_features
         SET
            is_active = 0,
            updated_by = ?,
            updated_at = UTC_TIMESTAMP()
         WHERE id = ?
           AND place_id = ?
         LIMIT 1'
    );

    $stmt->execute([
        $userId,
        $featureId,
        $placeId,
    ]);
}
