<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once __DIR__ . '/_helpers.php';

initSession();
$pdo = getDB();

const MOTORIST_MAX_ATTEMPTS = 5;
const MOTORIST_LOCKOUT_SECONDS = 900; // 15 minutes

/**
 * Tracks failed login attempts per session/IP to block brute-force & non-existent email spamming.
 */
function getLoginRateLimitState(): array
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $bucketKey = '_motorist_rl_' . hash('sha256', $ip);

    if (!isset($_SESSION[$bucketKey]) || !is_array($_SESSION[$bucketKey])) {
        $_SESSION[$bucketKey] = [
            'attempts'     => 0,
            'locked_until' => 0,
            'last_attempt' => 0,
        ];
    }

    $state = &$_SESSION[$bucketKey];
    $now = time();

    if ($state['locked_until'] > 0 && $now >= $state['locked_until']) {
        $state['attempts'] = 0;
        $state['locked_until'] = 0;
    }

    return $state;
}

function recordSessionFailedAttempt(): array
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $bucketKey = '_motorist_rl_' . hash('sha256', $ip);
    $state = getLoginRateLimitState();
    $now = time();

    // Reset counter if last failure was more than 15 minutes ago
    if ($state['last_attempt'] > 0 && ($now - $state['last_attempt']) > MOTORIST_LOCKOUT_SECONDS) {
        $state['attempts'] = 0;
    }

    $state['attempts']++;
    $state['last_attempt'] = $now;

    if ($state['attempts'] >= MOTORIST_MAX_ATTEMPTS) {
        $state['locked_until'] = $now + MOTORIST_LOCKOUT_SECONDS;
    }

    $_SESSION[$bucketKey] = $state;
    return $state;
}

function clearSessionRateLimit(): void
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $bucketKey = '_motorist_rl_' . hash('sha256', $ip);
    unset($_SESSION[$bucketKey]);
}

function checkRegisterAntiSpam(): ?string
{
    $now = time();
    if (!isset($_SESSION['_motorist_reg_rl']) || !is_array($_SESSION['_motorist_reg_rl'])) {
        $_SESSION['_motorist_reg_rl'] = [];
    }

    // Keep only timestamps within the last 15 minutes
    $_SESSION['_motorist_reg_rl'] = array_values(array_filter(
        $_SESSION['_motorist_reg_rl'],
        static fn ($ts): bool => ($now - (int) $ts) < MOTORIST_LOCKOUT_SECONDS
    ));

    if (count($_SESSION['_motorist_reg_rl']) >= 3) {
        return 'Too many account creation attempts. Please wait 15 minutes before trying again.';
    }

    return null;
}

function recordRegisterAttempt(): void
{
    if (!isset($_SESSION['_motorist_reg_rl']) || !is_array($_SESSION['_motorist_reg_rl'])) {
        $_SESSION['_motorist_reg_rl'] = [];
    }
    $_SESSION['_motorist_reg_rl'][] = time();
}

if (isset($_GET['logout'])) {
    $current = $_SESSION['motorist_user'] ?? null;
    if ($current && !empty($current['id'])) {
        logActivity(
            $pdo,
            'motorist',
            (int) $current['id'],
            'MOTORIST_LOGOUT',
            'Motorist signed out.'
        );
    }
    logoutPortalSession('motorist_user');
    setFlash('success', 'You have been signed out safely.');
    redirect(BASE_URL . '/motorist/auth.php');
}

$nextRaw = $_POST['next'] ?? $_GET['next'] ?? '';
$safeNext = safeMotoristRedirectTarget(is_string($nextRaw) ? $nextRaw : null, BASE_URL . '/index.php');

if (!empty($_SESSION['motorist_user'])) {
    redirect($safeNext);
}

$activeTab = ($_GET['tab'] ?? '') === 'register' ? 'register' : 'login';
$errors = [];
$loginEmail = '';
$regValues = [
    'full_name'    => '',
    'email'        => '',
    'phone'        => '',
    'vehicle_type' => '',
];

$vehicleOptions = [
    'Motorcycle (100cc - 150cc)',
    'Motorcycle (155cc+)',
    'Tricycle / Bajaj',
    'Sedan / Hatchback',
    'SUV / Crossover',
    'Pickup / Van / Utility',
    'Public Utility Vehicle',
    'Other',
];

$rlState = getLoginRateLimitState();
$isSessionLocked = ($rlState['locked_until'] > time());
$sessionLockMins = $isSessionLocked ? (int) ceil(($rlState['locked_until'] - time()) / 60) : 0;

