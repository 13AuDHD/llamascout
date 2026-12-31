<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/admin-users.php';
require_once dirname(__DIR__) . '/app/admin-shop.php';
require_once dirname(__DIR__) . '/app/admin-fulfillment.php';
require_once dirname(__DIR__) . '/app/admin-fulfillment-safe.php';
require_once dirname(__DIR__) . '/app/shop-returns.php';
require_once dirname(__DIR__) . '/app/shop-order-requests.php';
require_once dirname(__DIR__) . '/app/shop-precancel-execution.php';
require_once dirname(__DIR__) . '/app/shop-order-mail.php';
require_once dirname(__DIR__) . '/app/shop-return-refunds.php';
require_once dirname(__DIR__) . '/app/shop-order-refund-summary.php';
require_once dirname(__DIR__) . '/app/shipping.php';
require_once dirname(__DIR__) . '/app/printful-orders.php';
require_once dirname(__DIR__) . '/app/printful-sync.php';
require_once dirname(__DIR__) . '/app/printful-cancellation.php';
require_once dirname(__DIR__) . '/app/printify-orders.php';
require_once dirname(__DIR__) . '/app/printify-sync.php';
require_once __DIR__ . '/_dashboard.php';

$adminUser = moderation_require_admin();
$db = db();

$actorUserId = (int) ($adminUser['id'] ?? 0);

$orderId = (int) (
    $_GET['id']
    ?? $_POST['order_id']
    ?? 0
);

if ($orderId < 1) {
    header('Location: /orders.php');
    exit;
}

$notice = '';
$error = '';
$cancellationPreview = null;
$cancellationKey = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (
        !moderation_verify_csrf(
            (string) ($_POST['csrf_token'] ?? '')
        )
    ) {
        $error =
            'Your session token expired. Reload and try again.';
    } else {
        try {
            $action = (string) (
                $_POST['shop_admin_action'] ?? ''
            );

        if ($action === 'preview-cancellation') {
            $cancellationPreview = shop_precancel_preview(
                $db, $orderId, (int) ($_POST['request_id'] ?? 0), llama_stripe_client()
            );
            if (!$cancellationPreview['full_order'] && !$cancellationPreview['shipping_tax_review']
                && shop_precancel_available($db) && $cancellationPreview['refund_cents'] > 0
                && str_starts_with((string) shop_item_refund_order($db,$orderId)['stripe_checkout_session_id'],'cs_test_')) {
                shop_precancel_plan($db,$orderId,$cancellationPreview);
                $cancellationKey = bin2hex(random_bytes(16));
                $_SESSION['shop_precancel_quote'][$orderId] = ['key'=>$cancellationKey,'actor'=>$actorUserId,'quote'=>$cancellationPreview,'expires'=>time()+900];
            }
        } elseif ($action === 'issue-cancellation') {
            $state = $_SESSION['shop_precancel_quote'][$orderId] ?? null;
            $key = (string) ($_POST['quote_key'] ?? '');
            if (!$state || !hash_equals((string) $state['key'],$key) || (int) $state['actor'] !== $actorUserId || (int) $state['expires'] < time()) {
                throw new InvalidArgumentException('Cancellation confirmation expired. Verify a new quote.');
            }
            $result = shop_precancel_issue($db,$orderId,$actorUserId,$state['quote'],$key,llama_stripe_client());
            unset($_SESSION['shop_precancel_quote'][$orderId]);
            $notice = 'Cancellation refund status: ' . $result['status'] . '.';
        } elseif ($action === 'recheck-cancellation') {
            $result = shop_precancel_recheck($db,$orderId,llama_stripe_client());
            $notice = 'Cancellation refund status: ' . $result['status'] . '.';
        } elseif ($action === 'review-order-request') {
            shop_order_request_review($db, $orderId, (int) ($_POST['request_id'] ?? 0), $actorUserId, (string) ($_POST['request_status'] ?? ''));
            $notice = 'Customer request updated. No payment or inventory changes were made.';
        } elseif ($action === 'order-status') {
            $requestedOrderStatus = strtolower(
                trim(
                    (string) (
                        $_POST['order_status']
                        ?? ''
                    )
                )
            );
        
            if ($requestedOrderStatus !== 'problem') {
                throw new InvalidArgumentException(
                    'Normal order status is controlled by Stripe and fulfillment. Only Problem may be set manually here.'
                );
            }
        
            admin_shop_save_order_status(
                $db,
                $actorUserId,
                $orderId,
                'problem'
            );
        
            $notice = 'Order moved to Problem for manual review.';
            } elseif ($action === 'create-fulfillment') {
                admin_safe_create_fulfillment(
                    $db,
                    $actorUserId,
                    $orderId,
                    $_POST
                );

                admin_fulfillment_sync_order_status(
                    $db,
                    $orderId
                );

                $notice = 'Fulfillment created.';
            } elseif ($action === 'update-fulfillment') {
                $fulfillmentId =
                    (int) ($_POST['fulfillment_id'] ?? 0);

                admin_fulfillment_validate_status_update(
                    $db,
                    $orderId,
                    $fulfillmentId,
                    $_POST
                );

                admin_shop_update_fulfillment(
                    $db,
                    $actorUserId,
                    $fulfillmentId,
                    $_POST
                );

                admin_fulfillment_sync_order_status(
                    $db,
                    $orderId
                );

                $notice = 'Fulfillment updated.';
            } elseif ($action === 'save-package') {
                admin_fulfillment_save_package(
                    $db,
                    $actorUserId,
                    $orderId,
                    (int) ($_POST['fulfillment_id'] ?? 0),
                    $_POST
                );

                $notice = 'Package details saved.';
            } elseif ($action === 'quote-shipping-rates') {
                $rateCount = admin_fulfillment_quote_rates(
                    $db,
                    $actorUserId,
                    $orderId,
                    (int) ($_POST['fulfillment_id'] ?? 0)
                );

                $notice =
                    number_format($rateCount) .
                    ' shipping rate' .
                    ($rateCount === 1 ? '' : 's') .
                    ' loaded.';
            } elseif ($action === 'buy-shipping-label') {
                $label = admin_fulfillment_buy_label(
                    $db,
                    $actorUserId,
                    $orderId,
                    (int) ($_POST['fulfillment_id'] ?? 0),
                    (int) ($_POST['rate_id'] ?? 0)
                );

                $notice =
                    'Shipping label purchased. Tracking: ' .
                    (string) $label['tracking_code'];
            } elseif ($action === 'cancel-printful') {
                $cancelled = llama_printful_cancel_fulfillment(
                    $db,
                    (int) ($_POST['fulfillment_id'] ?? 0),
                    $actorUserId
                );

                $notice =
                    'Printful order #' .
                    (string) $cancelled['provider_order_id'] .
                    ' cancelled.';

                if (!empty($cancelled['refund_required'])) {
                    $notice .=
                        ' Fulfillment is stopped. The customer can now be refunded through Stripe.';
                }
            } elseif ($action === 'refresh-printful') {
                $sync = llama_printful_sync_fulfillment(
                    $db,
                    (int) ($_POST['fulfillment_id'] ?? 0),
                    $actorUserId
                );

                $notice =
                    'Printful fulfillment refreshed. Current status: ' .
                    ucfirst(
                        (string) $sync['local_status']
                    ) .
                    '.';
            } elseif ($action === 'create-printful-order') {
                $printfulOrder = llama_printful_create_fulfillment_order(
                    $db,
                    $actorUserId,
                    (int) ($_POST['fulfillment_id'] ?? 0)
                );

                $printfulStatus = strtolower(
                    trim((string) ($printfulOrder['status'] ?? 'draft'))
                );

                $notice = llama_printful_auto_confirm()
                    ? 'Printful order submitted for fulfillment.'
                    : 'Printful draft order created. No Printful charge was authorized.';
            } elseif ($action === 'create-printify-order') {
                $printifyOrder = llama_printify_create_fulfillment_order(
                    $db,
                    $actorUserId,
                    (int) ($_POST['fulfillment_id'] ?? 0)
                );

                $notice = llama_printify_auto_submit()
                    ? 'Printify order created and sent to production.'
                    : 'Printify order created. Llama Scout did not send it to production.';
            } elseif ($action === 'send-printify-production') {
                $printifyOrder = llama_printify_send_to_production(
                    $db,
                    $actorUserId,
                    (int) ($_POST['fulfillment_id'] ?? 0)
                );

                $notice =
                    'Printify order sent to production. Current status: ' .
                    ucwords(
                        str_replace(
                            ['-', '_'],
                            ' ',
                            llama_printify_remote_status($printifyOrder)
                        )
                    ) .
                    '.';
            } elseif ($action === 'refresh-printify') {
                $sync = llama_printify_sync_fulfillment(
                    $db,
                    (int) ($_POST['fulfillment_id'] ?? 0),
                    $actorUserId
                );

                $notice =
                    'Printify fulfillment refreshed. Current status: ' .
                    ucfirst((string) $sync['local_status']) .
                    '.';
            }
        } catch (Throwable $exception) {
            $reference = llama_log_caught_exception(
                $exception,
                'admin.order_update',
                ['order_id' => $orderId],
                [InvalidArgumentException::class]
            );

            $error = $reference === null
                ? $exception->getMessage()
                : llama_error_message_with_reference(
                    'The order could not be updated.',
                    $reference
                );
        }
    }
}

