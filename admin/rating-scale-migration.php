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
$async=($_SERVER['HTTP_X_LLAMA_CUTOVER']??'')==='1';
$action=''; $attempt=null; $stage='request received';
header('Cache-Control: no-store, private, max-age=0');
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    if (!moderation_verify_csrf((string)($_POST['csrf_token']??''))) {
        if ($async) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok'=>false,'error'=>'Session verification failed. Reload the migration page.']);
            exit;
        }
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
            // Release the browser's session lock so read-only status remains
            // accessible even while a conversion request is in flight.
            if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
            $attempt=bin2hex(random_bytes(8));
            $progress=static function(string $next) use($db,$attempt,&$stage):void {
                $stage=$next;
                error_log('Rating cutover '.$attempt.': '.$stage);
                // The first callback runs under the advisory lock, before
                // the data transaction. Never persist progress inside it.
                if ($next==='checking original guard journal') {
                    llama_rating_cutover_set($db,'rating_cutover_last_attempt',$attempt);
                    llama_rating_cutover_set($db,'rating_cutover_last_result','Started '.gmdate('Y-m-d H:i:s').' UTC; awaiting completion');
                }
            };
            $result=llama_rating_cutover_apply($db,'llama_resource_active_record','llama_resource_snapshot',$progress);
            try {
                if (llama_rating_cutover_setting($db,'rating_cutover_last_attempt')===$attempt) {
                    llama_rating_cutover_set($db,'rating_cutover_last_result','Committed '.gmdate('Y-m-d H:i:s').' UTC');
                }
            } catch (Throwable $diagnosticError) {
                error_log('Rating cutover committed; status write failed: '.$diagnosticError->getMessage());
            }
            $message='Conversion committed and v2 enabled. The site is still locked. Restore the six original guards before reopening.';
        } elseif ($action==='finish' || $action==='cancel') {
            $result=llama_rating_cutover_finish($db,$action==='cancel');
            $message=$action==='cancel'?'Migration cancelled. Original guards verified; site reopened on the legacy scale.':
                'Migration verified. All original guards restored; site reopened on 0–5.';
        } else throw new InvalidArgumentException('Unknown migration action.');
    } catch (Throwable $e) {
        $error=$e->getMessage();
        if ($action==='apply') {
            $error='Conversion stopped at '.$stage.': '.$error;
            error_log('Rating cutover '.($attempt??'not started').': '.$error);
            // Persist an error only for our own attempt and only after the
            // conversion worker has rolled back/released its transaction.
            try {
                if ($attempt!==null && !$db->inTransaction()
                    && llama_rating_cutover_setting($db,'rating_cutover_last_attempt')===$attempt) {
                    llama_rating_cutover_set($db,'rating_cutover_last_result',substr($error,0,180));
                }
            } catch (Throwable $diagnosticError) {
                error_log('Rating cutover status write failed: '.$diagnosticError->getMessage());
            }
        }
    }
    if ($async) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>$error==='','message'=>$message,'error'=>$error,
            'phase'=>llama_rating_cutover_setting($db,'rating_scale_migration_phase'),
            'version'=>llama_rating_cutover_setting($db,'place_report_rating_scale_version')??'1'],
            JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
        exit;
    }
} elseif (($_GET['preview']??'')==='1') {
    try { $result=llama_rating_cutover_preflight($db); $message='Read-only preflight passed. No data or triggers changed.'; }
    catch (Throwable $e) { $error=$e->getMessage(); }
}
$version=llama_rating_cutover_setting($db,'place_report_rating_scale_version')??'1';
$phase=llama_rating_cutover_setting($db,'rating_scale_migration_phase')??'not started';
$locked=llama_rating_cutover_setting($db,'rating_scale_migration_lock')==='1';
$lockStmt=$db->prepare('SELECT IS_USED_LOCK(?)');
$lockStmt->execute([llama_rating_cutover_lock_name($db)]);
$running=is_numeric($lockStmt->fetchColumn());
$lastResult=llama_rating_cutover_setting($db,'rating_cutover_last_result');
if (($_GET['status']??'')==='1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['phase'=>$phase,'version'=>$version,'locked'=>$locked,'running'=>$running,
        'last_result'=>$lastResult],JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    exit;
}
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
<p><strong>Conversion request:</strong> <?= $running?'Running':($lastResult===null?'No recorded attempt on this console version':$h($lastResult)) ?></p>
<p><a href="/rating-scale-migration.php">Refresh migration status (does not execute anything)</a></p>
<p id="conversion-response" role="status" aria-live="polite"></p>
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
<form id="conversion-form" method="post" action="/rating-scale-migration.php"><input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="apply">
<label><input type="checkbox" name="drained" value="1" required> Existing requests have finished; other writers remain paused.</label>
<button type="submit" <?= ($drop!==''||$running||$guardError!=='')?'disabled':'' ?>>Execute single transaction</button></form>
<?php if($running): ?><p>A conversion request holds the database lock. Do not submit again or restore guards.</p><?php endif; ?>
<?php endif; ?></section>
<section><h2>3. Restore and verify</h2>
<p>After conversion commits, or if cancelling after a rollback, restore the original guards using the SQL below. The journal persists across refreshes. Never reopen until all original guard definitions match.</p>
<?php if($running): ?><p>Do not restore guards while a request is running.</p>
<?php elseif($restore!==''): ?><textarea readonly aria-label="Restore original guards"><?= $h($restore) ?></textarea>
<?php else: ?><p>Refresh after restoring the guards. Verification checks the exact original definitions and historical digests.</p><?php endif; ?>
<?php if($phase==='committed' && $version==='2'): ?>
<form method="post"><input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="finish"><button type="submit">Verify and reopen site</button></form>
<?php elseif($phase==='prepared' && $version==='1'): ?>
<?php if(!$running && $restore==='' && $guardError===''): ?><form method="post" action="/rating-scale-migration.php"><input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="cancel"><button type="submit">Cancel after restoring guards</button></form><?php endif; ?>
<?php endif; ?></section>
<?php elseif($version==='2' && $phase==='verified'): ?>
<section><h2>Migration complete</h2><p>Version 2 is active. The site has been reopened after verification. Do not run the legacy migration again.</p></section>
<?php else: ?><p role="alert">Unexpected migration state. Do not change the marker or reopen without reviewing the database.</p><?php endif; ?>
<p><a href="/index.php">Return to Admin</a></p>
<script>
(() => {
  const form = document.getElementById('conversion-form');
  const status = document.getElementById('conversion-response');
  if (!form || !status || !window.fetch) return;
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = form.querySelector('button');
    button.disabled = true;
    status.textContent = 'Conversion request sent. Do not submit again or run SQL. Checking for a server response.';
    status.scrollIntoView({block:'center'});
    try {
      const response = await fetch(form.action, {
        method:'POST', credentials:'same-origin', cache:'no-store',
        headers:{'X-Llama-Cutover':'1','Accept':'application/json'},
        body:new URLSearchParams(new FormData(form))
      });
      if (!response.ok) throw new Error('HTTP ' + response.status);
      if (!(response.headers.get('Content-Type') || '').includes('application/json')) {
        throw new Error('Unexpected server response (possibly a redirect or hosting error)');
      }
      const data = await response.json();
      if (data.ok && data.phase === 'committed' && data.version === '2') {
        location.replace('/rating-scale-migration.php');
        return;
      }
      status.textContent = data.error || 'Conversion did not commit. Refresh migration status before retrying.';
    } catch (error) {
      status.textContent = 'No confirmed conversion response: ' + error.message +
        '. Use Refresh migration status. Do not submit again or restore guards until the database confirms the request has ended.';
    }
  });
})();
</script>
</body></html>
