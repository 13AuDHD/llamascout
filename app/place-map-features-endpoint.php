<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/place-map-features.php';
require_once __DIR__ . '/place-map-admin-access.php';
require_once dirname(__DIR__) . '/app/place-campsites.php';
require_once dirname(__DIR__) . '/app/place-site-identity.php';
require_once dirname(__DIR__) . '/app/place-pricing.php';
require_once dirname(__DIR__) . '/app/place-map-resources.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function llama_place_map_api_json(
    array $payload,
    int $status = 200
): never {
    http_response_code($status);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

function llama_place_map_api_features(
    PDO $db,
    int $placeId
): array {
    // Prices on map geometry are a projection of the shared Place rate card.
    return llama_pricing_enrich_features(
        $db, ['id' => $placeId],
        llama_place_map_features($db, $placeId, true, true)
    );
}

function llama_place_map_api_sites(
    PDO $db,
    int $placeId
): array {
    return array_values(array_map(
        static fn (array $site): array => [
            'id' => (int) ($site['id'] ?? 0),
            'display_name' => (string) ($site['display_name'] ?? 'Site'),
            'site_code' => (string) ($site['site_code'] ?? ''),
            'site_name' => (string) ($site['site_name'] ?? ''),
            'latitude' => isset($site['latitude']) && is_numeric($site['latitude'])
                ? (float) $site['latitude']
                : null,
            'longitude' => isset($site['longitude']) && is_numeric($site['longitude'])
                ? (float) $site['longitude']
                : null,
            'map_feature_id' => isset($site['map_feature_id']) && is_numeric($site['map_feature_id'])
                ? (int) $site['map_feature_id']
                : null,
        ],
        llama_place_campsites($db, $placeId)
    ));
}

function llama_place_map_api_stats(
    PDO $db,
    int $placeId
): array {
    $featureStmt = $db->prepare(
        'SELECT
            COUNT(*) AS active_features,
            SUM(feature_type = "place_boundary")
                AS place_boundaries,
            SUM(feature_type IN ("camping_area", "parking_area", "facility_area"))
                AS areas,
            SUM(feature_type = "camping_site")
                AS site_features,
            COALESCE(
                SUM(
                    ST_NumPoints(
                        ST_ExteriorRing(geometry)
                    )
                ),
                0
            ) AS total_polygon_points,
            COALESCE(
                MAX(
                    ST_NumPoints(
                        ST_ExteriorRing(geometry)
                    )
                ),
                0
            ) AS max_polygon_points,
            COALESCE(
                SUM(
                    OCTET_LENGTH(metadata_json)
                ),
                0
            ) AS metadata_bytes,
            COALESCE(
                MAX(
                    OCTET_LENGTH(metadata_json)
                ),
                0
            ) AS max_metadata_bytes
         FROM place_map_features
         WHERE place_id = ?
           AND is_active = 1'
    );

    $featureStmt->execute([
        $placeId,
    ]);

    $featureStats =
        $featureStmt->fetch(PDO::FETCH_ASSOC)
        ?: [];

    $linkedStmt = $db->prepare(
        'SELECT
            COUNT(*) AS active_sites,
            COUNT(DISTINCT map_feature_id)
                AS linked_site_features
         FROM place_campsites
         WHERE place_id = ?
           AND is_active = 1'
    );

    $linkedStmt->execute([
        $placeId,
    ]);

    $siteStats =
        $linkedStmt->fetch(PDO::FETCH_ASSOC)
        ?: [];

    $pricingStmt = $db->prepare(
        'SELECT
            (
                SELECT COUNT(*)
                FROM place_map_feature_rates AS r
                INNER JOIN place_map_features AS f
                    ON f.id = r.feature_id
                WHERE f.place_id = ?
                  AND f.is_active = 1
                  AND r.is_active = 1
            ) AS feature_rates,
            (
                SELECT COUNT(*)
                FROM place_map_camping_site_classes AS c
                INNER JOIN place_map_features AS f
                    ON f.id = c.camping_area_feature_id
                WHERE f.place_id = ?
                  AND f.is_active = 1
                  AND c.is_active = 1
            ) AS site_classes,
            (
                SELECT COUNT(*)
                FROM place_map_camping_site_class_rates AS cr
                INNER JOIN place_map_camping_site_classes AS c
                    ON c.id = cr.site_class_id
                INNER JOIN place_map_features AS f
                    ON f.id = c.camping_area_feature_id
                WHERE f.place_id = ?
                  AND f.is_active = 1
                  AND c.is_active = 1
                  AND cr.is_active = 1
            ) AS site_class_rates'
    );

    $pricingStmt->execute([
        $placeId,
        $placeId,
        $placeId,
    ]);

    $pricingStats =
        $pricingStmt->fetch(PDO::FETCH_ASSOC)
        ?: [];

    $siteFeatures =
        max(
            0,
            (int) (
                $featureStats['site_features']
                ?? 0
            )
        );

    $linkedSiteFeatures =
        max(
            0,
            (int) (
                $siteStats['linked_site_features']
                ?? 0
            )
        );

    return [
        'active_features' =>
            max(
                0,
                (int) (
                    $featureStats['active_features']
                    ?? 0
                )
            ),

        'place_boundaries' =>
            max(
                0,
                (int) (
                    $featureStats['place_boundaries']
                    ?? 0
                )
            ),

        'areas' =>
            max(
                0,
                (int) (
                    $featureStats['areas']
                    ?? 0
                )
            ),

        'site_features' =>
            $siteFeatures,

        'active_sites' =>
            max(
                0,
                (int) (
                    $siteStats['active_sites']
                    ?? 0
                )
            ),

        'linked_site_features' =>
            $linkedSiteFeatures,

        'orphan_site_features' =>
            max(
                0,
                $siteFeatures
                - $linkedSiteFeatures
            ),

        'total_polygon_points' =>
            max(
                0,
                (int) (
                    $featureStats['total_polygon_points']
                    ?? 0
                )
            ),

        'max_polygon_points' =>
            max(
                0,
                (int) (
                    $featureStats['max_polygon_points']
                    ?? 0
                )
            ),

        'metadata_bytes' =>
            max(
                0,
                (int) (
                    $featureStats['metadata_bytes']
                    ?? 0
                )
            ),

        'max_metadata_bytes' =>
            max(
                0,
                (int) (
                    $featureStats['max_metadata_bytes']
                    ?? 0
                )
            ),

        'feature_rates' =>
            max(
                0,
                (int) (
                    $pricingStats['feature_rates']
                    ?? 0
                )
            ),

        'site_classes' =>
            max(
                0,
                (int) (
                    $pricingStats['site_classes']
                    ?? 0
                )
            ),

        'site_class_rates' =>
            max(
                0,
                (int) (
                    $pricingStats['site_class_rates']
                    ?? 0
                )
            ),
    ];
}

$input = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput =
        file_get_contents(
            'php://input'
        );

    if (
        is_string($rawInput)
        && trim($rawInput) !== ''
    ) {
        $decoded =
            json_decode(
                $rawInput,
                true
            );

        if (is_array($decoded)) {
            $input = $decoded;
        }
    }

    if (!$input) {
        $input = $_POST;
    }
}

