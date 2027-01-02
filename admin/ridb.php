<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/ridb.php';
require_once dirname(__DIR__) . '/app/ridb-catalog.php';
require_once dirname(__DIR__) . '/app/ridb-mirror.php';
require_once dirname(__DIR__) . '/app/ridb-campsite-extract.php';
require_once dirname(__DIR__) . '/app/ridb-status.php';
require_once dirname(__DIR__) . '/app/ridb-refresh-worker.php';

$adminUser =
    moderation_require_admin();

$adminPageTitle =
    'Recreation.gov / RIDB';

$adminPageEyebrow =
    'Map Data';

$adminActiveNav =
    'ridb';

$notice = '';
$error = '';

$mirrorAutoRunning = false;
$mirrorAutoFeed = '';

$extractAutoRunning = false;

$ridbTabs = [
    'facilities' => 'Facilities',
    'sync' => 'Campground Sync',
    'feed' => 'Facility Feed',
    'maintenance' => 'Maintenance',
];
$ridbTab = $_GET['tab'] ?? (isset($_GET['source_change']) || isset($_GET['source_q']) ? 'feed' : 'facilities');
$ridbTab = is_string($ridbTab) && isset($ridbTabs[$ridbTab]) ? $ridbTab : 'facilities';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $requestedAction = (string) ($_POST['action'] ?? '');
    if (in_array($requestedAction, ['facility_refresh_start','facility_refresh_once','facility_refresh_tick','facility_refresh_stop','catalog_sync','catalog_restart'], true)) {
        $ridbTab = 'feed';
    } elseif (str_starts_with($requestedAction, 'mirror_') || str_starts_with($requestedAction, 'extract_')
        || in_array($requestedAction, ['repair_state_index','reconcile_status','test_api'], true)) {
        $ridbTab = 'maintenance';
    }
}

try {
    $ridbDb =
        ridb_db();

    $ridbDb->query(
        'SELECT 1'
    );
} catch (Throwable $exception) {
    $ridbDb = null;

    $error =
        'RIDB database connection failed: '
        . $exception->getMessage();
}

if (
    ($_SERVER['REQUEST_METHOD'] ?? '')
    === 'POST'
    && $ridbDb instanceof PDO
) {
    if (
        !moderation_verify_csrf(
            (string) (
                $_POST['csrf_token']
                ?? ''
            )
        )
    ) {
        $error =
            'Your session token expired. Reload and try again.';
    } else {
        $action =
            trim(
                (string) (
                    $_POST['action']
                    ?? ''
                )
            );

        try {
            @set_time_limit(45);
            if (in_array($action,['mirror_auto_start','mirror_auto_tick','mirror_single_batch','extract_auto_start','extract_auto_tick','extract_run_once','repair_state_index'],true)
                && llama_ridb_refresh_active($ridbDb)) {
                throw new RuntimeException('Finish the facility source refresh before running another catalog maintenance job.');
            }


            /*
             * =========================================================
             * LOSSLESS GLOBAL MIRROR
             * =========================================================
             */
            if (
                in_array(
                    $action,
                    [
                        'mirror_auto_start',
                        'mirror_auto_tick',
                    ],
                    true
                )
            ) {
                $requestedFeed =
                    trim(
                        (string) (
                            $_POST['feed']
                            ?? ''
                        )
                    );

                $mirrorAutoFeed =
                    $requestedFeed !== ''
                        ? $requestedFeed
                        : (
                            llama_ridb_mirror_first_incomplete_feed(
                                $ridbDb
                            )
                            ?? ''
                        );

                if (
                    $mirrorAutoFeed !== ''
                    && isset(
                        llama_ridb_mirror_feeds()[
                            $mirrorAutoFeed
                        ]
                    )
                ) {
                    $feeds =
                        llama_ridb_mirror_feeds();

                    $result =
                        llama_ridb_mirror_sync_feed_batch(
                            $ridbDb,
                            $mirrorAutoFeed,
                            500
                        );

                    $notice =
                        number_format(
                            (int) (
                                $result['seen']
                                ?? 0
                            )
                        )
                        . ' '
                        . $feeds[
                            $mirrorAutoFeed
                        ]['label']
                        . ' records processed. Offset '
                        . number_format(
                            (int) (
                                $result['next_offset']
                                ?? 0
                            )
                        )
                        . '.';

                    if (
                        !empty(
                            $result['complete']
                        )
                    ) {
                        $nextFeed =
                            llama_ridb_mirror_first_incomplete_feed(
                                $ridbDb
                            );

                        if ($nextFeed !== null) {
                            $mirrorAutoFeed =
                                $nextFeed;

                            $mirrorAutoRunning =
                                true;

                            $notice .=
                                ' That feed is complete. The next feed starts after the 3-second pause.';
                        } else {
                            $mirrorAutoFeed = '';
                            $mirrorAutoRunning =
                                false;

                            $notice .=
                                ' Every global RIDB mirror feed is complete.';
                        }
                    } else {
                        $mirrorAutoRunning =
                            true;
                    }
                }

            } elseif (
                $action
                === 'mirror_single_batch'
            ) {
                $feed =
                    trim(
                        (string) (
                            $_POST['feed']
                            ?? ''
                        )
                    );

                $feeds =
                    llama_ridb_mirror_feeds();

                if (!isset($feeds[$feed])) {
                    throw new InvalidArgumentException(
                        'Unknown RIDB mirror feed.'
                    );
                }

                $result =
                    llama_ridb_mirror_sync_feed_batch(
                        $ridbDb,
                        $feed,
                        500
                    );

                $notice =
                    number_format(
                        (int) (
                            $result['seen']
                            ?? 0
                        )
                    )
                    . ' '
                    . $feeds[$feed]['label']
                    . ' records processed. Offset '
                    . number_format(
                        (int) (
                            $result['next_offset']
                            ?? 0
                        )
                    )
                    . '.';

            } elseif (
                $action
                === 'mirror_stop'
            ) {
                $notice =
                    'Automatic RIDB mirror synchronization stopped.';

            /*
             * =========================================================
             * CAMPSITE EMBEDDED DETAIL EXTRACTION
             * =========================================================
             */
            } elseif (
                in_array(
                    $action,
                    [
                        'extract_auto_start',
                        'extract_auto_tick',
                        'extract_run_once',
                    ],
                    true
                )
            ) {
                $result =
                    llama_ridb_campsite_extract_batch(
                        $ridbDb,
                        100
                    );

                $notice =
                    number_format(
                        (int) (
                            $result['seen']
                            ?? 0
                        )
                    )
                    . ' campsites processed, '
                    . number_format(
                        (int) (
                            $result['attributes']
                            ?? 0
                        )
                    )
                    . ' attributes, '
                    . number_format(
                        (int) (
                            $result['equipment']
                            ?? 0
                        )
                    )
                    . ' equipment records, and '
                    . number_format(
                        (int) (
                            $result['media']
                            ?? 0
                        )
                    )
                    . ' campsite media rows extracted.';

                $extractAutoRunning =
                    in_array(
                        $action,
                        [
                            'extract_auto_start',
                            'extract_auto_tick',
                        ],
                        true
                    )
                    && empty(
                        $result['complete']
                    );

                if (
                    !empty(
                        $result['complete']
                    )
                ) {
                    $notice .=
                        ' Campsite detail extraction is complete.';
                }

            } elseif (
                $action
                === 'extract_stop'
            ) {
                $notice =
                    'Automatic campsite detail extraction stopped.';

            /*
             * =========================================================
             * FACILITY SOURCE REFRESH
             * =========================================================
             */
            } elseif (in_array($action,['facility_refresh_start','facility_refresh_once','catalog_sync','catalog_restart'],true)) {
                $refresh = llama_ridb_refresh_queue($ridbDb);
                $notice = 'Facility source refresh queued for the server. Existing cached facilities and saved progress are retained.';

            } elseif ($action === 'facility_refresh_tick') {
                // Old cached browser tabs may still post ticks. Never process
                // facilities inside the web request.
                $notice = 'Facility refresh is now server-owned. This page only displays progress.';

            } elseif ($action === 'facility_refresh_stop') {
                $refresh=llama_ridb_refresh_active($ridbDb);
                if ($refresh) llama_ridb_refresh_request_pause((int)$refresh['id']);
                $notice = 'Pause requested. The current source page can finish; progress is saved.';

            /*
             * =========================================================
             * NORMALIZED FACILITY CATALOG
             * =========================================================
             */
            } elseif ($action === 'repair_state_index') {
                $repaired = llama_ridb_catalog_repair_state_index($ridbDb);
                $repaired += llama_ridb_catalog_repair_linked_state_index($ridbDb,db());
                $notice = number_format($repaired).' facilities assigned a state from cached RIDB addresses or exactly linked Places. No downloads required.';
            } elseif (
                $action
                === 'reconcile_status'
            ) {
                $result =
                    llama_ridb_status_reconcile(
                        $ridbDb,
                        db()
                    );

                $notice =
                    number_format(
                        (int) (
                            $result['imported']
                            ?? 0
                        )
                    )
                    . ' imported RIDB facilities reconciled. '
                    . number_format(
                        (int) (
                            $result['source_updated']
                            ?? 0
                        )
                    )
                    . ' have newer RIDB source data available.';

            } elseif (
                $action
                === 'test_api'
            ) {
                llama_ridb_request(
                    '/facilities',
                    [
                        'limit' => 1,
                        'offset' => 0,
                    ]
                );

                $notice =
                    'RIDB API connection succeeded.';
            }

        } catch (Throwable $exception) {
            $mirrorAutoRunning = false;
            $mirrorAutoFeed = '';
            $extractAutoRunning = false;

            $error =
                $exception->getMessage();
        }
    }
}

