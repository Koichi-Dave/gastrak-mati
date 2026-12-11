<?php
/**
 * BPLO Portal — Screen 1.2: Force Password Change Gate & Voluntary Password Update
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';

$bploUser = requireBplo(allowPasswordGate: true);

if (!isset($_SESSION['must_change_password'])) {
    $_SESSION['must_change_password'] = !empty($bploUser['must_change_password']) ? 1 : 0;
}

$isForcedGate = !empty($_SESSION['must_change_password']) || !empty($bploUser['must_change_password']);

$errors = [];

if (isPost()) {
    $token = $_POST['csrf_token'] ?? null;
    $currentPassword = (string) ($_POST['current_password'] ?? '');
    $newPassword = (string) ($_POST['new_password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    if (!verifyCsrfToken($token)) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    } else {
        try {
            $pdo = getDB();
            $stmt = $pdo->prepare(
                'SELECT id, full_name, email, password_hash, must_change_password
                 FROM bplo_users
                 WHERE id = :id
                 LIMIT 1'
            );
            $stmt->execute([':id' => (int) $bploUser['id']]);
            $account = $stmt->fetch();

            if (!$account) {
                $errors[] = 'Your BPLO user account could not be found.';
            } else {
                if (!$isForcedGate) {
                    if ($currentPassword === '') {
                        $errors[] = 'Current password is required.';
                    } elseif (!password_verify($currentPassword, (string) $account['password_hash'])) {
                        $errors[] = 'Current password is incorrect.';
                    }
                }

                if (strlen($newPassword) < 8) {
                    $errors[] = 'New password must be at least 8 characters long.';
                }
                if (preg_match('/[A-Za-z]/', $newPassword) !== 1) {
                    $errors[] = 'New password must contain at least one letter.';
                }
                if (preg_match('/[0-9]/', $newPassword) !== 1) {
                    $errors[] = 'New password must contain at least one number.';
                }
                if ($newPassword !== $confirmPassword) {
                    $errors[] = 'New password and confirmation password do not match.';
                }
                if ($newPassword !== '' && password_verify($newPassword, (string) $account['password_hash'])) {
                    $errors[] = 'New password must not be identical to your current/temporary password.';
                }

                if ($errors === []) {
                    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);

                    $updateStmt = $pdo->prepare(
                        'UPDATE bplo_users
                         SET password_hash = :password_hash,
                             must_change_password = 0
                         WHERE id = :id'
                    );
                    $updateStmt->execute([
                        ':password_hash' => $newHash,
                        ':id'            => (int) $bploUser['id'],
                    ]);

                    $_SESSION['bplo_user']['must_change_password'] = 0;
                    $_SESSION['must_change_password'] = 0;
                    session_regenerate_id(true);

                    logActivity(
                        $pdo,
                        'bplo_user',
                        (int) $bploUser['id'],
                        'Password Updated',
                        sprintf(
                            'BPLO user %s (%s) updated their password%s.',
                            (string) $account['full_name'],
                            (string) $account['email'],
                            $isForcedGate ? ' via mandatory first-login gate' : ''
                        )
                    );

                    setFlash('success', 'Your password has been updated. You now have full access to the BPLO Portal.');
                    redirect(BASE_URL . '/bplo/index.php');
                }
            }
        } catch (Throwable) {
            $errors[] = 'Unable to update password due to a database error. Please try again.';
        }
    }
}

/* ---------------------------------------------------------------------------
 * Presentation helpers (markup only; validation stays on the server)
 * ------------------------------------------------------------------------- */

// One password input with a show/hide button
$renderPasswordField = static function (string $id, string $label, string $autocomplete, bool $minLength = true): void {
    ?>
        <div class="bplo-field">
          <label class="bplo-label" for="<?= e($id) ?>"><?= e($label) ?></label>
          <div class="bplo-input-wrap">
            <input
              class="bplo-input"
              type="password"
              id="<?= e($id) ?>"
              name="<?= e($id) ?>"
              required
              <?= $minLength ? 'minlength="8"' : '' ?>
              autocomplete="<?= e($autocomplete) ?>"
            >
            <button type="button" class="bplo-input-toggle" data-pw-toggle="<?= e($id) ?>" aria-label="Show password">
              <i class="bi bi-eye" aria-hidden="true"></i>
            </button>
          </div>
        </div>
    <?php
};

// Live requirements checklist (mirrors the server rules above)
$renderChecklist = static function (string $differsFrom): void {
    ?>
        <div class="bplo-password-rules" aria-live="polite">
          <strong>Password Requirements</strong>
          <ul class="bplo-pw-checklist">
            <li data-rule="len"><i class="bi bi-circle" aria-hidden="true"></i><span>At least 8 characters</span></li>
            <li data-rule="letter"><i class="bi bi-circle" aria-hidden="true"></i><span>At least one letter (A–Z or a–z)</span></li>
            <li data-rule="number"><i class="bi bi-circle" aria-hidden="true"></i><span>At least one number (0–9)</span></li>
            <li data-rule="match"><i class="bi bi-circle" aria-hidden="true"></i><span>Both passwords match</span></li>
          </ul>
          <div class="bplo-pw-note">Must differ from your <?= e($differsFrom) ?>.</div>
        </div>
    <?php
};

