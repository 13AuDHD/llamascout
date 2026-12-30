<?php

declare(strict_types=1);

/**
 * Compare the cart with the immutable order line items, not just the subtotal.
 * Order position does not affect the identity of a checkout.
 */
function shop_checkout_cart_matches_order(array $items, array $orderItems): bool
{
    if (!$items || count($items) !== count($orderItems)) {
        return false;
    }
    $normalize = static function (array $rows, bool $stored): ?array {
        $lines = [];
        foreach ($rows as $row) {
            $variantId = (int) ($row[$stored ? 'variant_id' : 'id'] ?? 0);
            $productId = (int) ($row['product_id'] ?? 0);
            $quantity = (int) ($row['quantity'] ?? 0);
            $price = (int) ($row[$stored ? 'unit_price_cents' : 'price_cents'] ?? 0);
            $currency = strtolower(trim((string) ($row['currency'] ?? '')));
            if ($variantId < 1 || $productId < 1 || $quantity < 1 || $price < 1
                || !preg_match('/^[a-z]{3}$/', $currency) || isset($lines[$variantId])) {
                return null;
            }
            $lines[$variantId] = [$productId, $quantity, $price, $currency];
        }
        ksort($lines, SORT_NUMERIC);
        return $lines;
    };
    $cart = $normalize($items, false);
    return $cart !== null && $cart === $normalize($orderItems, true);
}

/**
 * Confirmation compares the raw session cart without reloading inventory.
 * A just-purchased last unit may no longer be available to a fresh cart.
 */
function shop_checkout_confirmation_matches_cart(array $cart, array $orderItems): bool
{
    if (!$cart || count($cart) !== count($orderItems)) {
        return false;
    }
    $normalize = static function (array $rows): ?array {
        $quantities = [];
        foreach ($rows as $row) {
            $variantId = (int) ($row['variant_id'] ?? 0);
            $quantity = (int) ($row['quantity'] ?? 0);
            if ($variantId < 1 || $quantity < 1 || isset($quantities[$variantId])) {
                return null;
            }
            $quantities[$variantId] = $quantity;
        }
        ksort($quantities, SORT_NUMERIC);
        return $quantities;
    };
    $current = $normalize($cart);
    return $current !== null && $current === $normalize($orderItems);
}

/**
 * A remote session is authoritative about whether it may still be paid.
 * Only an explicitly expired, unpaid session can be retired locally.
 * A complete session can have an asynchronous payment still in flight.
 */
function shop_checkout_existing_session_action(object $session, bool $canReuse): string
{
    $status = strtolower((string) ($session->status ?? ''));
    $payment = strtolower((string) ($session->payment_status ?? ''));
    if ($status === 'complete' || $payment === 'paid') {
        return 'confirm';
    }
    if ($payment !== 'unpaid') {
        return 'block';
    }
    if ($status === 'expired') {
        return 'cancel';
    }
    if ($status === 'open') {
        return $canReuse && !empty($session->client_secret) ? 'reuse' : 'expire';
    }
    return 'block';
}

/** Bound check-only navigation to 10 attempts, never poll paid or terminal failed orders. */
function shop_checkout_confirmation_should_refresh(string $paymentStatus, int $attempt): bool
{
    return $attempt>=0 && $attempt<10 && !in_array(strtolower(trim($paymentStatus)),['paid','failed','canceled','cancelled','refunded','partially_refunded'],true);
}
