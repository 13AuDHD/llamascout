<?php

declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/public-shop.php';
require_once __DIR__ . '/app/shop-cart.php';
require_once __DIR__ . '/app/shop-checkout.php';

$db = db();
$config = llama_config();
$siteUrl = rtrim((string) ($config['app']['url'] ?? 'https://llamascout.com'), '/');

$items = shop_cart_detailed_items($db);
if (!$items) {
    header('Location: /cart.php', true, 303);
    exit;
}

$subtotal = shop_cart_subtotal($items);
$account = shop_checkout_current_account($db);
$checkoutError = '';
$clientSecret = '';
$publishableKey = '';
$order = null;
$needsShipping = shop_checkout_requires_shipping($items);
if ($needsShipping && empty($_SESSION['shop_pod_quote_csrf'])) {
    $_SESSION['shop_pod_quote_csrf'] = bin2hex(random_bytes(32));
}

try {
    shop_checkout_ensure_storage($db);
    $publishableKey = shop_checkout_publishable_key();

    $existingOrderId = (int) ($_SESSION['shop_checkout_order_id'] ?? 0);
    if ($existingOrderId > 0) {
        $existingOrder = shop_checkout_order($db, $existingOrderId);
        if (!$existingOrder) {
            unset($_SESSION['shop_checkout_order_id']);
        } else {
            $sameAccount = (int) ($existingOrder['user_id'] ?? 0) === (int) ($account['id'] ?? 0);
            $sessionId = trim((string) ($existingOrder['stripe_checkout_session_id'] ?? ''));
            $localPaid = (string) ($existingOrder['payment_status'] ?? '') === 'paid';

            if ($sessionId !== '') {
                // Retrieval failures must fail closed, not create a second payable session.
                $sessions = llama_stripe_client()->checkout->sessions;
                $existingSession = $sessions->retrieve($sessionId, []);
                if ((string) ($existingSession->id ?? '') !== $sessionId
                    || (int) ($existingSession->metadata->llama_order_id ?? 0) !== $existingOrderId
                    || (string) ($existingSession->metadata->llama_checkout_type ?? '') !== 'shop') {
                    throw new RuntimeException('The previous checkout could not be verified.');
                }

                $canReuse = $sameAccount
                    && (string) ($existingOrder['payment_status'] ?? '') === 'pending'
                    && (string) ($existingOrder['order_status'] ?? '') === 'pending'
                    && strtotime((string) ($existingOrder['checkout_expires_at'] ?? '')) > time()
                    && shop_checkout_cart_matches_order($items, shop_checkout_order_items($db, $existingOrderId))
                    && (!$needsShipping || (
                        (string)($existingSession->metadata->llama_shipping_quote_required ?? '') === '1'
                        && shop_pod_shipping_snapshot_matches($items,shop_checkout_order_items($db,$existingOrderId))
                    ))
                    && ($needsShipping || (string)($existingSession->metadata->llama_shipping_quote_required ?? '') !== '1');

                $action = $localPaid ? 'confirm' : shop_checkout_existing_session_action($existingSession, $canReuse);
                if ($action === 'expire') {
                    // Stripe may reject expiration if a payment completed concurrently.
                    // On any uncertainty, leave the order/reservations alone and let the next request recheck.
                    $existingSession = $sessions->expire($sessionId, []);
                    $action = shop_checkout_existing_session_action($existingSession, false);
                }

                if ($action === 'confirm'
                    && (string) ($existingOrder['payment_status'] ?? '') === 'failed'
                    && (string) ($existingSession->status ?? '') === 'complete'
                    && (string) ($existingSession->payment_status ?? '') === 'unpaid') {
                    // A terminal async-payment-failed webhook permits another attempt.
                    unset($_SESSION['shop_checkout_order_id']);
                } elseif ($action === 'reuse') {
                    $order = $existingOrder;
                    $clientSecret = (string) $existingSession->client_secret;
                } elseif ($action === 'confirm') {
                    if (!$sameAccount) {
                        throw new RuntimeException('The previous checkout belongs to a different account.');
                    }
                    // Let the confirmation/webhook flow settle the previous payment.
                    header('Location: /checkout-complete.php?session_id=' . rawurlencode($sessionId), true, 303);
                    exit;
                } elseif ($action === 'cancel') {
                    shop_checkout_cancel_pending_order($db, $existingOrderId);
                    unset($_SESSION['shop_checkout_order_id']);
                } else {
                    throw new RuntimeException('The previous checkout is still being verified. Please retry shortly.');
                }
            } elseif ($localPaid) {
                throw new RuntimeException('The previous paid checkout could not be verified.');
            } else {
                shop_checkout_cancel_pending_order($db, $existingOrderId);
                unset($_SESSION['shop_checkout_order_id']);
            }
        }
    }

    if (!$order || $clientSecret === '') {
        $expiresAt = time() + 1800;
        $order = shop_checkout_create_pending_order($db, $items, $account, $expiresAt);

        try {
            $session = shop_checkout_create_stripe_session(
                $db,
                $order,
                $items,
                $account,
                $siteUrl . '/checkout-complete.php?session_id={CHECKOUT_SESSION_ID}',
                $expiresAt
            );
            $clientSecret = (string) $session->client_secret;
            $_SESSION['shop_checkout_order_id'] = (int) $order['id'];
        } catch (Throwable $exception) {
            shop_checkout_cancel_pending_order($db, (int) $order['id']);
            unset($_SESSION['shop_checkout_order_id']);
            throw $exception;
        }
    }
} catch (Throwable $exception) {
    http_response_code(500);
    if (function_exists('llama_log_caught_exception')) {
        $reference = llama_log_caught_exception(
            $exception,
            'shop.checkout_start',
            [
                'user_id' => $account ? (int) $account['id'] : null,
                'cart_count' => shop_cart_count(),
            ]
        );
        $checkoutError = function_exists('llama_error_message_with_reference')
            ? llama_error_message_with_reference('Secure Shop checkout could not start.', $reference)
            : 'Secure Shop checkout could not start. Error reference: ' . $reference;
    } else {
        error_log('Llama Scout Shop checkout: ' . $exception->getMessage());
        $checkoutError = 'Secure Shop checkout could not start.';
    }
}

