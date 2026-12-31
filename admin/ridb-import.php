<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/ridb-import.php';
require_once dirname(__DIR__) . '/app/ridb-canonical.php';
require_once dirname(__DIR__) . '/app/ridb-public-presentation.php';
require_once dirname(__DIR__) . '/app/ridb-complete-import.php';
require_once dirname(__DIR__) . '/app/ridb-facility-details.php';
require_once dirname(__DIR__) . '/app/ridb-safe-sync.php';
require_once dirname(__DIR__) . '/app/ridb-status.php';
require_once dirname(__DIR__) . '/app/ridb-useful-fields.php';
require_once dirname(__DIR__) . '/app/admin-place-nearest.php';
require_once dirname(__DIR__) . '/app/admin-place-location.php';
require_once dirname(__DIR__) . '/app/ridb-facility-inspector.php';
require_once dirname(__DIR__) . '/app/ridb-camp-hosts.php';
require_once dirname(__DIR__) . '/app/ridb-answer-coverage.php';

$adminUser =
    moderation_require_admin();

$adminPageTitle =
    'RIDB Import';

$adminPageEyebrow =
    'RIDB';

$adminActiveNav =
    'ridb';

$error = '';
$results = [];
$pair = null;
$pairError = '';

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
                (array) (
                    $_POST['facility_ids']
                    ?? (
                        isset($_GET['id'])
                            ? [$_GET['id']]
                            : []
                    )
                )
            ),
            static fn (
                string $value
            ): bool =>
                $value !== ''
        )
    );

$returnUrl = $_POST['return_url'] ?? '/ridb.php';
// Only allow known RIDB navigation destinations; not arbitrary paths or URLs.
if (!is_string($returnUrl) || strlen($returnUrl)>8192
    || !preg_match('~^/(?:ridb|ridb-facility)\.php(?:\?[^#\r\n]*)?$~D',$returnUrl)) {
    $returnUrl = '/ridb.php';
}
$returnToInspector = str_starts_with($returnUrl,'/ridb-facility.php?');
$pairRequested = ($_POST['action'] ?? '') === 'import_reviewed_pair';
if ($pairRequested) {
    $facilityIds = [];
    // Validate authorization and the reviewed pair before passing a single
    // primary ID to the existing regular import pipeline.
    try {
        if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])
            || ($_POST['confirm_same_place'] ?? '') !== '1'
            || !is_string($_POST['pair_primary'] ?? null)
            || !is_string($_POST['pair_secondary'] ?? null)
            || !is_string($_POST['pair_fingerprint'] ?? null)) {
            throw new InvalidArgumentException('Confirm the reviewed pair and reload if your session expired.');
        }
        $returnUrl = '/ridb-duplicates.php?id=' . rawurlencode($_POST['pair_primary'])
            . '&compare_id=' . rawurlencode($_POST['pair_secondary']);
        $pair = llama_ridb_pair_import_confirm(db(),ridb_db(),$_POST['pair_primary'],
            $_POST['pair_secondary'],$_POST['pair_fingerprint']);
        $facilityIds = [$pair['primary_id']];
    } catch (Throwable $exception) {
        $pairError = $exception instanceof InvalidArgumentException ? $exception->getMessage()
            : 'The reviewed pair could not be validated. Return to duplicate review.';
    }
}

