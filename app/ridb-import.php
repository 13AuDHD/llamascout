<?php
declare(strict_types=1);

require_once __DIR__ . '/ridb.php';
require_once __DIR__ . '/ridb-site-answers.php';
require_once __DIR__ . '/ridb-place-amenities.php';
require_once __DIR__ . '/ridb-site-identity.php';

function llama_ridb_import_text(mixed $value): ?string {
    $value = trim(
        html_entity_decode(
            strip_tags((string) $value),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        )
    );

    return $value !== '' ? $value : null;
}

function llama_ridb_import_number(mixed $value): ?float {
    if (is_int($value) || is_float($value)) {
        return (float) $value;
    }

    $text = str_replace(',', '', trim((string) $value));

    if (
        $text === ''
        || preg_match('/-?\d+(?:\.\d+)?/', $text, $match) !== 1
    ) {
        return null;
    }

    return (float) $match[0];
}

/** Coordinates are a pair. A missing, malformed or sentinel coordinate is not evidence. */
function llama_ridb_import_coordinate_pair(mixed $latitude, mixed $longitude): array {
    if (!is_numeric($latitude) || !is_numeric($longitude)) return [null, null];
    $latitude = (float) $latitude;
    $longitude = (float) $longitude;
    if (!is_finite($latitude) || !is_finite($longitude)
        || abs($latitude) > 90 || abs($longitude) > 180
        || ($latitude === 0.0 && $longitude === 0.0)) return [null, null];
    return [$latitude, $longitude];
}

/** Fill a wholly missing Place point; do not combine halves from different records. */
function llama_ridb_import_fill_place_point(PDO $db, int $placeId, ?float $latitude, ?float $longitude): void {
    if ($latitude === null || $longitude === null) return;
    $stmt = $db->prepare(
        'UPDATE places SET latitude = ?, longitude = ?, public_latitude = ?, public_longitude = ?
         WHERE id = ? AND latitude IS NULL AND longitude IS NULL'
    );
    $stmt->execute([$latitude, $longitude, round($latitude,1), round($longitude,1), $placeId]);
}

function llama_ridb_import_int(mixed $value): ?int {
    $number = llama_ridb_import_number($value);

    return $number === null
        ? null
        : max(0, (int) round($number));
}

function llama_ridb_import_bool(mixed $value): ?bool {
    return llama_ridb_exact_bool($value);
}

function llama_ridb_import_presence_bool(mixed $value): ?bool {
    $bool = llama_ridb_import_bool($value);

    if ($bool !== null) {
        return $bool;
    }

    $key = llama_ridb_normalization_key((string) $value);

    if ($key === '') {
        return null;
    }

    return !in_array(
        $key,
        ['NONE', 'NO', 'N A', 'NA', 'NOT APPLICABLE', 'UNKNOWN'],
        true
    );
}

function llama_ridb_import_time(mixed $value): ?string {
    $time=llama_ridb_exact_time($value);
    return $time===null?null:$time.':00';
}

function llama_ridb_import_datetime(mixed $value): ?string {
    $text = trim((string) $value);

    if ($text === '') {
        return null;
    }

    try {
        $date = new DateTimeImmutable($text);

        return $date->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return null;
    }
}

function llama_ridb_import_site_type(string $rawType): ?string {
    $key = llama_ridb_normalization_key($rawType);

    if ($key === '') {
        return null;
    }

    // Picnic units are day-use Sites, not overnight group campsites.
    if (preg_match('/\bPICNIC\b/', $key) === 1) {
        return 'picnic_site';
    }

    // Horse-specific RIDB types must not become ordinary mixed or group Sites.
    // Group size and hookups remain independent of the Site type.
    if (preg_match('/\bEQUESTRIAN\b|\bHORSE\s+(?:CAMP|SITE)\b/',$key)) {
        return 'equestrian_site';
    }

    if (str_contains($key, 'GROUP')) {
        return 'group_site';
    }

    /*
     * RIDB uses STANDARD for ordinary campsites that can accommodate
     * normal camping equipment rather than restricting the site to tents
     * or RVs. Store that as the existing mixed-site canonical type so the
     * public campsite UI can communicate Tent / RV without inventing a new
     * database enum or presentation layer.
     */
    if (str_contains($key, 'STANDARD')) {
        return 'mixed_site';
    }

    if (
        str_contains($key, 'TENT ONLY')
        || (
            str_contains($key, 'TENT')
            && !str_contains($key, 'RV')
        )
    ) {
        return 'tent_site';
    }

    if (
        str_contains($key, 'RV')
        || str_contains($key, 'MOTORHOME')
    ) {
        return 'rv_site';
    }

    return null;
}

function llama_ridb_import_parking_style(mixed $value): ?string {
    $key = llama_ridb_normalization_key((string) $value);

    return match (true) {
        str_contains($key, 'PULL THROUGH'), str_contains($key, 'PULL THRU') => 'pull_through',
        $key === 'BACK IN' => 'back_in',
        in_array($key,['PULL IN','FRONT IN'],true) => 'pull_in',
        in_array($key,['PARALLEL','PARALLEL PARKING'],true) => 'parallel',
        default => null,
    };
}