/*
 * =========================================================
 * DASHBOARD DATA
 * =========================================================
 */

$mirrorFeeds =
    llama_ridb_mirror_feeds();

$mirrorCounts = [];
$mirrorStates = [];
$firstIncompleteMirror = null;

$extractState = [];
$extractCounts = [
    'total_campsites' => 0,
    'attributes' => 0,
    'equipment' => 0,
    'media' => 0,
];

$catalogCounts = [
    'facilities' => 0,
    'campsites' => 0,
    'attributes' => 0,
];


$filters =
    llama_ridb_catalog_filter(
        $_GET
    );

$filters = array_merge($filters,llama_ridb_browse_filters($_GET));
$filters['status'] =
    llama_ridb_status_filter(
        $_GET['status']
        ?? ''
    );

$catalog = [
    'rows' => [],
    'total' => 0,
    'page' => 1,
    'pages' => 1,
];

$types = [];
$states = llama_ridb_catalog_state_options();
$indexedStates = [];
$importedLookup = [];

$refreshLatest = null;
$refreshStatus = llama_ridb_refresh_describe(null,[],null,false,time());
$refreshChanges = [];
$refreshChangeTotal = 0;
$refreshChangePage = 1;
$refreshChangePages = 1;
$refreshChangePageSize = 50;
$refreshChangeType = trim((string) ($_GET['source_change'] ?? ''));
$refreshChangeQuery = trim((string) ($_GET['source_q'] ?? ''));

$statusCounts = [
    'facilities' => 0,
    'imported' => 0,
    'not_imported' => 0,
    'source_updated' => 0,
    'current' => 0,
    'missing_source' => 0,
];