$coverageOnly=($_SERVER['REQUEST_METHOD']??'')==='GET' && ($_GET['view']??'')==='coverage';
if ($coverageOnly) {
    try {
        $facilityId=(string)($facilityIds[0]??'');
        if (count($facilityIds)!==1 || !preg_match('/^[0-9]{1,20}$/D',$facilityId))
            throw new InvalidArgumentException('Select an imported RIDB facility.');
        $mainDb=db();$ridbDb=ridb_db();
        $placeId=llama_ridb_import_find_place($mainDb,$facilityId);
        if ($placeId===null) throw new InvalidArgumentException('Import this facility before checking questionnaire coverage.');
        $returnUrl='/ridb-facility.php?id='.rawurlencode($facilityId);
        $returnToInspector=true;
        $results[]=['facility_id'=>$facilityId,'place_id'=>$placeId,'ok'=>true,
            'answer_coverage'=>llama_ridb_answer_coverage($mainDb,$ridbDb,$placeId,$facilityId)];
    } catch (Throwable $e) {
        llama_log_caught_exception($e,'ridb.answer.coverage.read');
        $error=$e instanceof InvalidArgumentException?$e->getMessage():'Coverage could not be read. See Admin Error Log.';
    }
}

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
        $error =
            'Your session token expired. Reload and try again.';
    } elseif ($pairError !== '') {
        $error = $pairError;
    } elseif (!$facilityIds) {
        $error =
            'Select at least one RIDB facility to import.';
    } else {
        @set_time_limit(0);

        foreach ($facilityIds as $facilityId) {
            try {
                $mainDb = db();
                $ridbDb = ridb_db();

                $userId =
                    (int) (
                        $adminUser['id']
                        ?? 0
                    );

                $existingPlaceId =
                    llama_ridb_import_find_place(
                        $mainDb,
                        $facilityId
                    );

                if ($existingPlaceId !== null) {
                    // Safe sync reads the mirror. Refresh current source data automatically.
                    $sourceRefresh = 'ready';
                    try {
                        llama_ridb_inspector_refresh_facility($ridbDb, $facilityId);
                    } catch (Throwable $refreshError) {
                        llama_log_caught_exception($refreshError, 'ridb.import.source_refresh');
                        $sourceRefresh = 'cached';
                    }
                    $result =
                        llama_ridb_safe_sync_facility(
                            $mainDb,
                            $ridbDb,
                            $userId,
                            $facilityId
                        );
                    $result['source_refresh'] = $sourceRefresh;
                } else {
                    $result =
                        llama_ridb_import_facility(
                            $mainDb,
                            $ridbDb,
                            $userId,
                            $facilityId,
                            deferBoundary: $pair !== null
                        );

                    $canonical =
                        llama_ridb_canonical_sync_place(
                            $mainDb,
                            $ridbDb,
                            (int) (
                                $result['place_id']
                                ?? 0
                            ),
                            $facilityId
                        );

                    $result['canonical_answers'] =
                        (int) (
                            $canonical['answer_count']
                            ?? 0
                        );

                    $result =
                        llama_ridb_public_finalize_import(
                            $mainDb,
                            $ridbDb,
                            $userId,
                            $facilityId,
                            $result
                        );

                    $complete =
                        llama_ridb_complete_campsite_import(
                            $mainDb,
                            $ridbDb,
                            $userId,
                            (int) (
                                $result['place_id']
                                ?? 0
                            ),
                            $facilityId
                        );

                    $result =
                        array_merge(
                            $result,
                            $complete
                        );

                    $result[
                        'facility_links_imported'
                    ] =
                        llama_ridb_import_facility_links(
                            $mainDb,
                            $ridbDb,
                            (int) (
                                $result['place_id']
                                ?? 0
                            ),
                            $facilityId
                        );

                    $result['sync_mode'] =
                        'new';
                }

                // Multi-source Places use conservative additive sync. The
                // single-facility enrichment helpers replace shared metadata.
                if (($result['sync_mode'] ?? '') !== 'linked') {
                    $useful =
                        llama_ridb_useful_sync(
                            $mainDb,
                            $ridbDb,
                            (int) (
                                $result['place_id']
                                ?? 0
                            ),
                            $facilityId
                        );

                    $result =
                        array_merge(
                            $result,
                            $useful
                        );

                    // Enrich only after the source import has finalized its
                    // persisted coordinates. Applies to new and repeat imports.
                    $result['nearest_services'] = admin_place_nearest_after_import(
                        $mainDb, (int) ($result['place_id'] ?? 0), $userId
                    );

                } else {
                    $result['nearest_services'] = null;
                }

                $result['location_lookup'] = admin_place_location_after_import(
                    $mainDb, (int)($result['place_id'] ?? 0), $userId
                );
                $result['camp_hosts'] = llama_ridb_camp_hosts_after_import($mainDb,$ridbDb,(int)($result['place_id']??0),$userId,$facilityId);
                try {
                    $result['answer_coverage']=llama_ridb_answer_coverage($mainDb,$ridbDb,(int)$result['place_id'],$facilityId);
                } catch (Throwable $coverageError) {
                    llama_log_caught_exception($coverageError,'ridb.answer.coverage');
                    $result['answer_coverage_unavailable']=true;
                }
                $results[] =
                    array_merge(
                        [
                            'facility_id' =>
                                $facilityId,
                            'ok' => true,
                        ],
                        $result
                    );

                if ($pair !== null) {
                    try {
                        $linked = llama_ridb_pair_finish_import($mainDb,$ridbDb,$userId,$pair,(int)$result['place_id']);
                        // Both records have now committed their Sites. Only
                        // this newly created Place can receive a new outline.
                        if (($result['osm_boundary']['state']??'')==='deferred_pair') {
                            $boundary=llama_osm_boundary_after_import($mainDb,(int)$result['place_id'],$userId,!empty($result['created']));
                            $results[array_key_last($results)]['osm_boundary']=$boundary;
                        }
                        $linked['camp_hosts']=llama_ridb_camp_hosts_after_import($mainDb,$ridbDb,(int)$result['place_id'],$userId,$pair['secondary_id']);
                        $results[] = ['facility_id'=>$pair['secondary_id'],'ok'=>true] + $linked;
                    } catch (Throwable $linkError) {
                        llama_log_caught_exception($linkError,'ridb.pair.link.after.import');
                        $error = 'The first Place was imported. The second source could not be linked. Return to duplicate review and use Link to existing Place; do not import the second record separately.';
                    }
                }

            } catch (Throwable $exception) {
                if ($pair !== null) {
                    $error = 'The paired import did not finish. The first Place may have been saved. Return to duplicate review before retrying.';
                }
                $results[] = [
                    'facility_id' =>
                        $facilityId,
                    'ok' => false,
                    'error' =>
                        ($exception instanceof PDOException && (int)($exception->errorInfo[1]??0)===1406
                            && (str_contains($exception->getMessage(),"'feature_value'") || str_contains($exception->getMessage(),"'qualifier'")))
                        ? 'A RIDB feature value exceeds the database column limit. Apply the 20261211_ridb_long_feature_values.sql and 20261211_ridb_long_feature_qualifiers.sql migrations to the primary Llama Scout database, then retry this facility. Source text has not been shortened.'
                        : $exception->getMessage(),
                ];
            }
        }

        // All Sites, including any paired facility, have committed at this point.
        foreach ($results as $index=>$saved) {
            if (empty($saved['ok'])) continue;
            try {
                require_once dirname(__DIR__).'/app/recreation-refresh.php';
                $results[$index]['rec_sync']=llama_rec_enqueue(db(),(string)$saved['facility_id'],(int)$adminUser['id'])
                    ? 'auto' : 'unlinked';
            } catch (Throwable $e) {
                llama_log_caught_exception($e,'recreation.import.queue');
                $results[$index]['rec_sync']='failed';
            }
        }
        try {
            llama_ridb_status_reconcile(
                ridb_db(),
                db()
            );
        } catch (Throwable $exception) {
            llama_log_caught_exception(
                $exception,
                'ridb.status.reconcile.after.import'
            );
        }
    }
}

