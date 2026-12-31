<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/stripe.php';

$end = 1830212928;
$cases = [
    [(object) ['status' => 'active', 'cancel_at_period_end' => false, 'cancel_at' => null], false, null, ['cancel_at_period_end' => false]],
    [(object) ['status' => 'active', 'cancel_at_period_end' => true, 'cancel_at' => null], true, null, ['cancel_at_period_end' => false]],
    [(object) ['status' => 'active', 'cancel_at_period_end' => false, 'cancel_at' => $end], true, gmdate('Y-m-d H:i:s', $end), ['cancel_at' => '']],
    [(object) ['status' => 'active', 'cancel_at_period_end' => true, 'cancel_at' => $end], true, gmdate('Y-m-d H:i:s', $end), ['cancel_at_period_end' => false]],
    [(object) ['status' => 'active', 'cancel_at_period_end' => false, 'cancel_at' => 0], false, null, ['cancel_at_period_end' => false]],
];
foreach ($cases as $i => [$sub, $scheduled, $date, $params]) {
    if (llama_subscription_cancel_at_period_end($sub) !== $scheduled
        || llama_subscription_scheduled_cancel_at($sub) !== $date
        || llama_subscription_reactivation_params($sub) !== $params) {
        throw new RuntimeException('Cancellation case ' . $i . ' failed.');
    }
}
echo "Subscription cancellation checks passed.\n";
