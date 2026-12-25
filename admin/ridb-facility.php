<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/ridb.php';
require_once dirname(__DIR__) . '/app/ridb-schema.php';
require_once dirname(__DIR__) . '/app/ridb-facility-inspector.php';
require_once dirname(__DIR__) . '/app/ridb-import.php';
require_once dirname(__DIR__) . '/app/ridb-site-source-review.php';

$adminUser =
    moderation_require_admin();

$facilityId =
    trim(
        (string) (
            $_GET['id']
            ?? $_POST['id']
            ?? ''
        )
    );

if ($facilityId === '') {
    http_response_code(400);
    exit('RIDB facility ID is required.');
}

// Accept only a local catalog path. Keep the original search and page intact.
$catalogReturn = $_GET['return_url'] ?? '';
if (!is_string($catalogReturn) || strlen($catalogReturn)>4096
    || !preg_match('~^/ridb\.php(?:\?[^#\r\n]*)?$~D',$catalogReturn)) {
    $catalogReturn = '/ridb.php';
}
$inspectionReturn = '/ridb-facility.php?id='.rawurlencode($facilityId).'&return_url='.rawurlencode($catalogReturn);

$selectedCampsiteId =
    trim(
        (string) (
            $_GET['campsite']
            ?? $_POST['campsite']
            ?? ''
        )
    );

$error = '';
$notice = '';

try {
    $ridbDb =
        ridb_db();

    if (
        ($_SERVER['REQUEST_METHOD'] ?? '')
        === 'POST'
    ) {
        if (
            !moderation_verify_csrf(
                (string) (
                    $_POST['csrf_token']
                    ?? ''
                )
            )
        ) {
            throw new RuntimeException(
                'Your session token expired. Reload and try again.'
            );
        }

        $action =
            trim(
                (string) (
                    $_POST['action']
                    ?? ''
                )
            );

        if (in_array($action,['reconciliation_preview','reconciliation_apply'],true)) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            try {
                if (!preg_match('/^[0-9]{1,20}$/D',$selectedCampsiteId))
                    throw new RuntimeException('Invalid source identifier.');
                $currentInventory=($_POST['policy']??'')==='current_prefix';
                if ($currentInventory && ($_POST['confirm_current_inventory']??'')!=='1') throw new RuntimeException('Confirm the current listing policy first.');
                if ($action === 'reconciliation_preview') {
                    $plan=llama_ridb_site_source_plan(db(),$ridbDb,$facilityId,$selectedCampsiteId,$currentInventory);
                    $result=llama_ridb_reconciliation_ready($plan);
                } else {
                    if (($_POST['confirm_physical_site']??'')!=='1')
                        throw new RuntimeException('Confirm the selected merges first.');
                    $result=['target'=>llama_ridb_site_source_confirm(db(),$ridbDb,$facilityId,$selectedCampsiteId,
                        (string)($_POST['source_fingerprint']??''),(int)($adminUser['id']??0),true,$currentInventory)];
                }
                echo json_encode(['success'=>true]+$result,JSON_THROW_ON_ERROR);
            } catch (Throwable $e) {
                http_response_code(422);
                echo json_encode(['success'=>false,'message'=>$e instanceof PDOException
                    ? 'Database constraint prevented this operation. Review the group individually.'
                    : $e->getMessage()],JSON_INVALID_UTF8_SUBSTITUTE);
            }
            exit;
        }
        if ($action === 'confirm_unnamed_picnic' && $selectedCampsiteId !== '') {
            if (($_POST['confirm_physical_site'] ?? '') !== '1') throw new RuntimeException('Confirm distinct physical identity first.');
            $site = llama_ridb_unnamed_picnic_confirm(db(),$ridbDb,$facilityId,$selectedCampsiteId,
                (string)($_POST['source_fingerprint'] ?? ''),(string)($_POST['corroboration'] ?? ''),(int)($adminUser['id'] ?? 0));
            $notice = 'Confirmed unnamed picnic source linked to canonical Site #' . $site . '.';
        } elseif ($action === 'confirm_site_sources' && $selectedCampsiteId !== '') {
            if (($_POST['confirm_physical_site'] ?? '') !== '1') throw new RuntimeException('Confirm the physical Site first.');
            $site = llama_ridb_site_source_confirm(db(),$ridbDb,$facilityId,$selectedCampsiteId,
                (string)($_POST['source_fingerprint'] ?? ''),(int)($adminUser['id'] ?? 0));
            $notice = 'Confirmed source records linked to canonical Site #' . $site . '.';
        } elseif (
            $action
            === 'refresh_facility'
        ) {
            $result =
                llama_ridb_inspector_refresh_facility(
                    $ridbDb,
                    $facilityId
                );

            $notice =
                'Facility refreshed from RIDB. '
                . number_format(
                    (int) (
                        $result['seen']
                        ?? 0
                    )
                )
                . ' source records processed.';

            if (
                !empty(
                    $result['truncated']
                )
            ) {
                $notice .=
                    ' Campsite refresh reached the 500-site safety limit.';
            }

        } elseif (
            $action
            === 'refresh_campsite'
            && $selectedCampsiteId !== ''
        ) {
            $result =
                llama_ridb_inspector_refresh_campsite(
                    $ridbDb,
                    $facilityId,
                    $selectedCampsiteId
                );

            $notice =
                'Campsite refreshed from RIDB with '
                . number_format(
                    (int) (
                        $result['attributes']
                        ?? 0
                    )
                )
                . ' attribute rows.';
        }
    }

    // Viewing a facility for the first time should hydrate its photos, map
    // points and related data. Avoid another live fetch when paging back or
    // opening individual Sites. An explicit refresh remains available.
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && $selectedCampsiteId === '') {
        $inspectionRefresh = (array)($_SESSION['ridb_inspection_refresh'] ?? []);
        $refreshKey = 'facility:' . $facilityId;
        if ((int)($inspectionRefresh[$refreshKey] ?? 0) <= time()) {
            try {
                llama_ridb_inspector_refresh_facility($ridbDb, $facilityId);
                $inspectionRefresh[$refreshKey] = time() + 3600;
            } catch (Throwable $refreshError) {
                llama_log_caught_exception($refreshError, 'ridb.inspection.auto_refresh');
                $notice = 'RIDB refresh unavailable; showing cached facility details.';
                $inspectionRefresh[$refreshKey] = time() + 60;
            }
            asort($inspectionRefresh);
            $_SESSION['ridb_inspection_refresh'] = array_slice($inspectionRefresh, -200, null, true);
        }
    }

    $bundle =
        llama_ridb_inspector_load_facility(
            $ridbDb,
            $facilityId
        );

} catch (Throwable $exception) {
    $bundle = [
        'facility' => [],
        'addresses' => [],
        'media' => [],
        'links' => [],
        'activities' => [],
        'campsites' => [],
    ];

    $error =
        $exception->getMessage();
}

