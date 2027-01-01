<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/app/branding.php';
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/staff-invitations.php';
start_llama_session();
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive');

$db=db();$error='';$accepted=false;
if (isset($_GET['token'])) {
    $hash=staff_invite_hash(is_string($_GET['token'])?$_GET['token']:'');
    $record=$hash?staff_invite_lookup($db,$hash):null;
    unset($_SESSION['staff_invite_hash'],$_SESSION['staff_invite_csrf']);
    if ($record && staff_invite_status($record)==='pending') {
        $_SESSION['staff_invite_hash']=$hash;
        unset($_SESSION['pending_membership_plan'],$_SESSION['complimentary_invite_token']);
    }
    header('Location: /staff-invite.php',true,303);exit;
}

$hash=(string)($_SESSION['staff_invite_hash']??'');
$record=staff_invite_lookup($db,$hash);
if (!$record || staff_invite_status($record)!=='pending') {
    $record=null;unset($_SESSION['staff_invite_hash'],$_SESSION['staff_invite_csrf']);
    $error='This invitation is invalid, expired, revoked, or already used. Ask the Owner for a fresh link.';
}
$user=current_user();
$matches=$record&&$user&&staff_invite_matches($record,$user);
if ($record && ($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    $csrf=$_SESSION['staff_invite_csrf']??'';
    if (!is_string($csrf)||$csrf===''||!is_string($_POST['csrf']??null)||!hash_equals($csrf,$_POST['csrf'])) {
        http_response_code(403);$error='Refresh the page and try again.';
    } elseif (!$matches) {
        http_response_code(403);$error='Sign in using the verified company mailbox before accepting.';
    } else try {
        staff_invite_accept($db,$hash,(int)$user['id']);
        unset($_SESSION['staff_invite_hash'],$_SESSION['staff_invite_csrf']);
        $accepted=true;
    } catch(InvalidArgumentException $e) {$error=$e->getMessage();}
      catch(Throwable $e) {$error='Unable to accept the invitation. Please try again.';}
}
if ($record && !$accepted) $_SESSION['staff_invite_csrf']??=bin2hex(random_bytes(32));
function staff_e(string $s):string{return htmlspecialchars($s,ENT_QUOTES,'UTF-8');}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><meta name="referrer" content="no-referrer"><title>Staff Invitation | Llama Scout</title>
<link rel="stylesheet" href="https://llamascout.com/css/site.css"><link rel="stylesheet" href="https://llamascout.com/css/account/features/auth.css">
<style>body{font-family:system-ui,sans-serif;background:#151b1d;color:#f2f4f5;margin:0;padding:1rem}.staff-invite-card{max-width:440px;margin:3rem auto;padding:1.5rem;border-radius:1rem;background:#222a2d;line-height:1.55}.staff-invite-card a,.staff-invite-card button{display:inline-block;background:#76c99b;color:#10251a;padding:.7rem 1rem;border:0;border-radius:.5rem;font-weight:700;text-decoration:none;margin:.25rem 0}.staff-invite-card p{overflow-wrap:anywhere}</style>
</head>
<body><main class="staff-invite-card">
<img src="https://llamascout.com/images/brand/keyline-primary-pin.svg" alt="Llama Scout" width="56" height="56">
<h1>Staff invitation</h1>
<?php if($error!==''): ?><p role="alert"><?= staff_e($error) ?></p><?php endif; ?>
<?php if($accepted): ?>
<p>Your staff invitation has been accepted. The Owner will review your account and assign Admin access. When your role is assigned, Llama Scout will require strong authentication before you can enter Basecamp.</p><a href="/">My account</a>
<?php elseif($record): ?>
<p>Welcome, <?= staff_e((string)$record['staff_name']) ?>. This invitation is for your company mailbox: <strong><?= staff_e((string)$record['company_email']) ?></strong>.</p>
<?php if (!$user): ?>
<p>Make sure you can sign in to your company mailbox first. Create your Llama Scout account with a unique password of at least 16 characters, or sign in if you already registered.</p>
<a href="/register.php?staff=1">Create account</a> <a href="/login.php?return=<?= rawurlencode('https://account.llamascout.com/staff-invite.php') ?>">Sign in</a>
<?php elseif (!hash_equals((string)$record['company_email'],strtolower((string)$user['email']))): ?>
<p>You are signed in with a different account. Sign out, then reopen this invitation using your company mailbox.</p><a href="/logout.php">Sign out</a>
<?php elseif (!$matches): ?>
<p>Verify your company email before accepting this invitation.</p><a href="/verify-email.php">Verify email</a>
<?php else: ?>
<p>Accept to connect this verified account to your private staff record. An Owner must still assign Admin access.</p>
<form method="post"><input type="hidden" name="csrf" value="<?= staff_e((string)$_SESSION['staff_invite_csrf']) ?>"><button type="submit">Accept staff invitation</button></form>
<?php endif; ?>
<?php else: ?><a href="/">My account</a><?php endif; ?>
</main></body></html>
