<?php

declare(strict_types=1);

require_once __DIR__ . '/resource-media.php';
require_once __DIR__ . '/resource-experience.php';

/**
 * V3 standalone Resource model.
 *
 * A Resource is its own map entity. It does not require a Place, Area, or Site
 * parent. A Resource can provide one or more services.
 */

function llama_resource_slug(string $name): string
{
    $slug =
        strtolower(
            trim(
                preg_replace(
                    '/[^a-z0-9]+/i',
                    '-',
                    $name
                )
                ?? ''
            )
        );

    return trim(
        mb_substr($slug, 0, 190),
        '-'
    );
}

function llama_resource_hours_modes(): array
{
    return [
        'unknown' => 'Unknown',
        '24_hours' => '24 Hours',
        'fixed_hours' => 'Fixed Hours',
        'varied_hours' => 'Varied Hours',
    ];
}

function llama_resource_weekdays(): array
{
    return [
        0 => 'Sunday',
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
    ];
}

function llama_resource_hour_options(): array
{
    $options = [];

    for ($hour = 0; $hour <= 23; $hour++) {
        $displayHour = $hour % 12;

        if ($displayHour === 0) {
            $displayHour = 12;
        }

        $options[$hour] =
            $displayHour
            . ' '
            . ($hour < 12 ? 'AM' : 'PM');
    }

    return $options;
}

function llama_resource_hour_label(mixed $hour): string
{
    if (!is_numeric($hour)) {
        return '';
    }

    $hour = (int) $hour;

    return llama_resource_hour_options()[$hour]
        ?? '';
}

function llama_resource_weekly_hours(
    PDO $db,
    int $resourceId
): array {
    if ($resourceId < 1) {
        return [];
    }

    $stmt = $db->prepare(
        'SELECT
            day_of_week,
            open_hour,
            close_hour
         FROM resource_weekly_hours
         WHERE resource_id = ?
         ORDER BY day_of_week ASC'
    );

    $stmt->execute([$resourceId]);

    $rows =
        $stmt->fetchAll(PDO::FETCH_ASSOC)
        ?: [];

    $hours = [];

    foreach ($rows as $row) {
        $day =
            (int) (
                $row['day_of_week']
                ?? -1
            );

        if (!array_key_exists(
            $day,
            llama_resource_weekdays()
        )) {
            continue;
        }

        $hours[$day] = [
            'open_hour' =>
                (int) (
                    $row['open_hour']
                    ?? 0
                ),
            'close_hour' =>
                (int) (
                    $row['close_hour']
                    ?? 0
                ),
        ];
    }

    return $hours;
}

function llama_resource_hours_summary(
    array $resource
): string {
    $mode =
        trim(
            (string) (
                $resource['hours_mode']
                ?? ''
            )
        );

    if ($mode === '24_hours') {
        return '24 Hours';
    }

    if ($mode === 'fixed_hours') {
        $open =
            llama_resource_hour_label(
                $resource['fixed_open_hour']
                ?? null
            );

        $close =
            llama_resource_hour_label(
                $resource['fixed_close_hour']
                ?? null
            );

        if ($open !== '' && $close !== '') {
            return $open . ' - ' . $close;
        }

        return 'Fixed Hours';
    }

    if ($mode === 'varied_hours') {
        return 'Varied Hours';
    }

    return trim(
        (string) (
            $resource['hours_text']
            ?? ''
        )
    );
}

function llama_resource_types(): array
{
    return [
        'camp_host' => 'Camp Host',
        'convenience_store' => 'Convenience store',
        'water_station' => 'Water station',
        'dump_station' => 'Dump station',
        'restroom_facility' => 'Restroom facility',
        'shower_facility' => 'Shower facility',
        'laundry' => 'Laundry',
        'pool' => 'Swimming pool',
        'propane_fill' => 'Propane fill',
        'ev_charging' => 'EV charging',
        'fuel_station' => 'Fuel station',
        'waste_disposal' => 'Waste disposal',
        'other' => 'Other resource',
    ];
}