$facility =
    (array) (
        $bundle['facility']
        ?? []
    );

$addresses =
    (array) (
        $bundle['addresses']
        ?? []
    );

$media =
    (array) (
        $bundle['media']
        ?? []
    );

$links =
    (array) (
        $bundle['links']
        ?? []
    );

$activities =
    (array) (
        $bundle['activities']
        ?? []
    );

$campsites =
    (array) (
        $bundle['campsites']
        ?? []
    );

// Read-only cached preview. Actual import re-evaluates the current source batch.
$siteIdentityPreview = [];
$siteIdentityPreviewError = '';
$siteIdentityLoopReady = false;
$sourceReview = null;
$sourceReviewError = '';
$sourceLinksReady = false;
$duplicateGroups = [];
$photoCounts = [];
if ($campsites) {
    try {
        $mainDb = db();
        $siteIdentityLoopReady = llama_ridb_site_loop_storage_ready($mainDb);
        $placeId = llama_ridb_import_find_place($mainDb, $facilityId);
        $existingSites = $placeId !== null ? llama_ridb_site_existing_rows($mainDb, $placeId) : [];
        $knownSiteIds = [];
        foreach ($existingSites as $existingSite) {
            if (($existingSite['source_provider'] ?? '') === 'ridb') {
                $knownSiteIds['site:' . (string)$existingSite['source_external_id']] = (int)$existingSite['id'];
            }
        }
        if ($placeId !== null) {
            $q = $mainDb->prepare('SELECT campsite_id,COUNT(*) FROM place_campsite_images WHERE place_id=? GROUP BY campsite_id');
            $q->execute([$placeId]);
            $photoCounts = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        $cachedRows = [];
        foreach ($campsites as $siteRow) {
            $id = trim((string)($siteRow['ridb_campsite_id'] ?? ''));
            if ($id === '') continue;
            $raw = llama_ridb_inspector_decode_json($siteRow['source_json'] ?? '');
            if (!$raw) continue;
            $cachedRows['site:' . $id] = $raw;
        }
        $sourceLinksReady = llama_ridb_site_links_ready($mainDb);
        $screen = $placeId !== null
            ? llama_ridb_site_import_screen($mainDb,$placeId,$cachedRows,$facilityId)
            : ['review'=>llama_ridb_site_collision_review($cachedRows,$existingSites,$siteIdentityLoopReady ? $facilityId : null),'retained'=>[]];
        $held = $screen['review'];
        $groupCounts = [];
        $groupKeys = [];
        $duplicateGroups = [];
        foreach ($cachedRows as $key=>$raw) {
            $evidence = llama_ridb_site_source_evidence($raw,$facilityId);
            if ($evidence['management'] || $evidence['scope']==='' || $evidence['label']==='' || $evidence['loop_key']==='') continue;
            $groupKey = json_encode([$evidence['label'],$evidence['loop_key'],$evidence['kind']]);
            $ownerId = $screen['retained'][$key] ?? $knownSiteIds[$key] ?? null;
            $duplicateGroups[$groupKey][] = ['id'=>substr($key,5),'name'=>$evidence['name'],'loop'=>$evidence['loop'], 'retained'=>isset($screen['retained'][$key]),'owner'=>$ownerId,'photos'=>$ownerId !== null ? (int)($photoCounts[$ownerId] ?? 0) : null];
            $groupKeys[$key] = $groupKey;
            $groupCounts[$groupKey] = ($groupCounts[$groupKey] ?? 0) + 1;
        }
        foreach ($cachedRows as $key => $raw) {
            $siteIdentityPreview[$key] = [
                'loop'=>llama_ridb_site_source_loop($raw),
                'status'=>$held[$key]['reason'] ?? (isset($screen['retained'][$key])
                    ? 'Linked to Site #' . $screen['retained'][$key]
                    : (isset($knownSiteIds[$key]) ? 'Existing Site' : 'Eligible to import')),
                'held'=>isset($held[$key]),
                'reviewable'=>!isset($screen['retained'][$key]) && ($groupCounts[$groupKeys[$key] ?? ''] ?? 0)>1,
            ];
        }
    } catch (Throwable $previewError) {
        $siteIdentityPreviewError = 'Site identity preview unavailable. Import will still evaluate Site identities.';
    }
}
if ($error === '' && $selectedCampsiteId !== '' && isset($_GET['review_sources'])) {
    try {
        $sourceReview = llama_ridb_site_source_plan(db(),$ridbDb,$facilityId,$selectedCampsiteId);
    } catch (Throwable $reviewError) {
        $sourceReviewError = $reviewError->getMessage();
    }
}
$campsiteDetail = [];

if (
    $error === ''
    && $selectedCampsiteId !== ''
) {
    try {
        $campsiteDetail =
            llama_ridb_inspector_load_campsite(
                $ridbDb,
                $facilityId,
                $selectedCampsiteId
            );
    } catch (Throwable $exception) {
        $error =
            $exception->getMessage();
    }
}

$selectedCampsite =
    (array) (
        $campsiteDetail['selected']
        ?? []
    );

$rawCampsite =
    (array) (
        $campsiteDetail['raw_record']
        ?? []
    );

$picnicReview = null;
$picnicReviewError = '';
if ($error === '' && $selectedCampsiteId !== '' && llama_ridb_site_unnamed_picnic($rawCampsite,$facilityId,$selectedCampsiteId)
    && !empty($siteIdentityPreview['site:'.$selectedCampsiteId]['held'])) {
    try {
        $picnicReview = llama_ridb_unnamed_picnic_plan(db(),$ridbDb,$facilityId,$selectedCampsiteId);
    } catch (Throwable $reviewError) {
        $picnicReviewError = $reviewError->getMessage();
    }
}

$embeddedAttributes =
    (array) (
        $campsiteDetail[
            'embedded_attributes'
        ]
        ?? []
    );

$embeddedEquipment =
    (array) (
        $campsiteDetail[
            'embedded_equipment'
        ]
        ?? []
    );

$embeddedMedia =
    (array) (
        $campsiteDetail[
            'embedded_media'
        ]
        ?? []
    );

$mirroredAttributes =
    (array) (
        $campsiteDetail[
            'mirrored_attributes'
        ]
        ?? []
    );

$mirroredEquipment =
    (array) (
        $campsiteDetail[
            'mirrored_equipment'
        ]
        ?? []
    );

$mirroredMedia =
    (array) (
        $campsiteDetail[
            'mirrored_media'
        ]
        ?? []
    );

$normalizedAttributes =
    (array) (
        $campsiteDetail[
            'normalized_attributes'
        ]
        ?? []
    );

$facilityName =
    trim(
        (string) llama_ridb_record_value(
            $facility,
            [
                'FacilityName',
                'facilityName',
            ],
            'RIDB Facility'
        )
    );

$adminPageTitle =
    $facilityName !== ''
        ? $facilityName
        : 'RIDB Facility';

$adminPageEyebrow =
    'RIDB Facility';

$adminActiveNav =
    'ridb';

$mapping =
    llama_ridb_place_mapping_preview(
        $facility,
        $addresses,
        $media,
        $links,
        $activities,
        array_map(
            static function (
                array $row
            ): array {
                $decoded =
                    llama_ridb_inspector_decode_json(
                        $row['source_json']
                        ?? ''
                    );

                return $decoded
                    ?: $row;
            },
            $campsites
        )
    );

$description =
    trim(
        strip_tags(
            (string) llama_ridb_record_value(
                $facility,
                [
                    'FacilityDescription',
                    'facilityDescription',
                ],
                ''
            )
        )
    );

$facilityType =
    trim(
        (string) llama_ridb_record_value(
            $facility,
            [
                'FacilityTypeDescription',
                'facilityTypeDescription',
            ],
            ''
        )
    );

$latitude =
    llama_ridb_record_value(
        $facility,
        [
            'FacilityLatitude',
            'facilityLatitude',
        ]
    );

$longitude =
    llama_ridb_record_value(
        $facility,
        [
            'FacilityLongitude',
            'facilityLongitude',
        ]
    );

// Use the same coordinate validation as the import, including missing (0, 0).
[$mapLatitude, $mapLongitude] = llama_ridb_import_coordinate_pair($latitude, $longitude);
$ridbFacilityMapReady = $mapLatitude !== null && $mapLongitude !== null;

require __DIR__ . '/_header.php';
?>

<?php require __DIR__ . '/partials/ridb-site-reconciliation.php'; ?>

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
        <strong>RIDB error</strong>
        <p><?= moderation_e($error) ?></p>
    </div>
</section>
<?php endif; ?>

<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Local RIDB cache</p>
            <h2>Facility inspection</h2>
        </div>

        <span class="admin-status-pill">
            Local-first
        </span>
    </header>

    <div class="admin-user-action-box">
        <p>
            Opening this page reads the local RIDB database only. Use the
            refresh button when you explicitly want to contact Recreation.gov
            for the latest facility data.
        </p>

        <div class="admin-user-form-actions">
            <a
                class="admin-button is-secondary"
                href="<?= moderation_e($catalogReturn) ?>"
            >
                Back to RIDB
            </a>

            <?php if ($facility): ?>
                <form method="post" action="/ridb-import.php">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="facility_ids[]" value="<?= moderation_e($facilityId) ?>">
                    <input type="hidden" name="return_url" value="<?= moderation_e($inspectionReturn) ?>">
                    <button class="admin-button" type="submit">Import / synchronize this facility</button>
                </form>
            <?php endif; ?>

            <?php if (!empty($placeId)): ?>
                <form method="post" action="/recreation-sync.php" data-recreation-sync="manual">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="facility" value="<?= moderation_e((string)$facilityId) ?>">
                    <button class="admin-button is-secondary" type="submit">Sync Recreation.gov</button>
                    <small role="status"></small>
                </form>
                <a class="admin-button is-secondary" href="/ridb-import.php?view=coverage&amp;id=<?= rawurlencode($facilityId) ?>">Extraction coverage</a>
            <?php endif; ?>
            <a class="admin-button is-secondary" href="/ridb-duplicates.php?id=<?= rawurlencode($facilityId) ?>">Find duplicate Places</a>
            <?php if (!empty($duplicateGroups)): ?><a class="admin-button is-secondary" href="#ridb-site-reconciliation">Reconcile Sites</a><?php endif; ?>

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
                    name="id"
                    value="<?= moderation_e(
                        $facilityId
                    ) ?>"
                >
                <input
                    type="hidden"
                    name="campsite"
                    value="<?= moderation_e(
                        $selectedCampsiteId
                    ) ?>"
                >
                <input
                    type="hidden"
                    name="action"
                    value="refresh_facility"
                >

                <button
                    class="admin-button"
                    type="submit"
                >
                    Refresh facility from RIDB
                </button>
            </form>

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
    </div>
