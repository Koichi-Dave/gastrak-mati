<?php
/**
 * BPLO Portal — Module 2.1: Station Account Management
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';

$bploUser = requireBplo();
$pdo = getDB();

$pageTitle = 'Station Account Management';
$activeNav = 'station-accounts';

$errors = [];
$success = null;
$tempPassword = null;
$provisionedEmail = null;

function generateTemporaryPassword(int $length = 10): string
{
    $upper = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $lower = 'abcdefghijklmnopqrstuvwxyz';
    $digits = '0123456789';
    $pool = $upper . $lower . $digits;
    $password = $upper[random_int(0, strlen($upper) - 1)]
        . $lower[random_int(0, strlen($lower) - 1)]
        . $digits[random_int(0, strlen($digits) - 1)];
    for ($i = 3; $i < $length; $i++) {
        $password .= $pool[random_int(0, strlen($pool) - 1)];
    }
    return str_shuffle($password);
}

function generateShortCode(int $length = 6): string
{
    $pool = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < $length; $i++) {
        $code .= $pool[random_int(0, strlen($pool) - 1)];
    }
    return $code;
}

// POST: Provision new 1:1 station account (email-only)
if (isPost() && isset($_POST['action_provision'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    } else {
        $email = trim((string) ($_POST['email'] ?? ''));

        if ($email === '') {
            $errors[] = 'Station login email is required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        } else {
            try {
                $pdo->beginTransaction();

                $existing = $pdo->prepare('SELECT id FROM station_accounts WHERE email = :email LIMIT 1');
                $existing->execute([':email' => $email]);
                if ($existing->fetch()) {
                    $errors[] = 'A station account with this email already exists.';
                    $pdo->rollBack();
                } else {
                    $tempPass = generateTemporaryPassword();
                    $passwordHash = password_hash($tempPass, PASSWORD_DEFAULT);
                    $shortCode = generateShortCode();

                    $stmt = $pdo->prepare(
                        'INSERT INTO gasoline_stations
                            (station_name, brand, permit_number, barangay, address, contact_number,
                             operating_hours, operating_status, stock_status, onboarding_completed, is_active)
                         VALUES
                            (:station_name, :brand, :permit_number, :barangay, :address, :contact_number,
                             :operating_hours, :operating_status, :stock_status, :onboarding_completed, :is_active)'
                    );
                    $stmt->execute([
                        ':station_name' => 'Pending Registration (' . $email . ')',
                        ':brand' => 'Pending',
                        ':permit_number' => 'PENDING-' . $shortCode,
                        ':barangay' => 'Pending',
                        ':address' => 'Pending first-login onboarding',
                        ':contact_number' => '',
                        ':operating_hours' => '06:00 AM - 10:00 PM',
                        ':operating_status' => 'open',
                        ':stock_status' => 'available',
                        ':onboarding_completed' => 0,
                        ':is_active' => 1,
                    ]);
                    $stationId = (int) $pdo->lastInsertId();

                    $accountStmt = $pdo->prepare(
                        'INSERT INTO station_accounts
                            (station_id, full_name, email, password_hash, is_active)
                         VALUES
                            (:station_id, :full_name, :email, :password_hash, :is_active)'
                    );
                    $accountStmt->execute([
                        ':station_id' => $stationId,
                        ':full_name' => 'Pending Onboarding',
                        ':email' => $email,
                        ':password_hash' => $passwordHash,
                        ':is_active' => 1,
                    ]);

                    logActivity(
                        $pdo,
                        'bplo_user',
                        (int) $bploUser['id'],
                        'Provisioned Station Account',
                        sprintf('Provisioned placeholder station account for email %s (permit PENDING-%s).', $email, $shortCode)
                    );

                    $pdo->commit();

                    $tempPassword = $tempPass;
                    $provisionedEmail = $email;
                    $success = 'Station account provisioned. Issue the email and temporary password below to the station owner.';
                }
            } catch (Throwable) {
                $pdo->rollBack();
                $errors[] = 'Unable to provision station account due to a database error.';
            }
        }
    }
}

// POST: Toggle account status (Active <-> Inactive) on both tables
if (isPost() && isset($_POST['action_toggle_status'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    } else {
        $stationId = (int) ($_POST['station_id'] ?? 0);
        $targetStatus = (string) ($_POST['target_status'] ?? '');
        if ($stationId <= 0 || !in_array($targetStatus, ['Active', 'Inactive'], true)) {
            $errors[] = 'Invalid status toggle request.';
        } else {
            try {
                $pdo->beginTransaction();
                $isActive = $targetStatus === 'Active' ? 1 : 0;

                $stmt = $pdo->prepare('UPDATE gasoline_stations SET is_active = :is_active WHERE id = :id');
                $stmt->execute([':is_active' => $isActive, ':id' => $stationId]);

                $stmt2 = $pdo->prepare('UPDATE station_accounts SET is_active = :is_active WHERE station_id = :id');
                $stmt2->execute([':is_active' => $isActive, ':id' => $stationId]);

                $row = $pdo->prepare('SELECT station_name FROM gasoline_stations WHERE id = :id LIMIT 1');
                $row->execute([':id' => $stationId]);
                $stationName = (string) ($row->fetchColumn() ?? '');

                logActivity(
                    $pdo,
                    'bplo_user',
                    (int) $bploUser['id'],
                    'Toggled Station Account Status',
                    sprintf('Set station "%s" account status to %s.', $stationName, $targetStatus)
                );

                $pdo->commit();
                $success = sprintf('Station account status set to %s.', $targetStatus);
            } catch (Throwable) {
                $pdo->rollBack();
                $errors[] = 'Unable to update account status due to a database error.';
            }
        }
    }
}

$stationAccounts = $pdo->query(
    'SELECT sa.id AS account_id, sa.station_id, sa.full_name AS manager_name, sa.email,
            sa.is_active AS account_active, sa.created_at, sa.last_login_at,
            gs.station_name, gs.brand, gs.permit_number, gs.barangay, gs.address,
            gs.contact_number, gs.onboarding_completed, gs.is_active AS station_active
     FROM station_accounts sa
     INNER JOIN gasoline_stations gs ON gs.id = sa.station_id
     ORDER BY gs.station_name ASC'
)->fetchAll();

require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Station Account Management</h2>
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

    <?php if ($success !== null): ?>
      <div class="alert alert-success" role="status"><?= e($success) ?></div>
    <?php endif; ?>

    <?php if ($tempPassword !== null && $provisionedEmail !== null): ?>
      <div class="bplo-card" style="margin-top:20px; border-top:4px solid var(--bplo-navy-800);">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">Station Credentials (Issue Once)</h2>
        </div>
        <div class="bplo-table-wrap" style="max-width:520px;">
          <table class="bplo-table" style="font-size:0.85rem;">
            <tbody>
              <tr>
                <th style="width:34%;">Station Login Email</th>
                <td><?= e($provisionedEmail) ?></td>
              </tr>
              <tr>
                <th style="width:34%;">Temporary Password</th>
                <td><strong><?= e($tempPassword) ?></strong></td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="bplo-form-actions" style="margin-top:14px;">
          <button class="btn btn-secondary" type="button" onclick="copyToClipboard(this, '<?= e($tempPassword) ?>');">Copy Password</button>
          <button class="btn btn-secondary" type="button" onclick="copyToClipboard(this, '<?= e($provisionedEmail) ?>');">Copy Email</button>
          <p class="text-muted" style="margin:10px 0 0; font-size:0.8rem;">
            The station manager must change this temporary password during first-login onboarding.
          </p>
        </div>
      </div>
    <?php endif; ?>

    <div class="bplo-grid-2" style="margin-top:20px;">
      <div class="bplo-card" style="margin-bottom:0;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">Generate Temporary Account</h2>
          <span class="text-muted" style="font-size:0.8rem;">Station profile details are completed by the Station Manager during first-login onboarding.</span>
        </div>
        <form method="post" action="" novalidate>
          <?= csrfField() ?>
          <input type="hidden" name="action_provision" value="1">

          <div class="form-group">
            <label class="form-label" for="email">Station Login Email</label>
            <input class="form-control" type="email" id="email" name="email" required placeholder="manager@station.example.com">
          </div>

          <div class="bplo-form-actions">
            <button class="btn btn-primary" type="submit">Generate Temporary Account</button>
          </div>
        </form>
      </div>

      <div class="bplo-card" style="margin-bottom:0;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">Account Status Control</h2>
          <span class="text-muted" style="font-size:0.8rem;">BPLO is the sole authority to activate or deactivate station accounts.</span>
        </div>
        <div style="overflow-x: auto; -webkit-overflow-scrolling: touch;">
          <table class="bplo-table" style="font-size:0.82rem; white-space: nowrap;">
            <thead>
              <tr>
                <th style="width:22%;">Station</th>
                <th style="width:16%;">Permit No.</th>
                <th style="width:16%;">Manager</th>
                <th style="width:20%;">Email</th>
                <th style="width:12%;">Onboarding</th>
                <th style="width:12%;">Account Status</th>
                <th style="width:14%;">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($stationAccounts as $sa): ?>
                <tr>
                  <td style="max-width:200px; overflow:hidden; text-overflow:ellipsis;">
                    <?= e($sa['station_name']) ?><?= $sa['brand'] !== '' ? ' <span class="text-muted" style="font-size:0.72rem;">· ' . e($sa['brand']) . '</span>' : '' ?>
                  </td>
                  <td><?= e($sa['permit_number']) ?></td>
                  <td><?= e($sa['manager_name']) ?></td>
                  <td><?= e($sa['email']) ?></td>
                  <td>
                    <span class="bplo-badge <?= (int) $sa['onboarding_completed'] === 1 ? 'badge-active' : 'badge-inactive' ?>">
                      <?= (int) $sa['onboarding_completed'] === 1 ? 'Onboarded' : 'Pending' ?>
                    </span>
                  </td>
                  <td>
                    <span class="bplo-badge <?= (int) $sa['account_active'] === 1 ? 'badge-active' : 'badge-inactive' ?>">
                      <?= (int) $sa['account_active'] === 1 ? 'Active' : 'Inactive' ?>
                    </span>
                  </td>
                  <td>
                    <form method="post" action="" style="margin:0; display:inline;">
                      <?= csrfField() ?>
                      <input type="hidden" name="action_toggle_status" value="1">
                      <input type="hidden" name="station_id" value="<?= (int) $sa['station_id'] ?>">
                      <input type="hidden" name="target_status" value="<?= (int) $sa['account_active'] === 1 ? 'Inactive' : 'Active' ?>">
                      <button class="btn btn-<?= (int) $sa['account_active'] === 1 ? 'secondary' : 'primary' ?>" type="submit" onclick="return confirm('Set account status to <?= (int) $sa['account_active'] === 1 ? 'Inactive' : 'Active' ?> for this station?')">
                        Set <?= (int) $sa['account_active'] === 1 ? 'Inactive' : 'Active' ?>
                      </button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
  <script>
    function copyToClipboard(btn, text) {
      navigator.clipboard.writeText(text).then(function () {
        var original = btn.textContent;
        btn.textContent = 'Copied!';
        btn.classList.add('btn-secondary');
        setTimeout(function () {
          btn.textContent = original;
        }, 1400);
      });
    }
  </script>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
