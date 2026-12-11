<?php
/**
 * Unified Staff & Station Manager Login Portal
 * Authenticates BPLO users (bplo_users) and Station Managers (station_accounts)
 * in a single interface without altering the Public / Motorist portal or routes.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/audit_logger.php';
require_once dirname(__DIR__) . '/includes/cookies.php';
require_once dirname(__DIR__) . '/includes/station_account_setup.php';

initSession();

const UNIFIED_VALID_ROLES = ['bplo', 'station'];

/**
 * Resolve the destination URL for an authenticated BPLO session.
 */
function resolveBploDestination(array $bploUser): string
{
    if (!empty($bploUser['must_change_password'])) {
        return BASE_URL . '/bplo/change-password.php';
    }
    return BASE_URL . '/bplo/index.php';
}

/**
 * Resolve the destination URL for an authenticated Station Manager session.
 */
function resolveStationDestination(array $stationUser): string
{
    if (
        !empty($stationUser['must_complete_registration'])
        || empty($stationUser['onboarding_completed'])
    ) {
        return BASE_URL . '/station/onboarding.php';
    }
    if (!empty($stationUser['must_change_password'])) {
        return BASE_URL . '/station/change-password.php';
    }
    return BASE_URL . '/station/index.php';
}

// Handle explicit logout requests routed through unified login
if (isset($_GET['logout'])) {
    $logoutTarget = strtolower(trim((string) $_GET['logout']));
    if ($logoutTarget === 'bplo') {
        if (!empty($_SESSION['bplo_user']) && is_array($_SESSION['bplo_user'])) {
            $bploUserId = (int) ($_SESSION['bplo_user']['id'] ?? 0);
            $bploEmail = (string) ($_SESSION['bplo_user']['email'] ?? '');
            if ($bploUserId > 0) {
                try {
                    logActivity(
                        getDB(),
                        'bplo_user',
                        $bploUserId,
                        'BPLO Logout',
                        $bploEmail !== '' ? "BPLO user {$bploEmail} signed out." : 'BPLO user signed out.'
                    );
                } catch (Throwable) {
                    // Proceed with session termination even if audit logging fails.
                }
            }
        }
        unset($_SESSION['must_change_password']);
        logoutPortalSession('bplo_user');
        redirect(BASE_URL . '/login.php?role=bplo&logged_out=1');
    }

    if ($logoutTarget === 'station') {
        logoutPortalSession('station_user');
        redirect(BASE_URL . '/login.php?role=station&logged_out=1');
    }
}

$requestedRoleParam = strtolower(trim((string) ($_GET['role'] ?? '')));
$hasExplicitRoleParam = in_array($requestedRoleParam, UNIFIED_VALID_ROLES, true);

// Redirect already-authenticated sessions to their portal entry points
if (!isPost()) {
    if ($requestedRoleParam === 'bplo' && !empty($_SESSION['bplo_user']) && is_array($_SESSION['bplo_user'])) {
        redirect(resolveBploDestination($_SESSION['bplo_user']));
    }
    if ($requestedRoleParam === 'station' && !empty($_SESSION['station_user']) && is_array($_SESSION['station_user'])) {
        redirect(resolveStationDestination($_SESSION['station_user']));
    }
    if (!$hasExplicitRoleParam) {
        $hasBplo = !empty($_SESSION['bplo_user']) && is_array($_SESSION['bplo_user']);
        $hasStation = !empty($_SESSION['station_user']) && is_array($_SESSION['station_user']);
        $lastPortal = getLastPortalHint();

        if ($hasBplo && (!$hasStation || $lastPortal === 'bplo')) {
            redirect(resolveBploDestination($_SESSION['bplo_user']));
        }
        if ($hasStation) {
            redirect(resolveStationDestination($_SESSION['station_user']));
        }
    }
}

$remembered = getRememberedLogin();
$selectedRole = $hasExplicitRoleParam
    ? $requestedRoleParam
    : ($remembered['role'] ?? 'bplo');

$error = null;
$notice = null;
$emailInput = '';
$rememberChecked = false;

if (!empty($_GET['logged_out'])) {
    $notice = 'You have been signed out safely.';
}

if (!empty($_SESSION['_session_expired'])) {
    unset($_SESSION['_session_expired']);
    $error = 'Your session expired after 30 minutes of inactivity. Please sign in again.';
}

