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

// The import has committed. Show one receipt per saved facility. The
// questionnaire audit is optional on results; the explicit coverage view
// still opens the full diagnostics without performing any import.
$placeNames=[];
$placeIds=array_values(array_unique(array_filter(array_map(static fn($r)=>(int)($r['place_id']??0),$results))));
if ($placeIds) {
    try {
        $stmt=db()->prepare("SELECT id,name FROM places WHERE id IN (".implode(',',array_fill(0,count($placeIds),'?')).")");
        $stmt->execute($placeIds);
        $placeNames=$stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $nameError) {}
}
require __DIR__ . '/_header.php';
?>
<div class="ridb-receipt-layout">
<?php if ($error !== ''): ?><div class="admin-user-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>

<?php if ($coverageOnly || count($results)!==1): ?>
<section class="admin-panel">
    <header class="admin-panel-header">
        <h2><?= $coverageOnly ? 'Questionnaire coverage' : ($results ? 'Import results' : 'RIDB to Llama Scout') ?></h2>
        <a class="admin-button is-secondary" href="<?= moderation_e($returnUrl) ?>"><?= $pairRequested ? 'Back to duplicate review' : ($returnToInspector ? 'Back to facility inspection' : 'Back to RIDB catalog') ?></a>
    </header>
    <?php if ($coverageOnly): ?><p>Read-only comparison of cached source records and saved answers. No import is performed.</p>
    <?php elseif ($results): ?><p>Review the saved Place and anything that needs attention before moving on.</p>
    <?php else: ?><p>Select facilities in the RIDB catalog to import or synchronize.</p><?php endif; ?>
