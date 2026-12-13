<?php
declare(strict_types=1);
require_once __DIR__.'/resource-postal-city.php';
require_once __DIR__.'/osm-resource-import.php';
require_once __DIR__.'/address-autocomplete.php';

/*
 * =========================================================
 * SHARED JSON LOOKUP
 * =========================================================
 */

function location_lookup_json(
    string $url,
    array $headers = [],
    int $timeout = 10
): ?array {
    $curl =
        curl_init($url);

    if ($curl === false) {
        return null;
    }

    curl_setopt_array(
        $curl,
        [
            CURLOPT_RETURNTRANSFER =>
                true,

            CURLOPT_FOLLOWLOCATION =>
                true,

            CURLOPT_CONNECTTIMEOUT =>
                5,

            CURLOPT_TIMEOUT =>
                max(
                    3,
                    min(
                        15,
                        $timeout
                    )
                ),

            CURLOPT_HTTPHEADER =>
                array_merge(
                    [
                        'Accept: application/json',

                        'User-Agent: LlamaScout/1.0 (https://llamascout.com)',
                    ],
                    $headers
                ),
        ]
    );

    $body =
        curl_exec($curl);

    $status =
        (int) curl_getinfo(
            $curl,
            CURLINFO_RESPONSE_CODE
        );

    curl_close($curl);

    if (
        !is_string($body)
        || $body === ''
        || $status < 200
        || $status >= 300
    ) {
        return null;
    }

    $decoded =
        json_decode(
            $body,
            true
        );

    return
        is_array($decoded)
            ? $decoded
            : null;
}


/*
 * =========================================================
 * DISTANCE
 * =========================================================
 */

function location_haversine_meters(
    float $lat1,
    float $lng1,
    float $lat2,
    float $lng2
): float {
    $earthRadius =
        6371000.0;

    $lat1Rad =
        deg2rad($lat1);

    $lat2Rad =
        deg2rad($lat2);

    $deltaLat =
        deg2rad(
            $lat2 - $lat1
        );

    $deltaLng =
        deg2rad(
            $lng2 - $lng1
        );

    $a =
        sin($deltaLat / 2)
        * sin($deltaLat / 2)
        +
        cos($lat1Rad)
        * cos($lat2Rad)
        *
        sin($deltaLng / 2)
        * sin($deltaLng / 2);

    $c =
        2
        * atan2(
            sqrt($a),
            sqrt(1 - $a)
        );

    return
        $earthRadius
        * $c;
}


/*
 * =========================================================
 * NEAREST NAMED ROAD
 * =========================================================
 */

function location_nearest_named_road(
    float $lat,
    float $lng
): ?array {
    $radiusMeters =
        120;

    $query =
        '[out:json][timeout:7];'
        . '('
        . 'way(around:'
        . $radiusMeters
        . ','
        . number_format(
            $lat,
            7,
            '.',
            ''
        )
        . ','
        . number_format(
            $lng,
            7,
            '.',
            ''
        )
        . ')[highway][name];'
        . ');'
        . 'out tags geom;';

    $url =
        'https://overpass-api.de/api/interpreter?'
        . http_build_query([
            'data' => $query,
        ]);

    $result =
        location_lookup_json(
            $url,
            [],
            9
        );

    $elements =
        is_array(
            $result['elements']
            ?? null
        )
            ? $result['elements']
            : [];

    $best =
        null;

    foreach ($elements as $element) {
        if (!is_array($element)) {
            continue;
        }

        $name =
            trim(
                (string) (
                    $element['tags']['name']
                    ?? ''
                )
            );

        if ($name === '') {
            continue;
        }

        $geometry =
            is_array(
                $element['geometry']
                ?? null
            )
                ? $element['geometry']
                : [];

        $nearestDistance =
            null;

        foreach ($geometry as $point) {
            if (
                !is_array($point)
                || !is_numeric(
                    $point['lat']
                    ?? null
                )
                || !is_numeric(
                    $point['lon']
                    ?? null
                )
            ) {
                continue;
            }

            $distance =
                location_haversine_meters(
                    $lat,
                    $lng,
                    (float) $point['lat'],
                    (float) $point['lon']
                );

            if (
                $nearestDistance === null
                || $distance
                    < $nearestDistance
            ) {
                $nearestDistance =
                    $distance;
            }
        }

        if ($nearestDistance === null) {
            continue;
        }

        if (
            $best === null
            || $nearestDistance
                < $best['distance_meters']
        ) {
            $best = [
                'name' =>
                    $name,

                'distance_meters' =>
                    $nearestDistance,

                'highway' =>
                    trim(
                        (string) (
                            $element['tags']['highway']
                            ?? ''
                        )
                    ),
            ];
        }
    }

    if (
        $best === null
        || $best['distance_meters']
            > 80
    ) {
        return null;
    }

    return $best;
}