if ($ridbDb instanceof PDO) {
    try {
        /*
         * Performance rule:
         * normal RIDB page loads must not rescan the large raw mirror tables.
         * Use the already-maintained sync-state counters for dashboard status.
         */
        if ($ridbTab === 'maintenance') {
            foreach (
                $mirrorFeeds
                as $feed => $definition
            ) {
                $mirrorStates[$feed] =
                    llama_ridb_mirror_sync_state(
                        $ridbDb,
                        $feed,
                        $definition['endpoint']
                    );

                $mirrorCounts[$feed] =
                    (int) (
                        $mirrorStates[$feed]['total_stored']
                        ?? 0
                    );
            }

            $firstIncompleteMirror =
                llama_ridb_mirror_first_incomplete_feed(
                    $ridbDb
                );

            $extractState =
                llama_ridb_campsite_extract_state(
                    $ridbDb
                );

            /*
             * The extractor state already tracks processed/stored totals. Exact
             * per-kind counts are diagnostics, not something worth scanning the
             * raw mirror for on every navigation request.
             */
            $extractCounts = [
                'total_campsites' =>
                    (int) (
                        $mirrorStates['campsites']['total_seen']
                        ?? $mirrorStates['campsites']['total_stored']
                        ?? 0
                    ),
                'attributes' =>
                    (int) (
                        $extractState['total_stored']
                        ?? 0
                    ),
                'equipment' => 0,
                'media' => 0,
            ];

        }

        if ($ridbTab === 'feed') {
            $refreshLatest = llama_ridb_refresh_latest($ridbDb);
            $refreshStatus = llama_ridb_refresh_status($ridbDb);

            if ($refreshLatest && ($refreshLatest['status'] ?? '') === 'complete') {
                $changePage = llama_ridb_refresh_change_page($ridbDb, (int) $refreshLatest['id'],
                    $refreshChangeType, $refreshChangeQuery, max(1, (int) ($_GET['source_page'] ?? 1)), $refreshChangePageSize);
                $refreshChanges = $changePage['rows'];
                $refreshChangeTotal = $changePage['total'];
                $refreshChangePage = $changePage['page'];
                $refreshChangePages = $changePage['pages'];
            }
        }

        if ($ridbTab === 'maintenance') {
            $statusCounts =
                llama_ridb_status_counts(
                    $ridbDb
                );

            $catalogCounts = [
                'facilities' =>
                    (int) (
                        $statusCounts['facilities']
                        ?? 0
                    ),
                'campsites' => 0,
                'attributes' => 0,
            ];

        }
        if ($ridbTab === 'facilities') {
            $catalog =
                llama_ridb_status_catalog_facilities(
                    $ridbDb,
                    $filters,
                    $filters['per_page']
                );

            $types =
                llama_ridb_catalog_distinct_types(
                    $ridbDb
                );

            $indexedStates =
                llama_ridb_catalog_distinct_states(
                    $ridbDb
                );

            $importedLookup =
                llama_ridb_catalog_imported_lookup(
                    db(),
                    array_column(
                        $catalog['rows'],
                        'ridb_facility_id'
                    )
                );
        }

    } catch (Throwable $exception) {
        if ($error === '') {
            $error =
                $exception->getMessage();
        }
    }
}

if ($ridbTab === 'facilities') $filters['page'] = (int)$catalog['page'];
$feedPageUrl = static fn(int $page): string => '/ridb.php?' . http_build_query(array_filter([
    'tab' => 'feed', 'source_change' => $refreshChangeType, 'source_q' => $refreshChangeQuery, 'source_page' => $page,
], static fn($value) => $value !== ''));
$mirrorCompleteCount = 0;

foreach ($mirrorStates as $state) {
    if (
        (int) (
            $state['complete']
            ?? 0
        ) === 1
    ) {
        $mirrorCompleteCount++;
    }
}

$mirrorAllComplete =
    $mirrorFeeds
    && $mirrorCompleteCount
        === count($mirrorFeeds);

$extractProcessed =
    (int) (
        $extractState['total_seen']
        ?? 0
    );

$extractTotal =
    (int) (
        $extractCounts['total_campsites']
        ?? 0
    );

$extractPercent =
    $extractTotal > 0
        ? min(
            100,
            (int) floor(
                (
                    $extractProcessed
                    / $extractTotal
                )
                * 100
            )
        )
        : 0;

require __DIR__ . '/_header.php';
?>

<?php if ($notice !== ''): ?>
<section class="admin-panel">
    <div
        class="admin-user-notice is-success"
        role="status"
    >
        <?= moderation_e($notice) ?>
    </div>
</section>
<?php endif; ?>

<?php if ($error !== ''): ?>
<section class="admin-panel">
    <div
        class="admin-user-notice is-error"
        role="alert"
    >
        <?= moderation_e($error) ?>
    </div>
</section>
<?php endif; ?>

<nav class="ridb-workflow-tabs" aria-label="RIDB workflows">
    <?php foreach ($ridbTabs as $key => $label): ?>
        <a class="admin-button <?= $ridbTab === $key ? '' : 'is-secondary' ?>" <?= $ridbTab === $key ? 'aria-current="page"' : '' ?>
            href="<?= moderation_e($key === 'facilities' ? llama_ridb_status_catalog_url($filters) : llama_ridb_status_catalog_url($filters) . '&tab=' . $key) ?>"><?= moderation_e($label) ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($ridbTab === 'facilities'): ?>
<section class="admin-panel" id="ridb-catalog">
<header class="admin-panel-header">
    <div>
        <p>Reference database · RIDB catalog</p>
        <h2>
            <?= number_format(
                (int) (
                    $catalog['total']
                    ?? 0
                )
            ) ?>
            matching facilities
        </h2>
    </div>
</header>


<form
    class="admin-user-action-box ridb-catalog-filters"
    method="get"
    action="/ridb.php"
>
<input type="hidden" name="letter" value="<?= moderation_e($filters['letter']) ?>">
<div class="admin-integration-summary">
<label>
    <span>Search</span>
    <input
        type="search"
        name="q"
        value="<?= moderation_e(
            (string) (
                $filters['q']
                ?? ''
            )
        ) ?>"
        placeholder="Campground, facility name, RIDB ID..."
    >
</label>

