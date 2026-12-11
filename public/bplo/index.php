<?php
/**
 * BPLO Portal — Screen 1.3: Executive Dashboard Overview
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/discrepancy_status.php';

$bploUser = requireBplo();

/**
 * Check if a table exists in the active schema (strictly whitelisted).
 */
function bploTableExists(PDO $pdo, string $table): bool
{
    $allowed = [
        'gasoline_stations',
        'station_accounts',
        'fuel_types',
        'fuel_prices',
        'price_discrepancy_reports',
        'activity_logs',
        'bplo_users',
    ];
    if (!in_array($table, $allowed, true)) {
        return false;
    }

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = :tbl'
    );
    $stmt->execute([':tbl' => $table]);
    return (bool) $stmt->fetchColumn();
}

/**
 * Return lowercase column names for a whitelisted table.
 *
 * @return array<int, string>
 */
function bploTableColumns(PDO $pdo, string $table): array
{
    if (!bploTableExists($pdo, $table)) {
        return [];
    }

    $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
    if ($stmt === false) {
        return [];
    }

    return array_map(
        static fn(array $col): string => strtolower((string) $col['Field']),
        $stmt->fetchAll()
    );
}

// ---------------------------------------------------------------------------
// Period Filter (Day | Week | Month)
// ---------------------------------------------------------------------------
$periodRaw = strtolower(trim((string) ($_GET['period'] ?? 'day')));
$period = in_array($periodRaw, ['day', 'week', 'month'], true) ? $periodRaw : 'day';

$now = new DateTimeImmutable('now');
$periodConfig = match ($period) {
    'week' => [
        'label'       => 'Week',
        'description' => 'Last 7 Days',
        'start'       => $now->modify('-6 days')->setTime(0, 0, 0)->format('Y-m-d H:i:s'),
        'trend_days'  => 14,
    ],
    'month' => [
        'label'       => 'Month',
        'description' => 'Last 30 Days',
        'start'       => $now->modify('-29 days')->setTime(0, 0, 0)->format('Y-m-d H:i:s'),
        'trend_days'  => 30,
    ],
    default => [
        'label'       => 'Day',
        'description' => 'Today (' . $now->format('M j, Y') . ')',
        'start'       => $now->setTime(0, 0, 0)->format('Y-m-d H:i:s'),
        'trend_days'  => 14,
    ],
};

// ---------------------------------------------------------------------------
// Default Dashboard State (safe fallbacks if tables are empty/missing)
// ---------------------------------------------------------------------------
$registeredStationsCount = 0;
$priceSubmissionsCount = 0;
$notYetUpdatedCount = 0;
$pendingReportsCount = 0;

$averageFuelPrices = [];
$trendLabels = [];
$trendDatasets = [];
$recentActivities = [];
$forecastSummary = [];

