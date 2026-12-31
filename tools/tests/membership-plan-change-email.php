<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/membership-plan-change-events.php';
require_once dirname(__DIR__, 2) . '/app/email/defaults.php';
$old = ['stripe_subscription_id'=>'sub_test', 'membership_interval'=>'monthly','membership_status'=>'active'];
if (!llama_membership_plan_change_detect($old,'sub_test','annual','active')) throw new RuntimeException('Monthly to annual not detected.');
if (!llama_membership_plan_change_detect(array_replace($old,['membership_interval'=>'annual']),'sub_test','monthly','active')) throw new RuntimeException('Annual to monthly not detected.');
if (llama_membership_plan_change_detect($old,'sub_test','monthly','active')) throw new RuntimeException('Ordinary update is not change.');
if (llama_membership_plan_change_detect($old,'sub_new','annual','active')) throw new RuntimeException('New subscription is not change.');
if (llama_membership_plan_change_detect($old,'sub_test','annual','canceled')) throw new RuntimeException('Canceled subscription is not change.');
$tpl = llama_email_default_templates()['membership_changed'] ?? [];
if (empty($tpl['enabled']) || !in_array('previous_membership_plan',$tpl['variables'],true)) throw new RuntimeException('Missing template.');
echo "Membership change detection and template passed.\n";
