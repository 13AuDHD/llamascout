<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/page-styles.php';
function require_banner(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
foreach (['/index.php','/map.php','/go.php','/place.php','/resource.php','/privacy.php','/privacy-choices.php','/account/profile.php'] as $path) {
    $styles = llama_page_styles($path);
    require_banner(count(array_keys($styles, 'privacy-banner.css', true)) === 1, 'Privacy banner stylesheet must load exactly once for ' . $path);
}
$root = dirname(__DIR__, 2);
$banner = file_get_contents($root . '/css/privacy-banner.css');
require_banner(preg_match('/\\.privacy-banner\\s*\\{[^}]*position:\\s*fixed;/s', $banner) === 1, 'Banner must stay fixed, not become footer content.');
require_banner(!str_contains(file_get_contents($root . '/css/legal.css'), '.privacy-banner'), 'No duplicate legal-page banner styling.');
require_banner(str_contains(file_get_contents($root . '/partials/footer.php'), '/js/privacy.js'), 'Consent behavior remains shared across the public site.');
echo "Global privacy banner layout verified.\n";
