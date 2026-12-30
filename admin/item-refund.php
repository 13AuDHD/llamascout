<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/admin-users.php';
require_once dirname(__DIR__) . '/app/admin-shop.php';
require_once dirname(__DIR__) . '/app/shop-refunds.php';
require_once __DIR__ . '/_dashboard.php';

$admin = moderation_require_admin();
$db = db();
$actorId = (int) ($admin['id'] ?? 0);
$orderId = (int) ($_GET['id'] ?? $_POST['order_id'] ?? 0);
$order = $orderId > 0 ? admin_shop_order($db, $orderId) : null;
if (!$order) {
    header('Location: /orders.php', true, 303);
    exit;
}

$error = '';
$notice = '';
$quote = null;
$quoteKey = '';
$ready = shop_item_refund_table_exists($db) && function_exists('shop_return_shipped_quantities');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!moderation_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Session token expired. Reload and try again.';
    } elseif (!$ready) {
        $error = 'Install the individual return fix and item refund migration first.';
    } else {
        try {
            $stripe = llama_stripe_client();
            $action = (string) ($_POST['item_refund_action'] ?? '');
            if ($action === 'quote') {
                $quote = shop_item_refund_quote($db, $orderId, (int) ($_POST['order_item_id'] ?? 0), (int) ($_POST['quantity'] ?? 0), $stripe);
                $quoteKey = bin2hex(random_bytes(16));
                $_SESSION['shop_item_refund_quote'][$orderId] = [
                    'key'=>$quoteKey, 'actor'=>$actorId, 'quote'=>$quote, 'expires'=>time()+900,
                ];
            } elseif ($action === 'issue') {
                $state = $_SESSION['shop_item_refund_quote'][$orderId] ?? null;
                $key = (string) ($_POST['quote_key'] ?? '');
                if (!$state || !hash_equals((string) $state['key'], $key)
                    || (int) $state['actor'] !== $actorId || (int) $state['expires'] < time()) {
                    throw new InvalidArgumentException('The refund confirmation expired. Verify a fresh quote.');
                }
                $result = shop_item_refund_issue($db, $orderId, $actorId, $state['quote'], $key, $stripe);
                unset($_SESSION['shop_item_refund_quote'][$orderId]);
                $notice = 'Item refund status: ' . (string) $result['status'] . '.';
            } elseif (in_array($action, ['recheck','retry'], true)) {
                $result = shop_item_refund_recheck($db, $orderId, (string) ($_POST['request_key'] ?? ''), $action === 'retry', $stripe);
                $notice = 'Item refund status: ' . (string) $result['status'] . '.';
            } else {
                throw new InvalidArgumentException('Choose a valid item refund action.');
            }
        } catch (Throwable $exception) {
            $reference = llama_log_caught_exception($exception, 'admin.shop_item_refund', ['order_id'=>$orderId], [InvalidArgumentException::class]);
            $error = $reference === null ? $exception->getMessage()
                : llama_error_message_with_reference('The item refund could not be confirmed. Check the refund history before retrying.', $reference);
        }
    }
}
$order = admin_shop_order($db, $orderId);
$items = admin_shop_order_items($db, $orderId);
$rows = shop_item_refund_rows($db, $orderId);
$refundedByItem = [];
$pending = false;
foreach ($rows as $row) {
    if (shop_item_refund_active((string) $row['status'])) {
        $id = (int) $row['order_item_id'];
        $refundedByItem[$id] = ($refundedByItem[$id] ?? 0) + (int) $row['quantity'];
        if ($row['status'] !== 'succeeded') {
            $pending = true;
        }
    }
}
$shipped = $ready ? shop_return_shipped_quantities($db, $orderId) : [];
$eligible = [];
foreach ($items as $item) {
    $id = (int) $item['id'];
    $received = min((int) $item['quantity'], (int) ($shipped[$id] ?? 0), shop_return_received_quantity($db, $id));
    $remaining = max(0, $received - (int) ($refundedByItem[$id] ?? 0));
    if ($remaining > 0) {
        $eligible[$id] = $remaining;
    }
}
$stats = admin_dashboard_stats($db);
$adminNavCounts = ['new_places'=>$stats['new_places'], 'updates'=>$stats['updates'], 'reports'=>$stats['reports'], 'orders'=>$stats['orders'], 'scout_reviews'=>$stats['scout_reviews']];
$adminPageTitle = 'Item refunds ' . (string) $order['order_number'];
$adminPageEyebrow = 'Commerce';
$adminActiveNav = 'orders';
$adminPageActions = '<a class="admin-button" href="/order.php?id=' . $orderId . '">Back to order</a>';
require __DIR__ . '/_header.php';
?>
<?php if ($notice !== ''): ?><div class="admin-user-notice is-success"><?= moderation_e($notice) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="admin-user-notice is-error"><?= moderation_e($error) ?></div><?php endif; ?>

