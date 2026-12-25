<?php

declare(strict_types=1);

require_once __DIR__ . '/admin-inventory-pagination.php';

require_once __DIR__ . '/resources.php';
require_once __DIR__ . '/resource-report-current-read.php';
require_once __DIR__ . '/photo-upload.php';
require_once __DIR__ . '/location-photo-policy.php';
require_once __DIR__ . '/photo-staging.php';
require_once __DIR__ . '/photo-gallery-management.php';

function admin_resources_tables_ready(PDO $db): bool
{
    try {
        $db->query(
            'SELECT
                slug,
                marker_service_type,
                hours_mode,
                fixed_open_hour,
                fixed_close_hour
             FROM resources
             LIMIT 1'
        );
        $db->query('SELECT 1 FROM resource_services LIMIT 1');
        $db->query('SELECT 1 FROM resource_images LIMIT 1');
        $db->query('SELECT 1 FROM resource_weekly_hours LIMIT 1');
        return true;
    } catch (Throwable) {
        return false;
    }
}

function admin_resources_list(PDO $db, string $search = '', string $type = '', string $state = '', string $service = '', bool $archived = false, ?bool $facilities = false, ?array &$pagination = null): array
{
    $parentReady = llama_resource_parent_place_ready($db);
    if ($facilities === true && !$parentReady) {
        if ($pagination !== null) {
            $pagination = ['page' => 1, 'pages' => 1, 'size' => ADMIN_INVENTORY_PAGE_SIZE, 'offset' => 0, 'total' => 0];
        }
        return [];
    }
    // null requests both ownership types; retain legacy standalone/linked callers.
    $joinParent = $parentReady && $facilities !== false;
    $where = [$archived ? 'r.is_active = 0' : 'r.is_active = 1'];
    if ($parentReady && $facilities !== null) {
        $where[] = $facilities ? 'r.parent_place_id IS NOT NULL' : 'r.parent_place_id IS NULL';
    }
    $params = [];

    if ($search !== '') {
        $where[] = '(r.name LIKE ? OR r.street_address LIKE ? OR r.city LIKE ? OR r.state_region LIKE ?
            OR r.slug LIKE ? OR CAST(r.id AS CHAR) = ?'
            . ($joinParent ? ' OR p.name LIKE ?' : '') . ')';
        $needle = '%' . $search . '%';
        array_push($params, $needle, $needle, $needle, $needle, $needle, ltrim($search, '#'));
        if ($joinParent) $params[] = $needle;
    }

    if (isset(llama_resource_types()[$type])) {
        $where[] = 'r.resource_type = ?';
        $params[] = $type;
    }

    if (isset(llama_resource_service_types()[$service])) {
        $where[] = 'EXISTS (SELECT 1 FROM resource_services matched
            WHERE matched.resource_id = r.id AND matched.is_active = 1 AND matched.service_type = ?)';
        $params[] = $service;
    }

    if ($state !== '') {
        $where[] = 'r.state_region = ?';
        $params[] = $state;
    }

    $filteredFrom = 'FROM resources r '
        . ($joinParent ? 'LEFT JOIN places p ON p.id = r.parent_place_id' : '')
        . ' WHERE ' . implode(' AND ', $where);
    $sqlLimit = '';
    if ($pagination !== null) {
        $pagination = admin_inventory_page($db, $filteredFrom, $params, $pagination['page'] ?? 1);
        $sqlLimit = ' LIMIT ' . $pagination['size'] . ' OFFSET ' . $pagination['offset'];
    }

    $statement = $db->prepare(
        'SELECT r.id, r.name, r.slug, r.street_address, r.city, r.state_region,
                r.resource_type, r.status, r.is_active, r.verified_at,
                ' . ($joinParent ? 'r.parent_place_id, p.name AS parent_place_name,' : 'NULL AS parent_place_id, NULL AS parent_place_name,') . '
                (SELECT ri.src FROM resource_images ri WHERE ri.resource_id = r.id
                 ORDER BY ri.is_featured DESC, ri.sort_order ASC, ri.id ASC LIMIT 1) AS featured_image,
                (SELECT COUNT(*) FROM resource_images ri WHERE ri.resource_id = r.id) AS image_count,
                (SELECT rs.service_type FROM resource_services rs WHERE rs.resource_id = r.id AND rs.is_active = 1
                 ORDER BY rs.sort_order ASC, rs.service_type ASC, rs.id ASC LIMIT 1) AS first_service,
                (SELECT rs.service_type FROM resource_services rs WHERE rs.resource_id = r.id AND rs.is_active = 1
                 ORDER BY rs.sort_order ASC, rs.service_type ASC, rs.id ASC LIMIT 1 OFFSET 1) AS second_service
         ' . $filteredFrom . '
         ORDER BY r.name ASC, r.id ASC' . $sqlLimit
    );
    $statement->execute($params);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function admin_resources_states(PDO $db): array
{
    return $db->query(
        "SELECT DISTINCT state_region FROM resources
         WHERE state_region IS NOT NULL AND state_region <> '' ORDER BY state_region ASC"
    )->fetchAll(PDO::FETCH_COLUMN);
}

