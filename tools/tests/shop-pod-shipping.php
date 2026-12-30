<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2).'/app/shop-pod-shipping.php';

function shipping_assert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function shipping_reject(callable $call): void {
    try { $call(); } catch (RuntimeException|InvalidArgumentException $e) { return; }
    throw new RuntimeException('Expected quote failure');
}
$address=['name'=>'Test Recipient','address'=>['line1'=>'19749 Dearborn St','line2'=>'','city'=>'Chatsworth','state'=>'CA','postal_code'=>'91311','country'=>'US']];
$pf=['requires_shipping'=>1,'fulfillment_provider'=>'printful','fulfillment_variant_id'=>10,'quantity'=>2,'currency'=>'usd'];
$pi=['requires_shipping'=>1,'fulfillment_provider'=>'printify','fulfillment_product_id'=>'product','fulfillment_variant_id'=>20,'quantity'=>3,'currency'=>'usd'];
$digital=['requires_shipping'=>0,'currency'=>'usd'];
$pfCalls=0; $piCalls=0;
$pfQuote=function (array $p) use (&$pfCalls): array {
    $pfCalls++;
    shipping_assert($p['shipping']==='STANDARD' && $p['recipient']['zip']==='91311' && $p['items']===[['sync_variant_id'=>10,'quantity'=>2]], 'Printful payload mismatch');
    return ['result'=>['costs'=>['currency'=>'USD','shipping'=>5.09]]];
};
$piQuote=function (array $p) use (&$piCalls): array {
    $piCalls++;
    shipping_assert($p['address_to']['zip']==='91311' && $p['line_items']===[['product_id'=>'product','variant_id'=>20,'quantity'=>3]], 'Printify payload mismatch');
    return ['standard'=>535,'express'=>2000];
};
$q=shop_pod_shipping_quote([$pf,$pi,$digital],$address,['US'],$pfQuote,$piQuote);
shipping_assert($q['amount_cents']===1044 && $q['providers']['printful']['amount_cents']===509 && $q['providers']['printify']['amount_cents']===535, 'Combined quote must add provider charges, not mix methods or double count');
shipping_assert($pfCalls===1 && $piCalls===1,'Exactly one quote per actual fulfillment provider');
$q=shop_pod_shipping_quote([$pf],$address,['US'],$pfQuote,$piQuote);
shipping_assert($q['amount_cents']===509 && $piCalls===1,'Printful only must not call Printify');
$q=shop_pod_shipping_quote([$pi],$address,['US'],$pfQuote,$piQuote);
shipping_assert($q['amount_cents']===535 && $pfCalls===2,'Printify only must not call Printful');
$q=shop_pod_shipping_quote([$digital],$address,['US'],$pfQuote,$piQuote);
shipping_assert($q['amount_cents']===0 && $q['providers']===[],'Nonshipping line excluded');
shipping_reject(fn()=>shop_pod_shipping_quote([$pf,$pi],$address,['CA'],$pfQuote,$piQuote));
shipping_reject(fn()=>shop_pod_shipping_quote([array_replace($pf,['fulfillment_provider'=>'manual'])],$address,['US'],$pfQuote,$piQuote));
shipping_reject(fn()=>shop_pod_shipping_quote([array_replace($pi,['fulfillment_product_id'=>''])],$address,['US'],$pfQuote,$piQuote));
shipping_reject(fn()=>shop_pod_shipping_quote([array_replace($pf,['currency'=>'eur'])],$address,['US'],$pfQuote,$piQuote));
shipping_reject(fn()=>shop_pod_shipping_quote([$pf,$pi],$address,['US'],$pfQuote,fn()=>['express'=>500]));
shipping_reject(fn()=>shop_pod_shipping_quote([$pf],$address,['US'],fn()=>['result'=>['costs'=>['currency'=>'EUR','shipping'=>'5.09']]],$piQuote));
shipping_reject(fn()=>shop_pod_shipping_quote([$pf],$address,['US'],fn()=>['result'=>['costs'=>['currency'=>'USD','shipping'=>'invalid']]],$piQuote));
shipping_assert(shop_pod_shipping_decimal_cents('0.00')===0 && shop_pod_shipping_decimal_cents('5.9')===590,'Exact cents conversion');
shipping_assert(shop_pod_shipping_decimal_cents(5.09)===509 && shop_pod_shipping_decimal_cents(0.0)===0 && shop_pod_shipping_decimal_cents('5.09')===509,'JSON numeric and string USD amounts yield the same exact cents');
shipping_reject(fn()=>shop_pod_shipping_decimal_cents(5.095));
shipping_reject(fn()=>shop_pod_shipping_decimal_cents(INF));
shipping_reject(fn()=>shop_pod_shipping_decimal_cents(-1.12));
echo "Printful and Printify shipping quote tests passed.\n";
