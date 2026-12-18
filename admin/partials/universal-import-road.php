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
        <?php if ($roadReview['site_error']!==''): ?><p role="alert"><?= moderation_e($roadReview['site_error']) ?> You may review and import the road alone.</p><?php endif; ?>
        <?php
        [$south,$west,$north,$east]=$roadReview['bounds'];
        $cos=max(.1,cos(deg2rad($roadReview['latitude'])));
        $scale=min(760/max(.000001,($east-$west)*$cos),360/max(.000001,$north-$south));
        $project=static fn($x,$y)=>[round(20+($x-$west)*$cos*$scale,1),round(20+($north-$y)*$scale,1)];
        ?>
        <svg viewBox="0 0 800 400" role="img" aria-label="USFS road geometry and numbered OSM camping candidates" style="width:100%;max-height:400px;background:#202522;border-radius:8px">
            <?php foreach ($roadReview['sections'] as $section):
                $coords=$section['geometry']['coordinates'];
                $stride=max(1,(int)ceil(count($coords)/1000));$draw=[];
                foreach ($coords as $i=>$p) if ($i%$stride===0 || $i===count($coords)-1) $draw[]=implode(',',$project($p[0],$p[1]));
            ?>
                <polyline points="<?= moderation_e(implode(' ',$draw)) ?>" fill="none" stroke="#b5b5b5" stroke-width="3" stroke-linejoin="round" stroke-linecap="round"/>
            <?php endforeach; ?>
            <?php $number=0;foreach ($roadReview['sites'] as $site): ++$number;[$x,$y]=$project($site['longitude'],$site['latitude']); ?>
                <circle cx="<?= $x ?>" cy="<?= $y ?>" r="7" fill="#db932c" stroke="#161616" stroke-width="1"/>
                <text x="<?= $x+9 ?>" y="<?= $y-7 ?>" fill="white" font-size="12"><?= $number ?></text>
            <?php endforeach; ?>
        </svg>
        <p><small>Grey: official road; orange: mapped camping point candidates. Preview only, not an authorization or a basemap. © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap contributors</a>.</small></p>
        <?php if ($roadReview['conflicts']['linked']): $linkedRoad=$roadReview['conflicts']['linked']; ?>
            <p>This route already belongs to <a href="/place.php?id=<?= (int)$linkedRoad['id'] ?>"><?= moderation_e($linkedRoad['name']) ?></a>. No duplicate Place will be created.</p>
        <?php else: ?>
            <form method="post" action="/universal-import.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="road_token" value="<?= moderation_e($roadReview['token']) ?>">
                <?php if ($roadReview['conflicts']['near']): ?>
                    <p>Review possible existing Places first:</p>
                    <ul><?php foreach ($roadReview['conflicts']['near'] as $near): ?><li><a href="/place.php?id=<?= (int)$near['id'] ?>"><?= moderation_e($near['name']) ?></a> (<?= moderation_e($near['status']) ?>)</li><?php endforeach; ?></ul>
                    <label><input type="checkbox" name="road_distinct" value="1" required> This is a distinct Place.</label>
                <?php endif; ?>
                <?php if ($roadReview['sites']): ?>
                    <p>Choose only points that represent individual dispersed campsites. Developed campground markers and unverified points should remain unchecked. Generated OSM identifiers are not official site numbers.</p>
                    <?php $number=0; foreach ($roadReview['sites'] as $key=>$site): ?>
                        <div class="admin-user-form-actions">
                            <label><input type="checkbox" name="road_sites[]" value="<?= moderation_e($key) ?>"> <?= ++$number ?>. <?= moderation_e($site['name']?:$site['code']) ?> · <?= moderation_e($site['kind']) ?> · <?= $site['distance'] ?> m from road</label>
                            <a href="<?= moderation_e($site['url']) ?>" target="_blank" rel="noopener">View OSM point</a>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <label><input type="checkbox" name="road_confirm" value="1" required> Confirm the road and selected Sites. Camping permission, access dates, and individual Site attributes remain unverified.</label>
                <button class="admin-button" name="action" value="road_publish">Import reviewed road and Sites</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
