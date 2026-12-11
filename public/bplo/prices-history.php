<?php
/**
 * BPLO Portal — Module 3.2: Price Submission History
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/fuel_price_history.php';
require_once dirname(__DIR__, 2) . '/includes/upload_helper.php';

$bploUser = requireBplo();
$pdo = getDB();
ensureFuelPriceHistoryColumns($pdo);

if (isset($_GET['board_photo_id'])) {
    $priceId = filter_input(INPUT_GET, 'board_photo_id', FILTER_VALIDATE_INT);
    if ($priceId === false || $priceId === null || $priceId <= 0) {
        http_response_code(400);
        exit('Invalid price ID.');
    }
    $photoStmt = $pdo->prepare(
        'SELECT board_photo_path
         FROM fuel_prices
         WHERE id = :id
         LIMIT 1'
    );
    $photoStmt->execute([':id' => $priceId]);
    streamStoredBoardPhoto((string) ($photoStmt->fetchColumn() ?: ''));
}

$pageTitle = 'Price Submission History';
$activeNav = 'prices-history';

// Filters
$stationFilter = (string) ($_GET['station_id'] ?? '');
$fuelFilter = (string) ($_GET['fuel_type'] ?? '');
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));

// Build conditions with UNIQUE named placeholders (PDO::ATTR_EMULATE_PREPARES = false)
$conditions = ['gs.is_active = 1 AND gs.onboarding_completed = 1'];
$params = [];

if ($stationFilter !== '') {
    $conditions[] = 'fp.station_id = :station_id';
    $params[':station_id'] = (int) $stationFilter;
}
if ($fuelFilter !== '') {
    $conditions[] = 'ft.id = :fuel_type_id';
    $params[':fuel_type_id'] = (int) $fuelFilter;
}
if ($dateFrom !== '') {
    $conditions[] = 'fp.created_at >= :date_from';
    $params[':date_from'] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '') {
    $conditions[] = 'fp.created_at <= :date_to';
    $params[':date_to'] = $dateTo . ' 23:59:59';
}

$whereSql = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';

$stmt = $pdo->prepare(
    'SELECT fp.id, fp.station_id, fp.fuel_type_id, fp.price, fp.previous_price, fp.price_change,
            fp.effective_at, fp.created_at AS submitted_at, fp.notes, fp.board_photo_path,
            gs.station_name, gs.barangay, gs.address,
            ft.name AS fuel_name, ft.code AS fuel_code,
            sa.full_name AS manager_name
     FROM fuel_prices fp
     INNER JOIN gasoline_stations gs ON gs.id = fp.station_id
     INNER JOIN station_fuel_types sft ON sft.station_id = fp.station_id AND sft.fuel_type_id = fp.fuel_type_id
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
     LEFT JOIN station_accounts sa ON sa.station_id = gs.id
     ' . $whereSql . '
     ORDER BY fp.created_at DESC, fp.id DESC
     LIMIT 500'
);
$stmt->execute($params);
$history = $stmt->fetchAll();

// Dropdown data
$stations = $pdo->query('SELECT id, station_name FROM gasoline_stations WHERE is_active = 1 AND onboarding_completed = 1 ORDER BY station_name ASC')->fetchAll();
$fuelTypes = $pdo->query('SELECT id, name, code FROM fuel_types WHERE is_active = 1 ORDER BY sort_order ASC, id ASC')->fetchAll();

// Chart data: only when both station and fuel type are selected
$chartLabels = [];
$chartData = [];
if ($stationFilter !== '' && $fuelFilter !== '' && $history !== []) {
    foreach (array_reverse($history) as $row) {
        $chartLabels[] = date('M j, g:i A', strtotime($row['submitted_at']));
        $chartData[] = (float) $row['price'];
    }
}

require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card">
    <div class="bplo-card-header">
    </div>

    <form method="get" action="" class="bplo-toolbar" style="margin-bottom:16px; gap:8px; flex-wrap:wrap;">
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">Station</label>
        <select name="station_id" class="form-control" style="width:200px; display:inline-block;">
          <option value="" <?= $stationFilter === '' ? 'selected' : '' ?>>All Stations</option>
          <?php foreach ($stations as $s): ?>
            <option value="<?= (int) $s['id'] ?>" <?= $stationFilter == (int) $s['id'] ? 'selected' : '' ?>><?= e($s['station_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">Fuel Type</label>
        <select name="fuel_type" class="form-control" style="width:170px; display:inline-block;">
          <option value="" <?= $fuelFilter === '' ? 'selected' : '' ?>>All Fuel Types</option>
          <?php foreach ($fuelTypes as $ft): ?>
            <option value="<?= (int) $ft['id'] ?>" <?= $fuelFilter == (int) $ft['id'] ? 'selected' : '' ?>><?= e($ft['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">From</label>
        <input class="form-control" type="date" name="date_from" value="<?= e($dateFrom) ?>" style="width:140px; display:inline-block;">
      </div>
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">To</label>
        <input class="form-control" type="date" name="date_to" value="<?= e($dateTo) ?>" style="width:140px; display:inline-block;">
      </div>
      <button class="btn btn-primary" type="submit">Filter</button>
      <?php if ($stationFilter !== '' || $fuelFilter !== '' || $dateFrom !== '' || $dateTo !== ''): ?>
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/prices-history.php">Clear</a>
      <?php endif; ?>
    </form>

    <!-- Interactive Trend Chart -->
    <?php if ($stationFilter !== '' && $fuelFilter !== ''): ?>
      <div class="bplo-card" style="margin-bottom:20px;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">Price Trend — Selected Station / Fuel Type</h2>
        </div>
        <div class="bplo-card" style="padding:0; margin-bottom:0;">
          <div class="bplo-chart-box" style="height:300px;">
            <canvas id="priceHistoryChart"></canvas>
          </div>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($history === []): ?>
      <div class="bplo-empty-state">No price submission history matches the selected filters.</div>
    <?php else: ?>
       <div class="bplo-table-wrap">
        <table class="bplo-table table-compact" style="table-layout: auto; width: 100%;">
          <colgroup>
            <col style="width: 11%;">
            <col style="width: 10%;">
            <col style="width: 17%;">
            <col style="width: 12%;">
            <col style="width: 9%;">
            <col style="width: 10%;">
            <col style="width: 9%;">
            <col style="width: 12%;">
            <col style="width: 10%;">
          </colgroup>
          <thead>
            <tr>
              <th style="white-space: nowrap;">Submitted At</th>
              <th style="white-space: nowrap;">Effective Date</th>
              <th style="white-space: nowrap;">Station</th>
              <th style="white-space: nowrap;">Fuel Type</th>
              <th style="white-space: nowrap;">Previous Price</th>
              <th style="white-space: nowrap;">Submitted Price</th>
              <th style="white-space: nowrap;">Change</th>
              <th style="white-space: nowrap;">Submitted By</th>
              <th style="white-space: nowrap;">Board Photo</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($history as $row): ?>
              <?php
                $delta = $row['price_change'] !== null ? (float) $row['price_change'] : null;
              ?>
              <tr>
                <td><?= e(date('M j, Y', strtotime($row['submitted_at']))) ?><br><span style="font-size:0.72rem; color:var(--bplo-muted);"><?= e(date('g:i A', strtotime($row['submitted_at']))) ?></span></td>
                <td><?= e(date('M j, Y', strtotime($row['effective_at']))) ?></td>
                <td style="word-break: normal; overflow-wrap: break-word;"><strong><?= e($row['station_name']) ?></strong></td>
                <td>
                  <strong><?= e($row['fuel_name']) ?></strong>
                  <span class="text-muted" style="font-size:0.72rem;">(<?= e($row['fuel_code']) ?>)</span>
                </td>
                <td><?= $row['previous_price'] !== null ? e(formatPeso($row['previous_price'])) : '—' ?></td>
                <td><strong><?= e(formatPeso($row['price'])) ?></strong></td>
                <td>
                  <?php if ($delta !== null): ?>
                    <span style="font-weight:600; color:<?= $delta >= 0 ? '#146c2e' : '#a51d24' ?>;">
                      <?= $delta >= 0 ? '+₱' : '-₱' ?> <?= e(number_format(abs($delta), 2)) ?>
                    </span>
                  <?php else: ?>
                    —
                  <?php endif; ?>
                </td>
                <td style="word-break: normal; overflow-wrap: break-word;"><?= e($row['manager_name'] ?? '—') ?></td>
                <td>
                  <?php if (!empty($row['board_photo_path']) && resolveStoredBoardPhoto((string) $row['board_photo_path']) !== null): ?>
                    <button class="btn btn-secondary" type="button" style="font-size:0.72rem; padding:2px 6px;" onclick="showPhoto('<?= e(BASE_URL . '/bplo/prices-history.php?board_photo_id=' . (int) $row['id']) ?>', '<?= e($row['station_name']) ?> - <?= e($row['fuel_name']) ?>')">View</button>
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

  <div id="photoModal" style="display:none; position:fixed; z-index:200; left:0; top:0; width:100%; height:100%; background-color:rgba(0,0,0,0.7); align-items:center; justify-content:center;">
    <div style="background:#fff; padding:20px; border-radius:6px; max-width:90vw; max-height:90vh; display:flex; flex-direction:column; align-items:center;">
      <button onclick="closePhoto()" style="align-self:flex-end; background:none; border:none; font-size:1.5rem;">&times;</button>
      <h3 style="margin-top:0;">Price Board Photo</h3>
      <img id="photoImg" src="" alt="Price board" style="max-width:600px; max-height:400px; border:1px solid var(--bplo-border); border-radius:4px;">
      <p id="photoCap" style="margin-top:10px; font-size:0.85rem; color:var(--bplo-muted);"></p>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
  <?php if ($stationFilter !== '' && $fuelFilter !== ''): ?>
    <script>
      (function () {
        var canvas = document.getElementById('priceHistoryChart');
        if (!canvas) return;
        var labels = <?= json_encode($chartLabels) ?>;
        var data = <?= json_encode($chartData) ?>;
        new window.Chart(canvas.getContext('2d'), {
          type: 'line',
          data: { labels: labels, datasets: [{ label: 'Price (₱/L)', data: data, borderColor: '#1B365D', backgroundColor: 'rgba(27, 54, 93, 0.1)', tension: 0.25, pointRadius: 3, fill: true }] },
          options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { ticks: { callback: function (v) { return '₱' + Number(v).toFixed(2); } }, grid: { color: '#e8edf3' } }, x: { grid: { display: false } } } }
        });
      })();
    </script>
  <?php endif; ?>

  <script>
    function showPhoto(src, caption) {
      document.getElementById('photoImg').src = src;
      document.getElementById('photoCap').textContent = caption;
      document.getElementById('photoModal').style.display = 'flex';
    }
    function closePhoto() {
      document.getElementById('photoModal').style.display = 'none';
    }
  </script>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
