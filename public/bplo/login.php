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
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/index.php"><?= e(APP_NAME) ?> — BPLO Regulatory Portal</a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/index.php">Public Price Board</a>
    </nav>
  </header>

  <main class="auth-wrapper">
    <div class="card">
      <h1 class="card-title">BPLO Staff Sign In</h1>
      <p class="text-muted">City Government of Mati — Business Permits &amp; Licensing Office.</p>

      <?php if ($error !== null): ?>
        <div class="alert alert-danger"><?= e($error) ?></div>
      <?php endif; ?>

      <form method="post" action="">
        <?= csrfField() ?>
        <div class="form-group">
          <label class="form-label" for="email">BPLO Email</label>
          <input class="form-control" type="email" id="email" name="email" value="<?= e($emailInput) ?>" required autocomplete="username">
        </div>
        <div class="form-group">
          <label class="form-label" for="password">Password</label>
          <input class="form-control" type="password" id="password" name="password" required autocomplete="current-password">
        </div>
        <button class="btn btn-primary" type="submit" style="width:100%;">Sign In to BPLO Portal</button>
      </form>
    </div>
  </main>
</body>
</html>
