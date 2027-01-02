<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/nps.php';
require_once dirname(__DIR__) . '/app/nps-place-fill.php';
require_once dirname(__DIR__) . '/app/nps-batch-fill.php';
require_once dirname(__DIR__) . '/app/nps-publication-readiness.php';
require_once dirname(__DIR__) . '/app/nps-reviewed-publication-plan.php';

$adminUser = moderation_require_admin();
$adminPageTitle = 'NPS Place Enrichment';
$adminPageEyebrow = 'Map Data';
$adminActiveNav = 'nps-importer';

$query = mb_substr(trim((string) ($_GET['q'] ?? $_POST['q'] ?? '')), 0, 100);
$view = (string) ($_GET['view'] ?? 'linked');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $view = ($_POST['action'] ?? '') === 'fill_batch' ? 'batch' : 'linked';
}
if (!in_array($view, ['linked','batch','coverage'], true)) $view = 'linked';
$selectedPage = max(1, (int) ($_GET['page'] ?? $_POST['page'] ?? 1));
$inspect = trim((string) ($_GET['inspect'] ?? $_POST['inspect'] ?? ''));
$fillUrl = static function(array $overrides = []) use ($query,$selectedPage): string {
    return '/nps-place-fill.php?' . http_build_query(array_merge(
        ['view'=>'linked','q'=>$query,'page'=>$selectedPage], $overrides
    ));
};
$totalLinked = 0;
$totalPages = 1;
$page = 1;
$error = '';
$notice = '';
$matches = [];
$previews = [];
$batchPage = ['items' => [], 'has_more' => false, 'after_park' => '', 'after_id' => ''];
$batchResults = null;
$batchPreview = [];
$batchCursorPark = trim((string) ($_POST['batch_after_park'] ?? $_GET['batch_after_park'] ?? ''));
$batchCursorId = trim((string) ($_POST['batch_after_id'] ?? $_GET['batch_after_id'] ?? ''));

