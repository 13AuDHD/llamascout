<?php
declare(strict_types=1);

require_once __DIR__ . '/printful.php';
require_once __DIR__ . '/printify.php';

/**
 * Quote standard shipping for the actual mapped cart/order items.
 * No order creation, fulfillment, label purchase, Stripe or database writes.
 * The caller must pass trusted server-side line items and a validated destination.
 */
function shop_pod_shipping_address(array $details, array $allowedCountries): array
{
    $name = trim((string) ($details['name'] ?? ''));
    $address = $details['address'] ?? null;
    if (!is_array($address) || $name === '' || strlen($name) > 160) {
        throw new InvalidArgumentException('A complete shipping name and address are required.');
    }
    $clean = [];
    foreach (['line1','line2','city','state','postal_code','country'] as $field) {
        $value = trim((string) ($address[$field] ?? ''));
        if (strlen($value) > 200 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException('Invalid shipping address.');
        }
        $clean[$field] = $value;
    }
    $country = strtoupper($clean['country']);
    if (!preg_match('/^[A-Z]{2}$/D', $country) || !in_array($country, $allowedCountries, true)) {
        throw new InvalidArgumentException('We do not ship to that country.');
    }
    $clean['country'] = $country;
    if ($clean['line1'] === '' || $clean['city'] === '' || $clean['postal_code'] === ''
        || (in_array($country, ['US','CA','AU'], true) && $clean['state'] === '')) {
        throw new InvalidArgumentException('A complete shipping address is required.');
    }
    return ['name'=>$name,'address'=>$clean];
}

function shop_pod_shipping_group(array $items): array
{
    $groups = ['printful'=>[], 'printify'=>[]];
    foreach ($items as $item) {
        if ((int) ($item['requires_shipping'] ?? 0) !== 1) continue;
        $provider = strtolower(trim((string) ($item['fulfillment_provider'] ?? '')));
        if (!array_key_exists($provider, $groups)) {
            throw new RuntimeException('Shipping is not yet available for one of these items.');
        }
        if (strtolower((string) ($item['currency'] ?? '')) !== 'usd') {
            throw new RuntimeException('Shipping quotes currently support USD orders only.');
        }
        $variant = filter_var($item['fulfillment_variant_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>100]]);
        if ($variant === false || $quantity === false) {
            throw new RuntimeException('A shipping item has an invalid fulfillment mapping or quantity.');
        }
        if ($provider === 'printful') {
            $groups[$provider][] = ['sync_variant_id'=>$variant,'quantity'=>$quantity];
        } else {
            $product = trim((string) ($item['fulfillment_product_id'] ?? ''));
            if ($product === '' || strlen($product) > 128) {
                throw new RuntimeException('A Printify item is missing its fulfillment product ID.');
            }
            $groups[$provider][] = ['product_id'=>$product,'variant_id'=>$variant,'quantity'=>$quantity];
        }
    }
    return $groups;
}

function shop_pod_shipping_decimal_cents(mixed $amount): int
{
    // Printful serializes USD shipping as either a decimal string or a
    // JSON number. Accept numeric floats only when they represent whole cents.
    if (is_float($amount)) {
        if (!is_finite($amount) || $amount < 0 || $amount > 9999999.99) {
            throw new RuntimeException('Invalid shipping price.');
        }
        $scaled=$amount*100;
        $cents=round($scaled);
        if (abs($scaled-$cents)>0.000001) {
            throw new RuntimeException('Shipping price contains fractional cents.');
        }
        return (int)$cents;
    }
    if (!is_string($amount) && !is_int($amount)) throw new RuntimeException('Invalid shipping price.');
    if (!preg_match('/^(0|[1-9][0-9]{0,6})(?:\.([0-9]{1,2}))?$/D', (string) $amount, $m)) {
        throw new RuntimeException('Invalid shipping price.');
    }
    return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
}

/**
 * Printful's estimate-costs includes the store shipping settings.
 * Printify's shipping endpoint returns integer minor units; standard is method 1.
 * Use the same methods as fulfillment. Do not substitute an unverified service.
 *
 * Injectable quote functions for deterministic tests (never replace production requests).
 */
function shop_pod_shipping_quote(
    array $items, array $details, array $allowedCountries,
    ?callable $printful = null, ?callable $printify = null
): array {
    $destination = shop_pod_shipping_address($details, $allowedCountries);
    $a = $destination['address'];
    $groups = shop_pod_shipping_group($items);
    $breakdown = [];
    if ($groups['printful']) {
        $request = [
            'shipping'=>'STANDARD',
            'recipient'=>[
                'name'=>$destination['name'],'address1'=>$a['line1'],'address2'=>$a['line2'],
                'city'=>$a['city'],'state_code'=>$a['state'],'country_code'=>$a['country'],'zip'=>$a['postal_code']
            ],
            'items'=>$groups['printful']
        ];
        $result = ($printful ?? static fn(array $p): array => llama_printful_request('POST','orders/estimate-costs',$p))($request);
        $cost = $result['result']['costs'] ?? null;
        if (!is_array($cost) || strtoupper((string) ($cost['currency'] ?? '')) !== 'USD' || !array_key_exists('shipping', $cost)) {
            throw new RuntimeException('Printful did not return a valid USD shipping quote.');
        }
        $breakdown['printful'] = ['amount_cents'=>shop_pod_shipping_decimal_cents($cost['shipping']),'method'=>'STANDARD'];
    }
    if ($groups['printify']) {
        // Launch supports standard only. A configuration that would submit
        // a different shipping method must be corrected before quoting.
        if ($printify === null && llama_printify_shipping_method() !== 1) {
            throw new RuntimeException('Printify fulfillment must use standard shipping for this quote.');
        }
        $parts = preg_split('/\s+/', $destination['name'], 2);
        $request = [
            'line_items'=>$groups['printify'],
            'address_to'=>[
                'first_name'=>$parts[0],'last_name'=>$parts[1] ?? '',
                'country'=>$a['country'],'region'=>$a['state'],'address1'=>$a['line1'],
                'address2'=>$a['line2'],'city'=>$a['city'],'zip'=>$a['postal_code']
            ]
        ];
        $result = ($printify ?? static fn(array $p): array => llama_printify_request('POST',
            'shops/'.rawurlencode(llama_printify_shop_id()).'/orders/shipping.json', $p))($request);
        $amount = $result['standard'] ?? null;
        if (!is_int($amount) || $amount < 0 || $amount > 999999999) {
            throw new RuntimeException('Printify did not return a valid standard shipping quote.');
        }
        $breakdown['printify'] = ['amount_cents'=>$amount,'method'=>1];
    }
    return [
        'currency'=>'usd',
        'amount_cents'=>array_sum(array_column($breakdown,'amount_cents')),
        'providers'=>$breakdown
    ];
}