function llama_ridb_import_attribute_map(array $attributes): array {
    $mapped = [];

    foreach ($attributes as $attribute) {
        if (!is_array($attribute)) {
            continue;
        }

        $name = trim(
            (string) llama_ridb_record_value(
                $attribute,
                ['AttributeName', 'AttributeKey', 'attributeName'],
                ''
            )
        );

        $value = trim(
            (string) llama_ridb_record_value(
                $attribute,
                ['AttributeValue', 'AttributeText', 'attributeValue'],
                ''
            )
        );

        if ($name === '') {
            continue;
        }

        $match = llama_ridb_normalization_match($name);

        if (!$match) {
            continue;
        }

        $mapped[(string) $match['canonical']][] = [
            'name' => $name,
            'value' => $value,
        ];
    }

    return $mapped;
}

function llama_ridb_import_first(array $mapped, string $canonical): ?string {
    foreach ($mapped[$canonical] ?? [] as $row) {
        $value = trim((string) ($row['value'] ?? ''));

        if ($value !== '') {
            return $value;
        }
    }

    return null;
}

function llama_ridb_import_address(array $addresses): array {
    if (!$addresses) {
        return [];
    }

    $address = $addresses[0];

    return [
        'address_1' => llama_ridb_import_text(
            llama_ridb_record_value(
                $address,
                ['FacilityStreetAddress1', 'StreetAddress1', 'AddressLine1']
            )
        ),
        'address_2' => llama_ridb_import_text(
            llama_ridb_record_value(
                $address,
                ['FacilityStreetAddress2', 'StreetAddress2', 'AddressLine2']
            )
        ),
        'city' => llama_ridb_import_text(
            llama_ridb_record_value($address, ['City'])
        ),
        'state' => llama_ridb_import_text(
            llama_ridb_record_value($address, ['AddressStateCode', 'State'])
        ),
        'postal_code' => llama_ridb_import_text(
            llama_ridb_record_value($address, ['PostalCode', 'ZipCode'])
        ),
    ];
}

function llama_ridb_import_find_place(PDO $db, string $facilityId): ?int {
    $stmt = $db->prepare(
        'SELECT place_id
         FROM place_external_sources
         WHERE source_provider = ?
           AND source_external_id = ?
         LIMIT 1'
    );

    $stmt->execute(['ridb', $facilityId]);
    $placeId = $stmt->fetchColumn();

    return $placeId === false
        ? null
        : (int) $placeId;
}

