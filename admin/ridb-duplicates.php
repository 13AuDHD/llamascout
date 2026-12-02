<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/ridb-duplicate-review.php';

$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');
$id = is_string($_GET['id'] ?? null) ? trim($_GET['id']) : '';
$compareId = is_string($_GET['compare_id'] ?? null) ? trim($_GET['compare_id']) : '';
$review = null;
$error = '';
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
    <header class="admin-panel-header"><div><p>Read-only comparison</p><h2>Find related RIDB facilities</h2></div>
        <a class="admin-button is-secondary" href="/ridb.php">Back to Importer</a>
    </header>
    <div class="admin-user-action-box">
        <p>Review facilities that may describe the same Place. This reads existing cached records and production source links only; it does not import, link, merge, delete or call Recreation.gov.</p>
        <form method="get" action="/ridb-duplicates.php">
            <p><label for="duplicate-id">RIDB facility ID</label><br>
                <input id="duplicate-id" name="id" inputmode="numeric" pattern="[0-9]{1,20}" required value="<?= moderation_e($id) ?>"></p>
            <p><label for="compare-id">Compare a specific second ID (optional)</label><br>
                <input id="compare-id" name="compare_id" inputmode="numeric" pattern="[0-9]{1,20}" value="<?= moderation_e($compareId) ?>"></p>
            <button class="admin-button" type="submit">Find possible duplicates</button>
        </form>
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
