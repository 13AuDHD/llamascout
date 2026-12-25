<?php
declare(strict_types=1);
require_once __DIR__.'/../../app/place-map-admin-access.php';

// Isolated role fixtures. Production uses the actual authenticated account's
// role, email and contribution checks from auth.php and contribution-levels.php.
function is_email_verified(?array $user): bool { return !empty($user['email_verified_at']); }
function user_is_admin(int $id): bool { return in_array($id,[1,2],true); }
function llama_contributor_can(PDO $db,int $id,string $capability): bool { return $id!==2 && $capability==='field_report'; }
function assert_access(bool $value,string $message): void { if (!$value) throw new RuntimeException($message); }

$dsn=getenv('LLAMA_SITE_DELETE_TEST_DSN');
if (!$dsn || !str_contains($dsn,'dbname=llama_site_delete_test')) throw new RuntimeException('Use disposable test database.');
$db=new PDO($dsn,(string)getenv('LLAMA_SITE_DELETE_TEST_USER'),(string)getenv('LLAMA_SITE_DELETE_TEST_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION
]);
$db->exec('CREATE TEMPORARY TABLE places (id INT PRIMARY KEY,slug VARCHAR(100),name VARCHAR(100),type VARCHAR(100),status VARCHAR(30),latitude DOUBLE,longitude DOUBLE)');
$db->exec("INSERT INTO places VALUES (101,'florida-campground','Florida Campground','developed-campground','unlisted',37.45,-107.68),
    (102,'archived','Archived','developed-campground','archived',37,-107),
    (103,'draft','Draft','developed-campground','draft',37,-107),
    (104,'removed','Removed','developed-campground','removed',37,-107),
    (105,'public','Public','developed-campground','active',37,-107)");
$admin=['id'=>1,'email_verified_at'=>'2026-12-25'];
$place=llama_place_map_unlisted_admin($db,'florida-campground',$admin);
assert_access((int)($place['id']??0)===101 && $place['status']==='unlisted','Admin can load unlisted Place without publication');
foreach ([null,['id'=>1],['id'=>2,'email_verified_at'=>'2026-12-25'],['id'=>3,'email_verified_at'=>'2026-12-25']] as $user) {
    assert_access(llama_place_map_unlisted_admin($db,'florida-campground',$user)===null,'No access for anonymous/unverified/restricted/non-admin accounts');
}
foreach (['archived','draft','removed','public','missing'] as $slug) {
    assert_access(llama_place_map_unlisted_admin($db,$slug,$admin)===null,'Only unlisted Places use the exceptional lookup');
}
assert_access($db->query('SELECT status FROM places WHERE id=101')->fetchColumn()==='unlisted','Status never changed');
echo "Unlisted map editor access checks passed.\n";