/*
 * =========================================================
 * NEAREST USEFUL CITY / TOWN
 *
 * Geoapify is the primary locality search because proximity
 * queries answer the question this field actually asks:
 * which named city, town or village is nearest this point?
 *
 * Overpass remains an independent fallback, followed by the
 * existing Nominatim reverse-geocode fallback.
 * =========================================================
 */

function location_geoapify_api_key(): string
{
    $config = llama_config();

    $candidates = [
        $config['geoapify']['api_key'] ?? null,
        $config['geoapify']['key'] ?? null,
        $config['geoapify_api_key'] ?? null,
        $config['services']['geoapify']['api_key'] ?? null,
        $config['services']['geoapify']['key'] ?? null,
        $config['apis']['geoapify']['api_key'] ?? null,
        $config['apis']['geoapify']['key'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);

        if ($candidate !== '') {
            return $candidate;
        }
    }

    return '';
}

function location_geoapify_nearest_locality(
    float $lat,
    float $lng
): ?array {
    $apiKey = location_geoapify_api_key();

    if ($apiKey === '') {
        return null;
    }

    $radiusMeters = 75000;

    $url =
        'https://api.geoapify.com/v2/places?'
        . http_build_query([
            'categories' =>
                'populated_place.city,populated_place.town,populated_place.village',
            'filter' =>
                'circle:'
                . number_format($lng, 7, '.', '')
                . ','
                . number_format($lat, 7, '.', '')
                . ','
                . $radiusMeters,
            'bias' =>
                'proximity:'
                . number_format($lng, 7, '.', '')
                . ','
                . number_format($lat, 7, '.', ''),
            'limit' =>
                30,
            'apiKey' =>
                $apiKey,
        ]);

    $result = location_lookup_json(
        $url,
        [
            'Accept-Language: en-US,en;q=0.9',
        ],
        8
    );

    $features =
        is_array($result['features'] ?? null)
            ? $result['features']
            : [];

    $typePenaltyMeters = [
        'city' => 0,
        'town' => 0,
        'village' => 5000,
    ];

    $candidates = [];

    foreach ($features as $feature) {
        if (!is_array($feature)) {
            continue;
        }

        $properties =
            is_array($feature['properties'] ?? null)
                ? $feature['properties']
                : [];

        $geometry =
            is_array($feature['geometry'] ?? null)
                ? $feature['geometry']
                : [];

        $coordinates =
            is_array($geometry['coordinates'] ?? null)
                ? $geometry['coordinates']
                : [];

        $name = trim(
            (string) (
                $properties['name']
                ?? $properties['city']
                ?? $properties['town']
                ?? $properties['village']
                ?? ''
            )
        );

        if (
            $name === ''
            || !isset($coordinates[0], $coordinates[1])
            || !is_numeric($coordinates[0])
            || !is_numeric($coordinates[1])
        ) {
            continue;
        }

        $categories = array_map(
            static fn (mixed $value): string =>
                strtolower(trim((string) $value)),
            (array) ($properties['categories'] ?? [])
        );

        $placeType = 'town';

        foreach (['city', 'town', 'village'] as $candidateType) {
            foreach ($categories as $category) {
                if (str_contains($category, 'populated_place.' . $candidateType)) {
                    $placeType = $candidateType;
                    break 2;
                }
            }
        }

        $distance = location_haversine_meters(
            $lat,
            $lng,
            (float) $coordinates[1],
            (float) $coordinates[0]
        );

        if ($distance > $radiusMeters) {
            continue;
        }

        $population = null;
        if (is_numeric($properties['population'] ?? null)) {
            $population = max(0, (int) $properties['population']);
        }

        $populationBonus =
            $population !== null && $population > 0
                ? min(3000, log10(max(10, $population)) * 600)
                : 0;

        $score =
            $distance
            + ($typePenaltyMeters[$placeType] ?? 0)
            - $populationBonus;

        $candidates[] = [
            'name' => $name,
            'place_type' => $placeType,
            'distance_meters' => $distance,
            'population' => $population,
            'lookup' => 'geoapify_places',
            'score' => $score,
        ];
    }

    if (!$candidates) {
        return null;
    }

    usort(
        $candidates,
        static fn (array $a, array $b): int =>
            $a['score'] <=> $b['score']
    );

    $best = $candidates[0];
    unset($best['score']);

    return $best;
}