$order = admin_shop_order(
    $db,
    $orderId
);

if (!$order) {
    header('Location: /orders.php');
    exit;
}

$items = admin_shop_order_items(
    $db,
    $orderId
);
$orderRequests = shop_order_requests_for_order($db, $orderId);
$cancellationRecord = shop_precancel_record($db,$orderId);

$refundDisplay = shop_order_refund_display($db, $order);
$returnSummary = [];
$totalOrderedQuantity = 0;
$totalReturnedQuantity = 0;

foreach ($items as $item) {
    $itemId = (int) (
        $item['id']
        ?? 0
    );

    $orderedQuantity = max(
        0,
        (int) (
            $item['quantity']
            ?? 0
        )
    );

    $returnedQuantity =
        $itemId > 0
            ? shop_return_received_quantity(
                $db,
                $itemId
            )
            : 0;

    $returnedQuantity = min(
        $orderedQuantity,
        max(
            0,
            $returnedQuantity
        )
    );

    $returnSummary[$itemId] = [
        'ordered' =>
            $orderedQuantity,
        'returned' =>
            $returnedQuantity,
    ];

    $totalOrderedQuantity +=
        $orderedQuantity;

    $totalReturnedQuantity +=
        $returnedQuantity;
}

$shippedReturnQuantities = shop_return_shipped_quantities($db, $orderId);
$hasReturnableItems = false;
foreach ($returnSummary as $itemId => $summary) {
    if ((int) ($shippedReturnQuantities[$itemId] ?? 0) > (int) $summary['returned']) {
        $hasReturnableItems = true;
        break;
    }
}

$hasReturns =
    $totalReturnedQuantity > 0;

$fullOrderReturned =
    $totalOrderedQuantity > 0
    && $totalReturnedQuantity
        >= $totalOrderedQuantity;

$fulfillments = admin_shop_fulfillments(
    $db,
    $orderId
);

$refundBlocker = null;

if ((string) $order['payment_status'] === 'paid') {
    $refundBlocker = shop_return_aware_refund_blocker(
        $db,
        $orderId
    );
}

$hasShippedOrDeliveredFulfillment = false;

foreach ($fulfillments as $fulfillment) {
    $fulfillmentStatus = strtolower(
        trim((string) ($fulfillment['status'] ?? ''))
    );

    if (
        in_array(
            $fulfillmentStatus,
            [
                'shipped',
                'delivered',
                'fulfilled',
            ],
            true
        )
    ) {
        $hasShippedOrDeliveredFulfillment = true;
        break;
    }
}

$shippingAddress = [];

if (!empty($order['shipping_address_json'])) {
    $shippingAddress =
        json_decode(
            (string) $order['shipping_address_json'],
            true
        ) ?: [];
}

$fulfillmentProviders = admin_shop_fulfillment_providers();
$trackingCarriers = admin_shop_tracking_carriers();
$packageTypes = admin_fulfillment_package_types();

$defaultFulfillmentProvider = 'llama_scout';
$shippingItemProviders = [];

foreach ($items as $item) {
    if ((int) ($item['requires_shipping'] ?? 0) !== 1) {
        continue;
    }

    $itemProvider = admin_shop_normalize_provider(
        (string) ($item['fulfillment_provider'] ?? '')
    );

    if ($itemProvider === '') {
        $itemProvider = 'llama_scout';
    }

    $shippingItemProviders[$itemProvider] = true;
}

if (count($shippingItemProviders) === 1) {
    $defaultFulfillmentProvider = (string) array_key_first($shippingItemProviders);
}

$stats = admin_dashboard_stats($db);

$adminNavCounts = [
    'new_places' => $stats['new_places'],
    'updates' => $stats['updates'],
    'reports' => $stats['reports'],
    'orders' => $stats['orders'],
    'scout_reviews' => $stats['scout_reviews'],
];

$adminPageTitle =
    (string) $order['order_number'];

$adminPageEyebrow = 'Order Administration';
$adminActiveNav = 'orders';

require __DIR__ . '/_header.php';
?>

<?php if ($notice !== ''): ?>
<div class="admin-user-notice is-success">
    <?= moderation_e($notice) ?>
</div>
<?php endif; ?>

<?php if ($error !== ''): ?>
<div class="admin-user-notice is-error">
    <?= moderation_e($error) ?>
</div>
<?php endif; ?>


<section class="admin-commerce-order-summary">

<div>
    <p>Order</p>
    <h2><?= moderation_e((string) $order['order_number']) ?></h2>

    <span>
        <?= moderation_e(
            llama_format_viewer_datetime(
                (string) $order['created_at']
            )
        ) ?>
        |
        <?= moderation_e(
            (string) (
                $order['shipping_name']
                ?: $order['display_name']
                ?: $order['customer_email']
                ?: 'Guest'
            )
        ) ?>
    </span>