<label>
    <span>State</span>
    <select name="state">
        <option value="">
            All states
        </option>

        <option value="missing" <?= ($filters['state']??'')==='missing'?'selected':'' ?>>Missing state</option>
        <?php foreach ($states as $state=>$stateName): ?>
            <option
                value="<?= moderation_e(
                    (string) $state
                ) ?>"
                <?= (
                    $filters['state']
                    ?? ''
                ) === $state
                    ? 'selected'
                    : '' ?>
            >
                <?= moderation_e($stateName.' ('.$state.')') ?>
            </option>
        <?php endforeach; ?>
    </select>
</label>

<label>
    <span>Facility type</span>
    <select name="type">
        <option value="">
            All facility types
        </option>

        <?php foreach ($types as $type): ?>
            <option
                value="<?= moderation_e(
                    (string) $type
                ) ?>"
                <?= (
                    $filters['type']
                    ?? ''
                ) === $type
                    ? 'selected'
                    : '' ?>
            >
                <?= moderation_e(
                    (string) $type
                ) ?>
            </option>
        <?php endforeach; ?>
    </select>
</label>

<label>
    <span>Reservable</span>
    <select name="reservable">
        <option value="">All</option>
        <option
            value="yes"
            <?= (
                $filters['reservable']
                ?? ''
            ) === 'yes'
                ? 'selected'
                : '' ?>
        >
            Yes
        </option>
        <option
            value="no"
            <?= (
                $filters['reservable']
                ?? ''
            ) === 'no'
                ? 'selected'
                : '' ?>
        >
            No / unknown
        </option>
    </select>
</label>

<label>
    <span>Llama Scout status</span>
    <select name="status">
        <option value="">
            All source records
        </option>

        <option
            value="not_imported"
            <?= (
                $filters['status']
                ?? ''
            ) === 'not_imported'
                ? 'selected'
                : '' ?>
        >
            Not imported
        </option>

        <option
            value="imported"
            <?= (
                $filters['status']
                ?? ''
            ) === 'imported'
                ? 'selected'
                : '' ?>
        >
            Imported
        </option>

        <option
            value="source_updated"
            <?= (
                $filters['status']
                ?? ''
            ) === 'source_updated'
                ? 'selected'
                : '' ?>
        >
            Source updated
        </option>

        <option
            value="current"
            <?= (
                $filters['status']
                ?? ''
            ) === 'current'
                ? 'selected'
                : '' ?>
        >
            Imported and current
        </option>
    </select>
</label>
<label><span>Results per page</span><select name="per_page">
    <?php foreach ([25,50,100] as $size): ?><option value="<?= $size ?>" <?= $filters['per_page']===$size?'selected':'' ?>><?= $size ?></option><?php endforeach; ?>
</select></label>
<label><span><input type="checkbox" name="show_hidden" value="1" <?= $filters['show_hidden']?'checked':'' ?>> Show disabled and unnamed records</span></label>
<label><span><input type="checkbox" name="with_sites" value="1" <?= $filters['with_sites']?'checked':'' ?>> Only facilities with cached Sites</span></label>
</div>

<div class="admin-user-form-actions">
    <button
        class="admin-button"
        type="submit"
    >
        Apply filters
    </button>

    <a
        class="admin-button is-secondary"
        href="/ridb.php"
    >
        Clear filters
    </a>
</div>
</form>
<?php if (!$indexedStates): ?><p role="status">No states are indexed yet. <a href="/ridb.php?tab=maintenance">Repair the state index in Maintenance.</a></p><?php endif; ?>

<nav aria-label="Browse facilities alphabetically" class="admin-user-form-actions" style="flex-wrap:wrap;gap:4px">
    <?php foreach (['',...range('A','Z'),'#'] as $letter): ?>
        <a class="admin-button <?= $filters['letter']===$letter?'':'is-secondary' ?>"
            <?= $filters['letter']===$letter?'aria-current="true"':'' ?>
            href="<?= moderation_e(llama_ridb_status_catalog_url(array_replace($filters,['letter'=>$letter,'page'=>1]))) ?>"><?= moderation_e($letter===''?'All':$letter) ?></a>
    <?php endforeach; ?>
</nav>
<?php require __DIR__ . '/partials/ridb-catalog-pagination.php'; ?>
</section>

<section class="admin-panel ridb-results">
<?php if (
    empty(
        $catalog['rows']
    )
): ?>
    <div class="admin-empty-state">
        <h3>No matching RIDB facilities are cached yet.</h3>
    </div>
<?php else: ?>

<form
    method="post"
    action="/ridb-import.php"
>
<input
    type="hidden"
    name="csrf_token"
    value="<?= moderation_e(
        moderation_csrf_token()
    ) ?>"
>
<input
    type="hidden"
    name="return_url"
    value="<?= moderation_e(
        llama_ridb_status_catalog_url(
            $filters
        )
    ) ?>"
>

<div class="admin-user-form-actions">
    <button
        class="admin-button"
        type="submit"
    >
        Import / synchronize selected
    </button>
</div>

<div class="admin-integration-table-wrap">
<table class="admin-integration-table ridb-facility-table">
<thead>
<tr>
    <th>Select</th>
    <th>Facility</th>
    <th>Type</th>
    <th>Location</th>
    <th>Reservable</th>
    <th>Cached sites</th>
    <th>Llama Scout</th>
    <th>Action</th>
</tr>
</thead>
<tbody>

<?php foreach (
    $catalog['rows']
    as $row
): ?>
<?php
$facilityId =
    (string) (
        $row['ridb_facility_id']
        ?? ''
    );

$imported =
    $importedLookup[
        $facilityId
    ]
    ?? null;
?>
<tr>
<td data-label="Select">
    <input
        type="checkbox"
        name="facility_ids[]"
        value="<?= moderation_e(
            $facilityId
        ) ?>"
    >
</td>

<td data-label="Facility">
    <strong>
        <?= moderation_e(
            (string) (
                $row['facility_name']
                ?? 'Unnamed facility'
            )
        ) ?>
    </strong>
    <small>
        RIDB <?= moderation_e($facilityId) ?>
    </small>
</td>

