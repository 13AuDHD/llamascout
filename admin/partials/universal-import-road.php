<?php
// Existing Universal Importer, no extra navigation or background worker.
?>
<section class="admin-panel">
    <header class="admin-panel-header"><div><h2>Dispersed camping road</h2><p>Find one official USFS road and review nearby mapped camping points.</p></div></header>
    <?php if ($roadResult): ?>
        <p><a href="/place.php?id=<?= (int)$roadResult['place_id'] ?>">Open imported Place</a></p>
    <?php endif; ?>
    <details<?= $roadReview || in_array($action,['road_discover','road_publish'],true)?' open':'' ?>>
        <summary>Find a dispersed camping road</summary>
        <form method="post" action="/universal-import.php" class="admin-form">
            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
            <label>Road name or number <input name="road_search" required maxlength="100" placeholder="FR 125.D" value="<?= moderation_e((string)($_POST['road_search']??'')) ?>"></label>
            <label>Place name (optional) <input name="road_place_name" maxlength="200" placeholder="Forebay Dispersed Camping" value="<?= moderation_e((string)($_POST['road_place_name']??'')) ?>"></label>
            <label>Nearby latitude <input name="road_latitude" inputmode="decimal" type="number" min="-85" max="85" step="any" required value="<?= moderation_e((string)($_POST['road_latitude']??'')) ?>"></label>
            <label>Nearby longitude <input name="road_longitude" inputmode="decimal" type="number" min="-180" max="180" step="any" required value="<?= moderation_e((string)($_POST['road_longitude']??'')) ?>"></label>
            <button class="admin-button" name="action" value="road_discover">Find road and mapped Sites</button>
        </form>
    </details>
    <?php if ($roadReview): ?>
        <h3><?= moderation_e($roadReview['name']) ?></h3>
        <p><?= count($roadReview['sections']) ?> road sections · <?= count($roadReview['sites']) ?> camping point candidates within 150 m</p>
        <?php if (!empty($roadReview['mvum'])): $mvum=$roadReview['mvum']; ?>
            <p>USFS road details: <?= moderation_e((string)($mvum['answers']['dispersed_road_length']??'Unknown')) ?> mi.
                <?php if ($mvum['season']): ?>Vehicle access <?= moderation_e($mvum['season']['start_mmdd']) ?> to <?= moderation_e($mvum['season']['end_mmdd']) ?> annually.
                <?php else: ?>No consistent road-wide access dates; review vehicle restrictions.<?php endif; ?>
                <a href="<?= moderation_e($mvum['source_url']) ?>" target="_blank" rel="noopener">Official MVUM record</a></p>
        <?php else: ?><p>Official vehicle access dates unavailable; road access remains unverified.</p><?php endif; ?>
        <?php if ($roadReview['site_error']!==''): ?><p role="alert"><?= moderation_e($roadReview['site_error']) ?> You may review and import the road alone.</p><?php endif; ?>
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
        <div id="road-import-map" style="height:clamp(300px,48vh,560px);width:100%;border-radius:8px" aria-label="Road and campsite review map"></div>
        <p><small>Orange: camping candidates. Grey: USFS road. Review points before importing; imagery does not establish camping permission.</small></p>
        <script type="application/json" id="road-import-map-data"><?= json_encode(['sections'=>$roadReview['sections'],'sites'=>$roadReview['sites'],'manual'=>json_decode((string)($_POST['road_manual_sites']??'[]'),true)],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
        <?php if ($roadReview['conflicts']['linked']): $linkedRoad=$roadReview['conflicts']['linked']; ?>
            <p>This route already belongs to <a href="/place.php?id=<?= (int)$linkedRoad['id'] ?>"><?= moderation_e($linkedRoad['name']) ?></a>. No duplicate Place will be created.</p>
        <?php else: ?>
            <form method="post" action="/universal-import.php" class="admin-form" id="road-import-review">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="road_token" value="<?= moderation_e($roadReview['token']) ?>">
                <?php if ($roadReview['conflicts']['near']): ?>
                    <p>Review possible existing Places first:</p>
                    <ul><?php foreach ($roadReview['conflicts']['near'] as $near): ?><li><a href="/place.php?id=<?= (int)$near['id'] ?>"><?= moderation_e($near['name']) ?></a> (<?= moderation_e($near['status']) ?>)</li><?php endforeach; ?></ul>
                    <label><input type="checkbox" name="road_distinct" value="1" required> This is a distinct Place.</label>
                <?php endif; ?>
                <input type="hidden" name="road_manual_sites" value="[]" id="road-manual-sites">
                <div class="admin-user-form-actions"><button type="button" class="admin-button" id="road-add-site" disabled>Add Site on map</button><button type="button" class="admin-button" id="road-undo-site" disabled>Remove last added Site</button></div>
                <p id="road-map-status" role="status" aria-live="polite"></p>
                <ul id="road-manual-list"></ul>
                <?php if ($roadReview['sites']): ?>
                    <p>Choose only points that represent individual dispersed campsites. Developed campground markers and unverified points should remain unchecked. Numbered labels are Llama Scout identifiers, not official site numbers.</p>
                    <?php $number=0; foreach ($roadReview['sites'] as $key=>$site): ?>
                        <div class="admin-user-form-actions">
                            <label><input type="checkbox" name="road_sites[]" value="<?= moderation_e($key) ?>" <?= in_array($key,(array)($_POST['road_sites']??[]),true)?'checked':'' ?>> <?= moderation_e($site['code']) ?><?= $site['name']!==''?' · '.moderation_e($site['name']):'' ?> · <?= moderation_e($site['kind']) ?> · <?= $site['distance'] ?> m from road</label>
                            <a href="<?= moderation_e($site['url']) ?>" target="_blank" rel="noopener">View OSM point</a>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <label><input type="checkbox" name="road_confirm" value="1" required> Confirm the road and selected Sites. Camping permission, actual road conditions and individual Site attributes remain unverified.</label>
                <button class="admin-button" name="action" value="road_publish">Import reviewed road and Sites</button>
            </form>
        <?php endif; ?>
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
        <script src="<?= moderation_e(rtrim($siteUrl??'https://llamascout.com','/').'/js/road-import-review.js') ?>"></script>
    <?php endif; ?>
</section>

