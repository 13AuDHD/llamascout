<?php

declare(strict_types=1);

/** This transport is used only by explicit customer replies in the staff queue. */
function llama_support_resend_assert_ready(array $config, string $recipient): void
{
    $key = (string) ($config['support_resend_api_key'] ?? '');
    if (!preg_match('/\Are_[A-Za-z0-9_-]+\z/', $key) || !function_exists('curl_init')) {
        throw new RuntimeException('Support Resend transport is not configured.');
    }
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Support reply recipient is invalid.');
    }
    $testRecipient = trim((string) ($config['support_resend_test_recipient'] ?? ''));
    if (($config['support_resend_live'] ?? false) !== true
        && !($testRecipient !== '' && strcasecmp($recipient, $testRecipient) === 0)) {
        throw new RuntimeException('Support email is limited to the configured test inbox.');
    }
}

function llama_support_resend_payload(
    string $recipient, string $subject, string $text, array $attachments, ?string $parent
): array {
    $payload = [
        'from' => 'Llama Scout Support <support@llamascout.com>',
        'to' => [$recipient],
        'reply_to' => 'support@llamascout.com',
        'subject' => $subject,
        'text' => $text,
    ];
    if ($parent !== null && preg_match('/\A<[!-~]+@[!-~]+>\z/', $parent)
        && !str_contains(substr($parent, 1, -1), '<')
        && !str_contains(substr($parent, 1, -1), '>') && strlen($parent) <= 512) {
        $payload['headers'] = ['In-Reply-To' => $parent, 'References' => $parent];
    }
    if ($attachments !== []) {
        $payload['attachments'] = [];
        foreach ($attachments as $item) {
            $path = (string) ($item['path'] ?? '');
            $name = (string) ($item['name'] ?? '');
            if ($name === '' || !is_file($path)) {
                throw new RuntimeException('Support attachment is unavailable.');
            }
            $content = @file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException('Support attachment is unreadable.');
            }
            $payload['attachments'][] = ['filename' => $name, 'content' => base64_encode($content)];
        }
    }

    return $payload;
}

function llama_support_resend_send(
    array $config, string $recipient, string $subject, string $text,
    array $attachments, ?string $parent, string $idempotencyKey
): bool {
    try {
        llama_support_resend_assert_ready($config, $recipient);
        $json = json_encode(
            llama_support_resend_payload($recipient, $subject, $text, $attachments, $parent),
            JSON_THROW_ON_ERROR
        );
        $ch = curl_init('https://api.resend.com/emails');
        if ($ch === false) {
            throw new RuntimeException('Support transport could not initialize.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $config['support_resend_api_key'],
                'Idempotency-Key: ' . $idempotencyKey,
            ],
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $result = is_string($response) ? json_decode($response, true) : null;
        if ($status >= 200 && $status < 300 && is_string($result['id'] ?? null) && $result['id'] !== '') {
            return true;
        }
        error_log('Llama Scout support delivery was not accepted by Resend (HTTP ' . $status . ').');
    } catch (Throwable $error) {
        // Never log API keys, response bodies, recipient addresses, or ticket content.
        error_log('Llama Scout support delivery failed before confirmation.');
    }

    return false;
}
