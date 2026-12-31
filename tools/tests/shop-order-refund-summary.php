<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/shop-order-refund-summary.php';
$order = ['total_cents'=>4835,'payment_status'=>'paid'];
$summary = shop_order_refund_summary($order, [
    ['order_item_id'=>1,'amount_cents'=>1300,'quantity'=>1,'status'=>'succeeded'],
    ['order_item_id'=>2,'amount_cents'=>2800,'quantity'=>1,'status'=>'pending'],
], null);
if ($summary['refund_cents'] !== 1300 || $summary['net_cents'] !== 3535 || $summary['payment_status'] !== 'partially_refunded' || count($summary['items']) !== 1) throw new RuntimeException('Partial refund summary failed.');
$none = shop_order_refund_summary($order, [], null);
if ($none['net_cents'] !== 4835 || $none['refund_cents'] !== 0) throw new RuntimeException('Unrefunded summary failed.');
$full = shop_order_refund_summary(['total_cents'=>4835,'payment_status'=>'refunded'], [], ['status'=>'succeeded','amount_cents'=>4835]);
if ($full['net_cents'] !== 0 || $full['refund_cents'] !== 4835) throw new RuntimeException('Full refund summary failed.');
echo "Refund display checks passed.\n";
