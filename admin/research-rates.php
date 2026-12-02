<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-rates.php';

$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');
$db = db();
$placeId = filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$runId = is_string($_GET['run'] ?? null) ? $_GET['run'] : '';
$refresh = $_SESSION['research_pilot_ridb_refresh'] ?? [];
if (!is_array($refresh) || ($refresh['actor'] ?? 0) !== (int)$adminUser['id']
    || ($refresh['place'] ?? 0) !== $placeId || ($refresh['expires'] ?? 0) < time()) $refresh = [];
$error = '';
$place = null;
$context = null;
$current = null;
$saved = null;
$findings = [];
try {
    $place = admin_place_get($db,$placeId);
    if (!$place) throw new InvalidArgumentException('Place not found.');
    if ($runId !== '') {
        $saved = llama_research_run_get($db,$placeId,$runId);
        if (!$saved || $saved['model_id'] !== 'ridb-rates' || !is_array($saved['result']['rate_closure_findings'] ?? null)) {
            throw new InvalidArgumentException('Saved Rates & Closures scan not found for this Place.');
        }
        $findings = $saved['result']['rate_closure_findings'];
    } else {
        $context = llama_research_rates_context($db,$placeId,$refresh);
        $findings = $context['findings'];
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if ($runId !== '' || !$context || !is_string($_POST['csrf_token'] ?? null)
            || !moderation_verify_csrf($_POST['csrf_token']) || !is_string($_POST['version'] ?? null)
            || ($_POST['confirm_save'] ?? '') !== '1') {
            throw new InvalidArgumentException('Reload and confirm the current evidence scan before saving.');
        }
        $id = llama_research_rates_save($db,$placeId,(int)$adminUser['id'],$context,$_POST['version']);
        header('Location: /research-rates.php?id='.$placeId.'&run='.$id,true,303);
        exit;
    }
} catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
catch (Throwable $e) { $error = 'Rates & Closures research unavailable. Check saved research storage and linked sources.'; }
if ($place) {
    try { $current = llama_research_rates_current($db,$placeId); }
    catch (Throwable $e) { if ($error === '') $error = 'Current pricing or season information could not load. Evidence is still available.'; }
}
$adminPageTitle = 'Research Rates & Closures';
$adminPageEyebrow = 'Research Scout';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
$labels = ['fees'=>'Fees and rates','closures'=>'Closure notices','seasons'=>'Operating seasons','reservations'=>'Reservation information'];
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Free source review</p><h2><?= moderation_e((string)($place['name'] ?? 'Choose a Place')) ?></h2></div>
        <a class="admin-button is-muted" href="/research-place.php?id=<?= $placeId ?>">Back to Research Place</a>
    </header>
    <div class="admin-panel-body">
        <?php if ($error !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <p>Find published rate, season, closure and reservation statements in existing Place and linked RIDB source text. This is a free evidence scan, not a price quote or live availability check. Nothing is applied to the questionnaire, pricing or closure records.</p>
        <p><a class="admin-button is-muted" href="/campsite-pricing.php" target="_blank" rel="noopener noreferrer">Open Rates &amp; Closures editor</a></p>
        <?php if ($saved): ?>
            <p>Saved scan: <?= moderation_e($saved['created_at']) ?>. <?= moderation_e((string)($saved['result']['rate_closure_cache_status'] ?? '')) ?></p>
            <p><a href="/research-rates.php?id=<?= $placeId ?>">Scan current cached sources again</a></p>
            <?php if ($findings): ?><p><a class="admin-button" href="/research-rates-ai.php?id=<?= $placeId ?>&amp;evidence=<?= rawurlencode($runId) ?>">Preview structured AI extraction</a></p><?php endif; ?>
        <?php elseif ($context): ?>
            <p><?= moderation_e($context['cache_status']) ?></p>
            <?php foreach ($context['ridb_statuses'] as $status): ?>
                <p>RIDB #<?= moderation_e($status['id']) ?>: <?= moderation_e($status['status']) ?></p>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>
<?php if ($current !== null): ?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Current records</p><h2>Existing Rates &amp; Closures</h2></div></header>
    <div class="admin-panel-body">
        <?php if ($current['invalid']): ?><p>Existing rate card is invalid and needs review in the pricing editor.</p><?php endif; ?>
        <p>Pricing method: <?= moderation_e(ucfirst($current['profile']['mode'])) ?> · Fee classification: <?= moderation_e(ucfirst($current['profile']['fee_status'] ?? 'Not set')) ?>
            · <?= count($current['rows']) ?> rate rows · <?= count($current['seasons']) ?> season definitions (including archived)</p>
        <?php if ($current['rows']): ?>
            <details><summary>Existing rate rows</summary><ul>
                <?php foreach ($current['rows'] as $row): ?>
                    <li><?= moderation_e($row['name'] ?: $row['id']) ?> (<?= moderation_e($row['unit']) ?>)
                        <?php if ($row['price'] !== null): ?> · $<?= number_format($row['price'],2) ?> base<?php endif; ?>
                        · <?= count($row['seasons']) ?> seasonal rates</li>
                <?php endforeach; ?>
            </ul></details>
        <?php endif; ?>
        <?php if ($current['seasons']): ?>
            <details><summary>Existing operating seasons</summary><ul>
                <?php foreach ($current['seasons'] as $season): ?>
                    <li><?= moderation_e((string)$season['name']) ?>:
                        <?= moderation_e((string)(!empty($season['is_recurring']) ? ($season['start_mmdd'] ?? '') : ($season['starts_on'] ?? ''))) ?>
                        to <?= moderation_e((string)(!empty($season['is_recurring']) ? ($season['end_mmdd'] ?? '') : ($season['ends_on'] ?? ''))) ?>
                        (<?= !empty($season['is_recurring']) ? 'Annual' : 'Dated' ?><?= empty($season['is_active']) ? ', archived' : '' ?>)</li>
                <?php endforeach; ?>
            </ul></details>
        <?php endif; ?>
        <?php if ($current['facts']): ?><dl>
            <?php foreach ($current['facts'] as $fact): ?>
                <dt><?= moderation_e($fact['label']) ?></dt><dd><?= moderation_e($fact['value']) ?></dd>
            <?php endforeach; ?>
        </dl><?php endif; ?>
        <p>Current records above are read live, even when viewing older saved evidence.</p>
    </div>
</section>
<?php endif; ?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Source evidence</p><h2><?= count($findings) ?> relevant passages</h2></div></header>
    <div class="admin-panel-body">
        <?php if (!empty($context['omitted']) || !empty($saved['result']['rate_closure_omitted'])): ?><p>Some passages exceeded scan limits and were omitted.</p><?php endif; ?>
        <p>Amounts below are quoted expressions only. Check the complete available passage for Site groups, seasons, extra charges and date qualifiers. Do not assign a price or reservation method to all Sites unless the source supports it. A seasonal operating window does not establish the campground's current closure status.</p>
        <?php foreach ($findings as $finding): ?>
            <article class="admin-panel">
                <p><strong><?= moderation_e(implode(' · ',array_map(static fn($tag)=>$labels[$tag] ?? $tag,$finding['tags']))) ?></strong></p>
                <p><?= moderation_e($finding['source_label']) ?></p>
                <?php if ($finding['amounts']): ?><p>Published amounts mentioned: <?= moderation_e(implode(', ',$finding['amounts'])) ?></p><?php endif; ?>
                <details><summary>Read source passage</summary><p><?= nl2br(moderation_e($finding['evidence'])) ?></p></details>
            </article>
        <?php endforeach; ?>
        <?php if (!$findings): ?><p>No matching passages found. This does not mean camping is free, open, or first-come first-served.</p><?php endif; ?>
        <?php if ($context && $findings): ?>
            <form method="post" action="/research-rates.php?id=<?= $placeId ?>">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="version" value="<?= moderation_e(llama_research_run_hash($context)) ?>">
                <p><label><input type="checkbox" name="confirm_save" value="1" required> Save this evidence scan in Research Scout history.</label></p>
                <button class="admin-button" type="submit">Save Rates &amp; Closures research</button>
            </form>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