</div>

<div>
    <?php if ($refundDisplay['refund_cents'] > 0): ?><p>Net paid</p><?php endif; ?>
    <strong><?= moderation_e(admin_shop_money($refundDisplay['net_cents'], (string) $order['currency'])) ?></strong>
</div>

</section>


<div class="admin-user-detail-grid">

<div class="admin-user-detail-main">

<?php if ($orderRequests): ?>
<section class="admin-panel" id="customer-requests">
    <header class="admin-panel-header"><div><p>Order help</p><h2>Customer requests</h2></div></header>
    <?php foreach ($orderRequests as $request): ?>
        <?php $requestItems = json_decode((string) $request['items_json'], true) ?: []; ?>
        <div class="admin-user-action-box">
            <strong><?= $request['request_type'] === 'cancel' ? 'Cancellation request' : 'Return request' ?> &middot; <?= (int) ($refundDisplay['cancellation']['request_id'] ?? 0) === (int) $request['id'] ? 'Refund confirmed' : moderation_e(ucfirst((string) $request['status'])) ?></strong>
            <ul><?php foreach ($requestItems as $requested): ?><li><?= (int) $requested['quantity'] ?> &times; <?= moderation_e((string) $requested['name']) ?><?= !empty($requested['variant']) ? ' &middot; ' . moderation_e((string) $requested['variant']) : '' ?></li><?php endforeach; ?></ul>
            <?php if (!empty($request['reason'])): ?><p><?= moderation_e((string) $request['reason']) ?></p><?php endif; ?>
            <?php if ($request['status'] === 'pending'): ?>
                <p><?= $request['request_type'] === 'cancel' ? 'Supplier submission is blocked while this request is pending.' : 'Review the return before recording received merchandise.' ?> Closing a request does not change payments, quantities or stock.</p>
                <?php if ($request['request_type'] === 'cancel'): ?>
                    <?php if ($cancellationRecord && (int) $cancellationRecord['request_id'] === (int) $request['id']): ?>
                        <p>Cancellation refund status: <strong><?= moderation_e((string) $cancellationRecord['status']) ?></strong>. Supplier hold remains while unresolved.</p>
                        <form method="post" class="admin-user-form-actions">
                            <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                            <input type="hidden" name="order_id" value="<?= $orderId ?>">
                            <input type="hidden" name="shop_admin_action" value="recheck-cancellation">
                            <button class="admin-button" type="submit">Recheck Stripe cancellation refund</button>
                        </form>
                    <?php else: ?>
                    <form method="post" class="admin-user-form-actions">
                        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                        <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
                        <input type="hidden" name="shop_admin_action" value="preview-cancellation">
                        <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                        <button class="admin-button" type="submit">Verify cancellation quote</button>
                    </form>
                    <?php if ($cancellationPreview && $cancellationPreview['request_id'] === (int) $request['id']): ?>
                        <?php if ($cancellationPreview['full_order']): ?>
                            <p>All items selected. Use the full-order refund workflow after confirming fulfillment is stopped.</p>
                            <a class="admin-button" href="/refund-order.php?id=<?= (int) $orderId ?>">Manage full refund</a>
                        <?php else: $currency = (string) $cancellationPreview['currency']; ?>
                            <strong>Cancellation preview</strong>
                            <dl class="admin-user-definition-list">
                                <div><dt>Item refund (paid line total)</dt><dd><?= moderation_e(admin_shop_money($cancellationPreview['item_refund_cents'], $currency)) ?></dd></div>
                                <div><dt>Original shipping</dt><dd><?= moderation_e(admin_shop_money($cancellationPreview['original_shipping_cents'], $currency)) ?></dd></div>
                                <div><dt>Remaining shipment</dt><dd><?= moderation_e(admin_shop_money($cancellationPreview['remaining_shipping_cents'], $currency)) ?></dd></div>
                                <div><dt>Shipping refund</dt><dd><?= moderation_e(admin_shop_money($cancellationPreview['shipping_refund_cents'], $currency)) ?></dd></div>
                                <?php if (!$cancellationPreview['shipping_tax_review']): ?>
                                    <div><dt>Refund preview</dt><dd><?= moderation_e(admin_shop_money($cancellationPreview['refund_cents'], $currency)) ?></dd></div>
                                <?php endif; ?>
                            </dl>
                            <?php if ($cancellationPreview['shipping_tax_review']): ?><p>Shipping tax needs verified adjustment before a final refund can be calculated.</p><?php endif; ?>
                            <p>Preview only. No payment or fulfillment changes were made.</p>
                            <?php if ($cancellationKey !== ''): ?>
                                <form method="post" class="admin-user-form-actions">
                                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                                    <input type="hidden" name="order_id" value="<?= $orderId ?>">
                                    <input type="hidden" name="shop_admin_action" value="issue-cancellation">
                                    <input type="hidden" name="quote_key" value="<?= moderation_e($cancellationKey) ?>">
                                    <button class="admin-button" type="submit" onclick="return confirm('Issue this test refund and remove the canceled quantities from fulfillment after Stripe confirms?')">Confirm test cancellation and refund</button>
                                </form>
                            <?php else: ?><p>Automatic execution requires the migration, an eligible test order and a verified shipping-tax amount.</p><?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if (!$cancellationRecord || (int) $cancellationRecord['request_id'] !== (int) $request['id'] || !shop_precancel_active($cancellationRecord)): ?>
                <form method="post" class="admin-user-form-actions">
                    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
                    <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
                    <input type="hidden" name="shop_admin_action" value="review-order-request">
                    <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                    <button class="admin-button" name="request_status" value="resolved" onclick="return confirm('Only close this request after resolving it. This releases any cancellation hold without issuing a refund. Continue?')">Mark handled</button>
                    <button class="admin-button" name="request_status" value="declined" onclick="return confirm('Decline this request and release any cancellation hold?')">Decline</button>
                </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</section>
<?php endif; ?>

<section class="admin-panel">

<header class="admin-panel-header">
    <div>
        <p>Order</p>
        <h2>Items</h2>
    </div>
</header>

<div class="admin-commerce-order-items">

<?php foreach ($items as $item): ?>

<article>

<div class="admin-commerce-order-item-image">
    <?php if (!empty($item['image_url'])): ?>
        <img
            src="<?= str_starts_with(
                (string) $item['image_url'],
                'http'
            )
                ? moderation_e((string) $item['image_url'])
                : 'https://llamascout.com' .
                    moderation_e((string) $item['image_url']) ?>"
            alt=""
        >
    <?php else: ?>
        <i aria-hidden="true"><?= llama_icon('package') ?></i>
    <?php endif; ?>
</div>

<div>
    <strong>
        <?php if ((int) ($refundDisplay['items'][(int) $item['id']]['quantity'] ?? 0) >= (int) $item['quantity']): ?><s><?= moderation_e((string) $item['product_name']) ?></s><?php else: ?><?= moderation_e((string) $item['product_name']) ?><?php endif; ?>
    </strong>

    <span>
        <?= moderation_e((string) $item['variant_name']) ?>
    </span>