if (!isPost() && $remembered['email'] !== null && $remembered['role'] === $selectedRole) {
    $emailInput = $remembered['email'];
    $rememberChecked = true;
}

if (isPost()) {
    $postedRole = strtolower(trim((string) ($_POST['login_role'] ?? 'bplo')));
    $selectedRole = in_array($postedRole, UNIFIED_VALID_ROLES, true) ? $postedRole : 'bplo';
    $emailInput = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $rememberChecked = !empty($_POST['remember_me']);
    $token = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null;

    if (!verifyCsrfToken($token)) {
        $error = 'Invalid security token. Please refresh the page and try again.';
    } elseif ($emailInput === '' || $password === '') {
        $error = 'Please enter both your email address and password.';
    } else {
        try {
            // --- Server-side rate limit (email + IP + role) before any credential check ---
            $pdo = getDB();
            $clientIp = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
            $rateLimitRole = ($selectedRole === 'station') ? 'station_manager' : 'bplo';
            $rateLimit = checkLoginRateLimit($pdo, $emailInput, $clientIp, $rateLimitRole);

            if ($rateLimit !== null) {
                $mins = getLoginLockoutRemainingMinutes($rateLimit);
                $error = "Too many failed login attempts from this address. Try again in {$mins} minute(s).";
            } elseif ($selectedRole === 'bplo') {
                $stmt = $pdo->prepare(
                    'SELECT id, full_name, email, password_hash, role, must_change_password, is_active,
                            failed_login_attempts, locked_until
                     FROM bplo_users
                     WHERE email = :email
                     LIMIT 1'
                );
                $stmt->execute([':email' => $emailInput]);
                $user = $stmt->fetch();

                $allowedBploRoles = ['super_admin', 'inspector', 'analyst'];
                if (!$user || !in_array((string) $user['role'], $allowedBploRoles, true)) {
                    recordLoginAttempt($pdo, $emailInput, $clientIp, $rateLimitRole, false);
                    $postFailLock = checkLoginRateLimit($pdo, $emailInput, $clientIp, $rateLimitRole);
                    if ($postFailLock !== null) {
                        $mins = getLoginLockoutRemainingMinutes($postFailLock);
                        $error = "Too many failed login attempts from this address. Try again in {$mins} minute(s).";
                    } else {
                        $error = 'Invalid email or password.';
                    }
                } elseif (isAccountLocked($user)) {
                    $mins = getRemainingLockoutMinutes($user);
                    $error = "Too many failed attempts. Account locked for {$mins} minute(s).";
                } elseif (empty($user['is_active'])) {
                    $error = 'This BPLO account is deactivated.';
                } elseif (!password_verify($password, (string) $user['password_hash'])) {
                    $attempts = recordFailedLogin($pdo, 'bplo_users', (int) $user['id']);
                    recordLoginAttempt($pdo, $emailInput, $clientIp, $rateLimitRole, false);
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
                    recordLoginAttempt($pdo, $emailInput, $clientIp, $rateLimitRole, true);
                    session_regenerate_id(true);

                    $_SESSION['bplo_user'] = [
                        'id'                   => (int) $user['id'],
                        'full_name'            => $user['full_name'],
                        'email'                => $user['email'],
                        'role'                 => $user['role'],
                        'must_change_password' => (int) $user['must_change_password'],
                    ];

                    setLastPortalHint('bplo');
                    setRememberedLogin($rememberChecked, 'bplo', (string) $user['email']);

                    logActivity(
                        $pdo,
                        'bplo_user',
                        (int) $user['id'],
                        'BPLO_LOGIN_SUCCESS',
                        "BPLO user {$user['email']} ({$user['role']}) signed in."
                    );

                    redirect(resolveBploDestination($_SESSION['bplo_user']));
                }
            } else {
                ensureStationAccountSetupColumns($pdo);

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
                    recordLoginAttempt($pdo, $emailInput, $clientIp, $rateLimitRole, false);
                    $postFailLock = checkLoginRateLimit($pdo, $emailInput, $clientIp, $rateLimitRole);
                    if ($postFailLock !== null) {
                        $mins = getLoginLockoutRemainingMinutes($postFailLock);
                        $error = "Too many failed login attempts from this address. Try again in {$mins} minute(s).";
                    } else {
                        $error = 'Invalid email or password.';
                    }
                } elseif (isAccountLocked($account)) {
                    $mins = getRemainingLockoutMinutes($account);
                    $error = "Too many failed attempts. Account locked for {$mins} minute(s).";
                } elseif (empty($account['account_active']) || empty($account['station_active'])) {
                    $error = 'This station account is currently inactive. Contact BPLO Mati.';
                } elseif (!password_verify($password, (string) $account['password_hash'])) {
                    $attempts = recordFailedLogin($pdo, 'station_accounts', (int) $account['account_id']);
                    recordLoginAttempt($pdo, $emailInput, $clientIp, $rateLimitRole, false);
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
                    recordLoginAttempt($pdo, $emailInput, $clientIp, $rateLimitRole, true);
                    session_regenerate_id(true);

                    $_SESSION['station_user'] = [
                        'account_id'                 => (int) $account['account_id'],
                        'station_id'                 => (int) $account['station_id'],
                        'full_name'                  => $account['full_name'],
                        'email'                      => $account['email'],
                        'station_name'               => $account['station_name'],
                        'brand'                      => $account['brand'],
                        'barangay'                   => $account['barangay'],
                        'onboarding_completed'       => (int) $account['onboarding_completed'],
                        'must_complete_registration' => (int) $account['must_complete_registration'],
                        'must_change_password'       => (int) $account['must_change_password'],
                    ];

                    setLastPortalHint('station');
                    setRememberedLogin($rememberChecked, 'station', (string) $account['email']);

                    logActivity(
                        $pdo,
                        'station',
                        (int) $account['account_id'],
                        'STATION_LOGIN_SUCCESS',
                        "Signed in to station #{$account['station_id']} ({$account['station_name']})"
                    );

                    redirect(resolveStationDestination($_SESSION['station_user']));
                }
            }
        } catch (Throwable) {
            $error = 'Unable to connect to the database. Verify .env and MySQL setup.';
        }
    }
}

