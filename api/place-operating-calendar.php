<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function llama_calendar_response(array $payload,int $status=200): never {
    http_response_code($status);
    echo json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    exit;
}
if (($_SERVER['REQUEST_METHOD']??'')!=='GET') llama_calendar_response(['ok'=>false],405);
$slug=$_GET['slug']??'';
if (!is_string($slug) || $slug==='' || strlen($slug)>255) llama_calendar_response(['ok'=>false],400);
$place=place_public_by_slug($slug);
if (!$place) llama_calendar_response(['ok'=>false],404);
if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
$db=db();
// Same escaped renderer as the full public Place page; no report answers or
// restricted coordinates are returned by this calendar-only endpoint.
function place_h(mixed $value): string { return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8'); }
ob_start();
try {
    require dirname(__DIR__).'/partials/place/operating-calendar.php';
    $html=(string)ob_get_clean();
    if (trim($html)==='') llama_calendar_response(['ok'=>false],404);
    llama_calendar_response(['ok'=>true,'html'=>$html]);
} catch (Throwable $e) {
    ob_end_clean();
    llama_log_caught_exception($e,'place.operating-calendar.api');
    llama_calendar_response(['ok'=>false],500);
}
