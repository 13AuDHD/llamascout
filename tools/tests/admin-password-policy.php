<?php
declare(strict_types=1);
require_once dirname(__DIR__,2) . '/app/password-policy.php';
function check_password_policy(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
check_password_policy(llama_password_policy_error(str_repeat('x',12),false)===null,'Existing member minimum remains 10.');
check_password_policy(llama_password_policy_error(str_repeat('x',15),true)!==null,'15-character admin password rejected.');
check_password_policy(llama_password_policy_error('a long passphrase',true)===null,'Passphrases permitted.');
check_password_policy(llama_password_admin_ready(str_repeat('a',16)),'16 characters qualifies.');
check_password_policy(!llama_password_admin_ready(str_repeat('é',8)),'Byte length must not substitute for character length.');
check_password_policy(llama_password_admin_ready(str_repeat('é',16)),'Valid UTF-8 password length counted in characters.');
check_password_policy(llama_password_policy_error(str_repeat('a',8),false)!==null,'Short member password rejected.');
if (PASSWORD_DEFAULT===PASSWORD_BCRYPT) check_password_policy(llama_password_policy_error(str_repeat('a',73),true)!==null,'No silent bcrypt truncation.');
check_password_policy(llama_password_elevation_requires_verification(['member'],['member','admin']),'New Admin requires verified password.');
check_password_policy(llama_password_elevation_requires_verification(['member','admin'],['member','admin','owner']),'New Owner elevation requires verification.');
check_password_policy(!llama_password_elevation_requires_verification(['owner','admin'],['owner','admin']),'Existing Owner unchanged.');
check_password_policy(!llama_password_elevation_requires_verification(['member','admin'],['member','admin','scout']),'Existing Admin unchanged.');
check_password_policy(!llama_password_elevation_requires_verification(['member'],['member','scout']),'Normal Scout access unchanged.');
echo "Admin password policy checks passed.\n";
