<?php
/**
 * BPLO Portal — Module 4.2: Price Forecasting (Read-Only)
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

use Bplo\Forecasting\LinearTrendForecastStrategy;
use Bplo\Forecasting\MovingAverageForecastStrategy;

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

$bploUser = requireBplo();
$pdo = getDB();

$pageTitle = 'Price Forecasting';
$activeNav = 'forecasting';

// Settings: analytics_settings table not in schema; use spec fallback defaults
$movingAvgWindow = 7;
$directionThreshold = defined('DIRECTION_THRESHOLD_DEFAULT') ? (float) DIRECTION_THRESHOLD_DEFAULT : 0.50;

// Get active fuel types
$fuelTypes = $pdo->query('SELECT id, code, name FROM fuel_types WHERE is_active = 1 ORDER BY sort_order ASC, id ASC')->fetchAll();

// Filters
$fuelFilter = (string) ($_GET['fuel_type'] ?? '');
if ($fuelFilter === '' && $fuelTypes !== []) {
    $fuelFilter = (string) $fuelTypes[0]['id'];
}
$horizon = (string) ($_GET['horizon'] ?? '7');
if (!in_array($horizon, ['7', '14'], true)) {
    $horizon = '7';
}
$method = (string) ($_GET['method'] ?? 'linear_trend');
if (!in_array($method, ['linear_trend', 'moving_average'], true)) {
    $method = 'linear_trend';
}

// CSV export
$export = (string) ($_GET['export'] ?? '');

$notEnoughData = null;
$forecast = null;
$historicalDaily = [];
$forecastDaily = [];
$direction = 'Stable';
$directionClass = 'bplo-trend-flat';
$mae = 0.0;

// Build historical daily series for the selected fuel type (all active stations)
$stmt = $pdo->prepare(
    'SELECT DATE(fp.effective_at) AS price_date,
            fp.price,
            fp.station_id
     FROM fuel_prices fp
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
     INNER JOIN gasoline_stations gs ON gs.id = fp.station_id
     WHERE ft.id = :fuel_type_id
       AND ft.is_active = 1
       AND gs.is_active = 1
       AND gs.onboarding_completed = 1
     ORDER BY fp.effective_at ASC, fp.id ASC'
);
$stmt->execute([':fuel_type_id' => (int) $fuelFilter]);
$rawRows = $stmt->fetchAll();

// Aggregate to daily average prices
$dailyMap = [];
$stationDays = [];
foreach ($rawRows as $row) {
    $dateKey = $row['price_date'];
    if (!isset($dailyMap[$dateKey])) {
        $dailyMap[$dateKey] = ['sum' => 0.0, 'count' => 0];
        $stationDays[$dateKey] = [];
    }
    $dailyMap[$dateKey]['sum'] += (float) $row['price'];
    $dailyMap[$dateKey]['count']++;
    $stationDays[$dateKey][] = (int) $row['station_id'];
}

ksort($dailyMap);
$historicalDates = array_keys($dailyMap);
$numHistoryDays = count($historicalDates);

// Count distinct reporting stations across all history
$allStationIds = [];
foreach ($stationDays as $stations) {
    foreach ($stations as $sid) {
        $allStationIds[] = $sid;
    }
}
$numReportingStations = count(array_unique($allStationIds));

// Data sufficiency gate
if ($numHistoryDays < 14 || $numReportingStations < 3) {
    $notEnoughData = true;
} else {
    // Build daily series arrays
    foreach ($historicalDates as $dateKey) {
        $day = $dailyMap[$dateKey];
        $historicalDaily[] = [
            'date' => $dateKey,
            'price' => round($day['sum'] / $day['count'], 2),
        ];
    }

    // Behavioral Pattern — Strategy: select the forecasting algorithm at runtime.
    // @pattern Behavioral — Strategy
    $strategy = match ($method) {
        'moving_average' => new MovingAverageForecastStrategy($movingAvgWindow),
        default          => new LinearTrendForecastStrategy(),
    };

    $result = $strategy->forecast($historicalDaily, (int) $horizon);
    $forecastDaily = $result['forecast'];
    $metrics       = $result['metrics'];

    $projChange = (float) ($metrics['proj_change'] ?? 0.0);
    $lastPrice  = (float) ($metrics['last_price'] ?? 0.0);

    // Direction classification based on projected change over horizon
    if ($projChange >= $directionThreshold) {
        $direction = 'Rising';
        $directionClass = 'bplo-trend-up';
    } elseif ($projChange <= -$directionThreshold) {
        $direction = 'Falling';
        $directionClass = 'bplo-trend-down';
    } else {
        $direction = 'Stable';
        $directionClass = 'bplo-trend-flat';
    }

    $forecast = [
        'slope'      => (float) ($metrics['slope'] ?? 0.0),
        'intercept'  => (float) ($metrics['intercept'] ?? 0.0),
        'moving_avg' => (float) ($metrics['moving_avg'] ?? $metrics['intercept'] ?? 0.0),
        'std_dev'    => (float) ($metrics['std_dev'] ?? 0.0),
        'mae'        => (float) ($metrics['mae'] ?? 0.0),
        'direction'  => $direction,
        'proj_change'=> $projChange,
        'last_price' => $lastPrice,
    ];

    // CSV export
    if ($export === 'csv') {
        $headers = ['Forecast Date', 'Estimated Price (₱/L)', 'Expected Range Min (₱/L)', 'Expected Range Max (₱/L)', 'Direction', 'Delta (₱/L)'];
        $rows = [];
        foreach ($forecastDaily as $fd) {
            $rows[] = [
                $fd['date'],
                $fd['price'],
                $fd['lower'],
                $fd['upper'],
                $direction,
                sprintf('%+.2f', $fd['price'] - $lastPrice),
            ];
        }

        http_response_code(200);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="fuel_price_forecast_' . $fuelFilter . '_' . $horizon . 'days.csv"');
        header('Cache-Control: no-cache, must-revalidate');
        header('Pragma: no-cache');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_map('csvSafe', $headers));
        foreach ($rows as $row) {
            fputcsv($out, array_map('csvSafe', $row));
        }
        fclose($out);
        exit;
    }
}

require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Price Forecasting</h2>
      <span class="text-muted" style="font-size:0.8rem;">
        Statistical estimates — Not BPLO-Verified / Not Guaranteed.
      </span>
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
        <label class="form-label" style="margin:0; font-size:0.85rem;">Horizon</label>
        <select name="horizon" class="form-control" style="width:120px; display:inline-block;">
          <option value="7" <?= $horizon === '7' ? 'selected' : '' ?>>7 days</option>
          <option value="14" <?= $horizon === '14' ? 'selected' : '' ?>>14 days</option>
        </select>
      </div>
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">Method</label>
        <select name="method" class="form-control" style="width:170px; display:inline-block;">
          <option value="linear_trend" <?= $method === 'linear_trend' ? 'selected' : '' ?>>Linear Trend</option>
          <option value="moving_average" <?= $method === 'moving_average' ? 'selected' : '' ?>>Moving Average (<?= e($movingAvgWindow) ?>-day)</option>
        </select>
      </div>
      <button class="btn btn-primary" type="submit">Apply</button>
      <?php if ($forecast !== null): ?>
        <a class="btn btn-secondary" href="<?= e(BASE_URL . '/bplo/forecasting.php?fuel_type=' . $fuelFilter . '&horizon=' . $horizon . '&method=' . $method . '&export=csv') ?>">Export CSV</a>
      <?php endif; ?>
      <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/forecasting.php">Reset</a>
    </form>

    <?php if ($notEnoughData): ?>
      <div class="bplo-empty-state" style="text-align:center; padding:40px 20px;">
        <strong style="font-size:1.1rem; color:var(--bplo-navy-800);">Not enough data to forecast</strong>
        <p class="text-muted" style="margin-top:8px;">
          Requires at least 14 days of history and 3 reporting stations for the selected fuel type.
          Current: <?= $numHistoryDays ?> day(s), <?= $numReportingStations ?> reporting station(s).
        </p>
      </div>
    <?php elseif ($forecast !== null): ?>
      <div class="bplo-card" style="margin-bottom:20px;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">Forecast Output — <?= e($method === 'linear_trend' ? 'Linear Trend' : 'Moving Average') ?></h2>
          <span class="text-muted" style="font-size:0.8rem;">Statistical estimates — Not BPLO-Verified / Not Guaranteed.</span>
        </div>

        <div class="bplo-kpi-grid" style="margin-top:12px; grid-template-columns: repeat(4, minmax(0, 1fr));">
          <div class="bplo-kpi-card">
            <div class="bplo-kpi-label">Price Direction</div>
            <div class="bplo-kpi-value" style="font-size:1.1rem;">
              <span class="<?= e($directionClass) ?>"><?= e($direction) ?></span>
            </div>
              <div class="bplo-kpi-sub">Projected change: <?= e(($forecast['proj_change'] >= 0 ? '+₱' : '-₱') . number_format(abs($forecast['proj_change']), 2)) ?>/L</div>
          </div>
          <div class="bplo-kpi-card">
            <div class="bplo-kpi-label">Forecast Accuracy (MAE)</div>
            <div class="bplo-kpi-value"><?= e(formatPeso($forecast['mae'])) ?></div>
            <div class="bplo-kpi-sub">Mean absolute error, ₱/L</div>
          </div>
          <div class="bplo-kpi-card">
            <div class="bplo-kpi-label">Std. Deviation</div>
            <div class="bplo-kpi-value"><?= e(formatPeso($forecast['std_dev'])) ?></div>
            <div class="bplo-kpi-sub">Historical residual spread</div>
          </div>
          <div class="bplo-kpi-card">
            <div class="bplo-kpi-label">Last Observed Price</div>
            <div class="bplo-kpi-value"><?= e(formatPeso($forecast['last_price'])) ?></div>
            <div class="bplo-kpi-sub">₱/L</div>
          </div>
        </div>

        <!-- Forecast Chart -->
        <div class="bplo-card" style="margin-top:20px; padding:0; margin-bottom:0;">
          <div class="bplo-chart-box" style="height:320px;">
            <canvas id="forecastChart"></canvas>
          </div>
        </div>

        <!-- Daily Forecast Table -->
        <div class="bplo-table-wrap" style="margin-top:20px;">
          <table class="bplo-table table-compact">
            <thead>
              <tr>
                <th style="width:20%;">Forecast Date</th>
                <th style="width:20%;">Estimated Price (₱/L)</th>
                <th style="width:30%;">Expected Range (Min – Max)</th>
                <th style="width:16%;">Direction / Delta</th>
                <th style="width:14%;">Method</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($forecastDaily as $fd): ?>
                <tr>
                  <td><?= e(date('M j, Y', strtotime($fd['date']))) ?></td>
                  <td><strong><?= e(formatPeso($fd['price'])) ?></strong></td>
                  <td><?= e(formatPeso($fd['lower'])) ?> – <?= e(formatPeso($fd['upper'])) ?></td>
                  <td>
                    <span class="<?= e($directionClass) ?>" style="font-size:0.78rem;">
                      <?= e($direction) ?>
                      (<?= e(($fd['price'] - $forecast['last_price'] >= 0 ? '+₱' : '-₱') . number_format(abs($fd['price'] - $forecast['last_price']), 2)) ?>)
                    </span>
                  </td>
                  <td><?= e(ucfirst(str_replace('_', ' ', $method))) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
  <?php if ($forecast !== null): ?>
    <script>
      (function () {
        var histDates = <?= json_encode(array_column($historicalDaily, 'date')) ?>;
        var histPrices = <?= json_encode(array_column($historicalDaily, 'price')) ?>;
        var fcstDates = <?= json_encode(array_column($forecastDaily, 'date')) ?>;
        var fcstPrices = <?= json_encode(array_column($forecastDaily, 'price')) ?>;
        var fcstLower = <?= json_encode(array_column($forecastDaily, 'lower')) ?>;
        var fcstUpper = <?= json_encode(array_column($forecastDaily, 'upper')) ?>;

        var allLabels = histDates.concat(fcstDates);
        var allPrices = histPrices.concat(fcstPrices);
        var allLower = histPrices.map(function (_, i) { return null; }).concat(fcstLower);
        var allUpper = histPrices.map(function (_, i) { return null; }).concat(fcstUpper);

        var ctx = document.getElementById('forecastChart');
        if (ctx) {
          new window.Chart(ctx.getContext('2d'), {
            type: 'line',
            data: {
              labels: allLabels,
              datasets: [
                {
                  label: 'Expected Max',
                  data: allUpper,
                  borderColor: 'rgba(165, 29, 36, 0.2)',
                  backgroundColor: 'rgba(165, 29, 36, 0.08)',
                  fill: '+1',
                  pointRadius: 0,
                  borderWidth: 1,
                },
                {
                  label: 'Forecast',
                  data: allPrices,
                  borderColor: '#1B365D',
                  backgroundColor: 'rgba(27, 54, 93, 0.1)',
                  fill: false,
                  tension: 0.25,
                  pointRadius: 3,
                  borderWidth: 2,
                },
                {
                  label: 'Expected Min',
                  data: allLower,
                  borderColor: 'rgba(20, 108, 46, 0.2)',
                  backgroundColor: 'rgba(20, 108, 46, 0.08)',
                  fill: '-1',
                  pointRadius: 0,
                  borderWidth: 1,
                },
              ],
            },
            options: {
              responsive: true,
              maintainAspectRatio: false,
              plugins: { legend: { position: 'top' } },
              scales: {
                y: { ticks: { callback: function (v) { return '₱' + Number(v).toFixed(2); } }, grid: { color: '#e8edf3' } },
                x: { grid: { display: false } },
              },
            },
          });
        }
      })();
    </script>
  <?php endif; ?>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
