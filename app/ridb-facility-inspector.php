<?php

declare(strict_types=1);

require_once __DIR__ . '/ridb.php';
require_once __DIR__ . '/ridb-mirror.php';
require_once __DIR__ . '/ridb-catalog.php';

/**
 * Local-first RIDB facility/campsite inspection helpers.
 *
 * The initial facility inspection can hydrate the mirror automatically.
 * Repeated navigation and individual Site inspection remain local-first.
 */

function llama_ridb_inspector_decode_json(
    mixed $json
): array {
    if (
        !is_string($json)
        || trim($json) === ''
    ) {
        return [];
    }

    $decoded =
        json_decode(
            $json,
            true
        );

    return is_array($decoded)
        ? $decoded
        : [];
}

function llama_ridb_inspector_pretty_json(
    mixed $value
): string {
    return
        json_encode(
            $value,
            JSON_PRETTY_PRINT
            | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
        )
        ?: '{}';
}

function llama_ridb_inspector_embedded_list(
    array $record,
    array $keys
): array {
    foreach ($keys as $key) {
        $value =
            $record[$key]
            ?? null;

        if (!is_array($value)) {
            continue;
        }

        if (!$value) {
            return [];
        }

        if (
            isset($value[0])
            && is_array($value[0])
        ) {
            return array_values(
                array_filter(
                    $value,
                    'is_array'
                )
            );
        }

        return [$value];
    }

    return [];
}

function llama_ridb_inspector_related_rows(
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

    if (
        !in_array(
            $table,
            $allowed,
            true
        )
    ) {
        throw new InvalidArgumentException(
            'Unsupported RIDB related-record table.'
        );
    }

    $stmt =
        $ridbDb->prepare(
            'SELECT source_json
             FROM '
            . $table
            . '
             WHERE ridb_facility_id = ?
             ORDER BY source_record_id ASC'
        );

    $stmt->execute([
        $facilityId,
    ]);

    $records = [];

    foreach (
        $stmt->fetchAll(
            PDO::FETCH_COLUMN
        )
        ?: []
        as $json
    ) {
        $record =
            llama_ridb_inspector_decode_json(
                $json
            );

        if ($record) {
            $records[] =
                $record;
        }
    }

    return $records;
}

function llama_ridb_inspector_load_facility(
    PDO $ridbDb,
    string $facilityId
): array {
    $stmt =
        $ridbDb->prepare(
            'SELECT source_json, city, state_code
             FROM ridb_facilities
             WHERE ridb_facility_id = ?
             LIMIT 1'
        );

    $stmt->execute([
        $facilityId,
    ]);

    $facilityRow=$stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $facility =
        llama_ridb_inspector_decode_json(
            $facilityRow['source_json']??''
        );

    if (!$facility) {
        throw new RuntimeException(
            'This facility is not present in the local RIDB cache.'
        );
    }

    $campsiteStmt =
        $ridbDb->prepare(
            'SELECT
                ridb_campsite_id,
                ridb_facility_id,
                campsite_name,
                campsite_type,
                campsite_accessible,
                latitude,
                longitude,
                source_json,
                first_seen_at,
                last_seen_at
             FROM ridb_campsites
             WHERE ridb_facility_id = ?
             ORDER BY
                campsite_name ASC,
                ridb_campsite_id ASC'
        );

    $campsiteStmt->execute([
        $facilityId,
    ]);

    return [
        'facility' =>
            $facility,
        'location' => ['city'=>(string)($facilityRow['city']??''),'state'=>(string)($facilityRow['state_code']??'')],

        'addresses' =>
            llama_ridb_inspector_related_rows(
                $ridbDb,
                'ridb_facility_addresses',
                $facilityId
            ),

        'media' =>
            llama_ridb_inspector_related_rows(
                $ridbDb,
                'ridb_media',
                $facilityId
            ),

        'links' =>
            llama_ridb_inspector_related_rows(
                $ridbDb,
                'ridb_links',
                $facilityId
            ),

        'activities' =>
            llama_ridb_inspector_related_rows(
                $ridbDb,
                'ridb_activities',
                $facilityId
            ),

        'campsites' =>
            $campsiteStmt->fetchAll(
                PDO::FETCH_ASSOC
            )
            ?: [],
    ];
}

