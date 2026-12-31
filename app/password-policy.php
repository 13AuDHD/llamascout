<?php
declare(strict_types=1);

const LLAMA_PASSWORD_MEMBER_MIN = 10;
const LLAMA_PASSWORD_ADMIN_MIN = 16;

function llama_password_min_length(bool $privileged): int
{
    return $privileged ? LLAMA_PASSWORD_ADMIN_MIN : LLAMA_PASSWORD_MEMBER_MIN;
}

function llama_password_admin_ready(string $password): bool
{
    return mb_check_encoding($password,'UTF-8') && mb_strlen($password,'UTF-8') >= LLAMA_PASSWORD_ADMIN_MIN;
}

function llama_password_policy_error(string $password,bool $privileged): ?string
{
    $minimum = llama_password_min_length($privileged);
    if (!mb_check_encoding($password,'UTF-8') || str_contains($password,"\0")) return 'Use a valid password.';
    if (mb_strlen($password,'UTF-8') < $minimum) return 'Use at least ' . $minimum . ' characters for your new password.';
    // Bcrypt historically truncates beyond 72 bytes; don't accept a silently truncated password.
    if (PASSWORD_DEFAULT === PASSWORD_BCRYPT && strlen($password)>72) return 'Use a password no longer than 72 UTF-8 bytes.';
    return null;
}

function llama_password_admin_flag_available(PDO $db): bool
{
    $stmt = $db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='password_admin_ready'");
    return (int) $stmt->fetchColumn() === 1;
}

/** Existing Owner/Admin roles are grandfathered, but an actual new elevation is not. */
function llama_password_elevation_requires_verification(array $before,array $after): bool
{
    $wasPrivileged = in_array('admin',$before,true) || in_array('owner',$before,true);
    $willBePrivileged = in_array('admin',$after,true) || in_array('owner',$after,true);
    return (!$wasPrivileged && $willBePrivileged)
        || (!in_array('owner',$before,true) && in_array('owner',$after,true));
}
