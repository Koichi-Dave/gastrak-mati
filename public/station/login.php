<?php
/**
 * Gasoline Station Portal — Login
 * Authenticates against station_accounts joined 1:1 with gasoline_stations.
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 2) . '/includes/station_account_setup.php';

initSession();

if (isset($_GET['logout'])) {
    logoutPortalSession('station_user');
    redirect(BASE_URL . '/station/login.php');
}

if (!empty($_SESSION['station_user'])) {
    if (
        !empty($_SESSION['station_user']['must_complete_registration'])
        || empty($_SESSION['station_user']['onboarding_completed'])
    ) {
        redirect(BASE_URL . '/station/onboarding.php');
    }
    if (!empty($_SESSION['station_user']['must_change_password'])) {
        redirect(BASE_URL . '/station/change-password.php');
    }
    redirect(BASE_URL . '/station/index.php');
}

$pdo = getDB();
ensureStationAccountSetupColumns($pdo);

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
        $error = 'Please enter both your station email and password.';
    } else {
        try {
            $stmt = $pdo->prepare(
                'SELECT
                    sa.id AS account_id,
                    sa.station_id,
                    sa.full_name,
                    sa.email,
                    sa.password_hash,
                    sa.must_complete_registration,
                    sa.must_change_password,
                    sa.is_active AS account_active,
                    sa.failed_login_attempts,
                    sa.locked_until,
                    gs.station_name,
                    gs.brand,
                    gs.barangay,
                    gs.onboarding_completed,
                    gs.is_active AS station_active
                 FROM station_accounts sa
                 INNER JOIN gasoline_stations gs ON gs.id = sa.station_id
                 WHERE sa.email = :email
                 LIMIT 1'
            );
            $stmt->execute([':email' => $emailInput]);
            $account = $stmt->fetch();

            if (!$account) {
                $error = 'Invalid email or password.';
            } elseif (isAccountLocked($account)) {
                $mins = getRemainingLockoutMinutes($account);
                $error = "Too many failed attempts. Account locked for {$mins} minute(s).";
            } elseif (empty($account['account_active']) || empty($account['station_active'])) {
                $error = 'This station account is currently inactive. Contact BPLO Mati.';
            } elseif (!password_verify($password, (string) $account['password_hash'])) {
                $attempts = recordFailedLogin($pdo, 'station_accounts', (int) $account['account_id']);
                logActivity(
                    $pdo,
                    'station',
                    (int) $account['account_id'],
                    'STATION_LOGIN_FAILED',
                    "Failed login attempt #{$attempts} for {$emailInput}"
                );
                if ($attempts >= MAX_LOGIN_ATTEMPTS) {
                    $error = 'Maximum login attempts reached. Account locked for ' . LOCKOUT_MINUTES . ' minutes.';
                } else {
                    $remaining = MAX_LOGIN_ATTEMPTS - $attempts;
                    $error = "Invalid email or password. {$remaining} attempt(s) remaining before lockout.";
                }
            } else {
                resetLoginAttempts($pdo, 'station_accounts', (int) $account['account_id']);
                session_regenerate_id(true);

                $_SESSION['station_user'] = [
                    'account_id'           => (int) $account['account_id'],
                    'station_id'           => (int) $account['station_id'],
                    'full_name'            => $account['full_name'],
                    'email'                => $account['email'],
                    'station_name'         => $account['station_name'],
                    'brand'                => $account['brand'],
                    'barangay'             => $account['barangay'],
                    'onboarding_completed' => (int) $account['onboarding_completed'],
                    'must_complete_registration' => (int) $account['must_complete_registration'],
                    'must_change_password' => (int) $account['must_change_password'],
                ];

                logActivity(
                    $pdo,
                    'station',
                    (int) $account['account_id'],
                    'STATION_LOGIN_SUCCESS',
                    "Signed in to station #{$account['station_id']} ({$account['station_name']})"
                );

                if (
                    !empty($account['must_complete_registration'])
                    || empty($account['onboarding_completed'])
                ) {
                    redirect(BASE_URL . '/station/onboarding.php');
                }
                if (!empty($account['must_change_password'])) {
                    redirect(BASE_URL . '/station/change-password.php');
                }
                redirect(BASE_URL . '/station/index.php');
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
  <title>Station Login — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/station.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/index.php"><?= e(APP_NAME) ?> — Station Portal</a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/index.php">Public Price Board</a>
    </nav>
  </header>

  <main class="auth-wrapper">
    <div class="card">
      <h1 class="card-title">Gasoline Station Sign In</h1>
      <p class="text-muted">Authorized station representatives only (1:1 linked to licensed Mati City stations).</p>

      <?php if ($error !== null): ?>
        <div class="alert alert-danger"><?= e($error) ?></div>
      <?php endif; ?>

      <form method="post" action="">
        <?= csrfField() ?>
        <div class="form-group">
          <label class="form-label" for="email">Station Account Email</label>
          <input class="form-control" type="email" id="email" name="email" value="<?= e($emailInput) ?>" required autocomplete="username">
        </div>
        <div class="form-group">
          <label class="form-label" for="password">Password</label>
          <input class="form-control" type="password" id="password" name="password" required autocomplete="current-password">
        </div>
        <button class="btn btn-primary" type="submit" style="width:100%;">Sign In to Station Portal</button>
      </form>
    </div>
  </main>
</body>
</html>
