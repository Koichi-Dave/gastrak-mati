<?php
/**
 * Motorist Portal — Sign In & Create Account (Authentication + Logout)
 * Scope: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once __DIR__ . '/_helpers.php';

initSession();
$pdo = getDB();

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

// Redirect authenticated motorists away from auth page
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

if (isPost()) {
    $formAction = (string) ($_POST['form_action'] ?? 'login');
    $activeTab = $formAction === 'register' ? 'register' : 'login';

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your security token expired or is invalid. Please try again.';
    } elseif ($formAction === 'login') {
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
                $errors[] = 'Invalid email address or password.';
            } elseif ((int) $user['is_active'] !== 1) {
                $errors[] = 'This motorist account is currently inactive. Please contact BPLO support.';
            } elseif (isAccountLocked($user)) {
                $mins = getRemainingLockoutMinutes($user);
                $errors[] = sprintf(
                    'Too many failed sign-in attempts. Account is temporarily locked for %d minute(s).',
                    $mins
                );
            } elseif (!password_verify($password, (string) $user['password_hash'])) {
                $attempts = recordFailedLogin($pdo, 'motorist_users', (int) $user['id']);
                logActivity(
                    $pdo,
                    'motorist',
                    (int) $user['id'],
                    'MOTORIST_LOGIN_FAILED',
                    sprintf('Failed sign-in attempt #%d for %s', $attempts, $loginEmail)
                );

                if ($attempts >= MAX_LOGIN_ATTEMPTS) {
                    $errors[] = sprintf(
                        'Too many failed sign-in attempts. Your account has been locked for %d minutes.',
                        LOCKOUT_MINUTES
                    );
                } else {
                    $remaining = MAX_LOGIN_ATTEMPTS - $attempts;
                    $errors[] = sprintf(
                        'Invalid email address or password. (%d attempt(s) remaining before temporary lockout.)',
                        $remaining
                    );
                }
            } else {
                resetLoginAttempts($pdo, 'motorist_users', (int) $user['id']);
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
    } elseif ($formAction === 'register') {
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

renderMotoristHeader('Motorist Sign In', 'auth');
?>
  <main class="container">
    <div class="auth-portal-wrap">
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

      <div class="card auth-card">
        <div class="auth-header">
          <h1>Motorist Portal</h1>
          <p class="text-muted">Sign in or create a free account to report pump price discrepancies and track BPLO verification.</p>
        </div>

        <div class="auth-tabs" role="tablist">
          <button
            type="button"
            class="auth-tab-btn <?= $activeTab === 'login' ? 'is-active' : '' ?>"
            data-tab="login"
            role="tab"
            aria-selected="<?= $activeTab === 'login' ? 'true' : 'false' ?>"
          >
            Sign In
          </button>
          <button
            type="button"
            class="auth-tab-btn <?= $activeTab === 'register' ? 'is-active' : '' ?>"
            data-tab="register"
            role="tab"
            aria-selected="<?= $activeTab === 'register' ? 'true' : 'false' ?>"
          >
            Create Account
          </button>
        </div>

        <!-- Sign In Panel -->
        <div id="tabPanelLogin" class="auth-panel <?= $activeTab === 'login' ? '' : 'is-hidden' ?>">
          <form method="POST" action="<?= e(BASE_URL) ?>/motorist/auth.php">
            <?= csrfField() ?>
            <input type="hidden" name="form_action" value="login">
            <input type="hidden" name="next" value="<?= e($safeNext) ?>">

            <div class="form-group">
              <label for="loginEmail" class="form-label">Email Address</label>
              <input
                type="email"
                id="loginEmail"
                name="email"
                class="form-control"
                value="<?= e($loginEmail) ?>"
                placeholder="you@example.com"
                required
                autocomplete="email"
              >
            </div>

            <div class="form-group">
              <label for="loginPassword" class="form-label">Password</label>
              <input
                type="password"
                id="loginPassword"
                name="password"
                class="form-control"
                required
                autocomplete="current-password"
              >
            </div>

            <button type="submit" class="btn btn-primary btn-block">Sign In to Motorist Portal</button>
          </form>
        </div>

        <!-- Create Account Panel -->
        <div id="tabPanelRegister" class="auth-panel <?= $activeTab === 'register' ? '' : 'is-hidden' ?>">
          <form method="POST" action="<?= e(BASE_URL) ?>/motorist/auth.php?tab=register">
            <?= csrfField() ?>
            <input type="hidden" name="form_action" value="register">
            <input type="hidden" name="next" value="<?= e($safeNext) ?>">

            <div class="form-group">
              <label for="regFullName" class="form-label">Full Name *</label>
              <input
                type="text"
                id="regFullName"
                name="full_name"
                class="form-control"
                value="<?= e($regValues['full_name']) ?>"
                placeholder="Juan Dela Cruz"
                required
                maxlength="120"
              >
            </div>

            <div class="form-group">
              <label for="regEmail" class="form-label">Email Address *</label>
              <input
                type="email"
                id="regEmail"
                name="email"
                class="form-control"
                value="<?= e($regValues['email']) ?>"
                placeholder="motorist@example.com"
                required
                maxlength="150"
              >
            </div>

            <div class="form-row-two">
              <div class="form-group">
                <label for="regPhone" class="form-label">Mobile Number</label>
                <input
                  type="text"
                  id="regPhone"
                  name="phone"
                  class="form-control"
                  value="<?= e($regValues['phone']) ?>"
                  placeholder="0917-000-0000"
                  maxlength="40"
                >
              </div>

              <div class="form-group">
                <label for="regVehicle" class="form-label">Primary Vehicle Type</label>
                <select id="regVehicle" name="vehicle_type" class="form-control">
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
              <div class="form-group">
                <label for="regPassword" class="form-label">Password * <small class="text-muted">(min. 8 chars)</small></label>
                <input
                  type="password"
                  id="regPassword"
                  name="password"
                  class="form-control"
                  minlength="8"
                  required
                  autocomplete="new-password"
                >
              </div>

              <div class="form-group">
                <label for="regConfirmPassword" class="form-label">Confirm Password *</label>
                <input
                  type="password"
                  id="regConfirmPassword"
                  name="confirm_password"
                  class="form-control"
                  minlength="8"
                  required
                  autocomplete="new-password"
                >
              </div>
            </div>

            <button type="submit" class="btn btn-primary btn-block">Create Motorist Account</button>
          </form>
        </div>

        <div class="auth-privacy-note">
          <strong>Privacy Guarantee:</strong> When you report a discrepancy, gasoline stations only receive the fuel grade
          and reported vs. posted pump price — your name and contact details are never shared with stations.
        </div>
      </div>
    </div>
  </main>

  <script>
  (function () {
    const tabBtns = document.querySelectorAll('.auth-tab-btn');
    const loginPanel = document.getElementById('tabPanelLogin');
    const registerPanel = document.getElementById('tabPanelRegister');

    tabBtns.forEach((btn) => {
      btn.addEventListener('click', () => {
        const target = btn.getAttribute('data-tab');
        tabBtns.forEach((b) => {
          const isMatch = b.getAttribute('data-tab') === target;
          b.classList.toggle('is-active', isMatch);
          b.setAttribute('aria-selected', isMatch ? 'true' : 'false');
        });
        if (loginPanel && registerPanel) {
          loginPanel.classList.toggle('is-hidden', target !== 'login');
          registerPanel.classList.toggle('is-hidden', target !== 'register');
        }
      });
    });
  })();
  </script>

<?php renderMotoristFooter(); ?>
