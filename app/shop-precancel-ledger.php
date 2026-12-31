<?php
declare(strict_types=1);

function shop_precancel_available(PDO $db): bool
{
    $stmt = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'shop_precancellations'");
    return (int) $stmt->fetchColumn() === 1;
}

function shop_precancel_record(PDO $db, int $orderId, bool $lock = false): ?array
{
    if (!shop_precancel_available($db)) return null;
    $stmt = $db->prepare('SELECT * FROM shop_precancellations WHERE order_id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$orderId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function shop_precancel_active(?array $row): bool
{
    return $row !== null && !in_array($row['status'], ['failed','canceled','cancelled'], true);
}

/** Confirmed cancellation only. Retain the original purchase quantities. */
function shop_precancel_confirmed_items(?array $row): array
{
    if (($row['status'] ?? '') !== 'succeeded') return [];
    $quote = json_decode((string) $row['quote_json'], true, 512, JSON_THROW_ON_ERROR);
    return $quote['lines'];
}

/** One original provider shipment, all physical untracked POD items, each linked exactly once.
 * Reject legacy ambiguous routing, rather than risk refunding a line the provider will still ship.
 */
function shop_precancel_fulfillment_plan(array $items, array $fulfillments, array $links, array $selected): array
{
    if (count($fulfillments) !== 1 || !shop_order_request_can_cancel(['payment_status'=>'paid','order_status'=>'paid'], $fulfillments)) {
        throw new InvalidArgumentException('Only one unsubmitted POD fulfillment is eligible for automatic partial cancellation.');
    }
    $f = $fulfillments[0];
    $id = (int) $f['id'];
    $byId = [];
    foreach ($links as $link) {
        $itemId = (int) $link['order_item_id'];
        if ((int) $link['fulfillment_id'] !== $id || isset($byId[$itemId])) {
            throw new InvalidArgumentException('Original fulfillment routing could not be verified.');
        }
        $byId[$itemId] = (int) $link['quantity'];
    }
    $remaining = [];
    foreach ($items as $item) {
        $itemId = (int) $item['id'];
        $qty = (int) $item['quantity'];
        $cancel = (int) ($selected[$itemId] ?? 0);
        if (empty($item['requires_shipping']) || ($item['fulfillment_provider'] ?? '') !== $f['fulfillment_provider']
            || shop_return_item_tracks_inventory($item) || $qty < 1 || ($byId[$itemId] ?? -1) !== $qty
            || $cancel < 0 || $cancel > $qty) {
            throw new InvalidArgumentException('Original items, inventory or fulfillment quantities need manual review.');
        }
        $remaining[$itemId] = $qty - $cancel;
    }
    if (count($byId) !== count($remaining) || array_diff_key($selected, $remaining) || !array_sum($remaining) || !array_sum($selected)) {
        throw new InvalidArgumentException('Only a verified partial cancellation can use this workflow.');
    }
    return ['fulfillment_id'=>$id,'remaining'=>$remaining];
}