try {
    $pdo = getDB();

    $hasStations = bploTableExists($pdo, 'gasoline_stations');
    $hasAccounts = bploTableExists($pdo, 'station_accounts');
    $hasFuelTypes = bploTableExists($pdo, 'fuel_types');
    $hasFuelPrices = bploTableExists($pdo, 'fuel_prices');
    $hasReports = bploTableExists($pdo, 'price_discrepancy_reports');
    $hasActivity = bploTableExists($pdo, 'activity_logs');
    $hasBploUsers = bploTableExists($pdo, 'bplo_users');

    $stationCols = $hasStations ? bploTableColumns($pdo, 'gasoline_stations') : [];
    $accountCols = $hasAccounts ? bploTableColumns($pdo, 'station_accounts') : [];
    $priceCols = $hasFuelPrices ? bploTableColumns($pdo, 'fuel_prices') : [];
    $reportCols = $hasReports ? bploTableColumns($pdo, 'price_discrepancy_reports') : [];

    // Build reusable registered-station SQL condition:
    // Active station AND onboarded (checking both gasoline_stations and station_accounts if present)
    $stationConditions = [];
    if (in_array('is_active', $stationCols, true)) {
        $stationConditions[] = 'gs.is_active = 1';
    }
    if (in_array('onboarding_completed', $stationCols, true)) {
        $stationConditions[] = 'gs.onboarding_completed = 1';
    }
    if ($hasAccounts && in_array('onboarding_completed', $accountCols, true) && in_array('station_id', $accountCols, true)) {
        $stationConditions[] = 'NOT EXISTS (
            SELECT 1 FROM station_accounts sa_onb
            WHERE sa_onb.station_id = gs.id AND sa_onb.onboarding_completed = 0
        )';
    }
    $registeredWhereSql = $stationConditions !== [] ? implode(' AND ', $stationConditions) : '1 = 1';

    $priceDateCol = in_array('effective_at', $priceCols, true)
        ? 'effective_at'
        : (in_array('created_at', $priceCols, true) ? 'created_at' : null);

    // 1. KPI: Registered Stations
    if ($hasStations) {
        $stmt = $pdo->query("SELECT COUNT(*) FROM gasoline_stations gs WHERE {$registeredWhereSql}");
        $registeredStationsCount = (int) $stmt->fetchColumn();
    }

    // 2. KPI: Fuel Price Submissions within selected window
    if ($hasFuelPrices && $priceDateCol !== null) {
        if ($hasStations) {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM fuel_prices fp
                 INNER JOIN gasoline_stations gs ON gs.id = fp.station_id
                 WHERE {$registeredWhereSql}
                   AND fp.{$priceDateCol} >= :start_at"
            );
        } else {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM fuel_prices fp WHERE fp.{$priceDateCol} >= :start_at"
            );
        }
        $stmt->execute([':start_at' => $periodConfig['start']]);
        $priceSubmissionsCount = (int) $stmt->fetchColumn();
    }

    // 3. KPI: Stations Not Yet Updated within selected window
    if ($hasStations && $hasFuelPrices && $priceDateCol !== null) {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM gasoline_stations gs
             WHERE {$registeredWhereSql}
               AND NOT EXISTS (
                   SELECT 1
                   FROM fuel_prices fp
                   WHERE fp.station_id = gs.id
                     AND fp.{$priceDateCol} >= :start_at
               )"
        );
        $stmt->execute([':start_at' => $periodConfig['start']]);
        $notYetUpdatedCount = (int) $stmt->fetchColumn();
    } elseif ($hasStations) {
        $notYetUpdatedCount = $registeredStationsCount;
    }

    // 4. KPI: Pending Discrepancy Reports (open / unclosed canonical statuses)
    if ($hasReports && in_array('status', $reportCols, true)) {
        ensureDiscrepancySchema($pdo);
        $stmt = $pdo->query(
            "SELECT COUNT(*)
             FROM price_discrepancy_reports
             WHERE status IN (
                 'Submitted',
                 'Under Review',
                 'Contacted Station',
                 'Referred to DOE'
             )"
        );
        $pendingReportsCount = (int) $stmt->fetchColumn();
    }

    // 5. Average Fuel Prices per fuel type
    if ($hasFuelTypes && $hasFuelPrices) {
        $fuelTypeCols = bploTableColumns($pdo, 'fuel_types');
        $ftActiveSql = in_array('is_active', $fuelTypeCols, true) ? 'WHERE ft.is_active = 1' : '';
        $ftOrderSql = in_array('sort_order', $fuelTypeCols, true) ? 'ft.sort_order ASC, ft.id ASC' : 'ft.id ASC';
        $fpCurrentCond = in_array('is_current', $priceCols, true) ? 'AND fp.is_current = 1' : '';
        $gsJoinSql = $hasStations
            ? "LEFT JOIN gasoline_stations gs ON gs.id = fp.station_id AND {$registeredWhereSql}"
            : '';
        $stationCountExpr = $hasStations
            ? 'COUNT(DISTINCT CASE WHEN gs.id IS NOT NULL THEN fp.station_id END)'
            : 'COUNT(DISTINCT fp.station_id)';
        $avgExpr = $hasStations
            ? 'ROUND(AVG(CASE WHEN gs.id IS NOT NULL THEN fp.price END), 2)'
            : 'ROUND(AVG(fp.price), 2)';
        $minExpr = $hasStations
            ? 'MIN(CASE WHEN gs.id IS NOT NULL THEN fp.price END)'
            : 'MIN(fp.price)';
        $maxExpr = $hasStations
            ? 'MAX(CASE WHEN gs.id IS NOT NULL THEN fp.price END)'
            : 'MAX(fp.price)';

        $avgSql = "
            SELECT
                ft.id,
                ft.code,
                ft.name,
                {$avgExpr} AS avg_price,
                {$minExpr} AS min_price,
                {$maxExpr} AS max_price,
                {$stationCountExpr} AS station_count
            FROM fuel_types ft
            LEFT JOIN fuel_prices fp
                ON fp.fuel_type_id = ft.id {$fpCurrentCond}
            {$gsJoinSql}
            {$ftActiveSql}
            GROUP BY ft.id, ft.code, ft.name" . (in_array('sort_order', $fuelTypeCols, true) ? ', ft.sort_order' : '') . "
            ORDER BY {$ftOrderSql}
        ";
        $averageFuelPrices = $pdo->query($avgSql)->fetchAll();
    }

    // 6. Price Trends Chart Data (grouped by date and fuel type)
    if ($hasFuelTypes && $hasFuelPrices && $priceDateCol !== null) {
        $trendStart = $now
            ->modify('-' . ($periodConfig['trend_days'] - 1) . ' days')
            ->setTime(0, 0, 0)
            ->format('Y-m-d H:i:s');

        $fuelTypeCols = bploTableColumns($pdo, 'fuel_types');
        $ftActiveSql = in_array('is_active', $fuelTypeCols, true) ? 'AND ft.is_active = 1' : '';
        $ftOrderSql = in_array('sort_order', $fuelTypeCols, true) ? 'ft.sort_order ASC, ft.id ASC' : 'ft.id ASC';

        $trendStmt = $pdo->prepare(
            "SELECT
                DATE(fp.{$priceDateCol}) AS price_date,
                ft.id AS fuel_type_id,
                ft.code AS fuel_code,
                ft.name AS fuel_name,
                ROUND(AVG(fp.price), 2) AS avg_price
             FROM fuel_prices fp
             INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
             WHERE fp.{$priceDateCol} >= :trend_start
               {$ftActiveSql}
             GROUP BY DATE(fp.{$priceDateCol}), ft.id, ft.code, ft.name" . (in_array('sort_order', $fuelTypeCols, true) ? ', ft.sort_order' : '') . "
             ORDER BY price_date ASC, {$ftOrderSql}"
        );
        $trendStmt->execute([':trend_start' => $trendStart]);
        $trendRows = $trendStmt->fetchAll();

        $dateSet = [];
        $seriesByFuel = [];
        foreach ($trendRows as $row) {
            $dateStr = (string) $row['price_date'];
            $fuelId = (int) $row['fuel_type_id'];
            $dateSet[$dateStr] = true;

            if (!isset($seriesByFuel[$fuelId])) {
                $seriesByFuel[$fuelId] = [
                    'label'  => (string) $row['fuel_name'],
                    'points' => [],
                ];
            }
            $seriesByFuel[$fuelId]['points'][$dateStr] = (float) $row['avg_price'];
        }

        $rawDates = array_keys($dateSet);
        sort($rawDates);
        $trendLabels = array_map(
            static fn(string $d): string => date('M j', strtotime($d)),
            $rawDates
        );

        $palette = ['#1B365D', '#0D9488', '#D97706', '#2563EB', '#7C3AED'];
        $idx = 0;
        foreach ($seriesByFuel as $fuelSeries) {
            $color = $palette[$idx % count($palette)];
            $dataPoints = [];
            foreach ($rawDates as $d) {
                $dataPoints[] = $fuelSeries['points'][$d] ?? null;
            }
            $trendDatasets[] = [
                'label'           => $fuelSeries['label'],
                'data'            => $dataPoints,
                'borderColor'     => $color,
                'backgroundColor' => $color,
                'tension'         => 0.25,
                'spanGaps'        => true,
                'borderWidth'     => 2,
                'pointRadius'     => 4,
            ];
            $idx++;
        }
    }

    // 7. Recent Activities (dynamic JOIN on station_accounts for manager_name / full_name)
    if ($hasActivity) {
        $activityCols = bploTableColumns($pdo, 'activity_logs');
        $saManagerExpr = 'NULL AS manager_name';
        $saJoinSql = '';
        $gsJoinSql = '';
        $buSelectExpr = 'NULL AS bplo_name';
        $buJoinSql = '';

        if ($hasAccounts) {
            if (in_array('manager_name', $accountCols, true)) {
                $saManagerExpr = 'sa.manager_name AS manager_name';
            } elseif (in_array('full_name', $accountCols, true)) {
                $saManagerExpr = 'sa.full_name AS manager_name';
            }
            $saJoinSql = "LEFT JOIN station_accounts sa ON al.actor_type IN ('station', 'station_account') AND sa.id = al.actor_id";

            if ($hasStations && in_array('station_id', $accountCols, true)) {
                $gsJoinSql = 'LEFT JOIN gasoline_stations gs ON gs.id = sa.station_id';
            }
        }

        if ($hasBploUsers) {
            $bploCols = bploTableColumns($pdo, 'bplo_users');
            if (in_array('full_name', $bploCols, true)) {
                $buSelectExpr = 'bu.full_name AS bplo_name';
            }
            $buJoinSql = "LEFT JOIN bplo_users bu ON al.actor_type IN ('bplo', 'bplo_user') AND bu.id = al.actor_id";
        }

        $stationNameExpr = ($gsJoinSql !== '') ? 'gs.station_name AS station_name' : 'NULL AS station_name';
        $detailsExpr = in_array('details', $activityCols, true) ? 'al.details' : 'NULL AS details';

        $activitySql = "
            SELECT
                al.id,
                al.actor_type,
                al.actor_id,
                al.action,
                {$detailsExpr},
                al.created_at,
                {$saManagerExpr},
                {$stationNameExpr},
                {$buSelectExpr}
            FROM activity_logs al
            {$saJoinSql}
            {$gsJoinSql}
            {$buJoinSql}
            ORDER BY al.created_at DESC, al.id DESC
            LIMIT 8
        ";
        $recentActivities = $pdo->query($activitySql)->fetchAll();
    }

    // 8. Next-Week Forecast Summary (derived from current average + recent price deltas)
    if ($hasFuelTypes && $hasFuelPrices) {
        $hasPriceChangeCol = in_array('price_change', $priceCols, true);
        $fpCurrentCond = in_array('is_current', $priceCols, true) ? 'AND fp.is_current = 1' : '';
        $avgDeltaExpr = $hasPriceChangeCol ? 'ROUND(AVG(COALESCE(fp.price_change, 0)), 2)' : '0.00';

        $fuelTypeCols = bploTableColumns($pdo, 'fuel_types');
        $ftActiveSql = in_array('is_active', $fuelTypeCols, true) ? 'WHERE ft.is_active = 1' : '';
        $ftOrderSql = in_array('sort_order', $fuelTypeCols, true) ? 'ft.sort_order ASC, ft.id ASC' : 'ft.id ASC';

        $forecastSql = "
            SELECT
                ft.id,
                ft.code,
                ft.name,
                ROUND(AVG(fp.price), 2) AS current_avg,
                {$avgDeltaExpr} AS avg_delta
            FROM fuel_types ft
            INNER JOIN fuel_prices fp ON fp.fuel_type_id = ft.id {$fpCurrentCond}
            {$ftActiveSql}
            GROUP BY ft.id, ft.code, ft.name" . (in_array('sort_order', $fuelTypeCols, true) ? ', ft.sort_order' : '') . "
            ORDER BY {$ftOrderSql}
            LIMIT 4
        ";
        $forecastRows = $pdo->query($forecastSql)->fetchAll();

        $threshold = defined('DIRECTION_THRESHOLD_DEFAULT') ? (float) DIRECTION_THRESHOLD_DEFAULT : 0.50;
        foreach ($forecastRows as $row) {
            $currentAvg = (float) $row['current_avg'];
            $delta = (float) $row['avg_delta'];
            $projected = round($currentAvg + $delta, 2);

            if ($delta >= $threshold) {
                $direction = 'Upward';
                $trendClass = 'bplo-trend-up';
            } elseif ($delta <= -$threshold) {
                $direction = 'Downward';
                $trendClass = 'bplo-trend-down';
            } else {
                $direction = 'Stable';
                $trendClass = 'bplo-trend-flat';
            }

            $forecastSummary[] = [
                'code'        => (string) $row['code'],
                'name'        => (string) $row['name'],
                'current_avg' => $currentAvg,
                'delta'       => $delta,
                'projected'   => $projected,
                'direction'   => $direction,
                'trend_class' => $trendClass,
            ];
        }
    }
} catch (Throwable) {
    // Queries above target only schema-defined tables/columns.
}