function llama_ridb_import_source_count(PDO $db,int $placeId): int {
    $stmt = $db->prepare('SELECT COUNT(*) FROM place_external_sources
        WHERE place_id = ? AND source_provider = ? AND source_type = ?');
    $stmt->execute([$placeId,'ridb','facility']);
    return (int)$stmt->fetchColumn();
}

/** A positive explicit facility name is evidence of dispersed use; never infer it from restrictions in the description. */
function llama_ridb_import_place_type(string $name): string {
    return preg_match('/\bdispersed\s+(?:camping|campgrounds?|campsites?|camp\s+sites?)\b/i',$name)===1
        ? 'dispersed-camping' : 'developed-campground';
}

function llama_ridb_import_create_place(
    PDO $db,
    int $userId,
    string $facilityId,
    array $facility,
    array $address
): int {
    $name = trim(
        (string) llama_ridb_record_value(
            $facility,
            ['FacilityName', 'facilityName'],
            'RIDB Campground'
        )
    );

    if ($name === '') {
        $name = 'RIDB Campground ' . $facilityId;
    }

    $slug = moderation_unique_slug($db, $name);

    [$latitude, $longitude] = llama_ridb_import_coordinate_pair(
        llama_ridb_record_value($facility, ['FacilityLatitude', 'facilityLatitude']),
        llama_ridb_record_value($facility, ['FacilityLongitude', 'facilityLongitude'])
    );

    $description = llama_ridb_import_text(
        llama_ridb_record_value(
            $facility,
            ['FacilityDescription', 'facilityDescription']
        )
    );

    $stmt = $db->prepare(
        'INSERT INTO places
        (
            slug,
            name,
            type,
            status,
            status_changed_at,
            status_changed_by,
            source_type,
            created_by,
            description,
            public_latitude,
            public_longitude,
            latitude,
            longitude,
            city,
            state,
            published_at
        )
        VALUES
        (
            ?,
            ?,
            ?,
            ?,
            CURRENT_TIMESTAMP,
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
            CURRENT_TIMESTAMP
        )'
    );

    $stmt->execute([
        $slug,
        $name,
        llama_ridb_import_place_type($name),
        'active',
        $userId,
        'ridb',
        $userId,
        $description,
        $latitude !== null ? round($latitude, 1) : null,
        $longitude !== null ? round($longitude, 1) : null,
        $latitude,
        $longitude,
        $address['city'] ?? null,
        $address['state'] ?? null,
    ]);

    $placeId = (int) $db->lastInsertId();

    $history = $db->prepare(
        'INSERT INTO place_status_history
        (
            place_id,
            old_status,
            new_status,
            reason,
            changed_by
        )
        VALUES (?, NULL, ?, ?, ?)'
    );

    $history->execute([
        $placeId,
        'active',
        'Imported from Recreation.gov / RIDB facility ' . $facilityId . '.',
        $userId,
    ]);

    return $placeId;
}

/** Reimports enrich blanks only; never overwrite a curated Place identity. */
function llama_ridb_import_update_place(
    PDO $db,
    int $placeId,
    array $facility,
    array $address
): void {
    [$latitude, $longitude] = llama_ridb_import_coordinate_pair(
        llama_ridb_record_value($facility, ['FacilityLatitude','facilityLatitude']),
        llama_ridb_record_value($facility, ['FacilityLongitude','facilityLongitude'])
    );
    $name = llama_ridb_import_text(llama_ridb_record_value($facility,['FacilityName','facilityName']));
    $description = llama_ridb_import_text(llama_ridb_record_value($facility,['FacilityDescription','facilityDescription']));
    $stmt = $db->prepare(
        'UPDATE places SET
            name = COALESCE(NULLIF(name, ""), ?, name),
            description = COALESCE(NULLIF(description, ""), ?, description),
            city = COALESCE(NULLIF(city, ""), ?, city),
            state = COALESCE(NULLIF(state, ""), ?, state)
         WHERE id = ?'
    );
    $stmt->execute([$name,$description,
        llama_ridb_import_text($address['city'] ?? ''),
        llama_ridb_import_text($address['state'] ?? ''),$placeId]);
    llama_ridb_import_fill_place_point($db,$placeId,$latitude,$longitude);
}

function llama_ridb_import_link_source(
    PDO $db,
    int $placeId,
    string $facilityId,
    array $facility
): void {
    $sourceUpdated = llama_ridb_import_datetime(
        llama_ridb_record_value(
            $facility,
            ['LastUpdatedDate', 'lastUpdatedDate']
        )
    );

    $stmt = $db->prepare(
        'INSERT INTO place_external_sources
        (
            place_id,
            source_provider,
            source_type,
            source_external_id,
            source_url,
            source_updated_at,
            synced_at
        )
        VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE
            source_type = IF(place_id = VALUES(place_id), VALUES(source_type), source_type),
            source_url = IF(place_id = VALUES(place_id), VALUES(source_url), source_url),
            source_updated_at = IF(place_id = VALUES(place_id), COALESCE(VALUES(source_updated_at), source_updated_at), source_updated_at),
            synced_at = IF(place_id = VALUES(place_id), UTC_TIMESTAMP(), synced_at)'
    );

    $stmt->execute([
        $placeId,
        'ridb',
        'facility',
        $facilityId,
        'https://www.recreation.gov/',
        $sourceUpdated,
    ]);
    if (llama_ridb_import_find_place($db,$facilityId) !== $placeId) {
        throw new RuntimeException('RIDB facility already belongs to another Place.');
    }
}

/** Fit optional source facts to the installed schema without cutting a
 * phone number, address, email or URL in half. The RIDB source remains
 * unchanged; an unsuitable projection is not a reason to abort a Place. */
function llama_ridb_import_facility_fact_value(mixed $value,array $limits,bool $phone=false): ?string {
    if (!is_scalar($value)) return null;
    $text=llama_ridb_import_text($value);
    if ($text===null) return null;
    $fits=static fn(string $v):bool =>
        (!isset($limits['CHARACTER_MAXIMUM_LENGTH']) || mb_strlen($v,'UTF-8')<=(int)$limits['CHARACTER_MAXIMUM_LENGTH'])
        && (!isset($limits['CHARACTER_OCTET_LENGTH']) || strlen($v)<=(int)$limits['CHARACTER_OCTET_LENGTH']);
    if ($fits($text)) return $text;
    if (!$phone) return null;
    // RIDB sometimes places instructions and multiple contacts in its
    // phone field. Recover complete North American numbers, not fragments.
    $pattern='/(?<![\p{L}\d])(?:\+?1[ .-]?)?(?:\(\d{3}\)|\d{3})[ .-]?\d{3}[ .-]?\d{4}(?:\s*(?:ext\.?|x|extension)\s*\d{1,8})?(?!\d)/iu';
    preg_match_all($pattern,$text,$matches);
    $phones=[];
    foreach ($matches[0]??[] as $number) {
        $number=trim(preg_replace('/\s+/u',' ',$number)??$number);
        $key=preg_replace('/\D/','',$number);
        $phones[$key]=$number;
    }
    if (!$phones) return null;
    $combined=implode('; ',array_values($phones));
    return $fits($combined)?$combined:null;
}

function llama_ridb_import_facility_facts(
    PDO $db,
    int $placeId,
    string $facilityId,
    array $facility,
    array $address
): void {
    $schema=$db->query("SELECT COLUMN_NAME,CHARACTER_MAXIMUM_LENGTH,CHARACTER_OCTET_LENGTH
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='place_facility_facts'");
    $limits=[];
    foreach ($schema->fetchAll(PDO::FETCH_ASSOC) as $column) $limits[$column['COLUMN_NAME']]=$column;
    $fact=static fn(string $field,mixed $value):?string =>
        llama_ridb_import_facility_fact_value($value,$limits[$field]??[],$field==='official_phone');
    $reservation=$fact('reservation_url',llama_ridb_record_value($facility, ['FacilityReservationURL', 'facilityReservationURL']));
    if (!$reservation || !filter_var($reservation,FILTER_VALIDATE_URL)
        || !in_array(strtolower((string)parse_url($reservation,PHP_URL_SCHEME)),['https','http'],true)) {
        $reservation=$fact('reservation_url',llama_ridb_campground_url($facilityId));
    }
    $stmt = $db->prepare(
        'INSERT INTO place_facility_facts
        (
            place_id,
            official_address_1,
            official_address_2,
            official_city,
            official_state,
            official_postal_code,
            official_phone,
            official_email,
            reservation_url,
            fee_description,
            source_provider,
            source_external_id,
            source_updated_at
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            official_address_1 = COALESCE(official_address_1, VALUES(official_address_1)),
            official_address_2 = COALESCE(official_address_2, VALUES(official_address_2)),
            official_city = COALESCE(official_city, VALUES(official_city)),
            official_state = COALESCE(official_state, VALUES(official_state)),
            official_postal_code = COALESCE(official_postal_code, VALUES(official_postal_code)),
            official_phone = COALESCE(official_phone, VALUES(official_phone)),
            official_email = COALESCE(official_email, VALUES(official_email)),
            reservation_url = COALESCE(NULLIF(TRIM(reservation_url), \'\'), VALUES(reservation_url)),
            fee_description = COALESCE(fee_description, VALUES(fee_description)),
            source_provider = VALUES(source_provider),
            source_external_id = VALUES(source_external_id),
            source_updated_at = COALESCE(VALUES(source_updated_at), source_updated_at)'
    );

    $stmt->execute([
        $placeId,
        $fact('official_address_1',$address['address_1'] ?? null),
        $fact('official_address_2',$address['address_2'] ?? null),
        $fact('official_city',$address['city'] ?? null),
        $fact('official_state',$address['state'] ?? null),
        $fact('official_postal_code',$address['postal_code'] ?? null),
        $fact('official_phone',llama_ridb_record_value($facility, ['FacilityPhone', 'facilityPhone'])),
        $fact('official_email',llama_ridb_record_value($facility, ['FacilityEmail', 'facilityEmail'])),
        $reservation,
        $fact('fee_description',llama_ridb_record_value($facility, ['FacilityUseFeeDescription', 'facilityUseFeeDescription'])),
        'Recreation.gov / RIDB',
        $facilityId,
        llama_ridb_import_datetime(
            llama_ridb_record_value($facility, ['LastUpdatedDate', 'lastUpdatedDate'])
        ),
    ]);
}

function llama_ridb_import_replace_facility_features(
    PDO $db,
    int $placeId,
    string $facilityId,
    array $activities
): void {
    if (!$activities) return;
    $delete = $db->prepare(
        'DELETE FROM place_facility_features
         WHERE place_id = ?
           AND source_provider = ?
           AND source_external_id = ?
           AND feature_key = "activity"'
    );
    $delete->execute([$placeId, 'Recreation.gov / RIDB', $facilityId]);

    $insert = $db->prepare(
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

    $sort = 10;

    foreach ($activities as $activity) {
        $name = llama_ridb_import_text(
            llama_ridb_record_value(
                $activity,
                ['ActivityName', 'activityName']
            )
        );

        if ($name === null) {
            continue;
        }

        $insert->execute([
            $placeId,
            'activity',
            $name,
            null,
            'Recreation.gov / RIDB',
            $facilityId,
            $sort,
        ]);

        $sort += 10;
    }
}

/**
 * Build a lossless per-campsite feature list from RIDB attributes.
 *
 * Known attributes that already have dedicated place_campsite_facts columns
 * are excluded to avoid duplicating structured values. Every other mapped
 * attribute remains attached to the individual campsite. Unknown source
 * attributes are also retained as source_attribute rows so an import never
 * silently discards site-level details just because Llama Scout has not yet
 * assigned them a canonical field.
 */
function llama_ridb_import_site_features(
    array $attributes,
    array $mapped
): array {
    $structuredCanonicals = [
        'site_length',
        'site_width',
        'parking_length',
        'parking_grade',
        'parking_surface',
        'overhead_clearance',
        'max_vehicle_length',
        'max_people',
        'max_vehicles',
        'min_people',
        'min_vehicles',
        'tent_pad_present',
        'tent_pad_length',
        'tent_pad_width',
        'proximity_to_water',
        'privacy',
        'quiet_area',
        'max_horses',
        'bed_type',
        'bed_count',
        'bedroom_count',
        'room_count',
        'shower_bath_type',
        'internal_map_x',
        'internal_map_y',
        'placed_on_map',
    ];

    $features = [];

    foreach ($mapped as $canonical => $rows) {
        foreach ((array) $rows as $row) {
            $value = trim((string) ($row['value'] ?? ''));

            if ($value === '') {
                continue;
            }

            // Keep original mapped answers even when a legacy summary column exists.
            // The exact source parser can then detect conflicts and avoid stale facts.
            if (in_array((string)$canonical,$structuredCanonicals,true)
                && !llama_ridb_site_answer_entries((string)($row['name']??''),$value)) continue;

            $features[] = [
                'feature_key' => (string) $canonical,
                'feature_value' => $value,
                'qualifier' => trim((string) ($row['name'] ?? '')),
            ];
        }
    }

    foreach ($attributes as $attribute) {
        if (!is_array($attribute)) {
            continue;
        }

        $name = trim(
            (string) llama_ridb_record_value(
                $attribute,
                ['AttributeName', 'AttributeKey', 'attributeName'],
                ''
            )
        );

        $value = trim(
            (string) llama_ridb_record_value(
                $attribute,
                ['AttributeValue', 'AttributeText', 'attributeValue'],
                ''
            )
        );

        if ($name === '' || $value === '') {
            continue;
        }

        if (llama_ridb_normalization_match($name)) {
            continue;
        }

        $features[] = [
            'feature_key' => 'source_attribute',
            'feature_value' => $value,
            'qualifier' => $name,
        ];
    }

    return $features;
}

function llama_ridb_import_camp_defaults(PDO $db,int $placeId,array $facility): array
{
    $q=$db->prepare('SELECT type FROM places WHERE id=?');
    $q->execute([$placeId]);
    $developed=in_array($q->fetchColumn(),['developed-campground','campground'],true);
    $html=(string)llama_ridb_record_value($facility,['FacilityDescription','facilityDescription'],'');
    return ['developed'=>$developed,'defaults'=>llama_camp_site_defaults($html,$developed)];
}

function llama_ridb_import_site_payload(
    array $site,
    array $attributes,
    array $camp=[]
): array {
    [$latitude,$longitude] = llama_ridb_import_coordinate_pair(
        llama_ridb_record_value($site,['CampsiteLatitude','Latitude','latitude']),
        llama_ridb_record_value($site,['CampsiteLongitude','Longitude','longitude'])
    );
    // Use embedded and separately fetched Site attributes together. The
    // same deduplicated evidence is used by extraction coverage.
    $attributes = array_map(static fn($row)=>[
        'AttributeName'=>$row['attribute_name'],'AttributeValue'=>$row['attribute_value'],
    ],llama_ridb_site_attribute_rows($site,$attributes));
    $mapped = llama_ridb_import_attribute_map($attributes);

    $parkingRaw = llama_ridb_import_first($mapped, 'parking_type');
    $rawType = trim((string)llama_ridb_record_value($site,['CampsiteType','CampsiteTypeDescription','campsiteType'],''));
    if ($camp) {
        if (!$camp['developed']) {
            $attributes=array_values(array_filter($attributes,static function($a) {
                if ((llama_ridb_normalization_match($a['AttributeName'])['canonical']??'')!=='fire_ring') return true;
                return llama_ridb_exact_bool($a['AttributeValue'])===false
                    || preg_match('/\b(?:metal|steel)\b/i',$a['AttributeName'].' '.$a['AttributeValue']);
            }));
        }
        if (llama_camp_overnight_site($rawType,(string)($site['TypeOfUse']??$site['typeOfUse']??''))) {
            foreach ($camp['defaults'] as $a) {
                $canonical=llama_ridb_normalization_match($a['attribute_name'])['canonical']??'';
                if ($canonical && !isset($mapped[$canonical])) $attributes[]=['AttributeName'=>$a['attribute_name'],'AttributeValue'=>$a['attribute_value']];
            }
        }
        $mapped=llama_ridb_import_attribute_map($attributes);
    }
    $hookups = llama_ridb_site_hookup_evidence($mapped,$rawType);
    $asBool = static fn(?string $v):?bool => $v===null?null:$v==='1';
    $electric=$asBool($hookups['electric']);
    $water=$asBool($hookups['water']);
    $sewer=$asBool($hookups['sewer']);
    $hookupStatus = match(true) {
        $electric===true && $water===true && $sewer===true => 'full',
        $electric===true && $water===true && $sewer===false => 'electric_water',
        $electric===true && $water===false && $sewer===false => 'electric_only',
        $electric===false && $water===true && $sewer===false => 'water_only',
        $electric===false && $water===false && $sewer===false => 'none',
        default=>null,
    };

    $accessibleRaw = llama_ridb_record_value(
        $site,
        ['CampsiteAccessible', 'campsiteAccessible']
    );

    $accessible = llama_ridb_import_bool($accessibleRaw);
    $accessibleStatus = $accessible===null?'unknown':($accessible?'yes':'no');

    $siteName = trim(
        (string) llama_ridb_record_value(
            $site,
            ['CampsiteName', 'campsiteName'],
            ''
        )
    );

    // Retain the existing raw-service storage representation for public readers.
    $serviceLabels=['20a'=>'20 amp','30a'=>'30 amp','50a'=>'50 amp',
        '20-30a'=>'20/30 amp','20-50a'=>'20/50 amp','30-50a'=>'30/50 amp','20-30-50a'=>'20/30/50 amp'];
    $electricService=$serviceLabels[$hookups['service']??'']??null;
    $number = static fn(string $key,string $kind):?string => llama_ridb_site_consensus($mapped[$key]??[],$kind);

    $facts = [
        'site_length_ft' => ($v=$number('site_length','feet'))===null?null:(float)$v,
        'site_width_ft' => ($v=$number('site_width','feet'))===null?null:(float)$v,
        'driveway_length_ft' => ($v=$number('parking_length','feet'))===null?null:(float)$v,
        'driveway_grade' => llama_ridb_import_text(llama_ridb_import_first($mapped, 'parking_grade')),
        'driveway_surface' => llama_ridb_import_text(llama_ridb_import_first($mapped, 'parking_surface')),
        'overhead_clearance_ft' => ($v=$number('overhead_clearance','feet'))===null?null:(float)$v,
        'max_vehicle_length_ft' => llama_ridb_combined_length($mapped['max_vehicle_length'] ?? []),
        'max_people' => ($v=$number('max_people','count'))===null?null:(int)$v,
        'max_vehicles' => ($v=$number('max_vehicles','count'))===null?null:(int)$v,
        'min_people' => ($v=$number('min_people','count'))===null?null:(int)$v,
        'min_vehicles' => ($v=$number('min_vehicles','count'))===null?null:(int)$v,
        'tent_pad' => $asBool($number('tent_pad_present','bool')),
        'tent_pad_length_ft' => ($v=$number('tent_pad_length','feet'))===null?null:(float)$v,
        'tent_pad_width_ft' => ($v=$number('tent_pad_width','feet'))===null?null:(float)$v,
        'electric_hookup' => $electric,
        'electric_service' => $electricService,
        'water_hookup' => $water,
        'sewer_hookup' => $sewer,
        'checkin_time' => ($v=$number('checkin_time','time'))===null?null:$v.':00',
        'checkout_time' => ($v=$number('checkout_time','time'))===null?null:$v.':00',
        'proximity_to_water' => llama_ridb_import_text(llama_ridb_import_first($mapped, 'proximity_to_water')),
        'shade_source_value' => llama_ridb_import_text(llama_ridb_import_first($mapped, 'shade')),
        'privacy_source_value' => llama_ridb_import_text(llama_ridb_import_first($mapped, 'privacy')),
        'quiet_area_source_value' => llama_ridb_import_text(llama_ridb_import_first($mapped, 'quiet_area')),
        'max_horses' => ($v=$number('max_horses','count'))===null?null:(int)$v,
        'bed_type' => llama_ridb_import_text(llama_ridb_import_first($mapped, 'bed_type')),
        'bed_count' => llama_ridb_import_int(llama_ridb_import_first($mapped, 'bed_count')),
        'bedroom_count' => llama_ridb_import_int(llama_ridb_import_first($mapped, 'bedroom_count')),
        'room_count' => llama_ridb_import_int(llama_ridb_import_first($mapped, 'room_count')),
        'shower_bath_type' => llama_ridb_import_text(llama_ridb_import_first($mapped, 'shower_bath_type')),
        'internal_map_x' => llama_ridb_import_number(llama_ridb_import_first($mapped, 'internal_map_x')),
        'internal_map_y' => llama_ridb_import_number(llama_ridb_import_first($mapped, 'internal_map_y')),
        'internal_map_placed' => llama_ridb_import_bool(llama_ridb_import_first($mapped, 'placed_on_map')),
    ];

    if (llama_ridb_vehicle_capacity_suspicious($facts['max_people'],$facts['max_vehicles'],
        $number('capacity_size_rating','capacity_size'),$rawType)) {
        // Keep the original attribute in features for review, but do not
        // populate an authoritative normalized vehicle capacity.
        $facts['max_vehicles']=null;
    }

    return [
        'identity' => [
            'site_code' => $siteName !== '' ? $siteName : null,
            'site_name' => $siteName !== '' ? $siteName : null,
            'raw_site_type' => $rawType !== '' ? $rawType : null,
            'site_type' => llama_ridb_import_site_type($rawType),
            'parking_style' => llama_ridb_import_parking_style($parkingRaw),
            'hookup_status' => $hookupStatus,
            'accessible_status' => $accessibleStatus,
            'latitude' => $latitude,
            'longitude' => $longitude,
        ],
        'facts' => $facts,
        'features' => array_merge(llama_ridb_import_site_features($attributes, $mapped),llama_ridb_site_equipment_features($site)),
    ];
}

function llama_ridb_import_upsert_site(
    PDO $db,
    int $placeId,
    string $siteId,
    array $payload,
    ?string $facilityId = null,
    array $rawSite = []
): int {
    $identity = $payload['identity'] ?? [];
    $loopEvidence = llama_ridb_site_source_evidence($rawSite,
        $facilityId !== null && llama_ridb_site_loop_storage_ready($db) ? $facilityId : null);
    $qualifiedName = llama_ridb_site_qualified_name($loopEvidence);
    if ($qualifiedName !== null) $identity['site_name'] = $qualifiedName;
    [$latitude, $longitude] = llama_ridb_import_coordinate_pair(
        $identity['latitude'] ?? null, $identity['longitude'] ?? null
    );
    // A reviewed multi-source Site may only be written through the review workflow.
    if (llama_ridb_site_link_owner($db, $siteId) !== null) {
        throw new RuntimeException('This RIDB source is already linked to a reviewed Site.');
    }
    // A source ID must not be silently moved between canonical Places.
    $owner = $db->prepare('SELECT place_id FROM place_campsites WHERE source_provider = ? AND source_external_id = ? AND place_id <> ? LIMIT 1');
    $owner->execute(['ridb',$siteId,$placeId]);
    if ($owner->fetchColumn() !== false) throw new RuntimeException('RIDB Site belongs to another Place; review the source association.');

    $stmt = $db->prepare(
        'INSERT INTO place_campsites
        (
            place_id,
            site_code,
            site_name,
            raw_site_type,
            site_type,
            parking_style,
            hookup_status,
            accessible_status,
            latitude,
            longitude,
            source_provider,
            source_external_id,
            is_active
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
        ON DUPLICATE KEY UPDATE
            id = id'
    );

    $stmt->execute([
        $placeId,
        $identity['site_code'] ?? null,
        $identity['site_name'] ?? null,
        $identity['raw_site_type'] ?? null,
        $identity['site_type'] ?? null,
        $identity['parking_style'] ?? null,
        $identity['hookup_status'] ?? null,
        $identity['accessible_status'] ?? 'unknown',
        $latitude,
        $longitude,
        'ridb',
        $siteId,
    ]);

    $idStmt = $db->prepare(
        'SELECT id
         FROM place_campsites
         WHERE place_id = ?
           AND source_provider = ?
           AND source_external_id = ?
         LIMIT 1'
    );
    $idStmt->execute([$placeId, 'ridb', $siteId]);

    $campsiteId = (int) $idStmt->fetchColumn();

    if ($campsiteId < 1) {
        throw new RuntimeException(
            'The imported campsite could not be resolved.'
        );
    }

    // Preserve existing identity, coordinates and archived state, even when
    // the incoming record is different. Fill only absent imported fields.
    $fill = $db->prepare(
        'UPDATE place_campsites SET
            site_code = COALESCE(NULLIF(site_code, ""), ?, site_code),
            site_name = COALESCE(NULLIF(site_name, ""), ?, site_name),
            raw_site_type = COALESCE(NULLIF(raw_site_type, ""), ?, raw_site_type),
            site_type = COALESCE(site_type, ?),
            parking_style = COALESCE(parking_style, ?),
            hookup_status = COALESCE(hookup_status, ?),
            accessible_status = COALESCE(accessible_status, ?)
         WHERE id = ? AND place_id = ?'
    );
    $fill->execute([
        $identity['site_code'] ?? null, $identity['site_name'] ?? null,
        $identity['raw_site_type'] ?? null, $identity['site_type'] ?? null,
        $identity['parking_style'] ?? null, $identity['hookup_status'] ?? null,
        $identity['accessible_status'] ?? 'unknown', $campsiteId, $placeId,
    ]);
    if ($latitude !== null && $longitude !== null) {
        $point = $db->prepare('UPDATE place_campsites SET latitude = ?, longitude = ?
            WHERE id = ? AND place_id = ? AND latitude IS NULL AND longitude IS NULL');
        $point->execute([$latitude,$longitude,$campsiteId,$placeId]);
    }
    llama_ridb_site_remember_loop($db, $placeId, $campsiteId, $siteId, $loopEvidence);
    return $campsiteId;
}

function llama_ridb_import_upsert_site_facts(
    PDO $db,
    int $campsiteId,
    string $siteId,
    array $facts
): void {
    $columns = [
        'site_length_ft',
        'site_width_ft',
        'driveway_length_ft',
        'driveway_grade',
        'driveway_surface',
        'overhead_clearance_ft',
        'max_vehicle_length_ft',
        'max_people',
        'max_vehicles',
        'min_people',
        'min_vehicles',
        'tent_pad',
        'tent_pad_length_ft',
        'tent_pad_width_ft',
        'electric_hookup',
        'electric_service',
        'water_hookup',
        'sewer_hookup',
        'checkin_time',
        'checkout_time',
        'proximity_to_water',
        'shade_source_value',
        'privacy_source_value',
        'quiet_area_source_value',
        'max_horses',
        'bed_type',
        'bed_count',
        'bedroom_count',
        'room_count',
        'shower_bath_type',
        'internal_map_x',
        'internal_map_y',
        'internal_map_placed',
    ];

    $insertColumns = ['campsite_id'];
    $values = [$campsiteId];
    $placeholders = ['?'];
    $updates = [];

    foreach ($columns as $column) {
        $insertColumns[] = $column;

        $value = array_key_exists($column, $facts)
            ? $facts[$column]
            : null;

        $values[] = is_bool($value)
            ? ($value ? 1 : 0)
            : $value;

        $placeholders[] = '?';
        $updates[] = '`' . $column . '` = COALESCE(`' . $column . '`, VALUES(`' . $column . '`))';
    }

    $insertColumns[] = 'source_provider';
    $values[] = 'Recreation.gov / RIDB';
    $placeholders[] = '?';

    $insertColumns[] = 'source_external_id';
    $values[] = $siteId;
    $placeholders[] = '?';

    $updates[] = 'source_provider = COALESCE(source_provider, VALUES(source_provider))';
    $updates[] = 'source_external_id = COALESCE(source_external_id, VALUES(source_external_id))';

    $stmt = $db->prepare(
        'INSERT INTO place_campsite_facts ('
        . implode(
            ',',
            array_map(
                static fn(string $column): string =>
                    '`' . $column . '`',
                $insertColumns
            )
        )
        . ') VALUES ('
        . implode(',', $placeholders)
        . ') ON DUPLICATE KEY UPDATE '
        . implode(',', $updates)
    );

    $stmt->execute($values);
}

function llama_ridb_import_replace_site_features(
    PDO $db,
    int $campsiteId,
    string $siteId,
    array $features
): void {
    if (!$features) return;
    $delete = $db->prepare(
        'DELETE FROM place_campsite_features
         WHERE campsite_id = ?
           AND source_provider = ?
           AND source_external_id = ?'
    );
    $delete->execute([$campsiteId, 'Recreation.gov / RIDB', $siteId]);

    $insert = $db->prepare(
        'INSERT INTO place_campsite_features
        (
            campsite_id,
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

    $sort = 10;

    foreach ($features as $feature) {
        $insert->execute([
            $campsiteId,
            $feature['feature_key'] ?? '',
            $feature['feature_value'] ?? null,
            $feature['qualifier'] ?? null,
            'Recreation.gov / RIDB',
            $siteId,
            $sort,
        ]);

        $sort += 10;
    }
}

function llama_ridb_import_facility(
    PDO $mainDb,
    PDO $ridbDb,
    int $userId,
    string $facilityId,
    bool $deferBoundary = false
): array {
    if ($userId < 1) {
        throw new InvalidArgumentException(
            'An admin user is required.'
        );
    }

    $facilityId = trim($facilityId);

    if ($facilityId === '') {
        throw new InvalidArgumentException(
            'A RIDB facility ID is required.'
        );
    }

    $facilityResponse = llama_ridb_facility($facilityId);
    $facility = llama_ridb_response_record($facilityResponse);

    if (!$facility) {
        throw new RuntimeException(
            'RIDB did not return this facility.'
        );
    }

    llama_ridb_store_facilities($ridbDb, [$facility]);

    $addressResponse = llama_ridb_facility_addresses($facilityId);
    $addresses = $addressResponse['records'] ?? [];

    llama_ridb_replace_related_records(
        $ridbDb,
        'ridb_facility_addresses',
        $facilityId,
        $addresses,
        'FacilityAddressID'
    );

    $activityResponse = llama_ridb_facility_activities($facilityId);
    $activities = $activityResponse['records'] ?? [];

    llama_ridb_replace_related_records(
        $ridbDb,
        'ridb_activities',
        $facilityId,
        $activities,
        'ActivityID'
    );

    $campsiteResponse = llama_ridb_facility_campsites($facilityId, 5000);
    if (!empty($campsiteResponse['truncated'])) {
        throw new RuntimeException('RIDB returned an incomplete campsite list. No Place or Site changes were saved.');
    }
    $campsites = $campsiteResponse['records'] ?? [];

    llama_ridb_store_campsites(
        $ridbDb,
        $facilityId,
        $campsites
    );

    $address = llama_ridb_import_address($addresses);

    $mainDb->beginTransaction();

    try {
        $placeId = llama_ridb_import_find_place(
            $mainDb,
            $facilityId
        );

        if ($placeId !== null && llama_ridb_import_source_count($mainDb,$placeId) > 1) {
            throw new RuntimeException('This Place has multiple RIDB sources. Use Import / synchronize selected to run linked-source sync.');
        }
        $created = $placeId === null;

        if ($created) {
            $placeId = llama_ridb_import_create_place(
                $mainDb,
                $userId,
                $facilityId,
                $facility,
                $address
            );
        } else {
            llama_ridb_import_update_place(
                $mainDb,
                $placeId,
                $facility,
                $address
            );
        }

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

        llama_ridb_import_replace_facility_features(
            $mainDb,
            $placeId,
            $facilityId,
            $activities
        );

        // An incomplete or empty source list is not a Site closure.
        // Only explicit moderation may deactivate an existing Site.

        $camp=llama_ridb_import_camp_defaults($mainDb,$placeId,$facility);
        $loopFacility = llama_ridb_site_loop_storage_ready($mainDb) ? $facilityId : null;
        llama_ridb_site_lock_place($mainDb, $placeId);
        $screen = llama_ridb_site_import_screen($mainDb,$placeId,$campsites,$facilityId);
        $review = $screen['review'];
        $retained = $screen['retained'];
        $siteCount = 0;
        $attributeCount = 0;

        foreach ($campsites as $site) {
            $siteId = trim(
                (string) llama_ridb_record_value(
                    $site,
                    ['CampsiteID', 'campsiteID', 'campsite_id'],
                    ''
                )
            );

            if ($siteId === '' || isset($review['site:' . $siteId]) || isset($retained['site:' . $siteId])) {
                continue;
            }

            $attributeResponse = llama_ridb_campsite_attributes($siteId);
            if (!empty($attributeResponse['truncated'])) {
                throw new RuntimeException('RIDB returned an incomplete attribute list for Site '.$siteId.'. Import was rolled back.');
            }
            $attributes = $attributeResponse['records'] ?? [];

            llama_ridb_replace_campsite_attributes(
                $ridbDb,
                $siteId,
                $attributes
            );

            $payload = llama_ridb_import_site_payload(
                $site,
                $attributes,
                $camp
            );

            $campsiteId = llama_ridb_import_upsert_site(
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
                $payload['facts'] ?? []
            );

            llama_ridb_import_replace_site_features(
                $mainDb,
                $campsiteId,
                $siteId,
                $payload['features'] ?? []
            );

            $siteCount++;
            $attributeCount += count($attributes);
        }

        $mainDb->commit();
        require_once __DIR__.'/osm-place-boundary.php';
        // Paired imports must wait for the secondary record's committed Sites.
        $boundary=$created && $deferBoundary
            ? ['state'=>'deferred_pair']
            : llama_osm_boundary_after_import($mainDb,$placeId,$userId,$created);

        llama_ridb_log_sync_run(
            $ridbDb,
            'production_import',
            'success',
            1 + $siteCount + $attributeCount,
            1 + $siteCount + $attributeCount,
            'Imported facility '
                . $facilityId
                . ' to Place #'
                . $placeId
        );

        $placeStmt = $mainDb->prepare(
            'SELECT slug
             FROM places
             WHERE id = ?
             LIMIT 1'
        );
        $placeStmt->execute([$placeId]);

        return [
            'place_id' => $placeId,
            'slug' => (string) ($placeStmt->fetchColumn() ?: ''),
            'created' => $created,
            'osm_boundary' => $boundary,
            'campsites' => $siteCount,
            'review_sites' => count($review),
            'linked_source_records' => count($retained),
            'site_identity_review' => array_values($review),
            'attributes' => $attributeCount,
        ];
    } catch (Throwable $exception) {
        if ($mainDb->inTransaction()) {
            $mainDb->rollBack();
        }

        llama_ridb_log_sync_run(
            $ridbDb,
            'production_import',
            'failed',
            0,
            0,
            'Facility '
                . $facilityId
                . ': '
                . $exception->getMessage()
        );

        throw $exception;
    }
}
