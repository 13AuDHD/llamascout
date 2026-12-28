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

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
$message = '';
$code = is_string($_GET['code'] ?? null) ? trim($_GET['code']) : '';
try {
    if (array_key_exists('code', $_GET)) {
        $target = llama_short_link_code($code) === null ? null : llama_short_link_resolve(db(), $code);
        if ($target !== null) {
            header('Location: ' . $target, true, 302);
            exit;
        }
        http_response_code(404);
        $message = 'This Llama Scout code is unavailable. Check the code and try again.';
    }
} catch (Throwable $exception) {
    llama_log_caught_exception($exception, 'short_link_redirect');
    http_response_code(503);
    $message = 'Short links are temporarily unavailable. Please try again later.';
}
header('Content-Type: text/html; charset=UTF-8');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Find by code | Llama Scout</title>
<link rel="stylesheet" href="/css/site.css">
</head>
<body>
<main style="max-width:36rem;margin:3rem auto;padding:1.25rem">
    <h1>Find by code</h1>
    <p>Enter the Llama Scout code you saw on a post or card.</p>
    <?php if ($message !== ''): ?><p role="alert"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
    <form action="/go/" method="get" style="display:grid;gap:.75rem;max-width:22rem">
        <label for="code">Llama Scout code</label>
        <input id="code" name="code" type="text" required minlength="6" maxlength="12"
               pattern="[A-Za-z0-9]{6,12}" placeholder="m7x4kf" autocapitalize="none" autocomplete="off" spellcheck="false"
               value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>">
        <button type="submit">Go</button>
    </form>
    <p><a href="/map.php">Return to the map</a></p>
</main>
</body>
</html>
