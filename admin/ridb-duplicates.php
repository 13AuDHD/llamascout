<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/ridb-safe-sync.php';
require_once dirname(__DIR__) . '/app/ridb-status.php';

$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');
$id = is_string($_GET['id'] ?? null) ? trim($_GET['id']) : '';
$compareId = is_string($_GET['compare_id'] ?? null) ? trim($_GET['compare_id']) : '';
$returnUrl = $_POST['return_url'] ?? $_GET['return_url'] ?? '';
if (!is_string($returnUrl) || strlen($returnUrl)>4096 || !preg_match('~^/ridb-facility\.php\?[^#\r\n]+$~D',$returnUrl)) $returnUrl='';
$review = null;
$error = '';
$notice = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $id = is_string($_POST['id'] ?? null) ? trim($_POST['id']) : '';
    $compareId = is_string($_POST['compare_id'] ?? null) ? trim($_POST['compare_id']) : '';
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])
        || ($_POST['action'] ?? '') !== 'link_source' || ($_POST['confirm_same_place'] ?? '') !== '1'
        || !is_string($_POST['fingerprint'] ?? null)) {
        $error = 'Review and explicitly confirm that both records describe the same Place.';
    } else {
        try {
            $result = llama_ridb_link_confirm(db(),ridb_db(),(int)$adminUser['id'],$id,$compareId,$_POST['fingerprint']);
            $notice = 'RIDB source linked to Place #'.$result['place_id'].'. '
                .$result['campsites'].' new Sites added; '.$result['existing_sites'].' existing Sites retained; '
                .$result['review_sites'].' potential Site conflicts skipped for review.';
            try { llama_ridb_status_reconcile(ridb_db(),db()); }
            catch (Throwable $e) { $notice .= ' Importer status index could not refresh; the association was saved.'; }
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = 'Linking did not complete. No partial source association or Site import was committed. Check the source records and retry after review.';
        }
    }
}
if ($id !== '') {
    if (!preg_match('/^[0-9]{1,20}$/D',$id) || ($compareId !== '' && !preg_match('/^[0-9]{1,20}$/D',$compareId))) {
        $error = 'Enter valid numeric RIDB facility IDs.';
    } else {
        try {
            $review = llama_ridb_duplicate_review(ridb_db(),db(),$id,$compareId);
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = 'Duplicate review could not load the local RIDB cache or production source links.';
        }
    }
}
$adminPageTitle = 'RIDB duplicate review';
$adminPageEyebrow = 'Importer';
$adminActiveNav = 'ridb';
require __DIR__ . '/_header.php';

