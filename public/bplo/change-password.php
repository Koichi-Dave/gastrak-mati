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
?>
<?php if ($isForcedGate): ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Password Change Required — <?= e(APP_NAME) ?> BPLO</title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
</head>
<body class="bplo-gate-page">
  <header class="bplo-gate-topbar">
    <span class="bplo-gate-brand"><?= e(APP_NAME) ?> — BPLO Security Gate</span>
    <a class="bplo-gate-signout" href="<?= e(BASE_URL) ?>/bplo/logout.php">Logout</a>
  </header>

  <main class="bplo-gate-center">
    <section class="bplo-gate-card" aria-labelledby="gateHeading">
      <h1 id="gateHeading" class="card-title">Update Temporary Password</h1>
      <p class="text-muted">
        Signed in as <strong><?= e($bploUser['full_name']) ?></strong>
        (<?= e($bploUser['email']) ?>).
      </p>

      <div class="bplo-gate-notice">
        You signed in with a temporary password. For City Government of Mati security compliance,
        you must set a new personal password before accessing the BPLO Portal.
      </div>

      <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
          <ul style="margin:0; padding-left:18px;">
            <?php foreach ($errors as $err): ?>
              <li><?= e($err) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <div class="bplo-password-rules">
        <strong>Password Requirements:</strong>
        <ul>
          <li>Minimum of 8 characters</li>
          <li>At least one letter (A–Z or a–z) and one number (0–9)</li>
          <li>Must differ from your temporary password</li>
        </ul>
      </div>

      <form method="post" action="" novalidate>
        <?= csrfField() ?>
        <div class="form-group">
          <label class="form-label" for="new_password">New Password</label>
          <input
            class="form-control"
            type="password"
            id="new_password"
            name="new_password"
            required
            minlength="8"
            autocomplete="new-password"
          >
        </div>

        <div class="form-group">
          <label class="form-label" for="confirm_password">Confirm New Password</label>
          <input
            class="form-control"
            type="password"
            id="confirm_password"
            name="confirm_password"
            required
            minlength="8"
            autocomplete="new-password"
          >
        </div>

        <div class="bplo-form-actions">
          <button class="btn btn-primary" type="submit" style="width:100%;">
            Save New Password &amp; Continue
          </button>
        </div>
      </form>
    </section>
  </main>
</body>
</html>
<?php else: ?>
<?php
$pageTitle = 'Change Password';
$activeNav = 'change-password';
require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card bplo-password-form-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Update Account Password</h2>
    </div>

    <p class="text-muted">
      Update the password for <strong><?= e($bploUser['full_name']) ?></strong>
      (<?= e($bploUser['email']) ?>).
    </p>

    <?php if ($errors !== []): ?>
      <div class="alert alert-danger" role="alert">
        <ul style="margin:0; padding-left:18px;">
          <?php foreach ($errors as $err): ?>
            <li><?= e($err) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <div class="bplo-password-rules">
      <strong>Password Requirements:</strong>
      <ul>
        <li>Minimum of 8 characters</li>
        <li>At least one letter (A–Z or a–z) and one number (0–9)</li>
        <li>Must differ from your current password</li>
      </ul>
    </div>

    <form method="post" action="" novalidate>
      <?= csrfField() ?>

      <div class="form-group">
        <label class="form-label" for="current_password">Current Password</label>
        <input
          class="form-control"
          type="password"
          id="current_password"
          name="current_password"
          required
          autocomplete="current-password"
        >
      </div>

      <div class="form-group">
        <label class="form-label" for="new_password">New Password</label>
        <input
          class="form-control"
          type="password"
          id="new_password"
          name="new_password"
          required
          minlength="8"
          autocomplete="new-password"
        >
      </div>

      <div class="form-group">
        <label class="form-label" for="confirm_password">Confirm New Password</label>
        <input
          class="form-control"
          type="password"
          id="confirm_password"
          name="confirm_password"
          required
          minlength="8"
          autocomplete="new-password"
        >
      </div>

      <div class="bplo-form-actions">
        <button class="btn btn-primary" type="submit">Update Password</button>
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/index.php">Cancel</a>
      </div>
    </form>
  </div>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
<?php endif; ?>
