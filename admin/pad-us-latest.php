<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/pad-us-sync.php';

moderation_require_admin();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store, max-age=0');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok'=>false,'error'=>'POST is required.']);
    exit;
}
if (!moderation_verify_csrf((string)($_POST['csrf_token']??''))) {
    http_response_code(403);
    echo json_encode(['ok'=>false,'error'=>'Reload and try again.']);
    exit;
}
try {
    $source=llama_pad_us_source(reference_db());
    $metadata=llama_pad_us_http_json((string)$source['base_url'], ['f'=>'json'], 12);
    echo json_encode(['ok'=>true,'release'=>llama_pad_us_version_check($source,$metadata)],JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(502);
    echo json_encode(['ok'=>false,'error'=>'Unable to verify the live USGS source version.']);
}