<td data-label="Type">
    <?= moderation_e(
        (string) (
            $row[
                'facility_type_description'
            ]
            ?? ''
        )
    ) ?>
</td>

<td data-label="Location">
    <?php
    $location =
        array_filter(
            [
                trim(
                    (string) (
                        $row['city']
                        ?? ''
                    )
                ),
                trim(
                    (string) (
                        $row['state_code']
                        ?? ''
                    )
                ),
            ]
        );
    ?>
    <?= $location
        ? moderation_e(
            implode(
                ', ',
                $location
            )
        )
        : '<span class="ridb-not-indexed">Not indexed</span>' ?>
</td>

<td data-label="Reservable">
    <?= (int) (
        $row['reservable']
        ?? 0
    ) === 1
        ? 'Yes'
        : 'No / unknown' ?>
</td>

<td data-label="Cached sites">
    <?= number_format(
        (int) (
            $row[
                'cached_campsite_count'
            ]
            ?? 0
        )
    ) ?>
</td>

<td data-label="Llama Scout">
    <?php
    $syncStatus =
        trim(
            (string) (
                $row['sync_status']
                ?? ''
            )
        );

    $statusPlaceId =
        (int) (
            $row['place_id']
            ?? (
                $imported['place_id']
                ?? 0
            )
        );
    ?>

    <?php if ($statusPlaceId > 0): ?>
        <strong>
            <?= $syncStatus === 'source_updated'
                ? 'Source updated'
                : ($syncStatus === 'current' ? 'Imported · current' : 'Imported') ?>
        </strong>

        <small>
            Place #
            <?= number_format(
                $statusPlaceId
            ) ?>
        </small>


    <?php else: ?>
        Not imported
    <?php endif; ?>
</td>

<td data-label="Action">
    <div class="ridb-row-actions">
        <a
            class="admin-button is-secondary"
            href="/ridb-facility.php?id=<?= rawurlencode($facilityId) ?>&amp;return_url=<?= rawurlencode(llama_ridb_status_catalog_url($filters)) ?>"
            target="_blank" rel="noopener"
        >
            Inspect
        </a>
        <a class="admin-button is-secondary" href="/ridb-duplicates.php?id=<?= rawurlencode($facilityId) ?>">Find duplicates</a>

        <?php if ($imported): ?>
            <a
                class="admin-button"
                href="https://llamascout.com/place.php?slug=<?= rawurlencode(
                    (string) (
                        $imported['slug']
                        ?? ''
                    )
                ) ?>"
                target="_blank"
                rel="noopener"
            >
                Open Place
            </a>
        <?php endif; ?>
    </div>
</td>
</tr>
<?php endforeach; ?>

</tbody>
</table>
</div>

<div class="admin-user-form-actions">
    <button
        class="admin-button"
        type="submit"
    >
        Import / synchronize selected
    </button>
</div>
</form>

<?php require __DIR__ . '/partials/ridb-catalog-pagination.php'; ?>

<?php endif; ?>
</section>

<?php elseif ($ridbTab === 'sync'): ?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Recreation.gov</p><h2>Linked Campground Sync</h2></div></header>
    <form method="post" action="/recreation-sync.php" data-recreation-sync="batch">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <input type="hidden" name="batch" value="queue">
        <button class="admin-button is-secondary" type="submit">Sync all linked campgrounds</button>
        <p role="status">Fill missing seasons, rates and amenities and refresh availability across all states. This includes campgrounds outside the current filters.</p>
        <div data-review></div>
    </form>
</section>
<script defer src="<?= moderation_e($siteUrl . '/js/admin/recreation-sync.js') ?>?v=<?= (int) filemtime(dirname(__DIR__) . '/js/admin/recreation-sync.js') ?>"></script>

<?php elseif ($ridbTab === 'feed'): ?>
<section class="admin-panel" id="ridb-facility-refresh" data-ridb-refresh-monitor data-refresh-active="<?= $refreshStatus['active']?'1':'0' ?>">
<header class="admin-panel-header">
    <div><p>Recreation.gov facility feed</p><h2>Facility Source Refresh</h2></div>
    <span class="admin-status-pill" data-ridb-refresh-state><?= moderation_e(ucfirst((string)$refreshStatus['state'])) ?></span>
</header>

<div class="admin-integration-summary">
    <div><strong data-ridb-refresh-count="seen"><?= number_format($refreshStatus['seen']) ?></strong><span>Facilities seen</span></div>
    <div><strong data-ridb-refresh-count="baseline"><?= number_format($refreshStatus['baseline']) ?></strong><span>Previous catalog</span></div>
    <div><strong data-ridb-refresh-count="new"><?= number_format($refreshStatus['new']) ?></strong><span>New facilities</span></div>
    <div><strong data-ridb-refresh-count="changed"><?= number_format($refreshStatus['changed']) ?></strong><span>Source changed</span></div>
    <div><strong data-ridb-refresh-count="missing"><?= number_format($refreshStatus['missing']) ?></strong><span>Missing from source</span></div>
    <div><strong data-ridb-refresh-count="unchanged"><?= number_format($refreshStatus['unchanged']) ?></strong><span>Unchanged</span></div>
</div>

<div class="admin-user-action-box">
    <p>The server checks the facility catalog in saved batches. You can close this page. Existing Places are not deleted or changed by a catalog refresh.</p>
    <p role="status" aria-live="polite" data-ridb-refresh-message><?= moderation_e($refreshStatus['message']) ?></p>
    <p><small>Last source checkpoint: <span data-ridb-refresh-checkpoint><?= moderation_e((string)($refreshStatus['updated_at']??'Not yet')) ?></span></small></p>
    <div class="admin-user-form-actions">
        <form method="post" data-ridb-refresh-start <?= $refreshStatus['active']&&!$refreshStatus['paused']?'hidden':'' ?>>
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="action" value="facility_refresh_start">
            <button class="admin-button" type="submit" data-ridb-refresh-start-label><?= $refreshStatus['active']?'Resume facility refresh':'Start facility source refresh' ?></button>
        </form>
        <form method="post" data-ridb-refresh-pause <?= !$refreshStatus['active']||$refreshStatus['paused']?'hidden':'' ?>>
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="action" value="facility_refresh_stop">
            <button class="admin-button is-secondary" type="submit">Pause after current page</button>
        </form>
        <a class="admin-button is-secondary" href="/ridb.php?status=not_imported">Browse unimported facilities</a>
        <a class="admin-button is-secondary" href="/ridb.php?tab=feed&source_change=new" data-ridb-refresh-results <?= $refreshStatus['state']!=='complete'?'hidden':'' ?>>View new facilities</a>
    </div>
