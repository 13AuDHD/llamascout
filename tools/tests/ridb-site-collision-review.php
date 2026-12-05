<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/ridb-site-identity.php';

function expect_same(mixed $actual, mixed $expected, string $case): void
{
    if ($actual !== $expected) throw new RuntimeException($case . ': ' . json_encode($actual));
}
function source_site(string $id, string $name): array
{
    return ['CampsiteID'=>$id, 'CampsiteName'=>$name];
}
function held_ids(array $incoming, array $existing = []): array
{
    return array_keys(llama_ridb_site_collision_review($incoming, $existing));
}

$rows = [source_site('111', '024'), source_site('222', 'Site 24'), source_site('333', 'Campsite 0024'), source_site('444', '25')];
expect_same(held_ids($rows), ['site:111','site:222','site:333'], 'all duplicates held, unique Site eligible');
expect_same(held_ids(array_reverse($rows)), held_ids($rows), 'order independent');
expect_same(held_ids([$rows[0],$rows[0]]), [], 'repeated same external ID is not a second physical candidate');
$known = [['source_provider'=>'ridb','source_external_id'=>'111','site_code'=>'024','site_name'=>'24','is_active'=>0]];
expect_same(held_ids($rows,$known), ['site:222','site:333'], 'existing exact ID retained even if archived');
expect_same(held_ids([source_site('1','24')], [['site_name'=>'Site 024','source_provider'=>'manual']]), ['site:1'], 'manual Site protected');
expect_same(held_ids([source_site('1',''),source_site('2','1')]), ['site:1'], 'unnamed new Site held');
expect_same(held_ids([source_site('1','A 24'),source_site('2','B 24')]), [], 'explicitly distinct labels eligible');
expect_same(held_ids([source_site('1','24'),source_site('1','25')]), ['site:1'], 'inconsistent ID held');
expect_same(held_ids([source_site('1','0'),source_site('2','000')]), ['site:1','site:2'], 'zero label retained');
expect_same(held_ids([source_site('1','24'),source_site('2','24')],[]), ['site:1','site:2'], 'unknown loops not guessed');
expect_same(held_ids([
    'site:10'=>['CampsiteName'=>'24'],
    'site:20'=>['CampsiteID'=>'unexpected','CampsiteName'=>'024'],
]), ['site:10','site:20'], 'cached writer IDs used even when raw ID is absent or inconsistent');
expect_same(held_ids([
    ['CampsiteID'=>'','campsiteID'=>'10','CampsiteName'=>'','campsiteName'=>'24'],
    source_site('20','024'),
]), ['site:10','site:20'], 'first nonempty aliases match writer');
echo "RIDB Site collision review passed\n";
