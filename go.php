<?php
declare(strict_types=1);

// Public aliases use the fast anonymous path. Restricted aliases use the normal viewer session.
// The destination still runs original access controls; inaccessible codes reveal no slug.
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
        $row = llama_short_link_code($code) === null ? null : llama_short_link_find(db(), $code);
        $target = $row ? llama_short_link_destination(db(), $row) : null;
        if (!$target && $row && in_array($row['target_kind'], ['place', 'resource'], true)) {
            // Verify the exact active shareable target before initializing authenticated access.
            // Do not initialize authenticated access unless a restricted target could exist.
            $candidate = llama_short_link_entity(db(), (string) $row['target_kind'],
                (int) $row['entity_id'], true, 0, true);
            if ($candidate) {
                require_once __DIR__ . '/app/bootstrap.php';
                $viewer = current_user();
                $viewerId = is_array($viewer) ? (int) ($viewer['id'] ?? 0) : 0;
                if ($viewerId > 0) $target = llama_short_link_destination(db(), $row, $viewerId);
            }
        }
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

// Only the lookup/error page needs the regular shell; redirects above stay fast.
$status = (int) (http_response_code() ?: 200);
if ($status === 503) {
    // The safety page intentionally does not require a working database.
    $_GET['reason'] = '503';
    require __DIR__ . '/safety.php';
    exit;
}
try {
    require_once __DIR__ . '/app/bootstrap.php';
} catch (Throwable $exception) {
    llama_log_caught_exception($exception, 'short_link_lookup_page');
    $_GET['reason'] = '503';
    require __DIR__ . '/safety.php';
    exit;
}
http_response_code($status);
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
$pageTitle = 'Find by code | Llama Scout';
$pageDescription = 'Look up a Llama Scout code to open the matching Place or Resource.';
$canonicalUrl = 'https://llamascout.com/go/';
$pageRobots = 'noindex,nofollow';
$pageStyles = ['site/pages/find-by-code.css'];
require __DIR__ . '/partials/header.php';
?>
<section class="find-code-shell" aria-labelledby="find-code-heading">
    <div class="find-code-card">
        <h1 id="find-code-heading">Find by code</h1>
        <p>Enter the Llama Scout code you saw on a post or card.</p>
        <?php if ($message !== ''): ?><p class="find-code-alert" role="alert"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <form action="/go/" method="get" class="find-code-form">
            <label for="code">Llama Scout code</label>
            <div class="find-code-row">
                <input id="code" name="code" type="text" required minlength="6" maxlength="12"
                       pattern="[A-Za-z0-9]{6,12}" placeholder="m7x4kf" autocapitalize="none" autocomplete="off" spellcheck="false"
                       value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit">Go</button>
            </div>
        </form>
        <p><a href="/map.php">Return to the map</a></p>
    </div>
</section>
<?php require __DIR__ . '/partials/footer.php'; ?>