</div>
<script defer src="<?= moderation_e($siteUrl . '/js/admin/ridb-refresh-monitor.js') ?>?v=<?= (int)filemtime(dirname(__DIR__).'/js/admin/ridb-refresh-monitor.js') ?>"></script>

<?php if ($refreshLatest && ($refreshLatest['status'] ?? '') === 'complete'): ?>
<form class="admin-user-action-box ridb-feed-filters" method="get" action="/ridb.php">
    <input type="hidden" name="tab" value="feed">
    <div class="admin-integration-summary">
        <label><span>Source change</span><select name="source_change">
            <option value="">All changes</option>
            <option value="new" <?= $refreshChangeType === 'new' ? 'selected' : '' ?>>New</option>
            <option value="changed" <?= $refreshChangeType === 'changed' ? 'selected' : '' ?>>Changed</option>
            <option value="missing" <?= $refreshChangeType === 'missing' ? 'selected' : '' ?>>Missing</option>
        </select></label>
        <label><span>Search changes</span><input type="search" name="source_q" value="<?= moderation_e($refreshChangeQuery) ?>" placeholder="Facility name or RIDB ID"></label>
    </div>
    <div class="admin-user-form-actions"><button class="admin-button" type="submit">Filter source changes</button><a class="admin-button is-secondary" href="/ridb.php?tab=feed">Clear</a></div>
</form>

<p role="status"><?= number_format($refreshChangeTotal) ?> matching source changes · Page <?= $refreshChangePage ?> of <?= $refreshChangePages ?></p>
<?php if ($refreshChanges): ?>
<div class="admin-integration-table-wrap"><table class="admin-integration-table"><thead><tr><th>Change</th><th>Facility</th><th>Type</th><th>Location</th><th>RIDB updated</th><th></th></tr></thead><tbody>
<?php foreach ($refreshChanges as $change): ?>
<tr>
<td data-label="Change"><strong><?= moderation_e(ucfirst((string) ($change['change_type'] ?? ''))) ?></strong></td>
<td data-label="Facility"><strong><?= moderation_e((string) ($change['facility_name'] ?: $change['ridb_facility_id'])) ?></strong><small>RIDB <?= moderation_e((string) ($change['ridb_facility_id'] ?? '')) ?></small></td>
<td data-label="Type"><?= moderation_e((string) ($change['facility_type_description'] ?? '')) ?></td>
<td data-label="Location"><?= moderation_e(trim(implode(', ', array_filter([(string) ($change['city'] ?? ''), (string) ($change['state_code'] ?? '')])))) ?></td>
<td data-label="RIDB updated"><?= moderation_e((string) ($change['source_last_updated'] ?? '')) ?></td>
<td data-label="Action"><a class="admin-button is-secondary" href="/ridb-facility.php?id=<?= rawurlencode((string) ($change['ridb_facility_id'] ?? '')) ?>&amp;return_url=<?= rawurlencode($feedPageUrl($refreshChangePage)) ?>" target="_blank" rel="noopener">Inspect</a></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<nav class="admin-user-form-actions ridb-pagination" aria-label="Facility feed pages">
    <?php if ($refreshChangePage > 1): ?><a class="admin-button is-secondary" href="<?= moderation_e($feedPageUrl($refreshChangePage - 1)) ?>">Previous</a><?php endif; ?>
    <?php $last = 0; foreach (llama_ridb_browse_page_numbers($refreshChangePage, $refreshChangePages) as $number): ?>
        <?php if ($last && $number > $last + 1): ?><span aria-hidden="true">…</span><?php endif; ?>
        <?php if ($number === $refreshChangePage): ?><span class="admin-button" aria-current="page"><?= $number ?></span>
        <?php else: ?><a class="admin-button is-secondary" href="<?= moderation_e($feedPageUrl($number)) ?>" aria-label="Page <?= $number ?>"><?= $number ?></a><?php endif; ?>
    <?php $last = $number; endforeach; ?>
    <?php if ($refreshChangePage < $refreshChangePages): ?><a class="admin-button is-secondary" href="<?= moderation_e($feedPageUrl($refreshChangePage + 1)) ?>">Next</a><?php endif; ?>
</nav>
<?php else: ?>
<div class="admin-empty-state"><p>No source changes match these filters.</p></div>
<?php endif; ?>
<?php endif; ?>
</section>

<?php elseif ($ridbTab === 'maintenance'): ?>
<section class="admin-panel" id="ridb-maintenance">
<header class="admin-panel-header">
    <div>
        <p>RIDB control center</p>
        <h2>RIDB Maintenance</h2>
    </div>

    <span class="admin-status-pill">
        <?= $mirrorAllComplete
            ? 'Source mirror complete'
            : 'Source mirror incomplete' ?>
    </span>
</header>

<div class="admin-integration-summary">
    <div>
        <strong>
            <?= number_format(
                (int) (
                    $statusCounts['facilities']
                    ?? 0
                )
            ) ?>
        </strong>
        <span>Mirrored facilities</span>
    </div>

    <div>
        <strong>
            <?= number_format(
                (int) (
                    $mirrorCounts['campsites']
                    ?? 0
                )
            ) ?>
        </strong>
        <span>Mirrored campsites</span>
    </div>

    <div>
        <strong>
            <?= number_format(
                (int) (
                    $extractState['total_stored']
                    ?? 0
                )
            ) ?>
        </strong>
        <span>Extracted campsite detail rows</span>
    </div>

    <div>
        <strong>
            <?= number_format(
                (int) (
                    $catalogCounts['facilities']
                    ?? 0
                )
            ) ?>
        </strong>
        <span>Searchable facilities</span>
    </div>
