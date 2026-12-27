<?php

declare(strict_types=1);

require_once __DIR__ . '/ridb.php';

/** State choices are independent of the completeness of the local cache. */
function llama_ridb_catalog_state_options(): array
{
    return [
        'AL'=>'Alabama','AK'=>'Alaska','AZ'=>'Arizona','AR'=>'Arkansas','CA'=>'California',
        'CO'=>'Colorado','CT'=>'Connecticut','DE'=>'Delaware','DC'=>'District of Columbia',
        'FL'=>'Florida','GA'=>'Georgia','HI'=>'Hawaii','ID'=>'Idaho','IL'=>'Illinois','IN'=>'Indiana',
        'IA'=>'Iowa','KS'=>'Kansas','KY'=>'Kentucky','LA'=>'Louisiana','ME'=>'Maine','MD'=>'Maryland',
        'MA'=>'Massachusetts','MI'=>'Michigan','MN'=>'Minnesota','MS'=>'Mississippi','MO'=>'Missouri',
        'MT'=>'Montana','NE'=>'Nebraska','NV'=>'Nevada','NH'=>'New Hampshire','NJ'=>'New Jersey',
        'NM'=>'New Mexico','NY'=>'New York','NC'=>'North Carolina','ND'=>'North Dakota','OH'=>'Ohio',
        'OK'=>'Oklahoma','OR'=>'Oregon','PA'=>'Pennsylvania','RI'=>'Rhode Island','SC'=>'South Carolina',
        'SD'=>'South Dakota','TN'=>'Tennessee','TX'=>'Texas','UT'=>'Utah','VT'=>'Vermont','VA'=>'Virginia',
        'WA'=>'Washington','WV'=>'West Virginia','WI'=>'Wisconsin','WY'=>'Wyoming',
        'AS'=>'American Samoa','GU'=>'Guam','MP'=>'Northern Mariana Islands','PR'=>'Puerto Rico','VI'=>'U.S. Virgin Islands',
    ];
}

function llama_ridb_catalog_state_code(string $value): string
{
    $value=strtoupper(trim($value));
    $options=llama_ridb_catalog_state_options();
    if (isset($options[$value])) return $value;
    foreach ($options as $code=>$name) if (strtoupper($name)===$value) return $code;
    return '';
}

/** Cache only a known location. A catalog-only repair must never replace
 * an existing state, a source record, or a manually corrected city. */
