<?php

declare(strict_types=1);

require_once __DIR__ . '/geography.php';
require_once __DIR__ . '/pad-us-location.php';
require_once __DIR__ . '/location-engine.php';
require_once __DIR__ . '/place-report/definitions.php';

/*
 * =========================================================
 * USFS RANGER DISTRICT
 * =========================================================
 */

function location_usfs_ranger_district(
    float $lat,
    float $lng
): ?array {
    $url =
        'https://apps.fs.usda.gov/arcx/rest/services/EDW/EDW_RangerDistricts_03/MapServer/1/query?'
        . http_build_query([
            'f' =>
                'json',

            'where' =>
                '1=1',

            'geometry' =>
                number_format(
                    $lng,
                    7,
                    '.',
                    ''
                )
                . ','
                . number_format(
                    $lat,
                    7,
                    '.',
                    ''
                ),

            'geometryType' =>
                'esriGeometryPoint',

            'inSR' =>
                '4326',

            'spatialRel' =>
                'esriSpatialRelIntersects',

            'outFields' =>
                implode(
                    ',',
                    [
                        'rangerdistrictid',
                        'region',
                        'forestnumber',
                        'districtnumber',
                        'districtorgcode',
                        'forestname',
                        'districtname',
                        'gis_acres',
                    ]
                ),

            'returnGeometry' =>
                'false',
        ]);

    $result =
        location_lookup_json(
            $url,
            [],
            10
        );

    $features =
        is_array(
            $result['features']
            ?? null
        )
            ? $result['features']
            : [];

    if (!$features) {
        return null;
    }

    $attributes =
        is_array(
            $features[0]['attributes']
            ?? null
        )
            ? $features[0]['attributes']
            : [];

    $district =
        trim(
            (string) (
                $attributes['districtname']
                ?? ''
            )
        );

    if ($district === '') {
        return null;
    }

    return [
        'district' =>
            $district,

        'forest' =>
            trim(
                (string) (
                    $attributes['forestname']
                    ?? ''
                )
            ),

        'region' =>
            trim(
                (string) (
                    $attributes['region']
                    ?? ''
                )
            ),

        'district_org_code' =>
            trim(
                (string) (
                    $attributes['districtorgcode']
                    ?? ''
                )
            ),

        'district_number' =>
            trim(
                (string) (
                    $attributes['districtnumber']
                    ?? ''
                )
            ),

        'forest_number' =>
            trim(
                (string) (
                    $attributes['forestnumber']
                    ?? ''
                )
            ),

        'ranger_district_id' =>
            trim(
                (string) (
                    $attributes['rangerdistrictid']
                    ?? ''
                )
            ),
    ];
}


/*
 * =========================================================
 * BLM FIELD OFFICE
 *
 * Official national BLM Administrative Unit Field Boundary
 * layer. The field-office polygons are the smallest BLM
 * administrative land units.
 * =========================================================
 */