try {
    $mainDb = db();
    $npsDb = nps_db();
    if ($view === 'batch') {
    $batchPage = llama_nps_fill_batch_page($npsDb, $batchCursorPark, $batchCursorId, 5);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
        && ($_POST['action'] ?? '') === 'fill_batch') {
        if (!moderation_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
            throw new RuntimeException('Your session expired. Reload before applying an NPS batch.');
        }
        $batchResults = llama_nps_fill_batch_apply(
            $npsDb,
            $mainDb,
            $batchPage,
            (string) ($_POST['batch_signature'] ?? ''),
            (int) ($adminUser['id'] ?? 0),
            ($_POST['batch_include_photos'] ?? '') === '1'
        );
        $stats = $batchResults['stats'];
        $notice = 'NPS batch: ' . (int) $stats['completed'] . ' of '
            . (int) $stats['checked'] . ' checked, '
            . (int) $stats['fields_filled'] . ' missing fields filled, '
            . (int) $stats['photos_added'] . ' photos added, '
            . (int) $stats['conflicts_kept'] . ' existing conflicts preserved, '
            . (int) $stats['errors'] . ' errors.';
    }
    foreach ($batchPage['items'] as $candidate) {
        try {
            $pair = llama_nps_fill_pair(
                $npsDb, $mainDb,
                (string) $candidate['park_code'],
                (string) $candidate['record_id'],
                (string) $candidate['ridb_facility_id']
            );
            $preview = llama_nps_fill_preview($mainDb, $pair);
            $batchPreview[] = [
                'candidate' => $candidate,
                'ready' => true,
                'fields' => count($preview['fill']),
                'photos' => count($preview['images_new']),
                'conflicts' => count($preview['conflict']),
            ];
        } catch (Throwable $exception) {
            $batchPreview[] = [
                'candidate' => $candidate,
                'ready' => false,
                'error' => $exception->getMessage(),
            ];
        }
    }
    }
    if ($view === 'linked') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'fill_missing') {
        if (!moderation_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
            throw new RuntimeException('Session expired. Reload the page before importing.');
        }
        $park = trim((string) ($_POST['park'] ?? ''));
        $npsId = trim((string) ($_POST['nps_id'] ?? ''));
        $ridbId = trim((string) ($_POST['ridb_id'] ?? ''));
        if ($park === '' || $npsId === '' || $ridbId === '') {
            throw new InvalidArgumentException('The selected source pairing was incomplete.');
        }
        $result = llama_nps_fill_apply($npsDb, $mainDb, $park, $npsId, $ridbId, (int) ($adminUser['id'] ?? 0));
        $notice = 'Updated ' . $result['place_name'] . ': '
            . $result['fields_filled'] . ' empty fields filled, '
            . $result['photos_added'] . ' photos added, '
            . $result['fields_skipped'] . ' conflicting fields preserved for review.';
    }
    // Only current confirmed identities linked to an existing RIDB Place
    // enter the normal enrichment queue. Fetch light metadata first, then
    // resolve and preview just the selected page (or inspector).
    $list = $npsDb->query(
        "SELECT n.park_code, n.record_id, n.record_name, r.ridb_facility_id
           FROM nps_raw_records n
           JOIN nps_ridb_review_events r
             ON r.nps_park_code = n.park_code AND r.nps_record_id = n.record_id
      LEFT JOIN nps_ridb_review_events newer
             ON newer.nps_park_code = r.nps_park_code
            AND newer.nps_record_id = r.nps_record_id AND newer.id > r.id
          WHERE n.resource_type = 'campgrounds'
            AND r.decision = 'confirmed_match' AND newer.id IS NULL
            AND n.source_hash = r.nps_source_hash
          ORDER BY n.record_name, n.park_code, n.record_id"
    );
    $candidates = $list->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $linked = [];
    $ridbIds = array_values(array_unique(array_filter(array_column($candidates,'ridb_facility_id'))));
    foreach (array_chunk($ridbIds, 200) as $batch) {
        $stmt = $mainDb->prepare("SELECT s.source_external_id, p.id, p.name FROM place_external_sources s JOIN places p ON p.id=s.place_id
            WHERE s.source_provider='ridb' AND s.source_external_id IN (" . implode(',',array_fill(0,count($batch),'?')) . ")");
        $stmt->execute($batch);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $record) {
            $linked[(string) $record['source_external_id']][] = $record;
        }
    }
    $eligible = [];
    foreach ($candidates as $candidate) {
        $places = $linked[(string) $candidate['ridb_facility_id']] ?? [];
        if (count($places) !== 1) continue;
        $candidate['place'] = $places[0];
        if ($query !== '' && mb_stripos((string)$candidate['record_name'],$query) === false
            && mb_stripos((string)$candidate['place']['name'],$query) === false
            && strcasecmp((string)$candidate['park_code'],$query) !== 0
            && strcasecmp((string)$candidate['record_id'],$query) !== 0
            && strcmp((string)$candidate['ridb_facility_id'],$query) !== 0) continue;
        $eligible[] = $candidate;
    }
    $totalLinked = count($eligible);
    $totalPages = max(1, (int) ceil($totalLinked / 25));
    $page = min($totalPages,$selectedPage);
    $selected = $inspect === '' ? array_slice($eligible,($page-1)*25,25)
        : array_values(array_filter($eligible, static fn(array $row): bool => (string)$row['record_id'] === $inspect));
    foreach ($selected as $candidate) {
        try {
            $pair = llama_nps_fill_pair($npsDb, $mainDb,
                (string) $candidate['park_code'], (string) $candidate['record_id'],
                (string) $candidate['ridb_facility_id']);
            $preview = llama_nps_fill_preview($mainDb, $pair);
            $matches[] = ['candidate' => $candidate, 'pair' => $pair];
            $previews[(string) $candidate['record_id']] = $preview;
        } catch (RuntimeException $exception) {
            $matches[] = ['candidate' => $candidate, 'error' => $exception->getMessage()];
        }
    }
    }
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}