function admin_resource_get(PDO $db, int $resourceId): array
{
    if ($resourceId < 1) {
        return [];
    }

    $rows = llama_resources(
        $db,
        $resourceId,
        false
    );

    $resource = $rows[0] ?? [];
    if ($resource) {
        // Admin uses the same verified current-answer read bridge as the
        // public page. Legacy stays authoritative unless the separate read
        // switch is explicitly enabled and all values match saved Experience.
        $read = llama_resource_report_read($db, $resource);
        if ($read['source'] === 'current_verified') {
            $resource['experience'] = $read['experience'];
        }
    }
    return $resource;
}

function admin_resource_datetime_value(mixed $value): ?string
{
    $raw = trim((string) ($value ?? ''));

    if ($raw === '') {
        return null;
    }

    $normalized = str_replace('T', ' ', $raw);

    foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $format) {
        $date = DateTimeImmutable::createFromFormat(
            '!' . $format,
            $normalized
        );

        if (
            $date instanceof DateTimeImmutable
            && $date->format($format) === $normalized
        ) {
            return $date->format('Y-m-d H:i:s');
        }
    }

    throw new InvalidArgumentException(
        'Enter a valid date and time.'
    );
}

function admin_resource_clean_url(mixed $value, string $label): ?string
{
    $url = trim((string) ($value ?? ''));

    if ($url === '') {
        return null;
    }

    if (
        filter_var($url, FILTER_VALIDATE_URL) === false
        || !preg_match('/^https?:\/\//i', $url)
    ) {
        throw new InvalidArgumentException(
            $label . ' must be a valid http or https URL.'
        );
    }

    return mb_substr($url, 0, 2000);
}

function admin_resource_service_rows(array $input): array
{
    $available = llama_resource_service_types();
    $statuses = llama_resource_statuses();
    $fees = llama_resource_fee_statuses();

    $rawServices =
        is_array($input['services'] ?? null)
            ? $input['services']
            : [];

    $services = [];

    foreach ($available as $serviceType => $_label) {
        $row =
            is_array($rawServices[$serviceType] ?? null)
                ? $rawServices[$serviceType]
                : [];

        if (empty($row['enabled'])) {
            continue;
        }

        $status =
            trim(
                (string) (
                    $row['status']
                    ?? 'unknown'
                )
            );

        if (!array_key_exists($status, $statuses)) {
            throw new InvalidArgumentException(
                'Choose a valid status for '
                . llama_resource_service_type_label($serviceType)
                . '.'
            );
        }

        $feeStatus =
            trim(
                (string) (
                    $row['fee_status']
                    ?? 'unknown'
                )
            );

        if (!array_key_exists($feeStatus, $fees)) {
            throw new InvalidArgumentException(
                'Choose a valid fee status for '
                . llama_resource_service_type_label($serviceType)
                . '.'
            );
        }

        $services[$serviceType] = [
            'service_type' => $serviceType,
            'status' => $status,
            'fee_status' => $feeStatus,
            'fee_description' =>
                mb_substr(
                    trim(
                        (string) (
                            $row['fee_description']
                            ?? ''
                        )
                    ),
                    0,
                    255
                ),
            'access_notes' =>
                mb_substr(
                    trim(
                        (string) (
                            $row['access_notes']
                            ?? ''
                        )
                    ),
                    0,
                    4000
                ),
            'notes' =>
                mb_substr(
                    trim(
                        (string) (
                            $row['notes']
                            ?? ''
                        )
                    ),
                    0,
                    4000
                ),
        ];
    }

    if (!$services) {
        throw new InvalidArgumentException(
            'Select at least one Service for this Resource.'
        );
    }

    return $services;
}