$renderRecord = static function(array $record): void {
    $recordId = (string)$record['ridb_facility_id'];
    [$lat,$lng] = llama_ridb_import_coordinate_pair($record['latitude'] ?? null,$record['longitude'] ?? null);
    $location = implode(', ',array_filter([trim((string)($record['city'] ?? '')),trim((string)($record['state_code'] ?? ''))]));
    $linked = $record['linked_place'] ?? null;
    ?>
    <h3><?= moderation_e((string)($record['facility_name'] ?? 'Unnamed facility')) ?></h3>
    <p>RIDB #<?= moderation_e($recordId) ?> · <?= moderation_e((string)($record['facility_type_description'] ?: 'Type unknown')) ?></p>
    <dl>
        <dt>Location</dt><dd><?= moderation_e($location ?: 'Not indexed') ?></dd>
        <dt>Coordinates</dt><dd><?= $lat === null ? 'Missing or invalid pair' : moderation_e(number_format($lat,7,'.','').', '.number_format($lng,7,'.','')) ?></dd>
        <dt>Cached Sites</dt><dd><?= number_format((int)$record['cached_campsite_count']) ?> (cache only)</dd>
        <dt>Parent recreation area ID</dt><dd><?= moderation_e((string)($record['parent_rec_area_id'] ?: 'Unknown')) ?></dd>
        <dt>Last seen in cache</dt><dd><?= moderation_e((string)($record['last_seen_at'] ?: 'Unknown')) ?></dd>
        <dt>Llama Scout</dt>
        <dd><?php if ($linked): ?>
            <a href="/place.php?id=<?= (int)$linked['place_id'] ?>">Place #<?= (int)$linked['place_id'] ?>: <?= moderation_e((string)$linked['name']) ?></a>
            (<?= moderation_e((string)$linked['status']) ?>)
        <?php else: ?>Not linked<?php endif; ?></dd>
    </dl>
    <details><summary>Cached description excerpt</summary>
        <p><?= nl2br(moderation_e(llama_ridb_import_text($record['description'] ?? '') ?? 'No description')) ?></p>
    </details>
    <div class="admin-user-form-actions">
        <a class="admin-button is-secondary" href="/ridb-facility.php?id=<?= rawurlencode($recordId) ?>">Inspect facility</a>
    </div>
    <?php
};
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Source comparison and linking</p><h2>Find related RIDB facilities</h2></div>
        <a class="admin-button is-secondary" href="<?= moderation_e($returnUrl ?: '/ridb.php') ?>"><?= $returnUrl !== '' ? 'Back to facility' : 'Back to Importer' ?></a>
    </header>
    <div class="admin-user-action-box">
        <p>Review cached facilities that may describe the same Place. Comparison alone changes nothing. With explicit confirmation, import two unimported records as one Place, or link an unimported record to an active existing Place. Linking adds eligible cached Sites. Existing Place consolidation is not supported.</p>
        <form method="get" action="/ridb-duplicates.php">
            <?php if ($returnUrl !== ''): ?><input type="hidden" name="return_url" value="<?= moderation_e($returnUrl) ?>"><?php endif; ?>
            <p><label for="duplicate-id">RIDB facility ID</label><br>
                <input id="duplicate-id" name="id" inputmode="numeric" pattern="[0-9]{1,20}" required value="<?= moderation_e($id) ?>"></p>
            <p><label for="compare-id">Compare a specific second ID (optional)</label><br>
                <input id="compare-id" name="compare_id" inputmode="numeric" pattern="[0-9]{1,20}" value="<?= moderation_e($compareId) ?>"></p>
            <button class="admin-button" type="submit">Find possible duplicates</button>
        </form>
        <?php if ($notice !== ''): ?><div class="admin-user-notice is-success" role="status"><?= moderation_e($notice) ?></div><?php endif; ?>
        <?php if ($error !== ''): ?><div class="admin-user-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
    </div>
</section>
<?php if ($review !== null): ?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Selected record</p><h2>Source facility</h2></div></header>
    <div class="admin-user-action-box"><?php $renderRecord($review['anchor']); ?></div>