function llama_resource_service_types(): array
{
    return [
        'potable_water' => 'Potable water',
        'water_fill' => 'Water fill',
        'bottle_refill' => 'Bottle refill',
        'dump_station' => 'Dump station',
        'toilet' => 'Toilet',
        'shower' => 'Shower',
        'trash' => 'Trash',
        'recycling' => 'Recycling',
        'ev_charging' => 'EV charging',
        'propane' => 'Propane',
        'camp_host' => 'Camp Host / Information',
        'firewood' => 'Firewood',
        'laundry' => 'Laundry',
        'pool' => 'Swimming pool',
        'fuel' => 'Fuel',
        'air' => 'Air',
        'ice' => 'Ice',
        'groceries' => 'Groceries',
        'other' => 'Other service',
    ];
}

function llama_resource_statuses(): array
{
    return [
        'unknown' => 'Unknown',
        'available' => 'Available',
        'temporarily_unavailable' => 'Temporarily unavailable',
        'seasonal' => 'Seasonal',
        'closed' => 'Closed',
    ];
}

function llama_resource_access_options(): array
{
    return [
        'public' => 'Open to the public',
        'registered_guests' => 'Registered guests only',
        'customers' => 'Customers only',
        'members' => 'Members only',
        'restricted' => 'Restricted or private',
        'unknown' => 'Unknown',
    ];
}

function llama_resource_access_label(mixed $value): string
{
    return llama_resource_access_options()[is_string($value) ? $value : 'unknown'] ?? 'Unknown';
}

function llama_resource_access_ready(PDO $db): bool
{
    try {
        return $db->query('SELECT access_policy FROM resources LIMIT 0') !== false;
    } catch (PDOException $exception) {
        if ($exception->getCode() === '42S22'
            || str_contains(strtolower($exception->getMessage()), 'no such column')) {
            return false;
        }
        throw $exception;
    }
}

function llama_resource_fee_statuses(): array
{
    return [
        'unknown' => 'Unknown',
        'free' => 'Free',
        'paid' => 'Paid',
        'varies' => 'Varies',
    ];
}

function llama_resource_type_label(?string $value): string
{
    $key = strtolower(trim((string) $value));

    return llama_resource_types()[$key]
        ?? trim((string) $value);
}

function llama_resource_service_type_label(?string $value): string
{
    $key = strtolower(trim((string) $value));

    return llama_resource_service_types()[$key]
        ?? trim((string) $value);
}

function llama_resource_coordinates_valid(
    mixed $latitude,
    mixed $longitude
): bool {
    if (!is_numeric($latitude) || !is_numeric($longitude)) {
        return false;
    }

    $latitude = (float) $latitude;
    $longitude = (float) $longitude;

    return $latitude >= -90
        && $latitude <= 90
        && $longitude >= -180
        && $longitude <= 180
        && ($latitude !== 0.0 || $longitude !== 0.0);
}

function llama_resource_services(
    PDO $db,
    int $resourceId,
    bool $activeOnly = true,
    ?int $onlyParentPlaceId = null
): array {
    if ($resourceId < 1) {
        return [];
    }

    $sql =
        'SELECT
            id,
            resource_id,
            service_type,
            status,
            fee_status,
            fee_description,
            access_notes,
            notes,
            sort_order,
            is_active,
            created_at,
            updated_at
         FROM resource_services
         WHERE resource_id = ?';

    if ($activeOnly) {
        $sql .= ' AND is_active = 1';
    }

    $sql .=
        ' ORDER BY
            sort_order ASC,
            service_type ASC,
            id ASC';

    $stmt = $db->prepare($sql);
    $stmt->execute([$resourceId]);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    foreach ($rows as &$row) {
        $row['service_type'] =
            strtolower(
                trim(
                    (string) (
                        $row['service_type']
                        ?? ''
                    )
                )
            );

        $row['service_type_label'] =
            llama_resource_service_type_label(
                $row['service_type']
            );
    }

    unset($row);

    return $rows;
}

