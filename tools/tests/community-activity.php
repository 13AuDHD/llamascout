<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/community-activity.php';
$check = static function(bool $ok,string $message):void {
    if (!$ok) throw new RuntimeException('FAIL: '.$message);
};
$row = ['username'=>'<test>','display_name'=>'<script>Test</script>','status'=>'active',
    'is_public'=>1,'camping_setups'=>'["tent","car_camping"]','target_scope'=>'site',
    'visit_date'=>'2026-11-18','approved_at'=>'2026-11-20 10:00:00','answer_count'=>4,'photo_count'=>2,
    'metadata_json'=>'{"site_submission_id":1,"visit_length_of_stay":"3","private_notes":"NOT_PUBLIC"}'];
$item = llama_community_activity_item($row,false);
$check($item['action']==='Added Site' && $item['stay']===(llama_report_question('visit_length_of_stay')['options'][3] ?? null) && $item['visit_date']==='Nov 18, 2026','Read approved contribution metadata using the existing stay option labels');
$check($item['setups']===['Tent','Car Camping'],'Public setups are current profile preferences');
$html = llama_community_activity_html([$item]);
$check(strpos($html,'Contributors')<strpos($html,'Community Activity'),'Activity below Contributors');
$check(!str_contains($html,'<script>') && !str_contains($html,'NOT_PUBLIC') && str_contains($html,'Profile setups:'),'Escape all user content; no private metadata');
$private = array_replace($row,['is_public'=>0]);
$guest = llama_community_activity_item($private,false);
$check($guest['name']==='Llama Scout member' && $guest['profile_url']===null && !$guest['setups'],'Guests cannot identify private profiles');
$member = llama_community_activity_item($private,true);
$check($member['profile_url']!==null && !$member['setups'],'Existing signed-in identity rule, but never private setups');
$former = llama_community_activity_item(array_replace($row,['status'=>'disabled']),true);
$check($former['name']==='Former member' && !$former['profile_url'] && !$former['setups'],'Disabled identities hidden');
$old = llama_community_activity_item(array_replace($row,['metadata_json'=>'{}','legacy_stay_json'=>'"overnight"','visit_date'=>null]),false);
$check($old['stay']==='Overnight' && $old['visit_date']===null,'Legacy stay retained without invented dates');
$check(llama_community_activity_item(array_replace($row,['metadata_json'=>'{}']),false)['stay']===null,'Missing stay remains missing');
echo "PASS: Community Activity projection, privacy, escaping and legacy compatibility.\n";