$pageTitle = 'BPLO Dashboard Overview';
$activeNav = 'dashboard';

$trendPayloadJson = json_encode(
    [
        'labels'   => $trendLabels,
        'datasets' => $trendDatasets,
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);

$extraScripts = <<<HTML
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script>
(function () {
  var canvas = document.getElementById('bploPriceTrendChart');
  if (!canvas) {
    return;
  }

  var payload = {$trendPayloadJson};
  var noteEl = document.getElementById('bploChartFallbackNote');
  var labels = Array.isArray(payload.labels) ? payload.labels : [];
  var datasets = Array.isArray(payload.datasets) ? payload.datasets : [];

  if (labels.length === 0 || datasets.length === 0) {
    if (noteEl) {
      noteEl.textContent = 'No price submission data available in this trend window yet.';
      noteEl.style.display = 'block';
    }
    return;
  }

  if (typeof window.Chart !== 'undefined') {
    new window.Chart(canvas.getContext('2d'), {
      type: 'line',
      data: {
        labels: labels,
        datasets: datasets
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: {
            position: 'bottom',
            labels: { boxWidth: 12, font: { size: 12 } }
          },
          tooltip: {
            callbacks: {
              label: function (ctx) {
                var val = ctx.parsed.y;
                return ctx.dataset.label + ': ₱' + (val !== null ? Number(val).toFixed(2) : '—');
              }
            }
          }
        },
        scales: {
          y: {
            ticks: {
              callback: function (value) {
                return '₱' + Number(value).toFixed(2);
              }
            },
            grid: { color: '#e8edf3' }
          },
          x: {
            grid: { display: false }
          }
        }
      }
    });
    return;
  }

  // Offline fallback: lightweight native HTML5 2D canvas chart when Chart.js CDN is unavailable
  var ctx = canvas.getContext('2d');
  var width = canvas.parentElement ? canvas.parentElement.clientWidth : 520;
  var height = 260;
  canvas.width = width;
  canvas.height = height;

  var allValues = [];
  datasets.forEach(function (ds) {
    ds.data.forEach(function (v) {
      if (typeof v === 'number' && !isNaN(v)) {
        allValues.push(v);
      }
    });
  });

  if (allValues.length === 0) {
    return;
  }

  var minVal = Math.min.apply(null, allValues) - 1;
  var maxVal = Math.max.apply(null, allValues) + 1;
  if (maxVal <= minVal) {
    maxVal = minVal + 2;
  }

  var padLeft = 54;
  var padRight = 18;
  var padTop = 18;
  var padBottom = 38;
  var plotW = Math.max(40, width - padLeft - padRight);
  var plotH = Math.max(40, height - padTop - padBottom);

  ctx.clearRect(0, 0, width, height);
  ctx.strokeStyle = '#d6dde6';
  ctx.fillStyle = '#5a6778';
  ctx.font = '11px Manrope, Segoe UI, Arial, sans-serif';

  for (var g = 0; g <= 4; g++) {
    var gy = padTop + (plotH * g) / 4;
    var gVal = maxVal - ((maxVal - minVal) * g) / 4;
    ctx.beginPath();
    ctx.moveTo(padLeft, gy);
    ctx.lineTo(padLeft + plotW, gy);
    ctx.stroke();
    ctx.fillText('₱' + gVal.toFixed(2), 4, gy + 4);
  }

  datasets.forEach(function (ds) {
    ctx.strokeStyle = ds.borderColor || '#1B365D';
    ctx.fillStyle = ds.borderColor || '#1B365D';
    ctx.lineWidth = 2;
    ctx.beginPath();
    var started = false;
    ds.data.forEach(function (val, idx) {
      if (typeof val !== 'number' || isNaN(val)) {
        return;
      }
      var x = labels.length === 1 ? padLeft + plotW / 2 : padLeft + (plotW * idx) / (labels.length - 1);
      var y = padTop + plotH - ((val - minVal) / (maxVal - minVal)) * plotH;
      if (!started) {
        ctx.moveTo(x, y);
        started = true;
      } else {
        ctx.lineTo(x, y);
      }
    });
    ctx.stroke();

    ds.data.forEach(function (val, idx) {
      if (typeof val !== 'number' || isNaN(val)) {
        return;
      }
      var x = labels.length === 1 ? padLeft + plotW / 2 : padLeft + (plotW * idx) / (labels.length - 1);
      var y = padTop + plotH - ((val - minVal) / (maxVal - minVal)) * plotH;
      ctx.beginPath();
      ctx.arc(x, y, 3.5, 0, Math.PI * 2);
      ctx.fill();
    });
  });

  ctx.fillStyle = '#5a6778';
  labels.forEach(function (lbl, idx) {
    if (labels.length > 8 && idx % 2 !== 0 && idx !== labels.length - 1) {
      return;
    }
    var lx = labels.length === 1 ? padLeft + plotW / 2 : padLeft + (plotW * idx) / (labels.length - 1);
    ctx.fillText(lbl, Math.max(padLeft, lx - 16), height - 12);
  });

  if (noteEl) {
    noteEl.textContent = 'Chart rendered in offline fallback mode (Chart.js CDN unavailable).';
    noteEl.style.display = 'block';
  }
})();
</script>
HTML;

