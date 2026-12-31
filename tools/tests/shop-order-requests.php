<?php
declare(strict_types=1);
require_once dirname(__DIR__,2) . '/app/shop-order-requests.php';

$order = ['payment_status'=>'paid','order_status'=>'paid'];
$pending = ['status'=>'pending','fulfillment_provider'=>'printful','provider_order_id'=>null];
if (!shop_order_request_can_cancel($order, [$pending])) throw new RuntimeException('Pending POD order should allow cancellation request.');
foreach ([['status'=>'submitted'],['provider_order_id'=>'remote_123'],['submitted_at'=>'2026-12-30 00:00:00'],['fulfillment_provider'=>'manual']] as $change) {
    if (shop_order_request_can_cancel($order, [array_replace($pending,$change)])) throw new RuntimeException('Unsafe cancellation accepted.');
}
if (shop_order_request_can_cancel($order,[])) throw new RuntimeException('Order missing fulfillment accepted.');
if (shop_order_request_validate_quantities([1=>'1',2=>'0'],[1=>1,2=>2]) !== [1=>1]) throw new RuntimeException('Valid selection failed.');
foreach ([[1=>'2'],[99=>'1'],[1=>'-1'],[1=>'0'],[1=>['1']]] as $bad) {
    try { shop_order_request_validate_quantities($bad,[1=>1]); } catch (InvalidArgumentException $e) { continue; }
    throw new RuntimeException('Invalid selection accepted.');
}
echo "Order request eligibility checks passed.\n";
