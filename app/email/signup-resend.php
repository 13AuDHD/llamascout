<?php

declare(strict_types=1);

function llama_signup_resend_selected(string $templateKey, array $config): bool
{
    return $templateKey === 'verify_email'
        && ($config['signup_resend_enabled'] ?? false) === true;
}

/** Both account emails share a sender and key, but each has its own opt-in and test lock. */
function llama_account_resend_settings(string $templateKey, array $config): ?array
{
    if (llama_signup_resend_selected($templateKey, $config)) {
        return $config;
    }
    if ($templateKey !== 'password_reset' || ($config['password_reset_resend_enabled'] ?? false) !== true) {
        return null;
    }
    return [
        'signup_resend_api_key' => $config['signup_resend_api_key'] ?? '',
        'signup_resend_live' => ($config['password_reset_resend_live'] ?? false) === true,
        'signup_resend_test_recipient' => $config['password_reset_resend_test_recipient'] ?? '',
    ];
}

function llama_signup_resend_payload(
    array $config,
    string $recipient,
    string $subject,
    string $plain,
    ?string $html
): array {
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Invalid verification recipient.');
    }
    $allow = trim((string) ($config['signup_resend_test_recipient'] ?? ''));
    if (($config['signup_resend_live'] ?? false) !== true
        && ($allow === '' || strcasecmp($recipient, $allow) !== 0)) {
        throw new RuntimeException('Verification delivery is restricted to the test inbox.');
    }
    $payload = [
        'from' => 'Llama Scout <no-reply@llamascout.com>',
        'to' => [$recipient],
        'subject' => $subject,
        'text' => $plain,
    ];
    if ($html !== null && $html !== '') {
        $payload['html'] = $html;
    }
    return $payload;
}

function llama_signup_resend_send(
    array $config,
    string $recipient,
    string $subject,
    string $plain,
    ?string $html,
    string $event = 'signup-verification'
): bool {
    try {
        $payload = llama_signup_resend_payload($config, $recipient, $subject, $plain, $html);
        $key = (string) ($config['signup_resend_api_key'] ?? '');
        if (!preg_match('/\Are_[A-Za-z0-9_-]+\z/', $key) || !function_exists('curl_init')) {
            throw new RuntimeException('Verification delivery is not configured.');
        }
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $ch = curl_init('https://api.resend.com/emails');
        if ($ch === false) {
            throw new RuntimeException('Verification delivery could not initialize.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $key,
                'Idempotency-Key: ' . ($event === 'password-reset' ? 'password-reset' : 'signup-verification') . '-' . hash('sha256', $body),
            ],
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $result = is_string($response) ? json_decode($response, true) : null;
        if ($status >= 200 && $status < 300 && is_string($result['id'] ?? null) && $result['id'] !== '') {
            return true;
        }
        error_log('Llama Scout account email was not accepted by Resend (HTTP ' . $status . ').');
    } catch (Throwable $error) {
        // Never log recipient, verification link, credentials, or provider response.
        error_log('Llama Scout account email delivery failed before confirmation.');
    }

    return false;
}