/** Optional mirror queries must not block access to the normalized cached Site.
 * MariaDB's session statement deadline works with native prepared statements.
 * Restore the original session limit even on errors; preserve a stricter limit.
 */
function llama_ridb_inspector_mirror_query(PDO $db, string $sql, array $params, array &$warnings, string $label): array
{
    $original = (float)$db->query('SELECT @@SESSION.max_statement_time')->fetchColumn();
    $limit = $original > 0 ? min($original, 2.0) : 2.0;
    $db->exec('SET SESSION max_statement_time = ' . sprintf('%.6F', $limit));
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        // 1969: MariaDB statement deadline. Do not silently hide unrelated failures.
        if ((int)($e->errorInfo[1] ?? 0) !== 1969) throw $e;
        $warnings[] = $label . ' exceeded the local mirror lookup limit. Cached Site data remains available.';
        return [];
    } finally {
        $db->exec('SET SESSION max_statement_time = ' . sprintf('%.6F', $original));
    }
}

/** Separate exact relationship lookups so the optimizer can use composite keys.
 * A media row can match both relationship paths; deduplicate by immutable row ID.
 */
function llama_ridb_inspector_mirrored_site_rows(PDO $db, string $siteId, array &$warnings): array
{
    $columns = 'id, feed, source_record_id, source_endpoint, entity_id, entity_type,
        parent_id, parent_type, source_json, first_seen_at, last_seen_at';
    $queries = [
        ['media','entity_id','LOWER(COALESCE(NULLIF(entity_type,""),parent_type)) = "campsite"'],
        ['media','parent_id','LOWER(COALESCE(NULLIF(entity_type,""),parent_type)) = "campsite"'],
        ['campsite_attributes','parent_id','LOWER(parent_type) = "campsite"'],
        ['campsite_permitted_equipment','parent_id','LOWER(parent_type) = "campsite"'],
    ];
    $rows = [];
    foreach ($queries as [$feed,$key,$type]) {
        // SQL identifiers and predicates come only from the fixed list above.
        $found = llama_ridb_inspector_mirror_query($db,
            'SELECT '.$columns.' FROM ridb_raw_records WHERE feed = ? AND '.$key.' = ? AND '.$type.
            ' ORDER BY source_record_id ASC LIMIT 501', [$feed,$siteId], $warnings, $feed.' / '.$key);
        if (count($found)>500) {
            $warnings[] = $feed.' / '.$key.' has more than 500 matching records; the preview is limited, and all records remain cached.';
            $found = array_slice($found,0,500);
        }
        foreach ($found as $row) $rows[(string)$row['id']] = $row;
    }
    $rows = array_values($rows);
    usort($rows, static fn(array $a,array $b): int =>
        strcmp((string)$a['feed'],(string)$b['feed']) ?: strcmp((string)$a['source_record_id'],(string)$b['source_record_id']));
    return $rows;
}