function llama_resource_prepare_input(PDO $db, int $resourceId, array $input, int $pendingParentId = 0, bool $allowUnmappedLinkedCreate = false): array
{
    if (!admin_resources_tables_ready($db)) {
        throw new RuntimeException(
            'Resource tables are not installed yet.'
        );
    }

    $accessPolicy = null; // Omission preserves existing values on older submissions/imports.
    if (array_key_exists('access_policy', $input)) {
        if (!is_string($input['access_policy']) || !isset(llama_resource_access_options()[$input['access_policy']])) {
            throw new InvalidArgumentException('Choose a valid answer for who can use this Resource.');
        }
        $accessPolicy = $input['access_policy'];
        if ($accessPolicy !== 'unknown' && !llama_resource_access_ready($db)) {
            throw new InvalidArgumentException('Run the Resource accessibility database migration before saving this answer.');
        }
    }

    $rawParent = $input['parent_place_id'] ?? 0;
    if ($rawParent === '') $rawParent = 0;
    if ((!is_string($rawParent) && !is_int($rawParent))
        || filter_var($rawParent, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]) === false) {
        throw new InvalidArgumentException('Choose a valid Parent Place.');
    }
    $parentPlaceId = (int) $rawParent;
    if ($pendingParentId > 0 && ($resourceId > 0 || $parentPlaceId > 0)) {
        throw new InvalidArgumentException('A pending Parent Place is only valid for a new Resource submission.');
    }
    if ($resourceId > 0 && !array_key_exists('parent_place_id', $input)
        && llama_resource_parent_place_ready($db)) {
        $existing = $db->prepare('SELECT parent_place_id FROM resources WHERE id = ?');
        $existing->execute([$resourceId]);
        $parentPlaceId = (int) $existing->fetchColumn();
    }
    if ($parentPlaceId < 0) {
        throw new InvalidArgumentException('Choose a valid Parent Place.');
    }
    if ($parentPlaceId > 0) {
        if (!llama_resource_parent_place_ready($db)) {
            throw new RuntimeException('Install the Resource Parent Place database migration first.');
        }
        $parent = $db->prepare('SELECT id FROM places WHERE id = ?
            AND status NOT IN ("removed", "archived") LIMIT 1');
        $parent->execute([$parentPlaceId]);
        if (!$parent->fetchColumn()) {
            throw new InvalidArgumentException('Select an existing Parent Place for this Resource.');
        }
    }

    $name =
        mb_substr(
            trim(
                (string) (
                    $input['name']
                    ?? ''
                )
            ),
            0,
            160
        );

    if ($name === '') {
        throw new InvalidArgumentException(
            'Resource name is required.'
        );
    }

    $slug =
        llama_resource_slug(
            $name
        );

    if ($slug === '') {
        throw new InvalidArgumentException(
            'Resource name must produce a valid URL slug.'
        );
    }
    if ($parentPlaceId > 0) {
        $slug = 'facility-' . $parentPlaceId . '-' . $slug;
    }

    // Pending parents have a separate namespace. Published duplicate checks
    // run again against the real Parent Place during approval.
    if ($pendingParentId > 0) {
        $slug = 'pending-place-' . $pendingParentId . '-' . $slug;
    } else {
        $duplicateName =
            $db->prepare(
                'SELECT id
                 FROM resources
                 WHERE name = ?
                   AND id <> ?'
                 . (llama_resource_parent_place_ready($db)
                    ? ' AND COALESCE(parent_place_id, 0) = ?' : '')
                 . ' LIMIT 1'
            );
    
        $duplicateNameArgs = [$name, max(0, $resourceId)];
        if (llama_resource_parent_place_ready($db)) {
            $duplicateNameArgs[] = $parentPlaceId;
        }
        $duplicateName->execute($duplicateNameArgs);
    
        if ($duplicateName->fetchColumn()) {
            throw new InvalidArgumentException(
                'A Resource with that name already exists. Include the store or station number so every Resource name stays unique.'
            );
        }
    
        $duplicateSlug =
            $db->prepare(
                'SELECT id
                 FROM resources
                 WHERE slug = ?
                   AND id <> ?
                 LIMIT 1'
            );
    
        $duplicateSlug->execute([
            $slug,
            max(0, $resourceId),
        ]);
    
        if ($duplicateSlug->fetchColumn()) {
            throw new InvalidArgumentException(
                'That Resource name produces a URL already used by another Resource. Make the name more specific.'
            );
        }
    }

    $resourceType =
        trim(
            (string) (
                $input['resource_type']
                ?? ''
            )
        );

    if (
        !array_key_exists(
            $resourceType,
            llama_resource_types()
        )
    ) {
        throw new InvalidArgumentException(
            'Choose a valid Resource type.'
        );
    }

    $coordinates =
        trim(
            (string) (
                $input['coordinates']
                ?? ''
            )
        );

    $alreadyUnmapped = false;
    if ($coordinates === '' && $resourceId > 0) {
        $location = $db->prepare('SELECT latitude, longitude FROM resources WHERE id = ?');
        $location->execute([$resourceId]);
        $stored = $location->fetch(PDO::FETCH_ASSOC);
        $alreadyUnmapped = $stored && $stored['latitude'] === null && $stored['longitude'] === null;
    }
    if ($alreadyUnmapped || ($allowUnmappedLinkedCreate && $resourceId === 0 && $parentPlaceId > 0 && $coordinates === '')) {
        $latitude = $longitude = null;
    } else {
        $coordinateParts = array_map('trim', explode(',', $coordinates));
        if (count($coordinateParts) !== 2 || !llama_resource_coordinates_valid($coordinateParts[0] ?? null, $coordinateParts[1] ?? null)) {
            throw new InvalidArgumentException('Enter GPS coordinates as latitude, longitude.');
        }
        $latitude = round((float) $coordinateParts[0], 7);
        $longitude = round((float) $coordinateParts[1], 7);
    }

    $status =
        trim(
            (string) (
                $input['status']
                ?? 'unknown'
            )
        );

    if (
        !array_key_exists(
            $status,
            llama_resource_statuses()
        )
    ) {
        throw new InvalidArgumentException(
            'Choose a valid Resource status.'
        );
    }

    $countryCode =
        strtoupper(
            trim(
                (string) (
                    $input['country_code']
                    ?? ''
                )
            )
        );

    if (
        $countryCode !== ''
        && preg_match('/^[A-Z]{2}$/D', $countryCode) !== 1
    ) {
        throw new InvalidArgumentException(
            'Country code must be two letters, such as US.'
        );
    }

    $websiteUrl =
        admin_resource_clean_url(
            $input['website_url'] ?? '',
            'Website'
        );

    $sourceUrl =
        admin_resource_clean_url(
            $input['source_url'] ?? '',
            'Source URL'
        );

    $sourceUpdatedAt =
        admin_resource_datetime_value(
            $input['source_updated_at']
            ?? ''
        );

    $verifiedAt =
        admin_resource_datetime_value(
            $input['verified_at']
            ?? ''
        );

    $services =
        admin_resource_service_rows(
            $input
        );

    $markerServiceType =
        strtolower(
            trim(
                (string) (
                    $input['marker_service_type']
                    ?? ''
                )
            )
        );

    if (
        $markerServiceType !== ''
        && !array_key_exists(
            $markerServiceType,
            $services
        )
    ) {
        throw new InvalidArgumentException(
            'The map marker Service must be one of the Services enabled for this Resource.'
        );
    }

    $hoursMode =
        trim(
            (string) (
                $input['hours_mode']
                ?? ''
            )
        );

    if (
        !array_key_exists(
            $hoursMode,
            llama_resource_hours_modes()
        )
    ) {
        throw new InvalidArgumentException(
            'Choose a valid hours type.'
        );
    }

    $fixedOpenHour = null;
    $fixedCloseHour = null;
    $weeklyHours = [];

    $validateHour =
        static function (
            mixed $value,
            string $label
        ): int {
            if (
                !is_numeric($value)
                || (int) $value < 0
                || (int) $value > 23
                || (string) (int) $value !== trim((string) $value)
            ) {
                throw new InvalidArgumentException(
                    'Choose a valid time for ' . $label . '.'
                );
            }

            return (int) $value;
        };

    if ($hoursMode === 'fixed_hours') {
        $fixedOpenHour =
            $validateHour(
                $input['fixed_open_hour']
                ?? null,
                'opening time'
            );

        $fixedCloseHour =
            $validateHour(
                $input['fixed_close_hour']
                ?? null,
                'closing time'
            );
    }

    if ($hoursMode === 'varied_hours') {
        $submittedWeekly =
            is_array(
                $input['weekly_hours']
                ?? null
            )
                ? $input['weekly_hours']
                : [];

        foreach (
            llama_resource_weekdays()
            as $day => $dayLabel
        ) {
            $row =
                is_array(
                    $submittedWeekly[$day]
                    ?? null
                )
                    ? $submittedWeekly[$day]
                    : [];

            $weeklyHours[$day] = [
                'open_hour' =>
                    $validateHour(
                        $row['open_hour']
                        ?? null,
                        $dayLabel . ' opening time'
                    ),
                'close_hour' =>
                    $validateHour(
                        $row['close_hour']
                        ?? null,
                        $dayLabel . ' closing time'
                    ),
            ];
        }
    }

    $hoursText =
        llama_resource_hours_summary([
            'hours_mode' => $hoursMode,
            'fixed_open_hour' => $fixedOpenHour,
            'fixed_close_hour' => $fixedCloseHour,
            'hours_text' => '',
        ]);

    $fields = [
        'street_address' => 255,
        'city' => 120,
        'county' => 120,
        'state_region' => 120,
        'postal_code' => 32,
        'phone' => 64,
        'source_provider' => 160,
        'source_external_id' => 255,
    ];

    $clean = [];

    foreach ($fields as $key => $max) {
        $clean[$key] =
            mb_substr(
                trim(
                    (string) (
                        $input[$key]
                        ?? ''
                    )
                ),
                0,
                $max
            );
    }

    if ($parentPlaceId > 0 || $pendingParentId > 0) {
        // Facilities inherit their address/region from their Parent Place.
        foreach (['street_address', 'city', 'county', 'state_region', 'postal_code'] as $key) {
            $clean[$key] = '';
        }
        $countryCode = '';
    }

    $notes =
        mb_substr(
            trim(
                (string) (
                    $input['notes']
                    ?? ''
                )
            ),
            0,
            10000
        );

    return compact(
        'name', 'slug', 'resourceType', 'markerServiceType', 'latitude', 'longitude',
        'clean', 'countryCode', 'websiteUrl', 'hoursText', 'hoursMode', 'fixedOpenHour',
        'fixedCloseHour', 'status', 'notes', 'sourceUrl', 'sourceUpdatedAt', 'verifiedAt',
        'services', 'weeklyHours', 'parentPlaceId', 'accessPolicy'
    );
}

