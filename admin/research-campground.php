<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/research-scout-coordinator.php';

$adminUser = moderation_require_admin();
header('Cache-Control: private, no-store');
$db = db();
$actor = (int)$adminUser['id'];
$placeId = filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$runId = is_string($_GET['run'] ?? null) ? $_GET['run'] : '';
$url = '/research-campground.php?id='.$placeId;
$error = ''; $place = null; $models = []; $run = null; $budget = null;
try {
    $place = admin_place_get($db,$placeId);
    if (!$place) throw new InvalidArgumentException('Place not found.');
    if ($runId !== '') $run = llama_research_batch_read($db,$placeId,$runId,$actor);
    else $models = llama_research_apply_site_models($db,$placeId);
    try { $budget = llama_research_budget_snapshot($db); } catch (Throwable $e) { /* Free scans remain usable. */ }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!is_string($_POST['csrf_token'] ?? null) || !moderation_verify_csrf($_POST['csrf_token'])) {
            throw new InvalidArgumentException('Session expired. Reload the campground research page.');
        }
        $action = $_POST['action'] ?? '';
        if ($action === 'start' && $runId === '') {
            $nonce = $_SESSION['research_campground_nonce'] ?? null;
            if (!is_array($nonce) || ($nonce['place'] ?? 0) !== $placeId
                || ($nonce['actor'] ?? 0) !== $actor || ($nonce['expires'] ?? 0) < time()
                || !is_string($_POST['nonce'] ?? null) || !hash_equals($nonce['token'],$_POST['nonce'])
                || ($_POST['confirm'] ?? '') !== '1' || !is_string($_POST['mode'] ?? null)) {
                throw new InvalidArgumentException('Confirm the research scope and reload expired forms.');
            }
            unset($_SESSION['research_campground_nonce']);
            $mode = $_POST['mode'];
            if (!in_array($mode,['free','ridb','local','web'],true)) throw new InvalidArgumentException('Choose a known research mode.');
            if (in_array($mode,['local','web'],true) && (!$budget || $budget['model_id'] !== 'gpt-6-luna'
                || $budget['available'] < llama_research_pilot_reservation($mode === 'web')
                || llama_research_openai_key(app_config()) === null || !function_exists('curl_init'))) {
                throw new InvalidArgumentException('Paid research is unavailable. Check budget and model settings, or use free research.');
            }
            $background = ($_POST['background'] ?? '') === '1';
            $runId = llama_research_batch_start($db,$placeId,$actor,$mode,$models,($_POST['auto_apply'] ?? '') === '1',$background);
            header('Location: '.$url.'&run='.$runId.($background ? '' : '&auto=1'),true,303); exit;
        }
        if (in_array($action,['enable_background','pause_background'],true) && $run !== null) {
            llama_research_scout_set_background($db,$placeId,$runId,$actor,$action==='enable_background');
            header('Location: '.$url.'&run='.$runId,true,303); exit;
        }
        if (in_array($action,['step','skip_interrupted'],true) && $run !== null) {
            $revision = filter_var($_POST['revision'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            if ($revision === false || $revision === null) throw new InvalidArgumentException('Reload the current research progress.');
            $claim = llama_research_batch_claim($db,$placeId,$runId,$actor,$revision,$action === 'skip_interrupted');
            $nextAuto = false;
            if ($claim !== null) {
                // The database claim is committed before the paid operation.
                // Release the session so the admin may work in another tab.
                session_write_close();
                ignore_user_abort(true);
                @set_time_limit(180);
                if (($claim['kind'] ?? '') === 'apply') {
                    $applied = null;
                    try { $applied = llama_research_batch_apply($db,$placeId,$actor,$claim['pending_apply']); }
                    catch (Throwable $e) { /* Saved evidence and applied markers allow a no-charge retry. */ }
                    llama_research_batch_apply_finish($db,$placeId,$runId,$actor,$claim,$applied);
                    header('Location: '.$url.'&run='.$runId.($applied !== null ? '&auto=1':''),true,303); exit;
                }
                try {
                    $out = llama_research_batch_target($db,ridb_db(),$placeId,$claim);
                } catch (Throwable $e) {
                    $out = ['result'=>llama_research_batch_empty(),'status'=>'Research step unavailable; not retried. Check saved usage before restarting.','pause'=>false];
                }
                try {
                    llama_research_batch_finish($db,$placeId,$runId,$actor,$claim,$out['result'],$out['status'],$out['pause']);
                } catch (Throwable $e) {
                    header('Location: '.$url.'&run='.$runId,true,303); exit;
                }
                $nextAuto = !$out['pause'] && !str_contains($out['status'],'not retried')
                    && !str_starts_with($out['status'],'Partial:');
            }
            header('Location: '.$url.'&run='.$runId.($nextAuto ? '&auto=1':''),true,303); exit;
        }
        throw new InvalidArgumentException('Invalid research action.');
    }
} catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
catch (Throwable $e) { $error = 'Campground research could not complete. Saved progress is retained; do not repeat uncertain paid requests.'; }