$pageTitle = 'Checkout | Llama Scout Shop';
$pageDescription = 'Securely complete your Llama Scout Shop order.';
$canonicalUrl = $siteUrl . '/checkout.php';

require __DIR__ . '/partials/header.php';
?>

<section
    class="shop-page shop-checkout-page"
    id="shop-checkout"
    data-stripe-publishable-key="<?= htmlspecialchars($publishableKey, ENT_QUOTES, 'UTF-8') ?>"
    data-checkout-client-secret="<?= htmlspecialchars($clientSecret, ENT_QUOTES, 'UTF-8') ?>"
    data-pod-shipping="<?= $needsShipping ? '1' : '0' ?>"
    data-quote-csrf="<?= htmlspecialchars((string)($_SESSION['shop_pod_quote_csrf']??''),ENT_QUOTES,'UTF-8') ?>"
>

<header class="shop-checkout-heading">
    <a class="shop-back-link" href="/cart.php">
        <i aria-hidden="true"><?= llama_icon('arrow-left') ?></i>
        Return to cart
    </a>

    <p class="eyebrow">Secure checkout</p>
    <h1>Complete your order.</h1>
</header>

<?php if ($checkoutError !== ''): ?>
<section class="shop-checkout-error" role="alert">
    <i aria-hidden="true"><?= llama_icon('alert-triangle') ?></i>
    <div>
        <h2>Checkout could not start.</h2>
        <p><?= htmlspecialchars($checkoutError, ENT_QUOTES, 'UTF-8') ?></p>
        <a class="shop-primary-button" href="/cart.php">Return to cart</a>
    </div>
</section>
<?php else: ?>

