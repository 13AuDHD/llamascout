<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/resource-address-batch.php';
require_once dirname(__DIR__).'/app/osm-resource-import.php';
moderation_require_admin();
$db=db();
$ready=llama_address_batch_ready($db);
$state=mb_substr(trim((string)($_POST['state'] ?? $_GET['state'] ?? '')),0,120);
if (($_SERVER['REQUEST_METHOD'] ?? '')==='POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    try {
        $action=(string)($_POST['action'] ?? '');
        if (!in_array($action,['start','poll','status'],true)) throw new RuntimeException('Invalid address repair action.');
        if (!moderation_verify_csrf((string)($_POST['csrf_token'] ?? ''))) throw new RuntimeException('Session expired. Reload Admin.');
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        $recover=($_POST['recover_legacy']??'')==='1';
        if (!$recover && !in_array($state,llama_osm_resource_states(),true)) throw new InvalidArgumentException('Select a state from Map Data.');
        if ($recover && $state!=='') throw new InvalidArgumentException('Invalid legacy recovery request.');
        $result=llama_address_batch_run($db,$action,null,null,$state,LLAMA_ADDRESS_BATCH_SIZE,$recover);
        echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['ok'=>false,'error'=>$e instanceof PDOException?'Database operation failed. The saved job has not been resubmitted.':$e->getMessage()],JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}
$region=array_search($state,llama_osm_resource_states(),true);
header('Location: /resource-map-data.php?view=addresses'.($region!==false?'&region='.rawurlencode($region):'').'#state-address-repair',true,303);
exit;
