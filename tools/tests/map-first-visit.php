<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/map-initial-view.php';

function expect_same(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($label . ': ' . var_export($actual, true));
    }
}

$_SERVER['HTTP_HOST'] = 'llamascout.com';
$_SERVER['REQUEST_URI'] = '/map.php?saved=1&search=Arizona';
$url = llama_sign_in_url();
expect_same('https://account.llamascout.com/login.php', strtok($url, '?'), 'Sign-in endpoint');
parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
expect_same('https://llamascout.com/map.php?saved=1&search=Arizona', $query['return'] ?? null, 'Map and query preserved');
expect_same($query['return'], llama_safe_return_url($query['return']), 'Existing authentication validator accepts the return');

$_SERVER['HTTP_HOST'] = 'www.llamascout.com';
$_SERVER['REQUEST_URI'] = '/place.php?slug=fort-wilderness';
parse_str((string) parse_url(llama_sign_in_url(), PHP_URL_QUERY), $query);
expect_same('https://www.llamascout.com/place.php?slug=fort-wilderness', $query['return'] ?? null, 'Place page preserved');

$_SERVER['HTTP_HOST'] = 'attacker.example';
$_SERVER['REQUEST_URI'] = '/map.php';
parse_str((string) parse_url(llama_sign_in_url(), PHP_URL_QUERY), $query);
expect_same('https://llamascout.com/map.php', $query['return'] ?? null, 'Untrusted Host falls back to site');
expect_same(null, llama_safe_return_url('https://attacker.example/'), 'External return rejected');

$headers = [
    'HTTP_CF_RAY' => 'example-ray',
    'HTTP_CF_IPLATITUDE' => '33.663217',
    'HTTP_CF_IPLONGITUDE' => '-114.229893',
];
expect_same(['lat' => 33.7, 'lng' => -114.2], llama_approximate_map_location($headers), 'Approximate Arizona map center');
expect_same(null, llama_approximate_map_location([]), 'No location headers');
expect_same(null, llama_approximate_map_location(array_diff_key($headers, ['HTTP_CF_RAY' => true])), 'No Cloudflare indication');
foreach ([['HTTP_CF_IPLATITUDE' => ''], ['HTTP_CF_IPLONGITUDE' => 'not numeric'], ['HTTP_CF_IPLATITUDE' => '90'], ['HTTP_CF_IPLONGITUDE' => '181'], ['HTTP_CF_IPLATITUDE' => '0', 'HTTP_CF_IPLONGITUDE' => '0']] as $override) {
    expect_same(null, llama_approximate_map_location(array_replace($headers, $override)), 'Invalid hint ignored');
}

echo "PASS: safe sign-in returns, regional location hints, absent and invalid headers.\n";