function llama_ridb_catalog_fill_location(PDO $ridbDb,string $id,string $state,string $city=''): int
{
    $state=llama_ridb_catalog_state_code($state);
    $id=trim($id); $city=trim($city);
    if ($state===''||$id==='') return 0;
    $stmt=$ridbDb->prepare("UPDATE ridb_facilities
        SET state_code=?,city=CASE WHEN TRIM(COALESCE(city,''))='' THEN NULLIF(?, '') ELSE city END
        WHERE ridb_facility_id=? AND TRIM(COALESCE(state_code,''))=''");
    $stmt->execute([$state,$city,$id]);
    return $stmt->rowCount();
}

/** The facility-specific API may return addresses missing from the global
 * facility feed. All valid state observations must agree. */
function llama_ridb_catalog_address_location(array $addresses): array
{
    $locations=[];
    foreach ($addresses as $address) {
        if (!is_array($address)) continue;
        $code=llama_ridb_catalog_state_code(llama_ridb_catalog_address_value($address,
            ['AddressStateCode','State','stateCode','state_code']));
        if ($code==='') continue;
        $city=llama_ridb_catalog_address_value($address,['City','city']);
        $locations[$code]??=[];
        if ($city!=='') $locations[$code][$city]=true;
    }
    if (count($locations)!==1) return ['state'=>'','city'=>''];
    $state=(string)array_key_first($locations);
    $cities=$locations[$state];
    return ['state'=>$state,'city'=>count($cities)===1?(string)array_key_first($cities):''];
}

function llama_ridb_catalog_fill_address_location(PDO $ridbDb,string $id,array $addresses): int
{
    $location=llama_ridb_catalog_address_location($addresses);
    return llama_ridb_catalog_fill_location($ridbDb,$id,$location['state'],$location['city']);
}

/** Reuse the exact source link, not a name/coordinate guess. If more than
 * one linked Place supplies conflicting states the facility remains unassigned. */
function llama_ridb_catalog_fill_linked_locations(PDO $ridbDb,array $rows): int
{
    $groups=[];
    foreach ($rows as $row) {
        $id=trim((string)($row['source_external_id']??''));
        if ($id==='') continue;
        $groups[$id][]=['AddressStateCode'=>(string)($row['place_state']??''),'City'=>(string)($row['place_city']??'')];
    }
    $count=0;
    foreach ($groups as $id=>$addresses) $count+=llama_ridb_catalog_fill_address_location($ridbDb,(string)$id,$addresses);
    return $count;
}

function llama_ridb_catalog_repair_linked_state_index(PDO $ridbDb,PDO $mainDb): int
{
    $rows=$mainDb->query('SELECT pes.source_external_id,p.state AS place_state,p.city AS place_city
        FROM place_external_sources pes JOIN places p ON p.id=pes.place_id
        WHERE pes.source_provider="ridb" AND pes.source_type="facility"')->fetchAll(PDO::FETCH_ASSOC)?:[];
    return llama_ridb_catalog_fill_linked_locations($ridbDb,$rows);
}

function llama_ridb_catalog_state_filter(string $value): string
{
    return $value==='missing'?'missing':llama_ridb_catalog_state_code($value);
}

/** The global facility-address feed is independent of the normalized
 * facility catalog. Recover missing state codes without API requests.
 * Conflicting valid states remain unresolved; never overwrite a saved state.
 */
function llama_ridb_catalog_repair_state_index(PDO $ridbDb): int
{
    $case='CASE UPPER(TRIM(address_state))';
    foreach (llama_ridb_catalog_state_options() as $code=>$name) {
        $case.=' WHEN '.$ridbDb->quote($code).' THEN '.$ridbDb->quote($code)
            .' WHEN '.$ridbDb->quote(strtoupper($name)).' THEN '.$ridbDb->quote($code);
    }
    $case.=' ELSE NULL END';
    $address=static function(string $json): string {
        $paths=['AddressStateCode','State','stateCode','state_code'];
        return 'COALESCE('.implode(',',array_map(static fn(string $key): string =>
            "NULLIF(NULLIF(TRIM(JSON_UNQUOTE(JSON_EXTRACT($json,'$.".$key."'))),''),'null')",$paths)).')';
    };
    $related=$address('a.source_json');
    $raw=$address('a.source_json');
    $sql="UPDATE ridb_facilities f JOIN (
        SELECT facility_id,MIN(code) AS state_code FROM (
            SELECT facility_id,$case AS code FROM (
                SELECT a.ridb_facility_id AS facility_id,$related AS address_state
                FROM ridb_facility_addresses a
                WHERE JSON_VALID(a.source_json)
                UNION ALL
                SELECT a.parent_id AS facility_id,$raw AS address_state
                FROM ridb_raw_records a
                WHERE a.feed='facility_addresses' AND a.parent_type='Facility' AND JSON_VALID(a.source_json)
            ) address_rows
        ) normalized
        WHERE code IS NOT NULL AND facility_id<>''
        GROUP BY facility_id HAVING COUNT(DISTINCT code)=1
    ) states ON states.facility_id=f.ridb_facility_id
    SET f.state_code=states.state_code
    WHERE TRIM(COALESCE(f.state_code,''))=''";
    return (int)$ridbDb->exec($sql);
}

function llama_ridb_catalog_embedded_addresses(
    array $facility
): array {
    foreach (
        [
            'FACILITYADDRESS',
            'FacilityAddress',
            'facilityAddress',
            'facilityAddresses',
        ]
        as $key
    ) {
        $value =
            $facility[$key]
            ?? null;

        if (!is_array($value)) {
            continue;
        }

        if (
            isset($value[0])
            && is_array($value[0])
        ) {
            return
                array_values(
                    array_filter(
                        $value,
                        'is_array'
                    )
                );
        }

        if ($value) {
            return [
                $value,
            ];
        }
    }

    return [];
}

function llama_ridb_catalog_address_value(
    array $address,
    array $keys
): string {
    foreach ($keys as $key) {
        if (
            array_key_exists(
                $key,
                $address
            )
        ) {
            $value =
                trim(
                    (string) $address[$key]
                );

            if ($value !== '') {
                return $value;
            }
        }
    }

    return '';
}

function llama_ridb_catalog_update_facility_index(
    PDO $ridbDb,
    array $facility
): void {
    $facilityId =
        trim(
            (string) llama_ridb_record_value(
                $facility,
                [
                    'FacilityID',
                    'facilityID',
                    'facility_id',
                ],
                ''
            )
        );

    if ($facilityId === '') {
        return;
    }

    $addresses =
        llama_ridb_catalog_embedded_addresses(
            $facility
        );

    $city = '';
    $state = '';

    if ($addresses) {
        $address =
            $addresses[0];

        $city =
            llama_ridb_catalog_address_value(
                $address,
                [
                    'City',
                    'city',
                ]
            );

        $stateCodes=[];
        foreach ($addresses as $record) {
            $code=llama_ridb_catalog_state_code(llama_ridb_catalog_address_value(
                $record,['AddressStateCode','State','stateCode','state_code']));
            if ($code!=='') $stateCodes[$code]=true;
        }
        $state=count($stateCodes)===1 ? (string)array_key_first($stateCodes):'';
    }

    $stmt =
        $ridbDb->prepare(
            'UPDATE ridb_facilities
             SET
                city = COALESCE(
                    NULLIF(?, ""),
                    city
                ),
                state_code = COALESCE(
                    NULLIF(?, ""),
                    state_code
                )
             WHERE ridb_facility_id = ?'
        );

    $stmt->execute([
        $city,
        $state,
        $facilityId,
    ]);

    if ($addresses) {
        llama_ridb_replace_related_records(
            $ridbDb,
            'ridb_facility_addresses',
            $facilityId,
            $addresses,
            'FacilityAddressID'
        );
    }
}

function llama_ridb_catalog_sync_state(
    PDO $ridbDb
): array {
    $row =
        $ridbDb
            ->query(
                'SELECT
                    id,
                    next_offset,
                    complete,
                    total_seen,
                    total_stored,
                    last_batch_count,
                    started_at,
                    updated_at
                 FROM ridb_catalog_sync_state
                 WHERE id = 1
                 LIMIT 1'
            )
            ->fetch(
                PDO::FETCH_ASSOC
            );

    if ($row) {
        return $row;
    }

    $ridbDb
        ->exec(
            'INSERT INTO ridb_catalog_sync_state
            (
                id,
                next_offset,
                complete,
                total_seen,
                total_stored,
                last_batch_count,
                started_at,
                updated_at
            )
            VALUES
            (
                1,
                0,
                0,
                0,
                0,
                0,
                UTC_TIMESTAMP(),
                UTC_TIMESTAMP()
            )'
        );

    return [
        'id' => 1,
        'next_offset' => 0,
        'complete' => 0,
        'total_seen' => 0,
        'total_stored' => 0,
        'last_batch_count' => 0,
        'started_at' => null,
        'updated_at' => null,
    ];
}

function llama_ridb_catalog_reset_sync(
    PDO $ridbDb
): void {
    $ridbDb
        ->exec(
            'INSERT INTO ridb_catalog_sync_state
            (
                id,
                next_offset,
                complete,
                total_seen,
                total_stored,
                last_batch_count,
                started_at,
                updated_at
            )
            VALUES
            (
                1,
                0,
                0,
                0,
                0,
                0,
                UTC_TIMESTAMP(),
                UTC_TIMESTAMP()
            )
            ON DUPLICATE KEY UPDATE
                next_offset = 0,
                complete = 0,
                total_seen = 0,
                total_stored = 0,
                last_batch_count = 0,
                started_at = UTC_TIMESTAMP(),
                updated_at = UTC_TIMESTAMP()'
        );
}

function llama_ridb_catalog_sync_batch(
    PDO $ridbDb,
    int $maxRecords = 1000
): array {
    $maxRecords =
        max(
            50,
            min(
                5000,
                $maxRecords
            )
        );

    $state =
        llama_ridb_catalog_sync_state(
            $ridbDb
        );

    $offset =
        (int) (
            $state['next_offset']
            ?? 0
        );

    if (
        (int) (
            $state['complete']
            ?? 0
        ) === 1
    ) {
        return [
            'seen' => 0,
            'stored' => 0,
            'next_offset' =>
                $offset,
            'complete' => true,
        ];
    }

    $limit = 50;
    $seen = 0;
    $stored = 0;
    $complete = false;

    while ($seen < $maxRecords) {
        $response =
            llama_ridb_request(
                '/facilities',
                [
                    'limit' =>
                        $limit,

                    'offset' =>
                        $offset,
                ]
            );

        $records =
            llama_ridb_response_records(
                $response
            );

        $count =
            count($records);

        if ($count === 0) {
            $complete = true;
            break;
        }

        $stored +=
            llama_ridb_store_facilities(
                $ridbDb,
                $records
            );

        foreach ($records as $facility) {
            if (!is_array($facility)) {
                continue;
            }

            llama_ridb_catalog_update_facility_index(
                $ridbDb,
                $facility
            );
        }

        $seen +=
            $count;

        $offset +=
            $count;

        if ($count < $limit) {
            $complete = true;
            break;
        }

        if ($seen >= $maxRecords) {
            break;
        }
    }

    if ($complete) llama_ridb_catalog_repair_state_index($ridbDb);

    $stmt =
        $ridbDb->prepare(
            'UPDATE ridb_catalog_sync_state
             SET
                next_offset = ?,
                complete = ?,
                total_seen =
                    total_seen + ?,
                total_stored =
                    total_stored + ?,
                last_batch_count = ?,
                updated_at =
                    UTC_TIMESTAMP()
             WHERE id = 1'
        );

    $stmt->execute([
        $offset,
        $complete
            ? 1
            : 0,
        $seen,
        $stored,
        $seen,
    ]);

    llama_ridb_log_sync_run(
        $ridbDb,
        'facility_catalog_sync',
        $complete
            ? 'success'
            : 'partial',
        $seen,
        $stored,
        'Catalog offset now '
            . $offset
            . (
                $complete
                    ? '; synchronization complete'
                    : '; more facilities remain'
            )
    );

    return [
        'seen' =>
            $seen,

        'stored' =>
            $stored,

        'next_offset' =>
            $offset,

        'complete' =>
            $complete,
    ];
}

function llama_ridb_catalog_counts(
    PDO $ridbDb
): array {
    $tables = [
        'facilities' =>
            'ridb_facilities',

        'campsites' =>
            'ridb_campsites',

        'attributes' =>
            'ridb_campsite_attributes',
    ];

    $counts = [];

    foreach ($tables as $key => $table) {
        $counts[$key] =
            (int) $ridbDb
                ->query(
                    'SELECT COUNT(*)
                     FROM '
                    . $table
                )
                ->fetchColumn();
    }

    return $counts;
}

function llama_ridb_catalog_filter(
    array $input
): array {
    $reservable =
        trim(
            (string) (
                $input['reservable']
                ?? ''
            )
        );

    if (
        !in_array(
            $reservable,
            [
                '',
                'yes',
                'no',
            ],
            true
        )
    ) {
        $reservable = '';
    }

    return [
        'q' =>
            trim(
                (string) (
                    $input['q']
                    ?? ''
                )
            ),

        'state' => llama_ridb_catalog_state_filter((string)($input['state']??'')),

        'type' =>
            trim(
                (string) (
                    $input['type']
                    ?? ''
                )
            ),

        'reservable' =>
            $reservable,

        'page' =>
            max(
                1,
                (int) (
                    $input['page']
                    ?? 1
                )
            ),
    ];
}

function llama_ridb_catalog_facilities(
    PDO $ridbDb,
    array $filters,
    int $pageSize = 50
): array {
    $pageSize =
        max(
            10,
            min(
                100,
                $pageSize
            )
        );

    $where = [
        '1 = 1',
    ];

    $params = [];

    if (
        trim(
            (string) (
                $filters['q']
                ?? ''
            )
        ) !== ''
    ) {
        $where[] =
            '(
                f.facility_name LIKE ?
                OR f.ridb_facility_id LIKE ?
                OR f.description LIKE ?
            )';

        $search =
            '%'
            . trim(
                (string) $filters['q']
            )
            . '%';

        array_push(
            $params,
            $search,
            $search,
            $search
        );
    }

    if (
        trim(
            (string) (
                $filters['state']
                ?? ''
            )
        ) !== ''
    ) {
        if ($filters['state']==='missing') {
            $where[]="TRIM(COALESCE(f.state_code,''))=''";
        } else {
            $code=llama_ridb_catalog_state_code((string)$filters['state']);
            $where[]='UPPER(TRIM(f.state_code)) IN (?, ?)';
            $params[]=$code;
            $params[]=strtoupper(llama_ridb_catalog_state_options()[$code]??$code);
        }
    }

    if (
        trim(
            (string) (
                $filters['type']
                ?? ''
            )
        ) !== ''
    ) {
        $where[] =
            'f.facility_type_description = ?';

        $params[] =
            trim(
                (string) $filters['type']
            );
    }

    if (
        ($filters['reservable'] ?? '')
        === 'yes'
    ) {
        $where[] =
            'f.reservable = 1';
    } elseif (
        ($filters['reservable'] ?? '')
        === 'no'
    ) {
        $where[] =
            '(f.reservable = 0
              OR f.reservable IS NULL)';
    }

    $whereSql =
        implode(
            ' AND ',
            $where
        );

    $countStmt =
        $ridbDb->prepare(
            'SELECT COUNT(*)
             FROM ridb_facilities f
             WHERE '
            . $whereSql
        );

    $countStmt->execute(
        $params
    );

    $total =
        (int) $countStmt
            ->fetchColumn();

    $pages =
        max(
            1,
            (int) ceil(
                $total
                / $pageSize
            )
        );

    $page =
        min(
            max(
                1,
                (int) (
                    $filters['page']
                    ?? 1
                )
            ),
            $pages
        );

    $offset =
        ($page - 1)
        * $pageSize;

    $stmt =
        $ridbDb->prepare(
            'SELECT
                f.ridb_facility_id,
                f.facility_name,
                f.facility_type_description,
                f.city,
                f.state_code,
                f.reservable,
                f.enabled,
                f.last_updated_date,
                f.last_seen_at,

                (
                    SELECT COUNT(*)
                    FROM ridb_campsites c
                    WHERE c.ridb_facility_id =
                        f.ridb_facility_id
                ) AS cached_campsite_count

             FROM ridb_facilities f

             WHERE '
            . $whereSql
            . '

             ORDER BY
                f.facility_name ASC,
                f.ridb_facility_id ASC

             LIMIT '
            . $pageSize
            . '

             OFFSET '
            . $offset
        );

    $stmt->execute(
        $params
    );

    return [
        'rows' =>
            $stmt->fetchAll(
                PDO::FETCH_ASSOC
            )
            ?: [],

        'total' =>
            $total,

        'page' =>
            $page,

        'pages' =>
            $pages,

        'page_size' =>
            $pageSize,
    ];
}

