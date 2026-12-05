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
function loop_site(string $id, string $name, string $loop, string $type = 'STANDARD NONELECTRIC'): array
{
    return source_site($id, $name) + ['Loop'=>$loop,'CampsiteType'=>$type,'FacilityID'=>'232355'];
}
$houston = [
    loop_site('10055842','027','ELK'),
    loop_site('73593','027','MULE','EQUESTRIAN NONELECTRIC'),
    loop_site('73115','027','MANAGEMENT SITES 2','MANAGEMENT'),
    loop_site('73234','027','MANAGEMENT SITES 3','MANAGEMENT'),
];
$check = static fn(array $raw, array $existing = [], ?string $facility = '232355'): array =>
    array_keys(llama_ridb_site_collision_review($raw,$existing,$facility));
expect_same($check($houston), ['site:73115','site:73234'], 'Houston Mesa: distinct public loops, hold management');
expect_same($check(array_reverse($houston)), $check($houston), 'loop result independent of source order');
expect_same($check($houston, [], null), ['site:10055842','site:73115','site:73234','site:73593'], 'without migration keep public repeated labels held');
expect_same($check([loop_site('1','024','ELK'),loop_site('2','24','Elk Loop')]), ['site:1','site:2'], 'same loop aliases held');
expect_same($check([loop_site('1','24','ELK'),loop_site('2','24','N/A')]), ['site:1','site:2'], 'placeholder loop does not establish distinct identity');
expect_same($check([loop_site('1','24','ELK'),loop_site('2','24','MULE')], [], '999'), ['site:1','site:2'], 'wrong facility cannot establish distinct loops');
$existingElk = ['source_provider'=>'ridb','source_external_id'=>'10055842','site_code'=>'027','site_name'=>'027 (ELK)',
    'ridb_source_facility_id'=>'232355','ridb_source_loop'=>'ELK','ridb_source_site_label'=>'027'];
expect_same($check($houston,[$existingElk]), ['site:73115','site:73234'], 'exact existing Elk corroborates separate Mule');
expect_same($check([$houston[1]],[$existingElk]), ['site:73593'], 'missing old source from current batch stays ambiguous');
$wrongLoop = $existingElk; $wrongLoop['ridb_source_loop'] = 'BEAR';
expect_same($check($houston,[$wrongLoop]), ['site:73115','site:73234','site:73593'], 'changed loop blocks new matching number');
expect_same($check($houston,[['source_provider'=>'manual','site_code'=>'27']]), ['site:10055842','site:73115','site:73234','site:73593'], 'manual matching label blocks both');
expect_same(llama_ridb_site_qualified_name(llama_ridb_site_source_evidence($houston[0],'232355')), '027 (ELK)', 'qualified name retains site number');
// Upper Tonto Creek: exact record IDs, with fixture labels for the six named units.
$tonto = [];
foreach (['10240759','10240760','10240758','10240766','10240765','10240761'] as $i=>$id) {
    $tonto[] = ['CampsiteID'=>$id,'CampsiteName'=>(string)($i+1),'CampsiteType'=>'STANDARD NONELECTRIC','FacilityID'=>'10215934'];
}
foreach (['10240757','10240762','10240763'] as $id) {
    $tonto[] = ['CampsiteID'=>$id,'CampsiteName'=>'','CampsiteType'=>'PICNIC','FacilityID'=>'10215934'];
}
foreach (['10215935','10215936','10215937','10215938'] as $i=>$id) {
    $tonto[] = ['CampsiteID'=>$id,'CampsiteName'=>'Scanpay '.($i+1),'Loop'=>'Scan and Pay','CampsiteType'=>'MANAGEMENT','FacilityID'=>'10215934'];
}
$tontoHeld = llama_ridb_site_collision_review($tonto, [], '10215934');
expect_same(array_keys($tontoHeld), ['site:10215935','site:10215936','site:10215937','site:10215938','site:10240757','site:10240762','site:10240763'], 'Upper Tonto Creek: only six named overnight records eligible before physical corroboration');
expect_same($tontoHeld['site:10215935']['reason'], 'Scan & Pay evidence; physical Site or payment location not established', 'payment evidence visible separately');
expect_same($tontoHeld['site:10240757']['reason'], 'Unnamed picnic Site; distinct physical identity requires corroboration', 'unnamed picnic evidence visible separately');
expect_same(llama_ridb_site_record_kind(loop_site('18','18','Scan & Pay','MANAGEMENT')), 'payment', 'numbered payment record does not establish separate Site');
expect_same($check([loop_site('18','18','Scan & Pay','MANAGEMENT'),loop_site('19','18','ELK')]), ['site:18'], 'payment evidence does not collide with named public Site');
expect_same(llama_ridb_site_record_kind(loop_site('99','Staff','MANAGEMENT SITES 3','MANAGEMENT')), 'management', 'genuine management excluded');
expect_same(llama_ridb_site_record_kind(loop_site('99','Picnic 1','DAY USE','PICNIC')), 'picnic', 'named picnic classification');
expect_same(llama_ridb_site_record_kind(loop_site('99','Scanpay 1','N/A','STANDARD NONELECTRIC')), 'payment', 'explicit payment name not overnight Site');
expect_same(llama_ridb_site_collision_review(array_reverse($tonto), [], '10215934'), $tontoHeld, 'Tonto results order independent');
echo "RIDB Site collision review passed\n";