</div>

<div class="admin-user-action-box">
    <p>
        The lossless RIDB mirror, campsite detail extraction, facility catalog,
        production imports, and data-mapping tools are controlled from this page.
        Source data stays in the dedicated RIDB database until you explicitly
        import a facility into Llama Scout.
    </p>

    <div class="admin-user-form-actions">
        <a
            class="admin-button is-secondary"
            href="/ridb-schema.php"
        >
            Schema Explorer
        </a>

        <a
            class="admin-button is-secondary"
            href="/ridb-normalization.php"
        >
            Normalization
        </a>
    </div>
    <form method="post" class="admin-user-form-actions">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <button class="admin-button is-secondary" type="submit" name="action" value="repair_state_index">Repair missing state index</button>
    </form>
</div>
</section>

<section class="admin-panel">
<header class="admin-panel-header">
    <div>
        <p>Lossless source archive</p>
        <h2>Source Mirror</h2>
    </div>

    <span class="admin-status-pill">
        <?= $mirrorAllComplete
            ? 'Complete'
            : (
                $mirrorAutoRunning
                    ? 'Running'
                    : 'Incomplete'
            ) ?>
    </span>
</header>

<div class="admin-user-action-box">
    <p>
        The source mirror stores RIDB records before Llama Scout interprets or
        normalizes them. Automatic synchronization processes 500 records per
        request, fully ends the PHP request, waits 3 seconds, then continues.
    </p>

    <div class="admin-user-form-actions">
        <?php if (
            $firstIncompleteMirror !== null
            && !$mirrorAutoRunning
            && !$extractAutoRunning
        ): ?>
            <form method="post">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= moderation_e(
                        moderation_csrf_token()
                    ) ?>"
                >
                <input
                    type="hidden"
                    name="action"
                    value="mirror_auto_start"
                >
                <input
                    type="hidden"
                    name="feed"
                    value="<?= moderation_e(
                        $firstIncompleteMirror
                    ) ?>"
                >

                <button
                    class="admin-button"
                    type="submit"
                >
                    Resume source mirror
                </button>
            </form>
        <?php endif; ?>

        <?php if ($mirrorAutoRunning): ?>
            <form method="post">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= moderation_e(
                        moderation_csrf_token()
                    ) ?>"
                >
                <input
                    type="hidden"
                    name="action"
                    value="mirror_stop"
                >

                <button
                    class="admin-button is-secondary"
                    type="submit"
                >
                    Stop after this batch
                </button>
            </form>
        <?php endif; ?>

        <form method="post">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= moderation_e(
                    moderation_csrf_token()
                ) ?>"
            >
            <input
                type="hidden"
                name="action"
                value="test_api"
            >

            <button
                class="admin-button is-secondary"
                type="submit"
            >
                Test RIDB API
            </button>
        </form>
    </div>
</div>

<?php if ($mirrorAutoRunning): ?>
<div class="admin-user-notice">
    Source mirror is running:
    <strong>
        <?= moderation_e(
            $mirrorFeeds[
                $mirrorAutoFeed
            ]['label']
            ?? $mirrorAutoFeed
        ) ?>
    </strong>.
    Next 500-record batch starts in about 3 seconds.
</div>
<?php endif; ?>

<div class="admin-integration-table-wrap">
<table class="admin-integration-table">
<thead>
<tr>
    <th>Dataset</th>
    <th>Cached</th>
    <th>Offset</th>
    <th>Status</th>
    <th>Action</th>
</tr>
</thead>
<tbody>

<?php foreach (
    $mirrorFeeds
    as $feed => $definition
): ?>
<?php
$state =
    $mirrorStates[$feed]
    ?? [];

$complete =
    (int) (
        $state['complete']
        ?? 0
    ) === 1;
?>
<tr>
    <td data-label="Dataset">
        <strong>
            <?= moderation_e(
                $definition['label']
            ) ?>
        </strong>
        <small>
            <?= moderation_e(
                $definition['endpoint']
            ) ?>
        </small>
    </td>

    <td data-label="Cached">
        <?= number_format(
            (int) (
                $state['total_stored']
                ?? 0
            )
        ) ?>
    </td>

    <td data-label="Offset">
        <?= number_format(
            (int) (
                $state['next_offset']
                ?? 0
            )
        ) ?>
    </td>

    <td data-label="Status">
        <span class="admin-status-pill">
            <?= $complete
                ? 'Complete'
                : (
                    $mirrorAutoRunning
                    && $mirrorAutoFeed === $feed
                        ? 'Running'
                        : 'Incomplete'
                ) ?>
        </span>
    </td>

    <td data-label="Action">
        <form method="post">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= moderation_e(
                    moderation_csrf_token()
                ) ?>"
            >
            <input
                type="hidden"
                name="action"
                value="mirror_single_batch"
            >
            <input
                type="hidden"
                name="feed"
                value="<?= moderation_e($feed) ?>"
            >

            <button
                class="admin-button is-secondary"
                type="submit"
                <?= $complete
                    || $mirrorAutoRunning
                    || $extractAutoRunning
                        ? 'disabled'
                        : '' ?>
            >
                <?= $complete
                    ? 'Complete'
                    : 'Run 500 once' ?>
            </button>
        </form>
    </td>
</tr>
<?php endforeach; ?>

</tbody>
</table>
</div>
</section>

<section class="admin-panel">
<header class="admin-panel-header">
    <div>
        <p>Local-only normalization</p>
        <h2>Campsite Detail Extraction</h2>
    </div>

    <span class="admin-status-pill">
        <?= (int) (
            $extractState['complete']
            ?? 0
        ) === 1
            ? 'Complete'
            : (
                $extractAutoRunning
                    ? 'Running'
                    : $extractPercent . '%'
            ) ?>
    </span>