require __DIR__ . '/_layout_top.php';
?>

<!-- Monitoring Notice Banner -->
<?php if ($notYetUpdatedCount > 0 || $pendingReportsCount > 0): ?>
  <div class="bplo-notice-banner" role="status">
    <span>
      <strong>Compliance Reminder</strong> &middot;
      <?= e((string) $notYetUpdatedCount) ?> station(s) have not submitted a price update in this <?= e(strtolower($periodConfig['label'])) ?> window,
      and <?= e((string) $pendingReportsCount) ?> discrepancy report(s) are awaiting action.
    </span>
    <a class="bplo-card-link" href="<?= e(BASE_URL) ?>/bplo/discrepancies.php">Review Queue &rarr;</a>
  </div>
<?php else: ?>
  <div class="bplo-notice-banner is-ok" role="status">
    <span>
      <strong>All Stations Current</strong> &middot;
      All <?= e((string) $registeredStationsCount) ?> registered stations have submitted prices for <?= e($periodConfig['description']) ?> with zero pending discrepancy reports.
    </span>
  </div>
<?php endif; ?>

<!-- Primary Actions & Period Filter -->
<section class="bplo-action-toolbar" aria-label="Dashboard Actions and Period Filter">
  <div class="bplo-action-row">
    <a class="btn btn-primary" href="<?= e(BASE_URL) ?>/bplo/prices-current.php">Review Current Prices</a>
    <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/discrepancies.php">View Discrepancy Queue</a>
  </div>

  <div class="bplo-period-pills" role="group" aria-label="Timeframe filter">
    <?php foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month'] as $key => $label): ?>
      <a
        href="<?= e(BASE_URL . '/bplo/index.php?period=' . $key) ?>"
        class="bplo-pill<?= $period === $key ? ' is-active' : '' ?>"
        <?= $period === $key ? 'aria-current="true"' : '' ?>
      ><?= e($label) ?></a>
    <?php endforeach; ?>
  </div>
