<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/places.php';
require_once dirname(__DIR__, 2) . '/app/short-links.php';
// Isolated authentication fixtures exercise the existing real visibility SQL.
function user_has_member_access(int $userId): bool { return $userId === 42; }
function user_original_contributed_place_ids(int $userId): array { return $userId === 43 ? [2] : []; }
function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
check(strlen(LLAMA_SHORT_LINK_ALPHABET) === 31, '31 readable characters.');
for ($i = 0; $i < 100; $i++) {
    $code = llama_short_link_random_code();
    check(strlen($code) === 6 && llama_short_link_code(strtoupper($code)) === $code, 'Six-character case-insensitive code.');
}
check(llama_short_link_code('1o0lll') === null, 'Ambiguous codes rejected.');
check(llama_short_link_parse('https://llamascout.com/field-guides')['path'] === '/field-guides', 'Public paths accepted.');
foreach ([
    'https://evil.example/', '//evil.example/', 'https://llamascout.com.evil.example/',
    'https://llamascout.com@evil.example/', 'https://evil.example@llamascout.com/',
    '/admin/places.php', '/account/checkout.php', '/api/places.php', '/go/xxyz22',
    '/place.php?slug=camp&lat=1&lon=2', '/resource.php?slug=x&inline=1',
    '/place.php?slug=camp%0d%0a', '/shop.php?redirect=https://evil.example/',
    "/map.php\r\nLocation: https://evil.example/", '/\\evil.example/',
] as $bad) {
    try {
        llama_short_link_parse($bad);
        throw new RuntimeException('Unsafe URL accepted: ' . $bad);
    } catch (InvalidArgumentException) {}
}
$dsn = getenv('LLAMA_SHORT_LINK_TEST_DSN');
if (!$dsn) throw new RuntimeException('Missing isolated test database DSN.');
$db = new PDO($dsn, getenv('LLAMA_SHORT_LINK_TEST_USER'), getenv('LLAMA_SHORT_LINK_TEST_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$db->exec('CREATE TABLE places (id BIGINT PRIMARY KEY, slug VARCHAR(191) NOT NULL, status VARCHAR(32) NOT NULL, type VARCHAR(50) NOT NULL, name VARCHAR(191), city VARCHAR(100), state VARCHAR(100))');
$db->exec('CREATE TABLE place_partners (place_id BIGINT, relationship_type VARCHAR(32))');
$db->exec('CREATE TABLE resources (id BIGINT PRIMARY KEY, slug VARCHAR(191) NOT NULL, parent_place_id BIGINT NULL, is_active TINYINT NOT NULL, name VARCHAR(191), city VARCHAR(100), state_region VARCHAR(100))');
$db->exec("INSERT INTO places (id,slug,status,type) VALUES (1,'airport-park','active','developed-campground'), (2,'secret-camp','active','dispersed-camping'), (3,'demo-camp','active','developed-campground')");
$db->exec("INSERT INTO place_partners VALUES (3,'demo')");
$db->exec("INSERT INTO resources (id,slug,parent_place_id,is_active) VALUES (5,'water-tap',NULL,1), (6,'secret-facility',2,1)");
$db->exec(file_get_contents(dirname(__DIR__) . '/migrations/20261227_short_links.sql'));
$db->exec("UPDATE places SET name='Airport Park', city='Waco', state='Texas' WHERE id=1");
$db->exec("UPDATE places SET name='Airport Park secret' WHERE id=2");
$db->exec("UPDATE resources SET name='Water Tap', city='Waco', state_region='Texas' WHERE id=5");
$db->exec("UPDATE resources SET name='Water Tap private' WHERE id=6");
$search = llama_short_link_search($db, 'Airport', 'place');
check(count($search) === 2 && (int) $search[0]['id'] === 1 && !$search[0]['code'] && !(int) $search[0]['member_only'] && (int) $search[1]['member_only'] === 1, 'Admin sees public and restricted results with access labels.');
check(count(llama_short_link_search($db, 'Water Tap', 'resource')) === 2, 'Admin can allocate a restricted parent Facility alias.');
check(llama_short_link_search($db, '%_', 'place') === [], 'Search treats wildcards literally.');
$airport = llama_short_link_create($db, 'https://llamascout.com/place.php?slug=airport-park', 10);
check(llama_short_link_search($db, 'Airport Park', 'place')[0]['code'] === $airport['code'], 'Search includes the existing code after creation.');
check($airport['code'] === llama_short_link_create($db, '/place.php?slug=airport-park', 10)['code'], 'Same target reuses alias.');
check(llama_short_link_resolve($db, strtoupper($airport['code'])) === '/place.php?slug=airport-park', 'Case-insensitive lookup.');
$db->exec("UPDATE places SET slug='airport-park-waco' WHERE id=1");
check(llama_short_link_resolve($db, $airport['code']) === '/place.php?slug=airport-park-waco', 'Rename preserves link.');
check($airport['code'] === llama_short_link_create($db, '/place.php?slug=airport-park-waco', 10)['code'], 'Renamed target retains code.');
$secret = llama_short_link_create($db, '/place.php?slug=secret-camp', 10);
$facility = llama_short_link_create($db, '/resource.php?slug=secret-facility', 10);
check(llama_short_link_resolve($db, $secret['code']) === null, 'Anonymous viewer cannot resolve a restricted Place.');
check(llama_short_link_resolve($db, $secret['code'], 44) === null, 'Other free viewer cannot resolve a restricted Place.');
check(llama_short_link_resolve($db, $secret['code'], 42) === '/place.php?slug=secret-camp', 'Complete Access viewer can resolve Place.');
check(llama_short_link_resolve($db, $secret['code'], 43) === '/place.php?slug=secret-camp', 'Original contributor with durable access can resolve Place.');
check(llama_short_link_resolve($db, $facility['code']) === null && llama_short_link_resolve($db, $facility['code'], 42) === '/resource.php?slug=secret-facility', 'Facility alias follows Parent Place access.');
foreach (['/place.php?slug=demo-camp'] as $private) {
    try {
        llama_short_link_create($db, $private, 10);
        throw new RuntimeException('Nonpublic destination accepted.');
    } catch (InvalidArgumentException) {}
}
$db->exec("UPDATE places SET type='dispersed-camping' WHERE id=1");
check(llama_short_link_resolve($db, $airport['code']) === null, 'Existing alias never exposes newly restricted destination.');
$water = llama_short_link_create($db, '/resource.php?slug=water-tap', 10);
$db->exec("UPDATE resources SET slug='water-fill' WHERE id=5");
check(llama_short_link_resolve($db, $water['code']) === '/resource.php?slug=water-fill', 'Resource rename retains alias.');
$db->exec('UPDATE resources SET is_active=0 WHERE id=5');
check(llama_short_link_resolve($db, $water['code']) === null, 'Inactive Resource does not redirect.');
$page = llama_short_link_create($db, 'https://llamascout.com/membership', 10);
check(llama_short_link_resolve($db, $page['code']) === '/membership', 'Public landing-page alias.');
check($page['code'] !== $airport['code'] && $page['code'] !== $water['code'], 'Distinct targets receive distinct aliases.');
check(llama_short_link_resolve($db, 'aaaaaa') === null || in_array('aaaaaa', [$page['code'],$airport['code'],$water['code'],$secret['code'],$facility['code']], true), 'Unknown code safely returns null.');
$routes = file_get_contents(dirname(__DIR__, 2) . '/.htaccess');
check(strpos($routes, 'RewriteRule ^go/') < strpos($routes, 'RewriteRule ^([A-Za-z0-9_]{4,16})'), 'Dedicated go route before profile aliases.');
$map = file_get_contents(dirname(__DIR__, 2) . '/map.php');
check(str_contains($map, 'Find by code') && str_contains($map, 'action="/go/" method="get"') && str_contains($map, 'id="map-search"'), 'Dedicated code form preserves original search.');
check(str_contains($routes, 'RewriteRule ^go/?$ go.php [L]'), 'Code form route accepts a GET query.');
$lookup = file_get_contents(dirname(__DIR__, 2) . '/go.php');
check(str_contains($lookup, "/partials/header.php") && str_contains($lookup, "/partials/footer.php"), 'Lookup uses the real site shell.');
check(strpos($lookup, "header('Location: '") < strpos($lookup, "/partials/header.php"), 'Successful redirect happens before page rendering.');
check(str_contains($lookup, 'noindex,nofollow') && str_contains($lookup, "http_response_code(404)"), 'Lookup remains unindexed and restricted codes return unavailable.');
echo "Short links: permanent aliases, public access, renames, safe targets, and repeat creates passed.\n";
