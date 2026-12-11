<?php
/**
 * Gasoline Station Portal — First-Time Station Registration
 * Completes station and operator details before requiring a temporary-password change.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 2) . '/includes/station_account_setup.php';

$station = requireStation(allowOnboarding: true);
$pdo = getDB();
ensureStationAccountSetupColumns($pdo);

$registrationStmt = $pdo->prepare(
    'SELECT
        sa.id AS account_id,
        sa.station_id,
        sa.full_name,
        sa.email,
        sa.must_complete_registration,
        sa.must_change_password,
        gs.station_name,
        gs.barangay,
        gs.address,
        gs.contact_number,
        gs.latitude,
        gs.longitude,
        gs.onboarding_completed
     FROM station_accounts sa
     INNER JOIN gasoline_stations gs ON gs.id = sa.station_id
     WHERE sa.id = :account_id
       AND sa.station_id = :station_id
     LIMIT 1'
);
$registrationStmt->execute([
    ':account_id' => (int) $station['account_id'],
    ':station_id' => (int) $station['station_id'],
]);
$registration = $registrationStmt->fetch();
if (!$registration) {
    logoutPortalSession('station_user');
    redirect(BASE_URL . '/station/login.php');
}

if (empty($registration['must_complete_registration']) && !empty($registration['onboarding_completed'])) {
    if (!empty($registration['must_change_password'])) {
        redirect(BASE_URL . '/station/change-password.php');
    }
    redirect(BASE_URL . '/station/index.php');
}

$values = [
    'station_name' => (string) $registration['station_name'],
    'address' => (string) $registration['address'],
    'barangay' => (string) $registration['barangay'],
    'contact_number' => (string) ($registration['contact_number'] ?? ''),
    'latitude' => (string) ($registration['latitude'] ?? ''),
    'longitude' => (string) ($registration['longitude'] ?? ''),
    'full_name' => (string) $registration['full_name'],
    'email' => (string) $registration['email'],
];

foreach ([
    'station_name' => static fn(string $value): bool => str_starts_with($value, 'Pending Registration'),
    'address' => static fn(string $value): bool => $value === 'Pending first-login onboarding',
    'barangay' => static fn(string $value): bool => $value === 'Pending',
    'full_name' => static fn(string $value): bool => $value === 'Pending Onboarding',
] as $field => $isPendingValue) {
    if ($isPendingValue($values[$field])) {
        $values[$field] = '';
    }
}
$errors = [];

if (isPost()) {
    if (!verifyCsrfToken(isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null)) {
        $errors[] = 'Your security token expired. Please refresh the page and try again.';
    } else {
        foreach (array_keys($values) as $field) {
            $values[$field] = trim((string) ($_POST[$field] ?? ''));
        }

        $limits = [
            'station_name' => 150,
            'address' => 255,
            'barangay' => 100,
            'contact_number' => 40,
            'full_name' => 120,
            'email' => 150,
        ];
        foreach ($limits as $field => $limit) {
            if (mb_strlen($values[$field]) > $limit) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . " must be {$limit} characters or fewer.";
            }
        }

        $coordinates = [];
        foreach (['latitude', 'longitude'] as $coordinate) {
            $rawCoordinate = $values[$coordinate];
            if ($rawCoordinate === '') {
                $errors[] = ucfirst($coordinate) . ' is required.';
                continue;
            }
            if (!preg_match('/^-?\d+(?:\.\d{1,10})?$/D', $rawCoordinate)) {
                $errors[] = ucfirst($coordinate) . ' must be a valid decimal coordinate.';
                continue;
            }

            $coordinateValue = (float) $rawCoordinate;
            $minimum = $coordinate === 'latitude' ? 6.60 : 125.90;
            $maximum = $coordinate === 'latitude' ? 7.25 : 126.60;
            if ($coordinateValue < $minimum || $coordinateValue > $maximum) {
                $errors[] = ucfirst($coordinate) . " must be within Mati City's map range ({$minimum} to {$maximum}).";
                continue;
            }
            $coordinates[$coordinate] = number_format(round($coordinateValue, 7), 7, '.', '');
        }

        foreach ([
            'station_name' => 'Gasoline station name',
            'address' => 'Complete station address',
            'barangay' => 'Barangay',
            'contact_number' => 'Station contact number',
            'full_name' => 'Operator full name',
        ] as $field => $label) {
            if ($values[$field] === '') {
                $errors[] = $label . ' is required.';
            }
        }
        if ($values['email'] === '' || !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid operator email address.';
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                $lockStmt = $pdo->prepare(
                    'SELECT
                        sa.must_complete_registration,
                        sa.must_change_password,
                        sa.full_name,
                        sa.email,
                        gs.station_name,
                        gs.barangay,
                        gs.onboarding_completed
                     FROM station_accounts sa
                     INNER JOIN gasoline_stations gs ON gs.id = sa.station_id
                     WHERE sa.id = :account_id
                       AND sa.station_id = :station_id
                     FOR UPDATE'
                );
                $lockStmt->execute([
                    ':account_id' => (int) $station['account_id'],
                    ':station_id' => (int) $station['station_id'],
                ]);
                $lockedRegistration = $lockStmt->fetch();
                if (!$lockedRegistration) {
                    throw new RuntimeException('The station account could not be verified.');
                }
                if (
                    (int) $lockedRegistration['must_complete_registration'] !== 1
                    && (int) $lockedRegistration['onboarding_completed'] === 1
                ) {
                    $pdo->rollBack();
                    $_SESSION['station_user']['station_name'] = $lockedRegistration['station_name'];
                    $_SESSION['station_user']['full_name'] = $lockedRegistration['full_name'];
                    $_SESSION['station_user']['email'] = $lockedRegistration['email'];
                    $_SESSION['station_user']['barangay'] = $lockedRegistration['barangay'];
                    $_SESSION['station_user']['must_complete_registration'] = 0;
                    $_SESSION['station_user']['onboarding_completed'] = 1;
                    $_SESSION['station_user']['must_change_password'] = (int) $lockedRegistration['must_change_password'];
                    redirect(BASE_URL . '/station/login.php');
                }

                $emailCheck = $pdo->prepare(
                    'SELECT COUNT(*)
                     FROM station_accounts
                     WHERE email = :email
                       AND id <> :account_id'
                );
                $emailCheck->execute([
                    ':email' => $values['email'],
                    ':account_id' => (int) $station['account_id'],
                ]);
                if ((int) $emailCheck->fetchColumn() > 0) {
                    $pdo->rollBack();
                    $errors[] = 'That operator email is already associated with another station account.';
                } else {
                    $updateStation = $pdo->prepare(
                        'UPDATE gasoline_stations
                         SET station_name = :station_name,
                             address = :address,
                             barangay = :barangay,
                             contact_number = :contact_number,
                             latitude = :latitude,
                             longitude = :longitude,
                             onboarding_completed = 1
                         WHERE id = :station_id'
                    );
                    $updateStation->execute([
                        ':station_name' => $values['station_name'],
                        ':address' => $values['address'],
                        ':barangay' => $values['barangay'],
                        ':contact_number' => $values['contact_number'],
                        ':latitude' => $coordinates['latitude'],
                        ':longitude' => $coordinates['longitude'],
                        ':station_id' => (int) $station['station_id'],
                    ]);

                    $updateAccount = $pdo->prepare(
                        'UPDATE station_accounts
                         SET full_name = :full_name,
                             email = :email,
                             must_complete_registration = 0
                         WHERE id = :account_id
                           AND station_id = :station_id'
                    );
                    $updateAccount->execute([
                        ':full_name' => $values['full_name'],
                        ':email' => $values['email'],
                        ':account_id' => (int) $station['account_id'],
                        ':station_id' => (int) $station['station_id'],
                    ]);

                    $details = sprintf(
                        'First-time registration completed for station #%d (%s); operator details and contact information were registered.',
                        (int) $station['station_id'],
                        $values['station_name']
                    );
                    if (!logActivity($pdo, 'station', (int) $station['account_id'], 'STATION_REGISTRATION_COMPLETED', $details)) {
                        throw new RuntimeException('Unable to record station registration in the activity log.');
                    }

                    $pdo->commit();
                    $_SESSION['station_user']['station_name'] = $values['station_name'];
                    $_SESSION['station_user']['full_name'] = $values['full_name'];
                    $_SESSION['station_user']['email'] = $values['email'];
                    $_SESSION['station_user']['barangay'] = $values['barangay'];
                    $_SESSION['station_user']['onboarding_completed'] = 1;
                    $_SESSION['station_user']['must_complete_registration'] = 0;
                    $_SESSION['station_user']['must_change_password'] = (int) $lockedRegistration['must_change_password'];

                    if ((int) $lockedRegistration['must_change_password'] === 1) {
                        redirect(BASE_URL . '/station/change-password.php');
                    }
                    setFlash('success', 'Station registration is complete. Your station details are now available to BPLO and the public portal.');
                    redirect(BASE_URL . '/station/index.php');
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if (($e->errorInfo[1] ?? null) === 1062) {
                    $errors[] = 'That operator email is already associated with another station account.';
                } else {
                    error_log('Station first-time registration failed: ' . $e->getMessage());
                    $errors[] = 'Unable to complete registration right now. No changes were saved; please try again.';
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Station first-time registration failed: ' . $e->getMessage());
                $errors[] = 'Unable to complete registration right now. No changes were saved; please try again.';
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
  <title>Station Registration — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css?v=<?= e((string) (@filemtime(ROOT_PATH . '/assets/css/main.css') ?: '1')) ?>">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/station.css?v=<?= e((string) (@filemtime(ROOT_PATH . '/assets/css/station.css') ?: '1')) ?>">
</head>
<body class="station-setup-page">
  <header class="station-setup-topbar">
    <div class="station-setup-brand">
      <span class="sidebar-brand-icon" aria-hidden="true">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M3 22V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v18"/>
          <path d="M3 22h12"/>
          <path d="M15 7h2a2 2 0 0 1 2 2v7a2 2 0 0 0 2 2 2 2 0 0 0 2-2V9.83a2 2 0 0 0-.59-1.42L19 5"/>
          <rect x="6" y="6" width="6" height="5" rx="1"/>
        </svg>
      </span>
      <span>
        <?= e(APP_NAME) ?>
        <span class="station-setup-brand-sub">Station Manager Portal &middot; Station Registration</span>
      </span>
    </div>
    <nav>
      <a class="station-setup-logout" href="<?= e(BASE_URL) ?>/station/login.php?logout=1">Sign Out</a>
    </nav>
  </header>

  <main class="station-setup-main">
    <section class="station-setup-card" aria-labelledby="station-reg-heading">
      <div class="station-setup-header">
        <h1 class="station-setup-title" id="station-reg-heading">Complete Station Registration</h1>
        <p class="station-setup-desc">
          Enter the station and operator details registered with BPLO. 
          <?php if (!empty($registration['must_change_password'])): ?>
            After registration, you will be prompted to replace your temporary password before accessing the dashboard.
          <?php endif; ?>
        </p>
      </div>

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

        <div class="station-setup-section">
          <h2 class="station-setup-section-title">Gasoline Station Information</h2>
          <div class="form-group">
            <label class="form-label" for="station_name">Gasoline Station Name</label>
            <input class="form-control" type="text" id="station_name" name="station_name" maxlength="150" value="<?= e($values['station_name']) ?>" required autocomplete="organization">
          </div>
          <div class="form-group">
            <label class="form-label" for="address">Complete Address of the Station</label>
            <input class="form-control" type="text" id="address" name="address" maxlength="255" value="<?= e($values['address']) ?>" required autocomplete="street-address">
          </div>
          <div class="form-grid-2">
            <div class="form-group">
              <label class="form-label" for="barangay">Barangay</label>
              <input class="form-control" type="text" id="barangay" name="barangay" maxlength="100" value="<?= e($values['barangay']) ?>" required>
            </div>
            <div class="form-group">
              <label class="form-label" for="contact_number">Station Contact Details</label>
              <input class="form-control" type="tel" id="contact_number" name="contact_number" maxlength="40" value="<?= e($values['contact_number']) ?>" required autocomplete="tel">
            </div>
          </div>
          <fieldset class="profile-location-fields">
            <legend class="form-label">Map Location <span class="text-muted"></span></legend>
            <div class="form-grid-2">
              <div class="form-group">
                <label class="form-label" for="latitude">Latitude</label>
                <input class="form-control" type="number" id="latitude" name="latitude" min="6.60" max="7.25" step="any" value="<?= e($values['latitude']) ?>" placeholder="e.g. 6.9500" required>
              </div>
              <div class="form-group">
                <label class="form-label" for="longitude">Longitude</label>
                <input class="form-control" type="number" id="longitude" name="longitude" min="125.90" max="126.60" step="any" value="<?= e($values['longitude']) ?>" placeholder="e.g. 126.2167" required>
              </div>
            </div>
            <span class="text-muted" style="font-size: 0.78rem;">Enter the station's GPS coordinates within Mati City. Find them in Google Maps by right-clicking the station location and selecting the coordinates.</span>
          </fieldset>
        </div>

        <div class="station-setup-section">
          <h2 class="station-setup-section-title">Authorized Operator Details</h2>
          <div class="form-grid-2">
            <div class="form-group">
              <label class="form-label" for="full_name">Operator Full Name</label>
              <input class="form-control" type="text" id="full_name" name="full_name" maxlength="120" value="<?= e($values['full_name']) ?>" required autocomplete="name">
            </div>
            <div class="form-group">
              <label class="form-label" for="email">Operator Email Address</label>
              <input class="form-control" type="email" id="email" name="email" maxlength="150" value="<?= e($values['email']) ?>" required autocomplete="email">
            </div>
          </div>
        </div>

        <button class="btn btn-primary station-setup-submit" type="submit">
          <?= !empty($registration['must_change_password']) ? 'Save &amp; Continue to Password Setup' : 'Complete Registration' ?>
        </button>
      </form>   

      <footer class="station-setup-footer">
      </footer>
    </section>
  </main>
</body>
</html>