function admin_resource_save(
    PDO $db,
    int $actorUserId,
    int $resourceId,
    array $input,
    bool $allowUnmappedLinkedCreate = false
): int {
    extract(llama_resource_prepare_input($db, $resourceId, $input, 0, $allowUnmappedLinkedCreate), EXTR_SKIP);

    // Source provenance is not an editable Scout observation. In particular,
    // contribution forms may omit the Admin-only source fields.
    if ($resourceId > 0) {
        $origin = $db->prepare("SELECT source_provider,source_external_id,source_url,source_updated_at,verified_at
            FROM resources WHERE id=? AND source_provider='OpenStreetMap'");
        $origin->execute([$resourceId]);
        if ($baseline = $origin->fetch(PDO::FETCH_ASSOC)) {
            $clean['source_provider'] = $baseline['source_provider'];
            $clean['source_external_id'] = $baseline['source_external_id'];
            $sourceUrl = $baseline['source_url'];
            $sourceUpdatedAt = $baseline['source_updated_at'];
            if (!array_key_exists('verified_at',$input)) $verifiedAt = $baseline['verified_at'];
        }
    }

    $creating = $resourceId < 1;

    if (!$creating && !admin_resource_get($db, $resourceId)) {
        throw new InvalidArgumentException(
            'Resource not found.'
        );
    }

    $writeCounty = array_key_exists('county', $input) && llama_resource_has_county($db);
    if (!$writeCounty && $clean['county'] !== '') {
        throw new RuntimeException('Run the Resource county database migration before saving a county.');
    }

    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }

    try {
        // Record explicit changes made through the editor. This is optional
        // until the batch repair migration is installed.
        $manualBefore=null;
        if (!$creating && $actorUserId>0) {
            try {
                $manualRead=$db->prepare('SELECT street_address,city,county,state_region,postal_code,country_code,manual_address_fields FROM resources WHERE id=? FOR UPDATE');
                $manualRead->execute([$resourceId]);$manualBefore=$manualRead->fetch(PDO::FETCH_ASSOC)?:null;
            } catch (PDOException $e) {
                if ($e->getCode()!=='42S22') throw $e;
            }
        }
        if ($creating) {
            $stmt =
                $db->prepare(
                    'INSERT INTO resources (
                        resource_type,
                        marker_service_type,
                        name,
                        slug,
                        latitude,
                        longitude,
                        street_address,
                        city,
                        state_region,
                        postal_code,
                        country_code,
                        phone,
                        website_url,
                        hours_text,
                        hours_mode,
                        fixed_open_hour,
                        fixed_close_hour,
                        status,
                        notes,
                        source_provider,
                        source_external_id,
                        source_url,
                        source_updated_at,
                        verified_at,
                        created_by,
                        updated_by
                     ) VALUES (
                        ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                        ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                     )'
                );

            $stmt->execute([
                $resourceType,
                $markerServiceType !== ''
                    ? $markerServiceType
                    : null,
                $name,
                $slug,
                $latitude,
                $longitude,
                $clean['street_address'] ?: null,
                $clean['city'] ?: null,
                $clean['state_region'] ?: null,
                $clean['postal_code'] ?: null,
                $countryCode ?: null,
                $clean['phone'] ?: null,
                $websiteUrl,
                $hoursText,
                $hoursMode,
                $fixedOpenHour,
                $fixedCloseHour,
                $status,
                $notes ?: null,
                $clean['source_provider'] ?: null,
                $clean['source_external_id'] ?: null,
                $sourceUrl,
                $sourceUpdatedAt,
                $verifiedAt,
                $actorUserId > 0 ? $actorUserId : null,
                $actorUserId > 0 ? $actorUserId : null,
            ]);

            $resourceId =
                (int) $db->lastInsertId();

            if ($resourceId < 1) {
                throw new RuntimeException(
                    'Resource could not be created.'
                );
            }
        } else {
            $stmt =
                $db->prepare(
                    'UPDATE resources
                     SET resource_type = ?,
                         marker_service_type = ?,
                         name = ?,
                         slug = ?,
                         latitude = ?,
                         longitude = ?,
                         street_address = ?,
                         city = ?,
                         state_region = ?,
                         postal_code = ?,
                         country_code = ?,
                         phone = ?,
                         website_url = ?,
                         hours_text = ?,
                         hours_mode = ?,
                         fixed_open_hour = ?,
                         fixed_close_hour = ?,
                         status = ?,
                         notes = ?,
                         source_provider = ?,
                         source_external_id = ?,
                         source_url = ?,
                         source_updated_at = ?,
                         verified_at = ?,
                         updated_by = ?,
                         is_active = 1
                     WHERE id = ?'
                );

            $stmt->execute([
                $resourceType,
                $markerServiceType !== ''
                    ? $markerServiceType
                    : null,
                $name,
                $slug,
                $latitude,
                $longitude,
                $clean['street_address'] ?: null,
                $clean['city'] ?: null,
                $clean['state_region'] ?: null,
                $clean['postal_code'] ?: null,
                $countryCode ?: null,
                $clean['phone'] ?: null,
                $websiteUrl,
                $hoursText,
                $hoursMode,
                $fixedOpenHour,
                $fixedCloseHour,
                $status,
                $notes ?: null,
                $clean['source_provider'] ?: null,
                $clean['source_external_id'] ?: null,
                $sourceUrl,
                $sourceUpdatedAt,
                $verifiedAt,
                $actorUserId > 0 ? $actorUserId : null,
                $resourceId,
            ]);
        }

        // Resources stay writable before the optional Facility migration is run.
        if (llama_resource_parent_place_ready($db)) {
            $parentWrite = $db->prepare('UPDATE resources SET parent_place_id = ? WHERE id = ?');
            $parentWrite->execute([$parentPlaceId ?: null, $resourceId]);
        }

        if ($accessPolicy !== null && llama_resource_access_ready($db)) {
            $accessWrite = $db->prepare('UPDATE resources SET access_policy = ? WHERE id = ?');
            $accessWrite->execute([$accessPolicy, $resourceId]);
        }

        // An Experience section submits its explicit presence flag even when
        // all answers are blank. Legacy importers without this field preserve
        // existing observations instead of silently clearing them.
        if (array_key_exists('experience_present', $input) || array_key_exists('experience', $input)) {
            $cleanExperience = llama_resource_experience_clean(
                $input['experience'] ?? [], array_keys($services)
            );
            if (!llama_resource_experience_ready($db) && $cleanExperience !== []) {
                throw new InvalidArgumentException(
                    'The Experience database migration has not been run yet.'
                );
            }
            if (llama_resource_experience_ready($db)) {
                $experienceSave = $db->prepare(
                    'UPDATE resources SET experience_json = ? WHERE id = ?'
                );
                $experienceSave->execute([
                    json_encode($cleanExperience, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    $resourceId,
                ]);
            }
        }

        if ($writeCounty) {
            $county = $db->prepare('UPDATE resources SET county = ? WHERE id = ?');
            $county->execute([$clean['county'] ?: null, $resourceId]);
        }

        $disable =
            $db->prepare(
                'UPDATE resource_services
                 SET is_active = 0
                 WHERE resource_id = ?'
            );

        $disable->execute([
            $resourceId,
        ]);

        $upsert =
            $db->prepare(
                'INSERT INTO resource_services (
                    resource_id,
                    service_type,
                    status,
                    fee_status,
                    fee_description,
                    access_notes,
                    notes,
                    sort_order,
                    is_active
                 ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, 1
                 )
                 ON DUPLICATE KEY UPDATE
                    status = VALUES(status),
                    fee_status = VALUES(fee_status),
                    fee_description = VALUES(fee_description),
                    access_notes = VALUES(access_notes),
                    notes = VALUES(notes),
                    sort_order = VALUES(sort_order),
                    is_active = 1'
            );

        $sortOrder = 0;

        foreach ($services as $service) {
            $upsert->execute([
                $resourceId,
                $service['service_type'],
                $service['status'],
                $service['fee_status'],
                $service['fee_description'] ?: null,
                $service['access_notes'] ?: null,
                $service['notes'] ?: null,
                $sortOrder++,
            ]);
        }

        $deleteWeekly =
            $db->prepare(
                'DELETE FROM resource_weekly_hours
                 WHERE resource_id = ?'
            );

        $deleteWeekly->execute([
            $resourceId,
        ]);

        if ($hoursMode === 'varied_hours') {
            $insertWeekly =
                $db->prepare(
                    'INSERT INTO resource_weekly_hours (
                        resource_id,
                        day_of_week,
                        open_hour,
                        close_hour
                     ) VALUES (?, ?, ?, ?)'
                );

            foreach ($weeklyHours as $day => $row) {
                $insertWeekly->execute([
                    $resourceId,
                    $day,
                    $row['open_hour'],
                    $row['close_hour'],
                ]);
            }
        }

        if ($manualBefore!==null) {
            $manualRead->execute([$resourceId]);$manualAfter=$manualRead->fetch(PDO::FETCH_ASSOC);
            $fields=['street_address','city','county','state_region','postal_code','country_code'];
            $locked=json_decode((string)$manualBefore['manual_address_fields'],true);
            $locked=is_array($locked)?array_intersect($locked,$fields):[];
            foreach ($fields as $field) {
                if (array_key_exists($field,$input) && trim((string)$manualBefore[$field])!==trim((string)$manualAfter[$field])) $locked[]=$field;
            }
            $db->prepare('UPDATE resources SET manual_address_fields=? WHERE id=?')->execute([json_encode(array_values(array_unique($locked)),JSON_THROW_ON_ERROR),$resourceId]);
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

    return $resourceId;
}