</section>

<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Source facility</p>
            <h2><?= moderation_e($facilityName) ?></h2>
        </div>
    </header>

    <div class="admin-integration-summary">
        <div>
            <strong>
                <?= moderation_e($facilityId) ?>
            </strong>
            <span>RIDB facility ID</span>
        </div>

        <div>
            <strong>
                <?= moderation_e(
                    $facilityType !== ''
                        ? $facilityType
                        : 'Unknown'
                ) ?>
            </strong>
            <span>Facility type</span>
        </div>

        <div>
            <strong>
                <?= number_format(
                    count($campsites)
                ) ?>
            </strong>
            <span>Cached campsites</span>
        </div>

        <div>
            <strong>
                <?= number_format(
                    count($media)
                ) ?>
            </strong>
            <span>Facility media</span>
        </div>

        <div>
            <strong>
                <?= number_format(
                    count($activities)
                ) ?>
            </strong>
            <span>Activities</span>
        </div>

        <div>
            <strong>
                <?= number_format(
                    count($links)
                ) ?>
            </strong>
            <span>Official links</span>
        </div>
    </div>

    <dl class="admin-user-definition-list">
        <div>
            <dt>Reservable</dt>
            <dd>
                <?= !empty(
                    llama_ridb_record_value(
                        $facility,
                        [
                            'Reservable',
                            'reservable',
                        ],
                        false
                    )
                )
                    ? 'Yes'
                    : 'No / unknown' ?>
            </dd>
        </div>

        <div>
            <dt>Coordinates</dt>
            <dd>
                <?= is_numeric($latitude)
                    && is_numeric($longitude)
                        ? moderation_e(
                            number_format(
                                (float) $latitude,
                                7
                            )
                            . ', '
                            . number_format(
                                (float) $longitude,
                                7
                            )
                        )
                        : 'Not provided' ?>
            </dd>
        </div>
    </dl>

    <?php if ($description !== ''): ?>
        <p>
            <?= nl2br(
                moderation_e(
                    $description
                )
            ) ?>
        </p>
    <?php endif; ?>
