<?php
/**
 * BPLO Admin & Regulatory Portal — Login
 * Authenticates against bplo_users.
 * Owner: Developer 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';

initSession();

if (isset($_GET['logout'])) {
    logoutPortalSession('bplo_user');
    redirect(BASE_URL . '/bplo/login.php');
}

if (!empty($_SESSION['bplo_user'])) {
    if (!empty($_SESSION['bplo_user']['must_change_password'])) {
        redirect(BASE_URL . '/bplo/change-password.php');
    }
    redirect(BASE_URL . '/bplo/index.php');
}

$error = null;
$emailInput = '';

if (!empty($_SESSION['_session_expired'])) {
    unset($_SESSION['_session_expired']);
    $error = 'Your session expired after 30 minutes of inactivity. Please sign in again.';
}

if (isPost()) {
    $emailInput = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $token = $_POST['csrf_token'] ?? null;

    if (!verifyCsrfToken($token)) {
        $error = 'Invalid security token. Please refresh the page and try again.';
    } elseif ($emailInput === '' || $password === '') {
        $error = 'Please enter both your BPLO email and password.';
    } else {
        try {
            $pdo = getDB();
            $stmt = $pdo->prepare(
                'SELECT id, full_name, email, password_hash, role, must_change_password, is_active,
                        failed_login_attempts, locked_until
                 FROM bplo_users
                 WHERE email = :email
                 LIMIT 1'
            );
            $stmt->execute([':email' => $emailInput]);
            $user = $stmt->fetch();

            if (!$user) {
                $error = 'Invalid email or password.';
            } elseif (isAccountLocked($user)) {
                $mins = getRemainingLockoutMinutes($user);
                $error = "Too many failed attempts. Account locked for {$mins} minute(s).";
            } elseif (empty($user['is_active'])) {
                $error = 'This BPLO account is deactivated.';
            } elseif (!password_verify($password, (string) $user['password_hash'])) {
                $attempts = recordFailedLogin($pdo, 'bplo_users', (int) $user['id']);
                logActivity(
                    $pdo,
                    'bplo_user',
                    (int) $user['id'],
                    'BPLO_LOGIN_FAILED',
                    "Failed login attempt #{$attempts} for {$emailInput}"
                );
                if ($attempts >= MAX_LOGIN_ATTEMPTS) {
                    $error = 'Maximum login attempts reached. Account locked for ' . LOCKOUT_MINUTES . ' minutes.';
                } else {
                    $remaining = MAX_LOGIN_ATTEMPTS - $attempts;
                    $error = "Invalid email or password. {$remaining} attempt(s) remaining before lockout.";
                }
            } else {
                resetLoginAttempts($pdo, 'bplo_users', (int) $user['id']);
                session_regenerate_id(true);

                $_SESSION['bplo_user'] = [
                    'id'                   => (int) $user['id'],
                    'full_name'            => $user['full_name'],
                    'email'                => $user['email'],
                    'role'                 => $user['role'],
                    'must_change_password' => (int) $user['must_change_password'],
                ];

                logActivity(
                    $pdo,
                    'bplo_user',
                    (int) $user['id'],
                    'BPLO_LOGIN_SUCCESS',
                    "BPLO user {$user['email']} ({$user['role']}) signed in."
                );

                if (!empty($user['must_change_password'])) {
                    redirect(BASE_URL . '/bplo/change-password.php');
                }
                redirect(BASE_URL . '/bplo/index.php');
            }
        } catch (Throwable $e) {
            $error = 'Unable to connect to the database. Verify .env and MySQL setup.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>BPLO Login — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
</head>
<body class="bplo-body">
  <div class="bplo-login">

    <aside class="bplo-login-aside">
      <div class="bplo-login-brand">
        <span class="bplo-brand-mark" aria-hidden="true"><i class="bi bi-fuel-pump-fill"></i></span>
        <span class="bplo-brand-text">
          <span class="bplo-brand-title"><?= e(APP_NAME) ?></span>
          <span class="bplo-brand-sub">BPLO Regulatory Portal</span>
        </span>
      </div>

      <div class="bplo-login-hero">
        <h1 class="bplo-login-title">Fuel price compliance for Mati City</h1>
        <p class="bplo-login-lead">Monitor station price submissions, review discrepancy reports and keep the city's fuel prices transparent.</p>
        <ul class="bplo-login-points">
          <li><i class="bi bi-check2-circle" aria-hidden="true"></i><span>Track which stations have updated their prices</span></li>
          <li><i class="bi bi-check2-circle" aria-hidden="true"></i><span>Investigate and resolve discrepancy reports</span></li>
          <li><i class="bi bi-check2-circle" aria-hidden="true"></i><span>Generate monitoring reports for the city</span></li>
        </ul>
      </div>

      <div class="bplo-login-foot">City Government of Mati &middot; Business Permits &amp; Licensing Office</div>
    </aside>

    <main class="bplo-login-main">
      <div class="bplo-login-top">
        <a class="bplo-login-toplink" href="<?= e(BASE_URL) ?>/index.php"><i class="bi bi-arrow-left" aria-hidden="true"></i>Public Price Board</a>
      </div>

      <div class="bplo-login-box">
        <h2 class="bplo-login-heading">BPLO Staff Sign In</h2>
        <p class="bplo-login-sub">City Government of Mati — Business Permits &amp; Licensing Office.</p>

        <?php if ($error !== null): ?>
          <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" action="" id="bploLoginForm">
          <?= csrfField() ?>

          <div class="bplo-field">
            <label class="bplo-label" for="email">BPLO Email</label>
            <input class="bplo-input" type="email" id="email" name="email" value="<?= e($emailInput) ?>" required autocomplete="username" autofocus>
          </div>

          <div class="bplo-field">
            <label class="bplo-label" for="password">Password</label>
            <div class="bplo-input-wrap">
              <input class="bplo-input" type="password" id="password" name="password" required autocomplete="current-password">
              <button type="button" class="bplo-input-toggle" id="bploPwToggle" aria-label="Show password">
                <i class="bi bi-eye" aria-hidden="true"></i>
              </button>
            </div>
          </div>

          <button class="bplo-login-submit" type="submit" id="bploLoginBtn">Sign In to BPLO Portal</button>
        </form>
      </div>

      <div class="bplo-login-copy">Authorized BPLO personnel only. Activity on this portal is logged.</div>
    </main>

  </div>

  <script>
    (function () {
      var pw = document.getElementById('password');
      var toggle = document.getElementById('bploPwToggle');
      var form = document.getElementById('bploLoginForm');
      var btn = document.getElementById('bploLoginBtn');

      if (pw && toggle) {
        toggle.addEventListener('click', function () {
          var show = pw.type === 'password';
          pw.type = show ? 'text' : 'password';
          toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
          toggle.querySelector('i').className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
        });
      }

      if (form && btn) {
        form.addEventListener('submit', function () {
          btn.disabled = true;
          btn.textContent = 'Signing in...';
        });
      }
    })();
  </script>
</body>
</html>