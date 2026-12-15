<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/resource-reconcile-jobs.php';
require_once dirname(__DIR__).'/app/osm-property-lookup.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
function reconcile_reply(array $data,int $status=200): never {
    http_response_code($status); echo json_encode($data,JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
try {
    $admin=moderation_require_admin();
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') reconcile_reply(['ok'=>false,'error'=>'POST required.'],405);
    if (!moderation_verify_csrf((string)($_POST['csrf_token']??''))) reconcile_reply(['ok'=>false,'error'=>'Session expired. Reload Admin.'],403);
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    if (($_POST['phase']??'')==='property') reconcile_reply(['ok'=>true]+llama_osm_property_lookup_step(db(),(string)($_POST['region']??''),true,null,(int)($_POST['attempt']??0)));
    $result=llama_reconcile_job_step(db(),(string)($_POST['region']??''),(int)$admin['id'],($_POST['start']??'')==='1',(string)($_POST['run']??''));
    reconcile_reply(['ok'=>true]+$result);
} catch (LlamaOsmBrowserRetry $e) {
    header('Retry-After: '.$e->retryAfter);
    reconcile_reply(['ok'=>false,'retry'=>true,'error'=>$e->getMessage()],429);
} catch (PDOException $e) {
    llama_log_caught_exception($e,'admin.resource_reconcile_step');
    $temporary=in_array((string)$e->getCode(),['40001','08S01'],true)||in_array((int)($e->errorInfo[1]??0),[1205,1213,2006,2013],true);
    reconcile_reply(['ok'=>false,'retry'=>$temporary,'error'=>'Reconciliation database request failed (SQLSTATE '.$e->getCode().'). Saved progress retained.'],$temporary?503:500);
} catch (InvalidArgumentException | RuntimeException $e) {
    reconcile_reply(['ok'=>false,'error'=>$e->getMessage()],409);
} catch (Throwable $e) {
    llama_log_caught_exception($e,'admin.resource_reconcile_step');
    reconcile_reply(['ok'=>false,'error'=>'Reconciliation stopped. See server error log. Saved progress retained.'],500);
}
