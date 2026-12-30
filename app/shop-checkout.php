<?php

declare(strict_types=1);

require_once __DIR__ . '/shop-cart.php';
require_once __DIR__ . '/stripe.php';
require_once __DIR__ . '/shop-checkout-session.php';
require_once __DIR__ . '/shop-pod-checkout.php';

function shop_checkout_table_exists(PDO $db, string $table): bool
{
    $stmt = $db->prepare(
        'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1'
    );
    $stmt->execute([$table]);
    return (bool) $stmt->fetchColumn();
}

function shop_checkout_column_exists(PDO $db, string $table, string $column): bool
{
    $stmt = $db->prepare(
        'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1'
    );
    $stmt->execute([$table, $column]);
    return (bool) $stmt->fetchColumn();
}

function shop_checkout_ensure_storage(PDO $db): void
{
    /*
     * Production checkout must never create or alter schema.
     * Database migrations are performed once through phpMyAdmin.
     * This preflight only verifies that the required schema exists
     * before a checkout or webhook attempts to use it.
     */
    $required = [
        'shop_orders' => [
            'id',
            'order_number',
            'user_id',
            'currency',
            'subtotal_cents',
            'shipping_cents',
            'tax_cents',
            'discount_cents',
            'total_cents',
            'order_status',
            'payment_status',
            'customer_email',
            'shipping_name',
            'shipping_phone',
            'shipping_address_json',
            'billing_address_json',
            'stripe_checkout_session_id',
            'stripe_payment_intent_id',
            'stripe_customer_id',
            'inventory_committed_at',
            'checkout_expires_at',
            'paid_at',
            'canceled_at',
            'created_at',
            'updated_at',
        ],
        'shop_order_items' => [
            'id',
            'order_id',
            'product_id',
            'variant_id',
            'product_name',
            'variant_name',
            'sku',
            'quantity',
            'unit_price_cents',
            'line_total_cents',
            'currency',
            'requires_shipping',
            'fulfillment_type',
            'fulfillment_provider',
            'fulfillment_product_id',
            'fulfillment_variant_id',
            'variant_snapshot_json',
            'created_at',
        ],
        'shop_inventory_reservations' => [
            'id',
            'order_id',
            'variant_id',
            'quantity',
            'status',
            'expires_at',
            'consumed_at',
            'released_at',
            'created_at',
        ],
        'shop_stripe_events' => [
            'id',
            'stripe_event_id',
            'event_type',
            'order_id',
            'status',
            'error_message',
            'received_at',
            'processed_at',
        ],
    ];

    foreach ($required as $table => $columns) {
        if (!shop_checkout_table_exists($db, $table)) {
            throw new RuntimeException(
                'Shop database migration is incomplete. Missing table: ' . $table . '.'
            );
        }

        foreach ($columns as $column) {
            if (!shop_checkout_column_exists($db, $table, $column)) {
                throw new RuntimeException(
                    'Shop database migration is incomplete. Missing column: ' .
                    $table . '.' . $column . '.'
                );
            }
        }
    }
}

function shop_checkout_settings(): array
{
    $config = llama_stripe_config();
    $shop = is_array($config['shop'] ?? null) ? $config['shop'] : [];

    $countries = [];
    foreach ((array) ($shop['shipping_countries'] ?? []) as $country) {
        $country = strtoupper(trim((string) $country));
        if (preg_match('/^[A-Z]{2}$/', $country)) {
            $countries[$country] = $country;
        }
    }

    $shippingRateIds = [];
    foreach ((array) ($shop['shipping_rate_ids'] ?? []) as $rateId) {
        $rateId = trim((string) $rateId);
        if ($rateId !== '') {
            $shippingRateIds[$rateId] = $rateId;
        }
    }

    return [
        'shipping_countries' => array_values($countries),
        'shipping_rate_ids' => array_values($shippingRateIds),
        'automatic_tax' => !empty($shop['automatic_tax']),
    ];
}

