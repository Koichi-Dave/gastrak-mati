<?php
/**
 * Motorist Portal — Profile & Password Management
 * Protected by requireMotorist(), allows updating full_name, phone, vehicle_type, and password.
 * Scope: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once __DIR__ . '/_helpers.php';

$motoristSession = requireMotorist();
$pdo = getDB();
$motoristId = (int) $motoristSession['id'];

$stmt = $pdo->prepare(
    'SELECT id, full_name, email, phone, vehicle_type, password_hash, last_login_at, created_at
     FROM motorist_users
     WHERE id = :id AND is_active = 1
     LIMIT 1'
);
$stmt->execute([':id' => $motoristId]);
$user = $stmt->fetch();

if (!$user) {
    logoutPortalSession('motorist_user');
    setFlash('danger', 'Your account session is no longer active.');
    redirect(BASE_URL . '/motorist/auth.php');
}

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM price_discrepancy_reports WHERE motorist_id = :id');
$countStmt->execute([':id' => $motoristId]);
$totalReportsFiled = (int) $countStmt->fetchColumn();

$vehicleOptions = [
    'Motorcycle (100cc - 150cc)',
    'Motorcycle (155cc+)',
    'Motorcycle (150cc)',
    'Tricycle / Bajaj',
    'Sedan / Hatchback',
    'SUV / Crossover',
    'Pickup / Van / Utility',
    'Public Utility Vehicle',
    'Other',
];

$profileErrors = [];
$passwordErrors = [];

$formValues = [
    'full_name'    => (string) $user['full_name'],
    'phone'        => (string) ($user['phone'] ?? ''),
    'vehicle_type' => (string) ($user['vehicle_type'] ?? ''),
];

if (isPost()) {
    $action = (string) ($_POST['action'] ?? '');

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $profileErrors[] = 'Your security token expired or is invalid. Please try again.';
    } elseif ($action === 'update_profile') {
        $formValues['full_name'] = trim((string) ($_POST['full_name'] ?? ''));
        $formValues['phone'] = trim((string) ($_POST['phone'] ?? ''));
        $formValues['vehicle_type'] = trim((string) ($_POST['vehicle_type'] ?? ''));

        if (mb_strlen($formValues['full_name']) < 2 || mb_strlen($formValues['full_name']) > 120) {
            $profileErrors[] = 'Full name must be between 2 and 120 characters.';
        }
        if ($formValues['phone'] !== '' && mb_strlen($formValues['phone']) > 40) {
            $profileErrors[] = 'Mobile number must not exceed 40 characters.';
        }
        if (mb_strlen($formValues['vehicle_type']) > 80) {
            $profileErrors[] = 'Vehicle type must not exceed 80 characters.';
        }

        if (empty($profileErrors)) {
            $upd = $pdo->prepare(
                'UPDATE motorist_users
                 SET full_name = :full_name,
                     phone = :phone,
                     vehicle_type = :vehicle_type
                 WHERE id = :id'
            );
            $upd->execute([
                ':full_name'    => $formValues['full_name'],
                ':phone'        => $formValues['phone'] !== '' ? $formValues['phone'] : null,
                ':vehicle_type' => $formValues['vehicle_type'] !== '' ? $formValues['vehicle_type'] : null,
                ':id'           => $motoristId,
            ]);

            $_SESSION['motorist_user']['full_name'] = $formValues['full_name'];
            $_SESSION['motorist_user']['phone'] = $formValues['phone'];
            $_SESSION['motorist_user']['vehicle_type'] = $formValues['vehicle_type'];

            logActivity(
                $pdo,
                'motorist',
                $motoristId,
                'MOTORIST_PROFILE_UPDATED',
                'Updated motorist profile details.'
            );

            setFlash('success', 'Your profile details have been updated.');
            redirect(BASE_URL . '/motorist/profile.php');
        }
    } elseif ($action === 'change_password') {
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        if ($currentPassword === '' || !password_verify($currentPassword, (string) $user['password_hash'])) {
            $passwordErrors[] = 'Current password is incorrect.';
        }
        if (strlen($newPassword) < 8) {
            $passwordErrors[] = 'New password must be at least 8 characters long.';
        }
        if ($newPassword !== $confirmPassword) {
            $passwordErrors[] = 'New password and confirmation do not match.';
        }
        if ($currentPassword !== '' && $newPassword === $currentPassword) {
            $passwordErrors[] = 'New password must be different from your current password.';
        }

        if (empty($passwordErrors)) {
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $updPwd = $pdo->prepare('UPDATE motorist_users SET password_hash = :hash WHERE id = :id');
            $updPwd->execute([
                ':hash' => $newHash,
                ':id'   => $motoristId,
            ]);

            logActivity(
                $pdo,
                'motorist',
                $motoristId,
                'MOTORIST_PASSWORD_CHANGED',
                'Motorist updated account password.'
            );

            setFlash('success', 'Your password has been updated.');
            redirect(BASE_URL . '/motorist/profile.php');
        }
    }
}

renderMotoristHeader('My Profile', 'profile');
?>
  <main class="container">
    <?php renderMotoristFlash(); ?>

    <section class="public-hero hero-compact">
      <div class="hero-content">
        <div>
          <span class="hero-eyebrow">Motorist Account Settings</span>
          <h1>My Profile &amp; Security</h1>
          <p>Manage your contact information, vehicle type, and account password.</p>
        </div>
        <div class="hero-actions">
          <a href="<?= e(BASE_URL) ?>/motorist/my-reports.php" class="btn btn-hero-light">
            My Reports (<?= e((string) $totalReportsFiled) ?>)
          </a>
        </div>
      </div>
    </section>

    <div class="profile-layout">
      <!-- Profile Details Form -->
      <section class="card">
        <h2 class="card-title">Profile Information</h2>
        <p class="text-muted">Your email and personal information remain strictly confidential during discrepancy reporting.</p>

        <?php if (!empty($profileErrors)): ?>
          <div class="alert alert-danger" role="alert">
            <ul class="error-list">
              <?php foreach ($profileErrors as $err): ?>
                <li><?= e($err) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>

        <form method="POST" action="<?= e(BASE_URL) ?>/motorist/profile.php">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="update_profile">

          <div class="form-group">
            <label for="profEmail" class="form-label">Email Address</label>
            <input
              type="email"
              id="profEmail"
              class="form-control"
              value="<?= e($user['email']) ?>"
              disabled
            >
            <small class="text-muted">Registered account email cannot be changed here.</small>
          </div>

          <div class="form-group">
            <label for="profFullName" class="form-label">Full Name *</label>
            <input
              type="text"
              id="profFullName"
              name="full_name"
              class="form-control"
              value="<?= e($formValues['full_name']) ?>"
              required
              maxlength="120"
            >
          </div>

          <div class="form-row-two">
            <div class="form-group">
              <label for="profPhone" class="form-label">Mobile Number</label>
              <input
                type="text"
                id="profPhone"
                name="phone"
                class="form-control"
                value="<?= e($formValues['phone']) ?>"
                placeholder="0918-555-0201"
                maxlength="40"
              >
            </div>

            <div class="form-group">
              <label for="profVehicle" class="form-label">Vehicle Type</label>
              <select id="profVehicle" name="vehicle_type" class="form-control">
                <option value="">Not specified</option>
                <?php
                  $matchedVehicle = false;
                  foreach ($vehicleOptions as $vOpt):
                      $isSel = ($formValues['vehicle_type'] === $vOpt);
                      if ($isSel) {
                          $matchedVehicle = true;
                      }
                ?>
                  <option value="<?= e($vOpt) ?>" <?= $isSel ? 'selected' : '' ?>><?= e($vOpt) ?></option>
                <?php endforeach; ?>
                <?php if (!$matchedVehicle && $formValues['vehicle_type'] !== ''): ?>
                  <option value="<?= e($formValues['vehicle_type']) ?>" selected><?= e($formValues['vehicle_type']) ?></option>
                <?php endif; ?>
              </select>
            </div>
          </div>

          <button type="submit" class="btn btn-primary">Save Profile Changes</button>
        </form>
      </section>

      <!-- Password & Account Summary Column -->
      <div class="profile-side-col">
        <section class="card">
          <h2 class="card-title">Change Password</h2>
          <?php if (!empty($passwordErrors)): ?>
            <div class="alert alert-danger" role="alert">
              <ul class="error-list">
                <?php foreach ($passwordErrors as $err): ?>
                  <li><?= e($err) ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
          <?php endif; ?>

          <form method="POST" action="<?= e(BASE_URL) ?>/motorist/profile.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="change_password">

            <div class="form-group">
              <label for="currentPassword" class="form-label">Current Password *</label>
              <input
                type="password"
                id="currentPassword"
                name="current_password"
                class="form-control"
                required
                autocomplete="current-password"
              >
            </div>

            <div class="form-group">
              <label for="newPassword" class="form-label">New Password * <small class="text-muted">(min. 8 chars)</small></label>
              <input
                type="password"
                id="newPassword"
                name="new_password"
                class="form-control"
                minlength="8"
                required
                autocomplete="new-password"
              >
            </div>

            <div class="form-group">
              <label for="confirmPassword" class="form-label">Confirm New Password *</label>
              <input
                type="password"
                id="confirmPassword"
                name="confirm_password"
                class="form-control"
                minlength="8"
                required
                autocomplete="new-password"
              >
            </div>

            <button type="submit" class="btn btn-primary">Update Password</button>
          </form>
        </section>

        <section class="card">
          <h2 class="card-title">Account Summary</h2>
          <dl class="account-meta-list">
            <div>
              <dt>Member Since</dt>
              <dd><?= e(date('M j, Y', strtotime((string) $user['created_at']))) ?></dd>
            </div>
            <div>
              <dt>Last Sign In</dt>
              <dd>
                <?= !empty($user['last_login_at'])
                    ? e(date('M j, Y g:i A', strtotime((string) $user['last_login_at'])))
                    : 'Current session' ?>
              </dd>
            </div>
            <div>
              <dt>Reports Submitted</dt>
              <dd><?= e((string) $totalReportsFiled) ?></dd>
            </div>
          </dl>
          <a href="<?= e(BASE_URL) ?>/motorist/auth.php?logout=1" class="btn btn-secondary btn-block">Sign Out of Motorist Portal</a>
        </section>
      </div>
    </div>
  </main>

<?php renderMotoristFooter(); ?>