// Read-only cross-source coverage. Failure here must not block the proven
// single-Place / batch enrichment workflows above.
$publicationCoverage = null;
$publicationCoverageError = '';
if ($view === 'coverage') try {
    $publicationCoverage = llama_nps_publication_readiness(nps_db(), ridb_db(), db());
} catch (Throwable $coverageException) {
    $publicationCoverageError = 'The publication readiness audit could not be loaded. '
        . 'Existing import and reconciliation tools are unaffected.';
    if (function_exists('llama_log_caught_exception')) {
        llama_log_caught_exception($coverageException, 'admin.nps.publication-readiness');
    }
}

require __DIR__ . '/_header.php';
?>
<div class="nps-source-layout nps-fill-layout">
<section class="admin-panel">
    <header class="admin-panel-header">
        <h2>Enrich linked Places</h2>
        <a class="admin-button is-secondary" href="/nps-place-import.php">Back to campgrounds</a>
    </header>
    <p>Fill missing Place facts, add eligible NPS photos, and attach the confirmed NPS source. Existing values and Site records are protected.</p>
    <nav class="nps-catalog-pages" aria-label="Enrichment views">
        <?php foreach (['linked'=>'Linked Places','batch'=>'Batch enrichment','coverage'=>'Source coverage'] as $key => $label): ?>
            <a class="admin-button <?= $view === $key ? '' : 'is-secondary' ?>" href="/nps-place-fill.php?view=<?= moderation_e($key) ?>" <?= $view === $key ? 'aria-current="page"' : '' ?>><?= moderation_e($label) ?></a>
        <?php endforeach; ?>
    </nav>
</section>
<?php if ($error !== ''): ?><section class="admin-panel"><div class="admin-user-notice is-error" role="alert"><?= moderation_e($error) ?></div></section><?php endif; ?>
<?php if ($notice !== ''): ?><section class="admin-panel"><div class="admin-user-notice" role="status"><?= moderation_e($notice) ?></div></section><?php endif; ?>