function location_nearest_locality(
    float $lat,
    float $lng
): ?array {
    $geoapify = location_geoapify_nearest_locality(
        $lat,
        $lng
    );

    if ($geoapify !== null) {
        return $geoapify;
    }

    /*
     * First try the lightweight OSM place-node lookup.
     *
     * Do not use nwr here. Searching every node, way and relation
     * across a large radius made this request much slower and caused
     * frequent Overpass timeouts.
     */
    $radiusMeters =
        60000;

    $query =
        '[out:json][timeout:7];'
        . '('
        . 'node(around:'
        . $radiusMeters
        . ','
        . number_format(
            $lat,
            7,
            '.',
            ''
        )
        . ','
        . number_format(
            $lng,
            7,
            '.',
            ''
        )
        . ')[place~"^(city|town|village)$"][name];'
        . ');'
        . 'out tags;';

    $url =
        'https://overpass-api.de/api/interpreter?'
        . http_build_query([
            'data' =>
                $query,
        ]);

    $result =
        location_lookup_json(
            $url,
            [],
            9
        );

    $elements =
        is_array(
            $result['elements']
            ?? null
        )
            ? $result['elements']
            : [];

    $typePenaltyMeters = [
        'city' =>
            0,

        'town' =>
            0,

        'village' =>
            9000,
    ];

    $candidates = [];

    foreach ($elements as $element) {
        if (!is_array($element)) {
            continue;
        }

        $tags =
            is_array(
                $element['tags']
                ?? null
            )
                ? $element['tags']
                : [];

        $name =
            trim(
                (string) (
                    $tags['name']
                    ?? ''
                )
            );

        $placeType =
            trim(
                (string) (
                    $tags['place']
                    ?? ''
                )
            );

        if (
            $name === ''
            || !isset(
                $typePenaltyMeters[
                    $placeType
                ]
            )
            || !is_numeric(
                $element['lat']
                ?? null
            )
            || !is_numeric(
                $element['lon']
                ?? null
            )
        ) {
            continue;
        }

        $distance =
            location_haversine_meters(
                $lat,
                $lng,
                (float) $element['lat'],
                (float) $element['lon']
            );

        $population =
            0;

        $populationRaw =
            preg_replace(
                '/[^0-9]/',
                '',
                (string) (
                    $tags['population']
                    ?? ''
                )
            );

        if (
            is_string($populationRaw)
            && $populationRaw !== ''
            && is_numeric($populationRaw)
        ) {
            $population =
                (int) $populationRaw;
        }

        /*
         * Population only nudges close candidates.
         * Distance is still the dominant factor.
         */
        $populationBonus =
            $population > 0
                ? min(
                    4000,
                    log10(
                        max(
                            10,
                            $population
                        )
                    )
                    * 800
                )
                : 0;

        $score =
            $distance
            +
            $typePenaltyMeters[
                $placeType
            ]
            -
            $populationBonus;

        $candidates[] = [
            'name' =>
                $name,

            'place_type' =>
                $placeType,

            'distance_meters' =>
                $distance,

            'population' =>
                $population > 0
                    ? $population
                    : null,

            'lookup' =>
                'overpass',

            'score' =>
                $score,
        ];
    }

    if ($candidates) {
        usort(
            $candidates,
            static fn (
                array $a,
                array $b
            ): int =>
                $a['score']
                <=>
                $b['score']
        );

        $best =
            $candidates[0];

        unset(
            $best['score']
        );

        return $best;
    }

    /*
     * Overpass occasionally times out.
     *
     * Ask Nominatim for a city-level reverse lookup as a fallback.
     * zoom=10 intentionally asks for locality-level information
     * instead of a road/building address.
     */
    $fallbackUrl =
        'https://nominatim.openstreetmap.org/reverse?'
        . http_build_query([
            'format' =>
                'jsonv2',

            'lat' =>
                number_format(
                    $lat,
                    7,
                    '.',
                    ''
                ),

            'lon' =>
                number_format(
                    $lng,
                    7,
                    '.',
                    ''
                ),

            'zoom' =>
                10,

            'addressdetails' =>
                1,
        ]);

    $fallback =
        location_lookup_json(
            $fallbackUrl,
            [
                'Accept-Language: en-US,en;q=0.9',
            ],
            8
        );

    $fallbackAddress =
        is_array(
            $fallback['address']
            ?? null
        )
            ? $fallback['address']
            : [];

    $fallbackName =
        trim(
            (string) (
                $fallbackAddress['city']
                ?? $fallbackAddress['town']
                ?? $fallbackAddress['village']
                ?? $fallbackAddress['municipality']
                ?? ''
            )
        );

    if ($fallbackName === '') {
        return null;
    }

    return [
        'name' =>
            $fallbackName,

        'place_type' =>
            isset(
                $fallbackAddress['city']
            )
                ? 'city'
                : (
                    isset(
                        $fallbackAddress['town']
                    )
                        ? 'town'
                        : 'locality'
                ),

        'distance_meters' =>
            null,

        'population' =>
            null,

        'lookup' =>
            'nominatim_city_level',
    ];
}