</section>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Possible matches</p><h2><?= count($review['candidates']) ?> records to review</h2></div></header>
    <div class="admin-user-action-box">
        <p>Examined <?= (int)$review['examined'] ?> cached records using a distinctive name token or shared parent recreation area.
            Matching descriptions, location and complementary Site coverage are clues, not proof of identity. Zero cached Sites does not establish that the campground has no Sites.</p>
        <?php if ($review['generic_name']): ?><p>The selected name is too generic for name-based matching. Use a specific second ID if needed.</p><?php endif; ?>
        <?php if ($review['truncated']): ?><p>Search or result limit reached. Additional matches may exist; enter a known second ID to compare directly.</p><?php endif; ?>
        <?php if (!$review['candidates']): ?><p>No candidates found in this bounded cache search. This does not prove the facility is unique.</p><?php endif; ?>
        <?php foreach ($review['candidates'] as $candidate): ?>
            <?php $assessment = $candidate['assessment']; ?>
            <article class="admin-panel">
                <header class="admin-panel-header"><div><p><?= !empty($candidate['manual']) ? 'Explicit ID comparison' : 'Suggested candidate' ?></p>
                    <h3><?= moderation_e(match ($assessment['level']) {
                        'strong'=>'Stronger matching signals', 'conflict'=>'Conflicting source information', default=>'Limited matching signals',
                    }) ?></h3></div></header>
                <div class="admin-user-action-box">
                    <?php $renderRecord($candidate); ?>
                    <?php if ($assessment['signals']): ?>
                        <p><strong>Matching signals</strong></p><ul>
                        <?php foreach ($assessment['signals'] as $signal): ?><li><?= moderation_e($signal) ?></li><?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($assessment['conflicts']): ?>
                        <p><strong>Conflicts to investigate</strong></p><ul>
                        <?php foreach ($assessment['conflicts'] as $conflict): ?><li><?= moderation_e($conflict) ?></li><?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($assessment['distance_km'] !== null): ?>
                        <p>Source point separation: <?= moderation_e(number_format($assessment['distance_km']*0.621371,2)) ?> mi.</p>
                    <?php endif; ?>
                    <?php $plan = llama_ridb_link_plan($review['anchor'],$candidate); ?>
                    <?php if ($plan !== null): ?>
                        <form method="post" action="/ridb-duplicates.php">
                            <?php if ($returnUrl !== ''): ?><input type="hidden" name="return_url" value="<?= moderation_e($returnUrl) ?>"><?php endif; ?>
                            <input type="hidden" name="action" value="link_source">
                            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                            <input type="hidden" name="id" value="<?= moderation_e((string)$review['anchor']['ridb_facility_id']) ?>">
                            <input type="hidden" name="compare_id" value="<?= moderation_e((string)$candidate['ridb_facility_id']) ?>">
                            <input type="hidden" name="fingerprint" value="<?= moderation_e($plan['fingerprint']) ?>">
                            <p>Link RIDB #<?= moderation_e($plan['incoming_id']) ?> to existing Place #<?= (int)$plan['place_id'] ?>:
                                <?= moderation_e($plan['place_name']) ?>. No new Place is created. Existing Sites, answers and coordinates are preserved;
                                ambiguous Site names or numbers will be skipped.</p>
                            <p><label><input type="checkbox" name="confirm_same_place" value="1" required>
                                I verified that both facility IDs describe the same campground.</label></p>
                            <button type="submit" class="admin-button">Link to existing Place</button>
                        </form>
                    <?php elseif ($pair = llama_ridb_pair_import_plan($review['anchor'],$candidate)): ?>
                        <form method="post" action="/ridb-import.php">
                            <input type="hidden" name="action" value="import_reviewed_pair">
                            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                            <input type="hidden" name="pair_primary" value="<?= moderation_e($pair['primary_id']) ?>">
                            <input type="hidden" name="pair_secondary" value="<?= moderation_e($pair['secondary_id']) ?>">
                            <input type="hidden" name="pair_fingerprint" value="<?= moderation_e($pair['fingerprint']) ?>">
                            <p>Import RIDB #<?= moderation_e($pair['primary_id']) ?> first, then link #<?= moderation_e($pair['secondary_id']) ?> and its eligible cached Sites to the same Place. The coordinate-bearing source is preferred. If linking cannot finish, the first Place stays imported and you can resume linking here.</p>
                            <p><label><input type="checkbox" name="confirm_same_place" value="1" required>
                                I verified that both facility IDs describe the same campground.</label></p>
                            <button type="submit" class="admin-button">Import as one Place</button>
                        </form>
                    <?php elseif (empty($review['anchor']['linked_place']) !== empty($candidate['linked_place'])): ?>
                        <p>Linking unavailable: verify the source match and resolve conflicts first. The destination must be active.</p>
                    <?php endif; ?>
                    <?php if (!empty($review['anchor']['linked_place']) && !empty($candidate['linked_place'])): ?>
                        <p><?= (int)$review['anchor']['linked_place']['place_id'] === (int)$candidate['linked_place']['place_id']
                            ? 'Both IDs already link to the same Place.' : 'Both IDs link to different Places. Consolidation requires separate review.' ?></p>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/_footer.php'; ?>
