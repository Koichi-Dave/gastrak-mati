<?php
/**
 * Gasoline Station Portal — Station Profile Management
 * Allows station managers to maintain registered public-facing station details.
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once __DIR__ . '/_layout.php';

$station = requireStation();
$stationId = (int) $station['station_id'];
$accountId = (int) $station['account_id'];
$pdo = getDB();

$profileStmt = $pdo->prepare(
    'SELECT
        gs.station_name,
        gs.brand,
        gs.permit_number,
        gs.barangay,
        gs.address,
        gs.contact_number,
        gs.latitude,
        gs.longitude,
        sa.full_name,
        sa.email
     FROM gasoline_stations gs
     INNER JOIN station_accounts sa ON sa.station_id = gs.id
     WHERE gs.id = :station_id
       AND sa.id = :account_id
     LIMIT 1'
);
$profileStmt->execute([
    ':station_id' => $stationId,
    ':account_id' => $accountId,
]);
$profile = $profileStmt->fetch();

if (!$profile) {
    logoutPortalSession('station_user');
    redirect(BASE_URL . '/station/login.php');
}

$formValues = [
    'full_name' => (string) $profile['full_name'],
    'station_name' => (string) $profile['station_name'],
    'brand' => (string) $profile['brand'],
    'barangay' => (string) $profile['barangay'],
    'address' => (string) $profile['address'],
    'contact_number' => (string) ($profile['contact_number'] ?? ''),
    'email' => (string) $profile['email'],
    'latitude' => (string) ($profile['latitude'] ?? ''),
    'longitude' => (string) ($profile['longitude'] ?? ''),
];
$errors = [];

if (isPost()) {
    if (!verifyCsrfToken(isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null)) {
        $errors[] = 'Your security token expired. Please refresh the page and try again.';
    } else {
        foreach (array_keys($formValues) as $field) {
            $formValues[$field] = trim((string) ($_POST[$field] ?? ''));
        }

        $maxLengths = [
            'full_name' => 120,
            'station_name' => 150,
            'brand' => 80,
            'barangay' => 100,
            'address' => 255,
            'contact_number' => 40,
        ];

        foreach ($maxLengths as $field => $maxLength) {
            if (mb_strlen($formValues[$field]) > $maxLength) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . " must be {$maxLength} characters or fewer.";
            }
        }

        if ($formValues['full_name'] === '') {
            $errors[] = 'Manager name is required.';
        }
        if ($formValues['station_name'] === '') {
            $errors[] = 'Station name is required.';
        }
        if ($formValues['barangay'] === '') {
            $errors[] = 'Barangay is required.';
        }
        if ($formValues['address'] === '') {
            $errors[] = 'Street address is required.';
        }
        if ($formValues['email'] === '' || !filter_var($formValues['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid station account email address.';
        } elseif (mb_strlen($formValues['email']) > 150) {
            $errors[] = 'Email address must be 150 characters or fewer.';
        }

        $latitude = null;
        $longitude = null;
        foreach (['latitude', 'longitude'] as $coordinate) {
            $rawCoordinate = $formValues[$coordinate];
            if ($rawCoordinate !== '' && !preg_match('/^-?\d+(?:\.\d{1,10})?$/D', $rawCoordinate)) {
                $errors[] = ucfirst($coordinate) . ' must be a valid decimal coordinate.';
            } elseif ($rawCoordinate !== '' && !is_numeric($rawCoordinate)) {
                $errors[] = ucfirst($coordinate) . ' must be a valid decimal coordinate.';
            } elseif ($rawCoordinate !== '') {
                $coordinateValue = (float) $rawCoordinate;
                $minimum = $coordinate === 'latitude' ? -90 : -180;
                $maximum = $coordinate === 'latitude' ? 90 : 180;
                if ($coordinateValue < $minimum || $coordinateValue > $maximum) {
                    $errors[] = ucfirst($coordinate) . " must be between {$minimum} and {$maximum}.";
                } elseif ($coordinate === 'latitude') {
                    $latitude = round($coordinateValue, 7);
                } else {
                    $longitude = round($coordinateValue, 7);
                }
            }
        }

        if (($latitude === null) !== ($longitude === null)) {
            $errors[] = 'Enter both latitude and longitude, or leave both blank.';
        }

        if (empty($errors)) {
            $newValues = [
                'full_name' => $formValues['full_name'],
                'station_name' => $formValues['station_name'],
                'brand' => $formValues['brand'],
                'barangay' => $formValues['barangay'],
                'address' => $formValues['address'],
                'contact_number' => $formValues['contact_number'] === '' ? null : $formValues['contact_number'],
                'email' => $formValues['email'],
                'latitude' => $latitude === null ? null : number_format($latitude, 7, '.', ''),
                'longitude' => $longitude === null ? null : number_format($longitude, 7, '.', ''),
            ];
            $originalValues = [
                'full_name' => (string) $profile['full_name'],
                'station_name' => (string) $profile['station_name'],
                'brand' => (string) $profile['brand'],
                'barangay' => (string) $profile['barangay'],
                'address' => (string) $profile['address'],
                'contact_number' => $profile['contact_number'] === null ? null : (string) $profile['contact_number'],
                'email' => (string) $profile['email'],
                'latitude' => $profile['latitude'] === null ? null : number_format((float) $profile['latitude'], 7, '.', ''),
                'longitude' => $profile['longitude'] === null ? null : number_format((float) $profile['longitude'], 7, '.', ''),
            ];
            $fieldLabels = [
                'full_name' => 'Manager name',
                'station_name' => 'Station name',
                'brand' => 'Brand',
                'barangay' => 'Barangay',
                'address' => 'Street address',
                'contact_number' => 'Contact number',
                'email' => 'Account email',
                'latitude' => 'Latitude',
                'longitude' => 'Longitude',
            ];
            $changes = [];

            foreach ($newValues as $field => $newValue) {
                if ($newValue !== $originalValues[$field]) {
                    $changes[$fieldLabels[$field]] = [
                        'from' => $originalValues[$field],
                        'to' => $newValue,
                    ];
                }
            }

            if ($changes !== []) {
                try {
                    $pdo->beginTransaction();

                    $updateStation = $pdo->prepare(
                        'UPDATE gasoline_stations
                         SET station_name = :station_name,
                             brand = :brand,
                             barangay = :barangay,
                             address = :address,
                             contact_number = :contact_number,
                             latitude = :latitude,
                             longitude = :longitude
                         WHERE id = :station_id'
                    );
                    $updateStation->execute([
                        ':station_name' => $newValues['station_name'],
                        ':brand' => $newValues['brand'],
                        ':barangay' => $newValues['barangay'],
                        ':address' => $newValues['address'],
                        ':contact_number' => $newValues['contact_number'],
                        ':latitude' => $newValues['latitude'],
                        ':longitude' => $newValues['longitude'],
                        ':station_id' => $stationId,
                    ]);

                    $updateAccount = $pdo->prepare(
                        'UPDATE station_accounts
                         SET full_name = :full_name,
                             email = :email
                         WHERE id = :account_id
                           AND station_id = :station_id'
                    );
                    $updateAccount->execute([
                        ':full_name' => $newValues['full_name'],
                        ':email' => $newValues['email'],
                        ':account_id' => $accountId,
                        ':station_id' => $stationId,
                    ]);

                    $details = json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    if ($details === false || !logActivity($pdo, 'station', $accountId, 'STATION_PROFILE_UPDATED', $details)) {
                        throw new RuntimeException('Unable to record the profile change in the activity log.');
                    }

                    $pdo->commit();

                    $_SESSION['station_user']['station_name'] = $newValues['station_name'];
                    $_SESSION['station_user']['full_name'] = $newValues['full_name'];
                    $_SESSION['station_user']['brand'] = $newValues['brand'];
                    $_SESSION['station_user']['barangay'] = $newValues['barangay'];
                    $_SESSION['station_user']['email'] = $newValues['email'];
                    setFlash('success', 'Station profile updated. Public-facing station information has been synchronized.');
                    redirect(BASE_URL . '/station/profile.php');
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    if (($e->errorInfo[1] ?? null) === 1062) {
                        $errors[] = 'That email address is already associated with another account.';
                    } else {
                        error_log('Station profile update failed: ' . $e->getMessage());
                        $errors[] = 'Unable to save the station profile right now. No changes were saved; please try again.';
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Station profile update failed: ' . $e->getMessage());
                    $errors[] = 'Unable to save the station profile right now. No changes were saved; please try again.';
                }
            } else {
                setFlash('success', 'Your station profile is already up to date.');
                redirect(BASE_URL . '/station/profile.php');
            }
        }
    }
}

$station['station_name'] = (string) $profile['station_name'];
$station['full_name'] = (string) $profile['full_name'];
$station['brand'] = (string) $profile['brand'];
$station['barangay'] = (string) $profile['barangay'];
$flash = getFlash();
$unreadCount = stationUnreadCount($pdo, $stationId);
$hasCoordinates = $profile['latitude'] !== null && $profile['longitude'] !== null;

renderStationShellStart($station, 'Station Profile Management', 'profile', 'STATION', $unreadCount);
?>

<div class="page-header">
  <div class="page-eyebrow">STATION / PROFILE MANAGEMENT</div>
  <h1 class="page-title">Station Profile</h1>
  <p class="page-subtitle">
    Keep your registered station details accurate. Saved changes are immediately reflected wherever the public portal reads station information.
  </p>
</div>

<?php if ($flash !== null): ?>
  <div class="alert alert-<?= e($flash['type'] === 'danger' ? 'danger' : ($flash['type'] === 'warning' ? 'warning' : 'success')) ?>">
    <?= e($flash['message']) ?>
  </div>
<?php endif; ?>

<?php if (!empty($errors)): ?>
  <div class="alert alert-danger">
    <strong>Unable to update station profile:</strong>
    <ul style="margin: 6px 0 0; padding-left: 18px;">
      <?php foreach ($errors as $error): ?>
        <li><?= e($error) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<div class="profile-layout-grid">
  <section class="dash-card" aria-labelledby="station-profile-heading">
    <div class="dash-card-header">
      <div>
        <h2 class="dash-card-title" id="station-profile-heading">Station &amp; Manager Information</h2>
        <span class="text-muted" style="font-size: 0.82rem;">Station information updates the public record; manager name and email update the account.</span>
      </div>
    </div>

    <form method="post" action="">
      <?= csrfField() ?>

      <div class="form-grid-2">
        <div class="form-group">
          <label class="form-label" for="full_name">Manager Name</label>
          <input class="form-control" type="text" id="full_name" name="full_name" maxlength="120" value="<?= e($formValues['full_name']) ?>" autocomplete="name" required>
        </div>
        <div class="form-group">
          <label class="form-label" for="station_name">Station Name</label>
          <input class="form-control" type="text" id="station_name" name="station_name" maxlength="150" value="<?= e($formValues['station_name']) ?>" required>
        </div>
        <div class="form-group">
          <label class="form-label" for="brand">Brand <span class="text-muted">(if applicable)</span></label>
          <input class="form-control" type="text" id="brand" name="brand" maxlength="80" value="<?= e($formValues['brand']) ?>" placeholder="Independent or brand name">
        </div>
      </div>

      <div class="form-group">
        <label class="form-label" for="address">Street Address</label>
        <input class="form-control" type="text" id="address" name="address" maxlength="255" value="<?= e($formValues['address']) ?>" required>
      </div>

      <div class="form-grid-2">
        <div class="form-group">
          <label class="form-label" for="barangay">Barangay</label>
          <input class="form-control" type="text" id="barangay" name="barangay" maxlength="100" value="<?= e($formValues['barangay']) ?>" required>
        </div>
        <div class="form-group">
          <label class="form-label" for="contact_number">Contact Number</label>
          <input class="form-control" type="tel" id="contact_number" name="contact_number" maxlength="40" value="<?= e($formValues['contact_number']) ?>" autocomplete="tel">
        </div>
      </div>

      <div class="form-group">
        <label class="form-label" for="email">Station Account Email</label>
        <input class="form-control" type="email" id="email" name="email" maxlength="150" value="<?= e($formValues['email']) ?>" autocomplete="email" required>
        <span class="text-muted" style="font-size: 0.78rem;">This address is also used to sign in to the Station Portal.</span>
      </div>

      <fieldset class="profile-location-fields">
        <legend class="form-label">Map Location <span class="text-muted">(optional)</span></legend>
        <div class="form-grid-2">
          <div class="form-group">
            <label class="form-label" for="latitude">Latitude</label>
            <input class="form-control" type="number" id="latitude" name="latitude" min="-90" max="90" step="any" value="<?= e($formValues['latitude']) ?>" placeholder="e.g. 6.9500">
          </div>
          <div class="form-group">
            <label class="form-label" for="longitude">Longitude</label>
            <input class="form-control" type="number" id="longitude" name="longitude" min="-180" max="180" step="any" value="<?= e($formValues['longitude']) ?>" placeholder="e.g. 126.2167">
          </div>
        </div>
        <span class="text-muted" style="font-size: 0.78rem;">Enter both coordinates or leave both blank. Coordinates are saved to 7 decimal places.</span>
      </fieldset>

      <div class="action-row" style="margin-bottom: 0; margin-top: 18px;">
        <button type="submit" class="btn btn-primary">Save Station Profile</button>
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/station/index.php">Back to Dashboard</a>
      </div>
    </form>
  </section>

  <aside class="profile-aside">
    <section class="dash-card" aria-labelledby="profile-summary-heading">
      <div class="dash-card-header">
        <h2 class="dash-card-title" id="profile-summary-heading">Current Station Details</h2>
      </div>
      <dl class="profile-summary-list">
        <div>
          <dt>Station Manager</dt>
          <dd><?= e($profile['full_name']) ?></dd>
        </div>
        <div>
          <dt>Station</dt>
          <dd><?= e($profile['station_name']) ?></dd>
        </div>
        <div>
          <dt>Brand</dt>
          <dd><?= e($profile['brand'] !== '' ? $profile['brand'] : 'Not specified') ?></dd>
        </div>
        <div>
          <dt>Address</dt>
          <dd><?= e($profile['address']) ?>, <?= e($profile['barangay']) ?></dd>
        </div>
        <div>
          <dt>Contact</dt>
          <dd><?= e($profile['contact_number'] ?: 'Not provided') ?></dd>
        </div>
        <div>
          <dt>Map Coordinates</dt>
          <dd>
            <?= $hasCoordinates
                ? e((string) $profile['latitude']) . ', ' . e((string) $profile['longitude'])
                : 'Not provided' ?>
          </dd>
        </div>
        <div>
          <dt>Permit Number</dt>
          <dd><?= e($profile['permit_number']) ?> <span class="text-muted">(managed by BPLO)</span></dd>
        </div>
      </dl>
      <p class="profile-sync-note">
        <span class="sync-check-dot" aria-hidden="true">&#10003;</span>
        Updates are stored on the station record and become available to public-facing pages immediately.
      </p>
      <a class="dash-card-link" href="<?= e(BASE_URL) ?>/motorist/station-details.php?id=<?= e((string) $stationId) ?>" target="_blank" rel="noopener">
        View Motorist Station Page &rarr;
      </a>
    </section>

    <section class="dash-card" aria-labelledby="profile-audit-heading">
      <div class="dash-card-header">
        <h2 class="dash-card-title" id="profile-audit-heading">Profile Change Audit</h2>
      </div>
      <p class="text-muted" style="font-size: 0.84rem; margin-bottom: 0;">
        Each saved change is recorded in the station activity log with the changed fields and previous values.
      </p>
    </section>
  </aside>
</div>

<?php renderStationShellEnd(); ?>