// The import has committed. Offer direct navigation to each successfully saved Place.
$researchPlaces = [];
if (!$coverageOnly) {
    foreach ($results as $saved) {
        $id = (int)($saved['place_id'] ?? 0);
        if (!empty($saved['ok']) && $id > 0) $researchPlaces[$id] = true;
    }
}
$singleResearchPlace = count($researchPlaces) === 1 ? (int)array_key_first($researchPlaces) : 0;

require __DIR__ . '/_header.php';
?>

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

<section class="admin-panel">
<header class="admin-panel-header">
    <div>
        <p>Production import</p>
        <h2><?= $coverageOnly ? 'Cached extraction coverage' : 'RIDB to Llama Scout' ?></h2>
    </div>
</header>

<?php if ($coverageOnly): ?>
<p>Read-only comparison of the local RIDB cache and existing questionnaire answers. No download or import is performed.</p>
<?php else: ?>
<p><?= $researchPlaces ? 'Saved Places are ready for research. Existing Scout answers and photos are protected.' : 'Import or refresh RIDB data without overwriting existing Scout answers and photos.' ?></p>
<?php endif; ?>

<div class="admin-user-form-actions">
<?php if ($singleResearchPlace > 0): ?>
    <a class="admin-button" href="/research-campground.php?id=<?= $singleResearchPlace ?>">Research entire campground</a>
<?php elseif (!$results && !$coverageOnly): ?>
    <a class="admin-button is-secondary" href="/nps-place-import.php">Import NPS campgrounds</a>
<?php endif; ?>
<a
    class="admin-button is-secondary"
    href="<?= moderation_e(
        $returnUrl
    ) ?>"
>
    <?= $pairRequested ? 'Back to duplicate review' : ($returnToInspector ? 'Back to facility inspection' : 'Back to RIDB catalog') ?>
