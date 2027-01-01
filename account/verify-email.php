<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/branding.php';
require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/mail.php';
require_once dirname(__DIR__) . '/app/email/verification-resend.php';
require_once dirname(__DIR__) . '/app/membership-invitations.php';

start_llama_session();

$user =
    current_user();

// Staff invitation acceptance remains an explicit action after verified login.
if ($user && !empty($user['email_verified_at']) && !empty($_SESSION['staff_invite_hash'])) {
    require_once dirname(__DIR__) . '/app/staff-invitations.php';
    $staffInvite = staff_invite_lookup(db(), (string)$_SESSION['staff_invite_hash']);
    if ($staffInvite && staff_invite_matches($staffInvite,$user)) {
        header('Location: /staff-invite.php', true, 303);
        exit;
    }
}


$success = '';
$error = '';

$token =
    trim(
        (string) (
            $_GET['token']
            ?? ''
        )
    );


/* =========================================================
   VERIFY TOKEN
   ========================================================= */


if ($token !== '') {

    $tokenHash =
        hash(
            'sha256',
            $token
        );


    try {

        db()->beginTransaction();


        $stmt =
            db()->prepare(
                '
                SELECT
                    id,
                    user_id

                FROM email_verifications

                WHERE token_hash = ?
                  AND used_at IS NULL
                  AND expires_at >
                      UTC_TIMESTAMP()

                LIMIT 1

                FOR UPDATE
                '
            );


        $stmt->execute([
            $tokenHash
        ]);


        $verification =
            $stmt->fetch();


        if (!$verification) {

            db()->rollBack();

            $error =
                'That verification link is invalid or has expired.';

        } else {

            /*
             * Only newly registered pending accounts
             * become active here.
             *
             * Existing active, suspended, or disabled
             * account states are preserved during
             * an email-address change.
             */

            $userStmt =
                db()->prepare(
                    '
                    UPDATE users

                    SET
                        email_verified_at =
                            UTC_TIMESTAMP(),

                        status =
                            CASE
                                WHEN status = "pending"
                                THEN "active"
                                ELSE status
                            END

                    WHERE id = ?
                    '
                );


            $userStmt->execute([
                $verification[
                    'user_id'
                ]
            ]);


            $usedStmt =
                db()->prepare(
                    '
                    UPDATE email_verifications

                    SET used_at =
                        UTC_TIMESTAMP()

                    WHERE id = ?
                    '
                );


            $usedStmt->execute([
                $verification['id']
            ]);


            $expireStmt =
                db()->prepare(
                    '
                    UPDATE email_verifications

                    SET used_at =
                        UTC_TIMESTAMP()

                    WHERE user_id = ?
                      AND used_at IS NULL
                    '
                );


            $expireStmt->execute([
                $verification[
                    'user_id'
                ]
            ]);


            db()->commit();


            /*
             * Welcome is a lifecycle email and is deduplicated by
             * email_event_deliveries, so a later email-address
             * verification cannot send Welcome a second time.
             */
            send_welcome_email_for_user(
                db(),
                (int) $verification['user_id']
            );


            $success =
                'Your email has been verified.';


            $complimentaryInviteToken =
                trim(
                    (string) (
                        $_SESSION[
                            'complimentary_invite_token'
                        ]
                        ?? ''
                    )
                );


            if (
                $complimentaryInviteToken !== ''
            ) {

                $invitation =
                    llama_find_complimentary_invitation(
                        db(),
                        $complimentaryInviteToken
                    );


                $verifiedUserStmt =
                    db()->prepare(
                        '
                        SELECT
                            id,
                            email

                        FROM users

                        WHERE id = ?

                        LIMIT 1
                        '
                    );


                $verifiedUserStmt->execute([
                    $verification[
                        'user_id'
                    ]
                ]);


                $verifiedUser =
                    $verifiedUserStmt->fetch(
                        PDO::FETCH_ASSOC
                    );


                $inviteIsUsable =
                    $invitation
                    &&
                    llama_complimentary_invitation_status(
                        $invitation
                    )
                    ===
                    LLAMA_COMPLIMENTARY_INVITE_STATUS_PENDING;


                $inviteEmail =
                    $invitation
                        ? strtolower(
                            trim(
                                (string)
                                $invitation['email']
                            )
                        )
                        : '';


                $verifiedEmail =
                    $verifiedUser
                        ? strtolower(
                            trim(
                                (string)
                                $verifiedUser['email']
                            )
                        )
                        : '';


                $emailMatches =
                    $inviteEmail !== ''
                    &&
                    $verifiedEmail !== ''
                    &&
                    hash_equals(
                        $inviteEmail,
                        $verifiedEmail
                    );


                unset(
                    $_SESSION[
                        'complimentary_invite_token'
                    ]
                );


                if (
                    $inviteIsUsable
                    &&
                    $emailMatches
                ) {

                    header(
                        'Location: https://account.llamascout.com/complimentary-invite.php?token='
                        . rawurlencode(
                            $complimentaryInviteToken
                        )
                    );

                    exit;
                }
            }

            $pendingMembershipPlan =
                strtolower(
                    trim(
                        (string) (
                            $_SESSION[
                                'pending_membership_plan'
                            ]
                            ?? ''
                        )
                    )
                );

            if (
                in_array(
                    $pendingMembershipPlan,
                    ['monthly', 'annual'],
                    true
                )
            ) {
                unset(
                    $_SESSION[
                        'pending_membership_plan'
                    ]
                );

                header(
                    'Location: https://account.llamascout.com/membership.php?plan=' .
                    rawurlencode(
                        $pendingMembershipPlan
                    ) .
                    '&verified=1'
                );

                exit;
            }
        }


    } catch (
        Throwable $exception
    ) {

        if (
            db()->inTransaction()
        ) {
            db()->rollBack();
        }


        $reference = llama_log_caught_exception(
            $exception,
            'email_verification'
        );


        $error = llama_error_message_with_reference(
            'Something went wrong while verifying your email.',
            $reference
        );
    }
}