<?php if ($view === 'coverage'): ?>
<section class="admin-panel" id="nps-publication-readiness">
    <header class="admin-panel-header">
        <div>
            <p>Source coverage · Read only</p>
            <h2>Source coverage</h2>
        </div>
    </header>
    <div class="admin-panel-body">
        <p>NPS and RIDB can describe the same campground. This view checks
            reviewed source identities against actual Llama Scout Place links
            before creating any records. Reviewed field decisions remain
            unpublished candidates until they are mapped and promoted safely.</p>
        <?php if ($publicationCoverageError !== ''): ?>
            <p class="admin-user-notice is-error" role="alert">
                <?= moderation_e($publicationCoverageError) ?>
            </p>
        <?php elseif ($publicationCoverage !== null): ?>
            <?php
                $coverageTotals = $publicationCoverage['totals'];
                $coveragePages = max(1, (int) ceil(count($publicationCoverage['pairs']) / 25));
                $coveragePage = min($coveragePages,max(1,(int) ($_GET['coverage_page'] ?? 1)));
                $fieldPages = max(1,(int) ceil(count($publicationCoverage['field_reviews']) / 25));
                $fieldPage = min($fieldPages,max(1,(int) ($_GET['field_page'] ?? 1)));
            ?>
            <p>
                <strong><?= (int) $coverageTotals['cached_campgrounds'] ?></strong>
                cached NPS campground records ·
                <strong><?= (int) $coverageTotals['confirmed_pairs'] ?></strong>
                confirmed source pairs ·
                <strong><?= (int) $coverageTotals['published_places'] ?></strong>
                linked to existing Places ·
                <strong><?= (int) $coverageTotals['unpublished_ridb'] ?></strong>
                RIDB facilities not yet published ·
                <strong><?= (int) $coverageTotals['stale_identities'] ?></strong>
                stale identity reviews ·
                <strong><?= (int) $coverageTotals['identity_conflicts'] ?></strong>
                identity conflicts
            </p>
            <?php if ($publicationCoverage['truncated']): ?>
                <p class="admin-user-notice is-error">
                    This preview is limited to 500 confirmed pairs;
                    the counts below are incomplete. Do not treat this as
                    an exhaustive national import inventory.
                </p>
            <?php endif; ?>
            <?php if (!$publicationCoverage['pairs']): ?>
                <p>No confirmed NPS/RIDB campground pairs are currently available.
                    Start with <a href="/nps-ridb-matches.php">identity review</a>.</p>
            <?php else: ?>
                <div class="admin-table-scroll">
                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th>NPS campground</th>
                                <th>RIDB facility</th>
                                <th>Llama Scout Place</th>
                                <th>Next action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (array_slice($publicationCoverage['pairs'],($coveragePage-1)*25,25) as $pair): ?>
                                <?php
                                $status = (string) $pair['status'];
                                $statusMessage = match ($status) {
                                    'published_place' => 'Existing Place linked',
                                    'unpublished_ridb' => 'RIDB Place not yet imported',
                                    'stale_identity' => 'NPS identity changed; re-review required',
                                    default => 'Identity conflict; investigate',
                                };
                                ?>
                                <tr>
                                    <td>
                                        <strong><?= moderation_e((string) $pair['name']) ?></strong>
                                        <small><?= moderation_e(strtoupper((string) $pair['park_code'])) ?></small>
                                    </td>
                                    <td><?= moderation_e((string) $pair['ridb_id']) ?></td>
                                    <td>
                                        <?php if ($pair['place_id'] !== null): ?>
                                            <a href="/place.php?id=<?= (int) $pair['place_id'] ?>">
                                                <?= moderation_e((string) $pair['place_name']) ?>
                                            </a>
                                        <?php else: ?>
                                            Not linked
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= moderation_e($statusMessage) ?>
                                        <?php if ($status === 'unpublished_ridb'): ?>
                                            <a href="/ridb-facility.php?id=<?= rawurlencode((string) $pair['ridb_id']) ?>">
                                                Inspect RIDB source
                                            </a>
                                        <?php elseif ($status === 'stale_identity' || $status === 'identity_conflict'): ?>
                                            <a href="/nps-ridb-matches.php">Review identity</a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php if ($coveragePages > 1): ?><nav class="nps-catalog-pages" aria-label="Coverage pages">
                <?php for ($p=1;$p<=$coveragePages;$p++): ?><a class="admin-button <?= $p === $coveragePage ? '' : 'is-secondary' ?>" href="/nps-place-fill.php?view=coverage&amp;coverage_page=<?= $p ?>&amp;field_page=<?= $fieldPage ?>" <?= $p === $coveragePage ? 'aria-current="page"' : '' ?>><?= $p ?></a><?php endfor; ?>
            </nav><?php endif; ?>

            <h3>Recorded field decisions, still awaiting publication</h3>
            <p><a href="/nps-field-reconciliation.php">Review NPS / RIDB facts</a></p>
            <?php if ($publicationCoverage['review_error'] !== ''): ?>
                <p><?= moderation_e((string) $publicationCoverage['review_error']) ?></p>
            <?php elseif (!$publicationCoverage['field_reviews']): ?>
                <p>No field decisions are recorded for these confirmed identities.</p>
            <?php else: ?>
                <?php $reviewSummary = llama_nps_review_publication_summary($publicationCoverage['field_reviews']); ?>
                <p>
                    <strong><?= (int) $reviewSummary['ready_to_compare'] ?></strong>
                    reviewed decisions ready for destination checks ·
                    <strong><?= (int) $reviewSummary['stale'] ?></strong>
                    stale source decisions ·
                    <strong><?= (int) $reviewSummary['waiting_for_place'] ?></strong>
                    waiting for an existing Place
                </p>
                <p>This is a publication preflight, not an Apply action. It keeps
                    Site counts, rate cards, coordinates, and reservation inventories
                    separate so reviewed decisions cannot overwrite approved Scout data.</p>
                <div class="admin-table-scroll">
                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th>Campground</th>
                                <th>Field</th>
                                <th>Reviewed choice</th>
                                <th>Publication state</th>
                                <th>Destination and next check</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (array_slice($publicationCoverage['field_reviews'],($fieldPage-1)*25,25) as $review): ?>
                                <?php
                                $plan = llama_nps_review_publication_preflight($review);
                                $reviewState = match ((string) $review['status']) {
                                    'reviewed_not_published' => 'Current review, not published',
                                    'waiting_for_place' => 'Awaiting the existing RIDB Place',
                                    'stale_sources' => 'Sources changed; review again',
                                    default => 'Still unresolved',
                                };
                                ?>
                                <tr>
                                    <td><?= moderation_e((string) $review['campground']) ?></td>
                                    <td><?= moderation_e((string) $review['field_key']) ?></td>
                                    <td>
                                        <?= moderation_e((string) $review['value']) ?>
                                        <small><?= moderation_e((string) $review['decision']) ?></small>
                                    </td>
                                    <td>
                                        <?= moderation_e($reviewState) ?>
                                        <?php if ($review['place_id'] !== null): ?>
                                            <a href="/place.php?id=<?= (int) $review['place_id'] ?>">
                                                Inspect Place
                                            </a>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <strong><?= moderation_e($plan['name']) ?></strong>
                                        <small><?= moderation_e($plan['reason']) ?></small>
                                        <small><?= moderation_e($plan['note']) ?></small>
                                        <?php if ($plan['question_key'] !== null): ?>
                                            <small>Canonical key: <code><?= moderation_e($plan['question_key']) ?></code></small>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($fieldPages > 1): ?><nav class="nps-catalog-pages" aria-label="Recorded field decision pages">
                    <?php for ($p=1;$p<=$fieldPages;$p++): ?><a class="admin-button <?= $p === $fieldPage ? '' : 'is-secondary' ?>" href="/nps-place-fill.php?view=coverage&amp;coverage_page=<?= $coveragePage ?>&amp;field_page=<?= $p ?>" <?= $p === $fieldPage ? 'aria-current="page"' : '' ?>><?= $p ?></a><?php endfor; ?>
                </nav><?php endif; ?>
                <p>These are reviewed interpretations, not proof that the
                    corresponding Scout Report answer, rate card or map
                    coordinate has been published. Reconciliation decisions
                    must preserve existing manual corrections and source history.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>