function llama_ridb_catalog_distinct_types(
    PDO $ridbDb
): array {
    return
        $ridbDb
            ->query(
                'SELECT DISTINCT
                    facility_type_description
                 FROM ridb_facilities
                 WHERE facility_type_description
                    IS NOT NULL
                   AND facility_type_description <> ""
                 ORDER BY
                    facility_type_description ASC'
            )
            ->fetchAll(
                PDO::FETCH_COLUMN
            )
        ?: [];
}

function llama_ridb_catalog_distinct_states(
    PDO $ridbDb
): array {
    return
        $ridbDb
            ->query(
                'SELECT DISTINCT
                    state_code
                 FROM ridb_facilities
                 WHERE state_code IS NOT NULL
                   AND state_code <> ""
                 ORDER BY state_code ASC'
            )
            ->fetchAll(
                PDO::FETCH_COLUMN
            )
        ?: [];
}

function llama_ridb_catalog_imported_lookup(
    PDO $mainDb,
    array $facilityIds
): array {
    $facilityIds =
        array_values(
            array_filter(
                array_map(
                    static fn (
                        mixed $value
                    ): string =>
                        trim(
                            (string) $value
                        ),
                    $facilityIds
                ),
                static fn (
                    string $value
                ): bool =>
                    $value !== ''
            )
        );

    if (!$facilityIds) {
        return [];
    }

    $placeholders =
        implode(
            ',',
            array_fill(
                0,
                count($facilityIds),
                '?'
            )
        );

    $params = [
        'ridb',
        ...$facilityIds,
    ];

    $stmt =
        $mainDb->prepare(
            'SELECT
                pes.source_external_id,
                pes.place_id,
                pes.synced_at,
                p.slug,
                p.name,
                p.status
             FROM place_external_sources pes
             INNER JOIN places p
                ON p.id = pes.place_id
             WHERE pes.source_provider = ?
               AND pes.source_external_id IN ('
            . $placeholders
            . ')'
        );

    $stmt->execute(
        $params
    );

    $lookup = [];

    foreach (
        $stmt->fetchAll(
            PDO::FETCH_ASSOC
        )
        ?: []
        as $row
    ) {
        $lookup[
            (string) $row[
                'source_external_id'
            ]
        ] =
            $row;
    }

    return $lookup;
}

function llama_ridb_catalog_url(
    array $filters
): string {
    $query =
        array_filter(
            [
                'q' =>
                    $filters['q']
                    ?? '',

                'state' =>
                    $filters['state']
                    ?? '',

                'type' =>
                    $filters['type']
                    ?? '',

                'reservable' =>
                    $filters['reservable']
                    ?? '',

                'page' =>
                    (int) (
                        $filters['page']
                        ?? 1
                    ),
            ],
            static fn (
                mixed $value
            ): bool =>
                $value !== ''
                && $value !== null
        );

    return
        '/ridb.php'
        . (
            $query
                ? '?'
                    . http_build_query(
                        $query
                    )
                : ''
        );
}