$user =
    current_user();

$alreadyVerified =
    $user
    &&
    !empty(
        $user[
            'email_verified_at'
        ]
    );


$pendingInviteToken =
    trim(
        (string) (
            $_SESSION[
                'complimentary_invite_token'
            ]
            ?? ''
        )
    );

$pendingInvite = null;

if (
    $alreadyVerified
    &&
    $pendingInviteToken !== ''
) {

    $candidateInvite =
        llama_find_complimentary_invitation(
            db(),
            $pendingInviteToken
        );


    if (
        $candidateInvite
        &&
        llama_complimentary_invitation_status(
            $candidateInvite
        )
        ===
        LLAMA_COMPLIMENTARY_INVITE_STATUS_PENDING
    ) {

        $userEmail =
            strtolower(
                trim(
                    (string) (
                        $user['email']
                        ?? ''
                    )
                )
            );

        $candidateEmail =
            strtolower(
                trim(
                    (string)
                    $candidateInvite['email']
                )
            );


        if (
            $userEmail !== ''
            &&
            $candidateEmail !== ''
            &&
            hash_equals(
                $candidateEmail,
                $userEmail
            )
        ) {
            $pendingInvite =
                $candidateInvite;
        }
    }
}


$resendWait = 0;
$resendCsrf = '';
$verificationAddress = '';
$verificationSent = null;
if ($user && !$alreadyVerified && $success === '') {
    $resendWait = llama_verify_resend_wait(db(), (int) $user['id']);
    $verificationAddress = (string) ($user['email'] ?? '');
    $delivery = $_SESSION['verification_delivery'] ?? [];
    if (($delivery['user_id'] ?? null) === (int) $user['id']) {
        $verificationSent = $delivery['sent'] ?? null;
    }
    $_SESSION['verification_resend_csrf'] ??= bin2hex(random_bytes(32));
    $resendCsrf = $_SESSION['verification_resend_csrf'];
    if (isset($_GET['resend_failed']) && $error === '') {
        $error = 'We could not send another verification email. Please try again shortly.';
    }
}

?>

<!doctype html>

<html lang="en">

<head>

  <meta charset="utf-8">

  <meta
    name="viewport"
    content="width=device-width, initial-scale=1"
  >

  <title>
    Verify Email | Llama Scout
  </title>

  <meta
    name="robots"
    content="noindex,nofollow"
  >

  <link
    rel="stylesheet"
    href="https://llamascout.com/css/site.css"
  >

  <link
    rel="stylesheet"
    href="https://llamascout.com/css/account/features/auth.css"
  >

  <script
    src="https://llamascout.com/js/accessibility.js"
  ></script>

  <script src="https://llamascout.com/js/account/verification-resend.js" defer></script>