function location_blm_field_office(
    float $lat,
    float $lng
): ?array {
    $url =
        'https://gis.blm.gov/arcgis/rest/services/admin_boundaries/BLM_Natl_AdminUnit/MapServer/3/query?'
        . http_build_query([
            'f' =>
                'json',

            'where' =>
                '1=1',

            'geometry' =>
                number_format(
                    $lng,
                    7,
                    '.',
                    ''
                )
                . ','
                . number_format(
                    $lat,
                    7,
                    '.',
                    ''
                ),

            'geometryType' =>
                'esriGeometryPoint',

            'inSR' =>
                '4326',

            'spatialRel' =>
                'esriSpatialRelIntersects',

            'outFields' =>
                implode(
                    ',',
                    [
                        'ADM_UNIT_CD',
                        'ADMU_NAME',
                        'BLM_ORG_TYPE',
                        'PARENT_CD',
                        'PARENT_NAME',
                        'ADMIN_ST',
                        'ADMU_ST_URL',
                    ]
                ),

            'returnGeometry' =>
                'false',
        ]);

    $result =
        location_lookup_json(
            $url,
            [],
            10
        );

    $features =
        is_array(
            $result['features']
            ?? null
        )
            ? $result['features']
            : [];

    if (!$features) {
        return null;
    }

    $attributes =
        is_array(
            $features[0]['attributes']
            ?? null
        )
            ? $features[0]['attributes']
            : [];

    $fieldOffice =
        trim(
            (string) (
                $attributes['ADMU_NAME']
                ?? ''
            )
        );

    if ($fieldOffice === '') {
        return null;
    }

    return [
        'field_office' =>
            $fieldOffice,

        'administrative_unit_code' =>
            trim(
                (string) (
                    $attributes['ADM_UNIT_CD']
                    ?? ''
                )
            ),

        'organization_type' =>
            trim(
                (string) (
                    $attributes['BLM_ORG_TYPE']
                    ?? ''
                )
            ),

        'parent_name' =>
            trim(
                (string) (
                    $attributes['PARENT_NAME']
                    ?? ''
                )
            ),

        'parent_code' =>
            trim(
                (string) (
                    $attributes['PARENT_CD']
                    ?? ''
                )
            ),

        'administrative_state' =>
            trim(
                (string) (
                    $attributes['ADMIN_ST']
                    ?? ''
                )
            ),

        'state_office_url' =>
            trim(
                (string) (
                    $attributes['ADMU_ST_URL']
                    ?? ''
                )
            ),
    ];
}


