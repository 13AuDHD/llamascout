<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/email/signup-resend.php';

function expect_signup(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$config = ['signup_resend_enabled' => true, 'signup_resend_test_recipient' => 'test@example.com'];
expect_signup(!llama_signup_resend_selected('verify_email', []), 'Default must stay off.');
expect_signup(!llama_signup_resend_selected('verify_email', ['signup_resend_enabled' => 'true']), 'Explicit boolean opt-in required.');
expect_signup(llama_signup_resend_selected('verify_email', $config), 'Verification should select Resend when enabled.');
foreach (['membership_renewal', 'shipment', 'welcome', 'password_reset', 'email_change_verification', 'support_reply'] as $other) {
    expect_signup(!llama_signup_resend_selected($other, $config), 'Unrelated mail must keep its normal route.');
}
$link = 'https://account.llamascout.com/verify-email.php?token=test';
$payload = llama_signup_resend_payload($config, 'TEST@example.com', 'Verify', $link, '<a href="' . $link . '">Verify</a>');
expect_signup($payload['to'] === ['TEST@example.com'] && $payload['text'] === $link
    && str_contains($payload['html'], $link), 'Preserve the one recipient and both verification-link formats.');
$blocked = false;
try {
    llama_signup_resend_payload($config, 'other@example.com', 'Verify', $link, null);
} catch (RuntimeException $e) {
    $blocked = true;
}
expect_signup($blocked, 'Test mode must block all other recipients.');
$live = llama_signup_resend_payload($config + ['signup_resend_live' => true], 'other@example.com', 'Verify', $link, null);
expect_signup($live['to'] === ['other@example.com'], 'Only explicit live mode may permit other valid recipients.');
$signupLive = [
    'signup_resend_enabled' => true,
    'signup_resend_live' => true,
    'signup_resend_api_key' => 're_test',
];
expect_signup(llama_account_resend_settings('password_reset', $signupLive) === null, 'Signup live must not enable resets.');
$resetTest = $signupLive + [
    'password_reset_resend_enabled' => true,
    'password_reset_resend_test_recipient' => 'test@example.com',
];
$settings = llama_account_resend_settings('password_reset', $resetTest);
expect_signup($settings !== null && $settings['signup_resend_live'] === false, 'Signup live must not remove the reset test lock.');
expect_signup(llama_signup_resend_payload($settings, 'test@example.com', 'Reset', 'test link', null)['to'] === ['test@example.com'], 'Allow the controlled reset test inbox.');
try {
    llama_signup_resend_payload($settings, 'other@example.com', 'Reset', 'test link', null);
    throw new LogicException('Reset test mode unexpectedly allowed a different address.');
} catch (RuntimeException $e) {
    // Expected.
}
expect_signup(llama_account_resend_settings('membership_renewal', $resetTest) === null, 'Membership mail must remain on the existing path.');
echo "Account Resend guard checks passed.\n";