/** Existing Place reverse lookup, also available to the Resource editor.
 * External lookup is interactive only; the local engine never calls it. */
function llama_location_reverse_address(float $lat,float $lng): array {
    $url='https://nominatim.openstreetmap.org/reverse?'.http_build_query([
        'format'=>'jsonv2','lat'=>number_format($lat,7,'.',''),'lon'=>number_format($lng,7,'.',''),'zoom'=>18,'addressdetails'=>1,
    ]);
    $result=location_lookup_json($url,['Accept-Language: en-US,en;q=0.9']);
    return is_array($result['address'] ?? null)?$result['address']:[];
}

function llama_location_first_text(array $row,array $keys): string {
    foreach ($keys as $key) {
        $value=trim((string)($row[$key] ?? ''));
        if ($value!=='') return $value;
    }
    return '';
}

function llama_location_nominatim_fields(array $row): array {
    $street=llama_location_first_text($row,['road','pedestrian','path','track','highway']);
    return [
        'address_line_1'=>$street!==''?trim(llama_location_first_text($row,['house_number']).' '.$street):'',
        'city'=>llama_location_first_text($row,['city','town','village','municipality','hamlet']),
        'county'=>llama_location_first_text($row,['county']),
        'state_name'=>llama_location_first_text($row,['state','region']),
        'country_code'=>strtoupper(llama_location_first_text($row,['country_code'])),
        'postal_code'=>llama_location_first_text($row,['postcode']),
    ];
}

/** Retain a usable reverse result even when the other provider is unavailable. */
function llama_location_resource_address(PDO $db,float $lat,float $lng): array {
    $address=[];
    try {
        $address=llama_address_reverse_lookup($lat,$lng,true) ?? [];
    } catch (RuntimeException $e) {
        // The existing Place reverse path can still provide geography.
    }
    if (trim((string)($address['state_name'] ?? ''))==='' || trim((string)($address['country_code'] ?? ''))==='') {
        $fallback=llama_location_nominatim_fields(llama_location_reverse_address($lat,$lng));
        $state=llama_postal_state_code((string)($address['state_name'] ?? ''));
        $fallbackState=llama_postal_state_code($fallback['state_name']);
        $country=trim((string)($address['country_code'] ?? ''));
        if (($state==='' || $fallbackState==='' || $state===$fallbackState)
            && ($country==='' || $fallback['country_code']==='' || strcasecmp($country,$fallback['country_code'])===0)) {
            foreach ($fallback as $key=>$value) if (trim((string)($address[$key] ?? ''))==='' && $value!=='') $address[$key]=$value;
        }
    }
    return llama_location_address_with_city($db,$address,$lat,$lng,'location_nearest_locality');
}

/** The shared city field is a useful geographic locality, as on Place pages.
 * A postal match is preferred. Never manufacture a street or ZIP from a town. */