<?php endif; ?>
<?php if ($view === 'batch'): ?>
<section class="admin-panel" id="nps-batch-fill">
    <header class="admin-panel-header">
        <div>
            <p>Source-matched enrichment</p>
            <h2>Fill confirmed campgrounds in batches</h2>
        </div>
    </header>
    <div class="admin-panel-body">
        <p>Process up to five confirmed NPS/RIDB campground pairs per request.
            Matches must still have a current human-approved identity and
            an existing published RIDB Place. This fills only missing
            Place facts. It never creates duplicate Places or Site numbers,
            and never replaces approved answers.</p>
        <p>Photos are optional because matching URLs does not yet detect visually
            duplicate images from different sources.</p>
        <?php if (!$batchPage['items']): ?>
            <p>No current confirmed NPS/RIDB pairs remain at this position.
                <a href="/nps-ridb-matches.php">Review or confirm more source matches</a>.</p>
        <?php else: ?>
            <div class="admin-table-scroll">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>NPS campground</th>
                            <th>RIDB facility ID</th>
                            <th>Missing fields</th>
                            <th>New photo URLs</th>
                            <th>Existing conflicts</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($batchPreview as $item): ?>
                            <?php $candidate = $item['candidate']; ?>
                            <tr>
                                <td>
                                    <strong><?= moderation_e((string) $candidate['record_name']) ?></strong>
                                    <small><?= moderation_e(strtoupper((string) $candidate['park_code'])) ?></small>
                                    <?php if (!$item['ready']): ?>
                                        <p class="admin-place-seasons-message is-error">
                                            Not ready: <?= moderation_e((string) $item['error']) ?>
                                        </p>
                                    <?php endif; ?>
                                </td>
                                <td><?= moderation_e((string) $candidate['ridb_facility_id']) ?></td>
                                <td><?= $item['ready'] ? (int) $item['fields'] : 'Unavailable' ?></td>
                                <td><?= $item['ready'] ? (int) $item['photos'] : 'Unavailable' ?></td>
                                <td><?= $item['ready'] ? (int) $item['conflicts'] : 'Unavailable' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <form class="admin-form" method="post" action="/nps-place-fill.php?view=batch#nps-batch-fill">
                <input type="hidden" name="action" value="fill_batch">
                <input type="hidden" name="csrf_token"
                       value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="batch_after_park"
                       value="<?= moderation_e($batchCursorPark) ?>">
                <input type="hidden" name="batch_after_id"
                       value="<?= moderation_e($batchCursorId) ?>">
                <input type="hidden" name="batch_signature"
                       value="<?= moderation_e(llama_nps_fill_batch_signature($batchPage['items'])) ?>">
                <label class="admin-checkbox-row">
                    <input type="checkbox" name="batch_include_photos" value="1">
                    Also add NPS photos whose URLs are not already saved
                </label>
                <button class="admin-button" type="submit">
                    Apply this batch (<?= count($batchPage['items']) ?> campgrounds)
                </button>
            </form>
            <div class="admin-user-form-actions">
                <?php if ($batchPage['has_more']): ?>
                    <a class="admin-button is-secondary"
                       href="/nps-place-fill.php?<?= moderation_e(http_build_query([
                           'view' => 'batch',
                           'batch_after_park' => $batchPage['after_park'],
                           'batch_after_id' => $batchPage['after_id'],
                       ])) ?>#nps-batch-fill">
                        Preview next five
                    </a>
                <?php endif; ?>
                <?php if ($batchCursorPark !== ''): ?>
                    <a class="admin-button is-secondary"
                       href="/nps-place-fill.php?view=batch#nps-batch-fill">Start from first batch</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($batchResults !== null): ?>
            <h3>Batch results</h3>
            <ul>
                <?php foreach ($batchResults['results'] as $item): ?>
                    <li>
                        <strong><?= moderation_e((string) $item['name']) ?>:</strong>
                        <?= moderation_e((string) $item['message']) ?>
                        <?php if (!empty($item['place_id'])): ?>
                            <a href="/place.php?id=<?= (int) $item['place_id'] ?>">Open Place</a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</section>

