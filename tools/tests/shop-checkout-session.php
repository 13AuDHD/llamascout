<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/shop-checkout-session.php';

function check_checkout(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$cart = [
    ['id' => 11, 'product_id' => 1, 'quantity' => 2, 'price_cents' => 1299, 'currency' => 'usd'],
    ['id' => 22, 'product_id' => 2, 'quantity' => 1, 'price_cents' => 1999, 'currency' => 'usd'],
];
$stored = [
    ['variant_id' => 22, 'product_id' => 2, 'quantity' => 1, 'unit_price_cents' => 1999, 'currency' => 'USD'],
    ['variant_id' => 11, 'product_id' => 1, 'quantity' => 2, 'unit_price_cents' => 1299, 'currency' => 'usd'],
];
check_checkout(shop_checkout_cart_matches_order($cart, $stored), 'Same cart in different order should match.');
foreach (['id' => 33, 'product_id' => 3, 'quantity' => 3, 'price_cents' => 1298, 'currency' => 'eur'] as $key => $value) {
    $changed = $cart;
    $changed[0][$key] = $value;
    check_checkout(!shop_checkout_cart_matches_order($changed, $stored), 'Changed ' . $key . ' must not reuse checkout.');
}
check_checkout(!shop_checkout_cart_matches_order([$cart[0]], $stored), 'Removed item must not match.');
check_checkout(!shop_checkout_cart_matches_order([], []), 'Empty checkout must not match.');

$raw = [['variant_id' => 11, 'quantity' => 2], ['variant_id' => 22, 'quantity' => 1]];
check_checkout(shop_checkout_confirmation_matches_cart($raw, $stored), 'Purchased raw cart should match.');
$raw[0]['quantity'] = 1;
check_checkout(!shop_checkout_confirmation_matches_cart($raw, $stored), 'Changed cart must survive confirmation.');
$raw[0]['variant_id'] = 33;
check_checkout(!shop_checkout_confirmation_matches_cart($raw, $stored), 'Different item must survive confirmation.');

$open = (object) ['status' => 'open', 'payment_status' => 'unpaid', 'client_secret' => 'test'];
check_checkout(shop_checkout_existing_session_action($open, true) === 'reuse', 'Unchanged open checkout should be reused.');
check_checkout(shop_checkout_existing_session_action($open, false) === 'expire', 'Changed open checkout must be expired remotely.');
check_checkout(shop_checkout_existing_session_action((object) ['status' => 'expired', 'payment_status' => 'unpaid'], false) === 'cancel', 'Confirmed expired checkout can release inventory.');
check_checkout(shop_checkout_existing_session_action((object) ['status' => 'complete', 'payment_status' => 'unpaid'], false) === 'confirm', 'Asynchronous payment may still succeed.');
check_checkout(shop_checkout_existing_session_action((object) ['status' => 'complete', 'payment_status' => 'paid'], false) === 'confirm', 'Paid session must not be cancelled.');
check_checkout(shop_checkout_existing_session_action((object) ['status' => 'unknown', 'payment_status' => 'unpaid'], false) === 'block', 'Unknown Stripe state must block replacement.');
check_checkout(shop_checkout_existing_session_action((object) ['status' => 'expired'], false) === 'block', 'Missing payment status must block replacement.');
check_checkout(shop_checkout_confirmation_should_refresh('pending', 0), 'Pending order should auto refresh.');
check_checkout(shop_checkout_confirmation_should_refresh('unpaid', 9), 'Unpaid order can check one last time.');
check_checkout(!shop_checkout_confirmation_should_refresh('pending', 10), 'Polling stops after ten checks.');
foreach (['paid','failed','cancelled','refunded','partially_refunded'] as $terminal) {
    check_checkout(!shop_checkout_confirmation_should_refresh($terminal, 0), 'Terminal order must not auto refresh.');
}
echo "Checkout session tests passed.\n";