</a>
</div>
</section>

<?php if ($results): ?>
<?php foreach ($results as $result): ?>
    <?php if (!empty($result['answer_coverage_unavailable'])): ?>
        <section class="admin-panel"><p>Import saved. Questionnaire verification unavailable for Facility <?= moderation_e((string)$result['facility_id']) ?>. See Admin Error Log.</p></section>
    <?php elseif (isset($result['answer_coverage'])): ?>
        <?php $coverage=$result['answer_coverage']; ?>
        <?php require __DIR__ . '/partials/ridb-answer-coverage.php'; ?>
    <?php endif; ?>
<?php endforeach; ?>
<?php if (!$coverageOnly): ?>
<section class="admin-panel">
<div class="admin-integration-table-wrap">
<table class="admin-integration-table">
<thead>
<tr>
    <th>RIDB facility</th>
    <th>Status</th>
    <th>Mode</th>
    <th>Place</th>
    <th>Campsites</th>
    <th>Attributes processed</th>
    <th>Site details</th>
    <th>Site photos</th>
    <th>Place answer candidates</th>
    <th>Location fields</th>
    <th>Nearest Services</th>
    <th>Place photos</th>
    <th>Official links</th>
    <th></th>
</tr>
</thead>
<tbody>

<?php foreach ($results as $result): ?>
<tr>
<td data-label="RIDB facility">
    <?= moderation_e(
        (string) (
            $result['facility_id']
            ?? ''
        )
    ) ?>
</td>

<td data-label="Status">
    <?php if (!empty($result['ok'])): ?>
        <?= !empty($result['created'])
            ? 'Imported'
            : 'Synchronized' ?>
        <?php if (($result['rec_sync'] ?? '')==='unlinked'): ?>
            <small>Recreation.gov: No linked campsites.</small>
        <?php elseif (isset($result['rec_sync'])): ?>
            <form method="post" action="/recreation-sync.php" data-recreation-sync="<?= moderation_e($result['rec_sync']) ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="facility" value="<?= moderation_e((string)$result['facility_id']) ?>">
                    <button class="admin-button is-secondary" type="submit">Sync Recreation.gov</button>
                    <small role="status"><?= $result['rec_sync']==='auto' ? 'Recreation.gov queued.' : 'Could not queue Recreation.gov. See Admin Error Log.' ?></small>
                </form>
        <?php endif; ?>
        <?php if (!empty($result['osm_boundary'])): ?><small><?= moderation_e(llama_osm_boundary_message($result['osm_boundary'])) ?></small><?php endif; ?>
    <?php else: ?>
        Failed
        <small>
            <?= moderation_e(
                (string) (
                    $result['error']
                    ?? ''
                )
            ) ?>
        </small>
    <?php endif; ?>
</td>

<td data-label="Mode">
    <?php if (!empty($result['ok'])): ?>
        <?= match ($result['sync_mode'] ?? '') {
            'safe'=>'Safe source sync','linked'=>'Linked source sync',default=>'New import',
        } ?>
    <?php endif; ?>
</td>

<td data-label="Place">
    <?php if (!empty($result['place_id'])): ?>
        #<?= number_format(
            (int) $result['place_id']
        ) ?>
    <?php endif; ?>
</td>

<td data-label="Campsites">
    <?= isset($result['campsites'])
        ? number_format(
            (int) $result['campsites']
        )
        : '' ?>
    <?php if (($result['sync_mode'] ?? '') === 'linked'): ?>
        <small><?= (int)$result['existing_sites'] ?> existing retained.</small>
    <?php endif; ?>
    <?php if (!empty($result['linked_source_records'])): ?>
        <small><?= (int)$result['linked_source_records'] ?> confirmed source records retained without creating or overwriting Sites.</small>
    <?php endif; ?>
    <?php if (!empty($result['camp_hosts']['unavailable'])): ?>
        <small>Camp Host Resource import unavailable; check Admin Error Log. Place import retained.</small>
    <?php elseif (array_sum($result['camp_hosts']??[])>0): ?>
        <small>Camp Host Resources: <?= (int)$result['camp_hosts']['added'] ?> imported, <?= (int)$result['camp_hosts']['existing'] ?> already linked, <?= (int)$result['camp_hosts']['held'] ?> held for review.</small>
    <?php endif; ?>
    <?php if (!empty($result['review_sites'])): ?>
        <small><?= (int)$result['review_sites'] ?> source records held for Site identity review; not imported as new Sites.</small>
        <?php if (!empty($result['site_identity_review'])): ?>
            <details>
                <summary>View held Site records</summary>
                <?php foreach ($result['site_identity_review'] as $held): ?>
                    <small><?= moderation_e($held['name'] !== '' ? $held['name'] : '(unnamed)') ?>
                        <?php if (!empty($held['loop'])): ?>
                            (<?= moderation_e($held['loop']) ?>)
                        <?php endif; ?>
                        (RIDB <?= moderation_e($held['id']) ?>): <?= moderation_e($held['reason']) ?></small>
                <?php endforeach; ?>
            </details>
        <?php endif; ?>
    <?php endif; ?>
