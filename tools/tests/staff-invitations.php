<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/staff-invitations.php';
function check_staff(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
$token=bin2hex(random_bytes(32));
check_staff(staff_invite_hash($token)===hash('sha256',$token),'Token hashes');
check_staff(staff_invite_hash('invalid')===null,'Reject malformed token');
check_staff(staff_invite_company_email(' STAFF@LLAMASCOUT.COM ')==='staff@llamascout.com','Normalize work address');
try{staff_invite_company_email('staff@other.example');throw new RuntimeException('External company address accepted');}catch(InvalidArgumentException){}
$record=['company_email'=>'staff@llamascout.com','accepted_at'=>null,'revoked_at'=>null,'is_expired'=>0];
$user=['id'=>1,'email'=>'staff@llamascout.com','status'=>'active','email_verified_at'=>'2027-01-01'];
check_staff(staff_invite_matches($record,$user),'Verified matching active account can accept');
check_staff(!staff_invite_matches($record,array_replace($user,['email'=>'personal@example.org'])),'Wrong email denied');
check_staff(!staff_invite_matches($record,array_replace($user,['email_verified_at'=>null])),'Unverified denied');
check_staff(!staff_invite_matches($record,array_replace($user,['status'=>'suspended'])),'Suspended denied');
foreach([['is_expired'=>1],['revoked_at'=>'2027-01-01'],['accepted_at'=>'2027-01-01']] as $change)check_staff(!staff_invite_matches(array_replace($record,$change),$user),'Inactive invite denied');
echo "Staff invitation checks passed\n";