<?php
$itemId = (int) (
    $item['id']
    ?? 0
);

$itemReturn =
    $returnSummary[$itemId]
    ?? [
        'ordered' =>
            (int) ($item['quantity'] ?? 0),
        'returned' =>
            0,
    ];
?>

<small>
    <?= moderation_e((string) $item['sku']) ?>
    | Qty <?= (int) $item['quantity'] ?>

    <?php if (
        (int) $itemReturn['returned'] > 0
    ): ?>
        | Returned
        <?= (int) $itemReturn['returned'] ?>
        of
        <?= (int) $itemReturn['ordered'] ?>
    <?php endif; ?>

    | <?= moderation_e(
        admin_shop_fulfillment_provider_label(
            (int) ($item['requires_shipping'] ?? 0) === 1
                && trim((string) ($item['fulfillment_provider'] ?? '')) === ''
                    ? 'llama_scout'
                    : (string) ($item['fulfillment_provider'] ?? '')
        )
    ) ?>
</small>
<?php if (!empty($refundDisplay['items'][$itemId]['quantity'])): ?>
    <small>
        Refunded <?= (int) $refundDisplay['items'][$itemId]['quantity'] ?> of <?= (int) $item['quantity'] ?>
        &middot; <?= moderation_e(admin_shop_money((int) $refundDisplay['items'][$itemId]['amount_cents'], (string) $order['currency'])) ?>
    </small>
<?php endif; ?>
</div>

<strong>
    <?= moderation_e(
        admin_shop_money(
            (int) $item['line_total_cents'],
            (string) $item['currency']
        )
    ) ?>
</strong>

</article>

<?php endforeach; ?>

</div>

</section>


    <?php if ($hasReturns): ?>

<section class="admin-panel">

<header class="admin-panel-header">
    <div>
        <p>Returns</p>
        <h2>Return Status</h2>
    </div>

    <span>
        <?= (int) $totalReturnedQuantity ?>
        of
        <?= (int) $totalOrderedQuantity ?>
        returned
    </span>
</header>

<div class="admin-user-action-box">

<?php if ($fullOrderReturned): ?>

    <strong>
        Full order received back
    </strong>

    <p>
        All
        <?= (int) $totalOrderedQuantity ?>
        item<?= $totalOrderedQuantity === 1 ? '' : 's' ?>
        from this order have been physically received.
        The full refund workflow may now proceed.
    </p>

    <?php if (
        (string) $order['payment_status']
        === 'paid'
    ): ?>

    <div class="admin-user-form-actions">

        <a
            class="admin-button"
            href="/refund-order.php?id=<?= (int) $orderId ?>"
        >
            <i aria-hidden="true">
                <?= llama_icon('credit-card-refund') ?>
            </i>
            Refund customer
        </a>

    </div>

    <?php endif; ?>

<?php else: ?>

    <strong>
        Partial return received
    </strong>

    <p>
        <?= (int) $totalReturnedQuantity ?>
        of
        <?= (int) $totalOrderedQuantity ?>
        ordered items have been physically received.

        Refund received merchandise individually, or receive all eligible
        items before considering a full-order refund.
    </p>

    <?php if (
        (string) $order['payment_status']
        === 'paid' && $hasReturnableItems
    ): ?>

    <div class="admin-user-form-actions">

        <a
            class="admin-button"
            href="/return-order.php?id=<?= (int) $orderId ?>"
        >
            <i aria-hidden="true">
                <?= llama_icon('arrow-back-up') ?>
            </i>
            Receive remaining return
        </a>

    </div>

    <?php endif; ?>

<?php endif; ?>

</div>

</section>

<?php endif; ?>


<section class="admin-panel" id="fulfillment">

<header class="admin-panel-header">
    <div>
        <p>Shipping</p>
        <h2>Fulfillment</h2>
    </div>
</header>

<?php if (!$fulfillments): ?>

<form
    class="admin-commerce-fulfillment-form"
    method="post"
>

<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
<input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
<input type="hidden" name="shop_admin_action" value="create-fulfillment">

<label>
    <span>Fulfillment provider</span>
    <select name="fulfillment_provider">
        <?php foreach ($fulfillmentProviders as $providerKey => $providerLabel): ?>
            <?php if ($providerKey === '') { continue; } ?>
            <option
                value="<?= moderation_e($providerKey) ?>"
                <?= $defaultFulfillmentProvider === $providerKey ? 'selected' : '' ?>
            >
                <?= moderation_e($providerLabel) ?>
            </option>
        <?php endforeach; ?>
    </select>
</label>

<input
    type="hidden"
    name="status"
    value="pending"
>

<div class="admin-commerce-order-status-note">
    <i aria-hidden="true">
        <?= llama_icon('hourglass-low') ?>
    </i>

    <p>
        New fulfillments always begin as
        <strong>Pending</strong>.
        Shipping and provider progress will update the
        fulfillment after it is created.
    </p>
</div>

<label>
    <span>Provider order ID</span>
    <input type="text" name="provider_order_id">
</label>

<label>
    <span>Tracking provider</span>
    <select name="tracking_carrier">
        <?php foreach ($trackingCarriers as $carrierKey => $carrierLabel): ?>
            <option value="<?= moderation_e($carrierKey) ?>">
                <?= moderation_e($carrierLabel) ?>
            </option>
        <?php endforeach; ?>
    </select>
</label>

<label>
    <span>Tracking number</span>
    <input type="text" name="tracking_number" autocomplete="off">
</label>

<div class="admin-user-form-actions">
    <button class="admin-button" type="submit">
        Create fulfillment
    </button>
</div>

</form>

<?php else: ?>

<div class="admin-commerce-fulfillments">

<?php foreach ($fulfillments as $fulfillment): ?>

<form class="admin-commerce-fulfillment-form" method="post">
<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
<input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
<input type="hidden" name="fulfillment_id" value="<?= (int) $fulfillment['id'] ?>">
<input type="hidden" name="shop_admin_action" value="update-fulfillment">

<div class="admin-commerce-fulfillment-heading">
    <strong>Fulfillment #<?= (int) $fulfillment['id'] ?></strong>
    <span class="admin-status-pill">
        <?= moderation_e(ucfirst((string) $fulfillment['status'])) ?>
    </span>
</div>

<label>
    <span>Fulfillment provider</span>
    <select name="fulfillment_provider">
        <?php
        $currentProvider = admin_shop_normalize_provider(
            (string) ($fulfillment['fulfillment_provider'] ?? '')
        );
        if ($currentProvider === '') {
            $currentProvider = 'llama_scout';
        }
        ?>
        <?php foreach ($fulfillmentProviders as $providerKey => $providerLabel): ?>
            <?php if ($providerKey === '') { continue; } ?>
            <option
                value="<?= moderation_e($providerKey) ?>"
                <?= $currentProvider === $providerKey ? 'selected' : '' ?>
            >
                <?= moderation_e($providerLabel) ?>
            </option>
        <?php endforeach; ?>
    </select>
</label>