</section>

<!-- Monitoring Overview Card (mirrors Station Overview) -->
<section class="bplo-card" aria-label="Regulatory Monitoring Overview">
  <div class="bplo-card-header">
    <div class="bplo-overview-title-row">
      <h2 class="bplo-card-title">Monitoring Overview</h2>
      <span class="bplo-badge badge-active">Stations: <?= e((string) $registeredStationsCount) ?> Active</span>
      <span class="bplo-badge <?= $notYetUpdatedCount > 0 ? 'badge-under-review' : 'badge-active' ?>">
        Not Updated: <?= e((string) $notYetUpdatedCount) ?>
      </span>
      <span class="bplo-badge <?= $pendingReportsCount > 0 ? 'badge-outdated' : 'badge-active' ?>">
        Pending Reports: <?= e((string) $pendingReportsCount) ?>
      </span>
    </div>
    <a class="bplo-card-link" href="<?= e(BASE_URL) ?>/bplo/stations.php">Station Records &rarr;</a>
  </div>

  <div class="bplo-overview-grid">
    <div class="bplo-overview-meta">
      <div><strong>City Government of Mati</strong> &middot; Business Permits &amp; Licensing Office</div>
      <div>Active Window: <strong><?= e($periodConfig['description']) ?></strong></div>
      <div>
        Price Submissions: <strong><?= e((string) $priceSubmissionsCount) ?></strong> submission(s) recorded
        &middot; <?= e((string) $registeredStationsCount) ?> onboarded station(s)
      </div>
      <div>
        Discrepancy Queue: <strong><?= e((string) $pendingReportsCount) ?></strong> open report(s)
        &middot; Outdated Stations: <strong><?= e((string) $notYetUpdatedCount) ?></strong>
      </div>
    </div>

    <div class="bplo-overview-stat-box">
      <div class="bplo-overview-stat-label">Active Monitoring Window</div>
      <div class="bplo-overview-stat-value"><?= e((string) $priceSubmissionsCount) ?> Price Submission(s)</div>
      <div class="bplo-overview-stat-sub"><?= e($periodConfig['description']) ?></div>
      <?php if ($notYetUpdatedCount === 0): ?>
        <span class="bplo-badge badge-active">Up to Date</span>
      <?php else: ?>
        <span class="bplo-badge badge-under-review"><?= e((string) $notYetUpdatedCount) ?> Station(s) Pending</span>
      <?php endif; ?>
    </div>
  </div>
