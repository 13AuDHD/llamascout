<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/support-resend.php';

function support_resend_expect(bool $condition): void {
    if (!$condition) {
        throw new RuntimeException('Support Resend assertion failed.');
    }
}

$payload = llama_support_resend_payload(
    'test@example.com', 'Re: Test [Ticket #260120-123456]', 'Test body', [], '<original@example.com>'
);
support_resend_expect($payload['reply_to'] === 'support@llamascout.com');
support_resend_expect($payload['to'] === ['test@example.com']);
support_resend_expect($payload['headers'] === [
    'In-Reply-To' => '<original@example.com>',
    'References' => '<original@example.com>',
]);
$invalid = llama_support_resend_payload(
    'test@example.com', 'Test', 'Body', [], "<original@example.com>\r\nBcc: other@example.com"
);
support_resend_expect(!isset($invalid['headers']));
if (function_exists('curl_init')) {
    $config = ['support_resend_api_key' => 're_fixture_value', 'support_resend_test_recipient' => 'test@example.com'];
    llama_support_resend_assert_ready($config, 'test@example.com');
    $blocked = false;
    try {
        llama_support_resend_assert_ready($config, 'other@example.com');
    } catch (RuntimeException $e) {
        $blocked = true;
    }
    support_resend_expect($blocked);
}
echo "Support Resend payload and test guard OK\n";