$slug =
    trim(
        (string) (
            $input['slug']
            ?? $_GET['slug']
            ?? ''
        )
    );

if ($slug === '') {
    llama_place_map_api_json(
        [
            'ok' => false,
            'error' => 'A Place slug is required.',
        ],
        400
    );
}

$user = current_user();
$unlistedPlace = null;
$publicPlace = place_public_by_slug($slug);
if (!$publicPlace) {
    $unlistedPlace = llama_place_map_unlisted_admin(db(), $slug, $user);
}

if (!$publicPlace && !$unlistedPlace) {
    llama_place_map_api_json(
        [
            'ok' => false,
            'error' => 'Place not found.',
        ],
        404
    );
}

$placeId =
    (int) (
        $publicPlace['id']
        ?? $unlistedPlace['id']
        ?? 0
    );

$userId =
    (int) (
        $user['id']
        ?? 0
    );

$canRead =
    $userId > 0
    && user_has_place_complete_access(
        $placeId,
        $userId
    );

if (!$canRead) {
    llama_place_map_api_json(
        [
            'ok' => false,
            'error' =>
                'Complete Place access is required.',
        ],
        403
    );
}

$place = $unlistedPlace ??
    place_member_by_slug(
        $slug
    );

if (!$place) {
    llama_place_map_api_json(
        [
            'ok' => false,
            'error' => 'Place not found.',
        ],
        404
    );
}

$db = db();

$canEdit =
    $userId > 0
    && llama_contributor_can(
        $db,
        $userId,
        'field_report'
    );
$canEditBoundaries = user_has_role('admin', $userId)
    || user_has_role('master-scout', $userId);