</section>

<!-- City-Wide Current Average Fuel Prices (mirrors Current Fuel Prices card grid) -->
<section aria-label="City-Wide Average Fuel Prices" style="margin-bottom: 20px;">
  <div class="bplo-section-header">
    <h2 class="bplo-section-title">City-Wide Average Fuel Prices</h2>
    <a class="bplo-card-link" href="<?= e(BASE_URL) ?>/bplo/prices-current.php">View All Prices &rarr;</a>
  </div>

  <?php if ($averageFuelPrices === []): ?>
    <div class="bplo-card">
      <div class="bplo-empty-state">No active fuel types or current prices found.</div>
    </div>
  <?php else: ?>
    <div class="bplo-fuel-grid">
      <?php foreach ($averageFuelPrices as $fuel): ?>
        <?php $reportingCount = (int) $fuel['station_count']; ?>
        <div class="bplo-fuel-card">
          <div class="bplo-fuel-card-top">
            <span class="bplo-fuel-name"><?= e($fuel['name']) ?></span>
            <span class="bplo-fuel-code"><?= e($fuel['code']) ?></span>
          </div>

          <div class="bplo-fuel-price">
            <?php if ($fuel['avg_price'] !== null): ?>
              <?= e(formatPeso($fuel['avg_price'])) ?>/L
            <?php else: ?>
              <span class="text-muted" style="font-size:1rem; font-weight:600;">No Data</span>
            <?php endif; ?>
          </div>

          <div class="bplo-fuel-foot">
            <span class="bplo-badge <?= $reportingCount > 0 ? 'badge-updated' : 'badge-inactive' ?>">
              <?= e((string) $reportingCount) ?> station(s)
            </span>
            <span class="text-muted" style="font-size:0.76rem;">
              <?php if ($fuel['min_price'] !== null && $fuel['max_price'] !== null): ?>
                <?= e(formatPeso($fuel['min_price'])) ?> &ndash; <?= e(formatPeso($fuel['max_price'])) ?>
              <?php else: ?>
                &mdash;
              <?php endif; ?>
            </span>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <a class="btn btn-primary" href="<?= e(BASE_URL) ?>/bplo/prices-current.php">Inspect Current Prices</a>
  <?php endif; ?>