function llama_ridb_inspector_load_campsite(
    PDO $ridbDb,
    string $facilityId,
    string $campsiteId
): array {
    $stmt =
        $ridbDb->prepare(
            'SELECT
                c.*,
                f.facility_name,
                f.facility_type_description
             FROM ridb_campsites c
             LEFT JOIN ridb_facilities f
               ON f.ridb_facility_id =
                    c.ridb_facility_id
             WHERE c.ridb_campsite_id = ?
               AND c.ridb_facility_id = ?
             LIMIT 1'
        );

    $stmt->execute([
        $campsiteId,
        $facilityId,
    ]);

    $selected =
        $stmt->fetch(
            PDO::FETCH_ASSOC
        )
        ?: null;

    if (!$selected) {
        throw new RuntimeException('This campsite is not present in the selected facility cache.');
    }

    $warnings = [];
    $rawRows = llama_ridb_inspector_mirror_query($ridbDb,
        'SELECT id, source_record_id, source_endpoint, entity_id, entity_type,
            parent_id, parent_type, source_json, first_seen_at, last_seen_at
         FROM ridb_raw_records WHERE feed = ? AND source_record_id = ?
         ORDER BY id DESC LIMIT 1',
        ['campsites',$campsiteId],$warnings,'Raw campsite record');
    $rawRow = $rawRows[0] ?? null;

    $rawRecord =
        $rawRow
            ? llama_ridb_inspector_decode_json(
                $rawRow['source_json']
                ?? ''
            )
            : [];

    // Never show a mirror payload that identifies a different selected Site or facility.
    $matchesRequested=static function(array $record) use ($facilityId,$campsiteId): bool {
        $rawSite=(string)llama_ridb_record_value($record,['CampsiteID','campsiteID','campsite_id'],'');
        $rawFacility=(string)llama_ridb_record_value($record,['FacilityID','facilityID','facility_id'],'');
        return ($rawSite==='' || $rawSite===$campsiteId) && ($rawFacility==='' || $rawFacility===$facilityId);
    };
    if ($rawRecord && !$matchesRequested($rawRecord)) {
        $warnings[]='Mirror payload identifies a different Site; using the exact cached Site instead.';
        $rawRecord=[];
        $rawRow=null;
    }

    /*
     * If the lossless mirror row is unavailable, the normalized campsite
     * cache still retains the full campsite JSON.
     */
    if (
        !$rawRecord
        && is_array($selected)
    ) {
        $rawRecord =
            llama_ridb_inspector_decode_json(
                $selected['source_json']
                ?? ''
            );
    }

    if ($rawRecord && !$matchesRequested($rawRecord)) {
        throw new RuntimeException('Cached source data identifies a different Site. Refresh this campsite before reviewing it.');
    }

    $embeddedAttributes =
        llama_ridb_inspector_embedded_list(
            $rawRecord,
            [
                'ATTRIBUTES',
                'Attributes',
                'attributes',
            ]
        );

    $embeddedEquipment =
        llama_ridb_inspector_embedded_list(
            $rawRecord,
            [
                'PERMITTEDEQUIPMENT',
                'PermittedEquipment',
                'permittedEquipment',
            ]
        );

    $embeddedMedia =
        llama_ridb_inspector_embedded_list(
            $rawRecord,
            [
                'ENTITYMEDIA',
                'EntityMedia',
                'entityMedia',
            ]
        );

    $relatedRows = llama_ridb_inspector_mirrored_site_rows($ridbDb,$campsiteId,$warnings);

    $mirroredAttributes = [];
    $mirroredEquipment = [];
    $mirroredMedia = [];

    foreach ($relatedRows as $row) {
        $item = [
            'meta' => [
                'feed' =>
                    (string) (
                        $row['feed']
                        ?? ''
                    ),
                'source_record_id' =>
                    (string) (
                        $row[
                            'source_record_id'
                        ]
                        ?? ''
                    ),
                'source_endpoint' =>
                    (string) (
                        $row[
                            'source_endpoint'
                        ]
                        ?? ''
                    ),
                'entity_id' =>
                    (string) (
                        $row['entity_id']
                        ?? ''
                    ),
                'entity_type' =>
                    (string) (
                        $row['entity_type']
                        ?? ''
                    ),
                'parent_id' =>
                    (string) (
                        $row['parent_id']
                        ?? ''
                    ),
                'parent_type' =>
                    (string) (
                        $row['parent_type']
                        ?? ''
                    ),
            ],
            'record' =>
                llama_ridb_inspector_decode_json(
                    $row['source_json']
                    ?? ''
                ),
        ];

        $feed =
            (string) (
                $row['feed']
                ?? ''
            );

        if ($feed === 'media') {
            $mirroredMedia[] =
                $item;
        } elseif (
            $feed
            === 'campsite_attributes'
        ) {
            $mirroredAttributes[] =
                $item;
        } elseif (
            $feed
            === 'campsite_permitted_equipment'
        ) {
            $mirroredEquipment[] =
                $item;
        }
    }

    $normalizedAttributeStmt =
        $ridbDb->prepare(
            'SELECT
                source_record_id,
                attribute_name,
                attribute_value,
                source_json,
                synced_at
             FROM ridb_campsite_attributes
             WHERE ridb_campsite_id = ?
             ORDER BY
                attribute_name ASC,
                source_record_id ASC'
        );

    $normalizedAttributeStmt->execute([
        $campsiteId,
    ]);

    return [
        'selected' =>
            $selected,
        'raw_row' =>
            $rawRow,
        'mirror_warnings' => $warnings,
        'raw_record' =>
            $rawRecord,
        'embedded_attributes' =>
            $embeddedAttributes,
        'embedded_equipment' =>
            $embeddedEquipment,
        'embedded_media' =>
            $embeddedMedia,
        'mirrored_attributes' =>
            $mirroredAttributes,
        'mirrored_equipment' =>
            $mirroredEquipment,
        'mirrored_media' =>
            $mirroredMedia,
        'normalized_attributes' =>
            $normalizedAttributeStmt->fetchAll(
                PDO::FETCH_ASSOC
            )
            ?: [],
    ];
}