$batch = $run['result']['campground_batch'] ?? null;
$progressOnly = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['progress'] ?? '') === '1';
if ($progressOnly && (!$batch || $error !== '')) {
    http_response_code(404); exit;
}
$targetLabel = static fn(int $id): string => match ($id) {
    -3 => 'Campground cellular coverage', -2 => 'Resources', -1 => 'Rates and closures',
    0 => 'Place', default => 'Site record #'.$id
};
$live = $batch !== null && $run['status'] !== 'completed'
    && !empty($batch['background']) && ($batch['paused'] ?? '') === '';
$nonce = '';
if (!$batch && $models && session_status() === PHP_SESSION_ACTIVE) {
    $nonce = bin2hex(random_bytes(32));
    $_SESSION['research_campground_nonce'] = ['token'=>$nonce,'actor'=>$actor,'place'=>$placeId,'expires'=>time()+900];
}
$adminPageTitle = 'Research entire campground';
$adminPageEyebrow = 'Research Scout';
$adminActiveNav = 'research-scout';
if (!$progressOnly) require __DIR__ . '/_header.php';
?>
<section id="research-batch-panel" class="admin-panel research-workspace" data-live="<?= $live ? '1' : '0' ?>">
    <header class="admin-panel-header"><div><p>Campground-wide research</p><h2><?= moderation_e((string)($place['name'] ?? 'Choose a Place')) ?></h2></div>
        <a class="admin-button is-muted" href="/research-place.php?id=<?= $placeId ?>">Back to Research Place</a>
    </header>
    <div class="admin-panel-body">
        <?php if ($error !== ''): ?><div class="admin-notice is-error" role="alert"><?= moderation_e($error) ?></div><?php endif; ?>
        <div class="research-overview">
            <div class="research-stat"><span>Available research budget</span><strong><?= $budget ? moderation_e('$'.number_format($budget['available']/1000000,2)) : 'Unavailable' ?></strong><a href="/research-scout.php">Budget &amp; usage</a></div>
            <?php if ($batch !== null): ?>
                <div class="research-stat"><span>Targets researched</span><strong><?= (int)$batch['cursor'] ?> / <?= count($batch['queue']) ?></strong></div>
                <div class="research-stat"><span>Estimated research cost</span><strong><?= moderation_e('$'.number_format((int)$run['result']['estimated_microusd']/1000000,4)) ?></strong></div>
            <?php else: ?><div class="research-stat"><span>Existing Sites</span><strong><?= count($models) ?></strong></div><?php endif; ?>
        </div>
        <?php if ($batch !== null): ?>
            <?php $total = count($batch['queue']); $done = (int)$batch['cursor']; $complete = $run['status'] === 'completed'; ?>
            <p><strong><?= $done ?> / <?= $total ?> research targets processed</strong> · <?= moderation_e($batch['mode']) ?> mode</p>
            <progress max="<?= max(1,$total) ?>" value="<?= $done ?>"><?= $done ?> / <?= $total ?></progress>
            <?php if ($live): ?><p>Live progress · updates automatically every 10 seconds while this tab is visible.</p><?php endif; ?>
            <?php if (!$complete && $batch['paused'] === ''): ?>
                <?php $current = $batch['inflight'] ?? null;
                    $next = $batch['pending_apply']['site_id'] ?? $batch['queue'][$done] ?? null; ?>
                <?php if ($current !== null): ?>
                    <p><strong><?= ($current['kind'] ?? '') === 'apply' ? 'Saving findings for' : 'Researching' ?> <?= moderation_e($targetLabel((int)$current['site_id'])) ?></strong> · <?= time()-(int)$current['started'] >= 240 ? 'Outcome uncertain; check before retrying.' : 'Awaiting saved result.' ?></p>
                <?php elseif ($next !== null && $live): ?>
                    <p><strong>Waiting for Scout:</strong> <?= moderation_e($targetLabel((int)$next)) ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (!empty($batch['auto_apply'])): ?>
                <?php $answerApplications = array_filter($batch['applications'] ?? [],static fn(array $a): bool => $a['site_id'] !== -2); ?>
                <p><strong><?= array_sum(array_column($answerApplications,'applied')) ?> answers and pricing findings saved automatically</strong> ·
                    <?= array_sum(array_column($answerApplications,'remaining')) ?> proposals left for review.
                    <?php if (!empty($batch['pending_apply'])): ?> Saved research is awaiting database application.<?php endif; ?></p>
            <?php endif; ?>

            <?php if (!$complete): ?>
                <p><strong><?= !empty($batch['background']) ? 'Background Scouts enabled' : 'Browser-controlled research' ?></strong>. <?= !empty($batch['background']) ? 'The server scheduler can process this queue while the tab is closed.' : 'Start background work to continue without keeping this tab open.' ?></p>
                <form method="post" action="<?= moderation_e($url.'&run='.$runId) ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <button class="admin-button" name="action" value="<?= !empty($batch['background']) ? 'pause_background' : 'enable_background' ?>" <?= empty($batch['background']) && !empty($batch['inflight']) ? 'disabled' : '' ?>><?= !empty($batch['background']) ? 'Pause background after current step' : 'Enable background research' ?></button>
                </form>
            <?php endif; ?>
            <?php if ($batch['paused'] !== ''): ?><p role="status"><?= moderation_e($batch['paused']) ?></p><?php endif; ?>
            <?php if ($batch['review_runs']): ?>
                <h3>Saved answer groups</h3>
                <?php foreach ($batch['review_runs'] as $i=>$groupId): ?>
                    <p><a class="admin-button is-muted" href="/research-review.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($groupId) ?>">View &amp; save findings<?= count($batch['review_runs'])>1 ? ' (group '.($i+1).')':'' ?></a></p>
                <?php endforeach; ?>
                <p><?= !empty($batch['auto_apply']) ? 'See saved evidence, applied answers and remaining exceptions.':'Review and apply supported answers through the existing Place and Site workflows.' ?> Groups split automatically at the existing review limit.</p>
            <?php endif; ?>
            <?php if (!empty($batch['rates_runs'])): ?>
                <h3>Rates &amp; Closures</h3>
                <?php foreach ($batch['rates_runs'] as $rateId): ?>
                    <p><a class="admin-button is-muted" href="/research-rates-review.php?id=<?= $placeId ?>&amp;run=<?= rawurlencode($rateId) ?>">View researched pricing and seasons</a></p>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if (isset($batch['resource_findings'])): ?>
                <h3>On-site Resources</h3>
                <?php $resourceApplications = array_values(array_filter($batch['applications'] ?? [],static fn(array $a): bool => $a['site_id'] === -2));
                    $resourceResult = $resourceApplications ? end($resourceApplications) : null; ?>
                <?php if ($resourceResult): ?>
                    <p><?= count($resourceResult['linked_ids'] ?? []) ?> existing mapped Resources linked · <?= (int)$resourceResult['applied'] ?> Resources created · <?= (int)$resourceResult['existing'] ?> matching amenity groups preserved · <?= (int)$resourceResult['remaining'] ?> unresolved.</p>
                    <?php if ($resourceResult['resource_ids']): ?><p>New Resources have no GPS pin until you locate them. <a href="/place.php?id=<?= $placeId ?>">Manage Resources from the Place</a>.</p><?php endif; ?>
                <?php endif; ?>
                <?php if (!$batch['resource_findings']): ?><p>No supported shared amenity candidates.</p><?php endif; ?>
                <ul><?php foreach ($batch['resource_findings'] as $key=>$item): ?>
                    <li><strong><?= moderation_e($item['name']) ?></strong>: <?= moderation_e($resourceResult['outcomes'][$key] ?? ($item['confirmed'] ? 'Confirmed Place answer; not created in research-only mode or awaiting application.' : 'Research finding; Place answer not yet confirmed.')) ?>
                        <br><?= moderation_e($item['source_label']) ?> · <?= moderation_e($item['evidence']) ?>
                        <?php if (!empty($item['mapped_matches'])): ?><ul><?php foreach ($item['mapped_matches'] as $match): ?>
                            <li><?= moderation_e($match['name']) ?> (#<?= (int)$match['id'] ?>): <?= $match['decision']==='link' ? 'Mapped match':'Needs review' ?></li>
                        <?php endforeach; ?></ul><?php endif; ?></li>
                <?php endforeach; ?></ul>
            <?php endif; ?>
            <?php if ($complete): ?>
                <p><strong><?= !empty($batch['auto_apply']) ? 'Research and automatic enrichment complete.':'Research queue complete.' ?></strong> Unavailable or interrupted sources are listed below, not assumed to be No answers.</p>
            <?php elseif ($batch['inflight'] !== null): ?>
                <p>One research request is in progress or its outcome is uncertain. <?= $live ? 'Live progress will show its saved result.' : 'Reload to see its saved result.' ?> It will not be retried automatically.</p>
                <p><a class="admin-button is-muted" href="<?= moderation_e($url.'&run='.$runId) ?>">Refresh progress</a></p>
                <?php if (time()-(int)$batch['inflight']['started']>=240): ?>
                    <form method="post" action="<?= moderation_e($url.'&run='.$runId) ?>">
                        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                        <input type="hidden" name="revision" value="<?= (int)$batch['revision'] ?>">
                        <button class="admin-button is-secondary" name="action" value="skip_interrupted">Skip uncertain request without retrying</button>
                    </form>
                <?php endif; ?>
            <?php else: ?>
                <p><?= !empty($batch['background']) ? 'Background workers will claim the next eligible target when the scheduler is running.' : 'Leave this tab open to continue one target at a time, or enable background research. No additional per-Site confirmation is required.' ?></p>
                <form id="research-batch-next" method="post" action="<?= moderation_e($url.'&run='.$runId) ?>">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="revision" value="<?= (int)$batch['revision'] ?>">
                    <input type="hidden" name="action" value="step">
                    <button class="admin-button" type="submit">Resume research</button>
                    <a class="admin-button is-muted" href="<?= moderation_e($url.'&run='.$runId) ?>">Pause after this step</a>
                </form>
                <?php if (($_GET['auto'] ?? '') === '1' && empty($batch['background']) && $batch['paused'] === '' && $error === ''): ?>
                    <script>window.setTimeout(function(){var f=document.getElementById('research-batch-next');if(f){f.submit();}},1500);</script>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (!$complete): ?><p><a href="<?= moderation_e($url) ?>">Start a new research batch</a> after pausing this one. No paid mode is selected automatically.</p><?php else: ?><p><a href="<?= moderation_e($url) ?>">Start a new research batch</a></p><?php endif; ?>
            <?php if ($batch['statuses']): ?>
                <details><summary>Completed target results (<?= count($batch['statuses']) ?>)</summary>
                    <ul><?php foreach ($batch['statuses'] as $status): ?>
                        <li><?= (int)$status['site_id'] === -2 ? 'Resources' : ((int)$status['site_id'] === -1 ? 'Rates &amp; Closures' : ((int)$status['site_id'] === -3 ? 'Campground cellular coverage' : ((int)$status['site_id'] === 0 ? 'Place':'Site record #'.(int)$status['site_id']))) ?>: <?= moderation_e($status['status']) ?> · <?= (int)$status['count'] ?> proposed answers<?php if (isset($status['web_calls'])): ?> · <?= (int)$status['web_calls'] ?> web calls · <?= moderation_e('
                    <?php endforeach; ?></ul>
                </details>
            <?php endif; ?>
        <?php elseif ($models && $nonce !== ''): ?>
            <h3>Choose how to research</h3>
            <p class="research-secondary">Free cached research checks existing facts. Free official RIDB data also requests each exact Site from the federal data API without using AI credits. Official web research checks both before searching verified campground, exact individual Site and agency pages. Only choose a paid mode if you want to use your Research Scout budget.</p>
            <form method="post" action="<?= moderation_e($url) ?>">
                <input type="hidden" name="action" value="start">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="nonce" value="<?= moderation_e($nonce) ?>">
                <label for="batch-mode">Research mode</label>
                <select id="batch-mode" name="mode">
                    <option value="free">Free cached structured Site facts</option>
                    <option value="ridb">Free official RIDB data (cached + live)</option>
                    <option value="local">Cached facts + AI (no web)</option>
                    <option value="web">Official web research (cached facts first)</option>
                </select>
                <p><label><input type="checkbox" name="auto_apply" value="1" checked> Automatically save supported findings</label></p>
                <p class="research-secondary">Fills missing answers, eligible rates and seasons, and confirmed shared amenities without overwriting existing facts.</p>
                <p><label><input type="checkbox" name="background" value="1"> Run in background using the selected research mode</label></p>
                <p><label><input type="checkbox" name="confirm" value="1" required> Authorize the selected research mode</label></p>
                <p class="research-secondary">Paid research uses the available budget and pauses when the next request cannot fit. An official web request can temporarily reserve up to $<?= number_format(llama_research_pilot_reservation(true)/1000000,2) ?>, plus $<?= number_format(llama_research_pilot_reservation(false)/1000000,2) ?> if a separate cached AI pass is needed. Actual estimated usage is settled in the same ledger; this is not an additional fee.</p>
                <button class="admin-button" type="submit">Start campground research</button>
            </form>
            <details class="research-disclosure"><summary>How campground research works</summary><p>Cached facts are checked first. Confirmed shared amenities are matched to existing mapped Resources before any missing Resources are created. Official web batches search the exact linked Site or campground and the approved managing agency. Missing or conflicting evidence remains unresolved.</p><p>Actual usage varies. Conservative holds are released when usage is settled; uncertain requests may retain a hold.</p></details>
        <?php else: ?><p>No active Site inventory available for campground-wide research.</p><?php endif; ?>
        <p><a href="/research-scout.php">Research Scout settings and usage</a></p>
    </div>
</section>
<?php if (!$progressOnly): ?>
    <?php if ($live): ?>
        <p id="research-live-connection" class="research-secondary"></p>
        <script>
        (() => {
            const endpoint = new URL(window.location.href);
            endpoint.searchParams.set('progress', '1');
            endpoint.searchParams.delete('auto');
            const connection = document.getElementById('research-live-connection');
            let timer;
            let busy = false;
            function schedule(delay = 10000) {
                window.clearTimeout(timer);
                const panel = document.getElementById('research-batch-panel');
                if (panel && panel.dataset.live === '1' && !document.hidden) {
                    timer = window.setTimeout(refresh, delay);
                }
            }
            async function refresh() {
                if (busy || document.hidden) return;
                busy = true;
                let delay = 10000;
                const controller = new AbortController();
                const timeout = window.setTimeout(() => controller.abort(), 15000);
                try {
                    const response = await fetch(endpoint, {
                        method: 'GET', credentials: 'same-origin', cache: 'no-store',
                        signal: controller.signal
                    });
                    if (!response.ok) throw new Error('Progress unavailable');
                    const html = await response.text();
                    const incoming = new DOMParser().parseFromString(html, 'text/html')
                        .getElementById('research-batch-panel');
                    const current = document.getElementById('research-batch-panel');
                    if (!incoming || !current) throw new Error('Progress unavailable');
                    // Keep the operator's open disclosures and selection; never trigger a form.
                    const open = Array.from(current.querySelectorAll('details'), item => item.open);
                    incoming.querySelectorAll('details').forEach((item, index) => {
                        if (index < open.length) item.open = open[index];
                    });
                    const active = document.activeElement;
                    const summaryIndex = Array.from(current.querySelectorAll('summary')).indexOf(active);
                    const interacting = current.contains(active) && summaryIndex < 0;
                    if (!document.hidden && !interacting
                        && !window.getSelection()?.toString()
                        && incoming.outerHTML !== current.outerHTML) {
                        current.replaceWith(incoming);
                        if (summaryIndex >= 0) incoming.querySelectorAll('summary')[summaryIndex]?.focus({preventScroll: true});
                    }
                    connection.textContent = '';
                } catch (error) {
                    connection.textContent = 'Live progress temporarily unavailable. Retrying; your research continues on the server if enabled.';
                    delay = 30000;
                } finally {
                    window.clearTimeout(timeout);
                    busy = false;
                    schedule(delay);
                }
            }
            document.addEventListener('visibilitychange', () => schedule(document.hidden ? 10000 : 0));
            schedule();
        })();
        </script>
    <?php endif; ?>
    <?php require __DIR__ . '/_footer.php'; ?>
<?php endif; ?>
.number_format((int)($status['estimated_microusd']??0)/1000000,4)) ?> estimated AI cost<?php endif; ?></li>
                    <?php endforeach; ?></ul>
                </details>
            <?php endif; ?>
        <?php elseif ($models && $nonce !== ''): ?>
            <h3>Choose how to research</h3>
            <p class="research-secondary">Free cached research checks existing facts. Free official RIDB data also requests each exact Site from the federal data API without using AI credits. Official web research checks both before searching verified campground, exact individual Site and agency pages. Only choose a paid mode if you want to use your Research Scout budget.</p>
            <form method="post" action="<?= moderation_e($url) ?>">
                <input type="hidden" name="action" value="start">
                <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                <input type="hidden" name="nonce" value="<?= moderation_e($nonce) ?>">
                <label for="batch-mode">Research mode</label>
                <select id="batch-mode" name="mode">
                    <option value="free">Free cached structured Site facts</option>
                    <option value="ridb">Free official RIDB data (cached + live)</option>
                    <option value="local">Cached facts + AI (no web)</option>
                    <option value="web">Official web research (cached facts first)</option>
                </select>
                <p><label><input type="checkbox" name="auto_apply" value="1" checked> Automatically save supported findings</label></p>
                <p class="research-secondary">Fills missing answers, eligible rates and seasons, and confirmed shared amenities without overwriting existing facts.</p>
                <p><label><input type="checkbox" name="background" value="1"> Run in background using the selected research mode</label></p>
                <p><label><input type="checkbox" name="confirm" value="1" required> Authorize the selected research mode</label></p>
                <p class="research-secondary">Paid research uses the available budget and pauses when the next request cannot fit. An official web request can temporarily reserve up to $<?= number_format(llama_research_pilot_reservation(true)/1000000,2) ?>, plus $<?= number_format(llama_research_pilot_reservation(false)/1000000,2) ?> if a separate cached AI pass is needed. Actual estimated usage is settled in the same ledger; this is not an additional fee.</p>
                <button class="admin-button" type="submit">Start campground research</button>
            </form>
            <details class="research-disclosure"><summary>How campground research works</summary><p>Cached facts are checked first. Confirmed shared amenities are matched to existing mapped Resources before any missing Resources are created. Official web batches search the exact linked Site or campground and the approved managing agency. Missing or conflicting evidence remains unresolved.</p><p>Actual usage varies. Conservative holds are released when usage is settled; uncertain requests may retain a hold.</p></details>
        <?php else: ?><p>No active Site inventory available for campground-wide research.</p><?php endif; ?>
        <p><a href="/research-scout.php">Research Scout settings and usage</a></p>
    </div>
</section>
<?php if (!$progressOnly): ?>
    <?php if ($live): ?>
        <p id="research-live-connection" class="research-secondary"></p>
        <script>
        (() => {
            const endpoint = new URL(window.location.href);
            endpoint.searchParams.set('progress', '1');
            endpoint.searchParams.delete('auto');
            const connection = document.getElementById('research-live-connection');
            let timer;
            let busy = false;
            function schedule(delay = 10000) {
                window.clearTimeout(timer);
                const panel = document.getElementById('research-batch-panel');
                if (panel && panel.dataset.live === '1' && !document.hidden) {
                    timer = window.setTimeout(refresh, delay);
                }
            }
            async function refresh() {
                if (busy || document.hidden) return;
                busy = true;
                let delay = 10000;
                const controller = new AbortController();
                const timeout = window.setTimeout(() => controller.abort(), 15000);
                try {
                    const response = await fetch(endpoint, {
                        method: 'GET', credentials: 'same-origin', cache: 'no-store',
                        signal: controller.signal
                    });
                    if (!response.ok) throw new Error('Progress unavailable');
                    const html = await response.text();
                    const incoming = new DOMParser().parseFromString(html, 'text/html')
                        .getElementById('research-batch-panel');
                    const current = document.getElementById('research-batch-panel');
                    if (!incoming || !current) throw new Error('Progress unavailable');
                    // Keep the operator's open disclosures and selection; never trigger a form.
                    const open = Array.from(current.querySelectorAll('details'), item => item.open);
                    incoming.querySelectorAll('details').forEach((item, index) => {
                        if (index < open.length) item.open = open[index];
                    });
                    const active = document.activeElement;
                    const summaryIndex = Array.from(current.querySelectorAll('summary')).indexOf(active);
                    const interacting = current.contains(active) && summaryIndex < 0;
                    if (!document.hidden && !interacting
                        && !window.getSelection()?.toString()
                        && incoming.outerHTML !== current.outerHTML) {
                        current.replaceWith(incoming);
                        if (summaryIndex >= 0) incoming.querySelectorAll('summary')[summaryIndex]?.focus({preventScroll: true});
                    }
                    connection.textContent = '';
                } catch (error) {
                    connection.textContent = 'Live progress temporarily unavailable. Retrying; your research continues on the server if enabled.';
                    delay = 30000;
                } finally {
                    window.clearTimeout(timeout);
                    busy = false;
                    schedule(delay);
                }
            }
            document.addEventListener('visibilitychange', () => schedule(document.hidden ? 10000 : 0));
            schedule();
        })();
        </script>
    <?php endif; ?>
    <?php require __DIR__ . '/_footer.php'; ?>
<?php endif; ?>