function llama_location_local_settlement(PDO $db,array $context): ?array {
    $state=llama_postal_state_code((string)($context['state_region'] ?? ''));
    $country=trim((string)($context['country_code'] ?? ''));
    if ($state==='' || ($country!=='' && !llama_postal_us_country($country))) return null;
    $region=null;
    foreach (llama_osm_resource_states() as $slug=>$name) {
        if (llama_postal_state_code($name)===$state) {$region=$slug;break;}
    }
    if ($region===null || !is_numeric($context['latitude'] ?? null) || !is_numeric($context['longitude'] ?? null)) return null;
    $lat=(float)$context['latitude'];$lon=(float)$context['longitude'];
    if (!is_finite($lat) || !is_finite($lon) || abs($lat)>90 || abs($lon)>180 || ($lat===0.0 && $lon===0.0)) return null;
    $radius=75000;
    $latRange=0.68;
    $pole=min(90,abs($lat)+$latRange);
    $lonRange=$pole>=89.9?180:min(180,$latRange/cos(deg2rad($pole)));
    $sql="SELECT osm_type,osm_id,name,latitude,longitude FROM osm_nearest_services WHERE region=? AND service_type='town' AND latitude BETWEEN ? AND ?";
    $params=[$region,max(-90,$lat-$latRange),min(90,$lat+$latRange)];
    if ($lonRange<180) {
        $west=$lon-$lonRange;$east=$lon+$lonRange;
        if ($west < -180) {$sql.=" AND (longitude>=? OR longitude<=?)";array_push($params,$west+360,$east);}
        elseif ($east>180) {$sql.=" AND (longitude>=? OR longitude<=?)";array_push($params,$west,$east-360);}
        else {$sql.=" AND longitude BETWEEN ? AND ?";array_push($params,$west,$east);}
    }
    try {
        $stmt=$db->prepare($sql);
        $stmt->execute($params);
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02') return null;
        throw $e;
    }
    $best=null;$bestScore=null;
    while ($row=$stmt->fetch(PDO::FETCH_ASSOC)) {
        $name=trim((string)$row['name']);
        if (!llama_postal_valid_city($name,$context)) continue;
        $distance=location_haversine_meters($lat,$lon,(float)$row['latitude'],(float)$row['longitude']);
        if ($distance>$radius) continue;
        // The existing Place resolver prefers useful population centers
        // when candidates are close. Local OSM snapshots omit population
        // and settlement class; use the postal-area population as a small
        // ranking hint, not a municipal boundary or address assertion.
        $population=llama_postal_locality_population($state,$name);
        $bonus=$population!==null && $population>0?min(3000,log10(max(10,$population))*600):0;
        $score=[$distance-$bonus,$distance,(string)$row['osm_type'],(int)$row['osm_id']];
        if ($bestScore===null || $score<$bestScore) {
            $bestScore=$score;
            $best=['name'=>$name,'distance_meters'=>round($distance,1),'lookup'=>'osm_locality','source'=>'OpenStreetMap','region'=>$region];
        }
    }
    return $best;
}

/** A single resolver for Place, Resource and import flows. Network fallback
 * is opt-in at interactive callers only; bulk and publication omit it. */
function llama_location_resolve_city(PDO $db,array $context,array $cached=[],string $osmCity='',?callable $remote=null): array {
    $result=llama_resource_postal_completion($context,$cached,llama_postal_city_reference(),$osmCity);
    if ($result['fields'] || $result['reason']==='City already recorded' || $result['reason']==='ZIP belongs to a different state') return $result;
    if (($local=llama_location_local_settlement($db,$context))!==null) {
        return ['fields'=>['city'=>$local['name']],'source'=>'osm_locality','reason'=>'City filled from local geographic reference','details'=>$local];
    }
    if ($remote!==null) {
        // Outside the US, keep an explicit reverse-address city when present.
        $explicit=trim((string)($cached['fields']['city'] ?? ''));
        if ($result['reason']==='US location not established' && llama_postal_valid_city($explicit,$context))
            return ['fields'=>['city'=>$explicit],'source'=>'reverse_address','reason'=>'City from address lookup'];
        $lat=$context['latitude'] ?? null;$lon=$context['longitude'] ?? null;
        if (is_numeric($lat) && is_numeric($lon)) {
            $found=$remote((float)$lat,(float)$lon);
            $name=trim((string)($found['name'] ?? ''));
            if (llama_postal_valid_city($name,$context))
                return ['fields'=>['city'=>$name],'source'=>'provider_locality','reason'=>'City filled by geographic lookup','details'=>$found];
        }
    }
    return $result;
}