function llama_ridb_inspector_refresh_facility(
    PDO $ridbDb,
    string $facilityId,
    bool $includeBoundaryInputs = false
): array {
    $facilityResponse =
        llama_ridb_facility(
            $facilityId
        );

    $facility =
        llama_ridb_response_record(
            $facilityResponse
        );

    if (!$facility) {
        throw new RuntimeException(
            'RIDB did not return this facility.'
        );
    }

    llama_ridb_store_facilities(
        $ridbDb,
        [$facility]
    );

    $addressResponse =
        llama_ridb_facility_addresses(
            $facilityId
        );

    if (!empty($addressResponse['truncated'])) {
        throw new RuntimeException('RIDB returned incomplete addresses; cached records retained.');
    }

    $addresses =
        $addressResponse['records']
        ?? [];

    llama_ridb_replace_related_records(
        $ridbDb,
        'ridb_facility_addresses',
        $facilityId,
        $addresses,
        'FacilityAddressID'
    );
    // The direct address feed can know the state even when the list feed
    // did not include it. Make the facility searchable immediately.
    llama_ridb_catalog_fill_address_location($ridbDb,$facilityId,array_merge(
        llama_ridb_catalog_embedded_addresses($facility),$addresses
    ));

    $mediaResponse =
        llama_ridb_facility_media(
            $facilityId
        );

    if (!empty($mediaResponse['truncated'])) {
        throw new RuntimeException('RIDB returned incomplete media; cached records retained.');
    }

    $media =
        $mediaResponse['records']
        ?? [];

    llama_ridb_replace_related_records(
        $ridbDb,
        'ridb_media',
        $facilityId,
        $media,
        'MediaID'
    );

    $linkResponse =
        llama_ridb_facility_links(
            $facilityId
        );

    if (!empty($linkResponse['truncated'])) {
        throw new RuntimeException('RIDB returned incomplete links; cached records retained.');
    }

    $links =
        $linkResponse['records']
        ?? [];

    llama_ridb_replace_related_records(
        $ridbDb,
        'ridb_links',
        $facilityId,
        $links,
        'LinkID'
    );

    $activityResponse =
        llama_ridb_facility_activities(
            $facilityId
        );

    if (!empty($activityResponse['truncated'])) {
        throw new RuntimeException('RIDB returned incomplete activities; cached records retained.');
    }

    $activities =
        $activityResponse['records']
        ?? [];

    llama_ridb_replace_related_records(
        $ridbDb,
        'ridb_activities',
        $facilityId,
        $activities,
        'ActivityID'
    );

    $campsiteResponse =
        llama_ridb_facility_campsites(
            $facilityId,
            5000
        );

    if (!empty($campsiteResponse['truncated'])) {
        throw new RuntimeException('RIDB returned an incomplete campsite list. Existing campsite cache was retained.');
    }

    $campsites =
        $campsiteResponse['records']
        ?? [];

    llama_ridb_store_campsites(
        $ridbDb,
        $facilityId,
        $campsites
    );

    $seen =
        1
        + count($addresses)
        + count($media)
        + count($links)
        + count($activities)
        + count($campsites);

    llama_ridb_log_sync_run(
        $ridbDb,
        'facility_manual_refresh',
        'success',
        $seen,
        $seen,
        'Refreshed facility '
        . $facilityId
        . ' from RIDB.'
    );

    return [
        'seen' =>
            $seen,
        'campsites' =>
            count($campsites),
        'truncated' =>
            !empty(
                $campsiteResponse['truncated']
            ),
    ] + ($includeBoundaryInputs ? ['boundary_inputs'=>['facility'=>$facility,'campsites'=>$campsites]] : []);
}