<section class="admin-panel">
<header class="admin-panel-header"><div><p>Stripe item refunds</p><h2>Refund returned merchandise</h2></div></header>
<div class="admin-user-action-box"><p>Refund an individual item that has physically returned. The exact original Stripe line total includes allocated item tax and discounts. Shipping is not refunded here. Recording the physical return already restored eligible sellable inventory, so issuing this refund will not restock it again.</p></div>
<?php if (!$ready): ?>
<div class="admin-empty-state">Item refund ledger migration and per-item return eligibility must be installed first.</div>
<?php elseif ($quote): ?>
<div class="admin-user-action-box">
<strong><?= moderation_e((string) $quote['product_name']) ?></strong>
<p>Quantity: <?= (int) $quote['quantity'] ?>. Refund to original payment method: <strong><?= moderation_e(admin_shop_money((int) $quote['amount_cents'], (string) $quote['currency'])) ?></strong></p>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
<input type="hidden" name="order_id" value="<?= $orderId ?>">
<input type="hidden" name="item_refund_action" value="issue">
<input type="hidden" name="quote_key" value="<?= moderation_e($quoteKey) ?>">
<button type="submit" class="admin-button">Confirm item refund</button>
<a href="/item-refund.php?id=<?= $orderId ?>">Cancel</a>
</form>
</div>
<?php elseif (!$pending && $eligible && (string) $order['payment_status'] === 'paid'): ?>
<?php foreach ($items as $item): $itemId = (int) $item['id']; if (!isset($eligible[$itemId])) continue; ?>
<form method="post" class="admin-user-action-box">
<strong><?= moderation_e((string) $item['product_name']) ?> <?= moderation_e((string) ($item['variant_name'] ?? '')) ?></strong>
<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
<input type="hidden" name="order_id" value="<?= $orderId ?>">
<input type="hidden" name="item_refund_action" value="quote">
<input type="hidden" name="order_item_id" value="<?= $itemId ?>">
<label><span>Returned units to refund (<?= $eligible[$itemId] ?> remaining)</span><input type="number" name="quantity" min="1" max="<?= $eligible[$itemId] ?>" step="1" value="1" required></label>
<button type="submit" class="admin-button">Verify refund amount</button>
</form>
<?php endforeach; ?>
<?php elseif ($pending): ?>
<div class="admin-empty-state">A refund is awaiting confirmation. Recheck or safely retry it below before issuing another.</div>
<?php else: ?>
<div class="admin-empty-state">No received item quantities are available to refund. <a href="/return-order.php?id=<?= $orderId ?>">Receive a return</a>.</div>
<?php endif; ?>
</section>

<section class="admin-panel">
<header class="admin-panel-header"><div><p>History</p><h2>Item refunds</h2></div></header>
<?php if (!$rows): ?><div class="admin-empty-state">No item refunds recorded.</div><?php endif; ?>
<?php foreach ($rows as $row): $name='Order item #' . (int) $row['order_item_id']; foreach ($items as $i) { if ((int) $i['id'] === (int) $row['order_item_id']) { $name=(string) $i['product_name']; break; } } ?>
<div class="admin-user-action-box">
<strong><?= moderation_e($name) ?></strong>
<p>Quantity <?= (int) $row['quantity'] ?> · <?= moderation_e(admin_shop_money((int) $row['amount_cents'], (string) $row['currency'])) ?> · <?= moderation_e((string) $row['status']) ?></p>
<?php if (!empty($row['stripe_refund_id'])): ?><p>Stripe reference: <?= moderation_e((string) $row['stripe_refund_id']) ?></p><?php endif; ?>
<?php if (in_array($row['status'], ['requesting','pending','requires_action'], true)): ?>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>">
<input type="hidden" name="order_id" value="<?= $orderId ?>">
<input type="hidden" name="request_key" value="<?= moderation_e((string) $row['request_key']) ?>">
<button class="admin-button" type="submit" name="item_refund_action" value="recheck">Recheck Stripe</button>
<?php if ($row['status'] === 'requesting' && empty($row['stripe_refund_id'])): ?><button class="admin-button" type="submit" name="item_refund_action" value="retry">Retry this same refund</button><?php endif; ?>
</form>
<?php endif; ?>
</div>
<?php endforeach; ?>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