/** Adapter for the existing reverse-address response and Place locality logic. */
function llama_location_address_with_city(PDO $db,array $address,float $lat,float $lng,?callable $remote=null): array {
    $context=['latitude'=>$lat,'longitude'=>$lng,'state_region'=>(string)($address['state_name'] ?? $address['state'] ?? ''),
        'country_code'=>(string)($address['country_code'] ?? ''),'county'=>(string)($address['county'] ?? ''),
        'postal_code'=>(string)($address['postal_code'] ?? ''),'city'=>''];
    $cached=['fields'=>['city'=>(string)($address['city'] ?? ''),'state_region'=>$context['state_region'],
        'country_code'=>$context['country_code'],'county'=>$context['county'],'postal_code'=>$context['postal_code']]];
    $result=llama_location_resolve_city($db,$context,$cached,'',$remote);
    $address['city']=$result['fields']['city'] ?? '';
    $address['city_lookup']=$result['source'];
    $address['city_details']=$result['details'] ?? null;
    return $address;
}


/** The shared address schema. All six address components are independent.
 * Explicit source fields and trusted cached results can fill blanks even
 * when city is already present. Never derive a street or ZIP from a town. */
function llama_location_address_fields(): array {
    return ['street_address'=>255,'city'=>120,'county'=>120,'state_region'=>120,'postal_code'=>32,'country_code'=>2];
}

function llama_location_source_address(array $tags): array {
    $tags=llama_osm_address_tags($tags);
    $street=$tags['addr:street'] ?? '';
    $number=$tags['addr:housenumber'] ?? '';
    $country=strtoupper($tags['addr:country'] ?? '');
    if (llama_postal_us_country($country)) $country='US';
    $state=$tags['addr:state'] ?? '';
    $code=llama_postal_state_code($state);
    if ($code!=='') {
        foreach (llama_osm_resource_states() as $name) if (llama_postal_state_code($name)===$code) {$state=$name;break;}
    }
    return array_filter([
        'street_address'=>$street!==''?trim($number.' '.$street):($tags['addr:full'] ?? ''),
        'city'=>llama_location_first_text($tags,['addr:city','addr:town','addr:village','addr:municipality','addr:hamlet']),
        'county'=>$tags['addr:county'] ?? '',
        'state_region'=>$state,
        'postal_code'=>$tags['addr:postcode'] ?? '',
        'country_code'=>preg_match('/^[A-Z]{2}$/D',$country)?$country:'',
    ],static fn($v)=>$v!=='');
}

/** Explicit conflicting state, country or ZIP must not contaminate a row.
 * An absent optional component is not a conflict. A county name suffix can
 * differ between sources; use the normal geographical comparison helper. */
function llama_location_address_compatible(array $context,array $fields): bool {
    foreach (['state_region','country_code','postal_code','county'] as $key) {
        $a=trim((string)($context[$key] ?? ''));$b=trim((string)($fields[$key] ?? ''));
        if ($a==='' || $b==='') continue;
        if ($key==='state_region') {
            $aa=llama_postal_state_code($a);$bb=llama_postal_state_code($b);
            if ($aa!=='' && $bb!=='') {if ($aa!==$bb) return false;continue;}
        }
        if ($key==='country_code' && llama_postal_us_country($a) && llama_postal_us_country($b)) continue;
        if ($key==='postal_code' && llama_postal_zip($a)!=='' && llama_postal_zip($b)!=='') {
            if (llama_postal_zip($a)!==llama_postal_zip($b)) return false;continue;
        }
        if ($key==='county') {
            $a=preg_replace('/\s+(county|parish|borough)$/i','',$a);
            $b=preg_replace('/\s+(county|parish|borough)$/i','',$b);
        }
        if (strcasecmp($a,$b)!==0) return false;
    }
    return true;
}

/** Offline completion for imports and existing records. No network fallback.
 * source_tags must belong to the exact identity and coordinate snapshot;
 * cached must be the coordinate-matched address-enrichment record. */