function llama_place_location_lookup(PDO $db, float $lat, float $lng, bool $includeNearest = false): array
{
    /*
     * =========================================================
     * ADDRESS / ROAD
     * =========================================================
     */

    $address = llama_location_reverse_address($lat, $lng);


    $nominatimRoad =
        $address['road']
        ?? $address['pedestrian']
        ?? $address['path']
        ?? $address['track']
        ?? $address['highway']
        ?? null;


    $nearestRoad =
        location_nearest_named_road(
            $lat,
            $lng
        );


    $road =
        is_array($nearestRoad)
        && trim(
            (string) (
                $nearestRoad['name']
                ?? ''
            )
        ) !== ''
            ? trim(
                (string) $nearestRoad['name']
            )
            : $nominatimRoad;


    /*
     * =========================================================
     * COUNTY / STATE
     * =========================================================
     */

    $nominatimCounty =
        $address['county']
        ?? null;


    $censusCounty =
        llama_official_county_from_coordinates(
            $lat,
            $lng
        );


    $county =
        is_array($censusCounty)
        && trim(
            (string) (
                $censusCounty['name']
                ?? ''
            )
        ) !== ''
            ? trim(
                (string) $censusCounty['name']
            )
            : $nominatimCounty;


    $state =
        $address['state']
        ?? $address['region']
        ?? null;


    // Use the same postal and geographic resolver as Resources and importers.
    $reverseCity=llama_location_first_text($address,['city','town','village','municipality','hamlet']);
    $resolvedAddress=llama_location_address_with_city($db,[
        'city'=>$reverseCity,'county'=>(string)$county,'state_name'=>(string)$state,
        'country_code'=>strtoupper((string)($address['country_code'] ?? '')),
        'postal_code'=>(string)($address['postcode'] ?? ''),
    ],$lat,$lng,'location_nearest_locality');
    $city=$resolvedAddress['city'] ?: null;
    $cityLookup=$resolvedAddress['city_lookup'] ?: 'unavailable';
    $nearestLocality=$resolvedAddress['city_details'];

    /*
     * =========================================================
     * ELEVATION
     * =========================================================
     */

    require_once __DIR__ . '/location-elevation.php';

    $elevation = llama_location_elevation($lat, $lng, 'location_lookup_json');
    $elevationFeet = $elevation['feet'];


    /*
     * =========================================================
     * PAD-US LAND LOOKUP
     * =========================================================
     */

    $padUs = [
        'best_match' =>
            null,

        'matches' =>
            [],
    ];


    try {
        $padUs =
            llama_pad_us_point_lookup(
                reference_db(),
                $db,
                $lat,
                $lng
            );

    } catch (Throwable $exception) {
        llama_log_caught_exception(
            $exception,
            'location_lookup.pad_us',
            [
                'latitude' =>
                    $lat,

                'longitude' =>
                    $lng,
            ]
        );
    }


    $padUsBest =
        is_array(
            $padUs['best_match']
            ?? null
        )
            ? $padUs['best_match']
            : null;


    /*
     * =========================================================
     * DETERMINE MANAGING AGENCY
     * =========================================================
     */

    $propertyType =
        trim(
            (string) (
                $padUsBest['property_type']
                ?? ''
            )
        );


    $managerName =
        trim(
            (string) (
                $padUsBest['manager']
                ?? ''
            )
        );


    $isForestServiceLand =
        is_array($padUsBest)
        && (
            strcasecmp(
                $propertyType,
                'National Forest'
            ) === 0

            ||

            strcasecmp(
                $propertyType,
                'National Grassland'
            ) === 0

            ||

            stripos(
                $managerName,
                'Forest Service'
            ) !== false
        );


    $isBlmLand =
        is_array($padUsBest)
        && (
            strcasecmp(
                $propertyType,
                'BLM Land'
            ) === 0

            ||

            stripos(
                $managerName,
                'Bureau of Land Management'
            ) !== false

            ||

            preg_match(
                '/\bBLM\b/i',
                $managerName
            ) === 1
        );


    /*
     * =========================================================
     * USFS RANGER DISTRICT
     * =========================================================
     */

    $usfsDistrict =
        null;


    if ($isForestServiceLand) {
        try {
            $usfsDistrict =
                location_usfs_ranger_district(
                    $lat,
                    $lng
                );

        } catch (Throwable $exception) {
            llama_log_caught_exception(
                $exception,
                'location_lookup.usfs_ranger_district',
                [
                    'latitude' =>
                        $lat,

                    'longitude' =>
                        $lng,
                ]
            );
        }
    }


    /*
     * =========================================================
     * BLM FIELD OFFICE
     * =========================================================
     */

    $blmFieldOffice =
        null;


    if ($isBlmLand) {
        try {
            $blmFieldOffice =
                location_blm_field_office(
                    $lat,
                    $lng
                );

        } catch (Throwable $exception) {
            llama_log_caught_exception(
                $exception,
                'location_lookup.blm_field_office',
                [
                    'latitude' =>
                        $lat,

                    'longitude' =>
                        $lng,
                ]
            );
        }
    }


    /*
     * =========================================================
     * UNIFIED LOCAL MANAGEMENT AREA
     * =========================================================
     */

    $localManagementArea =
        null;


    if (
        is_array($usfsDistrict)
        && trim(
            (string) (
                $usfsDistrict['district']
                ?? ''
            )
        ) !== ''
    ) {
        $localManagementArea =
            [
                'name' =>
                    trim(
                        (string) $usfsDistrict[
                            'district'
                        ]
                    ),

                'type' =>
                    'ranger_district',

                'agency' =>
                    'U.S. Forest Service',
            ];

    } elseif (
        is_array($blmFieldOffice)
        && trim(
            (string) (
                $blmFieldOffice['field_office']
                ?? ''
            )
        ) !== ''
    ) {
        $localManagementArea =
            [
                'name' =>
                    trim(
                        (string) $blmFieldOffice[
                            'field_office'
                        ]
                    ),

                'type' =>
                    'field_office',

                'agency' =>
                    'Bureau of Land Management',
            ];
    }


    /*
     * =========================================================
     * RESPONSE
     * =========================================================
     */

    // Nearby services use the same Place point as the other autofill fields.
    // Only request this local lookup for a questionnaire that has Nearest fields.
    $nearestServices = null;
    if ($includeNearest) {
        try {
            require_once __DIR__ . '/nearest-services.php';
            $nearestServices = llama_nearest_services($db, $lat, $lng);
        } catch (Throwable $exception) {
            llama_log_caught_exception($exception, 'location_lookup.nearest_services');
            $nearestServices = ['state' => 'unavailable'];
        }
    }

    $result = [
            'success' =>
                true,

            'nearest_services' => $nearestServices,

            'location' => [
                'latitude' =>
                    round(
                        $lat,
                        7
                    ),

                'longitude' =>
                    round(
                        $lng,
                        7
                    ),

                'elevation_feet' =>
                    $elevationFeet,

                'elevation_source' => $elevation['source'],

                'road' =>
                    $road,

                'city' =>
                    $city,

                'city_lookup' =>
                    $cityLookup,

                'city_details' =>
                    $nearestLocality,

                'county' =>
                    $county,

                'state' =>
                    $state,

                'road_lookup' =>
                    is_array(
                        $nearestRoad
                    )
                        ? 'nearest_named_road'
                        : 'reverse_geocode',

                'county_lookup' =>
                    is_array(
                        $censusCounty
                    )
                        ? 'us_census'
                        : 'reverse_geocode',

                'county_geoid' =>
                    is_array(
                        $censusCounty
                    )
                        ? (
                            $censusCounty[
                                'geoid'
                            ]
                            ?? null
                        )
                        : null,
            ],

            'pad_us' =>
                $padUs,

            'usfs' => [
                'ranger_district' =>
                    $usfsDistrict,
            ],

            'blm' => [
                'field_office' =>
                    $blmFieldOffice,
            ],

            'local_management_area' =>
                $localManagementArea,
        ];
    $result['place_fields'] = llama_place_location_report_fields($result);
    return $result;
}