<label>
    <span>Status</span>
    <select name="status">
        <?php foreach (
            ['pending','processing','submitted','shipped','delivered','problem','cancelled']
            as $status
        ): ?>
            <option
                value="<?= moderation_e($status) ?>"
                <?= $fulfillment['status'] === $status ? 'selected' : '' ?>
            >
                <?= moderation_e(ucfirst($status)) ?>
            </option>
        <?php endforeach; ?>
    </select>
</label>

<label>
    <span>Provider order ID</span>
    <input
        type="text"
        name="provider_order_id"
        value="<?= moderation_e((string) ($fulfillment['provider_order_id'] ?? '')) ?>"
    >
</label>

<label>
    <span>Tracking provider</span>
    <select name="tracking_carrier">
        <?php $currentCarrier = admin_shop_normalize_tracking_carrier((string) ($fulfillment['tracking_carrier'] ?? '')); ?>
        <?php foreach ($trackingCarriers as $carrierKey => $carrierLabel): ?>
            <option
                value="<?= moderation_e($carrierKey) ?>"
                <?= $currentCarrier === $carrierKey ? 'selected' : '' ?>
            >
                <?= moderation_e($carrierLabel) ?>
            </option>
        <?php endforeach; ?>
    </select>
</label>

<label>
    <span>Tracking number</span>
    <input
        type="text"
        name="tracking_number"
        value="<?= moderation_e((string) ($fulfillment['tracking_number'] ?? '')) ?>"
        autocomplete="off"
    >
</label>

<?php if (!empty($fulfillment['tracking_url'])): ?>
<div class="admin-commerce-tracking-link">
    <span>Tracking link</span>
    <a href="<?= moderation_e((string) $fulfillment['tracking_url']) ?>" target="_blank" rel="noopener">
        Open <?= moderation_e(admin_shop_tracking_carrier_label((string) ($fulfillment['tracking_carrier'] ?? ''))) ?> tracking
        <i aria-hidden="true"><?= llama_icon('external-link') ?></i>
    </a>
</div>
<?php endif; ?>

<div class="admin-user-form-actions">
    <button class="admin-button" type="submit">Update fulfillment</button>
</div>
</form>

<?php
$providerKey = admin_shop_normalize_provider(
    (string) ($fulfillment['fulfillment_provider'] ?? '')
);
?>

<?php if ($providerKey === 'printful'): ?>
<?php
$printfulRemoteOrder = [];
$printfulRemoteError = '';
$printfulProviderOrderId = trim((string) ($fulfillment['provider_order_id'] ?? ''));

if ($printfulProviderOrderId !== '') {
    try {
        $printfulRemoteOrder = llama_printful_get_order($printfulProviderOrderId);
    } catch (Throwable $exception) {
        $printfulRemoteError = $exception->getMessage();
    }
}

$printfulRemoteStatus = strtolower(
    trim((string) ($printfulRemoteOrder['status'] ?? ''))
);

$printfulLocalStatus = strtolower(
    trim((string) ($fulfillment['status'] ?? ''))
);

$printfulRemoteAlreadyCancelled = in_array(
    $printfulRemoteStatus,
    ['canceled', 'cancelled'],
    true
);

$printfulCanCancel =
    $printfulProviderOrderId !== ''
    && $printfulRemoteError === ''
    && $printfulLocalStatus !== 'cancelled'
    && (
        llama_printful_cancellable_status(
            $printfulRemoteStatus
        )
        || $printfulRemoteAlreadyCancelled
    );
?>
<div class="admin-commerce-provider-box">
<div>
    <i aria-hidden="true"><?= llama_icon('shirt') ?></i>
    <div>
        <strong>Printful Fulfillment</strong>
        <?php if ($printfulProviderOrderId === ''): ?>
        <span>This fulfillment has not been sent to Printful yet.</span>
        <?php elseif ($printfulRemoteError !== ''): ?>
        <span>Printful order #<?= moderation_e($printfulProviderOrderId) ?> could not be refreshed.</span>
        <?php else: ?>
        <span>
            Printful order #<?= moderation_e($printfulProviderOrderId) ?>
            | <?= moderation_e(ucfirst((string) ($printfulRemoteOrder['status'] ?? 'Unknown'))) ?>
        </span>
        <?php endif; ?>
    </div>
</div>

<?php if ($printfulProviderOrderId === ''): ?>
<form method="post">
    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
    <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
    <input type="hidden" name="fulfillment_id" value="<?= (int) $fulfillment['id'] ?>">
    <input type="hidden" name="shop_admin_action" value="create-printful-order">
    <button class="admin-button" type="submit">
        <?= llama_printful_auto_confirm() ? 'Send to Printful' : 'Create Printful draft' ?>
    </button>
</form>
<?php else: ?>
<div class="admin-user-form-actions">

<?php if ($printfulCanCancel): ?>
<form
    method="post"
    onsubmit="return confirm('Cancel this order at Printful? This stops fulfillment but does NOT refund the customer.');"
>
    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
    <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
    <input type="hidden" name="fulfillment_id" value="<?= (int) $fulfillment['id'] ?>">
    <input type="hidden" name="shop_admin_action" value="cancel-printful">
    <button class="admin-button" type="submit">
        <?= $printfulRemoteAlreadyCancelled
            ? 'Reconcile Printful cancellation'
            : 'Cancel at Printful' ?>
    </button>
</form>
<?php endif; ?>

<form method="post">
    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
    <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
    <input type="hidden" name="fulfillment_id" value="<?= (int) $fulfillment['id'] ?>">
    <input type="hidden" name="shop_admin_action" value="refresh-printful">
    <button class="admin-button" type="submit">
        <i aria-hidden="true"><?= llama_icon('refresh') ?></i>
        Refresh from Printful
    </button>
</form>

<?php if (!empty($printfulRemoteOrder['dashboard_url'])): ?>
<a class="admin-button" href="<?= moderation_e((string) $printfulRemoteOrder['dashboard_url']) ?>" target="_blank" rel="noopener">
    Open in Printful
</a>
<?php endif; ?>

</div>

<?php if ($printfulRemoteStatus === 'archived'): ?>
<div class="admin-user-notice is-warning">
    <strong>Archived is not cancelled.</strong>
    <p>
        Printful has only hidden this order from its normal order list.
        Llama Scout will not allow the customer refund until Printful
        confirms that fulfillment is actually cancelled. Use
        <strong>Cancel at Printful</strong> above. If Printful refuses
        cancellation while the order is archived, unarchive it in
        Printful and try the cancellation again.
    </p>
</div>
<?php elseif (in_array($printfulRemoteStatus, ['inprocess', 'partial', 'fulfilled'], true)): ?>
<div class="admin-user-notice is-warning">
    <strong>Printful fulfillment has already started.</strong>
    <p>
        This order can no longer use the normal cancellation path.
        If merchandise ships, record the physical return before
        refunding the customer.
    </p>
</div>
<?php elseif ($printfulRemoteStatus === 'inreview'): ?>
<div class="admin-user-notice is-warning">
    <strong>Printful is reviewing this order.</strong>
    <p>
        Printful does not permit cancellation while the order is in
        review. Refresh after the review finishes.
    </p>
