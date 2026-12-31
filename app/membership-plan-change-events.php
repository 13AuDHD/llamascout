<?php
declare(strict_types=1);
function llama_membership_plan_change_storage_ready(PDO $db): bool {
    return (int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'membership_plan_change_events'")->fetchColumn() === 1;
}
function llama_membership_plan_change_detect(array $previous, string $subscriptionId, ?string $interval, string $status): bool {
    $before = (string) ($previous['membership_interval'] ?? '');
    return $subscriptionId !== '' && (string) ($previous['stripe_subscription_id'] ?? '') === $subscriptionId
        && in_array($before, ['monthly','annual'], true) && in_array($interval, ['monthly','annual'], true)
        && $before !== $interval && in_array($previous['membership_status'] ?? '', ['active','trialing','past_due'], true)
        && in_array($status, ['active','trialing','past_due'], true);
}