/** Translate the lookup response into the exact same questionnaire inputs for
 * manual Locate and automatic imports. Never manufacture missing answers. */
function llama_place_location_report_fields(array $result): array
{
    $location = (array)($result['location'] ?? []);
    $fields = [];
    foreach (['elevation_feet','road','city','county','state'] as $key) {
        $value = $location[$key] ?? null;
        if (is_scalar($value) && trim((string)$value) !== '') $fields[$key] = $value;
    }
    if (isset($fields['state'])) {
        $state = llama_place_report_state_value((string)$fields['state']);
        if (in_array($state, llama_place_report_states(), true)) $fields['state'] = $state;
        else unset($fields['state']);
    }
    $land = $result['pad_us']['best_match'] ?? null;
    if (is_array($land) && !empty($land['mapped'])) {
        $type = (string)($land['property_type'] ?? '');
        if (isset(llama_place_report_land_types()[$type])) $fields['land_type'] = $type;
        $manager = strtolower((string)($land['manager'] ?? ''));
        $labels = [
            'forest service'=>'U.S. Forest Service',
            'bureau of land management'=>'Bureau of Land Management',
            'blm'=>'Bureau of Land Management',
            'national park service'=>'National Park Service',
            'fish and wildlife'=>'U.S. Fish and Wildlife Service',
            'army corps'=>'U.S. Army Corps of Engineers',
            'bureau of reclamation'=>'Bureau of Reclamation',
            'tennessee valley authority'=>'Tennessee Valley Authority',
            'county'=>'County / regional government',
            'city'=>'City / municipal government',
            'municipal'=>'City / municipal government',
            'state'=>'State government',
            'tribal'=>'Tribal government',
        ];
        foreach ($labels as $needle=>$label) {
            if (str_contains($manager,$needle)) {
                $fields['land_manager'] = $label;
                break;
            }
        }
    }
    $region = $result['local_management_area']['name'] ?? $result['usfs']['ranger_district']['district']
        ?? $result['blm']['field_office']['field_office'] ?? '';
    if (is_string($region) && trim($region) !== '') $fields['region'] = trim($region);
    return $fields;
}