</div>
<?php endif; ?>

<?php endif; ?>
</div>

<?php if ($printfulRemoteError !== ''): ?>
<p class="admin-commerce-provider-error"><?= moderation_e($printfulRemoteError) ?></p>
<?php endif; ?>
<?php endif; ?>

<?php if ($providerKey === 'printify'): ?>
<?php
$printifyRemoteOrder = [];
$printifyRemoteError = '';
$printifyProviderOrderId = trim((string) ($fulfillment['provider_order_id'] ?? ''));

if ($printifyProviderOrderId !== '') {
    try {
        $printifyRemoteOrder = llama_printify_get_order($printifyProviderOrderId);
    } catch (Throwable $exception) {
        $printifyRemoteError = $exception->getMessage();
    }
}

$printifyRemoteStatus = llama_printify_remote_status($printifyRemoteOrder);
$printifyConnectUrl = trim((string) ($printifyRemoteOrder['printify_connect']['url'] ?? ''));
$printifyCanSend = in_array(
    $printifyRemoteStatus,
    ['on-hold'],
    true
);
?>
<div class="admin-commerce-provider-box">
<div>
    <i aria-hidden="true"><?= llama_icon('packages') ?></i>
    <div>
        <strong>Printify Fulfillment</strong>
        <?php if ($printifyProviderOrderId === ''): ?>
        <span>This fulfillment has not been created in Printify yet.</span>
        <?php elseif ($printifyRemoteError !== ''): ?>
        <span>Printify order #<?= moderation_e($printifyProviderOrderId) ?> could not be refreshed.</span>
        <?php else: ?>
        <span>
            Printify order #<?= moderation_e($printifyProviderOrderId) ?>
            | <?= moderation_e(ucwords(str_replace(['-', '_'], ' ', $printifyRemoteStatus !== '' ? $printifyRemoteStatus : 'Unknown'))) ?>
        </span>
        <?php endif; ?>
    </div>
</div>

<?php if ($printifyProviderOrderId === ''): ?>
<div class="admin-user-notice is-warning">
    <strong>Before creating a test order</strong>
    <p>Set Printify Order approval to Manual so Printify does not auto-send the order to production on its own.</p>
</div>
<form method="post">
    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
    <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
    <input type="hidden" name="fulfillment_id" value="<?= (int) $fulfillment['id'] ?>">
    <input type="hidden" name="shop_admin_action" value="create-printify-order">
    <button class="admin-button" type="submit">
        <?= llama_printify_auto_submit() ? 'Create and send to Printify' : 'Create Printify order' ?>
    </button>
</form>
<?php else: ?>
<div class="admin-user-form-actions">
<form method="post">
    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
    <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
    <input type="hidden" name="fulfillment_id" value="<?= (int) $fulfillment['id'] ?>">
    <input type="hidden" name="shop_admin_action" value="refresh-printify">
    <button class="admin-button" type="submit">
        <i aria-hidden="true"><?= llama_icon('refresh') ?></i>
        Refresh from Printify
    </button>
</form>

<?php if ($printifyCanSend): ?>
<form method="post" onsubmit="return confirm('Send this Printify order to production now? This can authorize production charges.');">
    <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
    <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
    <input type="hidden" name="fulfillment_id" value="<?= (int) $fulfillment['id'] ?>">
    <input type="hidden" name="shop_admin_action" value="send-printify-production">
    <button class="admin-button" type="submit">Send to production</button>
</form>
<?php endif; ?>

<?php if ($printifyConnectUrl !== ''): ?>
<a class="admin-button" href="<?= moderation_e($printifyConnectUrl) ?>" target="_blank" rel="noopener">
    Open in Printify
</a>
<?php endif; ?>
</div>
<?php endif; ?>
</div>

<?php if ($printifyRemoteError !== ''): ?>
<p class="admin-commerce-provider-error"><?= moderation_e($printifyRemoteError) ?></p>
<?php endif; ?>
<?php endif; ?>

<?php endforeach; ?>
</div>
<?php endif; ?>

</section>


<?php if ($fulfillments): ?>
<?php foreach ($fulfillments as $fulfillment): ?>
<?php
$currentProvider = admin_shop_normalize_provider(
    (string) ($fulfillment['fulfillment_provider'] ?? '')
);
if ($currentProvider === '') {
    $currentProvider = 'llama_scout';
}
$package = $currentProvider === 'llama_scout'
    ? admin_fulfillment_package($db, (int) $fulfillment['id'])
    : null;
?>

<?php if ($currentProvider === 'llama_scout'): ?>
<section class="admin-panel">
<header class="admin-panel-header">
    <div><p>Llama Scout Fulfillment</p><h2>Package &amp; Label</h2></div>
    <span>Fulfillment #<?= (int) $fulfillment['id'] ?></span>
</header>

<form class="admin-commerce-package-form" method="post">
<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
<input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
<input type="hidden" name="fulfillment_id" value="<?= (int) $fulfillment['id'] ?>">
<input type="hidden" name="shop_admin_action" value="save-package">

<div class="admin-commerce-package-grid">
<label>
    <span>Package type</span>
    <select name="package_type" required>
        <?php foreach ($packageTypes as $typeKey => $typeLabel): ?>
            <option value="<?= moderation_e($typeKey) ?>" <?= ($package['package_type'] ?? 'poly_mailer') === $typeKey ? 'selected' : '' ?>>
                <?= moderation_e($typeLabel) ?>
            </option>
        <?php endforeach; ?>
    </select>
</label>
<label>
    <span>Weight</span>
    <div class="admin-commerce-measure-input">
        <input type="number" name="weight_oz" min="0.01" max="9999" step="0.01" inputmode="decimal" required value="<?= moderation_e((string) ($package['weight_oz'] ?? '')) ?>">
        <span>oz</span>
    </div>
</label>
<label>
    <span>Length</span>
    <div class="admin-commerce-measure-input">
        <input type="number" name="length_in" min="0.01" max="9999" step="0.01" inputmode="decimal" value="<?= moderation_e((string) ($package['length_in'] ?? '')) ?>">
        <span>in</span>
    </div>
</label>
<label>
    <span>Width</span>
    <div class="admin-commerce-measure-input">
        <input type="number" name="width_in" min="0.01" max="9999" step="0.01" inputmode="decimal" value="<?= moderation_e((string) ($package['width_in'] ?? '')) ?>">
        <span>in</span>
    </div>
</label>
<label>
    <span>Height</span>
    <div class="admin-commerce-measure-input">
        <input type="number" name="height_in" min="0.01" max="9999" step="0.01" inputmode="decimal" value="<?= moderation_e((string) ($package['height_in'] ?? '')) ?>">
        <span>in</span>
    </div>
</label>
</div>

<label class="admin-commerce-package-notes">
    <span>Internal packing notes</span>
    <textarea name="package_notes" rows="3" maxlength="2000" placeholder="Example: Include sticker pack. Fold bandanna flat."><?= moderation_e((string) ($package['internal_notes'] ?? '')) ?></textarea>
