<?php
declare(strict_types=1);

/* Staff invitations never grant roles. Owner promotion uses the existing
 * verified-password and mandatory MFA controls in admin/users. */
function staff_invites_ready(PDO $db): bool {
    return (int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='staff_records'")->fetchColumn() === 1;
}
function staff_invite_company_email(string $email): string {
    $email = strtolower(trim($email));
    if (strlen($email)>255 || !filter_var($email,FILTER_VALIDATE_EMAIL) || !str_ends_with($email,'@llamascout.com')) {
        throw new InvalidArgumentException('Enter a valid @llamascout.com company mailbox.');
    }
    return $email;
}
function staff_invite_status(array $record): string {
    if (!empty($record['accepted_at'])) return 'accepted';
    if (!empty($record['revoked_at'])) return 'revoked';
    return !empty($record['is_expired']) ? 'expired' : 'pending';
}
function staff_invite_hash(string $token): ?string {
    return preg_match('/^[a-f0-9]{64}$/D',$token) ? hash('sha256',$token) : null;
}
function staff_invite_lookup(PDO $db, string $hash): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/D',$hash) || !staff_invites_ready($db)) return null;
    $q=$db->prepare('SELECT id,company_email,staff_name,accepted_at,revoked_at,(expires_at <= UTC_TIMESTAMP()) AS is_expired FROM staff_records WHERE invite_hash=? LIMIT 1');
    $q->execute([$hash]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}
function staff_invite_matches(array $record, array $user): bool {
    return staff_invite_status($record)==='pending'
        && (int)($user['id']??0)>0
        && ($user['status']??'')==='active'
        && !empty($user['email_verified_at'])
        && hash_equals((string)$record['company_email'],strtolower(trim((string)($user['email']??''))));
}
function staff_invite_accept(PDO $db,string $hash,int $userId): int {
    if (!preg_match('/^[a-f0-9]{64}$/D',$hash) || $userId<1) throw new InvalidArgumentException('Invitation unavailable.');
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT id,company_email,accepted_at,revoked_at,(expires_at <= UTC_TIMESTAMP()) AS is_expired FROM staff_records WHERE invite_hash=? FOR UPDATE');
        $q->execute([$hash]);$record=$q->fetch(PDO::FETCH_ASSOC);
        $q=$db->prepare('SELECT id,email,status,email_verified_at FROM users WHERE id=? FOR UPDATE');
        $q->execute([$userId]);$user=$q->fetch(PDO::FETCH_ASSOC);
        if (!$record || !$user || !staff_invite_matches($record,$user)) throw new InvalidArgumentException('Use the invited, verified company account. The invitation must still be active.');
        $q=$db->prepare('UPDATE staff_records SET accepted_at=UTC_TIMESTAMP(),accepted_user_id=?,invite_hash=NULL WHERE id=? AND accepted_at IS NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP()');
        $q->execute([$userId,(int)$record['id']]);
        if ($q->rowCount()!==1) throw new InvalidArgumentException('The invitation is no longer available.');
        $db->commit();
        return (int)$record['id'];
    } catch(Throwable $e) {if($db->inTransaction())$db->rollBack();throw $e;}
}