<?php endif; ?>
<?php if ($view === 'linked' && $error === ''): ?>
<section class="admin-panel">
    <header class="admin-panel-header"><h2><?= $totalLinked ?> matching linked Places</h2>
        <?php if ($inspect !== ''): ?><a class="admin-button is-secondary" href="<?= moderation_e($fillUrl()) ?>">Back to linked Places</a><?php endif; ?>
    </header>
    <?php if ($inspect === ''): ?>
    <form class="nps-match-filters" method="get" action="/nps-place-fill.php">
        <input type="hidden" name="view" value="linked">
        <label><span>Campground, Place name, park code or RIDB ID</span><input type="search" name="q" value="<?= moderation_e($query) ?>" maxlength="100"></label>
        <button class="admin-button" type="submit">Apply filter</button>
        <a class="admin-button is-secondary" href="/nps-place-fill.php">Clear</a>
    </form>
    <p>Page <?= $page ?> of <?= $totalPages ?> · 25 per page</p>
    <?php if (!$matches): ?>
        <p>No current confirmed, RIDB-linked Places match<?= $query !== '' ? ' this search' : '' ?>. Check <a href="/nps-place-fill.php?view=coverage">Source coverage</a> for confirmed campgrounds awaiting import, or <a href="/nps-ridb-matches.php">Review source matches</a> to confirm identities.</p>
    <?php else: ?>
    <div class="admin-table-wrap">
        <table class="admin-table"><thead><tr><th>Campground / Place</th><th>Missing facts</th><th>New photos</th><th>Protected conflicts</th><th>Action</th></tr></thead><tbody>
        <?php foreach ($matches as $item):
            $row = $item['candidate'];
            $preview = $previews[(string)$row['record_id']] ?? null; ?>
            <tr><td><strong><?= moderation_e($row['record_name']) ?></strong><p><?= moderation_e(strtoupper($row['park_code'])) ?> · <a href="/place.php?id=<?= (int)$row['place']['id'] ?>"><?= moderation_e($row['place']['name']) ?></a></p></td>
            <td><?= $preview === null ? 'Unavailable' : count($preview['fill']) ?></td>
            <td><?= $preview === null ? 'Unavailable' : count($preview['images_new']) ?></td>
            <td><?= $preview === null ? 'Unavailable' : count($preview['conflict']) ?></td>
            <td><a class="admin-button is-secondary" href="<?= moderation_e($fillUrl(['page'=>$page,'inspect'=>$row['record_id']])) ?>"><?= $preview === null ? 'Review issue' : 'Preview' ?></a></td></tr>
        <?php endforeach; ?>
        </tbody></table>
    </div>
    <?php if ($totalPages > 1): ?><nav class="nps-catalog-pages" aria-label="Linked Place pages">
        <?php for ($p=1;$p<=$totalPages;$p++): ?><a class="admin-button <?= $p === $page ? '' : 'is-secondary' ?>" href="<?= moderation_e($fillUrl(['page'=>$p])) ?>" <?= $p === $page ? 'aria-current="page"' : '' ?>><?= $p ?></a><?php endfor; ?>
    </nav><?php endif; ?>
    <?php endif; ?>
    <?php elseif (!$matches): ?><p>This campground no longer has a current linked source match. Return to the list.</p><?php endif; ?>
