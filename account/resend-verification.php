<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/mail.php';
require_once dirname(__DIR__) . '/app/email/verification-resend.php';

require_login();
$user = current_user();
$destination = 'https://account.llamascout.com/verify-email.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$user) {
    header('Location: ' . $destination, true, 303);
    exit;
}

$csrf = $_SESSION['verification_resend_csrf'] ?? '';
$posted = $_POST['csrf'] ?? '';
if (!is_string($csrf) || $csrf === '' || !is_string($posted) || !hash_equals($csrf, $posted)) {
    http_response_code(403);
    exit('Refresh the verification page and try again.');
}

$db = db();
try {
    $db->beginTransaction();
    $lock = $db->prepare('SELECT email_verified_at FROM users WHERE id = ? FOR UPDATE');
    $lock->execute([(int) $user['id']]);
    $locked = $lock->fetch(PDO::FETCH_ASSOC);

    if (!$locked || !empty($locked['email_verified_at'])
        || llama_verify_resend_wait($db, (int) $user['id']) > 0) {
        $db->rollBack();
        header('Location: ' . $destination, true, 303);
        exit;
    }

    $token = bin2hex(random_bytes(32));
    $db->prepare('UPDATE email_verifications SET used_at = UTC_TIMESTAMP()
        WHERE user_id = ? AND used_at IS NULL')->execute([(int) $user['id']]);
    $db->prepare('INSERT INTO email_verifications (user_id, token_hash, expires_at)
        VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR))')
        ->execute([(int) $user['id'], hash('sha256', $token)]);
    $db->commit();

    $sent = send_verification_email($user, $token);
    $_SESSION['verification_delivery'] = ['user_id' => (int) $user['id'], 'sent' => $sent];
    header('Location: ' . $destination . ($sent ? '?sent=1' : '?resend_failed=1'), true, 303);
} catch (Throwable $error) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $_SESSION['verification_delivery'] = ['user_id' => (int) $user['id'], 'sent' => false];
    error_log('Llama Scout could not complete an email verification resend.');
    header('Location: ' . $destination . '?resend_failed=1', true, 303);
}
exit;