function llama_ridb_inspector_refresh_campsite(
    PDO $ridbDb,
    string $facilityId,
    string $campsiteId
): array {
    $selectedResponse =
        llama_ridb_campsite(
            $campsiteId
        );

    $site =
        llama_ridb_response_record(
            $selectedResponse
        );

    if (!$site) {
        throw new RuntimeException(
            'RIDB did not return this campsite.'
        );
    }

    llama_ridb_store_campsites(
        $ridbDb,
        $facilityId,
        [$site]
    );

    $attributeResponse =
        llama_ridb_campsite_attributes(
            $campsiteId
        );

    if (!empty($attributeResponse['truncated'])) {
        throw new RuntimeException('RIDB returned an incomplete attribute list. Existing attribute cache was retained.');
    }

    $attributes =
        $attributeResponse['records']
        ?? [];

    llama_ridb_replace_campsite_attributes(
        $ridbDb,
        $campsiteId,
        $attributes
    );

    llama_ridb_log_sync_run(
        $ridbDb,
        'campsite_manual_refresh',
        'success',
        1 + count($attributes),
        1 + count($attributes),
        'Explicitly refreshed campsite '
        . $campsiteId
        . ' for facility '
        . $facilityId
        . ' from RIDB.'
    );

    return [
        'attributes' =>
            count($attributes),
    ];
}

/** Build the same candidate evidence as a new RIDB import, without writing a Place. */
function llama_ridb_inspector_boundary_preview(PDO $mainDb,string $facilityId,array $inputs,?callable $lookup=null): array {
    require_once __DIR__.'/ridb-import.php';
    require_once __DIR__.'/ridb-site-source-review.php';
    require_once __DIR__.'/osm-place-boundary.php';
    $facility=(array)($inputs['facility']??[]);
    if (!$facility) return ['state'=>'unavailable'];
    $existing=llama_ridb_import_find_place($mainDb,$facilityId);
    if ($existing!==null) {
        $q=$mainDb->prepare("SELECT ST_AsGeoJSON(geometry,7) FROM place_map_features WHERE place_id=? AND feature_type='place_boundary' AND is_active=1 AND geometry_type='polygon'");
        $q->execute([$existing]);$geometries=[];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $raw) {
            $geometry=json_decode((string)$raw,true);
            if (is_array($geometry)) $geometries[]=$geometry;
        }
        return ['state'=>$geometries?'existing_boundary':'existing_place','geometries'=>$geometries,'place_id'=>$existing];
    }
    $name=trim((string)llama_ridb_record_value($facility,['FacilityName','facilityName'],''));
    $type=llama_ridb_import_place_type($name);
    if ($type==='dispersed-camping') return ['state'=>'not_applicable'];
    [$lat,$lon]=llama_ridb_import_coordinate_pair(
        llama_ridb_record_value($facility,['FacilityLatitude','facilityLatitude']),
        llama_ridb_record_value($facility,['FacilityLongitude','facilityLongitude'])
    );
    if ($lat===null || $lon===null) return ['state'=>'not_applicable'];
    $rows=[];
    foreach ((array)($inputs['campsites']??[]) as $row) {
        $id=trim((string)llama_ridb_record_value($row,['CampsiteID','campsiteID','campsite_id'],''));
        if ($id!=='') $rows['site:'.$id]=$row;
    }
    $held=llama_ridb_site_collision_review($rows,[],llama_ridb_site_loop_storage_ready($mainDb)?$facilityId:null);
    $points=[];
    foreach ($rows as $key=>$row) {
        if (isset($held[$key])) continue;
        [$a,$o]=llama_ridb_import_coordinate_pair(
            llama_ridb_record_value($row,['CampsiteLatitude','Latitude','latitude']),
            llama_ridb_record_value($row,['CampsiteLongitude','Longitude','longitude'])
        );
        if ($a!==null && $o!==null) $points[$a.','.$o]=['latitude'=>$a,'longitude'=>$o];
    }
    $target=['name'=>$name,'type'=>$type,'latitude'=>$lat,'longitude'=>$lon,'site_points'=>array_values($points)];
    if (!llama_osm_boundary_baselines_ready($mainDb)) return ['state'=>'unavailable'];
    $match=llama_osm_boundary_resolve($mainDb,$target,$lookup);
    $geometries=[];
    if (($match['state']??'')==='matched') {
        foreach ($match['parts']??[$match] as $part) {
            if (is_array($part['geometry']??null)) $geometries[]=$part['geometry'];
        }
    }
    return ['state'=>$match['state']??'unavailable','lookup_origin'=>$match['lookup_origin']??'','geometries'=>$geometries];
}

