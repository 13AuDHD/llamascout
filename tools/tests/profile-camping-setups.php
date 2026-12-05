<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/place-report.php';
require_once dirname(__DIR__,2).'/app/camping-setup-options.php';
$check = static function(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$message);
};
$check(llama_report_question('visit_setup_types')['options']===llama_camping_setup_options(),
    'Preserve legacy visit vocabulary');
$keys = llama_camping_setup_validate(['car_camping','tent','hammock']);
$check($keys===['tent','car_camping','hammock'],'Multiple selections normalized');
$check(llama_camping_setup_decode(json_encode($keys))===$keys,'Round trip');
$check(llama_camping_setup_validate([])===[],'Optional and clearable');
foreach (['tent',['invalid'],['tent'=>true],[[]]] as $bad) {
    try { llama_camping_setup_validate($bad); }
    catch (InvalidArgumentException) { continue; }
    throw new RuntimeException('Accepted invalid setup selection');
}
$private=['is_public'=>0,'camping_setups'=>json_encode($keys)];
$check(llama_public_camping_setup_labels($private)===[],'Private preferences not public');
$private['is_public']=1;
$check(llama_public_camping_setup_labels($private)===['Tent','Car Camping','Hammock'],'Public preferences display labels');
$check(llama_camping_setup_decode('invalid')===[],'Invalid persisted preferences are not displayed');
echo "PASS: profile setups, legacy vocabulary, optional choices and visibility.\n";
