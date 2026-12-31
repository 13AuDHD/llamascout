<?php
declare(strict_types=1);

function shop_precancel_shipping_refund(int $originalShipping, int $remainingShipping): int
{
    if ($originalShipping < 0 || $remainingShipping < 0) throw new InvalidArgumentException('Invalid shipping amount.');
    // Never require a new payment if the supplier rate has increased.
    return max(0, $originalShipping - $remainingShipping);
}

/** Original line quantities remain immutable. Return a quote-only remaining cart. */
function shop_precancel_remaining_items(array $items, array $selected): array
{
    $remaining = [];
    $known = [];
    foreach ($items as $item) {
        $id = (int) $item['id'];
        $ordered = (int) $item['quantity'];
        $cancel = (int) ($selected[$id] ?? 0);
        if ($ordered < 1 || $cancel < 0 || $cancel > $ordered || ($cancel > 0 && empty($item['requires_shipping']))) {
            throw new InvalidArgumentException('A cancellation quantity is invalid.');
        }
        if ($cancel > 0) $known[$id] = true;
        if ($ordered > $cancel) {
            $item['quantity'] = $ordered - $cancel;
            $remaining[] = $item;
        }
    }
    if (!$known || count($known) !== count($selected)) throw new InvalidArgumentException('Choose valid cancellation quantities.');
    return $remaining;
}

