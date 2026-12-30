<?php
declare(strict_types=1);
require_once __DIR__.'/shop-pod-shipping.php';

function shop_pod_shipping_fingerprint(array $details): string
{
    $address=is_array($details['address'] ?? null)?$details['address']:[];
    $normalized=[];
    foreach (['line1','line2','city','state','postal_code','country'] as $key) {
        $normalized[$key]=strtolower(trim(preg_replace('/\s+/', ' ', (string)($address[$key] ?? '')) ?? ''));
    }
    return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
}

function shop_pod_shipping_options(array $quote): array
{
    if (($quote['currency'] ?? '') !== 'usd' || !is_int($quote['amount_cents'] ?? null)
        || $quote['amount_cents'] < 0 || !$quote['providers']) {
        throw new RuntimeException('A complete standard shipping quote is required.');
    }
    $label=count($quote['providers'])>1?'Standard shipping (multiple packages)':'Standard shipping';
    return [['shipping_rate_data'=>[
        'display_name'=>$label,'type'=>'fixed_amount',
        'fixed_amount'=>['amount'=>$quote['amount_cents'],'currency'=>'usd'],'tax_behavior'=>'exclusive'
    ]]];
}

function shop_pod_shipping_snapshot_matches(array $cart, array $orderItems): bool
{
    $extract=static function(array $items, bool $order): array {
        $result=[];
        foreach($items as $item) {
            $id=(int)($item[$order?'variant_id':'id']??0);
            if($id<1 || isset($result[$id])) return [];
            $result[$id]=[
                (int)($item['requires_shipping']??0),
                strtolower(trim((string)($item['fulfillment_provider']??''))),
                (string)($item['fulfillment_product_id']??''),
                (string)($item['fulfillment_variant_id']??''),
            ];
        }
        ksort($result);
        return $result;
    };
    $actual=$extract($cart,false);
    return $actual!==[] && $actual===$extract($orderItems,true);
}

function shop_pod_shipping_quote_record(array $quote, array $details, string $sessionId, string $key): array
{
    return $quote + [
        'version'=>1,'checkout_session_id'=>$sessionId,'key'=>$key,
        'address_fingerprint'=>shop_pod_shipping_fingerprint($details),'quoted_at'=>gmdate('c')
    ];
}

/** Returns a review reason instead of silently fulfilling a mismatched paid order. */
function shop_pod_shipping_review_reason(array $order, object $session, int $shippingCents, ?object $shippingDetails): ?string
{
    if ((string)($session->metadata->llama_shipping_quote_required??'')!=='1') return null;
    $saved=json_decode((string)($order['shipping_quote_data']??''),true);
    $key=(string)($session->metadata->llama_shipping_quote_key??'');
    $record=$saved['quotes'][$key]??null;
    if(!is_array($record)||($record['version']??null)!==1||$key===''||
       !hash_equals((string)($record['key']??''),$key)||
       (string)($record['checkout_session_id']??'')!==(string)($session->id??'')||
       (string)($order['stripe_checkout_session_id']??'')!==(string)($session->id??'')) {
        return 'The paid checkout has no matching verified shipping quote.';
    }
    if (($record['currency']??'')!==strtolower((string)($session->currency??''))||
        !is_int($record['amount_cents']??null)||$record['amount_cents']!==$shippingCents) {
        return 'The paid shipping amount does not match the verified provider quote.';
    }
    if (!$shippingDetails || !is_object($shippingDetails->address??null)) {
        return 'The paid checkout is missing a shipping address.';
    }
    // Stripe SDK address objects use toArray rather than public properties.
    $address=method_exists($shippingDetails->address,'toArray')?$shippingDetails->address->toArray():(array)$shippingDetails->address;
    $fingerprint=shop_pod_shipping_fingerprint(['address'=>$address]);
    if (!hash_equals((string)($record['address_fingerprint']??''),$fingerprint)) {
        return 'The paid shipping address does not match the address quoted.';
    }
    return null;
}

function shop_pod_shipping_quote_history(array $order,array $record): array
{
    $previous=json_decode((string)($order['shipping_quote_data']??''),true);
    $quotes=is_array($previous['quotes']??null)?$previous['quotes']:[];
    $quotes[$record['key']]=$record;
    // Keep every quote for this 30-minute checkout, even if an update
    // failed or a prior shipping option was paid concurrently.
    return ['version'=>1,'quotes'=>$quotes];
}
