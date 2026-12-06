<?php
/**
 * BPLO Portal — Station Account Provisioning
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 2) . '/includes/station_account_setup.php';

$bploUser = requireBplo();
$pdo = getDB();
ensureStationAccountSetupColumns($pdo);

$error = null;
$emailInput = '';
$selectedStationId = 0;
$pendingCredential = $_SESSION['_station_temp_credential'] ?? null;
$temporaryCredential = null;
if (
    is_array($pendingCredential)
    && (int) ($pendingCredential['bplo_id'] ?? 0) === (int) $bploUser['id']
    && (int) ($pendingCredential['issued_at'] ?? 0) >= time() - 300
) {
    $temporaryCredential = $pendingCredential;
}
unset($_SESSION['_station_temp_credential']);

if (isPost()) {
    $selectedStationId = filter_var($_POST['station_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $emailInput = trim((string) ($_POST['email'] ?? ''));
    $token = $_POST['csrf_token'] ?? null;

    if (!verifyCsrfToken(is_string($token) ? $token : null)) {
        $error = 'Your security token expired. Please refresh the page and try again.';
    } elseif ($selectedStationId < 1) {
        $error = 'Select a valid station.';
    } elseif ($emailInput === '' || strlen($emailInput) > 150 || !filter_var($emailInput, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid manager email address (maximum 150 characters).';
    } else {
        $temporaryPassword = bin2hex(random_bytes(12));
        try {
            $pdo->beginTransaction();

            $stationStmt = $pdo->prepare(
                'SELECT id, station_name, is_active
                 FROM gasoline_stations
                 WHERE id = :station_id
                 FOR UPDATE'
            );
            $stationStmt->execute([':station_id' => $selectedStationId]);
            $stationRecord = $stationStmt->fetch();
            if (!$stationRecord) {
                throw new DomainException('The selected station does not exist.');
            }
            if (empty($stationRecord['is_active'])) {
                throw new DomainException('Accounts can only be provisioned for active stations.');
            }

            $existingStationAccount = $pdo->prepare(
                'SELECT id
                 FROM station_accounts
                 WHERE station_id = :station_id
                 LIMIT 1'
            );
            $existingStationAccount->execute([':station_id' => $selectedStationId]);
            if ($existingStationAccount->fetchColumn()) {
                throw new DomainException('This station already has a manager account.');
            }

            $existingEmail = $pdo->prepare(
                'SELECT id
                 FROM station_accounts
                 WHERE email = :email
                 LIMIT 1'
            );
            $existingEmail->execute([':email' => $emailInput]);
            if ($existingEmail->fetchColumn()) {
                throw new DomainException('That email is already associated with another station account.');
            }

            $insertAccount = $pdo->prepare(
                'INSERT INTO station_accounts
                    (station_id, full_name, email, password_hash, must_complete_registration, must_change_password)
                 VALUES
                    (:station_id, :full_name, :email, :password_hash, 1, 1)'
            );
            $insertAccount->execute([
                ':station_id' => $selectedStationId,
                ':full_name' => 'Pending Registration',
                ':email' => $emailInput,
                ':password_hash' => password_hash($temporaryPassword, PASSWORD_DEFAULT),
            ]);
            $accountId = (int) $pdo->lastInsertId();

            $resetStation = $pdo->prepare(
                'UPDATE gasoline_stations
                 SET onboarding_completed = 0
                 WHERE id = :station_id'
            );
            $resetStation->execute([':station_id' => $selectedStationId]);

            $details = sprintf(
                'Provisioned first-time manager account #%d for station #%d (%s); temporary credentials issued.',
                $accountId,
                $selectedStationId,
                $stationRecord['station_name']
            );
            if (!logActivity($pdo, 'bplo', (int) $bploUser['id'], 'STATION_ACCOUNT_PROVISIONED', $details)) {
                throw new RuntimeException('Unable to record station-account provisioning in the activity log.');
            }

            $pdo->commit();
            $_SESSION['_station_temp_credential'] = [
                'bplo_id' => (int) $bploUser['id'],
                'issued_at' => time(),
                'email' => $emailInput,
                'password' => $temporaryPassword,
                'station_name' => (string) $stationRecord['station_name'],
            ];
            redirect(BASE_URL . '/bplo/station-accounts.php');
        } catch (DomainException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (($e->errorInfo[1] ?? null) === 1062) {
                $error = 'The station already has an account or that email is already in use.';
            } else {
                error_log('BPLO station-account provisioning failed: ' . $e->getMessage());
                $error = 'Unable to provision the station account right now. No changes were saved; please try again.';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('BPLO station-account provisioning failed: ' . $e->getMessage());
            $error = 'Unable to provision the station account right now. No changes were saved; please try again.';
        }
    }
}

$stations = $pdo->query(
    'SELECT
        gs.id,
        gs.station_name,
        gs.barangay,
        gs.is_active,
        sa.id AS account_id,
        sa.full_name AS manager_name,
        sa.email AS manager_email,
        sa.must_complete_registration,
        sa.must_change_password,
        sa.is_active AS account_active
     FROM gasoline_stations gs
     LEFT JOIN station_accounts sa ON sa.station_id = gs.id
     ORDER BY gs.station_name ASC'
)->fetchAll();

if ($temporaryCredential !== null) {
    header('Cache-Control: no-store, private');
    header('Pragma: no-cache');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Station Accounts — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/bplo/index.php"><?= e(APP_NAME) ?> — BPLO Portal</a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/bplo/stations.php">Stations</a>
      <a href="<?= e(BASE_URL) ?>/bplo/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <section class="card">
      <h1 class="card-title">Station Manager Accounts</h1>
      <p class="text-muted">Create an account for a registered station. The manager must complete station registration and replace the temporary password before reaching the dashboard.</p>

      <?php if ($error !== null): ?>
        <div class="alert alert-danger"><?= e($error) ?></div>
      <?php endif; ?>

      <?php if (is_array($temporaryCredential)): ?>
        <div class="alert alert-success">
          <strong>Account provisioned for <?= e($temporaryCredential['station_name']) ?>.</strong>
          <p>Provide these credentials to the manager through a secure channel. This temporary password is shown only once and is not stored in plain text.</p>
          <p><strong>Email:</strong> <code><?= e($temporaryCredential['email']) ?></code></p>
          <p><strong>Temporary password:</strong> <code><?= e($temporaryCredential['password']) ?></code></p>
          <p class="text-muted">The manager must complete registration and change this password at first sign-in.</p>
        </div>
      <?php endif; ?>

      <?php
      $stationsWithoutAccounts = array_filter(
          $stations,
          static fn (array $row): bool => $row['account_id'] === null && (int) $row['is_active'] === 1
      );
      ?>
      <?php if (!empty($stationsWithoutAccounts)): ?>
        <h2>Provision a Manager</h2>
        <form method="post" action="">
          <?= csrfField() ?>
          <div class="form-group">
            <label class="form-label" for="station_id">Registered Station</label>
            <select class="form-control" id="station_id" name="station_id" required>
              <option value="">Select a station</option>
              <?php foreach ($stationsWithoutAccounts as $row): ?>
                <option value="<?= (int) $row['id'] ?>" <?= $selectedStationId === (int) $row['id'] ? 'selected' : '' ?>>
                  <?= e($row['station_name']) ?> — <?= e($row['barangay']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label" for="email">Manager Email Address</label>
            <input class="form-control" type="email" id="email" name="email" maxlength="150" value="<?= e($emailInput) ?>" required autocomplete="email">
          </div>
          <button class="btn btn-primary" type="submit">Create Account and Generate Temporary Password</button>
        </form>
      <?php else: ?>
        <p class="text-muted">There are no active registered stations without a manager account.</p>
      <?php endif; ?>
    </section>

    <section class="card">
      <h2 class="card-title">Registered Station Accounts</h2>
      <div class="table-responsive">
        <table class="data-table">
          <thead>
            <tr>
              <th>Station</th>
              <th>Barangay</th>
              <th>Manager</th>
              <th>Email</th>
              <th>Account Status</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($stations as $row): ?>
              <tr>
                <td><?= e($row['station_name']) ?></td>
                <td><?= e($row['barangay']) ?></td>
                <?php if ($row['account_id'] === null): ?>
                  <td colspan="3">No account<?= empty($row['is_active']) ? ' — station inactive' : '' ?></td>
                <?php else: ?>
                  <td><?= e($row['manager_name']) ?></td>
                  <td><?= e($row['manager_email']) ?></td>
                  <td>
                    <?php if (empty($row['account_active'])): ?>
                      Account inactive
                    <?php elseif (!empty($row['must_complete_registration'])): ?>
                      Registration required
                    <?php elseif (!empty($row['must_change_password'])): ?>
                      Password change required
                    <?php else: ?>
                      Active
                    <?php endif; ?>
                  </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
            <?php if (empty($stations)): ?>
              <tr><td colspan="5" class="text-muted">No stations are registered yet.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
  </main>
</body>
</html>
