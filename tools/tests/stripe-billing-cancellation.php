<?php
declare(strict_types=1);
require_once dirname(__DIR__,2) . '/app/stripe.php';
function billing_cancel_assert(bool $value,string $message): void {
    if (!$value) throw new RuntimeException($message);
}
billing_cancel_assert(llama_subscription_cancel_at_period_end((object)['cancel_at_period_end'=>true]),'Legacy scheduled cancellation');
billing_cancel_assert(llama_subscription_cancel_at_period_end((object)['cancel_at_period_end'=>false,'cancel_at'=>1800000000]),'Flexible scheduled cancellation');
billing_cancel_assert(!llama_subscription_cancel_at_period_end((object)['cancel_at_period_end'=>false,'cancel_at'=>null]),'No scheduled cancellation');
$source=file_get_contents(dirname(__DIR__,2).'/account/billing-action.php');
$start=strpos($source,"if (\$action === 'cancel_subscription') {");
$flow=strpos($source,"'type' => 'subscription_cancel'",$start);
$preflight=strpos($source,'llama_subscription_cancel_at_period_end($subscription)',$start);
billing_cancel_assert($start!==false&&$flow!==false&&$preflight!==false&&$preflight<$flow,'Read live cancellation status before creating portal flow');
billing_cancel_assert(str_contains($source,'cancellation-already-scheduled')&&str_contains($source,'already set to be canceled at period end'),'Duplicate cancellation is handled and confirmed');
echo "Billing cancellation preflight tests passed.\n";
