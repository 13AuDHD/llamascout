<?php
declare(strict_types=1);

/** Purchase identity comes from the immutable Checkout Session, not today's API key. */
function shop_reporting_order_mode(?string $session): string
{
    if (str_starts_with((string) $session,'cs_live_')) return 'live';
    if (str_starts_with((string) $session,'cs_test_')) return 'test';
    return 'unknown';
}

function shop_reporting_live_condition(): string
{
    // All reporting queries use the o alias for the original shop order.
    return "LEFT(BINARY o.stripe_checkout_session_id,8) = 'cs_live_'";
}

/** Each ledger describes distinct Stripe refunds. Join back to original order mode. */
function shop_reporting_refund_rows(PDO $db, string $start, string $end): array
{
    $rows = [];
    foreach (['shop_refunds'=>'requested_at','shop_item_refunds'=>'created_at','shop_precancellations'=>'created_at'] as $table=>$date) {
        $exists = $db->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=? LIMIT 1");
        $exists->execute([$table]);
        if (!$exists->fetchColumn()) continue;
        $query = $db->prepare("SELECT r.amount_cents,r.$date AS requested_at
            FROM $table r JOIN shop_orders o ON o.id=r.order_id
            WHERE r.status='succeeded' AND " . shop_reporting_live_condition() . " AND r.$date >= ? AND r.$date < ?");
        $query->execute([$start,$end]);
        array_push($rows,...$query->fetchAll(PDO::FETCH_ASSOC));
    }
    return $rows;
}

function shop_reporting_live_invoice(object $invoice): bool
{
    return ($invoice->livemode ?? null) === true;
}
