<?php
/**
 * Gasoline Station Portal — Station Analytics Dashboard
 * Builds read-only analytics from the station's existing price and report records.
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once __DIR__ . '/_layout.php';

$station = requireStation();
$stationId = (int) $station['station_id'];
$pdo = getDB();

function stationAnalyticsRenderTrend(array $points, string $title): string
{
    $validPoints = [];
    foreach ($points as $point) {
        if ($point['price'] !== null) {
            $validPoints[] = [
                'date' => (string) $point['date'],
                'label' => (string) ($point['label'] ?? date('M j', strtotime((string) $point['date']))),
                'price' => (float) $point['price'],
                'index' => (int) $point['index'],
            ];
        }
    }

    if ($validPoints === []) {
        return '<div class="analytics-chart-empty">No price data for this period.</div>';
    }

    $width = 720;
    $height = 210;
    $left = 62;
    $right = 14;
    $top = 16;
    $bottom = 30;
    $chartWidth = $width - $left - $right;
    $chartHeight = $height - $top - $bottom;
    $prices = array_column($validPoints, 'price');
    $minimum = min($prices);
    $maximum = max($prices);
    $range = max($maximum - $minimum, 0.1);
    $minimum -= $range * 0.12;
    $maximum += $range * 0.12;
    $firstIndex = (int) $points[0]['index'];
    $lastIndex = (int) $points[count($points) - 1]['index'];
    $denominator = max($lastIndex - $firstIndex, 1);
    $coordinates = [];

    foreach ($validPoints as $point) {
        $x = $left + (($point['index'] - $firstIndex) / $denominator) * $chartWidth;
        $y = $top + (($maximum - $point['price']) / ($maximum - $minimum)) * $chartHeight;
        $coordinates[] = [
            'x' => $x,
            'y' => $y,
            'date' => $point['date'],
            'label' => $point['label'],
            'price' => $point['price'],
        ];
    }

    $svg = '<svg class="analytics-chart" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . e($title) . '">';
    $svg .= '<title>' . e($title) . '</title>';
    for ($line = 0; $line <= 2; $line++) {
        $y = $top + ($chartHeight * $line / 2);
        $value = $maximum - (($maximum - $minimum) * $line / 2);
        $svg .= '<line class="analytics-chart-gridline" x1="' . $left . '" y1="' . number_format($y, 2, '.', '') . '" x2="' . ($width - $right) . '" y2="' . number_format($y, 2, '.', '') . '"></line>';
        $svg .= '<text class="analytics-chart-axis-label" x="' . ($left - 8) . '" y="' . number_format($y + 4, 2, '.', '') . '" text-anchor="end">' . e(number_format($value, 2)) . '</text>';
    }

    foreach ($points as $point) {
        $x = $left + (((int) $point['index'] - $firstIndex) / $denominator) * $chartWidth;
        $label = (string) ($point['label'] ?? date('M j', strtotime((string) $point['date'])));
        $svg .= '<text class="analytics-chart-axis-label" x="' . number_format($x, 2, '.', '') . '" y="' . ($height - 8) . '" text-anchor="middle">' . e($label) . '</text>';
    }

    if (count($coordinates) > 1) {
        $polylinePoints = [];
        foreach ($coordinates as $coordinate) {
            $polylinePoints[] = number_format($coordinate['x'], 2, '.', '') . ',' . number_format($coordinate['y'], 2, '.', '');
        }
        $svg .= '<polyline class="analytics-chart-line" points="' . e(implode(' ', $polylinePoints)) . '"></polyline>';
    }

    foreach ($coordinates as $coordinate) {
        $svg .= '<circle class="analytics-chart-point" cx="' . number_format($coordinate['x'], 2, '.', '') . '" cy="' . number_format($coordinate['y'], 2, '.', '') . '" r="3.5"><title>' . e($coordinate['label']) . ': ' . e(formatPeso($coordinate['price'])) . '</title></circle>';
    }

    return $svg . '</svg>';
}

function stationAnalyticsWeekLabel(string $startDate, string $endDate): string
{
    $start = new DateTimeImmutable($startDate);
    $end = new DateTimeImmutable($endDate);
    if ($start->format('Y-m') === $end->format('Y-m')) {
        return $start->format('M j') . '-' . $end->format('j');
    }

    return $start->format('M j') . '-' . $end->format('M j');
}

$today = new DateTimeImmutable('today');
$trendStart = $today->modify('-29 days');
$trendEndExclusive = $today->modify('+1 day');
$endDate = $trendEndExclusive->format('Y-m-d');
$start30 = $today->modify('-29 days')->format('Y-m-d 00:00:00');

$offeredStmt = $pdo->prepare(
    'SELECT ft.id AS fuel_type_id, ft.name, ft.code, ft.sort_order
     FROM station_fuel_types sft
     INNER JOIN fuel_types ft ON ft.id = sft.fuel_type_id
     WHERE sft.station_id = :station_id
       AND sft.is_offered = 1
       AND ft.is_active = 1
     ORDER BY ft.sort_order ASC, ft.name ASC'
);
$offeredStmt->execute([':station_id' => $stationId]);
$offeredFuels = $offeredStmt->fetchAll();

$trendDates = [];
for ($day = $trendStart; $day < $trendEndExclusive; $day = $day->modify('+1 day')) {
    $trendDates[] = $day->format('Y-m-d');
}

$trendByFuel = [];
$baselineStmt = $pdo->prepare(
    'SELECT price
     FROM fuel_prices
     WHERE station_id = :station_id
       AND fuel_type_id = :fuel_type_id
       AND created_at < :start_date
     ORDER BY created_at DESC, id DESC
     LIMIT 1'
);
$trendEventsStmt = $pdo->prepare(
    'SELECT fuel_type_id, price, created_at
     FROM fuel_prices
     WHERE station_id = :station_id
       AND created_at >= :start_date
       AND created_at < :end_date
     ORDER BY created_at ASC, id ASC'
);
$trendEventsStmt->execute([
    ':station_id' => $stationId,
    ':start_date' => $start30,
    ':end_date' => $endDate . ' 00:00:00',
]);
$changesByFuelAndDate = [];
foreach ($trendEventsStmt->fetchAll() as $event) {
    $fuelId = (int) $event['fuel_type_id'];
    $date = date('Y-m-d', strtotime((string) $event['created_at']));
    $changesByFuelAndDate[$fuelId][$date] = (float) $event['price'];
}

foreach ($offeredFuels as $fuel) {
    $fuelId = (int) $fuel['fuel_type_id'];
    $baselineStmt->execute([
        ':station_id' => $stationId,
        ':fuel_type_id' => $fuelId,
        ':start_date' => $start30,
    ]);
    $activePrice = $baselineStmt->fetchColumn();
    $activePrice = $activePrice === false ? null : (float) $activePrice;
    $series = [];

    foreach ($trendDates as $index => $date) {
        if (isset($changesByFuelAndDate[$fuelId][$date])) {
            $activePrice = $changesByFuelAndDate[$fuelId][$date];
        }
        $series[] = [
            'date' => $date,
            'price' => $activePrice,
            'index' => $index,
        ];
    }
    $trendByFuel[$fuelId] = $series;
}

$changesStmt = $pdo->prepare(
    'SELECT
        COUNT(*) AS updates,
        SUM(CASE WHEN price_change > 0 THEN 1 ELSE 0 END) AS increases,
        SUM(CASE WHEN price_change < 0 THEN 1 ELSE 0 END) AS decreases,
        SUM(CASE WHEN price_change > 0 THEN price_change ELSE 0 END) AS increase_amount,
        SUM(CASE WHEN price_change < 0 THEN price_change ELSE 0 END) AS decrease_amount
     FROM fuel_prices
     WHERE station_id = :station_id
       AND created_at >= :start_date
       AND created_at < :end_date'
);
$changesStmt->execute([
    ':station_id' => $stationId,
    ':start_date' => $start30,
    ':end_date' => $endDate . ' 00:00:00',
]);
$priceChanges = $changesStmt->fetch() ?: [];

$submissionStmt = $pdo->prepare(
    'SELECT
        COUNT(*) AS price_records,
        COUNT(DISTINCT DATE(created_at)) AS updated_days,
        MAX(created_at) AS latest_submission
     FROM fuel_prices
     WHERE station_id = :station_id
       AND created_at >= :start_date
       AND created_at < :end_date'
);
$submissionStmt->execute([
    ':station_id' => $stationId,
    ':start_date' => $start30,
    ':end_date' => $endDate . ' 00:00:00',
]);
$submissionStats = $submissionStmt->fetch() ?: [];

$coverageStmt = $pdo->prepare(
    'SELECT COUNT(*)
     FROM station_fuel_types sft
     INNER JOIN fuel_types ft ON ft.id = sft.fuel_type_id AND ft.is_active = 1
     WHERE sft.station_id = :station_id
       AND sft.is_offered = 1'
);
$coverageStmt->execute([':station_id' => $stationId]);
$offeredCount = (int) $coverageStmt->fetchColumn();
$currentCoverageStmt = $pdo->prepare(
    'SELECT COUNT(DISTINCT sft.fuel_type_id)
     FROM station_fuel_types sft
     INNER JOIN fuel_types ft ON ft.id = sft.fuel_type_id AND ft.is_active = 1
     INNER JOIN fuel_prices fp
       ON fp.station_id = sft.station_id
      AND fp.fuel_type_id = sft.fuel_type_id
      AND fp.is_current = 1
     WHERE sft.station_id = :station_id
       AND sft.is_offered = 1'
);
$currentCoverageStmt->execute([':station_id' => $stationId]);
$currentCoverage = (int) $currentCoverageStmt->fetchColumn();

$discrepancyStmt = $pdo->prepare(
    'SELECT
        status,
        COUNT(*) AS total,
        SUM(CASE WHEN created_at >= :start_date THEN 1 ELSE 0 END) AS recent
     FROM price_discrepancy_reports
     WHERE station_id = :station_id
     GROUP BY status'
);
$discrepancyStmt->execute([
    ':start_date' => $start30,
    ':station_id' => $stationId,
]);
$discrepancyStatuses = [];
$discrepancyTotal = 0;
$discrepancyRecent = 0;
$openDiscrepancies = 0;
foreach ($discrepancyStmt->fetchAll() as $row) {
    $status = (string) $row['status'];
    $total = (int) $row['total'];
    $recent = (int) $row['recent'];
    $discrepancyStatuses[$status] = ['total' => $total, 'recent' => $recent];
    $discrepancyTotal += $total;
    $discrepancyRecent += $recent;
    if (in_array($status, ['pending', 'under_review', 'clarification_requested'], true)) {
        $openDiscrepancies += $total;
    }
}

$comparisonStmt = $pdo->prepare(
    'SELECT fp.station_id, fp.fuel_type_id, fp.price
     FROM fuel_prices fp
     INNER JOIN (
         SELECT station_id, fuel_type_id, MAX(id) AS latest_id
         FROM fuel_prices
         WHERE is_current = 1
         GROUP BY station_id, fuel_type_id
     ) latest ON latest.latest_id = fp.id
     INNER JOIN gasoline_stations gs ON gs.id = fp.station_id AND gs.is_active = 1
     INNER JOIN station_fuel_types sft
       ON sft.station_id = fp.station_id
      AND sft.fuel_type_id = fp.fuel_type_id
      AND sft.is_offered = 1
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id AND ft.is_active = 1'
);
$comparisonStmt->execute();
$comparisonByFuel = [];
$stationCurrentPrice = [];
foreach ($comparisonStmt->fetchAll() as $row) {
    $fuelId = (int) $row['fuel_type_id'];
    $registeredStationId = (int) $row['station_id'];
    $price = (float) $row['price'];
    $comparisonByFuel[$fuelId][] = [
        'station_id' => $registeredStationId,
        'price' => $price,
    ];
    if ($registeredStationId === $stationId) {
        $stationCurrentPrice[$fuelId] = $price;
    }
}

$discrepancyLabels = [
    'pending' => 'Pending',
    'under_review' => 'Under Review',
    'clarification_requested' => 'Clarification Requested',
    'verified' => 'Verified',
    'resolved' => 'Resolved',
    'dismissed' => 'Dismissed',
];
$flash = getFlash();
$unreadCount = stationUnreadCount($pdo, $stationId);

renderStationShellStart($station, 'Station Analytics', 'analytics', 'INSIGHTS', $unreadCount);
?>

<div class="page-header">
  <div class="page-eyebrow">STATION / ANALYTICS</div>
  <h1 class="page-title">Station Analytics</h1>
  <p class="page-subtitle">
    Price trends use price records’ submission timestamps and show the last published price for each day. Consumer reports are read-only.
  </p>
</div>

<?php if ($flash !== null): ?>
  <div class="alert alert-<?= e($flash['type'] === 'danger' ? 'danger' : ($flash['type'] === 'warning' ? 'warning' : 'success')) ?>">
    <?= e($flash['message']) ?>
  </div>
<?php endif; ?>

<section class="analytics-metric-grid" aria-label="Station performance summary">
  <article class="analytics-metric-card">
    <span class="analytics-metric-label">Price Records · 30 Days</span>
    <strong class="analytics-metric-value"><?= e((string) (int) ($submissionStats['price_records'] ?? 0)) ?></strong>
    <span class="analytics-metric-detail"><?= e((string) (int) ($submissionStats['updated_days'] ?? 0)) ?> day(s) with price updates</span>
  </article>
  <article class="analytics-metric-card">
    <span class="analytics-metric-label">Current Price Coverage</span>
    <strong class="analytics-metric-value"><?= e((string) $currentCoverage) ?><span class="analytics-metric-unit"> / <?= e((string) $offeredCount) ?></span></strong>
    <span class="analytics-metric-detail">offered fuel types with a current price</span>
  </article>
  <article class="analytics-metric-card">
    <span class="analytics-metric-label">Price Increases · 30 Days</span>
    <strong class="analytics-metric-value"><?= e((string) (int) ($priceChanges['increases'] ?? 0)) ?></strong>
    <span class="analytics-metric-detail">total increase <?= e(formatPeso($priceChanges['increase_amount'] ?? 0)) ?>/L</span>
  </article>
  <article class="analytics-metric-card">
    <span class="analytics-metric-label">Price Decreases · 30 Days</span>
    <strong class="analytics-metric-value"><?= e((string) (int) ($priceChanges['decreases'] ?? 0)) ?></strong>
    <span class="analytics-metric-detail">total decrease <?= e(formatPeso(abs((float) ($priceChanges['decrease_amount'] ?? 0)))) ?>/L</span>
  </article>
  <article class="analytics-metric-card">
    <span class="analytics-metric-label">Consumer Reports · 30 Days</span>
    <strong class="analytics-metric-value"><?= e((string) $discrepancyRecent) ?></strong>
    <span class="analytics-metric-detail"><?= e((string) $openDiscrepancies) ?> open · <?= e((string) $discrepancyTotal) ?> all time</span>
  </article>
</section>

<section class="dash-card" aria-labelledby="trends-heading">
  <div class="dash-card-header">
    <div>
      <h2 class="dash-card-title" id="trends-heading">Fuel Price Trends</h2>
      <span class="text-muted" style="font-size: 0.82rem;">The 7-day chart shows daily closing prices; the 30-day chart shows weekly closing prices.</span>
    </div>
    <a class="dash-card-link" href="<?= e(BASE_URL) ?>/station/history.php">View Full Price History &rarr;</a>
  </div>

  <?php if (empty($offeredFuels)): ?>
    <div class="empty-state">No active fuel types are currently offered. Add fuel types to start tracking price trends.</div>
  <?php else: ?>
    <div class="analytics-trend-grid">
      <?php foreach ($offeredFuels as $fuel): ?>
        <?php
          $fuelId = (int) $fuel['fuel_type_id'];
          $series = $trendByFuel[$fuelId] ?? [];
          $sevenDayPoints = array_slice($series, -7);
          foreach ($sevenDayPoints as &$point) {
              $point['label'] = date('D j', strtotime($point['date']));
          }
          unset($point);

          $weekGroups = [];
          foreach ($series as $point) {
              $pointDate = new DateTimeImmutable($point['date']);
              $weekStartDay = intdiv((int) $pointDate->format('j') - 1, 7) * 7 + 1;
              $weekEndDay = min($weekStartDay + 6, (int) $pointDate->format('t'));
              $weekStart = $pointDate->setDate((int) $pointDate->format('Y'), (int) $pointDate->format('n'), $weekStartDay);
              $weekEnd = $pointDate->setDate((int) $pointDate->format('Y'), (int) $pointDate->format('n'), $weekEndDay);
              $weekKey = $weekStart->format('Y-m-d');
              if (!isset($weekGroups[$weekKey])) {
                  $visibleWeekStart = $weekStart < $trendStart ? $trendStart : $weekStart;
                  $visibleWeekEnd = $weekEnd > $today ? $today : $weekEnd;
                  $weekGroups[$weekKey] = [
                      'start' => $visibleWeekStart->format('Y-m-d'),
                      'end' => $visibleWeekEnd->format('Y-m-d'),
                      'points' => [],
                  ];
              }
              $weekGroups[$weekKey]['points'][] = $point;
          }

          $weeklyPoints = [];
          foreach ($weekGroups as $weekGroup) {
              $closingPoint = $weekGroup['points'][count($weekGroup['points']) - 1];
              $weeklyPoints[] = [
                  'date' => $closingPoint['date'],
                  'label' => stationAnalyticsWeekLabel($weekGroup['start'], $weekGroup['end']),
                  'price' => $closingPoint['price'],
                  'index' => count($weeklyPoints),
              ];
          }
        ?>
        <article class="analytics-trend-card">
          <div class="analytics-trend-heading">
            <div>
              <h3><?= e($fuel['name']) ?></h3>
              <span class="fuel-code"><?= e($fuel['code']) ?></span>
            </div>
            <?php if (isset($stationCurrentPrice[$fuelId])): ?>
              <strong><?= e(formatPeso($stationCurrentPrice[$fuelId])) ?>/L</strong>
            <?php else: ?>
              <span class="text-muted">No current price</span>
            <?php endif; ?>
          </div>
          <div class="analytics-period-charts">
            <div>
              <h4>7-Day Trend</h4>
              <?= stationAnalyticsRenderTrend($sevenDayPoints, $fuel['name'] . ' 7-day fuel price trend') ?>
            </div>
            <div>
              <h4>30-Day Trend</h4>
              <?= stationAnalyticsRenderTrend($weeklyPoints, $fuel['name'] . ' 30-day fuel price trend') ?>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<div class="analytics-lower-grid">
  <section class="dash-card" aria-labelledby="comparison-heading">
    <div class="dash-card-header">
      <div>
        <h2 class="dash-card-title" id="comparison-heading">Current Price Comparison</h2>
        <span class="text-muted" style="font-size: 0.82rem;">Compared with active registered stations offering the same fuel type.</span>
      </div>
    </div>
    <?php if (empty($offeredFuels)): ?>
      <div class="empty-state">No offered fuel types are available for comparison.</div>
    <?php else: ?>
      <div class="activity-table-wrap">
        <table class="table activity-table analytics-table">
          <thead>
            <tr>
              <th>Fuel Type</th>
              <th>Your Price</th>
              <th>Station Average</th>
              <th>Difference</th>
              <th>Stations</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($offeredFuels as $fuel): ?>
              <?php
                $fuelId = (int) $fuel['fuel_type_id'];
                $comparisonRows = $comparisonByFuel[$fuelId] ?? [];
                $prices = array_column($comparisonRows, 'price');
                $average = $prices !== [] ? array_sum($prices) / count($prices) : null;
                $ownPrice = $stationCurrentPrice[$fuelId] ?? null;
                $difference = $ownPrice !== null && $average !== null ? $ownPrice - $average : null;
                $rank = null;
                if ($ownPrice !== null) {
                    $rank = 1;
                    foreach ($prices as $comparisonPrice) {
                        if ($comparisonPrice < $ownPrice) {
                            $rank++;
                        }
                    }
                }
              ?>
              <tr>
                <td><strong><?= e($fuel['name']) ?></strong> <span class="fuel-code"><?= e($fuel['code']) ?></span></td>
                <td><?= $ownPrice === null ? '<span class="text-muted">Not posted</span>' : '<strong>' . e(formatPeso($ownPrice)) . '/L</strong>' ?></td>
                <td><?= $average === null ? '—' : e(formatPeso($average)) . '/L' ?></td>
                <td>
                  <?php if ($difference === null): ?>
                    —
                  <?php else: ?>
                    <span class="<?= $difference > 0.005 ? 'price-delta-up' : ($difference < -0.005 ? 'price-delta-down' : 'history-change-neutral') ?>">
                      <?= $difference > 0.005 ? '+' : '' ?><?= e(formatPeso($difference)) ?>/L
                    </span>
                  <?php endif; ?>
                </td>
                <td>
                  <?= e((string) count($comparisonRows)) ?>
                  <?php if ($rank !== null && $comparisonRows !== []): ?>
                    <div class="activity-action-detail">Rank #<?= e((string) $rank) ?> by price</div>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <section class="dash-card" aria-labelledby="discrepancy-heading">
    <div class="dash-card-header">
      <div>
        <h2 class="dash-card-title" id="discrepancy-heading">Consumer Discrepancy Reports</h2>
        <span class="text-muted" style="font-size: 0.82rem;">Read-only summary of reports submitted for your station.</span>
      </div>
    </div>
    <?php if ($discrepancyStatuses === []): ?>
      <div class="empty-state">No consumer discrepancy reports have been filed for this station.</div>
    <?php else: ?>
      <div class="analytics-report-summary">
        <div class="analytics-report-summary-item">
          <span>Total reports</span>
          <strong><?= e((string) $discrepancyTotal) ?></strong>
        </div>
        <div class="analytics-report-summary-item">
          <span>Last 30 days</span>
          <strong><?= e((string) $discrepancyRecent) ?></strong>
        </div>
        <div class="analytics-report-summary-item">
          <span>Open reports</span>
          <strong><?= e((string) $openDiscrepancies) ?></strong>
        </div>
      </div>
      <div class="activity-table-wrap">
        <table class="table activity-table analytics-table">
          <thead>
            <tr>
              <th>Status</th>
              <th>All Time</th>
              <th>Last 30 Days</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($discrepancyLabels as $status => $label): ?>
              <?php $counts = $discrepancyStatuses[$status] ?? ['total' => 0, 'recent' => 0]; ?>
              <tr>
                <td><?= e($label) ?></td>
                <td><?= e((string) $counts['total']) ?></td>
                <td><?= e((string) $counts['recent']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <a class="dash-card-link analytics-report-link" href="<?= e(BASE_URL) ?>/station/inbox.php">Open Station Inbox &rarr;</a>
    <?php endif; ?>
  </section>
</div>

<?php renderStationShellEnd(); ?>
