<?php
/**
 * BPLO Portal — Module 2.1: Station Account Management
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

use Bplo\Creational\StationProvisioningFactory;

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';

$bploUser = requireBplo();
$pdo = getDB();

$isSuperAdmin = (string) ($bploUser['role'] ?? '') === 'super_admin';

$pageTitle = 'Station Account Management';
$activeNav = 'station-accounts';

$errors = [];
$success = null;
$tempPassword = null;
$provisionedEmail = null;

$provisionAttempted = isPost() && isset($_POST['action_provision']);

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
                    $factory = new StationProvisioningFactory($pdo);
                    $result = $factory->provision($email);

                    if ($result['success'] === false) {
                        $errors[] = $result['error'];
                    } else {
                        $stationId = (int) $result['station_id'];

                        logActivity(
                            $pdo,
                            'bplo_user',
                            (int) $bploUser['id'],
                            'Provisioned Station Account',
                            sprintf('Provisioned placeholder station account #%d for email %s.', $stationId, $email)
                        );

                        $tempPassword = $result['temporary_password'];
                        $provisionedEmail = $email;
                        $success = 'Station account provisioned. Issue the email and temporary password below to the station owner.';
                    }
                } catch (Throwable) {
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
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Unable to update account status due to a database error.';
            }
        }
    }
}

// POST: Delete station account (super_admin only, data integrity guarded)
if (isPost() && isset($_POST['action_delete'])) {
    if (!$isSuperAdmin) {
        $errors[] = 'Only a Super Admin can delete station accounts.';
    } elseif (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    } else {
        $stationId = (int) ($_POST['station_id'] ?? 0);
        $stationName = (string) ($_POST['station_name'] ?? '');
        $managerEmail = (string) ($_POST['manager_email'] ?? '');

        if ($stationId <= 0) {
            $errors[] = 'Invalid station account deletion request.';
        } else {
            try {
                $pdo->beginTransaction();

                // Check for historical/regulatory records referencing this station
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM fuel_prices WHERE station_id = :id');
                $stmt->execute([':id' => $stationId]);
                $hasFuelPrices = (int) $stmt->fetchColumn() > 0;

                $stmt = $pdo->prepare('SELECT COUNT(*) FROM price_discrepancy_reports WHERE station_id = :id');
                $stmt->execute([':id' => $stationId]);
                $hasDiscrepancyReports = (int) $stmt->fetchColumn() > 0;

                $stmt = $pdo->prepare('SELECT COUNT(*) FROM station_fuel_types WHERE station_id = :id');
                $stmt->execute([':id' => $stationId]);
                $hasStationFuelTypes = (int) $stmt->fetchColumn() > 0;

                $stmt = $pdo->prepare('SELECT COUNT(*) FROM announcements WHERE target_station_id = :id');
                $stmt->execute([':id' => $stationId]);
                $hasAnnouncements = (int) $stmt->fetchColumn() > 0;

                if ($hasFuelPrices || $hasDiscrepancyReports || $hasStationFuelTypes || $hasAnnouncements) {
                    $pdo->rollBack();
                    $errors[] = 'Cannot delete station account for "' . e($stationName) . '" (' . e($managerEmail) . '): historical fuel price submissions, discrepancy reports, or other regulatory records exist. Use "Set Inactive" instead to preserve historical data.';
                } else {
                    // Fetch account email for login_attempts cleanup
                    $acctRow = $pdo->prepare('SELECT email FROM station_accounts WHERE station_id = :id LIMIT 1');
                    $acctRow->execute([':id' => $stationId]);
                    $acct = $acctRow->fetch();
                    $acctEmail = $acct ? (string) ($acct['email'] ?? '') : '';

                    // Delete the station_accounts record
                    $delAcct = $pdo->prepare('DELETE FROM station_accounts WHERE station_id = :id');
                    $delAcct->execute([':id' => $stationId]);

                    // Delete placeholder gasoline_stations record only if un-onboarded and unreferenced
                    $stationRow = $pdo->prepare('SELECT onboarding_completed FROM gasoline_stations WHERE id = :id LIMIT 1');
                    $stationRow->execute([':id' => $stationId]);
                    $station = $stationRow->fetch();
                    $onboarded = $station ? (int) ($station['onboarding_completed'] ?? 0) : 0;

                    if (!$onboarded) {
                        $delStation = $pdo->prepare('DELETE FROM gasoline_stations WHERE id = :id');
                        $delStation->execute([':id' => $stationId]);
                    }

                    // Cleanup login_attempts rows for this account's email
                    if ($acctEmail !== '') {
                        $pdo->prepare('DELETE FROM login_attempts WHERE email = :email')
                            ->execute([':email' => $acctEmail]);
                    }

                    logActivity(
                        $pdo,
                        'bplo_user',
                        (int) $bploUser['id'],
                        'Deleted Station Account',
                        sprintf(
                            'Deleted station account #%d ("%s", email: %s).%s',
                            $stationId,
                            $stationName,
                            $acctEmail,
                            $onboarded ? '' : ' Placeholder station record also removed.'
                        )
                    );

                    $pdo->commit();
                    $success = sprintf('Station account for "%s" (%s) deleted successfully.', $stationName, $acctEmail);
                }
            } catch (Throwable) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Unable to delete station account due to a database error.';
            }
        }
    }
}

$showModal = $provisionAttempted && (($tempPassword !== null && $provisionedEmail !== null) || $errors !== []);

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

    <div class="bplo-card" style="margin-top:20px;">
      <div class="bplo-card-header" style="display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap;">
        <div style="min-width:0; overflow:hidden;">
          <h2 class="bplo-card-title" style="overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">Account Status Control</h2>
        </div>
        <button class="btn btn-primary" type="button" onclick="openGenerateAccountModal()" style="flex-shrink:0; white-space:nowrap;">+ Generate Temporary Account</button>
      </div>
      <div class="bplo-table-wrap">
        <table class="bplo-table">
          <thead>
              <tr>
                <th style="width:16%; white-space: nowrap;">Station</th>
                <th style="width:12%; white-space: nowrap;">Permit No.</th>
                <th style="width:16%; white-space: nowrap;">Manager</th>
                <th style="width:22%; white-space: nowrap;">Email</th>
                <th style="width:10%; white-space: nowrap;">Onboarding</th>
                <th style="width:12%; white-space: nowrap;">Status</th>
                <th style="width:12%; white-space: nowrap;">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($stationAccounts as $sa): ?>
                <tr>
                  <td>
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
                      <button class="btn btn-<?= (int) $sa['account_active'] === 1 ? 'secondary' : 'primary' ?>" type="submit" onclick="return confirm('Set account status to <?= (int) $sa['account_active'] === 1 ? 'Inactive' : 'Active' ?> for this station?')" style="white-space: nowrap;">
                        Set <?= (int) $sa['account_active'] === 1 ? 'Inactive' : 'Active' ?>
                      </button>
                    </form>
                    <?php if ($isSuperAdmin): ?>
                    <form method="post" action="" style="margin:0; display:inline; margin-left:6px;">
                      <?= csrfField() ?>
                      <input type="hidden" name="action_delete" value="1">
                      <input type="hidden" name="station_id" value="<?= (int) $sa['station_id'] ?>">
                      <input type="hidden" name="station_name" value="<?= e($sa['station_name']) ?>">
                      <input type="hidden" name="manager_email" value="<?= e($sa['email']) ?>">
                      <button class="btn btn-secondary" type="submit" style="color:#b91c1c; border-color:#fecaca; white-space: nowrap;" onclick="return confirm(<?= json_encode('Delete station account for "' . $sa['station_name'] . '" (' . $sa['email'] . ')?\n\nThis will permanently remove the account. Historical fuel prices and discrepancy reports will be preserved and the station record will be removed if it has no onboarding data.'); ?>);">
                        Delete
                      </button>
                    </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
  </div>

  <div class="bplo-modal" id="generateAccountModal" aria-hidden="true" role="dialog" aria-modal="true" aria-label="Generate Temporary Account">
    <div class="bplo-modal-backdrop" onclick="closeGenerateAccountModal()"></div>
    <div class="bplo-modal-panel">
      <div class="bplo-modal-header">
        <h3 class="bplo-modal-title">Generate Temporary Account</h3>
        <button class="bplo-modal-close" onclick="closeGenerateAccountModal()" aria-label="Close">×</button>
      </div>
      <div class="bplo-modal-body">
        <p class="text-muted" style="font-size:0.85rem; margin-bottom:16px;">Station profile details are completed by the Station Manager during first-login onboarding.</p>

        <?php if ($errors !== []): ?>
          <div class="alert alert-danger" id="generateAccountError" role="alert">
            <ul style="margin:0; padding-left:18px;">
              <?php foreach ($errors as $err): ?>
                <li><?= e($err) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
          <div class="bplo-form-actions" id="generateAccountErrorActions" style="margin-top:14px;">
            <button type="button" class="btn btn-secondary" onclick="resetGenerateAccountForm()">Try Another Email</button>
            <button type="button" class="btn btn-secondary" onclick="closeGenerateAccountModal()">Close</button>
          </div>
        <?php endif; ?>

        <?php if ($tempPassword !== null && $provisionedEmail !== null): ?>
          <div class="bplo-table-wrap" style="max-width:none;">
            <table class="bplo-table" style="font-size:0.85rem;">
              <tbody>
                <tr>
                  <th style="width:34%; white-space:nowrap;">Station Login Email</th>
                  <td><?= e($provisionedEmail) ?></td>
                </tr>
                <tr>
                  <th style="width:34%; white-space:nowrap;">Temporary Password</th>
                  <td><strong><?= e($tempPassword) ?></strong></td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="bplo-form-actions" style="margin-top:14px;">
            <button class="btn btn-secondary" type="button" onclick="copyToClipboard(this, '<?= e($tempPassword) ?>');">Copy Password</button>
            <button class="btn btn-secondary" type="button" onclick="copyToClipboard(this, '<?= e($provisionedEmail) ?>');">Copy Email</button>
            <button class="btn btn-primary" type="button" onclick="closeGenerateAccountModal()">Done</button>
            <p class="text-muted" style="margin:10px 0 0; font-size:0.8rem;">This temporary password is shown only once. The station manager must change it during first-login onboarding.</p>
          </div>
        <?php endif; ?>

        <?php if ($errors === [] && $tempPassword === null): ?>
          <form id="generateAccountForm" method="post" action="" novalidate>
            <?= csrfField() ?>
            <input type="hidden" name="action_provision" value="1">
            <div class="form-group">
              <label class="form-label" for="modalEmail">Station Login Email</label>
              <input class="form-control" type="email" id="modalEmail" name="email" required placeholder="manager@station.example.com">
            </div>
            <div class="bplo-form-actions" style="margin-top:14px;">
              <button type="button" class="btn btn-secondary" onclick="closeGenerateAccountModal()">Cancel</button>
              <button class="btn btn-primary" type="submit">Generate Temporary Account</button>
            </div>
          </form>
        <?php endif; ?>

        <?php if ($errors !== [] || $tempPassword !== null): ?>
          <form id="generateAccountForm" method="post" action="" novalidate style="display:none;">
            <?= csrfField() ?>
            <input type="hidden" name="action_provision" value="1">
            <div class="form-group">
              <label class="form-label" for="modalEmail">Station Login Email</label>
              <input class="form-control" type="email" id="modalEmail" name="email" required placeholder="manager@station.example.com">
            </div>
            <div class="bplo-form-actions" style="margin-top:14px;">
              <button type="button" class="btn btn-secondary" onclick="closeGenerateAccountModal()">Cancel</button>
              <button class="btn btn-primary" type="submit">Generate Temporary Account</button>
            </div>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <script>
    function openGenerateAccountModal() {
      var modal = document.getElementById('generateAccountModal');
      if (modal) {
        modal.setAttribute('aria-hidden', 'false');
        modal.style.display = 'flex';
        document.body.style.overflow = 'hidden';
      }
    }

    function closeGenerateAccountModal() {
      resetGenerateAccountForm();
      var modal = document.getElementById('generateAccountModal');
      if (modal) {
        modal.setAttribute('aria-hidden', 'true');
        modal.style.display = 'none';
        document.body.style.overflow = '';
      }
    }

    function resetGenerateAccountForm() {
      var form = document.getElementById('generateAccountForm');
      var errorDiv = document.getElementById('generateAccountError');
      var errorActions = document.getElementById('generateAccountErrorActions');
      var emailInput = document.getElementById('modalEmail');

      if (form) { form.style.display = 'block'; form.reset(); }
      if (errorDiv) { errorDiv.style.display = 'none'; }
      if (errorActions) { errorActions.style.display = 'none'; }
      if (emailInput) { emailInput.focus(); }
    }

    (function () {
      var modal = document.getElementById('generateAccountModal');
      if (modal && <?= $showModal ? 'true' : 'false' ?>) {
        openGenerateAccountModal();
      }
    })();

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        closeGenerateAccountModal();
      }
    });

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
