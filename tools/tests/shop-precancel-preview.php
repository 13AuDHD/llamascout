<?php
declare(strict_types=1);
require_once dirname(__DIR__,2) . '/app/shop-precancel-calculations.php';
if (shop_precancel_shipping_refund(735,509)!==226 || shop_precancel_shipping_refund(509,735)!==0 || shop_precancel_shipping_refund(509,509)!==0) throw new RuntimeException('Shipping difference incorrect.');
$items = [['id'=>1,'quantity'=>1,'requires_shipping'=>1,'product_name'=>'Scrunchie'],['id'=>2,'quantity'=>2,'requires_shipping'=>1,'product_name'=>'Shirt']];
$remaining = shop_precancel_remaining_items($items,[1=>1,2=>1]);
if (count($remaining)!==1 || $remaining[0]['id']!==2 || $remaining[0]['quantity']!==1 || $items[1]['quantity']!==2) throw new RuntimeException('Remaining quantities incorrect.');
foreach ([[1=>2],[99=>1],[]] as $bad) {try {shop_precancel_remaining_items($items,$bad);} catch(InvalidArgumentException $e){continue;} throw new RuntimeException('Invalid cancellation accepted.');}
echo "Pre-shipment cancellation quote tests passed.\n";
