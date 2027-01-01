<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/branding.php';
require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/password-policy.php';
require_once dirname(__DIR__) . '/app/mail.php';

start_llama_session();

$db = db();

$config =
    llama_config();

$turnstileConfig =
    $config['turnstile']
    ?? [];

$turnstileSiteKey =
    trim(
        (string) (
            $turnstileConfig['site_key']
            ?? ''
        )
    );

$turnstileSecretKey =
    trim(
        (string) (
            $turnstileConfig['secret_key']
            ?? ''
        )
    );

$error = '';
$success = false;

$rawToken =
    trim(
        (string) (
            $_GET['token']
            ?? $_POST['token']
            ?? ''
        )
    );


function e(string $value): string
{
    return htmlspecialchars(
        $value,
        ENT_QUOTES,
        'UTF-8'
    );
}


function verify_turnstile(
    string $secretKey,
    string $token
): bool {

    if (
        $secretKey === ''
        ||
        $token === ''
    ) {
        return false;
    }

    $curl =
        curl_init(
            'https://challenges.cloudflare.com/turnstile/v0/siteverify'
        );

    if ($curl === false) {
        return false;
    }

    $fields = [
        'secret' => $secretKey,
        'response' => $token,
    ];

    $remoteIp =
        trim(
            (string) (
                $_SERVER['REMOTE_ADDR']
                ?? ''
            )
        );

    if ($remoteIp !== '') {
        $fields['remoteip'] = $remoteIp;
    }

    curl_setopt_array(
        $curl,
        [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
        ]
    );

    $response =
        curl_exec($curl);

    $status =
        (int) curl_getinfo(
            $curl,
            CURLINFO_HTTP_CODE
        );

    curl_close($curl);

    if (
        !is_string($response)
        ||
        $status !== 200
    ) {
        return false;
    }

    $result =
        json_decode(
            $response,
            true
        );

    return
        is_array($result)
        &&
        !empty($result['success']);
}


function valid_reset(
    PDO $db,
    string $rawToken
): array {

    if (
        $rawToken === ''
        ||
        !preg_match(
            '/^[a-f0-9]{64}$/',
            $rawToken
        )
    ) {
        return [];
    }


    $tokenHash =
        hash(
            'sha256',
            $rawToken
        );


    $stmt =
        $db->prepare(
            '
            SELECT
                pr.id,
                pr.user_id,
                pr.expires_at,
                u.email,
                u.status

            FROM password_resets pr

            INNER JOIN users u
              ON u.id = pr.user_id

            WHERE pr.token_hash = ?
              AND pr.used_at IS NULL
              AND pr.expires_at >
                  UTC_TIMESTAMP()

            LIMIT 1
            '
        );


    $stmt->execute([
        $tokenHash
    ]);


    $row =
        $stmt->fetch(
            PDO::FETCH_ASSOC
        );


    if (!$row) {
        return [];
    }


    if (
        in_array(
            $row['status'],
            [
                'suspended',
                'disabled',
            ],
            true
        )
    ) {
        return [];
    }


    return $row;
}


$resetRecord =
    valid_reset(
        $db,
        $rawToken
    );

$privilegedPassword = $resetRecord && llama_mfa_role_requires_mfa((int) $resetRecord['user_id'],$db);
$passwordMinimum = llama_password_min_length($privilegedPassword);