</label>

<div class="admin-user-form-actions">
    <button class="admin-button" type="submit">Save package</button>
</div>
</form>

<?php
$shippingConfigured = llama_shipping_easypost_configured();
$shippingRates = admin_fulfillment_rate_rows($db, (int) $fulfillment['id']);
$shippingLabel = admin_fulfillment_label($db, (int) $fulfillment['id']);
?>

<div class="admin-commerce-label-box">
<?php if ($shippingLabel): ?>
<div class="admin-commerce-label-result">
    <div>
        <i aria-hidden="true"><?= llama_icon('circle-check') ?></i>
        <div>
            <strong>Shipping label ready</strong>
            <span>
                <?= moderation_e((string) $shippingLabel['carrier']) ?>
                <?= moderation_e((string) $shippingLabel['service']) ?>
                | <?= moderation_e(admin_shop_money((int) $shippingLabel['postage_cents'], strtolower((string) $shippingLabel['currency']))) ?>
            </span>
        </div>
    </div>
    <div class="admin-commerce-label-actions">
        <a class="admin-button" href="<?= moderation_e((string) $shippingLabel['label_url']) ?>" target="_blank" rel="noopener">Open label</a>
        <?php if (!empty($shippingLabel['tracking_url'])): ?>
        <a class="admin-button" href="<?= moderation_e((string) $shippingLabel['tracking_url']) ?>" target="_blank" rel="noopener">Track package</a>
        <?php endif; ?>
    </div>
</div>
<?php elseif (!$shippingConfigured): ?>
<div>
    <i aria-hidden="true"><?= llama_icon('plug') ?></i>
    <div>
        <strong>Connect EasyPost</strong>
        <span>Add the EasyPost API key and Llama Scout Fulfillment origin address to the private shipping configuration.</span>
    </div>
</div>
<button class="admin-button" type="button" disabled>Shipping not configured</button>
<?php else: ?>
<div class="admin-commerce-label-heading">
    <div>
        <i aria-hidden="true"><?= llama_icon('tag') ?></i>
        <div>
            <strong>Create shipping label</strong>
            <span>Get live carrier rates, choose one, then purchase the label.</span>
        </div>
    </div>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
        <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
        <input type="hidden" name="fulfillment_id" value="<?= (int) $fulfillment['id'] ?>">
        <input type="hidden" name="shop_admin_action" value="quote-shipping-rates">
        <button class="admin-button" type="submit"><?= $shippingRates ? 'Refresh rates' : 'Get shipping rates' ?></button>
    </form>
</div>

<?php if ($shippingRates): ?>
<div class="admin-commerce-rate-list">
<?php foreach ($shippingRates as $rate): ?>
<form class="admin-commerce-rate-row" method="post">
<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
<input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
<input type="hidden" name="fulfillment_id" value="<?= (int) $fulfillment['id'] ?>">
<input type="hidden" name="rate_id" value="<?= (int) $rate['id'] ?>">
<input type="hidden" name="shop_admin_action" value="buy-shipping-label">
<div>
    <strong><?= moderation_e((string) $rate['carrier']) ?> <?= moderation_e((string) $rate['service']) ?></strong>
    <span>
        <?php if (!empty($rate['delivery_days'])): ?>
            Estimated <?= (int) $rate['delivery_days'] ?> day<?= (int) $rate['delivery_days'] === 1 ? '' : 's' ?>
        <?php elseif (!empty($rate['delivery_date'])): ?>
            Estimated <?= moderation_e((string) $rate['delivery_date']) ?>
        <?php else: ?>
            Delivery estimate unavailable
        <?php endif; ?>
    </span>
</div>
<strong><?= moderation_e(admin_shop_money((int) $rate['rate_cents'], strtolower((string) $rate['currency']))) ?></strong>
<button class="admin-button" type="submit">Buy label</button>
</form>
<?php endforeach; ?>
</div>
<?php endif; ?>
<?php endif; ?>
</div>
</section>
<?php endif; ?>

<section class="admin-panel">
<header class="admin-panel-header">
    <div><p>History</p><h2>Fulfillment Timeline</h2></div>
</header>

<dl class="admin-commerce-fulfillment-timeline">
<div>
    <dt>Created</dt>
    <dd><?= moderation_e(admin_fulfillment_format_timestamp($fulfillment['created_at'] ?? '')) ?></dd>
</div>
<div>
    <dt>Submitted / processing</dt>
    <dd><?= moderation_e(admin_fulfillment_format_timestamp($fulfillment['submitted_at'] ?? '')) ?></dd>
</div>
<div>
    <dt>Shipped</dt>
    <dd><?= moderation_e(admin_fulfillment_format_timestamp($fulfillment['shipped_at'] ?? '')) ?></dd>
</div>
<div>
    <dt>Delivered</dt>
    <dd><?= moderation_e(admin_fulfillment_format_timestamp($fulfillment['delivered_at'] ?? '')) ?></dd>
</div>
</dl>
</section>

<?php endforeach; ?>
<?php endif; ?>
</div>


<aside class="admin-user-detail-side">

<section class="admin-panel">

<header class="admin-panel-header">
    <div>
        <p>Status</p>
        <h2>Order State</h2>
    </div>
</header>

<div class="admin-user-action-box">

    <p>
        <strong>Current order status:</strong>
        <span class="admin-status-pill">
            <?= moderation_e(
                ucwords(
                    str_replace(
                        '_',
                        ' ',
                        (string) $order['order_status']
                    )
                )
            ) ?>
        </span>
    </p>

    <p>
        Normal order status is controlled automatically by
        Stripe and fulfillment activity. It should not be
        manually changed to Paid, Processing, Submitted,
        Shipped, Delivered, Cancelled, or Refunded.
    </p>

</div>


<?php if (
    (string) $order['payment_status'] === 'paid'
): ?>

