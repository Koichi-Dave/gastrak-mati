<?php
/**
 * BPLO Portal — Module 2.3: Station Profile Details
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 2) . '/includes/station_hours.php';

$bploUser = requireBplo();
$pdo = getDB();
ensureStationHoursColumns($pdo);

$pageTitle = 'Station Profile';
$activeNav = 'stations';
$extraHead = '<style>.bplo-page-title-bar{display:none;}</style>';

$stationId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if ($stationId === false || $stationId === null || $stationId <= 0) {
    header('Location: ' . BASE_URL . '/bplo/stations.php');
    exit;
}

$historyFuelFilter = (string) ($_GET['fuel_type'] ?? '');

$stationStmt = $pdo->prepare(
    'SELECT gs.id, gs.station_name, gs.brand, gs.barangay, gs.address, gs.contact_number,
            gs.permit_number, gs.latitude, gs.longitude, gs.operating_hours,
            gs.operating_status, gs.temporary_operating_hours, gs.temporary_operating_status,
            gs.temporary_hours_starts_at, gs.temporary_hours_ends_at,
            gs.emergency_closed, gs.emergency_closed_at,
            gs.stock_status, gs.board_photo_path, gs.onboarding_completed, gs.is_active, gs.created_at
     FROM gasoline_stations gs
     WHERE gs.id = :id
     LIMIT 1'
);
$stationStmt->execute([':id' => $stationId]);
$station = $stationStmt->fetch();

if ($station === false) {
    header('Location: ' . BASE_URL . '/bplo/stations.php');
    exit;
}

$station = array_merge($station, stationOperatingState($station));

$accountStmt = $pdo->prepare(
    'SELECT sa.id, sa.full_name AS manager_name, sa.email, sa.must_change_password,
            sa.is_active AS account_active, sa.created_at, sa.last_login_at
     FROM station_accounts sa
     WHERE sa.station_id = :id
     LIMIT 1'
);
$accountStmt->execute([':id' => $stationId]);
$account = $accountStmt->fetch();

// POST: BPLO Station Permit Number Update
$errors = [];
$permitNumberInput = (string) $station['permit_number'];

if (isPost() && isset($_POST['action_update_permit_number'])) {
    $csrfToken = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null;
    $rawPermitNumber = is_string($_POST['permit_number'] ?? null) ? $_POST['permit_number'] : '';
    $permitNumberInput = trim($rawPermitNumber);

    if (!verifyCsrfToken($csrfToken)) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    }
    if ($permitNumberInput === '') {
        $errors[] = 'Permit number is required.';
    } elseif (mb_strlen($permitNumberInput) > 60) {
        $errors[] = 'Permit number must not exceed 60 characters.';
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();
            $currentPermitStmt = $pdo->prepare(
                'SELECT permit_number
                 FROM gasoline_stations
                 WHERE id = :id
                 LIMIT 1
                 FOR UPDATE'
            );
            $currentPermitStmt->execute([':id' => $stationId]);
            $currentPermitNumber = $currentPermitStmt->fetchColumn();

            if ($currentPermitNumber === false) {
                $pdo->rollBack();
                $errors[] = 'Station record not found.';
            } elseif ((string) $currentPermitNumber === $permitNumberInput) {
                $pdo->rollBack();
                setFlash('info', 'Permit number is unchanged.');
                redirect(BASE_URL . '/bplo/station-profile.php?id=' . $stationId);
            } else {
                $duplicateStmt = $pdo->prepare(
                    'SELECT id
                     FROM gasoline_stations
                     WHERE permit_number = :permit_number
                       AND id != :id
                     LIMIT 1'
                );
                $duplicateStmt->execute([
                    ':permit_number' => $permitNumberInput,
                    ':id' => $stationId,
                ]);
                if ($duplicateStmt->fetchColumn() !== false) {
                    $pdo->rollBack();
                    $errors[] = 'That permit number is already assigned to another station.';
                } else {
                    $updateStmt = $pdo->prepare(
                        'UPDATE gasoline_stations
                         SET permit_number = :permit_number
                         WHERE id = :id'
                    );
                    $updateStmt->execute([
                        ':permit_number' => $permitNumberInput,
                        ':id' => $stationId,
                    ]);

                    $auditDetails = sprintf(
                        'Station #%d permit number changed from "%s" to "%s" by BPLO user #%d.',
                        $stationId,
                        (string) $currentPermitNumber,
                        $permitNumberInput,
                        (int) $bploUser['id']
                    );
                    if (!logActivity($pdo, 'bplo_user', (int) $bploUser['id'], 'Station Permit Number Updated', $auditDetails)) {
                        throw new RuntimeException('Unable to write station permit audit entry.');
                    }

                    $pdo->commit();
                    setFlash('success', 'Permit number updated for ' . (string) $station['station_name'] . '.');
                    redirect(
                        BASE_URL . '/bplo/station-profile.php?id=' . $stationId
                        . ($historyFuelFilter !== '' ? '&fuel_type=' . urlencode($historyFuelFilter) : '')
                    );
                }
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if ($e->getCode() === '23000' && $driverCode === 1062) {
                $errors[] = 'That permit number is already assigned to another station.';
            } else {
                error_log('BPLO station permit update failed: ' . $e->getMessage());
                $errors[] = 'Unable to update the permit number due to a database error.';
            }
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('BPLO station permit audit failed: ' . $e->getMessage());
            $errors[] = 'Unable to update the permit number due to a database error.';
        }
    }
}

// POST: BPLO Reset Station Temporary Password
if (isPost() && isset($_POST['action_reset_station_password']) && !isset($_POST['action_update_permit_number'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    } elseif ($account === false) {
        $errors[] = 'No station account exists for this station.';
    } else {
        try {
            $upper = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
            $lower = 'abcdefghijklmnopqrstuvwxyz';
            $digits = '0123456789';
            $pool = $upper . $lower . $digits;
            $tempPassword = $upper[random_int(0, strlen($upper) - 1)]
                . $lower[random_int(0, strlen($lower) - 1)]
                . $digits[random_int(0, strlen($digits) - 1)];
            for ($i = 3; $i < 10; $i++) {
                $tempPassword .= $pool[random_int(0, strlen($pool) - 1)];
            }
            $tempPassword = str_shuffle($tempPassword);

            $resetStmt = $pdo->prepare(
                'UPDATE station_accounts
                 SET password_hash = :password_hash,
                     must_change_password = 1,
                     failed_login_attempts = 0,
                     locked_until = NULL
                 WHERE id = :account_id AND station_id = :station_id'
            );
            $resetStmt->execute([
                ':password_hash' => password_hash($tempPassword, PASSWORD_DEFAULT),
                ':account_id'    => (int) $account['id'],
                ':station_id'    => $stationId,
            ]);
            clearLoginRateLimitForAccount($pdo, (string) $account['email'], 'station_manager');

            logActivity(
                $pdo,
                'bplo_user',
                (int) $bploUser['id'],
                'Reset Station Temporary Password',
                sprintf(
                    'Issued temporary password reset for station "%s" (%s).',
                    (string) $station['station_name'],
                    (string) $account['email']
                )
            );

            $_SESSION['_station_temp_pw_notice'] = [
                'station_id'   => $stationId,
                'station_name' => (string) $station['station_name'],
                'email'        => (string) $account['email'],
                'password'     => $tempPassword,
            ];

            setFlash('success', 'Temporary password reset issued for ' . (string) $account['email'] . '.');
            redirect(BASE_URL . '/bplo/station-profile.php?id=' . $stationId . ($historyFuelFilter !== '' ? '&fuel_type=' . urlencode($historyFuelFilter) : ''));
        } catch (Throwable) {
            $errors[] = 'Unable to reset temporary password due to a database error.';
        }
    }
}

$tempPwNotice = $_SESSION['_station_temp_pw_notice'] ?? null;
if (is_array($tempPwNotice) && (int) ($tempPwNotice['station_id'] ?? 0) === $stationId) {
    unset($_SESSION['_station_temp_pw_notice']);
} else {
    $tempPwNotice = null;
}

// Fuel types for filter dropdown
$fuelTypes = $pdo->query('SELECT id, name FROM fuel_types WHERE is_active = 1 ORDER BY sort_order ASC, id ASC')->fetchAll();

// Current fuel prices: latest current price per active station_fuel_types row
$currentPricesStmt = $pdo->prepare(
    'SELECT ft.id AS fuel_type_id, ft.name, ft.code,
            fp.price AS submitted_price, fp.previous_price, fp.price_change AS price_delta,
            fp.effective_at AS effective_date, fp.created_at AS submitted_at, fp.notes
     FROM station_fuel_types sft
     INNER JOIN fuel_types ft ON ft.id = sft.fuel_type_id
     INNER JOIN fuel_prices fp ON fp.fuel_type_id = ft.id AND fp.station_id = sft.station_id
     WHERE sft.station_id = :station_id
       AND sft.is_offered = 1
       AND ft.is_active = 1
       AND fp.is_current = 1
     ORDER BY ft.sort_order ASC, ft.id ASC'
);
$currentPricesStmt->execute([':station_id' => $stationId]);
$currentPrices = $currentPricesStmt->fetchAll();

// Fuel price history: append-only log, newest first, filterable by fuel type
$historyParams = [':station_id' => $stationId];
$historyWhere = 'fp.station_id = :station_id';
if ($historyFuelFilter !== '') {
    $historyWhere .= ' AND fp.fuel_type_id = :fuel_type_id';
    $historyParams[':fuel_type_id'] = (int) $historyFuelFilter;
}

$historyStmt = $pdo->prepare(
    'SELECT fp.id, fp.price AS submitted_price, fp.previous_price, fp.price_change AS price_delta,
            fp.effective_at AS effective_date, fp.created_at AS submitted_at, fp.notes,
            ft.name, ft.code
     FROM fuel_prices fp
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
     WHERE ' . $historyWhere . '
     ORDER BY fp.effective_at DESC, fp.id DESC
     LIMIT 100'
);
$historyStmt->execute($historyParams);
$history = $historyStmt->fetchAll();

// Derived display helpers
$managerDisplay = $account !== false && !empty($account['manager_name'])
    ? (string) $account['manager_name']
    : 'Unassigned';

$isStationActive = (int) $station['is_active'] === 1;
$isOnboarded = (int) $station['onboarding_completed'] === 1;
$opStatus = strtolower((string) ($station['operating_status'] ?? 'open'));
$isEmergencyClosed = !empty($station['is_emergency_closed']);
$opBadgeClass = match ($opStatus) {
    'open'    => 'badge-active',
    'limited' => 'badge-under-review',
    default   => 'badge-outdated',
};
$opLabel = $isEmergencyClosed ? 'Emergency Closure' : 'Operating: ' . ucfirst($opStatus);

$stockRaw = strtolower((string) ($station['stock_status'] ?? 'available'));
$stockBadgeClass = match ($stockRaw) {
    'available' => 'badge-active',
    'low'       => 'badge-under-review',
    default     => 'badge-outdated',
};
$stockLabel = 'Stock: ' . ucwords(str_replace('_', ' ', $stockRaw));

$formatDelta = static function (mixed $val): array {
    if ($val === null || $val === '') {
        return ['text' => '—', 'color' => '#64748b'];
    }
    $num = (float) $val;
    if ($num > 0) {
        return ['text' => '+₱' . number_format($num, 2), 'color' => '#146c2e'];
    }
    if ($num < 0) {
        return ['text' => '-₱' . number_format(abs($num), 2), 'color' => '#b91c1c'];
    }
    return ['text' => '₱0.00', 'color' => '#64748b'];
};

require __DIR__ . '/_layout_top.php';
?>

  <div style="margin-bottom:14px;">
    <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/stations.php">&larr; Back to Station Records</a>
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

  <?php if ($tempPwNotice !== null): ?>
    <div class="bplo-temp-pass-box" role="status">
      <strong>One-Time Temporary Password Generated</strong>
      <div>
        Share this temporary password securely with the manager of
        <strong><?= e((string) $tempPwNotice['station_name']) ?></strong>
        (<?= e((string) $tempPwNotice['email']) ?>). It is shown only once:
      </div>
      <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-top:6px;">
        <span class="bplo-temp-pass-code" style="margin-top:0;"><?= e((string) $tempPwNotice['password']) ?></span>
        <button
          type="button"
          class="bplo-btn-sm"
          onclick="copyStationTempPw(this, '<?= e((string) $tempPwNotice['password']) ?>')"
        >Copy Password</button>
      </div>
    </div>
  <?php endif; ?>

  <!-- Top Station Summary Banner & Quick Badges (directly on workspace canvas) -->
  <section class="bplo-station-hero" aria-label="Station Summary Banner">
    <div class="bplo-station-hero-title-wrap">
      <h1 class="bplo-station-hero-title"><?= e($station['station_name']) ?></h1>
      <div class="bplo-station-hero-badges">
        <span class="bplo-badge <?= $isStationActive ? 'badge-active' : 'badge-inactive' ?>">
          <?= $isStationActive ? 'Active' : 'Inactive' ?>
        </span>
        <span class="bplo-badge <?= $isOnboarded ? 'badge-teal' : 'badge-inactive' ?>">
          <?= $isOnboarded ? 'Onboarded' : 'Pending' ?>
        </span>
        <span class="bplo-badge <?= e($opBadgeClass) ?>"><?= e($opLabel) ?></span>
        <span class="bplo-badge <?= e($stockBadgeClass) ?>"><?= e($stockLabel) ?></span>
      </div>
    </div>

    <div class="bplo-station-hero-sub">
      BPLO Permit No: <?= e($station['permit_number']) ?>
      &bull; Registered: <?= e(date('M j, Y', strtotime((string) $station['created_at']))) ?>
      &bull; Operator: <?= e($managerDisplay) ?>
    </div>
  </section>

  <!-- Side-by-Side Cards: Section 1 (~62%) & Section 4 (~38%) -->
  <div class="bplo-station-top-grid">
    <!-- Left Card: Station Information -->
    <section class="bplo-card" aria-label="Station Information">
      <div class="bplo-card-header">
        <h2 class="bplo-card-title">Station Information</h2>
      </div>

      <div class="bplo-station-info-grid">
          <div class="bplo-station-info-item">
          <div class="bplo-station-info-body">
            <span class="bplo-station-info-label">Station Name</span>
            <span class="bplo-station-info-val"><?= e($station['station_name']) ?></span>
          </div>
        </div>

          <div class="bplo-station-info-item">
          <div class="bplo-station-info-body">
            <span class="bplo-station-info-label">Brand</span>
            <span class="bplo-station-info-val"><?= e($station['brand']) ?></span>
          </div>
        </div>

          <div class="bplo-station-info-item">
          <div class="bplo-station-info-body">
            <span class="bplo-station-info-label">Barangay</span>
            <span class="bplo-station-info-val"><?= e($station['barangay']) ?></span>
          </div>
        </div>

          <div class="bplo-station-info-item">
          <div class="bplo-station-info-body">
            <span class="bplo-station-info-label">Contact Number</span>
            <span class="bplo-station-info-val"><?= !empty($station['contact_number']) ? e($station['contact_number']) : '—' ?></span>
          </div>
        </div>

          <div class="bplo-station-info-item">
          <div class="bplo-station-info-body">
            <span class="bplo-station-info-label">Street Address</span>
            <span class="bplo-station-info-val"><?= e($station['address']) ?></span>
          </div>
        </div>

          <div class="bplo-station-info-item">
          <div class="bplo-station-info-body">
            <span class="bplo-station-info-label">Operator</span>
            <span class="bplo-station-info-val"><?= e($managerDisplay) ?></span>
          </div>
        </div>

          <div class="bplo-station-info-item">
          <div class="bplo-station-info-body">
            <label class="bplo-station-info-label" for="permitNumber">BPLO Permit No.</label>
            <form method="post" action="" class="bplo-permit-number-form">
              <?= csrfField() ?>
              <input type="hidden" name="action_update_permit_number" value="1">
              <input
                class="form-control"
                type="text"
                id="permitNumber"
                name="permit_number"
                value="<?= e($permitNumberInput) ?>"
                maxlength="60"
                required
              >
              <button type="submit" class="bplo-btn-sm">Save Permit Number</button>
            </form>
          </div>
        </div>

          <div class="bplo-station-info-item">
          <div class="bplo-station-info-body">
            <span class="bplo-station-info-label">Registration Date</span>
            <span class="bplo-station-info-val"><?= e(date('M j, Y', strtotime((string) $station['created_at']))) ?></span>
          </div>
        </div>

        <div class="bplo-gps-box">
          <div class="bplo-gps-coords">
            GPS:
            <?php if ($station['latitude'] !== null && $station['longitude'] !== null): ?>
              <?= e($station['latitude']) ?>, <?= e($station['longitude']) ?>
            <?php else: ?>
              Not set
            <?php endif; ?>
          </div>
          <?php if ($station['latitude'] !== null && $station['longitude'] !== null): ?>
            <div>
              <a
                class="bplo-btn-sm"
                href="https://maps.google.com/?q=<?= e($station['latitude'] . ',' . $station['longitude']) ?>"
                target="_blank"
                rel="noopener noreferrer"
              >Open in Map</a>
            </div>
          <?php endif; ?>
        </div>

          <div class="bplo-station-info-item">
          <div class="bplo-station-info-body">
            <span class="bplo-station-info-label">Along Highway</span>
            <span class="bplo-station-info-val"><?= !empty($station['address']) && stripos((string) $station['address'], 'highway') !== false ? 'Yes' : 'No' ?></span>
          </div>
        </div>

          <div class="bplo-station-info-item">
          <div class="bplo-station-info-body">
            <span class="bplo-station-info-label">Daily Operating Hours</span>
            <span class="bplo-station-info-val"><?= e($station['operating_hours']) ?></span>
          </div>
        </div>
      </div>

      <?php
        $boardPhotoPath = (string) ($station['board_photo_path'] ?? '');
        $boardPhotoDataUri = null;
        $boardPhotoExists = false;
        if ($boardPhotoPath !== '' && preg_match('/\.(jpg|jpeg|png|webp)$/i', $boardPhotoPath)) {
            $cleanRelative = ltrim(str_replace(['\\', '..'], ['/', ''], $boardPhotoPath), '/');
            $fullPath = STORAGE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanRelative);
            if (is_file($fullPath)) {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($fullPath);
                $mime = in_array($mime, ['image/jpeg','image/png','image/webp'], true) ? $mime : 'image/jpeg';
                $boardPhotoDataUri = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($fullPath));
                $boardPhotoExists = true;
            }
        }
      ?>
      <?php if ($boardPhotoExists && $boardPhotoDataUri !== null): ?>
        <a href="<?= e($boardPhotoDataUri) ?>" target="_blank" rel="noopener noreferrer" class="bplo-evidence-link" title="Open price board photo in full size">
          <img src="<?= e($boardPhotoDataUri) ?>" alt="Price board" style="max-width:260px; max-height:150px; border:1px solid var(--bplo-border); border-radius:6px;" onerror="this.style.display='none'; this.nextElementSibling.style.display='inline';">
          <span style="display:none; font-size:0.84rem; color:var(--bplo-muted);">Price board photo failed to load.</span>
        </a>
      <?php else: ?>
        <div style="margin-top:16px; padding-top:14px; border-top:1px solid var(--bplo-border);">
          <span class="text-muted" style="font-size:0.84rem;">No price board photo uploaded.</span>
        </div>
      <?php endif; ?>
    </section>

    <!-- Right Card: Station Account Information -->
    <section class="bplo-card" aria-label="Station Account Information">
      <div class="bplo-card-header">
        <h2 class="bplo-card-title">Station Account Information</h2>
      </div>

      <?php if ($account === false): ?>
        <div class="bplo-empty-state">No station account record found for this station.</div>
      <?php else: ?>
        <?php $mustChangePw = !empty($account['must_change_password']); ?>
        <div class="bplo-account-list">
          <div class="bplo-account-row">
            <span class="bplo-account-key">Login Email:</span>
            <span class="bplo-account-val"><?= e($account['email']) ?></span>
          </div>

          <div class="bplo-account-row">
            <span class="bplo-account-key">Manager Name:</span>
            <span class="bplo-account-val"><?= e($account['manager_name']) ?></span>
          </div>

          <div class="bplo-account-row">
            <span class="bplo-account-key">Account Status:</span>
            <span class="bplo-badge <?= (int) $account['account_active'] === 1 ? 'badge-active' : 'badge-inactive' ?>">
              <?= (int) $account['account_active'] === 1 ? 'Active' : 'Inactive' ?>
            </span>
          </div>

          <div class="bplo-account-row">
            <span class="bplo-account-key">Onboarding Completed:</span>
            <span class="bplo-badge <?= $isOnboarded ? 'badge-active' : 'badge-inactive' ?>">
              <?php if ($isOnboarded): ?>
                Yes
              <?php else: ?>
                No
              <?php endif; ?>
            </span>
          </div>

          <div class="bplo-account-row">
            <span class="bplo-account-key">Must Change Password:</span>
            <span class="bplo-badge <?= $mustChangePw ? 'badge-under-review' : 'badge-active' ?>">
              <?= $mustChangePw ? 'Yes (Pending Reset)' : 'No' ?>
            </span>
          </div>

          <div class="bplo-account-row">
            <span class="bplo-account-key">Account Created:</span>
            <span class="bplo-account-val"><?= e(date('M j, Y g:i A', strtotime((string) $account['created_at']))) ?></span>
          </div>

          <div class="bplo-account-row">
            <span class="bplo-account-key">Last Login:</span>
            <span class="bplo-account-val">
              <?= $account['last_login_at'] !== null
                ? e(date('M j, Y g:i A', strtotime((string) $account['last_login_at'])))
                : 'Never <span class="text-muted">(First-login pending)</span>' ?>
            </span>
          </div>

          <div class="bplo-account-row" style="margin-top:4px;">
            <span class="bplo-account-key">Quick actions:</span>
            <form method="post" action="" style="display:inline; margin:0;">
              <?= csrfField() ?>
              <input type="hidden" name="action_reset_station_password" value="1">
              <button
                type="submit"
                class="bplo-btn-sm"
                data-confirm="<?= e('Generate a new temporary password for ' . $account['email'] . '?') ?>"
              >Reset Temporary Password</button>
            </form>
          </div>
        </div>
      <?php endif; ?>
    </section>
  </div>

  <!-- Section 2: Current Fuel Prices -->
  <section class="bplo-card" aria-label="Current Fuel Prices">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Current Fuel Prices</h2>
    </div>

    <?php if ($currentPrices === []): ?>
      <div class="bplo-empty-state">No current fuel prices on file for this station.</div>
    <?php else: ?>
      <div style="overflow-x: auto;">
        <table class="bplo-table-seamless">
          <thead>
            <tr>
              <th style="white-space: nowrap;">Fuel Type</th>
              <th style="white-space: nowrap;">Current Price</th>
              <th style="white-space: nowrap;">Previous Price</th>
              <th style="white-space: nowrap;">Price Change</th>
              <th style="white-space: nowrap;">Effective Date</th>
              <th style="white-space: nowrap;">Submitted At</th>
              <th style="white-space: nowrap;">Submitted By (Manager)</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($currentPrices as $p): ?>
              <?php $delta = $formatDelta($p['price_delta']); ?>
              <tr>
                <td>
                  <strong><?= e($p['name']) ?></strong>
                  <span class="text-muted" style="font-size:0.78rem;">(<?= e($p['code']) ?>)</span>
                </td>
                <td><strong><?= e(formatPeso($p['submitted_price'])) ?></strong></td>
                <td><?= $p['previous_price'] !== null ? e(formatPeso($p['previous_price'])) : '—' ?></td>
                <td>
                  <span style="font-weight:600; color:<?= e($delta['color']) ?>;"><?= e($delta['text']) ?></span>
                </td>
                <td><?= e(date('M j, Y', strtotime((string) $p['effective_date']))) ?></td>
                <td><?= e(date('M j, Y g:i A', strtotime((string) $p['submitted_at']))) ?></td>
                <td><?= e($managerDisplay) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <!-- Section 3: Fuel Price History -->
  <section class="bplo-card" aria-label="Fuel Price History">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Fuel Price History</h2>
      <form method="get" action="" class="bplo-filter-inline">
        <input type="hidden" name="id" value="<?= (int) $stationId ?>">
        <label class="form-label" for="historyFuelFilter" style="margin:0; font-size:0.84rem;">Filter by Fuel Type:</label>
        <div class="bplo-filter-select-wrap">
          <select id="historyFuelFilter" name="fuel_type" class="form-control" onchange="this.form.submit()">
            <option value="" <?= $historyFuelFilter === '' ? 'selected' : '' ?>>All Fuel Types</option>
            <?php foreach ($fuelTypes as $ft): ?>
              <option value="<?= (int) $ft['id'] ?>" <?= $historyFuelFilter == (int) $ft['id'] ? 'selected' : '' ?>><?= e($ft['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </form>
    </div>

    <?php if ($history === []): ?>
      <div class="bplo-empty-state">No price submission history found for this station.</div>
    <?php else: ?>
      <div style="overflow-x: auto;">
        <table class="bplo-table-seamless">
          <thead>
            <tr>
              <th style="white-space: nowrap;">Fuel Type</th>
              <th style="white-space: nowrap;">Previous Price</th>
              <th style="white-space: nowrap;">Submitted Price</th>
              <th style="white-space: nowrap;">Price Delta</th>
              <th style="white-space: nowrap;">Effective Date</th>
              <th style="white-space: nowrap;">Submitted At</th>
              <th style="white-space: nowrap;">Submitted By (Manager)</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($history as $h): ?>
              <?php $histDelta = $formatDelta($h['price_delta']); ?>
              <tr>
                <td>
                  <strong><?= e($h['name']) ?></strong>
                  <span class="text-muted" style="font-size:0.78rem;">(<?= e($h['code']) ?>)</span>
                </td>
                <td><?= $h['previous_price'] !== null ? e(formatPeso($h['previous_price'])) : '—' ?></td>
                <td><strong><?= e(formatPeso($h['submitted_price'])) ?></strong></td>
                <td>
                  <span style="font-weight:600; color:<?= e($histDelta['color']) ?>;"><?= e($histDelta['text']) ?></span>
                </td>
                <td><?= e(date('M j, Y', strtotime((string) $h['effective_date']))) ?></td>
                <td><?= e(date('M j, Y g:i A', strtotime((string) $h['submitted_at']))) ?></td>
                <td><?= e($managerDisplay) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <script>
    function copyStationTempPw(btn, text) {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(function () {
          var orig = btn.textContent;
          btn.textContent = 'Copied!';
          setTimeout(function () { btn.textContent = orig; }, 1400);
        });
      }
    }
  </script>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
