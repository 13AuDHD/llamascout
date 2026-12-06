<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/nps.php';
require_once dirname(__DIR__).'/app/nps-place-bulk.php';

$admin=moderation_require_admin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !moderation_verify_csrf((string)($_POST['csrf_token']??'')))
        throw new InvalidArgumentException('Reload and sign in before resuming.');
    if (session_status()!==PHP_SESSION_ACTIVE) throw new RuntimeException('The import session is not active.');
    $job=&$_SESSION['nps_place_bulk_job'];
    if (!is_array($job)) throw new InvalidArgumentException('No saved batch. Select campgrounds first.');
    $next=filter_var($_POST['next']??null,FILTER_VALIDATE_INT);
    if ($next===false || $next<0) throw new InvalidArgumentException('Invalid batch cursor.');
    $result=llama_nps_bulk_step(nps_db(),db(),$job,(int)$admin['id'],(string)($_POST['token']??''),$next);
    session_write_close();
    echo json_encode(['ok'=>true,'job'=>$result],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    http_response_code(409);
    echo json_encode(['ok'=>false,'message'=>$e instanceof PDOException?'Database unavailable. Reload before resuming.':$e->getMessage()],JSON_INVALID_UTF8_SUBSTITUTE);
}
