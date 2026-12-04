<?php
declare(strict_types=1);

// This exception is local to this exact script, never a browser parameter.
define('LLAMA_RATING_CUTOVER_CONSOLE', true);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/resource-submissions.php';
require_once dirname(__DIR__).'/app/place-report/rating-scale-cutover.php';

$user=moderation_require_admin();
if (!user_has_role('owner',(int)$user['id'])) {
    http_response_code(403);
    exit('Only the Owner may operate this one-time migration.');
}
$db=db();
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$message=''; $error=''; $result=null;
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    if (!moderation_verify_csrf((string)($_POST['csrf_token']??''))) {
        http_response_code(403); exit('Invalid CSRF token.');
    }
    try {
        $action=(string)($_POST['action']??'');
        if ($action==='prepare') {
            if (($_POST['backup']??'')!=='1' || ($_POST['paused']??'')!=='1') {
                throw new InvalidArgumentException('Confirm a complete database backup and paused independent writers.');
            }
            $result=llama_rating_cutover_prepare($db);
            $message='Site locked. No answers have changed. Wait for existing requests to finish before removing the listed guards.';
        } elseif ($action==='apply') {
            if (($_POST['drained']??'')!=='1') throw new InvalidArgumentException('Confirm existing requests have finished and other writers remain paused.');
            // A shared host may enforce its own timeout. The durable phase and
            // transaction marker are authoritative even if the response is lost.
            ignore_user_abort(true);
            @set_time_limit(0);
            $result=llama_rating_cutover_apply($db,'llama_resource_active_record','llama_resource_snapshot');
            $message='Conversion committed and v2 enabled. The site is still locked. Restore the six original guards before reopening.';
        } elseif ($action==='finish' || $action==='cancel') {
            $result=llama_rating_cutover_finish($db,$action==='cancel');
            $message=$action==='cancel'?'Migration cancelled. Original guards verified; site reopened on the legacy scale.':
                'Migration verified. All original guards restored; site reopened on 0–5.';
        } else throw new InvalidArgumentException('Unknown migration action.');
    } catch (Throwable $e) {
        $error=$e->getMessage();
    }
} elseif (($_GET['preview']??'')==='1') {
    try { $result=llama_rating_cutover_preflight($db); $message='Read-only preflight passed. No data or triggers changed.'; }
    catch (Throwable $e) { $error=$e->getMessage(); }
}
$version=llama_rating_cutover_setting($db,'place_report_rating_scale_version')??'1';
$phase=llama_rating_cutover_setting($db,'rating_scale_migration_phase')??'not started';
$locked=llama_rating_cutover_setting($db,'rating_scale_migration_lock')==='1';
$drop=''; $restore=''; $guardError='';
if ($locked) {
    try {
        $journal=llama_rating_cutover_journal($db);
        $current=llama_rating_cutover_guards($db);
        $remaining=array_intersect(llama_rating_history_guard_names(),array_keys($current));
        if ($phase==='prepared' && $version==='1' && $remaining) {
            $drop=implode("\n",array_map(static fn($name)=>"DROP TRIGGER `$name`;",$remaining));
        }
        if (count($remaining)!==count(llama_rating_history_guard_names())) {
            $restore=llama_rating_cutover_missing_restore_sql($db,$journal);
        }
    } catch (Throwable $e) { $guardError=$e->getMessage(); }
}
$csrf=moderation_csrf_token();
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rating scale migration | Llama Scout Admin</title>
<style>
body{font:16px/1.5 system-ui,sans-serif;max-width:52rem;margin:2rem auto;padding:0 1rem}
section{border:1px solid #aaa;border-radius:.5rem;padding:1rem;margin:1rem 0}
textarea,pre{width:100%;box-sizing:border-box;white-space:pre-wrap;overflow-wrap:anywhere}
textarea{min-height:10rem;font:14px monospace}button{font:inherit;padding:.65rem 1rem;margin-top:.65rem}
label{display:block;margin:.65rem 0}code{overflow-wrap:anywhere}
</style></head>
<body>
<h1>Rating scale migration (#367)</h1>
<p>Scale version: <strong><?= $h($version) ?></strong> | Phase: <strong><?= $h($phase) ?></strong> | Site: <strong><?= $locked?'locked':'open' ?></strong></p>
<?php if($message!==''): ?><p role="status"><?= $h($message) ?></p><?php endif; ?>
<?php if($error!==''): ?><p role="alert"><?= $h($error) ?></p><p>Do not manually change the scale marker. If locked, restore guards before cancelling or reopening.</p><?php endif; ?>
<?php if($guardError!==''): ?><p role="alert"><?= $h($guardError) ?></p><?php endif; ?>
<?php if($result!==null): ?><details open><summary>Result</summary><pre><?= $h(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)) ?></pre></details><?php endif; ?>
<?php if(!$locked && $version==='1'): ?>
<section><h2>1. Preflight and prepare</h2>
<p>Use the read-only check first. Export the primary database (including triggers) in phpMyAdmin and keep the backup outside the web root. Keep this Owner session open. Pause import jobs, deployments and other independent writers.</p>
<p><a href="?preview=1">Run read-only preflight</a></p>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="prepare">
<label><input type="checkbox" name="backup" value="1" required> I have a complete backup including original triggers.</label>
<label><input type="checkbox" name="paused" value="1" required> Other writers and deployments are paused.</label>
<button type="submit">Prepare and lock site</button>
</form></section>
<?php elseif($locked): ?>
<section><h2>2. Convert</h2>
<p>The dedicated lock blocks ordinary primary database connections, including Admin. It does not interrupt requests already running or independent direct database clients. Ensure those have stopped.</p>
<?php if($drop!==''): ?><p>After requests drain, run exactly this SQL in the primary database in phpMyAdmin. No data is converted by this SQL.</p>
<textarea readonly aria-label="Remove six guards"><?= $h($drop) ?></textarea><?php endif; ?>
<?php if($phase==='prepared' && $version==='1'): ?>
<form method="post"><input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="apply">
<label><input type="checkbox" name="drained" value="1" required> Existing requests have finished; other writers remain paused.</label>
<button type="submit">Execute single transaction</button></form>
<?php endif; ?></section>
<section><h2>3. Restore and verify</h2>
<p>After conversion commits, or if cancelling after a rollback, restore the original guards using the SQL below. The journal persists across refreshes. Never reopen until all original guard definitions match.</p>
<?php if($restore!==''): ?><textarea readonly aria-label="Restore original guards"><?= $h($restore) ?></textarea>
<?php else: ?><p>Refresh after restoring the guards. Verification checks the exact original definitions and historical digests.</p><?php endif; ?>
<?php if($phase==='committed' && $version==='2'): ?>
<form method="post"><input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="finish"><button type="submit">Verify and reopen site</button></form>
<?php elseif($phase==='prepared' && $version==='1'): ?>
<form method="post"><input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="cancel"><button type="submit">Cancel after restoring guards</button></form>
<?php endif; ?></section>
<?php elseif($version==='2' && $phase==='verified'): ?>
<section><h2>Migration complete</h2><p>Version 2 is active. The site has been reopened after verification. Do not run the legacy migration again.</p></section>
<?php else: ?><p role="alert">Unexpected migration state. Do not change the marker or reopen without reviewing the database.</p><?php endif; ?>
<p><a href="/index.php">Return to Admin</a></p>
</body></html>