function llama_resource_has_county(PDO $db): bool
{
    try {
        return $db->query('SELECT county FROM resources LIMIT 0') !== false;
    } catch (PDOException $exception) {
        if ($exception->getCode() === '42S22' || str_contains($exception->getMessage(), 'no such column: county')) {
            return false;
        }
        throw $exception;
    }
}

function llama_resource_parent_place_ready(PDO $db): bool
{
    try {
        $db->query('SELECT parent_place_id FROM resources LIMIT 0');
        return true;
    } catch (PDOException $exception) {
        if ($exception->getCode() === '42S22'
            || str_contains(strtolower($exception->getMessage()), 'unknown column')
            || str_contains(strtolower($exception->getMessage()), 'no such column')) {
            return false;
        }
        throw $exception;
    }
}

/** Published Experience storage is optional until the migration is installed. */
function llama_resource_experience_ready(PDO $db): bool
{
    try {
        $db->query('SELECT experience_json FROM resources LIMIT 0');
        return true;
    } catch (PDOException $exception) {
        if ($exception->getCode() === '42S22'
            || str_contains(strtolower($exception->getMessage()), 'unknown column')
            || str_contains(strtolower($exception->getMessage()), 'no such column')) {
            return false;
        }
        throw $exception;
    }
}

/** Approved Facilities reuse the Resource details, services, hours and photos. */
function llama_place_facilities(PDO $db, int $placeId): array
{
    if ($placeId < 1 || !llama_resource_parent_place_ready($db)) {
        return [];
    }
    return llama_resources($db, null, true, $placeId);
}

function llama_resources(
    PDO $db,
    ?int $onlyResourceId = null,
    bool $activeOnly = true,
    ?int $onlyParentPlaceId = null
): array {
    if ($onlyResourceId !== null && $onlyResourceId < 1) {
        return [];
    }

    $parentReady = llama_resource_parent_place_ready($db);
    $experienceReady = llama_resource_experience_ready($db);
    $sql =
        'SELECT
            id,
            ' . ($parentReady ? 'parent_place_id' : 'NULL AS parent_place_id') . ',
            resource_type,
            marker_service_type,
            name,
            slug,
            latitude,
            longitude,
            street_address,
            city,
            ' . (llama_resource_has_county($db) ? 'county' : 'NULL AS county') . ',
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
            ' . (llama_resource_access_ready($db) ? 'access_policy' : "'unknown' AS access_policy") . ',
            notes,
            ' . ($experienceReady ? 'experience_json' : 'NULL AS experience_json') . ',
            source_provider,
            source_external_id,
            source_url,
            source_updated_at,
            verified_at,
            created_by,
            updated_by,
            is_active,
            created_at,
            updated_at
         FROM resources
         WHERE 1 = 1';

    $args = [];

    if ($activeOnly) {
        $sql .= ' AND is_active = 1';
    }

    // Standalone Resource discovery must never expose Place-owned Facilities.
    if ($parentReady && $onlyResourceId === null) {
        if ($onlyParentPlaceId !== null && $onlyParentPlaceId > 0) {
            $sql .= ' AND parent_place_id = ?';
            $args[] = $onlyParentPlaceId;
        } else {
            $sql .= ' AND parent_place_id IS NULL';
        }
    }

    if ($onlyResourceId !== null) {
        $sql .= ' AND id = ?';
        $args[] = $onlyResourceId;
    }

    $sql .=
        ' ORDER BY
            name ASC,
            id ASC';

    $stmt = $db->prepare($sql);
    $stmt->execute($args);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    foreach ($rows as &$row) {
        $decodedExperience = json_decode((string) ($row['experience_json'] ?? 'null'), true);
        $row['experience'] = is_array($decodedExperience) ? $decodedExperience : [];
        unset($row['experience_json']);
        $row['resource_type'] =
            strtolower(
                trim(
                    (string) (
                        $row['resource_type']
                        ?? ''
                    )
                )
            );

        $row['resource_type_label'] =
            llama_resource_type_label(
                $row['resource_type']
            );

        $row['slug'] =
            trim(
                (string) (
                    $row['slug']
                    ?? ''
                )
            );

        $row['has_coordinates'] =
            llama_resource_coordinates_valid(
                $row['latitude'] ?? null,
                $row['longitude'] ?? null
            );

        if ($row['has_coordinates']) {
            $row['latitude'] = (float) $row['latitude'];
            $row['longitude'] = (float) $row['longitude'];
        } else {
            $row['latitude'] = null;
            $row['longitude'] = null;
        }

        $resourceId =
            (int) ($row['id'] ?? 0);

        $row['services'] =
            llama_resource_services(
                $db,
                $resourceId,
                $activeOnly
            );

        $row['marker_service_type'] =
            strtolower(
                trim(
                    (string) (
                        $row['marker_service_type']
                        ?? ''
                    )
                )
            );

        $activeServiceTypes =
            array_values(
                array_filter(
                    array_map(
                        static fn (array $service): string =>
                            (string) (
                                $service['service_type']
                                ?? ''
                            ),
                        $row['services']
                    )
                )
            );

        $row['marker_service_effective_type'] =
            in_array(
                $row['marker_service_type'],
                $activeServiceTypes,
                true
            )
                ? $row['marker_service_type']
                : (
                    $activeServiceTypes[0]
                    ?? 'other'
                );

        $row['marker_service_label'] =
            llama_resource_service_type_label(
                $row['marker_service_effective_type']
            );

        $row['weekly_hours'] =
            llama_resource_weekly_hours(
                $db,
                $resourceId
            );

        $row['hours_text'] =
            llama_resource_hours_summary(
                $row
            );

        $row['images'] =
            llama_resource_images(
                $db,
                $resourceId
            );

        $row['featured_image'] =
            $row['images'][0]
            ?? [];
    }

    unset($row);

    return $rows;
}