/** Human-readable inspection only; never infer, save or normalize production facts here. */
function llama_ridb_inspector_readable_value(mixed $value,bool $booleanWords=false): string {
    if ($value===null || $value==='') return 'Not provided';
    if (is_bool($value)) return $value?'Yes':'No';
    if (is_scalar($value)) {
        $value=trim((string)$value);
        if ($booleanWords) {
            if (in_array(strtolower($value),['y','yes','true'],true)) return 'Yes';
            if (in_array(strtolower($value),['n','no','false'],true)) return 'No';
        }
        return $value===''?'Not provided':$value;
    }
    if (is_array($value)) return implode(', ',array_map(static fn($v)=>llama_ridb_inspector_readable_value($v,$booleanWords),$value));
    return 'Not provided';
}

function llama_ridb_inspector_readable_site(array $detail): array {
    $raw=(array)($detail['raw_record']??[]);
    $basic=[
        'Site'=>['CampsiteName','campsiteName'],
        'RIDB Site ID'=>['CampsiteID','campsiteID'],
        'Facility ID'=>['FacilityID','facilityID'],
        'Loop'=>['Loop','loop'],
        'Type'=>['CampsiteType','campsiteType'],
        'Use'=>['TypeOfUse','typeOfUse'],
        'Accessible'=>['CampsiteAccessible','campsiteAccessible'],
        'Reservable'=>['CampsiteReservable','campsiteReservable'],
        'Latitude'=>['CampsiteLatitude','latitude'],
        'Longitude'=>['CampsiteLongitude','longitude'],
        'Last updated'=>['LastUpdatedDate','lastUpdatedDate'],
    ];
    $facts=[];
    foreach ($basic as $label=>$keys) {
        $facts[$label]=llama_ridb_inspector_readable_value(llama_ridb_record_value($raw,$keys,null),in_array($label,['Accessible','Reservable'],true));
    }
    $attributes=[];
    foreach (['embedded_attributes','normalized_attributes','mirrored_attributes'] as $kind) {
        foreach ((array)($detail[$kind]??[]) as $item) {
            $row=(array)($item['record']??$item);
            $name=trim((string)llama_ridb_record_value($row,['AttributeName','attributeName','attribute_name'],''));
            if ($name==='') continue;
            $value=llama_ridb_inspector_readable_value(llama_ridb_record_value($row,['AttributeValue','attributeValue','attribute_value'],null),true);
            $key=mb_strtolower($name);
            if (!isset($attributes[$key])) $attributes[$key]=['name'=>$name,'values'=>[]];
            $attributes[$key]['values'][$value]=$value;
        }
    }
    foreach ($attributes as &$entry) {
        if (count($entry['values'])>1) unset($entry['values']['Not provided']);
    }
    unset($entry);
    uasort($attributes,static fn($a,$b)=>strcasecmp($a['name'],$b['name']));
    $equipment=[];
    foreach (['embedded_equipment','mirrored_equipment'] as $kind) {
        foreach ((array)($detail[$kind]??[]) as $item) {
            $row=(array)($item['record']??$item);
            $name=trim((string)llama_ridb_record_value($row,['EquipmentName','equipmentName','equipment_name'],''));
            if ($name==='') continue;
            $length=llama_ridb_record_value($row,['MaxLength','maxLength','max_length'],null);
            $value=llama_ridb_inspector_readable_value($length);
            if ($length!==null && is_numeric($length)) $value.=' ft';
            $key=mb_strtolower($name);
            if (!isset($equipment[$key])) $equipment[$key]=['name'=>$name,'values'=>[]];
            $equipment[$key]['values'][$value]=$value;
        }
    }
    foreach ($equipment as &$entry) {
        if (count($entry['values'])>1) unset($entry['values']['Not provided']);
    }
    unset($entry);
    uasort($equipment,static fn($a,$b)=>strcasecmp($a['name'],$b['name']));
    return ['facts'=>$facts,'attributes'=>array_values($attributes),'equipment'=>array_values($equipment)];
}
