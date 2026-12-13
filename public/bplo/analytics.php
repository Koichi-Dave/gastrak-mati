<?php
/**
 * BPLO Portal — Module 4.1: Price Analytics (Read-Only)
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$bploUser = requireBplo();
$pdo = getDB();

$pageTitle = 'Price Analytics';
$activeNav = 'analytics';

// Settings: analytics_settings table not in schema; use spec fallback defaults
$movingAvgWindow = 7;
$trendPeriodDays = 30;
$directionThreshold = defined('DIRECTION_THRESHOLD_DEFAULT') ? (float) DIRECTION_THRESHOLD_DEFAULT : 0.50;

// Get active fuel types
$fuelTypes = $pdo->query('SELECT id, code, name FROM fuel_types WHERE is_active = 1 ORDER BY sort_order ASC, id ASC')->fetchAll();

// Get active stations
$stations = $pdo->query('SELECT id, station_name FROM gasoline_stations WHERE is_active = 1 AND onboarding_completed = 1 ORDER BY station_name ASC')->fetchAll();

// Filters
$fuelFilter = (string) ($_GET['fuel_type'] ?? '');
if ($fuelFilter === '' && $fuelTypes !== []) {
    $fuelFilter = (string) $fuelTypes[0]['id'];
}
$period = (string) ($_GET['period'] ?? '30');
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));
$stationFilter = (string) ($_GET['station_id'] ?? '');

// Date range
$now = new DateTimeImmutable();
switch ($period) {
    case '7':
        $startDate = $now->modify('-6 days')->setTime(0, 0, 0);
        $endDate = (new DateTimeImmutable())->setTime(23, 59, 59);
        break;
    case '90':
        $startDate = $now->modify('-89 days')->setTime(0, 0, 0);
        $endDate = (new DateTimeImmutable())->setTime(23, 59, 59);
        break;
    case 'custom':
        $parsedFrom = $dateFrom !== '' ? DateTimeImmutable::createFromFormat('Y-m-d', $dateFrom) : false;
        $parsedTo = $dateTo !== '' ? DateTimeImmutable::createFromFormat('Y-m-d', $dateTo) : false;
        $startDate = $parsedFrom instanceof DateTimeImmutable ? $parsedFrom->setTime(0, 0, 0) : $now->modify('-29 days')->setTime(0, 0, 0);
        $endDate = $parsedTo instanceof DateTimeImmutable ? $parsedTo->setTime(23, 59, 59) : (new DateTimeImmutable())->setTime(23, 59, 59);
        break;
    default: // '30'
        $startDate = $now->modify('-29 days')->setTime(0, 0, 0);
        $endDate = (new DateTimeImmutable())->setTime(23, 59, 59);
        break;
}

// Build query conditions with UNIQUE named placeholders (EMULATE_PREPARES = false)
$conditions = [
    'fp.effective_at >= :start_date',
    'fp.effective_at <= :end_date',
    'ft.is_active = 1',
    'gs.is_active = 1 AND gs.onboarding_completed = 1',
];
$params = [
    ':start_date' => $startDate->format('Y-m-d H:i:s'),
    ':end_date' => $endDate->format('Y-m-d H:i:s'),
];

if ($fuelFilter !== '') {
    $conditions[] = 'ft.id = :fuel_type_id';
    $params[':fuel_type_id'] = (int) $fuelFilter;
}
if ($stationFilter !== '') {
    $conditions[] = 'gs.id = :station_id';
    $params[':station_id'] = (int) $stationFilter;
}

$whereSql = 'WHERE ' . implode(' AND ', $conditions);

$stmt = $pdo->prepare(
    'SELECT fp.id, fp.station_id, fp.fuel_type_id, fp.price, fp.previous_price, fp.price_change,
            fp.effective_at, fp.created_at,
            gs.station_name, gs.barangay, gs.address,
            ft.name AS fuel_name, ft.code AS fuel_code,
            sa.full_name AS manager_name
     FROM fuel_prices fp
     INNER JOIN gasoline_stations gs ON gs.id = fp.station_id
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
     LEFT JOIN station_accounts sa ON sa.station_id = gs.id
     ' . $whereSql . '
     ORDER BY fp.effective_at ASC, fp.id ASC'
);
$stmt->execute($params);
$prices = $stmt->fetchAll();

// Multi-fuel comparison intentionally ignores the selected fuel type while
// retaining the selected date range and station filters.
$multiFuelConditions = [
    'fp.effective_at >= :multi_start_date',
    'fp.effective_at <= :multi_end_date',
    'ft.is_active = 1',
    'gs.is_active = 1 AND gs.onboarding_completed = 1',
];
$multiFuelParams = [
    ':multi_start_date' => $startDate->format('Y-m-d H:i:s'),
    ':multi_end_date' => $endDate->format('Y-m-d H:i:s'),
];
if ($stationFilter !== '') {
    $multiFuelConditions[] = 'gs.id = :multi_station_id';
    $multiFuelParams[':multi_station_id'] = (int) $stationFilter;
}
$multiFuelStmt = $pdo->prepare(
    'SELECT fp.fuel_type_id, ft.name AS fuel_name, ft.code AS fuel_code,
            AVG(fp.price) AS average_price
     FROM fuel_prices fp
     INNER JOIN gasoline_stations gs ON gs.id = fp.station_id
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
     WHERE ' . implode(' AND ', $multiFuelConditions) . '
     GROUP BY fp.fuel_type_id, ft.name, ft.code, ft.sort_order
     ORDER BY ft.sort_order ASC, fp.fuel_type_id ASC'
);
$multiFuelStmt->execute($multiFuelParams);
$multiFuelComparison = array_map(
    static fn(array $row): array => [
        'fuel_type_id' => (int) $row['fuel_type_id'],
        'fuel_name' => (string) $row['fuel_name'],
        'fuel_code' => (string) $row['fuel_code'],
        'average_price' => (float) $row['average_price'],
    ],
    $multiFuelStmt->fetchAll()
);

// Group by date for daily summaries (min-max-avg band)
$daily = [];
foreach ($prices as $p) {
    $dateKey = date('Y-m-d', strtotime($p['effective_at']));
    if (!isset($daily[$dateKey])) {
        $daily[$dateKey] = ['prices' => []];
    }
    $daily[$dateKey]['prices'][] = (float) $p['price'];
}

$dailyLabels = [];
$dailyAvg = [];
$dailyMin = [];
$dailyMax = [];
ksort($daily);
foreach ($daily as $dateKey => $day) {
    $dayPrices = $day['prices'];
    $dailyLabels[] = date('M j', strtotime($dateKey));
    $dailyAvg[] = round(array_sum($dayPrices) / count($dayPrices), 2);
    $dailyMin[] = round(min($dayPrices), 2);
    $dailyMax[] = round(max($dayPrices), 2);
}

// Summary cards
$allPrices = array_column($prices, 'price');
$citywideAvg = $allPrices !== [] ? round(array_sum($allPrices) / count($allPrices), 2) : 0;
$minPrice = $allPrices !== [] ? min($allPrices) : null;
$maxPrice = $allPrices !== [] ? max($allPrices) : null;

// Period change: first vs last price in range (ordered by effective_at ASC)
$periodChange = 0.0;
$periodChangePct = 0.0;
if (count($prices) >= 2) {
    $firstPrice = (float) $prices[0]['price'];
    $lastPrice = (float) end($prices)['price'];
    $periodChange = round($lastPrice - $firstPrice, 2);
    $periodChangePct = $firstPrice > 0 ? round(($periodChange / $firstPrice) * 100, 2) : 0.0;
}

// Find stations for min/max
$minStation = '';
$maxStation = '';
if ($minPrice !== null) {
    foreach ($prices as $p) {
        if ((float) $p['price'] === $minPrice) {
            $minStation = $p['station_name'];
            break;
        }
    }
}
if ($maxPrice !== null) {
    foreach ($prices as $p) {
        if ((float) $p['price'] === $maxPrice) {
            $maxStation = $p['station_name'];
            break;
        }
    }
}

// Station price comparison & stability
$stationStats = [];
foreach ($prices as $p) {
    $sid = (int) $p['station_id'];
    if (!isset($stationStats[$sid])) {
        $stationStats[$sid] = [
            'name' => $p['station_name'],
            'prices' => [],
            'latest' => null,
            'latestDate' => '',
            'count' => 0,
        ];
    }
    $stationStats[$sid]['prices'][] = (float) $p['price'];
    $stationStats[$sid]['count']++;
    if ($stationStats[$sid]['latestDate'] === '' || $p['effective_at'] >= $stationStats[$sid]['latestDate']) {
        $stationStats[$sid]['latest'] = (float) $p['price'];
        $stationStats[$sid]['latestDate'] = $p['effective_at'];
    }
}

usort($stationStats, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));

require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card">
    <div class="bplo-card-header">
    </div>

    <form method="get" action="" class="bplo-toolbar" style="margin-bottom:16px; gap:8px; flex-wrap:wrap;">
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">Fuel Type</label>
        <select name="fuel_type" class="form-control" style="width:170px; display:inline-block;">
          <?php foreach ($fuelTypes as $ft): ?>
            <option value="<?= (int) $ft['id'] ?>" <?= $fuelFilter == (int) $ft['id'] ? 'selected' : '' ?>><?= e($ft['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">Period</label>
        <select name="period" class="form-control" style="width:150px; display:inline-block;">
          <option value="7" <?= $period === '7' ? 'selected' : '' ?>>Last 7 days</option>
          <option value="30" <?= $period === '30' ? 'selected' : '' ?>>Last 30 days</option>
          <option value="90" <?= $period === '90' ? 'selected' : '' ?>>Last 90 days</option>
          <option value="custom" <?= $period === 'custom' ? 'selected' : '' ?>>Custom</option>
        </select>
      </div>
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">From</label>
        <input class="form-control" type="date" name="date_from" value="<?= e($dateFrom) ?>" style="width:130px; display:inline-block;">
      </div>
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">To</label>
        <input class="form-control" type="date" name="date_to" value="<?= e($dateTo) ?>" style="width:130px; display:inline-block;">
      </div>
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">Station</label>
        <select name="station_id" class="form-control" style="width:190px; display:inline-block;">
          <option value="" <?= $stationFilter === '' ? 'selected' : '' ?>>All Active Stations</option>
          <?php foreach ($stations as $s): ?>
            <option value="<?= (int) $s['id'] ?>" <?= $stationFilter == (int) $s['id'] ? 'selected' : '' ?>><?= e($s['station_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <button class="btn btn-primary" type="submit">Apply</button>
      <?php if ($period !== '30' || $dateFrom !== '' || $dateTo !== '' || $stationFilter !== '' || $fuelFilter != (string) ($fuelTypes[0]['id'] ?? '')): ?>
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/analytics.php">Clear</a>
      <?php endif; ?>
    </form>

    <!-- Summary Cards -->
    <div class="bplo-kpi-grid" style="margin-bottom:20px; grid-template-columns: repeat(4, minmax(0, 1fr));">
      <div class="bplo-kpi-card">
        <div class="bplo-kpi-label">Citywide Average</div>
        <div class="bplo-kpi-value"><?= e(formatPeso($citywideAvg)) ?></div>
        <div class="bplo-kpi-sub">₱/L across active stations</div>
      </div>
      <div class="bplo-kpi-card<?= $minPrice !== null ? '' : '' ?>">
        <div class="bplo-kpi-label">Lowest Price</div>
        <div class="bplo-kpi-value"><?= e($minPrice !== null ? formatPeso($minPrice) : '—') ?></div>
        <div class="bplo-kpi-sub"><?= e($minStation) ?></div>
      </div>
      <div class="bplo-kpi-card<?= $maxPrice !== null ? '' : '' ?>">
        <div class="bplo-kpi-label">Highest Price</div>
        <div class="bplo-kpi-value"><?= e($maxPrice !== null ? formatPeso($maxPrice) : '—') ?></div>
        <div class="bplo-kpi-sub"><?= e($maxStation) ?></div>
      </div>
      <div class="bplo-kpi-card<?= $periodChange >= 0 ? ' is-success' : ' is-danger' ?>">
        <div class="bplo-kpi-label">Period Change</div>
        <div class="bplo-kpi-value"><?= e(($periodChange >= 0 ? '+₱' : '-₱') . number_format(abs($periodChange), 2)) ?></div>
        <div class="bplo-kpi-sub"><?= e(sprintf('%+.2f%%', $periodChangePct)) ?></div>
      </div>
    </div>

    <!-- Daily Citywide Average Trend Line with Min-Max Band -->
    <div class="bplo-card" style="margin-bottom:20px;">
      <div class="bplo-card-header">
        <h2 class="bplo-card-title">Daily Citywide Average Trend (Min–Max Band)</h2>
      </div>
      <div class="bplo-card" style="padding:0; margin-bottom:0;">
        <div class="bplo-chart-box" style="height:320px;">
          <canvas id="dailyTrendChart"></canvas>
        </div>
      </div>
    </div>

    <!-- Multi-Fuel Comparison Chart -->
    <div class="bplo-card" style="margin-bottom:20px;">
      <div class="bplo-card-header">
        <h2 class="bplo-card-title">Multi-Fuel Price Comparison</h2>
      </div>
      <div class="bplo-card" style="padding:0; margin-bottom:0;">
        <div class="bplo-chart-box" style="height:300px;">
          <?php if ($multiFuelComparison === []): ?>
            <div class="bplo-empty-state" role="status" style="display:flex; align-items:center; justify-content:center; height:100%; padding:16px; text-align:center;">
              No fuel price data is available for the selected station and date range.
            </div>
          <?php else: ?>
            <canvas id="multiFuelChart"></canvas>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Station Price Comparison & Stability -->
    <div class="bplo-card">
      <div class="bplo-card-header">
        <h2 class="bplo-card-title">Station Price Comparison &amp; Stability</h2>
      </div>
      <div class="bplo-table-wrap">
        <table class="bplo-table table-compact">
          <thead>
            <tr>
              <th style="width:26%;">Station</th>
              <th style="width:16%;">Avg Price</th>
              <th style="width:16%;">Latest Price</th>
              <th style="width:14%;">Min–Max Spread</th>
              <th style="width:14%;">Submissions</th>
              <th style="width:14%;">Stability</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($stationStats === []): ?>
              <tr><td colspan="6" class="bplo-empty-state" style="text-align:center; padding:16px;">No station price data in the selected window.</td></tr>
            <?php else: ?>
              <?php foreach ($stationStats as $stat): ?>
                <?php
                  $stationPrices = $stat['prices'];
                  $avg = round(array_sum($stationPrices) / count($stationPrices), 2);
                  $spread = round(max($stationPrices) - min($stationPrices), 2);
                  $latest = $stat['latest'] !== null ? $stat['latest'] : $avg;
                  $volatility = $avg > 0.0 ? round(($spread / $avg) * 100, 1) : 0;
                  $stability = $volatility <= 2 ? 'Stable' : ($volatility <= 8 ? 'Moderate' : 'Volatile');
                  $stabilityClass = $volatility <= 2 ? 'badge-active' : ($volatility <= 8 ? 'badge-under-review' : 'badge-outdated');
                ?>
                <tr>
                  <td><strong><?= e($stat['name']) ?></strong></td>
                  <td><?= e(formatPeso($avg)) ?></td>
                  <td><?= e(formatPeso($latest)) ?></td>
                  <td><?= e(formatPeso($spread)) ?></td>
                  <td><?= (int) $stat['count'] ?></td>
                  <td>
                    <span class="bplo-badge <?= $stabilityClass ?>"><?= e($stability) ?></span>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
  <script>
    (function () {
      var dailyLabels = <?= json_encode($dailyLabels) ?>;
      var dailyAvg = <?= json_encode($dailyAvg) ?>;
      var dailyMin = <?= json_encode($dailyMin) ?>;
      var dailyMax = <?= json_encode($dailyMax) ?>;

      var ctx1 = document.getElementById('dailyTrendChart');
      if (ctx1 && dailyLabels.length > 0) {
        new window.Chart(ctx1.getContext('2d'), {
          type: 'line',
          data: {
            labels: dailyLabels,
            datasets: [
              {
                label: 'Max',
                data: dailyMax,
                borderColor: 'rgba(165, 29, 36, 0.3)',
                backgroundColor: 'rgba(165, 29, 36, 0.05)',
                fill: '+1',
                pointRadius: 0,
                borderWidth: 1,
              },
              {
                label: 'Average',
                data: dailyAvg,
                borderColor: '#1B365D',
                backgroundColor: 'rgba(27, 54, 93, 0.1)',
                fill: false,
                tension: 0.25,
                pointRadius: 3,
                borderWidth: 2,
              },
              {
                label: 'Min',
                data: dailyMin,
                borderColor: 'rgba(20, 108, 46, 0.3)',
                backgroundColor: 'rgba(20, 108, 46, 0.05)',
                fill: '-1',
                pointRadius: 0,
                borderWidth: 1,
              },
            ],
          },
          options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
              legend: { position: 'top' },
              tooltip: {
                callbacks: {
                  label: function (context) {
                    return context.dataset.label + ': ₱' + Number(context.parsed.y).toFixed(2);
                  },
                },
              },
            },
            scales: {
              y: { ticks: { callback: function (v) { return '₱' + Number(v).toFixed(2); } }, grid: { color: '#e8edf3' } },
              x: { grid: { display: false } },
            },
          },
        });
      }

      var fuelLabels = [];
      var fuelData = [];
      var fuelColors = ['#1B365D', '#0D9488', '#D97706', '#2563EB', '#7C3AED'];
      var fuelRows = <?= json_encode($multiFuelComparison, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      fuelRows.forEach(function (row) {
        var price = Number.parseFloat(row.average_price);
        if (row.fuel_name && row.fuel_code && Number.isFinite(price)) {
          fuelLabels.push(row.fuel_name + ' (' + row.fuel_code + ')');
          fuelData.push(price);
        }
      });

      var ctx2 = document.getElementById('multiFuelChart');
      if (ctx2 && fuelLabels.length > 0) {
        new window.Chart(ctx2.getContext('2d'), {
          type: 'bar',
          data: {
            labels: fuelLabels,
            datasets: [{
              label: 'Avg Price (₱/L)',
              data: fuelData,
              backgroundColor: fuelColors.slice(0, fuelLabels.length),
              borderWidth: 0,
              borderRadius: 4,
            }],
          },
          options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
              legend: { display: false },
              tooltip: {
                callbacks: {
                  label: function (context) {
                    return 'Avg Price: ₱' + Number(context.parsed.y).toFixed(2);
                  },
                },
              },
            },
            scales: {
              y: { ticks: { callback: function (v) { return '₱' + Number(v).toFixed(2); } }, grid: { color: '#e8edf3' } },
              x: { grid: { display: false } },
            },
          },
        });
      }
    })();
  </script>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
