<?php

declare(strict_types=1);

require_once __DIR__.'/ridb-catalog.php';

/**
 * Production/RIDB reconciliation.
 *
 * This table lives in the dedicated RIDB database. It is a disposable index
 * of how RIDB facilities relate to Llama Scout Places. RIDB remains the
 * source archive and place_external_sources remains the production authority.
 */

function llama_ridb_status_reconcile(
    PDO $ridbDb,
    PDO $mainDb
): array {
    $rows =
        $mainDb
            ->query(
                'SELECT
                    pes.source_external_id,
                    pes.place_id,
                    pes.source_updated_at,
                    pes.synced_at,
                    p.name,
                    p.slug,
                    p.state AS place_state,
                    p.city AS place_city,
                    p.status
                 FROM place_external_sources pes
                 INNER JOIN places p
                    ON p.id = pes.place_id
                 WHERE pes.source_provider = "ridb"
                   AND pes.source_type = "facility"
                 ORDER BY pes.source_external_id ASC'
            )
            ->fetchAll(
                PDO::FETCH_ASSOC
            )
            ?: [];

    // Import location enrichment was saved in the linked Place, but the
    // separate RIDB browse index previously never received it.
    $stateRepaired=llama_ridb_catalog_fill_linked_locations($ridbDb,$rows);

    $upsert =
        $ridbDb->prepare(
            'INSERT INTO ridb_llama_sync_status
            (
                ridb_facility_id,
                place_id,
                place_name,
                place_slug,
                place_status,
                production_source_updated_at,
                production_synced_at,
                ridb_source_updated_at,
                sync_status,
                checked_at
            )
            VALUES
            (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE
                place_id = VALUES(place_id),
                place_name = VALUES(place_name),
                place_slug = VALUES(place_slug),
                place_status = VALUES(place_status),
                production_source_updated_at =
                    VALUES(production_source_updated_at),
                production_synced_at =
                    VALUES(production_synced_at),
                ridb_source_updated_at =
                    VALUES(ridb_source_updated_at),
                sync_status =
                    VALUES(sync_status),
                checked_at =
                    UTC_TIMESTAMP()'
        );

    $sourceStmt =
        $ridbDb->prepare(
            'SELECT
                last_updated_date
             FROM ridb_facilities
             WHERE ridb_facility_id = ?
             LIMIT 1'
        );

    $seen = [];
    $current = 0;
    $updated = 0;
    $missing = 0;

    foreach ($rows as $row) {
        $facilityId =
            trim(
                (string) (
                    $row[
                        'source_external_id'
                    ]
                    ?? ''
                )
            );

        if ($facilityId === '') {
            continue;
        }

        $seen[$facilityId] =
            true;

        $sourceStmt->execute([
            $facilityId,
        ]);

        $ridbUpdated =
            $sourceStmt->fetchColumn();

        $ridbUpdated =
            $ridbUpdated === false
                ? null
                : trim(
                    (string) $ridbUpdated
                );

        $productionUpdated =
            trim(
                (string) (
                    $row[
                        'source_updated_at'
                    ]
                    ?? ''
                )
            );

        if (
            $ridbUpdated === null
            || $ridbUpdated === ''
        ) {
            $status =
                'missing_source';

            $missing++;
        } elseif (
            $productionUpdated === ''
            || strtotime($ridbUpdated)
                > strtotime($productionUpdated)
        ) {
            $status =
                'source_updated';

            $updated++;
        } else {
            $status =
                'current';

            $current++;
        }

        $upsert->execute([
            $facilityId,
            (int) (
                $row['place_id']
                ?? 0
            ),
            (string) (
                $row['name']
                ?? ''
            ),
            (string) (
                $row['slug']
                ?? ''
            ),
            (string) (
                $row['status']
                ?? ''
            ),
            $productionUpdated !== ''
                ? $productionUpdated
                : null,
            trim(
                (string) (
                    $row['synced_at']
                    ?? ''
                )
            ) ?: null,
            $ridbUpdated,
            $status,
        ]);
    }

    /*
     * Remove stale index rows when a production source link no longer exists.
     * This changes only the disposable reconciliation index.
     */
    $indexed =
        $ridbDb
            ->query(
                'SELECT ridb_facility_id
                 FROM ridb_llama_sync_status'
            )
            ->fetchAll(
                PDO::FETCH_COLUMN
            )
            ?: [];

    if ($indexed) {
        $delete =
            $ridbDb->prepare(
                'DELETE FROM ridb_llama_sync_status
                 WHERE ridb_facility_id = ?'
            );

        foreach ($indexed as $facilityId) {
            $facilityId =
                trim(
                    (string) $facilityId
                );

            if (
                $facilityId !== ''
                && !isset(
                    $seen[$facilityId]
                )
            ) {
                $delete->execute([
                    $facilityId,
                ]);
            }
        }
    }

    return [
        'imported' =>
            count($seen),
        'current' =>
            $current,
        'source_updated' =>
            $updated,
        'missing_source' =>
            $missing,
        'state_repaired' => $stateRepaired,
    ];
}

function llama_ridb_status_counts(
    PDO $ridbDb
): array {
    $facilities =
        (int) $ridbDb
            ->query(
                'SELECT COUNT(*)
                 FROM ridb_facilities'
            )
            ->fetchColumn();

    $imported =
        (int) $ridbDb
            ->query(
                'SELECT COUNT(*)
                 FROM ridb_llama_sync_status'
            )
            ->fetchColumn();

    $sourceUpdated =
        (int) $ridbDb
            ->query(
                'SELECT COUNT(*)
                 FROM ridb_llama_sync_status
                 WHERE sync_status = "source_updated"'
            )
            ->fetchColumn();

    $current =
        (int) $ridbDb
            ->query(
                'SELECT COUNT(*)
                 FROM ridb_llama_sync_status
                 WHERE sync_status = "current"'
            )
            ->fetchColumn();

    $missingSource =
        (int) $ridbDb
            ->query(
                'SELECT COUNT(*)
                 FROM ridb_llama_sync_status
                 WHERE sync_status = "missing_source"'
            )
            ->fetchColumn();

    return [
        'facilities' =>
            $facilities,
        'imported' =>
            $imported,
        'not_imported' =>
            max(
                0,
                $facilities - $imported
            ),
        'source_updated' =>
            $sourceUpdated,
        'current' =>
            $current,
        'missing_source' =>
            $missingSource,
    ];
}

function llama_ridb_status_filter(
    mixed $value
): string {
    $value =
        trim(
            (string) $value
        );

    return in_array(
        $value,
        [
            '',
            'not_imported',
            'imported',
            'source_updated',
            'current',
        ],
        true
    )
        ? $value
        : '';
}

/** Browser-only filters: the raw source mirror is never altered. */
function llama_ridb_browse_filters(array $input): array
{
    $letter=is_string($input['letter']??null)?strtoupper($input['letter']):'';
    if (!preg_match('/^(?:[A-Z]|#)$/D',$letter)) $letter='';
    $size=is_scalar($input['per_page']??null)?(int)$input['per_page']:50;
    return ['letter'=>$letter,'per_page'=>in_array($size,[25,50,100],true)?$size:50,
        'show_hidden'=>($input['show_hidden']??null)==='1' || ($input['show_hidden']??null)===1,
        'with_sites'=>($input['with_sites']??null)==='1' || ($input['with_sites']??null)===1];
}

function llama_ridb_browse_conditions(array $filters): array
{
    $where=[]; $params=[];
    if (empty($filters['show_hidden'])) {
        $where[]="(f.enabled IS NULL OR f.enabled <> 0)";
        $where[]="TRIM(COALESCE(f.facility_name,'')) <> ''";
        $where[]="LOWER(TRIM(f.facility_name)) NOT IN (LOWER(f.ridb_facility_id),LOWER(CONCAT('RIDB ',f.ridb_facility_id)))";
        $where[]="LOWER(f.facility_name) NOT LIKE '%(deactivated)%'";
        $where[]="LOWER(TRIM(f.facility_name)) NOT LIKE 'deactivated%'";
    }
    if (!empty($filters['with_sites'])) {
        $where[]='EXISTS (SELECT 1 FROM ridb_campsites c WHERE c.ridb_facility_id=f.ridb_facility_id)';
    }
    $letter=$filters['letter']??'';
    if ($letter==='#') {
        $where[]="UPPER(LEFT(TRIM(COALESCE(f.facility_name,'')),1)) NOT REGEXP '^[A-Z]$'";
    } elseif (is_string($letter) && preg_match('/^[A-Z]$/D',$letter)) {
        $where[]='UPPER(LEFT(TRIM(f.facility_name),1)) = ?';
        $params[]=$letter;
    }
    return [$where,$params];
}

/** Compact numbered navigation, including both endpoints. */
function llama_ridb_browse_page_numbers(int $page,int $pages): array
{
    $pages=max(1,$pages); $page=max(1,min($pages,$page));
    $visible=array_unique([1,...range(max(1,$page-2),min($pages,$page+2)),$pages]);
    sort($visible,SORT_NUMERIC);
    return $visible;
}

function llama_ridb_status_catalog_facilities(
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

    [$browseWhere,$params] = llama_ridb_browse_conditions($filters);
    $where = array_merge($where,$browseWhere);

    $q =
        trim(
            (string) (
                $filters['q']
                ?? ''
            )
        );

    if ($q !== '') {
        $where[] =
            '(
                f.facility_name LIKE ?
                OR f.ridb_facility_id LIKE ?
                OR f.description LIKE ?
            )';

        $search =
            '%' . $q . '%';

        array_push(
            $params,
            $search,
            $search,
            $search
        );
    }

    $state =
        trim(
            (string) (
                $filters['state']
                ?? ''
            )
        );

    if ($state === 'missing') {
        $where[] = "TRIM(COALESCE(f.state_code,''))=''";
    } elseif ($state !== '') {
        $where[] = 'UPPER(TRIM(f.state_code)) IN (?, ?)';
        $params[] = $state;
        $params[] = strtoupper(llama_ridb_catalog_state_options()[$state] ?? $state);
    }

    $type =
        trim(
            (string) (
                $filters['type']
                ?? ''
            )
        );

    if ($type !== '') {
        $where[] =
            'f.facility_type_description = ?';

        $params[] =
            $type;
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

    $status =
        llama_ridb_status_filter(
            $filters['status']
            ?? ''
        );

    if ($status === 'not_imported') {
        $where[] =
            's.ridb_facility_id IS NULL';
    } elseif ($status === 'imported') {
        $where[] =
            's.ridb_facility_id IS NOT NULL';
    } elseif ($status === 'source_updated') {
        $where[] =
            's.sync_status = "source_updated"';
    } elseif ($status === 'current') {
        $where[] =
            's.sync_status = "current"';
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
             LEFT JOIN ridb_llama_sync_status s
               ON s.ridb_facility_id =
                    f.ridb_facility_id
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
                f.first_seen_at,
                f.last_seen_at,

                s.place_id,
                s.place_name,
                s.place_slug,
                s.place_status,
                s.production_source_updated_at,
                s.production_synced_at,
                s.ridb_source_updated_at,
                s.sync_status,
                s.checked_at

             FROM ridb_facilities f
             LEFT JOIN ridb_llama_sync_status s
               ON s.ridb_facility_id =
                    f.ridb_facility_id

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

    $rows =
        $stmt->fetchAll(
            PDO::FETCH_ASSOC
        )
        ?: [];

    /*
     * Count campsites only for the facilities on the visible page. The former
     * correlated subquery could repeatedly probe ridb_campsites while sorting
     * the catalog.
     */
    $facilityIds =
        array_values(
            array_filter(
                array_map(
                    static fn (
                        array $row
                    ): string =>
                        trim(
                            (string) (
                                $row['ridb_facility_id']
                                ?? ''
                            )
                        ),
                    $rows
                ),
                static fn (
                    string $value
                ): bool =>
                    $value !== ''
            )
        );

    $campsiteCounts = [];

    if ($facilityIds) {
        $placeholders =
            implode(
                ',',
                array_fill(
                    0,
                    count($facilityIds),
                    '?'
                )
            );

        $countVisible =
            $ridbDb->prepare(
                'SELECT
                    ridb_facility_id,
                    COUNT(*) AS campsite_count
                 FROM ridb_campsites
                 WHERE ridb_facility_id IN ('
                . $placeholders
                . ')
                 GROUP BY ridb_facility_id'
            );

        $countVisible->execute(
            $facilityIds
        );

        foreach (
            $countVisible->fetchAll(
                PDO::FETCH_ASSOC
            )
            ?: []
            as $countRow
        ) {
            $campsiteCounts[
                (string) (
                    $countRow['ridb_facility_id']
                    ?? ''
                )
            ] =
                (int) (
                    $countRow['campsite_count']
                    ?? 0
                );
        }
    }

    foreach ($rows as &$row) {
        $facilityId =
            (string) (
                $row['ridb_facility_id']
                ?? ''
            );

        $row['cached_campsite_count'] =
            $campsiteCounts[$facilityId]
            ?? 0;
    }
    unset($row);

    return [
        'rows' =>
            $rows,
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

function llama_ridb_status_catalog_url(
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
                'status' =>
                    $filters['status']
                    ?? '',
                'page' =>
                    (int) (
                        $filters['page']
                        ?? 1
                    ),
                'letter' => $filters['letter'] ?? '',
                'per_page' => (int) ($filters['per_page'] ?? 50),
                'show_hidden' => !empty($filters['show_hidden']) ? '1' : '',
                'with_sites' => !empty($filters['with_sites']) ? '1' : '',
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
