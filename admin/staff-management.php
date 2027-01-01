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
$ready=staff_invites_ready($db);$welcomeReady=$ready&&staff_welcome_ready($db);$error='';$notice='';$link='';$token='';
if ($ready && ($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    if (!moderation_verify_csrf((string)($_POST['csrf_token']??''))) {http_response_code(403);$error='Your session expired. Refresh and try again.';}
    else try {
        $action=(string)($_POST['action']??'');$id=(int)($_POST['id']??0);
        if ($action==='send-welcome') {
            if (!$welcomeReady || (string)($_POST['mailbox_ready']??'')!=='1') throw new InvalidArgumentException('Confirm the company mailbox and recovery email are configured first.');
            $preview=$_SESSION['staff_welcome_preview']??[];
            if ((int)($preview['id']??0)!==$id || !is_string($preview['token']??null)) throw new InvalidArgumentException('Create a new invitation preview first.');
            $token=$preview['token'];$hash=staff_invite_hash($token);
            if (!$hash) throw new InvalidArgumentException('Invitation preview is invalid.');
            $db->beginTransaction();
            $q=$db->prepare('SELECT id,staff_name,company_email,recovery_email,invite_hash,accepted_at,revoked_at,welcome_attempted_at,(expires_at<=UTC_TIMESTAMP()) AS is_expired FROM staff_records WHERE id=? FOR UPDATE');
            $q->execute([$id]);$record=$q->fetch(PDO::FETCH_ASSOC);
            if (!$record || staff_invite_status($record)!=='pending' || !hash_equals((string)$record['invite_hash'],$hash) || !empty($record['welcome_attempted_at'])) throw new InvalidArgumentException('This invitation changed or has already been sent or attempted. Reissue it only if needed.');
            $message=staff_welcome_message($record,$token);
            if (!hash_equals(staff_welcome_digest($message),(string)($_POST['draft_digest']??''))) throw new InvalidArgumentException('The message changed. Review it again before sending.');
            $q=$db->prepare('UPDATE staff_records SET welcome_attempted_at=UTC_TIMESTAMP() WHERE id=? AND invite_hash=? AND welcome_attempted_at IS NULL');
            $q->execute([$id,$hash]);
            if ($q->rowCount()!==1) throw new InvalidArgumentException('Welcome email already attempted.');
            admin_users_audit($db,$actor,null,'staff.welcome_attempted','Owner requested staff welcome email.',['staff_record_id'=>$id]);
            $db->commit();
            unset($_SESSION['staff_welcome_preview']);
            require_once dirname(__DIR__).'/app/mail.php';
            $sent=false;
            try {$sent=send_llama_mail($message['to'],$message['subject'],$message['body']);} catch(Throwable $e) {$sent=false;}
            if ($sent) {
                $q=$db->prepare('UPDATE staff_records SET welcome_sent_at=UTC_TIMESTAMP() WHERE id=? AND invite_hash=?');
                $q->execute([$id,$hash]);
                admin_users_audit($db,$actor,null,'staff.welcome_sent','Staff welcome email accepted by mail transport.',['staff_record_id'=>$id]);
                $notice='Welcome email sent.';
            } else {
                $notice='Mail delivery was not confirmed. Check the mail service before reissuing; this invitation will not be sent twice automatically.';
            }
            $_SESSION['staff_owner_notice']=['notice'=>$notice,'link'=>''];
            header('Location: /staff-management.php',true,303);exit;
        }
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
                $q=$db->prepare('UPDATE staff_records SET invite_hash=?,expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 48 HOUR),revoked_at=NULL'.($welcomeReady?',welcome_attempted_at=NULL,welcome_sent_at=NULL':'').' WHERE id=? AND accepted_at IS NULL');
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
        if ($link!=='' && $welcomeReady) $_SESSION['staff_welcome_preview']=['id'=>$id,'token'=>$token];
        $_SESSION['staff_owner_notice']=['notice'=>$notice,'link'=>$link];
        header('Location: /staff-management.php',true,303);exit;
    } catch(InvalidArgumentException $e) {if($db->inTransaction())$db->rollBack();$error=$e->getMessage();}
      catch(Throwable $e) {if($db->inTransaction())$db->rollBack();$error='Unable to save the staff record. Please try again.';}
}
if (isset($_SESSION['staff_owner_notice'])) {
    $flash=$_SESSION['staff_owner_notice'];unset($_SESSION['staff_owner_notice']);
    $notice=(string)($flash['notice']??'');$link=(string)($flash['link']??'');
}
$records=$ready?$db->query("SELECT s.id,s.staff_name,s.company_email,s.recovery_email,s.accepted_at,s.revoked_at,s.expires_at,s.accepted_user_id,".($welcomeReady?"s.welcome_attempted_at,s.welcome_sent_at,":"")."(s.expires_at<=UTC_TIMESTAMP()) AS is_expired,u.email AS current_email,u.status AS account_status FROM staff_records s LEFT JOIN users u ON u.id=s.accepted_user_id ORDER BY s.created_at DESC,s.id DESC")->fetchAll(PDO::FETCH_ASSOC):[];
$welcomeDraft=null;$welcomeRecordId=0;$welcomePreviewError='';
$preview=$_SESSION['staff_welcome_preview']??[];
if ($welcomeReady && !empty($preview['id']) && is_string($preview['token']??null)) {
    $hash=staff_invite_hash($preview['token']);
    if ($hash) {
        $q=$db->prepare('SELECT id,staff_name,company_email,recovery_email,accepted_at,revoked_at,welcome_attempted_at,(expires_at<=UTC_TIMESTAMP()) AS is_expired FROM staff_records WHERE id=? AND invite_hash=?');
        $q->execute([(int)$preview['id'],$hash]);$record=$q->fetch(PDO::FETCH_ASSOC);
        if ($record && staff_invite_status($record)==='pending' && empty($record['welcome_attempted_at'])) {
            try {$welcomeDraft=staff_welcome_message($record,$preview['token']);$welcomeRecordId=(int)$record['id'];}
            catch(InvalidArgumentException $ex) {$welcomePreviewError=$ex->getMessage();}
        } else unset($_SESSION['staff_welcome_preview']);
    }
}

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
<?php if (!$welcomeReady): ?><div class="admin-user-notice">Welcome email setup is unavailable until its migration is installed.</div><?php endif; ?>
<?php if ($welcomePreviewError!==''): ?><div class="admin-user-notice"><?= moderation_e($welcomePreviewError) ?> You can edit the staff record below.</div><?php endif; ?>
<?php if ($welcomeDraft): ?>
<section class="admin-panel"><header class="admin-panel-header"><div><p>Review before sending</p><h2>Staff Welcome Email</h2></div></header>
<div class="admin-panel-body">
<p><strong>To:</strong> <?= moderation_e($welcomeDraft['to']) ?><br><strong>Subject:</strong> <?= moderation_e($welcomeDraft['subject']) ?></p>
<div style="white-space:pre-wrap;overflow-wrap:anywhere;padding:1rem;border:1px solid currentColor;border-radius:.5rem"><?= moderation_e($welcomeDraft['body']) ?></div>
<form method="post" style="margin-top:1rem;display:flex;flex-wrap:wrap;gap:.75rem;align-items:center">
<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>"><input type="hidden" name="action" value="send-welcome"><input type="hidden" name="id" value="<?= $welcomeRecordId ?>"><input type="hidden" name="draft_digest" value="<?= moderation_e(staff_welcome_digest($welcomeDraft)) ?>">
<label><input type="checkbox" name="mailbox_ready" value="1" required> I created the company mailbox and configured this personal recovery email.</label>
<button type="submit" class="admin-button is-primary">Send Welcome Email</button>
</form>
</div></section>
<?php endif; ?>
<section class="admin-panel"><header class="admin-panel-header"><div><p>Owner only</p><h2>Invite Staff</h2></div></header>
<div class="admin-panel-body"><p>First create the company mailbox with your mail provider and have the staff member set their own mailbox password and MFA. Then create a private Llama Scout invitation. No passwords are stored here.</p>
<form method="post" class="admin-user-filters" style="display:flex;flex-wrap:wrap;align-items:end;gap:1rem">
<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>"><input type="hidden" name="action" value="create">
<label><span>Staff name</span><input type="text" name="staff_name" maxlength="100" required></label>
<label><span>Company email</span><input type="email" name="company_email" placeholder="name@llamascout.com" maxlength="255" required></label>
<label><span>Personal recovery email (optional)</span><input type="email" name="recovery_email" maxlength="255"></label>
<button type="submit" class="admin-button is-primary">Create invitation &amp; review email</button>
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
<?php if (!empty($record['welcome_sent_at'])): ?><p>Welcome email sent <?= moderation_e((string)$record['welcome_sent_at']) ?> UTC.</p>
<?php elseif (!empty($record['welcome_attempted_at'])): ?><p>Welcome email attempted; delivery not confirmed. Review before reissuing.</p><?php endif; ?>
<?php if ($linked && $record['current_email']!==null): ?>
<p>Linked account: <?= moderation_e((string)$record['current_email']) ?> · <?= moderation_e((string)$record['account_status']) ?> · <?= user_has_role('admin',$linked)?'Admin access assigned':'Admin access not assigned' ?></p>
<a class="admin-button" href="/user.php?id=<?= $linked ?>">Manage account</a>
<?php if (!hash_equals((string)$record['company_email'],strtolower((string)$record['current_email']))): ?><p>Warning: account email no longer matches the company mailbox. Review access.</p><?php endif; ?>
<?php elseif ($status!=='accepted'): ?>
<form method="post" style="display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.75rem">
<input type="hidden" name="csrf_token" value="<?= moderation_e(moderation_csrf_token()) ?>"><input type="hidden" name="id" value="<?= $id ?>">
<button class="admin-button" name="action" value="reissue" type="submit">Reissue link &amp; review email</button>
<?php if($status==='pending'): ?><button class="admin-button is-muted" name="action" value="revoke" type="submit">Revoke invitation</button><?php endif; ?>
</form>
<?php else: ?><p>Linked account is unavailable. Review this record.</p><?php endif; ?>
</article>
<?php endforeach; ?>
</div></section>
<?php endif; ?>
<?php require __DIR__.'/_footer.php'; ?>
