<?php
// This branch reuses the existing authenticated check-in route and browser
// geolocation adapter, without creating a public report or rewarded check-in.
require_once dirname(__DIR__,2).'/app/site-occupancy.php';
require_once dirname(__DIR__,2).'/app/place-campsites.php';

header('Cache-Control: private, no-store');
$siteId=filter_var($_GET['site'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$placeId=(int)$place['id'];
$visiblePlace=place_public_by_slug($slug);
if (!$siteId || !$visiblePlace || empty($access['complete_access'])) {
    http_response_code(404); exit('Site not found.');
}
$site=llama_place_campsite($db,$placeId,$siteId);
if (!$site || !llama_site_can_read($visiblePlace,$site,true,[])) {
    http_response_code(404); exit('Site not found.');
}
$placeUrl='/place.php?slug='.rawurlencode($slug).'&site='.$siteId;
$self='/check-in.php?place='.rawurlencode($slug).'&site='.$siteId;
$ready=llama_site_occupancy_ready($db);
$action=(string)($_POST['checkin_action'] ?? '');
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if (!$ready) throw new InvalidArgumentException('Site occupancy is not available yet.');
        if (!llama_place_checkin_verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
            throw new InvalidArgumentException('Your session expired. Reload and try again.');
        }
        if ($action==='locate') {
            header('Content-Type: application/json; charset=utf-8');
            $lat=filter_var($_POST['latitude'] ?? null,FILTER_VALIDATE_FLOAT);
            $lon=filter_var($_POST['longitude'] ?? null,FILTER_VALIDATE_FLOAT);
            $accuracy=filter_var($_POST['accuracy'] ?? null,FILTER_VALIDATE_FLOAT);
            if ($lat===false || $lon===false || $accuracy===false) throw new InvalidArgumentException('A usable location is required.');
            echo json_encode(['ok'=>true,'result'=>llama_site_occupancy_preflight($userId,$placeId,$site,(float)$lat,(float)$lon,(float)$accuracy)],JSON_THROW_ON_ERROR);
            exit;
        }
        if ($action==='submit') llama_site_occupancy_submit($db,$userId,$placeId,$site,$_POST);
        elseif ($action==='checkout') llama_site_occupancy_checkout($db,$userId,$placeId,$siteId);
        else throw new InvalidArgumentException('Invalid Site check-in action.');
        header('Location: '.$self, true,303);
        exit;
    } catch (Throwable $exception) {
        if ($exception instanceof InvalidArgumentException) $error=$exception->getMessage();
        else {
            llama_log_caught_exception($exception,'site.occupancy.checkin');
            $error='Site occupancy could not be updated. Try again.';
        }
        if ($action==='locate') {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(400);
            echo json_encode(['ok'=>false,'message'=>$error]); exit;
        }
    }
}
$own=$ready ? llama_site_occupancy_own($db,$userId,$placeId,$siteId) : null;
$pageTitle='Site Check In | Llama Scout';
$pageStyles=['site/pages/check-in.css'];
$csrf=llama_place_checkin_csrf_token();
require dirname(__DIR__,2).'/partials/header.php';
?>
<main class="place-checkin-page" id="main-content" data-checkin-page
      data-place-slug="<?= checkin_h($slug) ?>" data-checkin-target="Site">
    <header class="place-checkin-heading">
        <a href="/check-in.php?place=<?= rawurlencode($slug) ?>">Back to Check Ins</a>
        <a href="<?= checkin_h($placeUrl) ?>">Back to Site</a>
        <p class="place-checkin-eyebrow">Anonymous Site check-in</p>
        <h1><?= checkin_h($place['name']) ?> · <?= checkin_h($site['display_name'] ?? 'Site') ?></h1>
        <p>Help other campers by sharing that this Site may be occupied. This is optional. Other members see only the occupancy indicator, never your name, planned departure time or check-in history.</p>
        <p>Checking in at a different Site replaces your previous active stay. This does not award points or update a Scout Report.</p>
    </header>
    <?php if ($error!==''): ?><p class="place-checkin-message is-error" role="alert"><?= checkin_h($error) ?></p><?php endif; ?>
    <?php if ($own!==null): ?>
        <section class="place-checkin-card place-checkin-success">
            <h2>Your anonymous occupancy is active</h2>
            <p>Your stay expires <?= checkin_h(checkin_viewer_date($own,'M j, Y g:i A')) ?>. You can check out early or update your remaining nights below.</p>
            <form method="post" action="<?= checkin_h($self) ?>">
                <input type="hidden" name="csrf_token" value="<?= checkin_h($csrf) ?>">
                <input type="hidden" name="checkin_action" value="checkout">
                <button class="place-checkin-button" type="submit">Check Out</button>
            </form>
        </section>
    <?php endif; ?>
    <?php if (!$ready || !llama_site_occupancy_has_coordinates($site)): ?>
        <section class="place-checkin-card"><p>Site check-in is currently unavailable. A Site must have stored coordinates.</p></section>
    <?php else: ?>
        <section class="place-checkin-card" data-checkin-location-card>
            <h2><?= $own!==null?'Update your stay':'Confirm your location' ?></h2>
            <p>Your device location is checked against this Site. Exact device coordinates are not saved.</p>
            <button type="button" class="place-checkin-button" data-checkin-locate data-csrf="<?= checkin_h($csrf) ?>">Check my location</button>
            <div data-checkin-location-status aria-live="polite"></div>
        </section>
        <section class="place-checkin-card place-checkin-confirmation" data-checkin-confirmation hidden>
            <h2>How many nights are you staying?</h2>
            <form method="post" action="<?= checkin_h($self) ?>" class="place-checkin-form">
                <input type="hidden" name="csrf_token" value="<?= checkin_h($csrf) ?>">
                <input type="hidden" name="checkin_action" value="submit">
                <input type="hidden" name="proof_token" value="" data-checkin-proof>
                <label for="occupancy-nights">Planned nights from now</label>
                <select id="occupancy-nights" name="nights" required>
                    <?php for ($n=1;$n<=30;$n++): ?>
                        <option value="<?= $n ?>"><?= $n ?> <?= $n===1?'night':'nights' ?></option>
                    <?php endfor; ?>
                </select>
                <label><input type="checkbox" name="at_site" value="1" required><span>I am camping at this specific Site.</span></label>
                <label><input type="checkbox" name="share_occupancy" value="1" required><span>Share a temporary anonymous occupancy indicator with other members.</span></label>
                <p>Your indicator expires automatically. Check out when you leave early. It is not a reservation or proof of exclusive use.</p>
                <button class="place-checkin-button" type="submit"><?= $own!==null?'Update Stay':'Check In Anonymously' ?></button>
            </form>
        </section>
        <section class="place-checkin-card place-checkin-too-far" data-checkin-too-far hidden>
            <h2>Not close enough to this Site</h2><p data-checkin-too-far-message>Check your location and Site selection.</p>
            <a class="place-checkin-button" href="<?= checkin_h($self) ?>">Try Again</a>
        </section>
        <script src="/js/check-in.js?v=<?= (int)filemtime(dirname(__DIR__,2).'/js/check-in.js') ?>"></script>
    <?php endif; ?>
</main>
<?php require dirname(__DIR__,2).'/partials/footer.php'; ?>