</header>

<div class="admin-integration-summary">
    <div>
        <strong>
            <?= number_format(
                $extractProcessed
            ) ?>
        </strong>
        <span>Campsites processed</span>
    </div>

    <div>
        <strong>
            <?= number_format(
                $extractTotal
            ) ?>
        </strong>
        <span>Campsites in mirror</span>
    </div>

    <div>
        <strong>
            <?= number_format(
                $extractPercent
            ) ?>%
        </strong>
        <span>Extraction progress</span>
    </div>

    <div>
        <strong>
            <?= number_format(
                (int) (
                    $extractState['total_stored']
                    ?? 0
                )
            ) ?>
        </strong>
        <span>Detail rows stored</span>
    </div>
</div>

<div class="admin-user-action-box">
    <p>
        This pass never calls RIDB. It only extracts embedded campsite
        ATTRIBUTES, PERMITTEDEQUIPMENT, and ENTITYMEDIA from the completed local
        mirror. Each request handles at most 100 campsites, exits, waits 3
        seconds, then continues.
    </p>

    <div class="admin-user-form-actions">
        <?php if (
            (int) (
                $extractState['complete']
                ?? 0
            ) !== 1
            && !$extractAutoRunning
            && !$mirrorAutoRunning
        ): ?>
            <form method="post">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= moderation_e(
                        moderation_csrf_token()
                    ) ?>"
                >
                <input
                    type="hidden"
                    name="action"
                    value="extract_auto_start"
                >

                <button
                    class="admin-button"
                    type="submit"
                >
                    Resume campsite extraction
                </button>
            </form>

            <form method="post">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= moderation_e(
                        moderation_csrf_token()
                    ) ?>"
                >
                <input
                    type="hidden"
                    name="action"
                    value="extract_run_once"
                >

                <button
                    class="admin-button is-secondary"
                    type="submit"
                >
                    Run 100 once
                </button>
            </form>
        <?php endif; ?>

        <?php if ($extractAutoRunning): ?>
            <form method="post">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= moderation_e(
                        moderation_csrf_token()
                    ) ?>"
                >
                <input
                    type="hidden"
                    name="action"
                    value="extract_stop"
                >

                <button
                    class="admin-button is-secondary"
                    type="submit"
                >
                    Stop after this batch
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($extractAutoRunning): ?>
<div class="admin-user-notice">
    Campsite extraction is running.
    The next 100-campsite batch starts in about 3 seconds.
</div>
<?php endif; ?>
</section>

<section class="admin-panel">
<header class="admin-panel-header">
    <div>
        <p>RIDB vs Llama Scout</p>
        <h2>Production Sync Status</h2>
    </div>
</header>

<div class="admin-integration-summary">
    <div>
        <strong>
            <?= number_format(
                (int) (
                    $statusCounts['imported']
                    ?? 0
                )
            ) ?>
        </strong>
        <span>Imported facilities</span>
    </div>

    <div>
        <strong>
            <?= number_format(
                (int) (
                    $statusCounts['not_imported']
                    ?? 0
                )
            ) ?>
        </strong>
        <span>RIDB only / not imported</span>
    </div>

    <div>
        <strong>
            <?= number_format(
                (int) (
                    $statusCounts['source_updated']
                    ?? 0
                )
            ) ?>
        </strong>
        <span>Source updates available</span>
    </div>

    <div>
        <strong>
            <?= number_format(
                (int) (
                    $statusCounts['current']
                    ?? 0
                )
            ) ?>
        </strong>
        <span>Imported and current</span>
    </div>
</div>

<div class="admin-user-action-box">
    <p>
        Reconciliation compares the RIDB source update timestamp with the
        source timestamp saved when each Llama Scout Place was last imported
        or synchronized. It never changes a Place.
    </p>

    <div class="admin-user-form-actions">
        <form method="post">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= moderation_e(
                    moderation_csrf_token()
                ) ?>"
            >
            <input
                type="hidden"
                name="action"
                value="reconcile_status"
            >

            <button
                class="admin-button"
                type="submit"
            >
                Reconcile production status
            </button>
        </form>

        <a
            class="admin-button is-secondary"
            href="/ridb.php?status=not_imported"
        >
            Browse not imported
        </a>

        <a
            class="admin-button is-secondary"
            href="/ridb.php?status=source_updated"
        >
            Browse source updates
        </a>
    </div>
</div>
</section>



<?php endif; ?>

<?php if (
    $mirrorAutoRunning
    && $mirrorAutoFeed !== ''
): ?>
<form
    id="ridb-auto-next"
    method="post"
    hidden
>
    <input
        type="hidden"
        name="csrf_token"
        value="<?= moderation_e(
            moderation_csrf_token()
        ) ?>"
    >
    <input
        type="hidden"
        name="action"
        value="mirror_auto_tick"
    >
    <input
        type="hidden"
        name="feed"
        value="<?= moderation_e(
            $mirrorAutoFeed
        ) ?>"
    >
</form>

<script>
window.setTimeout(
    function () {
        var form =
            document.getElementById(
                'ridb-auto-next'
            );

        if (form) {
            form.submit();
        }
    },
    3000
);
</script>
<?php elseif ($extractAutoRunning): ?>
<form
    id="ridb-auto-next"
    method="post"
    hidden
>
    <input
        type="hidden"
        name="csrf_token"
        value="<?= moderation_e(
            moderation_csrf_token()
        ) ?>"
    >
    <input
        type="hidden"
        name="action"
        value="extract_auto_tick"
    >
</form>

<script>
window.setTimeout(
    function () {
        var form =
            document.getElementById(
                'ridb-auto-next'
            );

        if (form) {
            form.submit();
        }
    },
    3000
);
</script>
<?php endif; ?>

<?php require __DIR__ . '/_footer.php'; ?>
