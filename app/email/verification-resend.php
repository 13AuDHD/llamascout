<?php

declare(strict_types=1);

const LLAMA_VERIFY_RESEND_COOLDOWN = 10;

/** Signup and resend both issue credentials with a 24-hour lifetime. */
function llama_verify_resend_wait(PDO $db, int $userId): int
{
    $stmt = $db->prepare(
        'SELECT TIMESTAMPDIFF(MICROSECOND, UTC_TIMESTAMP(6), expires_at)
        FROM email_verifications
        WHERE user_id = ? AND used_at IS NULL
        ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$userId]);
    $remaining = $stmt->fetchColumn();
    if ($remaining === false || $remaining === null) {
        return 0;
    }
    return max(0, min(LLAMA_VERIFY_RESEND_COOLDOWN, (int) ceil(
        (int) $remaining / 1000000 - (86400 - LLAMA_VERIFY_RESEND_COOLDOWN)
    )));
}