function llama_location_resolve_address(PDO $db,array $context,array $cached=[],array $sourceTags=[]): array {
    $fields=[];$sources=[];$details=null;$citySource='';$conflict=false;
    $apply=static function(array $candidate,string $source) use (&$context,&$fields,&$sources): void {
        foreach (llama_location_address_fields() as $key=>$max) {
            $value=trim((string)($candidate[$key] ?? ''));
            if (trim((string)($context[$key] ?? ''))!=='' || $value==='' || mb_strlen($value)>$max) continue;
            if ($key==='city' && !llama_postal_valid_city($value,$context)) continue;
            if ($key==='country_code') {
                $value=strtoupper($value);
                if (!preg_match('/^[A-Z]{2}$/D',$value)) continue;
            }
            if ($key==='postal_code' && (llama_postal_us_country((string)($context['country_code'] ?? '')) || llama_postal_state_code((string)($context['state_region'] ?? ''))!=='') && llama_postal_zip($value)==='') continue;
            $fields[$key]=$value;$sources[$key]=$source;$context[$key]=$value;
        }
    };
    $reference=llama_postal_city_reference();
    $source=llama_location_source_address($sourceTags);
    if ($source) {
        if (llama_location_address_compatible($context,$source)) {
            $zip=llama_postal_zip((string)($source['postal_code'] ?? ''));
            $state=llama_postal_state_code((string)(($context['state_region'] ?? '') ?: ($source['state_region'] ?? '')));
            if ($zip!=='' && isset($reference[$zip]) && $state!=='' && $reference[$zip][0]!==$state) $conflict=true;
            else $apply($source,'osm_source');
        } else $conflict=true;
    }
    $saved=$cached['fields'] ?? [];
    if (is_array($saved) && $saved) {
        // Cached street candidates can refer to nearby buildings. Only reuse
        // a street already eligible for automatic application.
        $automatic=$cached['automatic'] ?? [];
        if (!is_array($automatic) || !isset($automatic['street_address']) || $automatic['street_address']!==($saved['street_address'] ?? null)) unset($saved['street_address']);
        // A cached record needs enough geography to establish it belongs to
        // this state/country. Previously rejected empty responses are not evidence.
        $state=llama_postal_state_code((string)($context['state_region'] ?? ''));
        $savedState=llama_postal_state_code((string)($saved['state_region'] ?? ''));
        $savedCountry=trim((string)($saved['country_code'] ?? ''));
        $contextCountry=trim((string)($context['country_code'] ?? ''));
        $established=$savedState!=='' && ($state==='' || $state===$savedState)
            && llama_postal_us_country($savedCountry) && ($contextCountry==='' || llama_postal_us_country($contextCountry));
        if ($established && llama_location_address_compatible($context,$saved)) {
            $zip=llama_postal_zip((string)($saved['postal_code'] ?? ''));
            if ($zip!=='' && isset($reference[$zip]) && $reference[$zip][0]!==$savedState) $conflict=true;
            else {
                // Use the postal reference to resolve the city rather than
                // blindly preferring a cached nearby settlement.
                $postalCity=($zip!=='' && isset($reference[$zip]))?$reference[$zip][1]:null;
                if ($postalCity!==null && !empty($saved['city']) && strcasecmp($postalCity,(string)$saved['city'])!==0) unset($saved['city']);
                $apply($saved,'cached_address');
            }
        } else $conflict=true;
    }
    $zip=llama_postal_zip((string)($context['postal_code'] ?? ''));
    $state=llama_postal_state_code((string)($context['state_region'] ?? ''));
    $country=trim((string)($context['country_code'] ?? ''));
    if ($zip!=='' && isset($reference[$zip]) && ($country==='' || llama_postal_us_country($country))) {
        [$zipState,$postalCity]=$reference[$zip];
        if ($state!=='' && $state!==$zipState) $conflict=true;
        elseif ($state!=='' || llama_postal_us_country($country)) {
            $stateName=$zipState;
            foreach (llama_osm_resource_states() as $name) if (llama_postal_state_code($name)===$zipState) {$stateName=$name;break;}
            $apply(['city'=>$postalCity,'state_region'=>$stateName,'country_code'=>'US'],'postal_reference');
        }
    }
    if (trim((string)($context['city'] ?? ''))==='' && !$conflict) {
        $city=llama_location_resolve_city($db,$context);
        $apply($city['fields'],$city['source']);
        $details=$city['details'] ?? null;
    }
    $missing=[];
    foreach (llama_location_address_fields() as $key=>$max) if (trim((string)($context[$key] ?? ''))==='') $missing[]=$key;
    $citySource=$sources['city'] ?? '';
    return ['fields'=>$fields,'sources'=>$sources,'source'=>$citySource,'details'=>$details,'missing'=>$missing,
        'reason'=>$fields?($missing?'Available address fields filled':'Address fields complete'):($conflict?'Conflicting address information; existing values retained':'No additional source-backed address fields available')];
}
