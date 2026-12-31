<?php
declare(strict_types=1);

/** Reporting classification is deliberately independent of auth and membership access. */
function llama_test_account_flag_available(PDO $db): bool
{
    static $cache = null;
    $cache ??= new WeakMap();
    if (!isset($cache[$db])) {
        $stmt = $db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='is_test_account'");
        $cache[$db] = (int) $stmt->fetchColumn() === 1;
    }
    return $cache[$db];
}

function llama_reporting_user_condition(PDO $db, string $alias = ''): string
{
    if (!in_array($alias,['','u','users'],true)) throw new InvalidArgumentException('Invalid reporting user alias.');
    return llama_test_account_flag_available($db)
        ? ($alias !== '' ? $alias . '.' : '') . 'is_test_account = 0'
        : '1=1';
}

/** Unknown legacy subscriptions are not verified live memberships. */
function llama_subscription_mode_flag_available(PDO $db): bool
{
    static $cache = null;
    $cache ??= new WeakMap();
    if (!isset($cache[$db])) {
        $stmt = $db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='stripe_subscription_livemode'");
        $cache[$db] = (int) $stmt->fetchColumn() === 1;
    }
    return $cache[$db];
}

function llama_reporting_live_membership_condition(PDO $db): string
{
    return llama_subscription_mode_flag_available($db) ? 'stripe_subscription_livemode = 1' : '1=0';
}