function llama_resource_by_slug(
    PDO $db,
    string $slug
): array {
    $slug = trim($slug);

    if ($slug === '') {
        return [];
    }

    $stmt = $db->prepare(
        'SELECT id
         FROM resources
         WHERE slug = ?
           AND is_active = 1
         LIMIT 1'
    );

    $stmt->execute([$slug]);

    $resourceId =
        (int) (
            $stmt->fetchColumn()
            ?: 0
        );

    return $resourceId > 0
        ? llama_resource(
            $db,
            $resourceId
        )
        : [];
}

function llama_resource(
    PDO $db,
    int $resourceId
): array {
    $rows =
        llama_resources(
            $db,
            $resourceId,
            true
        );

    return $rows[0] ?? [];
}

/**
 * Public Resource projection.
 *
 * Resource identity and practical services are intended to be independently
 * discoverable on the map. Internal ownership/source identifiers stay private.
 */
function llama_resource_public_view(array $resource): array
{
    $services = [];

    foreach ((array) ($resource['services'] ?? []) as $service) {
        if (!is_array($service)) {
            continue;
        }

        $services[] = [
            'service_type' =>
                (string) (
                    $service['service_type']
                    ?? ''
                ),
            'service_type_label' =>
                (string) (
                    $service['service_type_label']
                    ?? ''
                ),
            'status' =>
                (string) (
                    $service['status']
                    ?? 'unknown'
                ),
            'fee_status' =>
                (string) (
                    $service['fee_status']
                    ?? 'unknown'
                ),
            'fee_description' =>
                trim(
                    (string) (
                        $service['fee_description']
                        ?? ''
                    )
                ),
            'access_notes' =>
                trim(
                    (string) (
                        $service['access_notes']
                        ?? ''
                    )
                ),
            'notes' =>
                trim(
                    (string) (
                        $service['notes']
                        ?? ''
                    )
                ),
        ];
    }

    return [
        'id' =>
            (int) (
                $resource['id']
                ?? 0
            ),
        'resource_type' =>
            (string) (
                $resource['resource_type']
                ?? ''
            ),
        'resource_type_label' =>
            (string) (
                $resource['resource_type_label']
                ?? ''
            ),
        'marker_service_type' =>
            (string) (
                $resource['marker_service_effective_type']
                ?? $resource['marker_service_type']
                ?? 'other'
            ),
        'marker_service_label' =>
            (string) (
                $resource['marker_service_label']
                ?? ''
            ),
        'name' =>
            trim(
                (string) (
                    $resource['name']
                    ?? ''
                )
            ),
        'slug' =>
            trim(
                (string) (
                    $resource['slug']
                    ?? ''
                )
            ),
        'latitude' =>
            !empty($resource['has_coordinates'])
                ? (float) $resource['latitude']
                : null,
        'longitude' =>
            !empty($resource['has_coordinates'])
                ? (float) $resource['longitude']
                : null,
        'has_coordinates' =>
            !empty($resource['has_coordinates']),
        'street_address' =>
            trim(
                (string) (
                    $resource['street_address']
                    ?? ''
                )
            ),
        'city' =>
            trim(
                (string) (
                    $resource['city']
                    ?? ''
                )
            ),
        'county' => trim((string) ($resource['county'] ?? '')),

        'state_region' =>
            trim(
                (string) (
                    $resource['state_region']
                    ?? ''
                )
            ),
        'postal_code' =>
            trim(
                (string) (
                    $resource['postal_code']
                    ?? ''
                )
            ),
        'country_code' =>
            strtoupper(
                trim(
                    (string) (
                        $resource['country_code']
                        ?? ''
                    )
                )
            ),
        'phone' =>
            trim(
                (string) (
                    $resource['phone']
                    ?? ''
                )
            ),
        'website_url' =>
            trim(
                (string) (
                    $resource['website_url']
                    ?? ''
                )
            ),
        'hours_text' =>
            trim(
                (string) (
                    $resource['hours_text']
                    ?? ''
                )
            ),
        'hours_mode' =>
            trim(
                (string) (
                    $resource['hours_mode']
                    ?? ''
                )
            ),
        'fixed_open_hour' =>
            isset($resource['fixed_open_hour'])
                ? (int) $resource['fixed_open_hour']
                : null,
        'fixed_close_hour' =>
            isset($resource['fixed_close_hour'])
                ? (int) $resource['fixed_close_hour']
                : null,
        'weekly_hours' =>
            (array) (
                $resource['weekly_hours']
                ?? []
            ),
        'status' =>
            (string) (
                $resource['status']
                ?? 'unknown'
            ),
        'access_policy' => array_key_exists((string) ($resource['access_policy'] ?? ''), llama_resource_access_options())
            ? (string) $resource['access_policy'] : 'unknown',
        'notes' =>
            trim(
                (string) (
                    $resource['notes']
                    ?? ''
                )
            ),
        'source_provider' =>
            trim(
                (string) (
                    $resource['source_provider']
                    ?? ''
                )
            ),
        'source_updated_at' =>
            $resource['source_updated_at']
                ?? null,
        'verified_at' =>
            $resource['verified_at']
                ?? null,
        'featured_image' =>
            !empty($resource['featured_image']['src'])
                ? [
                    'src' =>
                        llama_resource_image_url(
                            $resource['featured_image']['src']
                        ),
                    'alt_text' =>
                        trim(
                            (string) (
                                $resource['featured_image']['alt_text']
                                ?? $resource['name']
                                ?? ''
                            )
                        ),
                ]
                : null,
        'services' =>
            $services,
    ];
}

function llama_public_resources(PDO $db): array
{
    return array_values(
        array_map(
            'llama_resource_public_view',
            llama_resources($db)
        )
    );
}
