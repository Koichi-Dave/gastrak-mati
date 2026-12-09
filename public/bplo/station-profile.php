<?php
/**
 * BPLO Portal — Module 2.3: Station Profile Details
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$bploUser = requireBplo();
$pdo = getDB();

$pageTitle = 'Station Profile';
$activeNav = 'stations';

$stationId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if ($stationId === false || $stationId === null || $stationId <= 0) {
    header('Location: ' . BASE_URL . '/bplo/stations.php');
    exit;
}

$historyFuelFilter = (string) ($_GET['fuel_type'] ?? '');

$station = $pdo->prepare(
    'SELECT gs.id, gs.station_name, gs.brand, gs.barangay, gs.address, gs.contact_number,
            gs.permit_number, gs.latitude, gs.longitude, gs.operating_hours, gs.operating_status,
            gs.stock_status, gs.board_photo_path, gs.onboarding_completed, gs.is_active, gs.created_at
     FROM gasoline_stations gs
     WHERE gs.id = :id
     LIMIT 1'
);
$station->execute([':id' => $stationId]);
$station = $station->fetch();

if ($station === false) {
    header('Location: ' . BASE_URL . '/bplo/stations.php');
    exit;
}

$account = $pdo->prepare(
    'SELECT sa.id, sa.full_name AS manager_name, sa.email, sa.must_change_password,
            sa.is_active AS account_active, sa.created_at, sa.last_login_at
     FROM station_accounts sa
     WHERE sa.station_id = :id
     LIMIT 1'
);
$account->execute([':id' => $stationId]);
$account = $account->fetch();

// Fuel types for filter dropdown
$fuelTypes = $pdo->query('SELECT id, name FROM fuel_types WHERE is_active = 1 ORDER BY sort_order ASC, id ASC')->fetchAll();

// Current fuel prices: latest current price per active station_fuel_types row
$currentPrices = $pdo->prepare(
    '     SELECT ft.id AS fuel_type_id, ft.name, ft.code,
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
$currentPrices->execute([':station_id' => $stationId]);
$currentPrices = $currentPrices->fetchAll();

// Fuel price history: append-only log, newest first, filterable by fuel type
$historyParams = [':station_id' => $stationId];
$historyWhere = 'fp.station_id = :station_id';
if ($historyFuelFilter !== '') {
    $historyWhere .= ' AND fp.fuel_type_id = :fuel_type_id';
    $historyParams[':fuel_type_id'] = (int) $historyFuelFilter;
}

$history = $pdo->prepare(
    '     SELECT fp.id, fp.price AS submitted_price, fp.previous_price, fp.price_change AS price_delta,
            fp.effective_at AS effective_date, fp.created_at AS submitted_at, fp.notes,
            ft.name, ft.code
     FROM fuel_prices fp
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
     WHERE ' . $historyWhere . '
     ORDER BY fp.effective_at DESC, fp.id DESC
     LIMIT 100'
);
$history->execute($historyParams);
$history = $history->fetchAll();

require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Station Profile — <?= e($station['station_name']) ?></h2>
      <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/stations.php">Back to Station Records</a>
    </div>

    <?php if ($account === false): ?>
      <div class="bplo-empty-state">No station account record found for this station.</div>
    <?php else: ?>
      <!-- Section 1: Station Information -->
      <div class="bplo-card" style="margin-top:20px;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">1. Station Information</h2>
        </div>
        <div class="bplo-grid-2" style="margin-top:12px;">
          <div class="bplo-card" style="margin-bottom:0; padding:16px;">
            <p><strong>Station Name:</strong> <?= e($station['station_name']) ?></p>
            <p><strong>Brand:</strong> <?= e($station['brand']) ?></p>
            <p><strong>Barangay:</strong> <?= e($station['barangay']) ?></p>
            <p><strong>Street Address:</strong> <?= e($station['address']) ?></p>
            <p><strong>Along Highway:</strong> <?= !empty($station['address']) && stripos($station['address'], 'highway') !== false ? 'Yes' : 'No' ?></p>
            <p><strong>Contact Number:</strong> <?= e($station['contact_number']) ?></p>
            <p><strong>Operator:</strong> <?= e($account['manager_name']) ?></p>
            <p><strong>BPLO Permit No.:</strong> <?= e($station['permit_number']) ?></p>
            <p><strong>Registration Date:</strong> <?= e(date('M j, Y', strtotime($station['created_at']))) ?></p>
            <p><strong>Account Status:</strong>
              <span class="bplo-badge <?= (int) $station['is_active'] === 1 ? 'badge-active' : 'badge-inactive' ?>">
                <?= (int) $station['is_active'] === 1 ? 'Active' : 'Inactive' ?>
              </span>
            </p>
          </div>
          <div class="bplo-card" style="margin-bottom:0; padding:16px;">
            <p><strong>GPS Coordinates:</strong><br>
              Latitude: <?= e($station['latitude'] ?? '—') ?>, Longitude: <?= e($station['longitude'] ?? '—') ?></p>
            <?php if ($station['latitude'] !== null && $station['longitude'] !== null): ?>
              <p>
                <a class="btn btn-secondary" href="https://maps.google.com/?q=<?= e($station['latitude']) . ',' . e($station['longitude']) ?>" target="_blank">Open in Map</a>
              </p>
            <?php endif; ?>
            <p><strong>Operating Hours:</strong> <?= e($station['operating_hours']) ?></p>
            <p><strong>Operating Status:</strong> <?= ucfirst(e($station['operating_status'])) ?></p>
            <p><strong>Stock Status:</strong> <?= ucfirst(str_replace('_', ' ', e($station['stock_status']))) ?></p>
            <p><strong>Onboarding:</strong>
              <span class="bplo-badge <?= (int) $station['onboarding_completed'] === 1 ? 'badge-active' : 'badge-inactive' ?>">
                <?= (int) $station['onboarding_completed'] === 1 ? 'Completed' : 'Pending' ?>
              </span>
            </p>
            <?php if ($station['board_photo_path'] !== null && $station['board_photo_path'] !== ''): ?>
              <p><strong>Price Board Photo:</strong><br>
                <img src="<?= e($station['board_photo_path']) ?>" alt="Price board" style="max-width:260px; max-height:160px; border:1px solid var(--bplo-border); border-radius:4px;">
              </p>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Section 2: Current Fuel Prices -->
      <div class="bplo-card" style="margin-top:20px;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">2. Current Fuel Prices</h2>
        </div>
        <?php if ($currentPrices === []): ?>
          <div class="bplo-empty-state">No current fuel prices on file for this station.</div>
        <?php else: ?>
          <div class="bplo-table-wrap">
            <table class="bplo-table">
              <thead>
                <tr>
                  <th>Fuel Type</th>
                  <th>Current Price</th>
                  <th>Previous Price</th>
                  <th>Price Change</th>
                  <th>Effective Date</th>
                  <th>Submitted At</th>
                  <th>Submitted By (Manager)</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($currentPrices as $p): ?>
                  <tr>
                    <td><strong><?= e($p['name']) ?></strong> <span class="text-muted" style="font-size:0.78rem;">(<?= e($p['code']) ?>)</span></td>
                    <td><strong><?= e(formatPeso($p['submitted_price'])) ?></strong></td>
                    <td><?= $p['previous_price'] !== null ? e(formatPeso($p['previous_price'])) : '—' ?></td>
                    <td><?= $p['price_delta'] !== null ? e(sprintf('%+.2f', $p['price_delta'])) : '—' ?></td>
                    <td><?= e(date('M j, Y', strtotime($p['effective_date']))) ?></td>
                    <td><?= e(date('M j, Y g:i A', strtotime($p['submitted_at']))) ?></td>
                    <td><?= e($account['manager_name']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>

      <!-- Section 3: Fuel Price History -->
      <div class="bplo-card" style="margin-top:20px;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">3. Fuel Price History</h2>
          <form method="get" action="" style="display:inline-flex; align-items:center; gap:8px; margin-left:auto;">
            <input type="hidden" name="id" value="<?= (int) $stationId ?>">
            <label class="form-label" style="margin:0; font-size:0.85rem;">Filter by fuel type</label>
            <select name="fuel_type" class="form-control" style="width:180px; display:inline-block;" onchange="this.form.submit()">
              <option value="" <?= $historyFuelFilter === '' ? 'selected' : '' ?>>All Fuel Types</option>
              <?php foreach ($fuelTypes as $ft): ?>
                <option value="<?= (int) $ft['id'] ?>" <?= $historyFuelFilter == (int) $ft['id'] ? 'selected' : '' ?>><?= e($ft['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </form>
        </div>
        <?php if ($history === []): ?>
          <div class="bplo-empty-state">No price submission history found for this station.</div>
        <?php else: ?>
          <div class="bplo-table-wrap">
            <table class="bplo-table">
              <thead>
                <tr>
                  <th>Fuel Type</th>
                  <th>Previous Price</th>
                  <th>Submitted Price</th>
                  <th>Price Delta</th>
                  <th>Effective Date</th>
                  <th>Submitted At</th>
                  <th>Submitted By (Manager)</th>
                  <th>Board Photo</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($history as $h): ?>
                  <tr>
                    <td><strong><?= e($h['name']) ?></strong> <span class="text-muted" style="font-size:0.78rem;">(<?= e($h['code']) ?>)</span></td>
                    <td><?= $h['previous_price'] !== null ? e(formatPeso($h['previous_price'])) : '—' ?></td>
                    <td><strong><?= e(formatPeso($h['submitted_price'])) ?></strong></td>
                    <td><?= $h['price_delta'] !== null ? e(sprintf('%+.2f', $h['price_delta'])) : '—' ?></td>
                    <td><?= e(date('M j, Y', strtotime($h['effective_date']))) ?></td>
                    <td><?= e(date('M j, Y g:i A', strtotime($h['submitted_at']))) ?></td>
                    <td><?= e($account['manager_name']) ?></td>
                    <td>
                      <?php if ($h['notes'] !== null && preg_match('/\.(jpg|jpeg|png|webp)$/i', $h['notes'])): ?>
                        <img src="<?= e($h['notes']) ?>" alt="Board photo" style="max-width:60px; max-height:40px; border:1px solid var(--bplo-border); border-radius:3px;">
                      <?php else: ?>
                        —
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>

      <!-- Section 4: Station Account Information -->
      <div class="bplo-card" style="margin-top:20px;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">4. Station Account Information</h2>
        </div>
        <div class="bplo-grid-2" style="margin-top:12px;">
          <div class="bplo-card" style="margin-bottom:0; padding:16px;">
            <p><strong>Login Email:</strong> <?= e($account['email']) ?></p>
            <p><strong>Manager Name:</strong> <?= e($account['manager_name']) ?></p>
            <p><strong>Account Status:</strong>
              <span class="bplo-badge <?= (int) $account['account_active'] === 1 ? 'badge-active' : 'badge-inactive' ?>">
                <?= (int) $account['account_active'] === 1 ? 'Active' : 'Inactive' ?>
              </span>
            </p>
            <p><strong>Onboarding Completed:</strong>
              <span class="bplo-badge <?= (int) $station['onboarding_completed'] === 1 ? 'badge-active' : 'badge-inactive' ?>">
                <?= (int) $station['onboarding_completed'] === 1 ? 'Yes' : 'No' ?>
              </span>
            </p>
            <p><strong>Must Change Password:</strong>
              <?php $mustChangePw = !empty($account['must_change_password']); ?>
              <span class="bplo-badge <?= $mustChangePw ? 'badge-under-review' : 'badge-active' ?>">
                <?= $mustChangePw ? 'Yes (Pending Reset)' : 'No' ?>
              </span>
            </p>
          </div>
          <div class="bplo-card" style="margin-bottom:0; padding:16px;">
            <p><strong>Account Created:</strong> <?= e(date('M j, Y g:i A', strtotime($account['created_at']))) ?></p>
            <p><strong>Last Login:</strong>
              <?= $account['last_login_at'] !== null ? e(date('M j, Y g:i A', strtotime($account['last_login_at']))) : 'Never' ?>
            </p>
          </div>
        </div>
      </div>
    <?php endif; ?>
  </div>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