</section>

<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Translation preview</p>
            <h2>Preview as a Llama Scout Place</h2>
        </div>
    </header>

    <div class="admin-table-wrap">
        <table class="admin-table">
            <thead>
            <tr>
                <th>Llama Scout field</th>
                <th>RIDB status</th>
                <th>Preview</th>
            </tr>
            </thead>

            <tbody>
            <?php foreach (
                $mapping['rows']
                ?? []
                as $row
            ): ?>
                <tr>
                    <td>
                        <strong>
                            <?= moderation_e(
                                (string) (
                                    $row['field']
                                    ?? ''
                                )
                            ) ?>
                        </strong>
                    </td>

                    <td>
                        <?= (
                            $row['status']
                            ?? ''
                        ) === 'import'
                            ? 'Can import'
                            : 'Needs review' ?>
                    </td>

                    <td>
                        <?php
                        $preview =
                            trim(
                                (string) (
                                    $row['value']
                                    ?? ''
                                )
                            );

                        if (
                            mb_strlen($preview)
                            > 260
                        ) {
                            $preview =
                                mb_substr(
                                    $preview,
                                    0,
                                    257
                                )
                                . '...';
                        }
                        ?>

                        <?= moderation_e(
                            $preview !== ''
                                ? $preview
                                : 'Not provided'
                        ) ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php if ($addresses): ?>
<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Facility data</p>
            <h2>Addresses</h2>
        </div>
    </header>

    <div class="admin-table-wrap">
        <table class="admin-table">
            <tbody>
            <?php foreach ($addresses as $address): ?>
                <tr>
                    <td>
                        <?= moderation_e(
                            trim(
                                implode(
                                    ', ',
                                    array_filter([
                                        (string) llama_ridb_record_value(
                                            $address,
                                            ['FacilityStreetAddress1'],
                                            ''
                                        ),
                                        (string) llama_ridb_record_value(
                                            $address,
                                            ['City'],
                                            ''
                                        ),
                                        (string) llama_ridb_record_value(
                                            $address,
                                            ['AddressStateCode'],
                                            ''
                                        ),
                                        (string) llama_ridb_record_value(
                                            $address,
                                            ['PostalCode'],
                                            ''
                                        ),
                                    ])
                                )
                            )
                        ) ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php if ($ridbFacilityMapReady): ?>
<section class="admin-panel ridb-facility-map-panel" aria-label="RIDB facility map" data-ridb-facility-map>
    <div class="ridb-facility-map-shell">
        <div class="ridb-facility-map-canvas"
            data-ridb-map-canvas
            data-latitude="<?= moderation_e((string) $mapLatitude) ?>"
            data-longitude="<?= moderation_e((string) $mapLongitude) ?>"
            data-name="<?= moderation_e($facilityName) ?>"
            aria-label="RIDB facility location"></div>
        <div class="ridb-facility-map-styles" role="group" aria-label="Map style">
            <button type="button" data-map-style="street" class="is-active" aria-pressed="true" disabled>Street</button>
            <button type="button" data-map-style="satellite" aria-pressed="false" disabled>Satellite</button>
        </div>
    </div>
    <p class="ridb-facility-map-status" data-editor-status role="status"></p>
    <noscript>Enable JavaScript to view the facility map.</noscript>
</section>
<?php else: ?>
<section class="admin-panel" aria-label="RIDB facility map">
    <p>No valid RIDB facility coordinates available for the map.</p>