</section>

<!-- Recent Activities & Price Trends Chart -->
<section class="bplo-grid-2">
  <div class="bplo-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Recent Regulatory &amp; Station Activities</h2>
      <a class="bplo-card-link" href="<?= e(BASE_URL) ?>/bplo/activity-logs.php">View History &rarr;</a>
    </div>

    <?php if ($recentActivities === []): ?>
      <div class="bplo-empty-state">No recent activity records logged yet.</div>
    <?php else: ?>
      <div class="bplo-table-wrap">
        <table class="bplo-table">
          <thead>
            <tr>
              <th>Actor / Manager</th>
              <th>Action</th>
              <th>Timestamp</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($recentActivities as $act): ?>
              <?php
                $actorType = (string) ($act['actor_type'] ?? 'system');
                $actorLabel = 'System';
                if ($actorType === 'station' || $actorType === 'station_account') {
                    $mgr = trim((string) ($act['manager_name'] ?? ''));
                    $stName = trim((string) ($act['station_name'] ?? ''));
                    $actorLabel = $mgr !== '' ? $mgr : ('Station Account #' . (int) $act['actor_id']);
                    if ($stName !== '') {
                        $actorLabel .= ' (' . $stName . ')';
                    }
                } elseif ($actorType === 'bplo' || $actorType === 'bplo_user') {
                    $bploName = trim((string) ($act['bplo_name'] ?? ''));
                    $actorLabel = $bploName !== '' ? $bploName : ('BPLO #' . (int) $act['actor_id']);
                } elseif ($actorType === 'motorist') {
                    $actorLabel = 'Motorist #' . (int) $act['actor_id'];
                }
              ?>
              <tr>
                <td>
                  <strong><?= e($actorLabel) ?></strong>
                  <?php if (!empty($act['details'])): ?>
                    <div class="text-muted" style="font-size:0.78rem;"><?= e((string) $act['details']) ?></div>
                  <?php endif; ?>
                </td>
                <td><span class="bplo-badge badge-submitted"><?= e((string) $act['action']) ?></span></td>
                <td style="white-space:nowrap;">
                  <?= e(date('M j, Y g:i A', strtotime((string) $act['created_at']))) ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <div class="bplo-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Fuel Price Trends (Last <?= e((string) $periodConfig['trend_days']) ?> Days)</h2>
      <a class="bplo-card-link" href="<?= e(BASE_URL) ?>/bplo/analytics.php">Full Analytics &rarr;</a>
    </div>

    <div class="bplo-chart-box">
      <canvas id="bploPriceTrendChart" aria-label="Fuel price trends line chart"></canvas>
    </div>
    <div id="bploChartFallbackNote" class="bplo-chart-note" style="display:none;"></div>
  </div>
