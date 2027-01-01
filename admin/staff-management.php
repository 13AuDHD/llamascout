<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/admin-users.php';
require_once dirname(__DIR__).'/app/staff-invitations.php';
require_once __DIR__.'/_dashboard.php';

$adminUser=moderation_require_admin();
$db=db();$actor=(int)$adminUser['id'];
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
if (!admin_users_current_is_owner($db,$actor)) {http_response_code(403);exit('Owner access is required.');}
$ready=staff_invites_ready($db);$error='';$notice='';$link='';
if ($ready && ($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    if (!moderation_verify_csrf((string)($_POST['csrf_token']??''))) {http_response_code(403);$error='Your session expired. Refresh and try again.';}
    else try {
        $action=(string)($_POST['action']??'');$id=(int)($_POST['id']??0);
        $db->beginTransaction();
        if ($action==='create' || $action==='edit') {
            $name=trim((string)($_POST['staff_name']??''));
            $recovery=trim((string)($_POST['recovery_email']??''));
            if ($name==='' || mb_strlen($name)>100) throw new InvalidArgumentException('Enter a staff name of up to 100 characters.');
            if ($recovery!=='' && (strlen($recovery)>255 || !filter_var($recovery,FILTER_VALIDATE_EMAIL))) throw new InvalidArgumentException('Enter a valid recovery email or leave it blank.');
            if ($action==='create') {
                $email=staff_invite_company_email((string)($_POST['company_email']??''));
                $q=$db->prepare('SELECT id FROM staff_records WHERE company_email=? FOR UPDATE');$q->execute([$email]);
                if ($q->fetchColumn()) throw new InvalidArgumentException('A staff record already exists for that company email. Edit or reissue it below.');
                $token=bin2hex(random_bytes(32));
                $q=$db->prepare('INSERT INTO staff_records (staff_name,company_email,recovery_email,invite_hash,expires_at,created_by) VALUES (?,?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 48 HOUR),?)');
                $q->execute([$name,$email,$recovery!==''?$recovery:null,staff_invite_hash($token),$actor]);
                $id=(int)$db->lastInsertId();
                $link='https://account.llamascout.com/staff-invite.php?token='.$token;
                $notice='Invitation created. Copy the link before leaving this page.';
            } else {
                $q=$db->prepare('SELECT id FROM staff_records WHERE id=? FOR UPDATE');$q->execute([$id]);
                if (!$q->fetchColumn()) throw new InvalidArgumentException('Staff record not found.');
                $q=$db->prepare('UPDATE staff_records SET staff_name=?,recovery_email=? WHERE id=?');
                $q->execute([$name,$recovery!==''?$recovery:null,$id]);
                $notice='Staff record updated.';
            }
        } elseif ($action==='reissue' || $action==='revoke') {
            $q=$db->prepare('SELECT id,accepted_at FROM staff_records WHERE id=? FOR UPDATE');$q->execute([$id]);$record=$q->fetch(PDO::FETCH_ASSOC);
            if (!$record || !empty($record['accepted_at'])) throw new InvalidArgumentException('Only an unaccepted invitation can be changed.');
            if ($action==='reissue') {
                $token=bin2hex(random_bytes(32));
                $q=$db->prepare('UPDATE staff_records SET invite_hash=?,expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 48 HOUR),revoked_at=NULL WHERE id=? AND accepted_at IS NULL');
                $q->execute([staff_invite_hash($token),$id]);
                $link='https://account.llamascout.com/staff-invite.php?token='.$token;
                $notice='New invitation created. The previous link is invalid.';
            } else {
                $q=$db->prepare('UPDATE staff_records SET invite_hash=NULL,revoked_at=UTC_TIMESTAMP() WHERE id=? AND accepted_at IS NULL');
                $q->execute([$id]);$notice='Invitation revoked. No access roles were changed.';
            }
        } else throw new InvalidArgumentException('Choose a valid action.');
        admin_users_audit($db,$actor,null,'staff.invitation_'.$action,'Updated owner-only staff record.',['staff_record_id'=>$id]);
        $db->commit();
        $_SESSION['staff_owner_notice']=['notice'=>$notice,'link'=>$link];
        header('Location: /staff-management.php',true,303);exit;
    } catch(InvalidArgumentException $e) {if($db->inTransaction())$db->rollBack();$error=$e->getMessage();}
      catch(Throwable $e) {if($db->inTransaction())$db->rollBack();$error='Unable to save the staff record. Please try again.';}
}
if (isset($_SESSION['staff_owner_notice'])) {
    $flash=$_SESSION['staff_owner_notice'];unset($_SESSION['staff_owner_notice']);
    $notice=(string)($flash['notice']??'');$link=(string)($flash['link']??'');
}
$records=$ready?$db->query("SELECT s.id,s.staff_name,s.company_email,s.recovery_email,s.accepted_at,s.revoked_at,s.expires_at,s.accepted_user_id,(s.expires_at<=UTC_TIMESTAMP()) AS is_expired,u.email AS current_email,u.status AS account_status FROM staff_records s LEFT JOIN users u ON u.id=s.accepted_user_id ORDER BY s.created_at DESC,s.id DESC")->fetchAll(PDO::FETCH_ASSOC):[];
$stats=admin_dashboard_stats($db);
$adminNavCounts=['new_places'=>$stats['new_places'],'updates'=>$stats['updates'],'reports'=>$stats['reports'],'orders'=>$stats['orders'],'scout_reviews'=>$stats['scout_reviews']];
$adminPageTitle='Staff Management';$adminPageEyebrow='Owner · Users';$adminActiveNav='users';
$adminPageActions='<a class="admin-button" href="/users.php">All Users</a>';
require __DIR__.'/_header.php';
?>
<?php if ($error!==''): ?><div class="admin-user-notice is-error"><?= moderation_e($error) ?></div><?php endif; ?>
<?php if ($notice!==''): ?><div class="admin-user-notice is-success"><?= moderation_e($notice) ?></div><?php endif; ?>
<?php if (!$ready): ?>
<section class="admin-panel"><div class="admin-panel-body"><p>Staff management is not set up yet.</p></div></section>
<?php else: ?>
<?php if ($link!==''): ?>
<section class="admin-panel"><header class="admin-panel-header"><h2>Private invitation link</h2></header><div class="admin-panel-body">
<p>Share directly with the intended staff member. Valid for 48 hours; accepting requires the verified company account. Reissuing invalidates this link.</p>
<label for="invite-link">Invitation link</label><input id="invite-link" type="url" readonly value="<?= moderation_e($link) ?>" style="width:100%;padding:.75rem;margin:.5rem 0">
</div></section>
<?php endif; ?>
<section class="admin-panel"><header class="admin-panel-header"><div><p>Owner only</p><h2>Invite Staff</h2></div></header>
<div class="admin-panel-body"><p>First create the company mailbox with your mail provider and have the staff member set their own mailbox password and MFA. Then create a private Llama Scout invitation. No passwords are stored here.</p>
<form method="post" class="admin-user-filters" style="display:flex;flex-wrap:wrap;align-items:end;gap:1rem">
<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>"><input type="hidden" name="action" value="create">
<label><span>Staff name</span><input type="text" name="staff_name" maxlength="100" required></label>
<label><span>Company email</span><input type="email" name="company_email" placeholder="name@llamascout.com" maxlength="255" required></label>
<label><span>Personal recovery email (optional)</span><input type="email" name="recovery_email" maxlength="255"></label>
<button type="submit" class="admin-button is-primary">Create invitation</button>
</form></div></section>
<section class="admin-panel"><header class="admin-panel-header"><div><p>Private staff records</p><h2>Staff Invitations &amp; Records</h2></div></header>
<div class="admin-panel-body"><p>Accepted invitations do not grant access automatically. Review the linked account and assign Admin in Users when ready. The existing password and MFA safeguards remain mandatory. For offboarding, remove access and revoke sessions in the user editor, and disable or transfer the mailbox with your mail provider.</p>
<?php if (!$records): ?><p>No staff invitations yet.</p><?php endif; ?>
<?php foreach ($records as $record): $status=staff_invite_status($record);$id=(int)$record['id'];$linked=(int)($record['accepted_user_id']??0); ?>
<article style="border-top:1px solid currentColor;padding:1rem 0">
<h3><?= moderation_e((string)$record['staff_name']) ?> <span class="admin-status-pill"><?= moderation_e(ucfirst($status)) ?></span></h3>
<p><?= moderation_e((string)$record['company_email']) ?> · Intended role: Admin<?php if($status!=='accepted'): ?> · Expires <?= moderation_e((string)$record['expires_at']) ?> UTC<?php endif; ?></p>
<form method="post" class="admin-user-filters" style="display:flex;flex-wrap:wrap;align-items:end;gap:.75rem">
<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="edit">
<label><span>Staff name</span><input name="staff_name" maxlength="100" required value="<?= moderation_e((string)$record['staff_name']) ?>"></label>
<label><span>Personal recovery email</span><input type="email" name="recovery_email" maxlength="255" value="<?= moderation_e((string)($record['recovery_email']??'')) ?>"></label>
<button class="admin-button" type="submit">Save record</button>
</form>
<?php if ($linked && $record['current_email']!==null): ?>
<p>Linked account: <?= moderation_e((string)$record['current_email']) ?> · <?= moderation_e((string)$record['account_status']) ?> · <?= user_has_role('admin',$linked)?'Admin access assigned':'Admin access not assigned' ?></p>
<a class="admin-button" href="/user.php?id=<?= $linked ?>">Manage account</a>
<?php if (!hash_equals((string)$record['company_email'],strtolower((string)$record['current_email']))): ?><p>Warning: account email no longer matches the company mailbox. Review access.</p><?php endif; ?>
<?php elseif ($status!=='accepted'): ?>
<form method="post" style="display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.75rem">
<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>"><input type="hidden" name="id" value="<?= $id ?>">
<button class="admin-button" name="action" value="reissue" type="submit">Reissue invitation</button>
<?php if($status==='pending'): ?><button class="admin-button is-muted" name="action" value="revoke" type="submit">Revoke invitation</button><?php endif; ?>
</form>
<?php else: ?><p>Linked account is unavailable. Review this record.</p><?php endif; ?>
</article>
<?php endforeach; ?>
</div></section>
<?php endif; ?>
<?php require __DIR__.'/_footer.php'; ?>
