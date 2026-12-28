<?php
declare(strict_types=1);

// No logged-in privileges: this resolver may expose only an anonymous public target.
// Its destination still runs the normal access controls on the canonical page.
require_once __DIR__ . '/app/database.php';
require_once __DIR__ . '/app/error-logging.php';
require_once __DIR__ . '/app/places.php';
require_once __DIR__ . '/app/short-links.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: text/plain; charset=UTF-8');

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
try {
    $code = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
    $target = llama_short_link_code($code) === null ? null : llama_short_link_resolve(db(), $code);
    if ($target !== null) {
        header('Location: ' . $target, true, 302);
        exit;
    }
    http_response_code(404);
    echo 'This Llama Scout link is unavailable.';
} catch (Throwable $exception) {
    llama_log_caught_exception($exception, 'short_link_redirect');
    http_response_code(503);
    echo 'This Llama Scout link is temporarily unavailable.';
}