$loginCssVersion = (string) (@filemtime(ROOT_PATH . '/assets/css/login.css') ?: '1');
$rememberedRoleAttr = (string) ($remembered['role'] ?? '');
$rememberedEmailAttr = (string) ($remembered['email'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Login — <?= e(APP_NAME) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Google+Sans:wght@400;500;600;700&display=swap">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/login.css?v=<?= e($loginCssVersion) ?>">
</head>
<body class="unified-login-page">
  <div class="login-bg-layer" aria-hidden="true"></div>
  <div class="login-bg-overlay" aria-hidden="true"></div>

  <main class="login-stage">
    <section class="login-brand-panel" aria-label="GasTrak Mati Overview">
      <img
        class="brand-seal"
        src="<?= e(ASSETS_URL) ?>/img/mati-logo.png"
        alt="Official Seal of the City of Mati"
      >
      <h1 class="brand-title">
        <span class="brand-title-white">GASTRAK</span> <span class="brand-title-gold">MATI</span>
      </h1>
      <p class="brand-subtitle">Unified Fuel Price Monitoring &amp; Regulatory System</p>
      <div class="brand-location-pill">City of Mati, Davao Oriental</div>
    </section>

    <section class="login-card" aria-label="Portal Sign In">
      <h2 class="login-card-title">GasTrak Mati Portal</h2>
      <p class="login-card-subtitle">Welcome back!</p>

      <div class="role-tabs" role="tablist" aria-label="Select Account Role">
        <button
          type="button"
          class="role-tab<?= $selectedRole === 'bplo' ? ' is-active' : '' ?>"
          id="tabBplo"
          role="tab"
          data-role="bplo"
          aria-selected="<?= $selectedRole === 'bplo' ? 'true' : 'false' ?>"
        >BPLO</button>
        <button
          type="button"
          class="role-tab<?= $selectedRole === 'station' ? ' is-active' : '' ?>"
          id="tabStation"
          role="tab"
          data-role="station"
          aria-selected="<?= $selectedRole === 'station' ? 'true' : 'false' ?>"
        >STATION MANAGER</button>
      </div>

      <?php if ($error !== null): ?>
        <div class="login-alert login-alert-danger" role="alert"><?= e($error) ?></div>
      <?php elseif ($notice !== null): ?>
        <div class="login-alert login-alert-info" role="status"><?= e($notice) ?></div>
      <?php endif; ?>

      <form
        method="post"
        action=""
        id="unifiedLoginForm"
        data-remembered-role="<?= e($rememberedRoleAttr) ?>"
        data-remembered-email="<?= e($rememberedEmailAttr) ?>"
      >
        <?= csrfField() ?>
        <input type="hidden" name="login_role" id="loginRoleInput" value="<?= e($selectedRole) ?>">

        <div class="form-field">
          <label class="form-label" for="email">Email Address</label>
          <input
            class="form-input"
            type="email"
            id="email"
            name="email"
            value="<?= e($emailInput) ?>"
            placeholder="<?= $selectedRole === 'station' ? 'station@gastrak.mati' : 'bplo.admin@mati.gov.ph' ?>"
            required
            autocomplete="username"
            autofocus
          >
        </div>

        <div class="form-field">
          <label class="form-label" for="password">Password</label>
          <div class="password-wrap">
            <input
              class="form-input"
              type="password"
              id="password"
              name="password"
              placeholder="Enter your password"
              required
              autocomplete="current-password"
            >
            <button
              type="button"
              class="pw-toggle-btn"
              id="pwToggleBtn"
              aria-label="Show password"
              aria-pressed="false"
            >
              <svg id="eyeShowIcon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                <circle cx="12" cy="12" r="3"/>
              </svg>
              <svg id="eyeHideIcon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden>
                <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/>
                <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/>
                <line x1="1" y1="1" x2="23" y2="23"/>
              </svg>
            </button>
          </div>
        </div>

        <button class="login-submit-btn" type="submit" id="loginSubmitBtn">LOGIN</button>

        <div class="remember-row">
          <label class="remember-label" for="rememberMe">
            <input
              class="remember-checkbox"
              type="checkbox"
              id="rememberMe"
              name="remember_me"
              value="1"
              <?= $rememberChecked ? 'checked' : '' ?>
            >
            <span>Remember me</span>
          </label>
        </div>
      </form>

      <footer class="login-card-footer">
        Need assistance? Contact BPLO Support | City of Mati
      </footer>
    </section>
  </main>

  <script>
    (function () {
      var form = document.getElementById('unifiedLoginForm');
      var roleInput = document.getElementById('loginRoleInput');
      var emailInput = document.getElementById('email');
      var rememberCheckbox = document.getElementById('rememberMe');
      var tabs = document.querySelectorAll('.role-tab[data-role]');
      var pwInput = document.getElementById('password');
      var pwToggleBtn = document.getElementById('pwToggleBtn');
      var eyeShowIcon = document.getElementById('eyeShowIcon');
      var eyeHideIcon = document.getElementById('eyeHideIcon');
      var submitBtn = document.getElementById('loginSubmitBtn');

      var rememberedRole = form ? (form.getAttribute('data-remembered-role') || '') : '';
      var rememberedEmail = form ? (form.getAttribute('data-remembered-email') || '') : '';
      var placeholders = {
        bplo: 'bplo.admin@mati.gov.ph',
        station: 'station@gastrak.mati'
      };

      function activateRole(role) {
        if (role !== 'bplo' && role !== 'station') return;

        if (roleInput) {
          roleInput.value = role;
        }

        tabs.forEach(function (tab) {
          var isSelected = tab.getAttribute('data-role') === role;
          tab.classList.toggle('is-active', isSelected);
          tab.setAttribute('aria-selected', isSelected ? 'true' : 'false');
        });

        if (emailInput) {
          emailInput.placeholder = placeholders[role] || 'Enter your email address';
          if (rememberedEmail !== '' && role === rememberedRole && emailInput.value === '') {
            emailInput.value = rememberedEmail;
            if (rememberCheckbox) rememberCheckbox.checked = true;
          } else if (rememberedEmail !== '' && role !== rememberedRole && emailInput.value === rememberedEmail) {
            emailInput.value = '';
            if (rememberCheckbox) rememberCheckbox.checked = false;
          }
        }
      }

      tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
          activateRole(tab.getAttribute('data-role'));
        });
      });

      if (pwInput && pwToggleBtn && eyeShowIcon && eyeHideIcon) {
        pwToggleBtn.addEventListener('click', function () {
          var isHidden = pwInput.type === 'password';
          pwInput.type = isHidden ? 'text' : 'password';
          pwToggleBtn.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
          pwToggleBtn.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
          eyeShowIcon.hidden = isHidden;
          eyeHideIcon.hidden = !isHidden;
        });
      }

      if (form && submitBtn) {
        form.addEventListener('submit', function () {
          submitBtn.disabled = true;
          submitBtn.textContent = 'LOGGING IN...';
        });
      }
    })();
  </script>
</body>
</html>