</section>
<?php endif; ?>

<?php if ($activities): ?>
<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Facility data</p>
            <h2>Activities</h2>
        </div>
    </header>

    <div class="ridb-facility-pill-list">
        <?php foreach ($activities as $activity): ?>
            <span>
                <?= moderation_e(
                    (string) llama_ridb_record_value(
                        $activity,
                        [
                            'ActivityName',
                            'activityName',
                        ],
                        'Unnamed activity'
                    )
                ) ?>
            </span>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($links): ?>
<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Facility data</p>
            <h2>Official links</h2>
        </div>
    </header>

    <div class="admin-table-wrap">
        <table class="admin-table">
            <thead>
            <tr>
                <th>Title</th>
                <th>URL</th>
            </tr>
            </thead>

            <tbody>
            <?php foreach ($links as $link): ?>
                <?php
                $url =
                    trim(
                        (string) llama_ridb_record_value(
                            $link,
                            [
                                'URL',
                                'LinkURL',
                                'Url',
                            ],
                            ''
                        )
                    );
                ?>
                <tr>
                    <td>
                        <?= moderation_e(
                            (string) llama_ridb_record_value(
                                $link,
                                [
                                    'Title',
                                    'LinkTitle',
                                    'LinkType',
                                ],
                                'Link'
                            )
                        ) ?>
                    </td>

                    <td>
                        <?php if (
                            filter_var(
                                $url,
                                FILTER_VALIDATE_URL
                            )
                        ): ?>
                            <a
                                href="<?= moderation_e(
                                    $url
                                ) ?>"
                                target="_blank"
                                rel="noopener"
                            >
                                Open source link
                            </a>
                        <?php else: ?>
                            Not provided
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php if ($media): ?>
<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Facility data</p>
            <h2>Facility media</h2>
        </div>
    </header>

    <div class="ridb-facility-media-grid">
        <?php foreach ($media as $item): ?>
            <?php
            $url =
                trim(
                    (string) llama_ridb_record_value(
                        $item,
                        [
                            'URL',
                            'MediaURL',
                            'Url',
                        ],
                        ''
                    )
                );

            $title =
                trim(
                    (string) llama_ridb_record_value(
                        $item,
                        [
                            'Title',
                            'MediaTitle',
                        ],
                        'Media item'
                    )
                );

            $credit =
                trim(
                    (string) llama_ridb_record_value(
                        $item,
                        [
                            'Credits',
                            'Credit',
                        ],
                        ''
                    )
                );
            ?>

            <article class="ridb-facility-media-card">
                <?php if (
                    preg_match(
                        '#^https?://#i',
                        $url
                    ) === 1
                ): ?>
                    <img
                        src="<?= moderation_e($url) ?>"
                        alt=""
                        loading="lazy"
                    >
                <?php endif; ?>

                <div>
                    <strong>
                        <?= moderation_e($title) ?>
                    </strong>

                    <?php if ($credit !== ''): ?>
                        <small>
                            Credit:
                            <?= moderation_e($credit) ?>
                        </small>
                    <?php endif; ?>

                    <?php if ($url !== ''): ?>
                        <a
                            href="<?= moderation_e($url) ?>"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            Open source media
                        </a>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Cached RIDB campsites</p>
            <h2>Individual campsites</h2>
            <?php if ($siteIdentityPreview): ?>
                <small><?= number_format(count($siteIdentityPreview)) ?> cached source records;
                    <?= number_format(count(array_filter($siteIdentityPreview, static fn(array $row): bool => $row['held']))) ?>
                    held for review. Actual import checks current records.</small>
                <?php if (!$siteIdentityLoopReady): ?>
                    <small>Loop identity migration not installed. Repeated numbers remain held.</small>
                <?php endif; ?>
            <?php elseif ($siteIdentityPreviewError !== ''): ?>
                <small><?= moderation_e($siteIdentityPreviewError) ?></small>
            <?php endif; ?>
        </div>

        <span>
            <?= number_format(count($campsites)) ?>
        </span>
    </header>
    <?php if (!$campsites): ?>
        <div class="admin-empty-state">
            <p>
                No individual campsites are cached for this facility.
            </p>
        </div>
    <?php else: ?>
        <div class="admin-table-wrap">
            <table class="admin-table">
                <thead>
                <tr>
                    <th>Site</th>
                    <th>Loop</th>
                    <th>Type</th>
                    <th>Accessible</th>
                    <th>RIDB ID</th>
                    <th>Import review</th>
                    <th></th>
                </tr>
                </thead>

                <tbody>
                <?php foreach ($campsites as $site): ?>
                    <?php
                    $siteId =
                        trim(
                            (string) (
                                $site[
                                    'ridb_campsite_id'
                                ]
                                ?? ''
                            )
                        );
                    ?>

                    <tr>
                        <td>
                            <strong>
                                <?= moderation_e(
                                    (string) (
                                        $site[
                                            'campsite_name'
                                        ]
                                        ?: $siteId
                                    )
                                ) ?>
                            </strong>
                        </td>

                        <td><?= moderation_e(($siteIdentityPreview['site:' . $siteId]['loop'] ?? '') ?: 'Not supplied') ?></td>
                        <td>
                            <?= moderation_e(
                                (string) (
                                    $site[
                                        'campsite_type'
                                    ]
                                    ?? ''
                                )
                            ) ?>
                        </td>

                        <td>
                            <?= (
                                $site[
                                    'campsite_accessible'
                                ]
                                ?? null
                            ) === null
                                ? 'Unknown'
                                : (
                                    !empty(
                                        $site[
                                            'campsite_accessible'
                                        ]
                                    )
                                        ? 'Yes'
                                        : 'No'
                                ) ?>
                        </td>

                        <td>
                            <?= moderation_e(
                                $siteId
                            ) ?>
                        </td>

                        <td><?= moderation_e($siteIdentityPreview['site:' . $siteId]['status'] ?? 'Not evaluated') ?></td>
                        <td>
                            <?php if ($siteId !== ''): ?>
                                <?php if (!empty($siteIdentityPreview['site:' . $siteId]['reviewable']) && $sourceLinksReady): ?>
                                    <a class="admin-button is-secondary"
                                       href="<?= moderation_e($inspectionReturn . '&campsite=' . rawurlencode($siteId) . '&review_sources=1#ridb-source-review') ?>">Review source group</a>
                                <?php endif; ?>
                                <a
                                    class="admin-button is-secondary"
                                    href="/ridb-facility.php?id=<?= rawurlencode(
                                        $facilityId
                                    ) ?>&amp;campsite=<?= rawurlencode(
                                        $siteId
                                    ) ?>&amp;return_url=<?= rawurlencode($catalogReturn) ?>#ridb-campsite-detail"
                                >
                                    Inspect
                                </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php if ($sourceReview !== null || $sourceReviewError !== ''): ?>
