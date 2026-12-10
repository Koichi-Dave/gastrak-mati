<?php
/**
 * Gasoline Station Portal — Mandatory Password Change
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 2) . '/includes/station_account_setup.php';

$station = requireStation(allowPasswordChange: true);
$pdo = getDB();
ensureStationAccountSetupColumns($pdo);

if (empty($station['must_change_password'])) {
    redirect(BASE_URL . '/station/index.php');
}

$errors = [];
if (isPost()) {
    if (!verifyCsrfToken(isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null)) {
        $errors[] = 'Your security token expired. Please refresh the page and try again.';
    } else {
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmation = (string) ($_POST['confirm_password'] ?? '');

        if (strlen($newPassword) < 12) {
            $errors[] = 'Your new password must be at least 12 characters long.';
        }
        if (
            preg_match('/[A-Z]/', $newPassword) !== 1
            || preg_match('/[a-z]/', $newPassword) !== 1
            || preg_match('/[0-9]/', $newPassword) !== 1
        ) {
            $errors[] = 'Use at least one uppercase letter, one lowercase letter, and one number.';
        }
        if ($newPassword !== $confirmation) {
            $errors[] = 'The password confirmation does not match.';
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();
                $accountStmt = $pdo->prepare(
                    'SELECT password_hash, must_change_password
                     FROM station_accounts
                     WHERE id = :account_id
                       AND station_id = :station_id
                     FOR UPDATE'
                );
                $accountStmt->execute([
                    ':account_id' => (int) $station['account_id'],
                    ':station_id' => (int) $station['station_id'],
                ]);
                $account = $accountStmt->fetch();
                if (!$account || (int) $account['must_change_password'] !== 1) {
                    throw new RuntimeException('The station password-change requirement could not be verified.');
                }
                if (password_verify($newPassword, (string) $account['password_hash'])) {
                    $errors[] = 'Choose a password different from your temporary password.';
                    $pdo->rollBack();
                } else {
                    $updateStmt = $pdo->prepare(
                        'UPDATE station_accounts
                         SET password_hash = :password_hash,
                             must_change_password = 0
                         WHERE id = :account_id
                           AND station_id = :station_id'
                    );
                    $updateStmt->execute([
                        ':password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                        ':account_id' => (int) $station['account_id'],
                        ':station_id' => (int) $station['station_id'],
                    ]);

                    if (!logActivity(
                        $pdo,
                        'station',
                        (int) $station['account_id'],
                        'STATION_TEMPORARY_PASSWORD_CHANGED',
                        'Station manager replaced the temporary password.'
                    )) {
                        throw new RuntimeException('Unable to record the password change in the activity log.');
                    }

                    $pdo->commit();
                    $_SESSION['station_user']['must_change_password'] = 0;
                    setFlash('success', 'Your password has been updated.');
                    redirect(BASE_URL . '/station/index.php');
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Station mandatory password change failed: ' . $e->getMessage());
                $errors[] = 'Unable to update your password right now. No changes were saved; please try again.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Change Password — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/station.css">
</head>
<body>
  <header class="topbar">
    <span class="topbar-brand"><?= e(APP_NAME) ?> — Station Portal</span>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/station/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="auth-wrapper">
    <section class="card">
      <h1 class="card-title">Change Your Temporary Password</h1>
      <p class="text-muted">For account security, choose a new password before continuing to the station dashboard.</p>

      <?php if (!empty($errors)): ?>
        <div class="alert alert-danger">
          <strong>Please correct the following:</strong>
          <ul style="margin: 6px 0 0; padding-left: 18px;">
            <?php foreach ($errors as $error): ?>
              <li><?= e($error) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <form method="post" action="">
        <?= csrfField() ?>
        <div class="form-group">
          <label class="form-label" for="new_password">New Password</label>
          <input class="form-control" type="password" id="new_password" name="new_password" minlength="12" required autocomplete="new-password">
          <small class="text-muted">At least 12 characters, including an uppercase letter, a lowercase letter, and a number.</small>
        </div>
        <div class="form-group">
          <label class="form-label" for="confirm_password">Confirm New Password</label>
          <input class="form-control" type="password" id="confirm_password" name="confirm_password" minlength="12" required autocomplete="new-password">
        </div>
        <button class="btn btn-primary" type="submit" style="width: 100%;">Update Password</button>
      </form>
    </section>
  </main>
</body>
</html>