/**
 * Change ownership of an existing Resource without copying or deleting it.
 * Keep immutable report history; the public URL retains its canonical
 * ownership-specific slug format. A stale relationship request must fail.
 */
function admin_resource_set_parent(PDO $db, int $actorUserId, int $resourceId, int $parentPlaceId, ?int $expectedParentId = null): void
{
    if ($resourceId < 1 || $parentPlaceId < 0 || !llama_resource_parent_place_ready($db)) {
        throw new InvalidArgumentException('Select an existing Resource and a valid Parent Place.');
    }
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT id, name, parent_place_id, is_active FROM resources WHERE id = ? FOR UPDATE');
        $stmt->execute([$resourceId]);
        $resource = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$resource || !(int) $resource['is_active']) {
            throw new InvalidArgumentException('Only an active Resource can change its Parent Place.');
        }
        $currentParent = (int) $resource['parent_place_id'];
        if ($expectedParentId !== null && $expectedParentId !== $currentParent) {
            throw new InvalidArgumentException('The Parent Place changed. Reload this Resource and try again.');
        }
        if ($currentParent === $parentPlaceId) {
            $db->commit();
            return;
        }
        if ($parentPlaceId > 0) {
            $parent = $db->prepare('SELECT id FROM places WHERE id = ? AND status IN ("active", "featured", "unlisted") FOR UPDATE');
            $parent->execute([$parentPlaceId]);
            if (!$parent->fetchColumn()) {
                throw new InvalidArgumentException('Choose an active, featured or unlisted Parent Place.');
            }
        }
        $nameSlug = llama_resource_slug((string) $resource['name']);
        $slug = $parentPlaceId > 0 ? 'facility-' . $parentPlaceId . '-' . $nameSlug : $nameSlug;
        if ($nameSlug === '' || strlen($slug) > 190) {
            throw new InvalidArgumentException('Choose a valid shorter Resource name before changing its Parent Place.');
        }
        $duplicate = $db->prepare('SELECT id FROM resources WHERE id <> ? AND
            (slug = ? OR (COALESCE(parent_place_id, 0) = ? AND name = ?)) LIMIT 1');
        $duplicate->execute([$resourceId, $slug, $parentPlaceId, $resource['name']]);
        if ($duplicate->fetchColumn()) {
            throw new InvalidArgumentException('A matching Resource already exists in the destination. Review it before changing ownership.');
        }
        $update = $db->prepare('UPDATE resources SET parent_place_id = ?, slug = ?, updated_by = ? WHERE id = ?');
        $update->execute([$parentPlaceId ?: null, $slug, $actorUserId > 0 ? $actorUserId : null, $resourceId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

// Compatibility with existing conversion callers and older open Admin tabs.
function admin_resource_convert_to_facility(PDO $db, int $actorUserId, int $resourceId, int $parentPlaceId): void
{
    if ($parentPlaceId < 1) {
        throw new InvalidArgumentException('Select a Parent Place.');
    }
    admin_resource_set_parent($db, $actorUserId, $resourceId, $parentPlaceId, 0);
}

function admin_resource_restore(PDO $db, int $actorUserId, int $resourceId): void
{
    $db->beginTransaction();
    try {
        $hasParent = llama_resource_parent_place_ready($db);
        $read = $db->prepare('SELECT is_active, ' . ($hasParent ? 'parent_place_id' : 'NULL AS parent_place_id') . ' FROM resources WHERE id = ? FOR UPDATE');
        $read->execute([$resourceId]);
        $resource = $read->fetch(PDO::FETCH_ASSOC);
        if (!$resource || (int) $resource['is_active'] !== 0) {
            throw new InvalidArgumentException('Archived Resource not found.');
        }
        if ((int) $resource['parent_place_id'] > 0) {
            $parent = $db->prepare('SELECT id FROM places WHERE id = ? AND status IN ("active", "featured", "unlisted") FOR UPDATE');
            $parent->execute([(int) $resource['parent_place_id']]);
            if (!$parent->fetchColumn()) {
                throw new InvalidArgumentException('Restore the Parent Place before restoring this Resource.');
            }
        }
        $stmt = $db->prepare('UPDATE resources SET is_active = 1, updated_by = ? WHERE id = ? AND is_active = 0');
        $stmt->execute([$actorUserId > 0 ? $actorUserId : null, $resourceId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function admin_resource_deactivate(
    PDO $db,
    int $actorUserId,
    int $resourceId,
    ?int $expectedParentId = null
): void {
    if ($resourceId < 1 || !admin_resource_get($db, $resourceId)) {
        throw new InvalidArgumentException(
            'Resource not found.'
        );
    }

    $db->beginTransaction();

    try {
        if ($expectedParentId !== null) {
            if (!llama_resource_parent_place_ready($db)) throw new InvalidArgumentException('Resource ownership is unavailable.');
            $read=$db->prepare('SELECT parent_place_id,is_active FROM resources WHERE id=? FOR UPDATE');
            $read->execute([$resourceId]);
            $row=$read->fetch(PDO::FETCH_ASSOC);
            if (!$row || !(int)$row['is_active'] || (int)$row['parent_place_id']!==$expectedParentId) {
                throw new InvalidArgumentException('The Resource changed. Reload the map before archiving it.');
            }
        }
        $stmt =
            $db->prepare(
                'UPDATE resources
                 SET is_active = 0,
                     updated_by = ?
                 WHERE id = ?'
            );

        $stmt->execute([
            $actorUserId > 0 ? $actorUserId : null,
            $resourceId,
        ]);

        /*
         * Preserve the Resource's Service configuration. Public readers already
         * exclude an inactive Resource, and keeping Service state intact makes
         * later reactivation deterministic.
         */
        $db->commit();

    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $exception;
    }
}


/**
 * Commit photos staged by the same UI component used on Place and Site.
 *
 * The Resource editor owns the transaction. Files committed before a failed
 * database write are returned for cleanup after the caller rolls back.
 */
function admin_resource_attach_staged_photos(
    PDO $db,
    int $actorUserId,
    int $resourceId,
    string $stageToken,
    array $photos,
    array &$committedForCleanup
): int {
    if (!$photos) {
        return 0;
    }
    if (!$db->inTransaction()) {
        throw new RuntimeException('Resource photo attachment requires a transaction.');
    }
    if ($stageToken === '') {
        throw new InvalidArgumentException('The Resource photo session is missing. Upload the photos again.');
    }
    if (!admin_resource_get($db, $resourceId)) {
        throw new InvalidArgumentException('This Resource does not exist.');
    }

    $committed = llama_photo_commit_stage(
        'admin-resource',
        $actorUserId,
        $stageToken,
        $photos,
        '/uploads/resources/' . $resourceId
    );
    $committedForCleanup = $committed;

    foreach ($committed as $photo) {
        llama_resource_image_insert(
            $db,
            $resourceId,
            (string) $photo['path'],
            trim((string) ($photo['alt'] ?? '')) ?: null,
            $actorUserId,
            true
        );
    }

    if (count($committed) !== count($photos)) {
        throw new RuntimeException('Not every Resource photo was attached.');
    }

    return count($committed);
}

function admin_resource_add_photos(
    PDO $db,
    int $actorUserId,
    int $resourceId,
    array $files
): int {
    $resource =
        admin_resource_get(
            $db,
            $resourceId
        );

    if (!$resource) {
        throw new InvalidArgumentException(
            'Resource not found.'
        );
    }


    $saved =
        llama_store_uploaded_photos(
            $files,
            $actorUserId,
            'resources',
            PHP_INT_MAX
        );

    $inserted = 0;

    try {
        foreach ($saved as $photo) {
            $path =
                trim(
                    (string) (
                        $photo['url']
                        ?? $photo['path']
                        ?? ''
                    )
                );

            if ($path === '') {
                continue;
            }

            llama_resource_image_insert(
                $db,
                $resourceId,
                $path,
                (string) (
                    $resource['name']
                    ?? 'Resource'
                ),
                $actorUserId,
                true
            );

            $inserted++;
        }

        if ($saved && $inserted < 1) {
            throw new RuntimeException(
                'The Resource photo was processed but could not be attached.'
            );
        }
    } catch (Throwable $exception) {
        foreach ($saved as $photo) {
            $path =
                trim(
                    (string) (
                        $photo['url']
                        ?? $photo['path']
                        ?? ''
                    )
                );

            if ($path !== '') {
                llama_delete_managed_photo(
                    $path,
                    $actorUserId,
                    'resources'
                );
            }
        }

        throw $exception;
    }

    return $inserted;
}

/**
 * Apply checked removals, captions and photo order inside the same
 * transaction as the Resource save. Image IDs are checked against this
 * Resource, so Place/Site/other Resource galleries cannot be changed.
 *
 * @return list<string> paths eligible for post-commit cleanup
 */
function admin_resource_apply_gallery_edits(
    PDO $db,
    int $resourceId,
    int $actorUserId,
    string $raw,
    mixed $selectedRemovals
): array {
    if (!$db->inTransaction()) {
        throw new RuntimeException('Resource photo editing requires a transaction.');
    }
    if (!is_array($selectedRemovals)) {
        throw new InvalidArgumentException('Invalid Resource photo removal selection.');
    }
    if ($raw === '' && $selectedRemovals === []) {
        return [];
    }

    $existing = llama_resource_images($db, $resourceId);
    $byId = [];
    foreach ($existing as $row) {
        $byId[(int) $row['id']] = $row;
    }
    $removed = [];
    foreach ($selectedRemovals as $idValue) {
        if ((!is_int($idValue) && !is_string($idValue))
            || !ctype_digit((string) $idValue) || (int) $idValue < 1
            || !isset($byId[(int) $idValue])) {
            throw new InvalidArgumentException('This Resource photo does not belong to this Resource.');
        }
        $removed[(int) $idValue] = true;
    }

    $remaining = array_values(array_filter(
        $existing,
        static fn (array $row): bool => !isset($removed[(int) $row['id']])
    ));
    $items = llama_photo_gallery_validate_snapshot(
        $raw,
        'resource:resource:' . $resourceId,
        $remaining
    );
    if ($items === null) {
        $items = array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'alt' => (string) ($row['alt_text'] ?? ''),
            ],
            $remaining
        );
    }

    // Validate before deleting anything, including the Resource's identity
    // and every survivor ID. Any exception rolls back the outer transaction.
    $delete = $db->prepare(
        'DELETE FROM resource_images WHERE id = ? AND resource_id = ?'
    );
    $removedPaths = [];
    foreach (array_keys($removed) as $imageId) {
        $delete->execute([$imageId, $resourceId]);
        if ($delete->rowCount() !== 1) {
            throw new RuntimeException('Could not remove the selected Resource photo.');
        }
        $removedPaths[] = (string) ($byId[$imageId]['src'] ?? '');
    }

    $update = $db->prepare(
        'UPDATE resource_images
         SET sort_order = ?, is_featured = ?, alt_text = ?
         WHERE id = ? AND resource_id = ?'
    );
    foreach ($items as $index => $item) {
        $update->execute([
            $index,
            $index === 0 ? 1 : 0,
            $item['alt'] !== '' ? $item['alt'] : null,
            $item['id'],
            $resourceId,
        ]);
    }

    admin_users_audit(
        $db, $actorUserId, null, 'resource.photo_gallery_updated',
        'Updated Resource photo order, hero, captions or removals.',
        ['resource_id' => $resourceId, 'photo_ids' => array_column($items, 'id'),
            'removed_photo_ids' => array_keys($removed)]
    );
    return $removedPaths;
}

function admin_resource_delete_photo(
    PDO $db,
    int $resourceId,
    int $imageId
): void {
    $image =
        llama_resource_image(
            $db,
            $resourceId,
            $imageId
        );

    if (!$image) {
        throw new InvalidArgumentException(
            'Resource photo not found.'
        );
    }

    $path =
        trim(
            (string) (
                $image['src']
                ?? ''
            )
        );

    $uploadedBy =
        (int) (
            $image['uploaded_by']
            ?? 0
        );

    $delete =
        $db->prepare(
            'DELETE FROM resource_images
             WHERE id = ?
               AND resource_id = ?'
        );

    $delete->execute([
        $imageId,
        $resourceId,
    ]);

    $remaining =
        llama_resource_images(
            $db,
            $resourceId
        );

    if ($remaining) {
        llama_resource_images_reorder(
            $db,
            $resourceId,
            array_map(
                static fn (array $row): int =>
                    (int) $row['id'],
                $remaining
            )
        );
    }

    if ($path !== '' && $uploadedBy > 0) {
        llama_delete_managed_photo(
            $path,
            $uploadedBy,
            'resources'
        );
    }
}

function admin_resource_make_hero(
    PDO $db,
    int $resourceId,
    int $imageId
): void {
    $images =
        llama_resource_images(
            $db,
            $resourceId
        );

    $ids =
        array_values(
            array_map(
                static fn (array $image): int =>
                    (int) ($image['id'] ?? 0),
                $images
            )
        );

    $position =
        array_search(
            $imageId,
            $ids,
            true
        );

    if ($position === false) {
        throw new InvalidArgumentException(
            'Resource photo not found.'
        );
    }

    unset($ids[$position]);

    array_unshift(
        $ids,
        $imageId
    );

    llama_resource_images_reorder(
        $db,
        $resourceId,
        array_values($ids)
    );
}