</section>
<?php endif; ?>
<?php if ($results): ?>
<?php foreach ($results as $result): ?>
    <?php if ($coverageOnly): ?>
        <?php if (isset($result['answer_coverage'])): $coverage=$result['answer_coverage']; require __DIR__ . '/partials/ridb-answer-coverage.php'; endif; ?>
        <?php continue; ?>
    <?php endif; ?>
    <?php $placeId=(int)($result['place_id']??0);
        $name=$placeNames[$placeId]??('RIDB '.(string)($result['facility_id']??'Unknown'));
        $saved=!empty($result['ok']);
        $mode=!empty($result['created'])?'Imported':(($result['sync_mode']??'')==='linked'?'Source linked':'Synchronized');
        $boundary=!empty($result['osm_boundary'])?llama_osm_boundary_message($result['osm_boundary']):'';
        $sync=$result['rec_sync']??null;
        $coverage=$result['answer_coverage']??null;
    ?>
    <section class="admin-panel">
        <header class="admin-panel-header">
            <div><p>RIDB <?= moderation_e((string)($result['facility_id']??'')) ?><?= $placeId>0?' · Place #'.number_format($placeId):'' ?></p>
                <h2><?= moderation_e((string)$name) ?></h2></div>
            <span class="admin-status-pill <?= $saved?'is-success':'is-error' ?>"><?= $saved?moderation_e($mode):'Import failed' ?></span>
        </header>
        <?php if (!$saved): ?><div class="admin-user-notice is-error" role="alert"><?= moderation_e((string)($result['error']??'Import unavailable. See Admin Error Log.')) ?></div>
            <?php if (count($results)===1): ?><p><a class="admin-button is-secondary" href="<?= moderation_e($returnUrl) ?>">Back to <?= $pairRequested?'duplicate review':($returnToInspector?'facility inspection':'RIDB catalog') ?></a></p><?php endif; ?>
        <?php else: ?>
            <div class="admin-user-form-actions">
                <?php if (count($results)===1): ?><a class="admin-button is-secondary" href="<?= moderation_e($returnUrl) ?>"><?= $pairRequested ? 'Back to duplicate review' : ($returnToInspector ? 'Back to facility inspection' : 'Back to RIDB catalog') ?></a><?php endif; ?>
                <?php if ($placeId>0): ?><a class="admin-button" href="/place.php?id=<?= $placeId ?>">Open Place</a>
                    <a class="admin-button is-secondary" href="/research-campground.php?id=<?= $placeId ?>">Research entire campground</a><?php endif; ?>
                <?php if (!empty($result['slug'])): ?><a class="admin-button is-secondary" href="https://llamascout.com/place.php?slug=<?= rawurlencode((string)$result['slug']) ?>" target="_blank" rel="noopener">View public listing</a><?php endif; ?>
            </div>
            <?php if ($sync === 'unlinked'): ?><p>Recreation.gov: no linked Sites to synchronize.</p>
            <?php elseif ($sync !== null): ?>
                <form method="post" action="/recreation-sync.php" data-recreation-sync="<?= moderation_e((string)$sync) ?>" data-recreation-retry-only>
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="facility" value="<?= moderation_e((string)$result['facility_id']) ?>">
                    <p role="status"><?= $sync==='auto'?'Recreation.gov: queued automatically.':'Recreation.gov: could not queue sync.' ?></p>
                    <button class="admin-button is-secondary" type="submit" <?= $sync==='auto'?'hidden':'' ?>>Retry Recreation.gov sync</button>
                </form>
            <?php endif; ?>
            <?php if (!empty($result['created'])): ?><p>Place saved. Verify the listing before moving on.</p>
            <?php else: ?><p>Source data updated. Existing Scout answers and photos are protected.</p><?php endif; ?>
            <div class="ridb-receipt-metrics">
                <?php foreach (['campsites'=>!empty($result['created'])?'Sites imported':'Sites processed','site_media_imported'=>'Site photos','media_imported'=>'Place photos','facility_links_imported'=>'Links'] as $key=>$label): ?>
                    <?php if (isset($result[$key])): ?><div><strong><?= number_format((int)$result[$key]) ?></strong><span><?= moderation_e($label) ?></span></div><?php endif; ?>
                <?php endforeach; ?>
            </div>
            <?php if ($boundary !== ''): ?><p><strong>Boundary:</strong> <?= moderation_e($boundary) ?></p><?php endif; ?>
            <?php if (!empty($result['review_sites'])): ?>
                <div class="admin-user-notice"><strong><?= (int)$result['review_sites'] ?> source records held for Site identity review.</strong> They were not created as new Sites.
                    <?php if (!empty($result['site_identity_review'])): ?><details><summary>View held Site records</summary>
                        <ul><?php foreach ($result['site_identity_review'] as $held): ?><li><?= moderation_e((string)($held['name']?:'(unnamed)')) ?><?= !empty($held['loop'])?' ('.moderation_e($held['loop']).')':'' ?> (RIDB <?= moderation_e($held['id']) ?>): <?= moderation_e($held['reason']) ?></li><?php endforeach; ?></ul>
                    </details><?php endif; ?>
                    <a href="/ridb-facility.php?id=<?= rawurlencode((string)$result['facility_id']) ?>">Review facility</a>
                </div>
            <?php endif; ?>
            <?php if (($result['source_refresh']??'')==='cached'): ?><p>Live RIDB refresh was unavailable; cached source data was used.</p><?php endif; ?>
            <?php if (!empty($result['camp_hosts']['unavailable'])): ?><p>Camp Host Resource import unavailable; Place import retained.</p>
            <?php elseif (array_sum($result['camp_hosts']??[])>0): ?><p>Camp Host Resources: <?= (int)$result['camp_hosts']['added'] ?> imported, <?= (int)$result['camp_hosts']['existing'] ?> already linked, <?= (int)$result['camp_hosts']['held'] ?> held.</p><?php endif; ?>
            <?php if (!empty($result['answer_coverage_unavailable'])): ?><p>Questionnaire verification unavailable. The Place was saved; see Admin Error Log for details.</p><?php endif; ?>
            <details class="ridb-receipt-audit">
                <summary>Import details<?= $coverage!==null?' and questionnaire audit':'' ?></summary>
                <dl class="ridb-receipt-details">
                <?php foreach (['attributes'=>'Attributes processed','site_metadata_imported'=>'Site details','canonical_answers'=>'Place answer candidates','core_fields_imported'=>'Location fields','existing_sites'=>'Existing Sites retained','linked_source_records'=>'Linked source records retained'] as $key=>$label): ?>
                    <?php if (isset($result[$key])): ?><div><dt><?= moderation_e($label) ?></dt><dd><?= number_format((int)$result[$key]) ?></dd></div><?php endif; ?>
                <?php endforeach; ?>
                </dl>
                <?php if (is_array($result['location_lookup']??null)): ?><p>Location: <?= moderation_e(match($result['location_lookup']['state']) {'ready'=>number_format((int)$result['location_lookup']['filled']).' answers filled','complete'=>'Already complete','no_coordinates'=>'No coordinates','coordinates_changed'=>'Coordinates changed; lookup skipped',default=>'Lookup unavailable'}) ?></p><?php endif; ?>
                <?php if (is_array($result['nearest_services']??null)): ?><p>Nearest services: <?= moderation_e(match($result['nearest_services']['state']) {'ready'=>number_format((int)$result['nearest_services']['filled']).' filled','no_coordinates'=>'No coordinates',default=>'Lookup unavailable'}) ?></p><?php endif; ?>
                <?php if ($coverage!==null): require __DIR__ . '/partials/ridb-answer-coverage.php'; endif; ?>
            </details>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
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
</div>
<?php require __DIR__ . '/_footer.php'; ?>