<div class="admin-user-action-box">

    <strong>Customer payment</strong>

    <?php if ($hasReturns && shop_item_refund_table_exists($db) && function_exists('shop_return_shipped_quantities')): ?>
        <div class="admin-user-form-actions">
            <a class="admin-button" href="/item-refund.php?id=<?= (int) $orderId ?>">Refund returned items</a>
        </div>
        <?php
        $itemRefundCents = 0;
        foreach (shop_item_refund_rows($db, $orderId) as $itemRefund) {
            if ($itemRefund['status'] === 'succeeded') {
                $itemRefundCents += (int) $itemRefund['amount_cents'];
            }
        }
        ?>
        <?php if ($itemRefundCents > 0): ?>
            <p>Item refunds completed: <strong><?= moderation_e(admin_shop_money($itemRefundCents, (string) $order['currency'])) ?></strong></p>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($refundBlocker === null): ?>

        <p>
            This customer has paid for the order and no active
            fulfillment blocker remains. A full Stripe refund can
            now be issued.
        </p>

        <div class="admin-user-form-actions">
            <a
                class="admin-button"
                href="/refund-order.php?id=<?= (int) $orderId ?>"
            >
                <i aria-hidden="true">
                    <?= llama_icon('credit-card-refund') ?>
                </i>
                Refund customer
            </a>
        </div>

    <?php elseif ($hasShippedOrDeliveredFulfillment): ?>

        <p>
            The customer is still paid, but merchandise has already
            shipped. Record the merchandise as physically returned
            before issuing the full refund.
        </p>

        <p>
            <strong>Refund blocked:</strong>
            <?= moderation_e($refundBlocker) ?>
        </p>

        <?php if ($hasReturnableItems): ?>
        <div class="admin-user-form-actions">
            <a
                class="admin-button"
                href="/return-order.php?id=<?= (int) $orderId ?>"
            >
                <i aria-hidden="true">
                    <?= llama_icon('arrow-back-up') ?>
                </i>
                Receive return
            </a>
        </div>
        <?php else: ?>
        <p>No shipped item quantities remain eligible for return.</p>
        <?php endif; ?>

    <?php else: ?>

        <p>
            The customer is still paid, but fulfillment has not been
            safely stopped yet. Cancel or resolve the fulfillment
            first. Once fulfillment is cancelled, the refund button
            will become available here.
        </p>

        <p>
            <strong>Refund blocked:</strong>
            <?= moderation_e($refundBlocker) ?>
        </p>

        <div class="admin-user-form-actions">
            <a
                class="admin-button"
                href="#fulfillment"
            >
                Review fulfillment
            </a>
        </div>

    <?php endif; ?>

</div>

<?php elseif (
    (string) $order['payment_status'] === 'refunded'
): ?>

<div class="admin-user-action-box">

    <strong>Refund complete</strong>

    <p>
        Stripe has refunded this customer.
        The order state is financially final.
    </p>

</div>

<?php endif; ?>


<?php if (
    !in_array(
        (string) $order['order_status'],
        [
            'refunded',
            'cancelled',
            'canceled',
        ],
        true
    )
): ?>

<form
    class="admin-user-action-box"
    method="post"
>

<input
    type="hidden"
    name="csrf_token"
    value="<?= moderation_e(
        moderation_csrf_token()
    ) ?>"
>

<input
    type="hidden"
    name="order_id"
    value="<?= (int) $orderId ?>"
>

<input
    type="hidden"
    name="shop_admin_action"
    value="order-status"
>

<input
    type="hidden"
    name="order_status"
    value="problem"
>

<strong>Manual exception</strong>

<p>
    Use Problem only when this order needs manual review
    and normal fulfillment should stop.
</p>

<button
    class="admin-button"
    type="submit"
>
    <i aria-hidden="true">
        <?= llama_icon('alert-triangle') ?>
    </i>
    Move order to Problem
</button>

</form>

<?php endif; ?>

</section>


<section class="admin-panel">
<header class="admin-panel-header">
    <div><p>Payment</p><h2>Totals</h2></div>
</header>
<dl class="admin-user-definition-list">
<div><dt>Subtotal</dt><dd><?= moderation_e(admin_shop_money((int) $order['subtotal_cents'])) ?></dd></div>
<div><dt>Discount</dt><dd>-<?= moderation_e(admin_shop_money((int) $order['discount_cents'])) ?></dd></div>
<div><dt><?= $refundDisplay['cancellation'] ? 'Original shipping' : 'Shipping' ?></dt><dd><?= moderation_e(admin_shop_money((int) $order['shipping_cents'])) ?></dd></div>
<div><dt>Tax</dt><dd><?= moderation_e(admin_shop_money((int) $order['tax_cents'])) ?></dd></div>
<div><dt>Original total</dt><dd><?= moderation_e(admin_shop_money((int) $order['total_cents'], (string) $order['currency'])) ?></dd></div>
<?php if ($refundDisplay['refund_cents'] > 0): ?>
<?php if ($refundDisplay['cancellation']): ?>
<div><dt>Merchandise cancellation refund</dt><dd>-<?= moderation_e(admin_shop_money((int) $refundDisplay['cancellation']['item_cents'], (string) $order['currency'])) ?></dd></div>
<div><dt>Shipping credit</dt><dd>-<?= moderation_e(admin_shop_money((int) $refundDisplay['cancellation']['shipping_cents'], (string) $order['currency'])) ?></dd></div>
<?php endif; ?>
<div><dt><?= $refundDisplay['cancellation'] ? 'Total refunded' : 'Refunded' ?></dt><dd>-<?= moderation_e(admin_shop_money($refundDisplay['refund_cents'], (string) $order['currency'])) ?></dd></div>
<div><dt>Net paid</dt><dd><?= moderation_e(admin_shop_money($refundDisplay['net_cents'], (string) $order['currency'])) ?></dd></div>
<?php endif; ?>
<div><dt>Payment status</dt><dd><?= moderation_e(ucwords(str_replace('_', ' ', $refundDisplay['payment_status']))) ?></dd></div>
</dl>
</section>


<section class="admin-panel">
<header class="admin-panel-header">
    <div><p>Customer</p><h2>Shipping Details</h2></div>
</header>
<dl class="admin-user-definition-list">
<div><dt>Name</dt><dd><?= moderation_e((string) ($order['shipping_name'] ?: $order['display_name'] ?: 'Not supplied')) ?></dd></div>
<div><dt>Email</dt><dd><?= moderation_e((string) ($order['customer_email'] ?: 'Not supplied')) ?></dd></div>
<div><dt>Phone</dt><dd><?= moderation_e((string) ($order['shipping_phone'] ?: 'Not supplied')) ?></dd></div>
<div>
    <dt>Ship to</dt>
    <dd>
        <?php if ($shippingAddress): ?>
            <?php if (!empty($shippingAddress['line1'])): ?><?= moderation_e((string) $shippingAddress['line1']) ?><br><?php endif; ?>
            <?php if (!empty($shippingAddress['line2'])): ?><?= moderation_e((string) $shippingAddress['line2']) ?><br><?php endif; ?>
            <?php
            $locality = array_filter([
                trim((string) ($shippingAddress['city'] ?? '')),
                trim((string) ($shippingAddress['state'] ?? '')),
                trim((string) ($shippingAddress['postal_code'] ?? '')),
            ], static fn(string $part): bool => $part !== '');
            ?>
            <?php if ($locality): ?><?= moderation_e(implode(' ', $locality)) ?><br><?php endif; ?>
            <?php if (!empty($shippingAddress['country'])): ?><?= moderation_e((string) $shippingAddress['country']) ?><?php endif; ?>
        <?php else: ?>
            Not supplied
        <?php endif; ?>
    </dd>
</div>
</dl>
</section>

<?php if ((int) ($order['shipping_needs_review'] ?? 0) === 1): ?>
<section class="admin-panel admin-danger-panel">
<header class="admin-panel-header">
    <div><p>Shipping Review</p><h2>Needs Attention</h2></div>
</header>
<div class="admin-user-action-box">
    <p><?= moderation_e((string) ($order['shipping_review_reason'] ?: 'Shipping quote requires manual review.')) ?></p>
</div>
</section>
<?php endif; ?>

</aside>
</div>

<?php require __DIR__ . '/_footer.php'; ?>