</section>
<?php if ($inspect !== ''): ?>
<?php foreach ($matches as $item): ?>
    <?php $row = $item['candidate']; $preview = $previews[(string) $row['record_id']] ?? null; ?>
    <section class="admin-panel">
        <header class="admin-panel-header">
            <div>
                <p><?= moderation_e(strtoupper((string) $row['park_code'])) ?> ·
                    RIDB <?= moderation_e((string) $row['ridb_facility_id']) ?></p>
                <h2><?= moderation_e((string) $row['record_name']) ?></h2>
            </div>
        </header>
        <div class="admin-panel-body">
            <?php if ($preview === null): ?>
                <p><?= moderation_e((string) ($item['error'] ?? 'Unable to compare this campground.')) ?></p>
            <?php else: ?>
                <p><strong><?= count($preview['fill']) ?></strong> empty fields available to fill;
                    <strong><?= count($preview['conflict']) ?></strong> different existing values protected;
                    <strong><?= count($preview['images_new']) ?></strong> additional photo URLs.</p>
                <?php if ($preview['fill']): ?>
                    <details>
                        <summary>Fields that can be filled (<?= count($preview['fill']) ?>)</summary>
                        <ul>
                            <?php foreach ($preview['fill'] as $field => $value): ?>
                                <li><strong><?= moderation_e($field) ?>:</strong>
                                    <?= moderation_e((string) $value) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endif; ?>
                <details>
                    <summary>Preserved for review (<?= count($preview['conflict']) ?>)</summary>
                    <?php if (!$preview['conflict']): ?>
                        <p>No conflicting mapped Place fields.</p>
                    <?php else: ?>
                        <table class="admin-table">
                            <thead><tr><th>Field</th><th>Existing value</th><th>NPS value (not applied)</th></tr></thead>
                            <tbody>
                            <?php foreach ($preview['conflict'] as $field => $values): ?>
                                <tr>
                                    <td><?= moderation_e($field) ?></td>
                                    <td><?= moderation_e((string) $values['existing']) ?></td>
                                    <td><?= moderation_e((string) $values['nps']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </details>
                <p>Other information remains in the NPS source cache.
                    Similar photos at different URLs may still require later visual deduplication.</p>
                <form class="admin-form" method="post" action="/nps-place-fill.php">
                    <input type="hidden" name="action" value="fill_missing">
                    <input type="hidden" name="q" value="<?= moderation_e($query) ?>">
                    <input type="hidden" name="page" value="<?= $page ?>">
                    <input type="hidden" name="inspect" value="<?= moderation_e($inspect) ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="park" value="<?= moderation_e((string) $row['park_code']) ?>">
                    <input type="hidden" name="nps_id" value="<?= moderation_e((string) $row['record_id']) ?>">
                    <input type="hidden" name="ridb_id" value="<?= moderation_e((string) $row['ridb_facility_id']) ?>">
                    <button class="admin-button" type="submit" >Apply enrichment and link NPS source</button>
                </form>
            <?php endif; ?>
        </div>
    </section>
<?php endforeach; ?>

<?php endif; ?>
<?php endif; ?>
</div>
<?php require __DIR__ . '/_footer.php'; ?>