function shop_checkout_publishable_key(): string
{
    $config = llama_stripe_config();
    $key = trim((string) ($config['publishable_key'] ?? $config['public_key'] ?? ''));
    if ($key === '') {
        throw new RuntimeException('Stripe publishable key is missing.');
    }
    return $key;
}

function shop_checkout_webhook_secret(): string
{
    $config = llama_stripe_config();
    $secret = trim((string) ($config['shop_webhook_secret'] ?? ''));
    if ($secret === '') {
        throw new RuntimeException('Stripe Shop webhook secret is missing.');
    }
    return $secret;
}

function shop_checkout_order_number(): string
{
    return 'LS-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
}

function shop_checkout_current_account(PDO $db): ?array
{
    $user = current_user();
    if (!$user || empty($user['id'])) {
        return null;
    }

    $stmt = $db->prepare(
        'SELECT id, email, username, display_name, stripe_customer_id FROM users WHERE id = ? LIMIT 1'
    );
    $stmt->execute([(int) $user['id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function shop_checkout_requires_shipping(array $items): bool
{
    foreach ($items as $item) {
        if ((int) ($item['requires_shipping'] ?? 0) === 1) {
            return true;
        }
    }
    return false;
}

function shop_checkout_currency(array $items): string
{
    $currency = '';
    foreach ($items as $item) {
        $itemCurrency = strtolower(trim((string) ($item['currency'] ?? 'usd')));
        if (!preg_match('/^[a-z]{3}$/', $itemCurrency)) {
            throw new RuntimeException('A Shop item has an invalid currency.');
        }
        if ($currency === '') {
            $currency = $itemCurrency;
        } elseif ($currency !== $itemCurrency) {
            throw new RuntimeException('A single order cannot contain multiple currencies.');
        }
    }
    return $currency !== '' ? $currency : 'usd';
}

function shop_checkout_release_expired_reservations(PDO $db): void
{
    /*
     * A reservation may expire before Stripe tells us that an async or
     * delayed payment actually succeeded. Released rows are retained as
     * an audit trail so a paid order can safely try to reclaim them.
     * Never release inventory that local state already finalized as paid.
     */
    $db->exec(
        'UPDATE shop_inventory_reservations r
         INNER JOIN shop_orders o ON o.id = r.order_id
         SET r.status = "released",
             r.released_at = COALESCE(r.released_at, UTC_TIMESTAMP())
         WHERE r.status = "active"
           AND r.expires_at <= UTC_TIMESTAMP()
           AND o.payment_status <> "paid"
           AND o.inventory_committed_at IS NULL'
    );
}

function shop_checkout_active_reserved_quantity(PDO $db, int $variantId, int $excludeOrderId = 0): int
{
    $sql = 'SELECT COALESCE(SUM(quantity), 0) FROM shop_inventory_reservations WHERE variant_id = ? AND status = "active" AND expires_at > UTC_TIMESTAMP()';
    $params = [$variantId];
    if ($excludeOrderId > 0) {
        $sql .= ' AND order_id <> ?';
        $params[] = $excludeOrderId;
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return max(0, (int) $stmt->fetchColumn());
}

function shop_checkout_create_pending_order(PDO $db, array $items, ?array $account, int $expiresAt): array
{
    if (!$items) {
        throw new RuntimeException('Your cart is empty.');
    }

    $currency = shop_checkout_currency($items);
    $subtotal = shop_cart_subtotal($items);
    if ($subtotal <= 0) {
        throw new RuntimeException('Your cart does not contain anything available for checkout.');
    }

    shop_checkout_release_expired_reservations($db);

    $db->beginTransaction();
    try {
        $orderNumber = shop_checkout_order_number();
        $insert = $db->prepare(
            'INSERT INTO shop_orders (order_number, user_id, currency, subtotal_cents, total_cents, order_status, payment_status, customer_email, stripe_customer_id, checkout_expires_at) VALUES (?, ?, ?, ?, ?, "pending", "pending", ?, ?, FROM_UNIXTIME(?))'
        );
        $insert->execute([
            $orderNumber,
            $account ? (int) $account['id'] : null,
            $currency,
            $subtotal,
            $subtotal,
            $account ? (string) ($account['email'] ?? '') : null,
            $account && !empty($account['stripe_customer_id']) ? (string) $account['stripe_customer_id'] : null,
            $expiresAt,
        ]);
        $orderId = (int) $db->lastInsertId();

        $itemInsert = $db->prepare(
            'INSERT INTO shop_order_items (order_id, product_id, variant_id, product_name, variant_name, sku, quantity, unit_price_cents, line_total_cents, currency, requires_shipping, fulfillment_type, fulfillment_provider, fulfillment_product_id, fulfillment_variant_id, variant_snapshot_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $reserveInsert = $db->prepare(
            'INSERT INTO shop_inventory_reservations (order_id, variant_id, quantity, status, expires_at) VALUES (?, ?, ?, "active", FROM_UNIXTIME(?))'
        );

        foreach ($items as $item) {
            $variantId = (int) ($item['id'] ?? 0);
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $variant = shop_cart_load_variant($db, $variantId);
            if (!$variant) {
                throw new RuntimeException('One of the items in your cart is no longer available.');
            }

            $currentPrice = (int) ($variant['price_cents'] ?? 0);
            if ($currentPrice <= 0 || $currentPrice !== (int) ($item['price_cents'] ?? 0)) {
                throw new RuntimeException('One of the prices in your cart changed. Return to your cart and review the updated total.');
            }

            $meta = shop_cart_variant_storefront_meta($variant);
            $needsReservation =
                $meta['availability_mode'] !== 'preorder'
                && (int) ($variant['track_inventory'] ?? 0) === 1
                && (int) ($variant['allow_backorder'] ?? 0) !== 1;

            if ($needsReservation) {
                $lock = $db->prepare('SELECT inventory_quantity FROM shop_product_variants WHERE id = ? FOR UPDATE');
                $lock->execute([$variantId]);
                $onHand = max(0, (int) $lock->fetchColumn());
                $reserved = shop_checkout_active_reserved_quantity($db, $variantId, $orderId);
                if ($quantity > max(0, $onHand - $reserved)) {
                    throw new RuntimeException('An item in your cart no longer has enough stock for that quantity.');
                }
                $reserveInsert->execute([$orderId, $variantId, $quantity, $expiresAt]);
            }

            $snapshot = [
                'options' => shop_cart_variant_options($variant),
                'availability' => $meta['availability_mode'],
                'allow_backorder' => (int) ($variant['allow_backorder'] ?? 0),
                'track_inventory' => (int) ($variant['track_inventory'] ?? 0),
                'image_url' => (string) ($item['image_url'] ?? ''),
            ];

            $itemInsert->execute([
                $orderId,
                (int) ($variant['product_id'] ?? 0) ?: null,
                $variantId,
                (string) ($variant['product_name'] ?? 'Shop item'),
                trim((string) ($variant['name'] ?? '')) ?: null,
                trim((string) ($variant['sku'] ?? '')) ?: null,
                $quantity,
                $currentPrice,
                $currentPrice * $quantity,
                strtolower((string) ($variant['currency'] ?? 'usd')),
                (int) ($variant['requires_shipping'] ?? 0),
                trim((string) ($variant['fulfillment_type'] ?? '')) ?: null,
                trim((string) ($variant['fulfillment_provider'] ?? '')) ?: null,
                trim((string) ($variant['fulfillment_product_id'] ?? '')) ?: null,
                trim((string) ($variant['fulfillment_variant_id'] ?? '')) ?: null,
                json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
        }

        $db->commit();
        return ['id' => $orderId, 'order_number' => $orderNumber, 'currency' => $currency, 'subtotal_cents' => $subtotal];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function shop_checkout_stripe_line_items(array $items): array
{
    $lineItems = [];
    foreach ($items as $item) {
        $name = trim((string) ($item['product_name'] ?? 'Shop item'));
        $variantName = trim((string) ($item['name'] ?? ''));
        if ($variantName !== '' && strcasecmp($variantName, 'Standard') !== 0) {
            $name .= ' - ' . $variantName;
        }
        $lineItems[] = [
            'price_data' => [
                'currency' => strtolower((string) ($item['currency'] ?? 'usd')),
                'unit_amount' => (int) ($item['price_cents'] ?? 0),
                'product_data' => ['name' => $name],
            ],
            'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
        ];
    }
    return $lineItems;
}

function shop_checkout_create_stripe_session(PDO $db, array $order, array $items, ?array $account, string $returnUrl, int $expiresAt): object
{
    $settings = shop_checkout_settings();
    $sessionData = [
        'mode' => 'payment',

        /*
         * Shop Checkout must manage its own shipping address and
         * shipping-rate collection. Stripe Managed Payments cannot
         * be combined with those Checkout shipping parameters.
         *
         * This affects Shop Checkout only. It does not change the
         * membership billing configuration.
         */
        'managed_payments' => [
            'enabled' => false,
        ],

        'ui_mode' => 'embedded_page',
        'line_items' => shop_checkout_stripe_line_items($items),
        'client_reference_id' => (string) $order['order_number'],
        'metadata' => [
            'llama_checkout_type' => 'shop',
            'llama_order_id' => (string) $order['id'],
            'llama_order_number' => (string) $order['order_number'],
            'llama_user_id' => $account ? (string) $account['id'] : '',
        ],
        'return_url' => $returnUrl,
        'expires_at' => $expiresAt,
        'billing_address_collection' => 'auto',
    ];

    if ($settings['automatic_tax']) {
        $sessionData['automatic_tax'] = ['enabled' => true];
    }

    if (shop_checkout_requires_shipping($items)) {
        if (!$settings['shipping_countries']) {
            throw new RuntimeException('Shop shipping countries are not configured.');
        }
        shop_pod_shipping_group($items);
        foreach (['shipping_quote_data','shipping_quote_zip','shipping_needs_review','shipping_review_reason'] as $column) {
            if (!shop_checkout_column_exists($db, 'shop_orders', $column)) {
                throw new RuntimeException('Shop shipping storage is missing: '.$column);
            }
        }
        // Physical merchandise requires server-owned address and rates. No
        // placeholder free shipping option can become payable.
        $sessionData['ui_mode'] = 'elements';
        $sessionData['permissions'] = ['update_shipping_details'=>'server_only'];
        $sessionData['metadata']['llama_shipping_quote_required'] = '1';
        $sessionData['shipping_address_collection'] = [
            'allowed_countries' => $settings['shipping_countries'],
        ];
        $sessionData['phone_number_collection'] = ['enabled'=>true];
    }

    if ($account && !empty($account['stripe_customer_id'])) {
        $sessionData['customer'] = (string) $account['stripe_customer_id'];
    } elseif ($account && !empty($account['email'])) {
        $sessionData['customer_email'] = (string) $account['email'];
    }

    $session = llama_stripe_client()->checkout->sessions->create($sessionData);
    $sessionId = trim((string) ($session->id ?? ''));
    $clientSecret = trim((string) ($session->client_secret ?? ''));
    if ($sessionId === '' || $clientSecret === '') {
        throw new RuntimeException('Stripe did not return a complete Embedded Checkout session.');
    }

    $stmt = $db->prepare('UPDATE shop_orders SET stripe_checkout_session_id = ? WHERE id = ?');
    $stmt->execute([$sessionId, (int) $order['id']]);
    return $session;
}

function shop_checkout_cancel_pending_order(PDO $db, int $orderId): void
{
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('UPDATE shop_orders SET order_status = "cancelled", payment_status = CASE WHEN payment_status = "paid" THEN payment_status ELSE "cancelled" END, canceled_at = COALESCE(canceled_at, UTC_TIMESTAMP()) WHERE id = ? AND payment_status <> "paid"');
        $stmt->execute([$orderId]);
        $stmt = $db->prepare('UPDATE shop_inventory_reservations r INNER JOIN shop_orders o ON o.id = r.order_id SET r.status = "released", r.released_at = COALESCE(r.released_at, UTC_TIMESTAMP()) WHERE r.order_id = ? AND r.status = "active" AND o.payment_status <> "paid" AND o.inventory_committed_at IS NULL');
        $stmt->execute([$orderId]);
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function shop_checkout_order(PDO $db, int $orderId): ?array
{
    $stmt = $db->prepare('SELECT * FROM shop_orders WHERE id = ? LIMIT 1');
    $stmt->execute([$orderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function shop_checkout_order_by_session(PDO $db, string $sessionId): ?array
{
    $stmt = $db->prepare('SELECT * FROM shop_orders WHERE stripe_checkout_session_id = ? LIMIT 1');
    $stmt->execute([$sessionId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function shop_checkout_order_items(PDO $db, int $orderId): array
{
    $stmt = $db->prepare('SELECT * FROM shop_order_items WHERE order_id = ? ORDER BY id ASC');
    $stmt->execute([$orderId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function shop_checkout_stripe_address(?object $address): ?string
{
    if (!$address) {
        return null;
    }
    $data = [];
    foreach (['line1','line2','city','state','postal_code','country'] as $field) {
        $value = trim((string) ($address->{$field} ?? ''));
        if ($value !== '') {
            $data[$field] = $value;
        }
    }
    return $data ? json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
}

function shop_checkout_record_event(PDO $db, string $eventId, string $eventType, ?int $orderId): bool
{
    try {
        $stmt = $db->prepare('INSERT INTO shop_stripe_events (stripe_event_id, event_type, order_id, status) VALUES (?, ?, ?, "processing")');
        $stmt->execute([$eventId, $eventType, $orderId]);
        return true;
    } catch (PDOException $exception) {
        if ((string) $exception->getCode() !== '23000') {
            throw $exception;
        }

        $existing = $db->prepare('SELECT status FROM shop_stripe_events WHERE stripe_event_id = ? LIMIT 1');
        $existing->execute([$eventId]);
        $status = (string) ($existing->fetchColumn() ?: '');

        if ($status === 'failed') {
            $retry = $db->prepare('UPDATE shop_stripe_events SET status = "processing", error_message = NULL, processed_at = NULL WHERE stripe_event_id = ?');
            $retry->execute([$eventId]);
            return true;
        }

        return false;
    }
}

function shop_checkout_finish_event(PDO $db, string $eventId, string $status, ?string $error = null): void
{
    $stmt = $db->prepare('UPDATE shop_stripe_events SET status = ?, error_message = ?, processed_at = UTC_TIMESTAMP() WHERE stripe_event_id = ?');
    $stmt->execute([$status, $error, $eventId]);
}

function shop_checkout_commit_paid_session(PDO $db, object $session): void
{
    $orderId = (int) ($session->metadata->llama_order_id ?? 0);
    if ($orderId < 1) {
        throw new RuntimeException('Stripe Shop session is missing its Llama Scout order ID.');
    }

    $db->beginTransaction();
    try {
        $orderStmt = $db->prepare('SELECT * FROM shop_orders WHERE id = ? FOR UPDATE');
        $orderStmt->execute([$orderId]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            throw new RuntimeException('The Shop order linked to this Stripe session does not exist.');
        }

        $paymentStatus = strtolower(trim((string) ($session->payment_status ?? '')));
        if ($paymentStatus !== 'paid') {
            /*
             * Webhook delivery order is not guaranteed. Never let an
             * older unpaid event regress an order already finalized as paid.
             */
            if (strtolower(trim((string) ($order['payment_status'] ?? ''))) !== 'paid') {
                $stmt = $db->prepare('UPDATE shop_orders SET payment_status = ? WHERE id = ?');
                $stmt->execute([$paymentStatus !== '' ? $paymentStatus : 'pending', $orderId]);
            }
            $db->commit();
            return;
        }

        $customerDetails = $session->customer_details ?? null;
        $shippingDetails = $session->collected_information->shipping_details ?? ($session->shipping_details ?? null);
        $shippingAddress = $shippingDetails->address ?? ($customerDetails->address ?? null);
        $billingAddress = $customerDetails->address ?? null;
        $customerEmail = trim((string) ($customerDetails->email ?? $session->customer_email ?? ''));
        $shippingName = trim((string) ($shippingDetails->name ?? $customerDetails->name ?? ''));
        $shippingPhone = trim((string) ($shippingDetails->phone ?? $customerDetails->phone ?? ''));
        $paymentIntent = is_string($session->payment_intent ?? null) ? $session->payment_intent : (string) ($session->payment_intent->id ?? '');
        $customerId = is_string($session->customer ?? null) ? $session->customer : (string) ($session->customer->id ?? '');
        $amountSubtotal = max(0, (int) ($session->amount_subtotal ?? $order['subtotal_cents']));
        $amountTotal = max(0, (int) ($session->amount_total ?? $order['total_cents']));
        $taxTotal = max(0, (int) ($session->total_details->amount_tax ?? 0));
        $discountTotal = max(0, (int) ($session->total_details->amount_discount ?? 0));
        $shippingTotal = max(0, $amountTotal - $amountSubtotal - $taxTotal + $discountTotal);

        // Shipping tax is accounted for separately. Prefer Stripe's explicit
        // pre-tax shipping cost for orders using the new quote flow.
        $quoteRequired = (string)($session->metadata->llama_shipping_quote_required ?? '') === '1';
        if ($quoteRequired && is_int($session->shipping_cost->amount_subtotal ?? null)) {
            $shippingTotal = $session->shipping_cost->amount_subtotal;
        }
        $shippingProblem = shop_pod_shipping_review_reason($order, $session, $shippingTotal, $shippingDetails);
        $inventoryProblem = null;

        if (empty($order['inventory_committed_at'])) {
            /*
             * Build the inventory obligation from immutable order-item
             * snapshots. This lets a delayed successful payment recover a
             * reservation that was already released without silently losing
             * the original inventory contract.
             */
            $itemStmt = $db->prepare(
                'SELECT id, variant_id, quantity, variant_snapshot_json
                 FROM shop_order_items
                 WHERE order_id = ?
                 ORDER BY variant_id ASC, id ASC'
            );
            $itemStmt->execute([$orderId]);

            $expectedByVariant = [];
            foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $item) {
                $snapshot = json_decode((string) ($item['variant_snapshot_json'] ?? ''), true);
                $snapshot = is_array($snapshot) ? $snapshot : [];
                $availability = strtolower(trim((string) ($snapshot['availability'] ?? '')));
                $needsReservation =
                    $availability !== 'preorder'
                    && (int) ($snapshot['track_inventory'] ?? 0) === 1
                    && (int) ($snapshot['allow_backorder'] ?? 0) !== 1;

                if (!$needsReservation) {
                    continue;
                }

                $variantId = (int) ($item['variant_id'] ?? 0);
                $quantity = max(0, (int) ($item['quantity'] ?? 0));
                if ($variantId < 1 || $quantity < 1) {
                    $inventoryProblem = 'A tracked order item is missing valid inventory data.';
                    break;
                }

                $expectedByVariant[$variantId] =
                    ($expectedByVariant[$variantId] ?? 0) + $quantity;
            }

            ksort($expectedByVariant, SORT_NUMERIC);

            $reservationStmt = $db->prepare(
                'SELECT *
                 FROM shop_inventory_reservations
                 WHERE order_id = ?
                 ORDER BY variant_id ASC, id ASC
                 FOR UPDATE'
            );
            $reservationStmt->execute([$orderId]);
            $reservationRows = $reservationStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $reservedByVariant = [];
            if ($inventoryProblem === null) {
                foreach ($reservationRows as $reservation) {
                    $status = strtolower(trim((string) ($reservation['status'] ?? '')));
                    $variantId = (int) ($reservation['variant_id'] ?? 0);
                    $quantity = max(0, (int) ($reservation['quantity'] ?? 0));

                    if ($status === 'consumed') {
                        $inventoryProblem = 'Inventory reservation state is inconsistent with the order commit state.';
                        break;
                    }
                    if (!in_array($status, ['active', 'released'], true)) {
                        $inventoryProblem = 'Inventory reservation has an unexpected state.';
                        break;
                    }
                    if ($variantId < 1 || $quantity < 1) {
                        $inventoryProblem = 'Inventory reservation is missing valid quantity data.';
                        break;
                    }

                    $reservedByVariant[$variantId] =
                        ($reservedByVariant[$variantId] ?? 0) + $quantity;
                }
            }

            ksort($reservedByVariant, SORT_NUMERIC);

            if ($inventoryProblem === null && $reservedByVariant !== $expectedByVariant) {
                $inventoryProblem = 'Inventory reservations no longer match the tracked items on this order.';
            }

            $deductions = [];
            if ($inventoryProblem === null) {
                foreach ($expectedByVariant as $variantId => $quantity) {
                    /*
                     * Every inventory writer locks the variant row first.
                     * That serializes this late-payment recovery against a
                     * newer checkout trying to reserve the same stock.
                     */
                    $variantStmt = $db->prepare(
                        'SELECT inventory_quantity
                         FROM shop_product_variants
                         WHERE id = ?
                         FOR UPDATE'
                    );
                    $variantStmt->execute([(int) $variantId]);
                    $inventoryQuantity = $variantStmt->fetchColumn();
                    if ($inventoryQuantity === false) {
                        $inventoryProblem = 'A tracked variant no longer exists.';
                        break;
                    }

                    $onHand = max(0, (int) $inventoryQuantity);
                    $reservedElsewhere = shop_checkout_active_reserved_quantity(
                        $db,
                        (int) $variantId,
                        $orderId
                    );
                    $availableForThisOrder = max(0, $onHand - $reservedElsewhere);

                    if ((int) $quantity > $availableForThisOrder) {
                        $inventoryProblem =
                            'Paid order ' . (string) $order['order_number'] .
                            ' could not reclaim expired inventory for variant ' .
                            (string) $variantId . '.';
                        break;
                    }

                    $deductions[(int) $variantId] = (int) $quantity;
                }
            }

            if ($inventoryProblem === null) {
                foreach ($deductions as $variantId => $quantity) {
                    $updateInventory = $db->prepare(
                        'UPDATE shop_product_variants
                         SET inventory_quantity = inventory_quantity - ?
                         WHERE id = ?'
                    );
                    $updateInventory->execute([$quantity, $variantId]);
                }

                /*
                 * Released reservations are intentionally consumable here.
                 * The variant preflight above proves the stock was safely
                 * reacquired without stealing newer active reservations.
                 */
                $consume = $db->prepare(
                    'UPDATE shop_inventory_reservations
                     SET status = "consumed",
                         consumed_at = COALESCE(consumed_at, UTC_TIMESTAMP())
                     WHERE order_id = ?
                       AND status IN ("active", "released")'
                );
                $consume->execute([$orderId]);
            }
        }

        if ($inventoryProblem !== null) {
            /*
             * Stripe has already settled the money, so financial truth must
             * remain "paid". Do not invent inventory and do not fulfill the
             * order. Put it into the existing problem queue for manual review
             * or refund, and release anything that is still blocking stock.
             */
            $release = $db->prepare(
                'UPDATE shop_inventory_reservations
                 SET status = "released",
                     released_at = COALESCE(released_at, UTC_TIMESTAMP())
                 WHERE order_id = ?
                   AND status = "active"'
            );
            $release->execute([$orderId]);

            $update = $db->prepare(
                'UPDATE shop_orders SET order_status = "problem", payment_status = "paid", subtotal_cents = ?, shipping_cents = ?, tax_cents = ?, discount_cents = ?, total_cents = ?, customer_email = ?, shipping_name = ?, shipping_phone = ?, shipping_address_json = ?, billing_address_json = ?, stripe_payment_intent_id = ?, stripe_customer_id = COALESCE(NULLIF(?, ""), stripe_customer_id), paid_at = COALESCE(paid_at, UTC_TIMESTAMP()), canceled_at = NULL WHERE id = ?'
            );
            $update->execute([
                $amountSubtotal,
                $shippingTotal,
                $taxTotal,
                $discountTotal,
                $amountTotal,
                $customerEmail !== '' ? $customerEmail : null,
                $shippingName !== '' ? $shippingName : null,
                $shippingPhone !== '' ? $shippingPhone : null,
                shop_checkout_stripe_address($shippingAddress),
                shop_checkout_stripe_address($billingAddress),
                $paymentIntent !== '' ? $paymentIntent : null,
                $customerId,
                $orderId,
            ]);

            $db->commit();

            error_log(
                'Llama Scout Shop paid inventory conflict for order ' .
                (string) $order['order_number'] . ': ' .
                $inventoryProblem
            );
            return;
        }

        $update = $db->prepare(
            'UPDATE shop_orders SET order_status = "paid", payment_status = "paid", subtotal_cents = ?, shipping_cents = ?, tax_cents = ?, discount_cents = ?, total_cents = ?, customer_email = ?, shipping_name = ?, shipping_phone = ?, shipping_address_json = ?, billing_address_json = ?, stripe_payment_intent_id = ?, stripe_customer_id = COALESCE(NULLIF(?, ""), stripe_customer_id), inventory_committed_at = COALESCE(inventory_committed_at, UTC_TIMESTAMP()), paid_at = COALESCE(paid_at, UTC_TIMESTAMP()), canceled_at = NULL WHERE id = ?'
        );
        $update->execute([
            $amountSubtotal,
            $shippingTotal,
            $taxTotal,
            $discountTotal,
            $amountTotal,
            $customerEmail !== '' ? $customerEmail : null,
            $shippingName !== '' ? $shippingName : null,
            $shippingPhone !== '' ? $shippingPhone : null,
            shop_checkout_stripe_address($shippingAddress),
            shop_checkout_stripe_address($billingAddress),
            $paymentIntent !== '' ? $paymentIntent : null,
            $customerId,
            $orderId,
        ]);

        if ($shippingProblem !== null) {
            $review = $db->prepare('UPDATE shop_orders SET order_status="problem", shipping_needs_review=1, shipping_review_reason=? WHERE id=?');
            $review->execute([$shippingProblem,$orderId]);
        }
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function shop_checkout_mark_failed(PDO $db, int $orderId, string $status = 'failed'): void
{
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('UPDATE shop_orders SET payment_status = ?, order_status = CASE WHEN order_status = "paid" THEN order_status ELSE "problem" END WHERE id = ? AND payment_status <> "paid"');
        $stmt->execute([$status, $orderId]);
        $stmt = $db->prepare('UPDATE shop_inventory_reservations SET status = "released", released_at = COALESCE(released_at, UTC_TIMESTAMP()) WHERE order_id = ? AND status = "active"');
        $stmt->execute([$orderId]);
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}