</td>

<td data-label="Attributes processed">
    <?= isset($result['attributes'])
        ? number_format(
            (int) $result['attributes']
        )
        : '' ?>
</td>

<td data-label="Site details">
    <?= isset(
        $result['site_metadata_imported']
    )
        ? number_format(
            (int) $result['site_metadata_imported']
        )
        : '' ?>
</td>

<td data-label="Site photos">
    <?= isset(
        $result['site_media_imported']
    )
        ? number_format(
            (int) $result['site_media_imported']
        )
        : '' ?>
</td>

<td data-label="Place answer candidates">
    <?= isset($result['canonical_answers'])
        ? number_format(
            (int) $result['canonical_answers']
        )
        : '' ?>
</td>

<td data-label="Location fields">
    <?= isset($result['core_fields_imported'])
        ? number_format(
            (int) $result['core_fields_imported']
        )
        : '' ?>
    <?php if (is_array($result['location_lookup'] ?? null)): ?>
        <div><?= match ($result['location_lookup']['state']) {
            'ready' => number_format($result['location_lookup']['filled']) . ' location answers filled',
            'complete' => 'Location already complete',
            'no_coordinates' => 'No coordinates',
            'coordinates_changed' => 'Coordinates changed; lookup skipped',
            default => 'Location lookup unavailable',
        } ?></div>
    <?php endif; ?>
</td>

<td data-label="Nearest Services">
    <?php $nearest = $result['nearest_services'] ?? null; ?>
    <?php if (is_array($nearest)): ?>
        <?= match ($nearest['state']) {
            'ready' => number_format($nearest['filled']) . ' filled',
            'no_coordinates' => 'No coordinates',
            default => 'Lookup unavailable',
        } ?>
    <?php endif; ?>
</td>

<td data-label="Place photos">
    <?php if (($result['source_refresh'] ?? '') === 'cached'): ?><div>Live RIDB refresh unavailable; cached source used.</div><?php endif; ?>
    <?= isset($result['media_imported'])
        ? number_format(
            (int) $result['media_imported']
        )
        : '' ?>
</td>

<td data-label="Official links">
    <?= isset(
        $result['facility_links_imported']
    )
        ? number_format(
            (int) $result['facility_links_imported']
        )
        : '' ?>
</td>

<td data-label="Action">
    <?php if ($singleResearchPlace === 0 && !empty($result['ok']) && isset($researchPlaces[(int)($result['place_id'] ?? 0)])): ?>
        <a class="admin-button" href="/research-campground.php?id=<?= (int)$result['place_id'] ?>">Research entire campground</a>
    <?php endif; ?>
    <?php if (!empty($result['slug'])): ?>
        <a
            class="admin-button"
            href="https://llamascout.com/place.php?slug=<?= rawurlencode(
                (string) $result['slug']
            ) ?>"
            target="_blank"
            rel="noopener"
        >
            Open Place
        </a>
    <?php endif; ?>
</td>
</tr>
<?php endforeach; ?>

</tbody>
</table>
</div>
</section>
<?php endif; ?>
<?php endif; ?>

<?php if (!$coverageOnly && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'): ?>
<section class="admin-panel">
<div class="admin-empty-state">
    <h3>Select facilities from the RIDB catalog.</h3>

    <a
        class="admin-button"
        href="/ridb.php"
    >
        Browse RIDB catalog
    </a>
</div>
</section>
<?php endif; ?>

<script defer src="<?= moderation_e($siteUrl . '/js/admin/recreation-sync.js') ?>?v=<?= (int) filemtime(dirname(__DIR__) . '/js/admin/recreation-sync.js') ?>"></script>
<?php require __DIR__ . '/_footer.php'; ?>