<section class="admin-panel" id="ridb-source-review">
    <header class="admin-panel-header"><h2>Review duplicate Site sources</h2></header>
    <?php if ($sourceReviewError !== ''): ?>
        <p><?= moderation_e($sourceReviewError) ?></p>
    <?php else: ?>
        <p><?= count($sourceReview['group']) ?> source records with the same Site identifier and loop.
            <?= $sourceReview['target'] === null ? 'Create one canonical Site.' : 'Keep existing Site #' . (int)$sourceReview['target'] . '.' ?>
            Confirm only after verifying these records represent one physical Site. Existing answers, photos and rates stay in place.
            Conflicting source fields are not written. Source snapshots are retained; future imports will not overwrite this group.</p>
        <?php if ($sourceReview['merge']): ?>
            <p><strong>Keep Site #<?= (int)$sourceReview['target'] ?>.</strong>
                Merge and remove duplicate Site IDs <?= moderation_e(implode(', ', $sourceReview['merge']['donors'])) ?>.
                Compatible facts, photos and source features will move to the retained Site.
                No photo is deleted.
                If you want to keep a different Site, open its source record's Review source group instead.</p>
        <?php endif; ?>
        <?php if ($sourceReview['number_alias'] ?? false): ?>
            <p>Numbered Site aliases: all source coordinates are within <?= moderation_e(number_format($sourceReview['max_distance_m'],2)) ?> metres of each other.
                Check that the records represent the same physical Site, not separate units.</p>
        <?php endif; ?>
        <div class="admin-table-wrap"><table class="admin-table">
            <thead><tr><th>RIDB ID</th><th>Site</th><th>Loop</th><th>Type</th><th>Coordinates</th><th>Existing photos</th></tr></thead>
            <tbody>
            <?php foreach ($sourceReview['group'] as $key=>$raw): ?>
                <?php $point = $sourceReview['snapshots'][$key]['payload']['identity']; ?>
                <tr><td><a target="_blank" rel="noopener" href="<?= moderation_e($inspectionReturn . '&campsite=' . rawurlencode(substr($key,5)) . '#ridb-campsite-detail') ?>"><?= moderation_e(substr($key,5)) ?></a></td>
                    <td><?= moderation_e(llama_ridb_site_identity_value($raw,['CampsiteName','campsiteName'])) ?></td>
                    <td><?= moderation_e(llama_ridb_site_source_loop($raw)) ?></td>
                    <td><?= moderation_e((string)($point['raw_site_type'] ?? '')) ?></td>
                    <td><?= moderation_e(isset($point['latitude'],$point['longitude']) ? $point['latitude'].', '.$point['longitude'] : 'Not supplied') ?></td>
                    <?php $owner = $sourceReview['owners'][$key] ?? null; ?>
                    <td><?= $owner === null ? 'Not imported' : (int)($photoCounts[$owner] ?? 0) ?>
                        <?php if ($owner !== null): ?>
                        <a href="/place.php?id=<?= (int)$sourceReview['place_id'] ?>&amp;site_id=<?= (int)$owner ?>#photos" target="_blank" rel="noopener">View Site #<?= (int)$owner ?></a>
                        <?php endif; ?>
                    </td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <div class="admin-table-wrap"><table class="admin-table">
            <thead><tr><th>Field</th><th>Source values</th><th>Decision</th></tr></thead>
            <tbody><?php foreach ($sourceReview['values'] as $section=>$fields): foreach ($fields as $field=>$values): ?>
                <?php $conflict = $sourceReview['conflicts'][$section.'.'.$field] ?? null; ?>
                <tr><td><?= moderation_e(ucfirst(str_replace('_',' ',$field))) ?></td>
                    <td><?php foreach ($conflict ?? $values as $key=>$value): ?>
                        <div><?= moderation_e(str_replace('site:','RIDB ',(string)$key)) ?>: <?= moderation_e(is_bool($value) ? ($value ? 'Yes' : 'No') : (is_array($value) ? implode(', ',$value) : (string)$value)) ?></div>
                    <?php endforeach; ?></td>
                    <td><?= $conflict !== null ? 'Conflict: do not write' : 'Fill missing only' ?></td></tr>
            <?php endforeach; endforeach; ?></tbody>
        </table></div>
        <form method="post" action="<?= moderation_e($inspectionReturn . '&campsite=' . rawurlencode($selectedCampsiteId)) ?>">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <input type="hidden" name="action" value="confirm_site_sources">
            <input type="hidden" name="source_fingerprint" value="<?= moderation_e($sourceReview['fingerprint']) ?>">
            <label><input type="checkbox" required name="confirm_physical_site" value="1"> These records describe the same physical Site.</label>
            <button class="admin-button" type="submit"><?= $sourceReview['merge'] ? 'Merge Sites' : 'Confirm and link sources' ?></button>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($selectedCampsiteId !== ''): ?>
