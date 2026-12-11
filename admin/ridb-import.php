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
                    $result =
                        llama_ridb_safe_sync_facility(
                            $mainDb,
                            $ridbDb,
                            $userId,
                            $facilityId
                        );
                } else {
                    $result =
                        llama_ridb_import_facility(
                            $mainDb,
                            $ridbDb,
                            $userId,
                            $facilityId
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
                        $exception->getMessage(),
                ];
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
        <h2>RIDB to Llama Scout</h2>
    </div>
</header>

<p>
    New facilities receive a complete RIDB import. Existing imported
    Places use a conservative source synchronization that refreshes RIDB-owned
    facility and campsite data while preserving existing human-entered Place
    fields, amenity answers, Scout observations, and Scout photos.
</p>

<div class="admin-user-form-actions">
<a class="admin-button is-secondary" href="/nps-place-import.php">Import NPS campgrounds</a>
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
        <section class="admin-panel">
            <header class="admin-panel-header"><div><p>RIDB <?= moderation_e((string)$result['facility_id']) ?> · Place #<?= (int)$result['place_id'] ?></p><h2>Verified questionnaire answers</h2></div></header>
            <p>Current saved and derived answers, not a count of newly written answers. Site totals cover local answers on active RIDB Sites in this Place; inherited answers are not counted again.</p>
            <div class="admin-integration-table-wrap"><table class="admin-integration-table"><thead><tr><th>Place answers</th><th>RIDB Sites</th><th>Site baseline answers</th><th>Site overrides</th><th>Invalid stored answers</th></tr></thead><tbody><tr>
                <td><?= number_format($coverage['place_answers']) ?></td><td><?= number_format($coverage['sites']) ?></td><td><?= number_format($coverage['site_baseline_answers']) ?></td><td><?= number_format($coverage['site_override_answers']) ?></td><td><?= number_format($coverage['place_invalid']+$coverage['site_invalid']) ?></td>
            </tr></tbody></table></div>
            <?php if ($coverage['source_status']!=='verified'): ?>
                <p>Source comparison held: <?= moderation_e(str_replace('_',' ',$coverage['source_status'])) ?>. Local totals above are still available.</p>
            <?php else: ?>
                <p>Compared <?= number_format($coverage['compared_sites']) ?> physical Sites from this facility. Only deterministic Site mappings are included, not all cached attributes or Place-only mappings.</p>
                <?php $labels=['matched'=>'Matches source','override_preserved'=>'Override preserved','missing'=>'Missing','different'=>'Different','stored_invalid'=>'Invalid stored value','source_held'=>'Source conflict / unsupported','source_invalid'=>'Invalid source answer','no_destination'=>'No active Site question']; ?>
                <div class="admin-integration-table-wrap"><table class="admin-integration-table"><thead><tr><th>Question</th><?php foreach ($labels as $label): ?><th><?= moderation_e($label) ?></th><?php endforeach; ?></tr></thead><tbody>
                    <tr><th>Total</th><?php foreach ($labels as $key=>$label): ?><td><?= number_format($coverage['outcomes'][$key]??0) ?></td><?php endforeach; ?></tr>
                    <?php foreach ($coverage['questions'] as $question): ?>
                        <tr><td><?= moderation_e($question['label']) ?><small><?= moderation_e($question['section']) ?></small></td><?php foreach ($labels as $key=>$label): ?><td><?= number_format($question['counts'][$key]??0) ?></td><?php endforeach; ?></tr>
                    <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
<?php endforeach; ?>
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

<?php if (
    ($_SERVER['REQUEST_METHOD'] ?? '')
    !== 'POST'
): ?>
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

<?php require __DIR__ . '/_footer.php'; ?>
