<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-individual-sites.php';

$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');
$db = db();
$placeId = filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$selected = filter_var($_GET['site'] ?? '0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
$error = '';
$preview = null;
$place = null;
if ($selected === false) $error = 'Invalid Site selection.';
elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])
        || !is_string($_POST['version'] ?? null) || ($_POST['confirm_save'] ?? '') !== '1') {
        $error = 'Reload the scan and confirm saving the proposals.';
    } else {
        try {
            $id = llama_research_individual_save($db,ridb_db(),$placeId,(int)$adminUser['id'],$selected,$_POST['version']);
            header('Location: /research-review.php?id='.$placeId.'&run='.$id,true,303);
            exit;
        } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
        catch (Throwable $e) { $error = 'Could not save the scan. Check research storage and the RIDB cache.'; }
    }
}
try {
    $place = admin_place_get($db,$placeId);
    if (!$place || $selected === false) throw new InvalidArgumentException('Choose a valid Place and Site.');
    $models = llama_research_apply_site_models($db,$placeId);
    if (isset($_GET['scan'])) $preview = llama_research_individual_preview($db,ridb_db(),$placeId,$selected);
} catch (InvalidArgumentException $e) { if ($error === '') $error = $e->getMessage(); }
catch (Throwable $e) { if ($error === '') $error = 'Site scan unavailable. Check the RIDB cache and canonical Site data.'; }
$adminPageTitle = 'Research individual Sites';
$adminPageEyebrow = 'Research Scout';
$adminActiveNav = 'research-scout';
require __DIR__ . '/_header.php';
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><p>Free structured RIDB research</p><h2><?= moderation_e((string)($place['name'] ?? 'Choose a Place')) ?></h2></div>
        <a class="admin-button is-muted" href="/research-place.php?id=<?= $placeId ?>">Back to Research Place</a>
    </header>
    <div class="admin-panel-body">
        <?php if ($error !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <p>Scan existing cached RIDB campsite attributes for unanswered individual Site facts. No OpenAI credits, web searches, or questionnaire edits. Existing recorded answers and ambiguous evidence are excluded.</p>
        <?php if (!empty($models)): ?>
            <form method="get" action="/research-individual-sites.php">
                <input type="hidden" name="id" value="<?= $placeId ?>">
                <input type="hidden" name="scan" value="1">
                <label for="scan-site">Site selection</label>
                <select id="scan-site" name="site">
                    <option value="0">All active Sites</option>
                    <?php foreach ($models as $siteId=>$model): ?>
                        <option value="<?= (int)$siteId ?>" <?= $selected === (int)$siteId ? 'selected' : '' ?>><?= moderation_e($model['label']) ?> (#<?= (int)$siteId ?>)</option>
                    <?php endforeach; ?>
                </select>
                <button class="admin-button" type="submit">Scan cached RIDB attributes</button>
            </form>
        <?php endif; ?>
        <?php if ($preview !== null): ?>
            <h3><?= count($preview['result']['proposals']) ?> missing individual Site answers found</h3>
            <?php if ($selected > 0): ?>
                <p><a class="admin-button is-muted" href="/research-site-ai.php?id=<?= $placeId ?>&amp;site=<?= (int)$selected ?>">Preview additional AI research for this Site</a></p>
                <p>Optional paid research considers remaining cached text, not directly extractable structured facts.</p>
            <?php else: ?>
                <p><a class="admin-button" href="/research-campground.php?id=<?= $placeId ?>">Research entire campground (cached facts and optional official web research)</a></p>
            <?php endif; ?>
            <details><summary>Site scan coverage</summary><ul>
                <?php foreach ($preview['statuses'] as $siteId=>$status): ?>
                    <li><?= moderation_e($models[$siteId]['label']) ?>: <?= moderation_e($status) ?></li>
                <?php endforeach; ?>
            </ul></details>
            <?php foreach ($preview['result']['proposals'] as $item): ?>
                <article class="admin-panel">
                    <p><strong><?= moderation_e($item['site_label']) ?> (#<?= (int)$item['site_id'] ?>): <?= moderation_e($item['label']) ?></strong>: <?= moderation_e($item['answer_label']) ?></p>
                    <p><?= moderation_e($item['evidence']) ?></p>
                    <p>Source: <?= moderation_e($item['source_label']) ?></p>
                </article>
            <?php endforeach; ?>
            <?php if ($preview['result']['proposals']): ?>
                <form method="post" action="/research-individual-sites.php?id=<?= $placeId ?>&amp;site=<?= (int)$selected ?>&amp;scan=1">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="version" value="<?= moderation_e($preview['version']) ?>">
                    <p><label><input type="checkbox" name="confirm_save" value="1" required> Save these proposals for review, not publication.</label></p>
                    <button class="admin-button" type="submit">Save proposals and review</button>
                </form>
            <?php else: ?><p>No additional supported answers found in the selected cached records. Missing evidence is not a No answer.</p><?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