<div class="shop-checkout-layout">
    <aside class="shop-checkout-summary">
        <p class="eyebrow">Order summary</p>
        <h2><?= htmlspecialchars((string) ($order['order_number'] ?? ''), ENT_QUOTES, 'UTF-8') ?></h2>

        <div class="shop-checkout-items">
            <?php foreach ($items as $item): ?>
            <article class="shop-checkout-item">
                <?php
                $image = public_shop_image_url((string) ($item['image_url'] ?? ''), $siteUrl);
                ?>
                <div class="shop-checkout-item-image">
                    <?php if ($image !== ''): ?>
                    <img src="<?= htmlspecialchars($image, ENT_QUOTES, 'UTF-8') ?>" alt="">
                    <?php else: ?>
                    <i aria-hidden="true"><?= llama_icon('photo') ?></i>
                    <?php endif; ?>
                </div>
                <div class="shop-checkout-item-copy">
                    <strong><?= htmlspecialchars((string) ($item['product_name'] ?? 'Shop item'), ENT_QUOTES, 'UTF-8') ?></strong>
                    <?php if (trim((string) ($item['name'] ?? '')) !== ''): ?>
                    <span><?= htmlspecialchars((string) $item['name'], ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>
                    <small>Qty <?= (int) ($item['quantity'] ?? 1) ?></small>
                </div>
                <strong class="shop-checkout-item-price">
                    <?= htmlspecialchars(
                        public_shop_money(
                            (int) ($item['line_total_cents'] ?? 0),
                            (string) ($item['currency'] ?? 'usd')
                        ),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </strong>
            </article>
            <?php endforeach; ?>
        </div>

        <div class="shop-checkout-total-row">
            <span>Items subtotal</span>
            <strong><?= htmlspecialchars(public_shop_money($subtotal), ENT_QUOTES, 'UTF-8') ?></strong>
        </div>

        <p class="shop-checkout-summary-note">
            <?= $needsShipping ? 'Shipping is calculated from your items and delivery address before payment.' : 'Applicable tax is finalized inside secure checkout.' ?>
        </p>

        <div class="shop-checkout-secure-note">
            <i aria-hidden="true"><?= llama_icon('lock') ?></i>
            <span>Payment information is handled securely by Stripe.</span>
        </div>
    </aside>

    <section class="shop-checkout-payment">
        <header>
            <p class="eyebrow">Payment</p>
            <h2>Secure payment</h2>
        </header>

        <?php if ($needsShipping): ?>
        <form id="pod-checkout-form" hidden>
            <h3>Contact details</h3>
            <div id="pod-contact"></div>
            <label for="pod-phone">Delivery phone number</label>
            <input id="pod-phone" type="tel" autocomplete="tel" maxlength="35" required placeholder="+1 555 555 5555">
            <h3>Delivery address</h3>
            <div id="pod-address"></div>
            <p id="pod-confirmed-address" hidden></p>
            <button type="button" id="pod-edit-address" class="shop-primary-button" hidden>Edit delivery address</button>
            <button type="button" id="pod-quote" class="shop-primary-button">Calculate shipping</button>
            <p id="pod-shipping-summary" aria-live="polite"></p>
            <h3>Payment details</h3>
            <div id="pod-payment"></div>
            <p id="pod-total" aria-live="polite"></p>
            <p id="pod-error" class="shop-checkout-error" role="alert" hidden></p>
            <button type="submit" id="pod-pay" class="shop-primary-button" disabled>Pay</button>
        </form>
        <?php endif; ?>
        <div id="stripe-shop-checkout" class="stripe-shop-checkout">
            <div id="shop-checkout-loading" class="shop-checkout-loading">
                <i class="llama-icon-spin" aria-hidden="true"><?= llama_icon('loader-2') ?></i>
                <span>Loading secure checkout...</span>
            </div>
        </div>

        <div id="shop-checkout-mount-error" class="shop-checkout-mount-error" hidden>
            Secure checkout could not be displayed. No payment was created.
            Return to your cart and try again.
        </div>
    </section>
</div>

<?php endif; ?>
</section>

<?php if ($checkoutError === ''): ?>
<script src="https://js.stripe.com/<?= $needsShipping ? 'endive' : 'dahlia' ?>/stripe.js"></script>
<script src="/js/shop-checkout.js?v=<?= (int) filemtime(__DIR__ . '/js/shop-checkout.js') ?>" defer></script>
<?php endif; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