<section
    class="admin-panel"
    id="ridb-campsite-detail"
>
    <header class="admin-panel-header">
        <div>
            <p>Local campsite inspection</p>
            <h2>
                <?= moderation_e(
                    (string) (
                        $selectedCampsite[
                            'campsite_name'
                        ]
                        ?? (
                            $rawCampsite[
                                'CampsiteName'
                            ]
                            ?? $selectedCampsiteId
                        )
                    )
                ) ?>
            </h2>
        </div>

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
                name="id"
                value="<?= moderation_e(
                    $facilityId
                ) ?>"
            >
            <input
                type="hidden"
                name="campsite"
                value="<?= moderation_e(
                    $selectedCampsiteId
                ) ?>"
            >
            <input
                type="hidden"
                name="action"
                value="refresh_campsite"
            >

            <button
                class="admin-button"
                type="submit"
            >
                Refresh this campsite
            </button>
        </form>
    </header>

    <?php if ($picnicReview !== null || $picnicReviewError !== ''): ?>
        <div class="admin-panel">
            <h3>Review unnamed picnic Site</h3>
            <?php if ($picnicReviewError !== ''): ?>
                <p><?= moderation_e($picnicReviewError) ?></p>
            <?php else: ?>
                <p>Confirm only if reliable source information or field observations establish that this record is a separate physical picnic unit, not another reservation for an existing Site.
                    A different RIDB ID alone is not proof. A facility count can help corroborate the inventory, but is not an official Site number.</p>
                <p>Local display label: <strong><?= moderation_e($picnicReview['local_name']) ?></strong>.
                    Official Site number remains unset. Missing coordinates remain unset.</p>
                <p><a href="https://www.recreation.gov/camping/campsites/<?= rawurlencode($selectedCampsiteId) ?>" target="_blank" rel="noopener">View source picnic record</a>
                    | <a href="https://www.recreation.gov/camping/campgrounds/<?= rawurlencode($facilityId) ?>" target="_blank" rel="noopener">View facility source</a></p>
                <details><summary>Compare <?= count($picnicReview['existing']) ?> existing Sites (including archived)</summary>
                    <ul><?php foreach ($picnicReview['existing'] as $existingSite): ?>
                        <li>Site #<?= (int)$existingSite['id'] ?>:
                            <?= moderation_e((string)($existingSite['site_name'] ?? $existingSite['site_code'] ?? 'Unnamed')) ?>
                            <?php if (($existingSite['source_provider'] ?? '') === 'ridb'): ?>
                                (RIDB <?= moderation_e((string)$existingSite['source_external_id']) ?>)
                            <?php endif; ?></li>
                    <?php endforeach; ?></ul>
                </details>
                <form method="post" action="<?= moderation_e($inspectionReturn . '&campsite=' . rawurlencode($selectedCampsiteId)) ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="action" value="confirm_unnamed_picnic">
                    <input type="hidden" name="source_fingerprint" value="<?= moderation_e($picnicReview['fingerprint']) ?>">
                    <label for="picnic-corroboration">Evidence of distinct physical identity (source URL or observation and explanation)</label>
                    <textarea id="picnic-corroboration" name="corroboration" required minlength="12" maxlength="1500" rows="3"></textarea>
                    <label><input type="checkbox" required name="confirm_physical_site" value="1"> I verified this is a distinct physical picnic Site and not an existing or archived Site.</label>
                    <button class="admin-button" type="submit">Confirm and import picnic Site</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="admin-integration-summary">
        <div>
            <strong>
                <?= moderation_e(
                    $selectedCampsiteId
                ) ?>
            </strong>
            <span>RIDB campsite ID</span>
        </div>

        <div>
            <strong>
                <?= number_format(
                    count(
                        $embeddedAttributes
                    )
                ) ?>
            </strong>
            <span>Embedded attributes</span>
        </div>

        <div>
            <strong>
                <?= number_format(
                    count(
                        $embeddedEquipment
                    )
                ) ?>
            </strong>
            <span>Permitted equipment</span>
        </div>

        <div>
            <strong>
                <?= number_format(
                    count($embeddedMedia)
                ) ?>
            </strong>
            <span>Embedded site photos</span>
        </div>

        <div>
            <strong>
                <?= number_format(
                    count(
                        $mirroredAttributes
                    )
                ) ?>
            </strong>
            <span>Extracted attribute rows</span>
        </div>

        <div>
            <strong>
                <?= number_format(
                    count(
                        $mirroredEquipment
                    )
                ) ?>
            </strong>
            <span>Extracted equipment rows</span>
        </div>
    </div>
</section>

<?php if (!empty($campsiteDetail['mirror_warnings'])): ?>
<section class="admin-panel">
    <h2>Cached source evidence</h2>
    <p>Some supplementary mirror records could not be loaded within the inspection limit. Nothing was deleted or imported by this lookup. The cached Site record, embedded photos and normalized attributes remain available below.</p>
    <ul><?php foreach ($campsiteDetail['mirror_warnings'] as $mirrorWarning): ?>
        <li><?= moderation_e($mirrorWarning) ?></li>
    <?php endforeach; ?></ul>
    <p>Check the RIDB mirror lookup indexes before retrying. Do not confirm physical identity until you have enough evidence.</p>
</section>
<?php endif; ?>