$canRemoveSavedSitePoint = $canEdit
    && ($canEditBoundaries || user_is_owner($userId));
$canDeleteSite = $canEdit
    && (user_has_role('admin', $userId) || user_is_owner($userId));

$canManageNearbyResources = $canEdit && (user_is_admin($userId) || user_is_owner($userId));

// Separate the bounded viewport query from the expensive Place/Site payload.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['nearby_resources'])) {
    if (!$canManageNearbyResources) {
        llama_place_map_api_json(['ok'=>false,'error'=>'Only Admins and Owners may manage nearby Resources.'],403);
    }
    try {
        llama_place_map_api_json(['ok'=>true]+llama_place_map_nearby_resources($db,$_GET));
    } catch (InvalidArgumentException $exception) {
        llama_place_map_api_json(['ok'=>false,'error'=>$exception->getMessage()],422);
    } catch (Throwable $exception) {
        llama_log_caught_exception($exception,'place.map_nearby_resources',['place_id'=>$placeId,'user_id'=>$userId]);
        llama_place_map_api_json(['ok'=>false,'error'=>'Nearby Resources could not be loaded.'],500);
    }
}

$mapStats =
    llama_place_map_api_stats(
        $db,
        $placeId
    );

if (
    $_SERVER['REQUEST_METHOD'] === 'GET'
    && isset($_GET['diagnostic'])
) {
    llama_place_map_api_json([
        'ok' => true,
        'place_id' => $placeId,
        'slug' => (string) $place['slug'],
        'map' => $mapStats,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    /*
     * Protect the shared host from pathological historical data. Normal
     * Places are far below this threshold. If legitimate linked geometry ever
     * grows beyond it, the editor should be paged/lazy-loaded rather than
     * attempting to create hundreds of Leaflet layers in one request.
     */
    $editorFeatureCount =
        (int) $mapStats['place_boundaries']
        + (int) $mapStats['areas']
        + (int) $mapStats['linked_site_features'];

    if ($editorFeatureCount > 300) {
        llama_place_map_api_json(
            [
                'ok' => false,
                'error' =>
                    'This Place has '
                    . $editorFeatureCount
                    . ' active mapped records. The editor stopped before loading them all to protect site resources.',
                'map' => $mapStats,
            ],
            409
        );
    }

    // The ordinary pin/boundary editor displays saved roads as a reference,
    // not as editable map features. Keep separate road writes unchanged.
    $roadReference = [];
    if ($canEdit && ($place['type'] ?? '') === 'dispersed-camping') {
        try {
            require_once __DIR__ . '/place-dispersed-roads.php';
            $roadReference = llama_dispersed_road_reference($db, $placeId);
        } catch (Throwable $exception) {
            llama_log_caught_exception($exception, 'place.map_road_reference', ['place_id'=>$placeId]);
        }
    }

    llama_place_map_api_json([
        'ok' => true,
        'road_reference' => $roadReference,

        'coordinate_system' => [
            'name' => 'WGS 84',
            'crs' => LLAMA_PLACE_MAP_FEATURE_CRS,
            'srid' => LLAMA_PLACE_MAP_FEATURE_SRID,
            'geojson_order' => 'longitude,latitude',
        ],

        'can_edit' => $canEdit,
        'can_remove_site_point' => $canRemoveSavedSitePoint,
        'can_delete_site' => $canDeleteSite,
        'can_edit_resource_pins' => $canRemoveSavedSitePoint || $canManageNearbyResources,
        'can_manage_nearby_resources' => $canManageNearbyResources,
        'resource_points' => $canEdit ? llama_place_map_resource_points($db, $placeId) : [],

        'place' => [
            'id' => $placeId,
            'slug' => (string) $place['slug'],
            'name' => (string) $place['name'],

            'latitude' =>
                isset($place['latitude'])
                && is_numeric($place['latitude'])
                    ? (float) $place['latitude']
                    : null,

            'longitude' =>
                isset($place['longitude'])
                && is_numeric($place['longitude'])
                    ? (float) $place['longitude']
                    : null,
        ],

        'feature_types' =>
            llama_place_map_feature_types(),

        'map' =>
            $mapStats,

        'features' =>
            llama_place_map_api_features(
                $db,
                $placeId
            ),

        'campsites' =>
            llama_place_map_api_sites(
                $db,
                $placeId
            ),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    llama_place_map_api_json(
        [
            'ok' => false,
            'error' => 'Method not allowed.',
        ],
        405
    );
}

if (!$canEdit) {
    llama_place_map_api_json(
        [
            'ok' => false,
            'error' =>
                'Scout access is required to edit mapped areas.',
        ],
        403
    );
}

$csrfToken =
    trim(
        (string) (
            $input['csrf_token']
            ?? ''
        )
    );

if (
    $csrfToken === ''
    || !community_verify_csrf(
        $csrfToken
    )
) {
    llama_place_map_api_json(
        [
            'ok' => false,
            'error' =>
                'Your session expired. Refresh and try again.',
        ],
        403
    );
}

$action =
    strtolower(
        trim(
            (string) (
                $input['action']
                ?? 'save'
            )
        )
    );

try {
    if ($action === 'import_osm_boundary') {
        if (!user_is_admin($userId) && !user_is_owner($userId)) {
            llama_place_map_api_json(['ok'=>false,'error'=>'Only Admins and Owners may import campground boundaries.'],403);
        }
        require_once __DIR__.'/osm-place-boundary.php';
        $result=llama_osm_boundary_import_missing($db,$placeId,$userId,allowUnlisted: $unlistedPlace !== null);
        $message=match($result['state']) {
            'imported'=>match($result['lookup_origin']??'') {
                'agency_gis'=>'Published campground boundary imported from '.$result['source']['provider'].'.',
                'site_estimate'=>'Estimated boundary generated from distinct Site GPS coordinates. Edit it as needed.',
                default=>match($result['match_method']??'') {
                'named_loop_group'=>count($result['feature_ids']).' separate campground loop boundaries imported and saved.',
                'unnamed_site_cluster'=>'OSM boundary matched using saved Site locations and saved.',
                default=>'OSM boundary imported and saved.',
                },
            },
            'existing_boundary'=>'A saved Place boundary already exists. It was not changed.',
            'unavailable'=>match($result['reason']??'') {
                'internal_error'=>'Llama Scout could not complete the boundary import. Check the server error log or reload the editor to verify the saved boundary.',
                'agency_unavailable'=>'An agency boundary search could not finish. No estimate was saved; try again later.',
                'offline_config'=>'OSM boundary lookups are disabled by the server configuration.',
                'baseline_schema_missing'=>'Run the OSM boundary source baseline SQL migration before importing new outlines.',
                'providers_unavailable'=>'OSM boundary import failed. '.implode('; ',$result['diagnostics']??[]).'. No outline was imported.',
                default=>'OpenStreetMap did not return a usable response. No outline was imported.',
            },
            'place_changed'=>'Place or Site coordinates changed during the lookup. Reload and try again.',
            'not_applicable'=>'A camping Place with usable Place or Site coordinates is required.',
            'ambiguous'=>'Multiple matching OSM outlines were found. No boundary was saved.',
            'manual_required'=>match($result['reason']??'') {
                'agency_conflict'=>'Published agency outlines could not be matched unambiguously; no estimate was saved.',
                'no_named_outline'=>'No matching published outline or reliable Site cluster was found. Draw the boundary manually.',
                'site_conflict'=>'An OSM outline matched the name, but too few saved Site pins fall inside it. No boundary was saved.',
                'unsupported_geometry'=>match($result['recheck_status']??'') {
                    'unavailable'=>'A matching catalog outline is unsupported. Live OSM could not be reached to recheck it. No boundary was saved.',
                    'offline'=>'A matching catalog outline is unsupported. Live OSM lookup is disabled. No boundary was saved.',
                    'still_unsupported'=>'The matching outline was rechecked against live OSM, but its geometry is still unsupported. No boundary was saved.',
                    'no_confirmed_same_object'=>'Live OSM did not confirm the same catalog outline as a valid, unambiguous match. No boundary was saved.',
                    default=>'A matching OSM outline was found, but its geometry cannot be safely imported by the current editor.',
                },
                'missing_name'=>'A Place name is required to identify an OSM outline.',
                default=>'No unambiguous matching OSM outline was found. No boundary was saved.',
            },
            default=>'The boundary import did not complete. No new boundary was confirmed.',
        };
        llama_place_map_api_json([
            'ok'=>true,'boundary_state'=>$result['state'],'message'=>$message,
            'feature_id'=>$result['feature_id']??null,
            'feature_ids'=>$result['feature_ids']??[],
            'features'=>llama_place_map_api_features($db,$placeId),
            'campsites'=>llama_place_map_api_sites($db,$placeId),
        ]);
    }
    if ($action === 'save_place_point') {
        if (!user_is_admin($userId) && !user_is_owner($userId)) {
            llama_place_map_api_json(['ok'=>false,'error'=>'Only Admins may move the published Place pin.'],403);
        }
        require_once __DIR__ . '/place-report.php';
        require_once __DIR__ . '/admin-users.php';
        $coordinates = [];
        foreach (['latitude', 'longitude'] as $key) {
            $raw = $input[$key] ?? null;
            if (!is_numeric($raw) || !is_finite((float) $raw)) {
                throw new InvalidArgumentException('Choose valid Place coordinates.');
            }
            $answer = llama_place_report_parse_answer(llama_report_question($key), $raw);
            $coordinates[$key] = round((float) $answer['value'], 7);
        }
        $db->beginTransaction();
        try {
            $stmt = $db->prepare('SELECT latitude, longitude FROM places WHERE id = ? FOR UPDATE');
            $stmt->execute([$placeId]);
            $old = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$old) throw new RuntimeException('Place not found.');
            foreach (['latitude', 'longitude'] as $key) {
                $expected = $input['expected_' . $key] ?? null;
                if (!is_numeric($expected) || !is_numeric($old[$key])
                    || abs((float) $expected - (float) $old[$key]) > 0.0000001) {
                    $db->rollBack();
                    llama_place_map_api_json(['ok'=>false,'error'=>'The Place pin changed since you opened this editor. Refresh and try again.'],409);
                }
            }
            // Use the canonical publisher, including its public-coordinate
            // rounding and current answer store. No Site/Resource geometry changes.
            llama_place_report_publish_data($db, $placeId, $coordinates + ['_answer_state'=>[]], ['latitude','longitude']);
            admin_users_audit($db, $userId, null, 'place.map_pin_updated',
                'Moved the Place map pin.', ['place_id'=>$placeId, 'field_keys'=>['latitude','longitude']]);
            $stmt = $db->prepare('SELECT latitude, longitude FROM places WHERE id = ?');
            $stmt->execute([$placeId]);
            $saved = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$saved) throw new RuntimeException('Place coordinates could not be read.');
            $db->commit();
        } catch (Throwable $exception) {
            if ($db->inTransaction()) $db->rollBack();
            throw $exception;
        }
        llama_place_map_api_json(['ok'=>true,'latitude'=>(float)$saved['latitude'],'longitude'=>(float)$saved['longitude']]);
    }
    if (in_array($action,['attach_resources','detach_resource','archive_nearby_resource'],true)) {
        if (!$canManageNearbyResources) {
            llama_place_map_api_json(['ok'=>false,'error'=>'Only Admins and Owners may change Resource ownership or archive Resources.'],403);
        }
        if ($action === 'attach_resources') {
            if (!is_array($input['resource_ids'] ?? null)) throw new InvalidArgumentException('Select existing Resources.');
            $results = llama_place_map_attach_resources($db,$placeId,$userId,$input['resource_ids']);
        } else {
            $raw = $input['resource_id'] ?? null;
            $id = is_scalar($raw) ? filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false;
            if ($id===false) throw new InvalidArgumentException('Select a valid Resource.');
            if ($action === 'detach_resource') {
                admin_resource_set_parent($db,$userId,$id,0,$placeId);
            } else {
                // Never archive something which has been attached since the map was loaded.
                admin_resource_deactivate($db,$userId,$id,0);
            }
            $results = [['id'=>$id,'ok'=>true]];
        }
        llama_place_map_api_json(['ok'=>true,'results'=>$results,
            'resource_points'=>llama_place_map_resource_points($db,$placeId)]);
    }
    if (in_array($action, ['save_resource_point', 'clear_resource_point'], true)) {
        if (!$canRemoveSavedSitePoint && !$canManageNearbyResources) {
            llama_place_map_api_json(['ok'=>false,'error'=>'Only Master Scouts, Admins and Owners may edit Resource pins.'],403);
        }
        $resourceId = llama_place_map_resource_pin($db,$placeId,$userId,$input,$action === 'clear_resource_point');
        llama_place_map_api_json([
            'ok'=>true,'resource_id'=>$resourceId,
            'resource_points'=>llama_place_map_resource_points($db,$placeId),
        ]);
    }
    if ($action === 'rename_site') {
        if (!$canDeleteSite) llama_place_map_api_json(['ok'=>false,'error'=>'Only Admins and Owners may rename Sites.'],403);
        $siteId=(int)($input['site_id']??0);
        llama_place_campsite_rename($db,$placeId,$siteId,(string)($input['site_name']??''),(string)($input['site_code']??''));
        llama_place_map_api_json(['ok'=>true,'site_id'=>$siteId,'features'=>llama_place_map_api_features($db,$placeId),'campsites'=>llama_place_map_api_sites($db,$placeId)]);
    }

    if ($action === 'remove_site_outline') {
        if (!$canDeleteSite) {
            llama_place_map_api_json(['ok'=>false,'error'=>'Only the Owner or an Admin may remove legacy Site outlines.'],403);
        }
        llama_place_campsite_remove_outline($db,$placeId,(int)($input['site_id']??0),(int)($input['feature_id']??0),$userId);
        llama_place_map_api_json([
            'ok'=>true,
            'features'=>llama_place_map_api_features($db,$placeId),
            'campsites'=>llama_place_map_api_sites($db,$placeId),
        ]);
    }

    if ($action === 'delete_site') {
        if (!$canDeleteSite) {
            llama_place_map_api_json([
                'ok' => false,
                'error' => 'Only the Owner or an Admin may permanently delete a Site.',
            ], 403);
        }
        $siteId = (int) ($input['site_id'] ?? 0);
        $confirmation = trim((string) ($input['confirmation'] ?? ''));
        if ($siteId < 1 || $confirmation !== 'DELETE SITE ' . $siteId) {
            throw new InvalidArgumentException(
                'Type DELETE SITE followed by the selected Site ID to confirm.'
            );
        }
        require_once dirname(__DIR__) . '/app/place-site-delete.php';
        $deleted = llama_site_delete_permanently($db, $placeId, $siteId, $userId);
        llama_place_map_api_json([
            'ok' => true,
            'deleted_site' => $deleted,
            'features' => llama_place_map_api_features($db, $placeId),
            'campsites' => llama_place_map_api_sites($db, $placeId),
        ]);
    }

    if ($action === 'clear_site_point') {
        // This clears only a canonical Site's stored coordinates. Never
        // delete the Site row, linked reports, photos, or Site identity.
        if (!$canRemoveSavedSitePoint) {
            llama_place_map_api_json([
                'ok' => false,
                'error' => 'Only Master Scouts and Admins may remove saved Site pins.'
            ], 403);
        }

        $siteId = (int) ($input['site_id'] ?? 0);
        $expectedLat = $input['expected_latitude'] ?? null;
        $expectedLng = $input['expected_longitude'] ?? null;
        if ($siteId < 1 || !is_numeric($expectedLat) || !is_numeric($expectedLng)) {
            throw new InvalidArgumentException('Select an existing saved Site pin first.');
        }

        $ownsTransaction = !$db->inTransaction();
        if ($ownsTransaction) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare(
                'SELECT latitude, longitude FROM place_campsites
                 WHERE id = ? AND place_id = ? AND is_active = 1
                 FOR UPDATE'
            );
            $stmt->execute([$siteId, $placeId]);
            $sitePoint = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$sitePoint) {
                throw new InvalidArgumentException(
                    'The selected Site is no longer available in this Place.'
                );
            }
            $currentLat = $sitePoint['latitude'];
            $currentLng = $sitePoint['longitude'];
            if ($currentLat === null || $currentLng === null) {
                throw new InvalidArgumentException(
                    'This Site has no saved map pin. Refresh the map.'
                );
            }
            if (abs((float) $currentLat - (float) $expectedLat) > 0.00000011
                || abs((float) $currentLng - (float) $expectedLng) > 0.00000011) {
                throw new InvalidArgumentException(
                    'This Site location changed after you loaded it. Refresh before removing the pin.'
                );
            }

            $stmt = $db->prepare(
                'UPDATE place_campsites
                 SET latitude = NULL, longitude = NULL
                 WHERE id = ? AND place_id = ? AND is_active = 1'
            );
            $stmt->execute([$siteId, $placeId]);
            if ($ownsTransaction) {
                $db->commit();
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }

        llama_place_map_api_json([
            'ok' => true,
            'site_id' => $siteId,
            'features' => llama_place_map_api_features($db, $placeId),
            'campsites' => llama_place_map_api_sites($db, $placeId),
        ]);
    }

    if ($action === 'save_site_point') {
        $siteId = (int) ($input['site_id'] ?? 0);
        $siteName = trim((string) ($input['site_name'] ?? ''));
        $latitudeText = trim((string) ($input['latitude'] ?? ''));
        $longitudeText = trim((string) ($input['longitude'] ?? ''));
        $decimal = '/^-?[0-9]{1,3}(?:\\.[0-9]{1,8})?$/D';

        if (
            preg_match($decimal, $latitudeText) !== 1
            || preg_match($decimal, $longitudeText) !== 1
        ) {
            throw new InvalidArgumentException(
                'Enter a valid decimal latitude and longitude for the Site.'
            );
        }

        $siteLatitude = (float) $latitudeText;
        $siteLongitude = (float) $longitudeText;

        if (
            $siteLatitude < -90 || $siteLatitude > 90
            || $siteLongitude < -180 || $siteLongitude > 180
            || ($siteLatitude === 0.0 && $siteLongitude === 0.0)
        ) {
            throw new InvalidArgumentException(
                'The Site GPS point is outside the valid coordinate range.'
            );
        }

        $ownsTransaction = !$db->inTransaction();
        if ($ownsTransaction) {
            $db->beginTransaction();
        }

        try {
            if ($siteId > 0) {
                $siteStmt = $db->prepare(
                    'SELECT id FROM place_campsites
                     WHERE id = ? AND place_id = ? AND is_active = 1
                     FOR UPDATE'
                );
                $siteStmt->execute([$siteId, $placeId]);

                if (!$siteStmt->fetchColumn()) {
                    throw new InvalidArgumentException(
                        'The selected Site is not available for this Place.'
                    );
                }

                $update = $db->prepare(
                    'UPDATE place_campsites
                     SET latitude = ?, longitude = ?
                     WHERE id = ? AND place_id = ? AND is_active = 1'
                );
                $update->execute([
                    $siteLatitude,
                    $siteLongitude,
                    $siteId,
                    $placeId,
                ]);
            } else {
                if ($siteName === '' || mb_strlen($siteName) > 120) {
                    throw new InvalidArgumentException(
                        'Enter a Site name of 120 characters or fewer.'
                    );
                }

                $duplicate = $db->prepare(
                    'SELECT id FROM place_campsites
                     WHERE place_id = ? AND is_active = 1
                       AND (site_name = ? OR site_code = ?)
                     LIMIT 1'
                );
                $duplicate->execute([$placeId, $siteName, $siteName]);

                if ($duplicate->fetchColumn()) {
                    throw new InvalidArgumentException(
                        'A Site with this name already exists. Select that Site instead.'
                    );
                }

                $insert = $db->prepare(
                    'INSERT INTO place_campsites
                     (place_id, site_name, latitude, longitude,
                      source_provider, source_external_id, is_active)
                     VALUES (?, ?, ?, ?, ?, ?, 1)'
                );
                $insert->execute([
                    $placeId,
                    $siteName,
                    $siteLatitude,
                    $siteLongitude,
                    'Llama Scout',
                    'manual-gps:' . bin2hex(random_bytes(8)),
                ]);

                $siteId = (int) $db->lastInsertId();

                if ($siteId < 1) {
                    throw new RuntimeException(
                        'The new Site could not be created.'
                    );
                }
            }

            if ($ownsTransaction) {
                $db->commit();
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }

        llama_place_map_api_json([
            'ok' => true,
            'site_id' => $siteId,
            'features' => llama_place_map_api_features($db, $placeId),
            'campsites' => llama_place_map_api_sites($db, $placeId),
        ]);
    }

    if ($action === 'delete') {
        $featureId =
            (int) (
                $input['feature_id']
                ?? 0
            );

        $existing = llama_place_map_feature($db, $featureId, $placeId);
        if ($existing && !$canEditBoundaries
            && (string) ($existing['feature_type'] ?? '') !== 'facility_area') {
            llama_place_map_api_json([
                'ok' => false,
                'error' => 'Only Master Scouts and Admins may delete boundaries.'
            ], 403);
        }

        $ownsTransaction =
            !$db->inTransaction();

        if ($ownsTransaction) {
            $db->beginTransaction();
        }

        try {
            llama_place_map_feature_delete(
                $db,
                $placeId,
                $featureId,
                $userId
            );

            llama_place_campsite_map_association_clear(
                $db,
                $placeId,
                $featureId
            );

            if ($ownsTransaction) {
                $db->commit();
            }
        } catch (Throwable $exception) {
            if (
                $ownsTransaction
                && $db->inTransaction()
            ) {
                $db->rollBack();
            }

            throw $exception;
        }

        llama_place_map_api_json([
            'ok' => true,
            'features' =>
                llama_place_map_api_features(
                    $db,
                    $placeId
                ),
            'campsites' => llama_place_map_api_sites($db, $placeId),
        ]);
    }

    if ($action !== 'save') {
        throw new InvalidArgumentException(
            'Unknown mapped-area action.'
        );
    }

    $geometry =
        $input['geometry']
        ?? null;

    if (!is_array($geometry)) {
        throw new InvalidArgumentException(
            'Mapped-area geometry is required.'
        );
    }

    $featureType =
        strtolower(
            trim(
                (string) (
                    $input['feature_type']
                    ?? ''
                )
            )
        );

    $existingId = (int) ($input['feature_id'] ?? 0);
    $existing = $existingId > 0
        ? llama_place_map_feature($db, $existingId, $placeId)
        : null;
    if (!$canEditBoundaries && (
        $featureType !== 'facility_area'
        || ($existing && (string) ($existing['feature_type'] ?? '') !== 'facility_area')
    )) {
        llama_place_map_api_json([
            'ok' => false,
            'error' => 'Only Master Scouts and Admins may change boundaries.'
        ], 403);
    }

    $areaDetails =
        $input['area_details']
        ?? [];

    $siteDetails =
        is_array(
            $input['site_details']
            ?? null
        )
            ? $input['site_details']
            : [];

    $ownsTransaction =
        !$db->inTransaction();

    if ($ownsTransaction) {
        $db->beginTransaction();
    }

    try {
        $featureLabel =
            trim(
                (string) (
                    $input['label']
                    ?? ''
                )
            );

        $existingFeatureId = (int) ($input['feature_id'] ?? 0);
        $existingFeature = null;

        if ($existingFeatureId > 0) {
            // Geometry writes must preserve archived rates/classes even though
            // public map output no longer exposes those old price sources.
            foreach (llama_place_map_features($db, $placeId, true, true) as $candidate) {
                if ((int) ($candidate['id'] ?? 0) === $existingFeatureId) {
                    $existingFeature = $candidate;
                    break;
                }
            }
        }
        $ratesInput = (array) ($existingFeature['rates'] ?? []);
        $siteClassesInput = (array) ($existingFeature['site_classes'] ?? []);
        $editorMetadata=(array)($input['metadata']??[]);
        unset($editorMetadata['osm_source'],$editorMetadata['boundary_source']);

        $featureId =
            llama_place_map_feature_save(
                $db,
                $placeId,
                $userId,
                $featureType,
                $featureLabel,
                $geometry,
                $existingFeatureId,
                (string) (
                    $input['source_type']
                    ?? 'manual'
                ),
                $input['accuracy_m']
                    ?? null,
                $editorMetadata,
                $areaDetails,
                $siteDetails,
                $ratesInput,
                $siteClassesInput
            );

        if ($featureType === 'camping_site') {
            /*
             * Every mapped Site has one real Site identity. The identity
             * service reuses the existing Site when possible and creates one
             * only when no valid Site record exists.
             */
            llama_place_site_identity_ensure(
                $db,
                $placeId,
                $featureId,
                $featureLabel,
                $siteDetails
            );

        } else {
            /*
             * If an existing mapped Site is deliberately converted into an
             * Area/boundary, it can no longer remain attached to a Site
             * record. The Site record itself is preserved.
             */
            llama_place_campsite_map_association_clear(
                $db,
                $placeId,
                $featureId
            );
        }

        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Throwable $exception) {
        if (
            $ownsTransaction
            && $db->inTransaction()
        ) {
            $db->rollBack();
        }

        throw $exception;
    }

    llama_place_map_api_json([
        'ok' => true,

        'feature_id' =>
            $featureId,

        'features' =>
            llama_place_map_api_features(
                $db,
                $placeId
            ),

        'campsites' =>
            llama_place_map_api_sites(
                $db,
                $placeId
            ),
    ]);

} catch (
    InvalidArgumentException
    $exception
) {
    llama_place_map_api_json(
        [
            'ok' => false,
            'error' =>
                $exception->getMessage(),
        ],
        422
    );

} catch (Throwable $exception) {
    llama_log_caught_exception(
        $exception,
        'place.map_features.api',
        [
            'place_id' => $placeId,
            'user_id' => $userId,
            'action' => $action,
        ]
    );

    llama_place_map_api_json(
        [
            'ok' => false,
            'error' =>
                'The mapped area could not be saved.',
        ],
        500
    );
}
