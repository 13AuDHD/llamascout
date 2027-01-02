<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/usfs-road-catalog-cache.php';

moderation_require_admin();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store, max-age=0');
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);echo json_encode(['ok'=>false,'error'=>'POST is required.']);exit;}
if(!moderation_verify_csrf((string)($_POST['csrf_token']??''))){http_response_code(403);echo json_encode(['ok'=>false,'error'=>'Session expired. Reload and resume.']);exit;}
try {
    $state=(string)($_POST['state']??'');$run=max(0,(int)($_POST['run_id']??0));
    $result=llama_usfs_cache_refresh(reference_db(),$state,null,null,$run);
    echo json_encode(['ok'=>true,'result'=>$result],JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    http_response_code(503);
    echo json_encode(['ok'=>false,'error'=>!($e instanceof PDOException)&&($e instanceof InvalidArgumentException||$e instanceof RuntimeException)?$e->getMessage():'Road catalog batch could not complete. The previous catalog remains unchanged.']);
}