<?php if ($embeddedMedia || $mirroredMedia): ?>
<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Campsite-specific media</p>
            <h2>Site photos</h2>
        </div>
    </header>

    <?php if ($embeddedMedia): ?>
        <div class="ridb-facility-media-grid">
            <?php foreach ($embeddedMedia as $item): ?>
                <?php
                $url =
                    trim(
                        (string) (
                            $item['URL']
                            ?? $item['Url']
                            ?? $item['url']
                            ?? ''
                        )
                    );

                $title =
                    trim(
                        (string) (
                            $item['Title']
                            ?? $item['title']
                            ?? 'Untitled media'
                        )
                    );

                $credit =
                    trim(
                        (string) (
                            $item['Credits']
                            ?? $item['credits']
                            ?? ''
                        )
                    );
                ?>

                <article class="ridb-facility-media-card">
                    <?php if (
                        preg_match(
                            '#^https?://#i',
                            $url
                        ) === 1
                    ): ?>
                        <img
                            src="<?= moderation_e(
                                $url
                            ) ?>"
                            alt=""
                            loading="lazy"
                        >
                    <?php endif; ?>

                    <div>
                        <strong>
                            <?= moderation_e(
                                $title
                            ) ?>
                        </strong>

                        <?php if (
                            $credit !== ''
                        ): ?>
                            <small>
                                Credit:
                                <?= moderation_e(
                                    $credit
                                ) ?>
                            </small>
                        <?php endif; ?>

                        <?php if ($url !== ''): ?>
                            <a
                                href="<?= moderation_e(
                                    $url
                                ) ?>"
                                target="_blank"
                                rel="noopener noreferrer"
                            >
                                Open source media
                            </a>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <details class="ridb-facility-json">
        <summary>
            Mirrored campsite media rows
            (<?= number_format(
                count($mirroredMedia)
            ) ?>)
        </summary>

        <pre><?= moderation_e(
            llama_ridb_inspector_pretty_json(
                $mirroredMedia
            )
        ) ?></pre>
    </details>
</section>
<?php endif; ?>

<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Campsite-specific data</p>
            <h2>Attributes & equipment</h2>
        </div>
    </header>

    <?php if ($normalizedAttributes): ?>
        <div class="admin-table-wrap">
            <table class="admin-table">
                <thead>
                <tr>
                    <th>Attribute</th>
                    <th>Value</th>
                </tr>
                </thead>

                <tbody>
                <?php foreach (
                    $normalizedAttributes
                    as $attribute
                ): ?>
                    <tr>
                        <td>
                            <?= moderation_e(
                                (string) (
                                    $attribute[
                                        'attribute_name'
                                    ]
                                    ?? ''
                                )
                            ) ?>
                        </td>

                        <td>
                            <?= moderation_e(
                                (string) (
                                    $attribute[
                                        'attribute_value'
                                    ]
                                    ?? ''
                                )
                            ) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <div class="ridb-facility-json-columns">
        <details
            class="ridb-facility-json"
            open
        >
            <summary>
                Embedded ATTRIBUTES
                (<?= number_format(
                    count(
                        $embeddedAttributes
                    )
                ) ?>)
            </summary>

            <pre><?= moderation_e(
                llama_ridb_inspector_pretty_json(
                    $embeddedAttributes
                )
            ) ?></pre>
        </details>

        <details
            class="ridb-facility-json"
            open
        >
            <summary>
                Embedded PERMITTEDEQUIPMENT
                (<?= number_format(
                    count(
                        $embeddedEquipment
                    )
                ) ?>)
            </summary>

            <pre><?= moderation_e(
                llama_ridb_inspector_pretty_json(
                    $embeddedEquipment
                )
            ) ?></pre>
        </details>
    </div>

    <div class="ridb-facility-json-columns">
        <details class="ridb-facility-json">
            <summary>
                Extracted attribute mirror rows
                (<?= number_format(
                    count(
                        $mirroredAttributes
                    )
                ) ?>)
            </summary>

            <pre><?= moderation_e(
                llama_ridb_inspector_pretty_json(
                    $mirroredAttributes
                )
            ) ?></pre>
        </details>

        <details class="ridb-facility-json">
            <summary>
                Extracted equipment mirror rows
                (<?= number_format(
                    count(
                        $mirroredEquipment
                    )
                ) ?>)
            </summary>

            <pre><?= moderation_e(
                llama_ridb_inspector_pretty_json(
                    $mirroredEquipment
                )
            ) ?></pre>
        </details>
    </div>
</section>

<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Lossless source record</p>
            <h2>Full campsite JSON</h2>
        </div>
    </header>

    <details
        class="ridb-facility-json"
        open
    >
        <summary>
            Raw RIDB campsite record
        </summary>

        <pre><?= moderation_e(
            llama_ridb_inspector_pretty_json(
                $rawCampsite
            )
        ) ?></pre>
    </details>
</section>
<?php endif; ?>

<section class="admin-panel">
    <header class="admin-panel-header">
        <div>
            <p>Lossless source record</p>
            <h2>Full facility JSON</h2>
        </div>
    </header>

    <details class="ridb-facility-json">
        <summary>
            Raw RIDB facility record
        </summary>

        <pre><?= moderation_e(
            llama_ridb_inspector_pretty_json(
                $facility
            )
        ) ?></pre>
    </details>
</section>

<?php if ($ridbFacilityMapReady): ?>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" defer></script>
<script src="<?= moderation_e($siteUrl . '/js/place-map-editor/map-styles.js') ?>?v=<?= (int) filemtime(dirname(__DIR__) . '/js/place-map-editor/map-styles.js') ?>" defer></script>
<script src="<?= moderation_e($siteUrl . '/js/admin/ridb-facility-map.js') ?>?v=<?= (int) filemtime(dirname(__DIR__) . '/js/admin/ridb-facility-map.js') ?>" defer></script>
<?php endif; ?>

<script defer src="<?= moderation_e($siteUrl . '/js/admin/recreation-sync.js') ?>?v=<?= (int) filemtime(dirname(__DIR__) . '/js/admin/recreation-sync.js') ?>"></script>
<?php require __DIR__ . '/_footer.php'; ?>