</section>

<!-- Next-Week Forecast Summary & Quick Links -->
<section class="bplo-grid-2">
  <div class="bplo-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Next-Week Price Outlook</h2>
      <a class="bplo-card-link" href="<?= e(BASE_URL) ?>/bplo/forecasting.php">Open Forecasting &rarr;</a>
    </div>

    <?php if ($forecastSummary === []): ?>
      <div class="bplo-empty-state">Insufficient price history to compute next-week outlook.</div>
    <?php else: ?>
      <div class="bplo-table-wrap">
        <table class="bplo-table">
          <thead>
            <tr>
              <th>Fuel Type</th>
              <th>Current Avg</th>
              <th>Projected Next Week</th>
              <th>Outlook</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($forecastSummary as $item): ?>
              <tr>
                <td><strong><?= e($item['name']) ?></strong></td>
                <td><?= e(formatPeso($item['current_avg'])) ?></td>
                <td><strong><?= e(formatPeso($item['projected'])) ?></strong></td>
                <td>
                  <span class="<?= e($item['trend_class']) ?>">
                    <?= e($item['direction']) ?>
                    (<?= e(sprintf('%+.2f', $item['delta'])) ?>)
                  </span>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p class="bplo-chart-note">
        Outlook is estimated from current city-wide average pump rates and recent posted price adjustments
        (direction threshold: &plusmn;<?= e(formatPeso(DIRECTION_THRESHOLD_DEFAULT)) ?>/L).
      </p>
    <?php endif; ?>
  </div>

  <div class="bplo-card" aria-label="Quick Portal Navigation">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Quick Administrative Actions</h2>
      <a class="bplo-card-link" href="<?= e(BASE_URL) ?>/bplo/reports.php">Monitoring Reports &rarr;</a>
    </div>

    <div class="bplo-quick-links">
      <a class="bplo-quick-link-card" href="<?= e(BASE_URL) ?>/bplo/station-accounts.php">
        <span class="bplo-quick-link-title">Station Accounts</span>
        <span class="bplo-quick-link-desc">Manage station credentials, onboarding &amp; resets</span>
      </a>

      <a class="bplo-quick-link-card" href="<?= e(BASE_URL) ?>/bplo/stations.php">
        <span class="bplo-quick-link-title">Station Records</span>
        <span class="bplo-quick-link-desc">Inspect Mati City station permits &amp; status</span>
      </a>

      <a class="bplo-quick-link-card" href="<?= e(BASE_URL) ?>/bplo/prices-current.php">
        <span class="bplo-quick-link-title">Price Monitoring</span>
        <span class="bplo-quick-link-desc">Audit current posted pump rates &amp; outdated listings</span>
      </a>

      <a class="bplo-quick-link-card" href="<?= e(BASE_URL) ?>/bplo/discrepancies.php">
        <span class="bplo-quick-link-title">Discrepancy Reports</span>
        <span class="bplo-quick-link-desc">Review motorist price flags &amp; issue clarifications</span>
      </a>
    </div>
  </div>
</section>

<?php require __DIR__ . '/_layout_bottom.php'; ?>