if (
    $_SERVER['REQUEST_METHOD']
    === 'POST'
) {

    $password =
        (string) (
            $_POST['password']
            ?? ''
        );

    $confirmPassword =
        (string) (
            $_POST['confirm_password']
            ?? ''
        );


    $turnstileToken =
        trim(
            (string) (
                $_POST['cf-turnstile-response']
                ?? ''
            )
        );


    if (!$resetRecord) {

        $error =
            'This password reset link is invalid or has expired.';

    } elseif (
        $turnstileSiteKey === ''
        ||
        $turnstileSecretKey === ''
    ) {

        $error =
            'Security verification is temporarily unavailable.';

    } elseif (
        !verify_turnstile(
            $turnstileSecretKey,
            $turnstileToken
        )
    ) {

        $error =
            'Please complete the security check and try again.';

    } elseif (
        ($passwordError = llama_password_policy_error($password,$privilegedPassword)) !== null
    ) {

        $error = $passwordError;

    } elseif (
        $password !==
        $confirmPassword
    ) {

        $error =
            'The passwords do not match.';

    } else {

        try {

            $db->beginTransaction();


            /*
             * Lock and re-check the token so two
             * simultaneous requests cannot use it.
             */

            $tokenHash =
                hash(
                    'sha256',
                    $rawToken
                );


            $lockStmt =
                $db->prepare(
                    '
                    SELECT
                        id,
                        user_id

                    FROM password_resets

                    WHERE token_hash = ?
                      AND used_at IS NULL
                      AND expires_at >
                          UTC_TIMESTAMP()

                    LIMIT 1

                    FOR UPDATE
                    '
                );


            $lockStmt->execute([
                $tokenHash
            ]);


            $lockedReset =
                $lockStmt->fetch(
                    PDO::FETCH_ASSOC
                );


            if (!$lockedReset) {

                throw new RuntimeException(
                    'Reset token is no longer valid.'
                );
            }


            // Serialize password replacement and privileged-role promotion on the same user row.
            $userLock = $db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
            $userLock->execute([$lockedReset['user_id']]);
            if (!$userLock->fetchColumn()) throw new RuntimeException('Account no longer exists.');
            $privilegedPassword = llama_mfa_role_requires_mfa((int) $lockedReset['user_id'],$db);
            $passwordMinimum = llama_password_min_length($privilegedPassword);
            if (($passwordError = llama_password_policy_error($password,$privilegedPassword)) !== null) {
                throw new InvalidArgumentException($passwordError);
            }
            $adminPasswordFlag = llama_password_admin_flag_available($db);

            $passwordHash =
                password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );


            if ($passwordHash === false) {

                throw new RuntimeException(
                    'Password hashing failed.'
                );
            }


            $passwordStmt =
                $db->prepare(
                    '
                    UPDATE users

                    SET password_hash = ?' . ($adminPasswordFlag ? ', password_admin_ready = ?' : '') . '

                    WHERE id = ?
                    '
                );


            $passwordStmt->execute([
                $passwordHash,
                ...($adminPasswordFlag ? [(int) llama_password_admin_ready($password)] : []),
                $lockedReset[
                    'user_id'
                ],
            ]);


            /*
             * Mark every outstanding reset for this
             * user as used. Old links stop working.
             */

            $usedStmt =
                $db->prepare(
                    '
                    UPDATE password_resets

                    SET used_at =
                        UTC_TIMESTAMP()

                    WHERE user_id = ?
                      AND used_at IS NULL
                    '
                );


            $usedStmt->execute([
                $lockedReset[
                    'user_id'
                ]
            ]);


            /*
             * Revoke every real persistent-login token.
             *
             * Llama Scout authentication uses user_remember_tokens.
             * Deleting from the old "sessions" table did not revoke
             * Remember Me cookies and could allow a stolen persistent
             * login to survive a password change.
             */

            $rememberStmt =
                $db->prepare(
                    '
                    DELETE FROM user_remember_tokens

                    WHERE user_id = ?
                    '
                );


            $rememberStmt->execute([
                $lockedReset[
                    'user_id'
                ]
            ]);


            $db->commit();

            /*
             * If the person changing the password happens to have a
             * Remember Me cookie in this browser, remove its client-side
             * copy as well. Other browsers have already been invalidated
             * server-side by deleting their token rows.
             */
            clear_remember_cookie();

            try {
                send_password_changed_email(
                    $db,
                    (int) $lockedReset['user_id']
                );
            } catch (Throwable $emailException) {
                error_log(
                    'Llama Scout password-changed email error: '
                    . $emailException->getMessage()
                );
            }

            $success = true;
            $resetRecord = [];


        } catch (
            Throwable $exception
        ) {

            if (
                $db->inTransaction()
            ) {
                $db->rollBack();
            }


            error_log(
                'Llama Scout password reset error: ' .
                $exception->getMessage()
            );


            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage()
                : 'Your password could not be changed. Please request a new reset link and try again.';
        }
    }
}


$tokenValid =
    !empty(
        $resetRecord
    );

?>
<!doctype html>

<html lang="en">

<head>

<link rel="icon" type="image/svg+xml" href="https://llamascout.com/images/brand/keyline-primary-pin.svg">
<link rel="icon" type="image/x-icon" href="https://llamascout.com/favicon.ico" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="https://llamascout.com/favicon-32x32.png">
<link rel="icon" type="image/png" sizes="16x16" href="https://llamascout.com/favicon-16x16.png">
<link rel="apple-touch-icon" sizes="180x180" href="https://llamascout.com/apple-touch-icon.png">
<link rel="manifest" href="https://llamascout.com/site.webmanifest">
<meta name="theme-color" content="#0A3D25">

<meta charset="utf-8">

<meta
  name="viewport"
  content="width=device-width, initial-scale=1"
>

<title>
  Choose New Password | Llama Scout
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

<script
  src="https://challenges.cloudflare.com/turnstile/v0/api.js"
  async
  defer
></script>

</head>

<body>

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


    <?php if ($success): ?>

      <h1>
        Password changed
      </h1>

      <div
        class="account-success"
        role="status"
      >

        Your password has been updated.
        You can now log in with your new
        password.

      </div>

      <p class="account-auth-footer">

        <a href="login.php">
          Log In
        </a>

      </p>


    <?php elseif (!$tokenValid): ?>

      <h1>
        Reset link expired
      </h1>

      <div
        class="account-error"
        role="alert"
      >

        This password reset link is invalid,
        expired, or has already been used.

      </div>

      <p class="account-auth-footer">

        <a href="forgot-password.php">
          Request a new reset link
        </a>

      </p>


    <?php else: ?>

      <h1>
        Choose a new password
      </h1>

      <p class="account-auth-intro">

        Enter a new password for your
        Llama Scout account. Use at least
        <?= $passwordMinimum ?> characters. Use at least 16 if you are preparing for an Admin role.

      </p>


      <?php if ($error): ?>

        <div
          class="account-error"
          role="alert"
        >
          <?= e($error) ?>
        </div>

      <?php endif; ?>


      <form method="post">

        <input
          type="hidden"
          name="token"
          value="<?= e(
              $rawToken
          ) ?>"
        >


        <div class="account-field">

          <label for="password">
            New Password
          </label>

          <input
            id="password"
            name="password"
            type="password"
            autocomplete="new-password"
            minlength="<?= $passwordMinimum ?>"
            required
          >

        </div>


        <div class="account-field">

          <label for="confirm-password">
            Confirm New Password
          </label>

          <input
            id="confirm-password"
            name="confirm_password"
            type="password"
            autocomplete="new-password"
            minlength="<?= $passwordMinimum ?>"
            required
          >

        </div>


        <?php if (
            $turnstileSiteKey !== ''
        ): ?>

          <div
            class="cf-turnstile"
            data-sitekey="<?= e(
                $turnstileSiteKey
            ) ?>"
            data-theme="dark"
            style="margin:18px 0;"
          ></div>

        <?php endif; ?>


        <button
          type="submit"
          class="account-submit"
        >
          Change Password
        </button>

      </form>

    <?php endif; ?>


  </section>

</main>

</body>

</html>