</head>


<body class="account-auth-body">


<main class="account-auth">


  <a href="https://llamascout.com" class="account-auth-brand">

    <img
        class="account-auth-logo llama-brand-logo--light"
        src="<?= htmlspecialchars(llama_brand_logo_dark_url(), ENT_QUOTES, 'UTF-8') ?>"
        alt="Llama Scout"
    >
    <img
        class="account-auth-logo llama-brand-logo--dark"
        src="<?= htmlspecialchars(llama_brand_logo_light_url(), ENT_QUOTES, 'UTF-8') ?>"
        alt="Llama Scout"
    >
      
  </a>


  <section class="account-auth-card">


    <h1>
      Verify your email
    </h1>


    <?php if (
        $success
    ): ?>

      <div
        class="
          account-status
          account-status--success
          verification-confirmed
        "
        role="status"
      >

        <?= htmlspecialchars(
            $success,
            ENT_QUOTES,
            'UTF-8'
        ) ?>

      </div>

    <?php endif; ?>


    <?php if (
        $error
    ): ?>

      <div
        class="
          account-status
          account-status--error
        "
      >

        <?= htmlspecialchars(
            $error,
            ENT_QUOTES,
            'UTF-8'
        ) ?>

      </div>

    <?php endif; ?>


    <?php if (
        $alreadyVerified || $success !== ''
    ): ?>


      <?php if ($success === ''): ?>
        <p class="account-auth-intro">Your email address is verified.</p>
      <?php endif; ?>


      <?php if (
          $pendingInvite
      ): ?>

        <p class="account-auth-intro">
          Your complimentary membership invitation is ready.
        </p>


        <a
          class="primary-button"
          href="complimentary-invite.php?token=<?= urlencode(
              $pendingInviteToken
          ) ?>"
        >
          Continue to Complimentary Membership
        </a>


      <?php else: ?>

        <a
          class="primary-button"
          href="/"
        >
          Go to My Account
        </a>

      <?php endif; ?>


    <?php elseif (
        !$error
    ): ?>


      <?php if ($verificationSent === true): ?>
        <p class="account-auth-intro">Check your inbox for your verification link.</p>
      <?php elseif ($verificationSent === false): ?>
        <p class="account-auth-intro" role="status">We couldn’t send your verification email. Check the address below before trying again.</p>
      <?php else: ?>
        <p class="account-auth-intro">Use your verification link to finish setting up your account.</p>
      <?php endif; ?>

      <?php if ($verificationSent !== false): ?>
      <p class="account-auth-intro">
        <strong>
          If you do not see the email within a few minutes,
          check your Spam, Junk, or Promotions folder.
        </strong>
        Verification emails can occasionally be filtered there
        by your email provider.
      </p>
      <?php endif; ?>




    <?php endif; ?>



    <?php if ($resendCsrf !== ''): ?>
      <?php if ($verificationAddress !== ''): ?>
        <p class="account-auth-intro">
          Verification email address:
          <strong><?= htmlspecialchars($verificationAddress, ENT_QUOTES, 'UTF-8') ?></strong>
        </p>
      <?php endif; ?>
      <form action="resend-verification.php" method="post">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($resendCsrf, ENT_QUOTES, 'UTF-8') ?>">
        <button type="submit" class="primary-button"
          data-verification-resend-wait="<?= $resendWait ?>"
          <?= $resendWait > 0 ? 'disabled style="opacity: .5; cursor: not-allowed"' : '' ?>>
          Resend Verification Email<?= $resendWait > 0 ? ' (' . $resendWait . 's)' : '' ?>
        </button>
        <?php if ($resendWait > 0): ?>
          <noscript><p>Wait briefly and reload to resend.</p></noscript>
        <?php endif; ?>
      </form>
    <?php elseif ($error): ?>
      <p class="account-auth-footer"><a href="/login.php">Sign in to request a new verification link</a></p>
    <?php endif; ?>



  </section>


</main>


</body>

</html>