if (isPost()) {
    $formAction = (string) ($_POST['form_action'] ?? 'login');
    $activeTab = $formAction === 'register' ? 'register' : 'login';

    // Honeypot anti-spam trap (bots fill hidden fields)
    if (trim((string) ($_POST['website_url'] ?? '')) !== '') {
        $errors[] = 'Automated submission blocked.';
    } elseif (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your security token expired or is invalid. Please try again.';
    } elseif ($formAction === 'login') {
        if ($isSessionLocked) {
            $errors[] = sprintf(
                'Too many failed sign-in attempts (5/5). Please wait %d minute(s) before trying again.',
                $sessionLockMins
            );
        } else {
            $loginEmail = strtolower(trim((string) ($_POST['email'] ?? '')));
            $password = (string) ($_POST['password'] ?? '');

            if ($loginEmail === '' || !filter_var($loginEmail, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Please enter a valid email address.';
            }
            if ($password === '') {
                $errors[] = 'Please enter your password.';
            }

            if (empty($errors)) {
                $stmt = $pdo->prepare(
                    'SELECT id, full_name, email, phone, vehicle_type, password_hash,
                            is_active, failed_login_attempts, locked_until
                     FROM motorist_users
                     WHERE email = :email
                     LIMIT 1'
                );
                $stmt->execute([':email' => $loginEmail]);
                $user = $stmt->fetch();

                if (!$user) {
                    $newState = recordSessionFailedAttempt();
                    $remaining = max(0, MOTORIST_MAX_ATTEMPTS - (int) $newState['attempts']);
                    if ($remaining === 0) {
                        $isSessionLocked = true;
                        $sessionLockMins = (int) ceil(MOTORIST_LOCKOUT_SECONDS / 60);
                        $errors[] = sprintf(
                            'Too many failed sign-in attempts (5/5). Login temporarily locked for %d minutes.',
                            $sessionLockMins
                        );
                    } else {
                        $errors[] = sprintf(
                            'Invalid email address or password. (%d attempt(s) remaining before temporary lockout.)',
                            $remaining
                        );
                    }
                } elseif ((int) $user['is_active'] !== 1) {
                    $errors[] = 'This motorist account is currently inactive. Please contact BPLO support.';
                } elseif (isAccountLocked($user)) {
                    $mins = getRemainingLockoutMinutes($user);
                    $errors[] = sprintf(
                        'Too many failed sign-in attempts. Account is temporarily locked for %d minute(s).',
                        $mins
                    );
                } elseif (!password_verify($password, (string) $user['password_hash'])) {
                    $dbAttempts = recordFailedLogin($pdo, 'motorist_users', (int) $user['id']);
                    $sessState = recordSessionFailedAttempt();

                    logActivity(
                        $pdo,
                        'motorist',
                        (int) $user['id'],
                        'MOTORIST_LOGIN_FAILED',
                        sprintf('Failed sign-in attempt #%d for %s', $dbAttempts, $loginEmail)
                    );

                    $effectiveAttempts = max((int) $dbAttempts, (int) $sessState['attempts']);
                    if ($effectiveAttempts >= MOTORIST_MAX_ATTEMPTS) {
                        // Force DB lock on 5th failed attempt even if global MAX_LOGIN_ATTEMPTS was higher
                        $lockStmt = $pdo->prepare(
                            'UPDATE motorist_users
                             SET locked_until = DATE_ADD(NOW(), INTERVAL :mins MINUTE)
                             WHERE id = :id AND (locked_until IS NULL OR locked_until < NOW())'
                        );
                        $lockStmt->execute([
                            ':mins' => (int) ceil(MOTORIST_LOCKOUT_SECONDS / 60),
                            ':id'   => (int) $user['id'],
                        ]);

                        $isSessionLocked = true;
                        $sessionLockMins = (int) ceil(MOTORIST_LOCKOUT_SECONDS / 60);
                        $errors[] = sprintf(
                            'Too many failed sign-in attempts (5/5). Your account has been locked for %d minutes.',
                            $sessionLockMins
                        );
                    } else {
                        $remaining = MOTORIST_MAX_ATTEMPTS - $effectiveAttempts;
                        $errors[] = sprintf(
                            'Invalid email address or password. (%d attempt(s) remaining before temporary lockout.)',
                            $remaining
                        );
                    }
                } else {
                    resetLoginAttempts($pdo, 'motorist_users', (int) $user['id']);
                    clearSessionRateLimit();
                    session_regenerate_id(true);
                    $_SESSION['motorist_user'] = [
                        'id'           => (int) $user['id'],
                        'full_name'    => (string) $user['full_name'],
                        'email'        => (string) $user['email'],
                        'phone'        => (string) ($user['phone'] ?? ''),
                        'vehicle_type' => (string) ($user['vehicle_type'] ?? ''),
                    ];

                    logActivity(
                        $pdo,
                        'motorist',
                        (int) $user['id'],
                        'MOTORIST_LOGIN',
                        'Motorist signed in: ' . $user['email']
                    );

                    setFlash('success', 'Welcome back, ' . $user['full_name'] . '!');
                    redirect($safeNext);
                }
            }
        }
    } elseif ($formAction === 'register') {
        $spamErr = checkRegisterAntiSpam();
        if ($spamErr !== null) {
            $errors[] = $spamErr;
        }

        $regValues['full_name'] = trim((string) ($_POST['full_name'] ?? ''));
        $regValues['email'] = strtolower(trim((string) ($_POST['email'] ?? '')));
        $regValues['phone'] = trim((string) ($_POST['phone'] ?? ''));
        $regValues['vehicle_type'] = trim((string) ($_POST['vehicle_type'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        if (mb_strlen($regValues['full_name']) < 2 || mb_strlen($regValues['full_name']) > 120) {
            $errors[] = 'Full name must be between 2 and 120 characters.';
        }
        if ($regValues['email'] === '' || !filter_var($regValues['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please provide a valid email address.';
        }
        if ($regValues['phone'] !== '' && mb_strlen($regValues['phone']) > 40) {
            $errors[] = 'Phone number must not exceed 40 characters.';
        }
        if (strlen($password) < 8) {
            $errors[] = 'Password must be at least 8 characters long.';
        }
        if ($password !== $confirmPassword) {
            $errors[] = 'Password and confirmation password do not match.';
        }

        if (empty($errors)) {
            $checkStmt = $pdo->prepare('SELECT id FROM motorist_users WHERE email = :email LIMIT 1');
            $checkStmt->execute([':email' => $regValues['email']]);
            if ($checkStmt->fetch()) {
                $errors[] = 'An account with this email address already exists. Please sign in instead.';
            }
        }

        if (empty($errors)) {
            recordRegisterAttempt();
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $insert = $pdo->prepare(
                'INSERT INTO motorist_users (full_name, email, phone, vehicle_type, password_hash, is_active, last_login_at)
                 VALUES (:full_name, :email, :phone, :vehicle_type, :password_hash, 1, NOW())'
            );
            $insert->execute([
                ':full_name'     => $regValues['full_name'],
                ':email'         => $regValues['email'],
                ':phone'         => $regValues['phone'] !== '' ? $regValues['phone'] : null,
                ':vehicle_type'  => $regValues['vehicle_type'] !== '' ? substr($regValues['vehicle_type'], 0, 80) : null,
                ':password_hash' => $hash,
            ]);

            $newId = (int) $pdo->lastInsertId();
            clearSessionRateLimit();
            session_regenerate_id(true);
            $_SESSION['motorist_user'] = [
                'id'           => $newId,
                'full_name'    => $regValues['full_name'],
                'email'        => $regValues['email'],
                'phone'        => $regValues['phone'],
                'vehicle_type' => $regValues['vehicle_type'],
            ];

            logActivity(
                $pdo,
                'motorist',
                $newId,
                'MOTORIST_REGISTER',
                'New motorist account registered: ' . $regValues['email']
            );

            setFlash('success', 'Account created! Welcome to ' . APP_NAME . ', ' . $regValues['full_name'] . '.');
            redirect($safeNext);
        }
    }
}

$sessionExpired = !empty($_SESSION['_session_expired']);
unset($_SESSION['_session_expired']);

renderMotoristHeader('Motorist Portal', 'auth');
?>
  <main class="container">
    <div class="portal-auth-wrap">
      <?php renderMotoristFlash(); ?>

      <?php if ($sessionExpired): ?>
        <div class="alert alert-warning">
          Your previous session timed out due to inactivity. Please sign in again.
        </div>
      <?php endif; ?>

      <?php if (!empty($errors)): ?>
        <div class="alert alert-danger" role="alert">
          <ul class="error-list">
            <?php foreach ($errors as $err): ?>
              <li><?= e($err) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <div class="portal-auth-card">
        <div class="portal-brand-header">
          <div class="portal-logo-stack">
            <span class="portal-kicker">M O T O R I S T</span>
            <div class="portal-wordmark">
              <span>P</span><span class="portal-o-badge" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M3 22V6a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16"/>
                  <path d="M3 12h12"/>
                  <path d="M15 8h2a2 2 0 0 1 2 2v5a1.5 1.5 0 0 0 3 0V9l-3-3"/>
                  <path d="M2 22h14"/>
                </svg>
              </span><span>rtal</span>
            </div>
          </div>
          <h1 id="portalWelcomeTitle" class="portal-welcome">
            <?= $activeTab === 'register' ? 'Create your Motorist Account' : 'Welcome back, Motorist!' ?>
          </h1>
        </div>

        <!-- Sign In Panel -->
        <div id="tabPanelLogin" class="auth-panel <?= $activeTab === 'login' ? '' : 'is-hidden' ?>">
          <form method="POST" action="<?= e(BASE_URL) ?>/motorist/auth.php">
            <?= csrfField() ?>
            <input type="hidden" name="form_action" value="login">
            <input type="hidden" name="next" value="<?= e($safeNext) ?>">
            <input type="text" name="website_url" value="" tabindex="-1" autocomplete="off" class="sr-only" aria-hidden="true">

            <div class="portal-field">
              <label for="loginEmail" class="portal-label">E-mail Address:</label>
              <input
                type="email"
                id="loginEmail"
                name="email"
                class="form-control portal-input"
                value="<?= e($loginEmail) ?>"
                placeholder="Registered E-mail Address"
                required
                autocomplete="email"
                <?= $isSessionLocked ? 'disabled' : '' ?>
              >
            </div>

            <div class="portal-field">
              <label for="loginPassword" class="portal-label">Password:</label>
              <div class="password-input-wrap">
                <input
                  type="password"
                  id="loginPassword"
                  name="password"
                  class="form-control portal-input"
                  placeholder="Password"
                  required
                  autocomplete="current-password"
                  <?= $isSessionLocked ? 'disabled' : '' ?>
                >
                <button
                  type="button"
                  class="password-toggle-btn"
                  data-target="loginPassword"
                  aria-label="Show password"
                  aria-pressed="false"
                  <?= $isSessionLocked ? 'disabled' : '' ?>
                >
                  <svg class="icon-eye-open" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                    <circle cx="12" cy="12" r="3"/>
                  </svg>
                  <svg class="icon-eye-closed is-hidden" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/>
                    <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/>
                    <line x1="1" y1="1" x2="23" y2="23"/>
                  </svg>
                </button>
              </div>
            </div>

            <div class="portal-btn-stack">
              <button type="submit" class="btn-portal-primary" <?= $isSessionLocked ? 'disabled' : '' ?>>
                <?= $isSessionLocked ? 'LOGIN LOCKED (' . e((string) $sessionLockMins) . 'M)' : 'LOGIN' ?>
              </button>
              <button type="button" class="btn-portal-outline js-switch-auth" data-tab="register">REGISTER</button>
            </div>
          </form>

          <div class="portal-helper-links">
            <a href="<?= e(BASE_URL) ?>/index.php" class="portal-sub-link">Back to Mati City Fuel Price Board</a>
          </div>
        </div>

        <!-- Create Account Panel -->
        <div id="tabPanelRegister" class="auth-panel <?= $activeTab === 'register' ? '' : 'is-hidden' ?>">
          <form method="POST" action="<?= e(BASE_URL) ?>/motorist/auth.php?tab=register">
            <?= csrfField() ?>
            <input type="hidden" name="form_action" value="register">
            <input type="hidden" name="next" value="<?= e($safeNext) ?>">
            <input type="text" name="website_url" value="" tabindex="-1" autocomplete="off" class="sr-only" aria-hidden="true">

            <div class="portal-field">
              <label for="regFullName" class="portal-label">Full Name: *</label>
              <input
                type="text"
                id="regFullName"
                name="full_name"
                class="form-control portal-input"
                value="<?= e($regValues['full_name']) ?>"
                placeholder="Juan Dela Cruz"
                required
                maxlength="120"
              >
            </div>

            <div class="portal-field">
              <label for="regEmail" class="portal-label">E-mail Address: *</label>
              <input
                type="email"
                id="regEmail"
                name="email"
                class="form-control portal-input"
                value="<?= e($regValues['email']) ?>"
                placeholder="motorist@example.com"
                required
                maxlength="150"
              >
            </div>

            <div class="form-row-two">
              <div class="portal-field">
                <label for="regPhone" class="portal-label">Mobile Number:</label>
                <input
                  type="text"
                  id="regPhone"
                  name="phone"
                  class="form-control portal-input"
                  value="<?= e($regValues['phone']) ?>"
                  placeholder="0917-000-0000"
                  maxlength="40"
                >
              </div>

              <div class="portal-field">
                <label for="regVehicle" class="portal-label">Vehicle Type:</label>
                <select id="regVehicle" name="vehicle_type" class="form-control portal-input">
                  <option value="">Select vehicle (optional)</option>
                  <?php foreach ($vehicleOptions as $vOpt): ?>
                    <option value="<?= e($vOpt) ?>" <?= $regValues['vehicle_type'] === $vOpt ? 'selected' : '' ?>>
                      <?= e($vOpt) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="form-row-two">
              <div class="portal-field">
                <label for="regPassword" class="portal-label">Password: * <small class="text-muted">(min. 8)</small></label>
                <div class="password-input-wrap">
                  <input
                    type="password"
                    id="regPassword"
                    name="password"
                    class="form-control portal-input"
                    placeholder="Password"
                    minlength="8"
                    required
                    autocomplete="new-password"
                  >
                  <button
                    type="button"
                    class="password-toggle-btn"
                    data-target="regPassword"
                    aria-label="Show password"
                    aria-pressed="false"
                  >
                    <svg class="icon-eye-open" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                      <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                      <circle cx="12" cy="12" r="3"/>
                    </svg>
                    <svg class="icon-eye-closed is-hidden" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                      <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/>
                      <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/>
                      <line x1="1" y1="1" x2="23" y2="23"/>
                    </svg>
                  </button>
                </div>
              </div>

              <div class="portal-field">
                <label for="regConfirmPassword" class="portal-label">Confirm Password: *</label>
                <div class="password-input-wrap">
                  <input
                    type="password"
                    id="regConfirmPassword"
                    name="confirm_password"
                    class="form-control portal-input"
                    placeholder="Confirm Password"
                    minlength="8"
                    required
                    autocomplete="new-password"
                  >
                  <button
                    type="button"
                    class="password-toggle-btn"
                    data-target="regConfirmPassword"
                    aria-label="Show password"
                    aria-pressed="false"
                  >
                    <svg class="icon-eye-open" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                      <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                      <circle cx="12" cy="12" r="3"/>
                    </svg>
                    <svg class="icon-eye-closed is-hidden" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                      <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/>
                      <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/>
                      <line x1="1" y1="1" x2="23" y2="23"/>
                    </svg>
                  </button>
                </div>
              </div>
            </div>

            <div class="portal-btn-stack">
              <button type="submit" class="btn-portal-primary">CREATE ACCOUNT</button>
              <button type="button" class="btn-portal-outline js-switch-auth" data-tab="login">BACK TO LOGIN</button>
            </div>
          </form>
        </div>

        <p class="portal-privacy-foot">
          <strong>Privacy Guarantee:</strong> Stations never receive your name or contact details when you file a discrepancy report.
        </p>
      </div>
    </div>
  </main>

  <script>
  (function () {
    const loginPanel = document.getElementById('tabPanelLogin');
    const registerPanel = document.getElementById('tabPanelRegister');
    const welcomeTitle = document.getElementById('portalWelcomeTitle');

    document.querySelectorAll('.js-switch-auth').forEach((btn) => {
      btn.addEventListener('click', () => {
        const target = btn.getAttribute('data-tab');
        if (loginPanel && registerPanel) {
          loginPanel.classList.toggle('is-hidden', target !== 'login');
          registerPanel.classList.toggle('is-hidden', target !== 'register');
        }
        if (welcomeTitle) {
          welcomeTitle.textContent = target === 'register'
            ? 'Create your Motorist Account'
            : 'Welcome back, Motorist!';
        }
      });
    });

    document.querySelectorAll('.password-toggle-btn').forEach((toggleBtn) => {
      toggleBtn.addEventListener('click', () => {
        const targetId = toggleBtn.getAttribute('data-target');
        const input = targetId ? document.getElementById(targetId) : null;
        if (!input) return;

        const isHidden = input.type === 'password';
        input.type = isHidden ? 'text' : 'password';
        toggleBtn.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
        toggleBtn.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');

        const eyeOpen = toggleBtn.querySelector('.icon-eye-open');
        const eyeClosed = toggleBtn.querySelector('.icon-eye-closed');
        if (eyeOpen && eyeClosed) {
          eyeOpen.classList.toggle('is-hidden', isHidden);
          eyeClosed.classList.toggle('is-hidden', !isHidden);
        }
      });
    });
  })();
  </script>

<?php renderMotoristFooter(); ?>