// Show/hide toggles, live checklist and a saving state on the submit button
$passwordScript = <<<'HTML'
<script>
(function () {
  document.querySelectorAll('[data-pw-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var input = document.getElementById(btn.getAttribute('data-pw-toggle'));
      if (!input) { return; }
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      btn.querySelector('i').className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
    });
  });

  var pw = document.getElementById('new_password');
  var confirmPw = document.getElementById('confirm_password');
  var rules = {
    len: function (v) { return v.length >= 8; },
    letter: function (v) { return /[A-Za-z]/.test(v); },
    number: function (v) { return /[0-9]/.test(v); }
  };

  function updateChecklist() {
    if (!pw) { return; }
    var v = pw.value;
    var c = confirmPw ? confirmPw.value : '';
    document.querySelectorAll('[data-rule]').forEach(function (li) {
      var key = li.getAttribute('data-rule');
      var ok = key === 'match' ? (v !== '' && v === c) : rules[key](v);
      li.classList.toggle('is-met', ok);
      li.querySelector('i').className = ok ? 'bi bi-check-circle-fill' : 'bi bi-circle';
    });
  }
  if (pw) { pw.addEventListener('input', updateChecklist); }
  if (confirmPw) { confirmPw.addEventListener('input', updateChecklist); }
  updateChecklist();

  var form = document.getElementById('bploPasswordForm');
  var submitBtn = document.getElementById('bploPasswordBtn');
  if (form && submitBtn) {
    form.addEventListener('submit', function () {
      submitBtn.disabled = true;
      submitBtn.textContent = 'Saving...';
    });
  }
})();
</script>
HTML;
?>
<?php if ($isForcedGate): ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Password Change Required — <?= e(APP_NAME) ?> BPLO</title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css?v=<?= e((string) (@filemtime(ROOT_PATH . '/assets/css/main.css') ?: '1')) ?>">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css?v=<?= e((string) (@filemtime(ROOT_PATH . '/assets/css/bplo.css') ?: '1')) ?>">
</head>
<body class="bplo-body bplo-gate-page">
  <header class="bplo-gate-topbar">
    <span class="bplo-gate-brandwrap">
      <span class="bplo-brand-mark" aria-hidden="true">
        <img src="<?= e(ASSETS_URL) ?>/img/gastrak-fuel-logo.jpeg" alt="">
      </span>
      <span class="bplo-gate-brand"><?= e(APP_NAME) ?> — BPLO Security Gate</span>
    </span>
    <a class="bplo-gate-signout" href="<?= e(BASE_URL) ?>/bplo/logout.php">Logout</a>
  </header>

  <main class="bplo-gate-center">
    <section class="bplo-gate-card" aria-labelledby="gateHeading">
      <div class="bplo-gate-icon" aria-hidden="true"><i class="bi bi-shield-lock"></i></div>
      <h1 id="gateHeading" class="bplo-gate-title">Update Temporary Password</h1>
      <p class="bplo-gate-meta">
        Signed in as <strong><?= e($bploUser['full_name']) ?></strong>
        (<?= e($bploUser['email']) ?>).
      </p>

      <div class="bplo-gate-notice">
        You signed in with a temporary password. For City Government of Mati security compliance,
        you must set a new personal password before accessing the BPLO Portal.
      </div>

      <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
          <ul class="bplo-alert-list">
            <?php foreach ($errors as $err): ?>
              <li><?= e($err) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <form method="post" action="" id="bploPasswordForm" novalidate>
        <?= csrfField() ?>

        <?php $renderPasswordField('new_password', 'New Password', 'new-password'); ?>
        <?php $renderPasswordField('confirm_password', 'Confirm New Password', 'new-password'); ?>
        <?php $renderChecklist('temporary password'); ?>

        <div class="bplo-form-actions">
          <button class="bplo-btn bplo-btn-primary bplo-btn-block" type="submit" id="bploPasswordBtn">
            Save New Password &amp; Continue
          </button>
        </div>
      </form>
    </section>
  </main>

  <?= $passwordScript ?>
</body>
</html>
<?php else: ?>
<?php
$pageTitle = 'Change Password';
$activeNav = 'change-password';
$extraScripts = $passwordScript;
require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card bplo-password-form-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Update Account Password</h2>
    </div>

    <p class="bplo-gate-meta">
      Update the password for <strong><?= e($bploUser['full_name']) ?></strong>
      (<?= e($bploUser['email']) ?>).
    </p>

    <?php if ($errors !== []): ?>
      <div class="alert alert-danger" role="alert">
        <ul class="bplo-alert-list">
          <?php foreach ($errors as $err): ?>
            <li><?= e($err) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <form method="post" action="" id="bploPasswordForm" novalidate>
      <?= csrfField() ?>

      <?php $renderPasswordField('current_password', 'Current Password', 'current-password', false); ?>
      <?php $renderPasswordField('new_password', 'New Password', 'new-password'); ?>
      <?php $renderPasswordField('confirm_password', 'Confirm New Password', 'new-password'); ?>
      <?php $renderChecklist('current password'); ?>

      <div class="bplo-form-actions">
        <button class="bplo-btn bplo-btn-primary" type="submit" id="bploPasswordBtn">Update Password</button>
        <a class="bplo-btn bplo-btn-ghost" href="<?= e(BASE_URL) ?>/bplo/index.php">Cancel</a>
      </div>
    </form>
  </div>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
<?php endif; ?>