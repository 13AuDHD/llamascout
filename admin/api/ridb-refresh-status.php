<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once dirname(__DIR__,2).'/app/ridb-refresh-worker.php';
moderation_require_admin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
try {
    echo json_encode(['ok'=>true]+llama_ridb_refresh_status(ridb_db()),JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(['ok'=>false,'message'=>'RIDB refresh status unavailable.']);
}
