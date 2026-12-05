<?php
/**
 * BPLO Portal — Module 7.2: Report Monitoring Dashboard
 * Owner: Developer 3 (Dave)
 *
 * Read-only monitoring of discrepancy reports received from the Public Motorist Portal.
 * BPLO reviews and case-manages each submission via discrepancies.php.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';

$bploUser = requireBplo();
$pdo = getDB();

$pageTitle = 'Report Monitoring';
$activeNav = 'report-monitor';

// ---------- Spec status mapping (schema ENUM values: pending, under_review, clarification_requested, verified, resolved, dismissed) ----------
$specStatuses = [
    'Submitted'      => 'pending',
    'Under Review'   => 'under_review',
    'Contacted Station' => 'clarification_requested',
    'Resolved'       => 'resolved',
    'Referred to DOE' => 'verified',
    'Closed'         => 'dismissed',
    'Dismissed'      => 'dismissed',
];
$schemaToSpec = [
    'pending'             => 'Submitted',
    'under_review'        => 'Under Review',
    'clarification_requested' => 'Contacted Station',
    'resolved'            => 'Resolved',
    'verified'            => 'Referred to DOE',
    'dismissed'           => 'Dismissed',
];

function rmSchemaToSpec(string $schemaStatus): string
{
    global $schemaToSpec;
    return $schemaToSpec[$schemaStatus] ?? $schemaStatus;
}

// ---------- KPI counts by status ----------
$statusCounts = [];
foreach ($specStatuses as $specName => $schemaStatus) {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM price_discrepancy_reports WHERE status = :status');
    $stmt->execute([':status' => $schemaStatus]);
    $statusCounts[$specName] = (int) $stmt->fetchColumn();
}

$totalReports = array_sum($statusCounts);

// ---------- Recent reports ----------
$recentStmt = $pdo->prepare(
    'SELECT r.id, r.reference_code, r.status, r.created_at,
            s.station_name, s.brand,
            m.full_name AS motorist_name,
            bu.full_name AS assigned_bplo_name
     FROM price_discrepancy_reports r
     LEFT JOIN gasoline_stations s ON s.id = r.station_id
     LEFT JOIN motorist_users m ON m.id = r.motorist_id
     LEFT JOIN bplo_users bu ON bu.id = r.assigned_bplo_user_id
     ORDER BY r.created_at DESC, r.id DESC
     LIMIT 10'
);
$recentStmt->execute();
$recentReports = $recentStmt->fetchAll();
foreach ($recentReports as &$r) {
    $r['status_spec'] = rmSchemaToSpec((string) $r['status']);
}
unset($r);

// ---------- Reports by station ----------
$stationStmt = $pdo->prepare(
    'SELECT s.station_name, s.brand, s.barangay,
            COUNT(r.id) AS report_count,
            SUM(CASE WHEN r.status = \'pending\' THEN 1 ELSE 0 END) AS pending_count
     FROM gasoline_stations s
     LEFT JOIN price_discrepancy_reports r ON r.station_id = s.id
     GROUP BY s.id, s.station_name, s.brand, s.barangay
     ORDER BY report_count DESC, s.station_name ASC
     LIMIT 10'
);
$stationStmt->execute();
$stationReports = $stationStmt->fetchAll();

// ---------- Reports over time (last 30 days) ----------
$trendStmt = $pdo->prepare(
    'SELECT DATE(created_at) AS report_date, COUNT(*) AS cnt
     FROM price_discrepancy_reports
     WHERE created_at >= DATE_SUB(CURRENT_DATE, INTERVAL 29 DAY)
     GROUP BY DATE(created_at)
     ORDER BY report_date ASC'
);
$trendStmt->execute();
$trendRows = $trendStmt->fetchAll();

$trendLabels = [];
$trendData = [];
foreach ($trendRows as $row) {
    $trendLabels[] = date('M j', strtotime($row['report_date']));
    $trendData[] = (int) $row['cnt'];
}

require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Report Monitoring</h2>
      <span class="text-muted" style="font-size:0.8rem;">
        Discrepancy reports originate from the Public Motorist Portal. BPLO receives and case-manages each submission via Discrepancy Reports.
      </span>
    </div>

    <!-- KPI Cards -->
    <div class="bplo-kpi-grid" style="margin-bottom:20px;">
      <div class="bplo-kpi-card">
        <div class="bplo-kpi-label">Total Reports</div>
        <div class="bplo-kpi-value"><?= e((string) $totalReports) ?></div>
        <div class="bplo-kpi-sub">Received from Public Motorist Portal</div>
      </div>
      <div class="bplo-kpi-card<?= $statusCounts['Submitted'] > 0 ? ' is-warning' : '' ?>">
        <div class="bplo-kpi-label">Submitted</div>
        <div class="bplo-kpi-value"><?= e((string) $statusCounts['Submitted']) ?></div>
        <div class="bplo-kpi-sub">Awaiting BPLO initial review</div>
      </div>
      <div class="bplo-kpi-card<?= $statusCounts['Under Review'] > 0 ? ' is-warning' : '' ?>">
        <div class="bplo-kpi-label">Under Review</div>
        <div class="bplo-kpi-value"><?= e((string) $statusCounts['Under Review']) ?></div>
        <div class="bplo-kpi-sub">Actively being investigated</div>
      </div>
      <div class="bplo-kpi-card<?= $statusCounts['Contacted Station'] > 0 ? ' is-warning' : '' ?>">
        <div class="bplo-kpi-label">Contacted Station</div>
        <div class="bplo-kpi-value"><?= e((string) $statusCounts['Contacted Station']) ?></div>
        <div class="bplo-kpi-sub">Station clarification prompt sent</div>
      </div>
      <div class="bplo-kpi-card<?= $statusCounts['Resolved'] > 0 ? ' is-success' : '' ?>">
        <div class="bplo-kpi-label">Resolved</div>
        <div class="bplo-kpi-value"><?= e((string) $statusCounts['Resolved']) ?></div>
        <div class="bplo-kpi-sub">Case closed with resolution</div>
      </div>
      <div class="bplo-kpi-card<?= $statusCounts['Referred to DOE'] > 0 ? ' is-warning' : '' ?>">
        <div class="bplo-kpi-label">Referred to DOE</div>
        <div class="bplo-kpi-value"><?= e((string) $statusCounts['Referred to DOE']) ?></div>
        <div class="bplo-kpi-sub">Referred to Department of Energy</div>
      </div>
      <div class="bplo-kpi-card<?= $statusCounts['Closed'] > 0 ? ' is-danger' : '' ?>">
        <div class="bplo-kpi-label">Closed</div>
        <div class="bplo-kpi-value"><?= e((string) $statusCounts['Closed']) ?></div>
        <div class="bplo-kpi-sub">Case closed without action</div>
      </div>
      <div class="bplo-kpi-card<?= $statusCounts['Dismissed'] > 0 ? ' is-danger' : '' ?>">
        <div class="bplo-kpi-label">Dismissed</div>
        <div class="bplo-kpi-value"><?= e((string) $statusCounts['Dismissed']) ?></div>
        <div class="bplo-kpi-sub">Case dismissed</div>
      </div>
    </div>

    <!-- Trend Chart -->
    <div class="bplo-card" style="margin-bottom:20px;">
      <div class="bplo-card-header">
        <h2 class="bplo-card-title">Reports Received (Last 30 Days)</h2>
      </div>
      <div class="bplo-card" style="padding:0; margin-bottom:0;">
        <div class="bplo-chart-box" style="height:280px;">
          <canvas id="reportTrendChart"></canvas>
        </div>
      </div>
    </div>

    <!-- Recent Reports -->
    <div class="bplo-card" style="margin-bottom:20px;">
      <div class="bplo-card-header">
        <h2 class="bplo-card-title">Recent Discrepancy Reports</h2>
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/discrepancies.php">View All Reports</a>
      </div>
      <?php if ($recentReports === []): ?>
        <div class="bplo-empty-state">No discrepancy reports received yet.</div>
      <?php else: ?>
        <div class="bplo-table-wrap" style="overflow-x: auto;">
          <table class="bplo-table table-compact">
            <thead>
              <tr>
                <th style="width:14%;">Reference</th>
                <th style="width:20%;">Station</th>
                <th style="width:18%;">Motorist</th>
                <th style="width:12%;">Status</th>
                <th style="width:14%;">Assigned BPLO</th>
                <th style="width:14%;">Received</th>
                <th style="width:12%;">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($recentReports as $r): ?>
                <tr>
                  <td><strong><?= e($r['reference_code']) ?></strong></td>
                  <td><?= e($r['station_name']) ?></td>
                  <td><?= e($r['motorist_name'] ?? '—') ?></td>
                  <td>
                    <span class="bplo-badge badge-under-review"><?= e($r['status_spec']) ?></span>
                  </td>
                  <td><?= e($r['assigned_bplo_name'] ?? 'Unassigned') ?></td>
                  <td><?= e(date('M j, Y g:i A', strtotime($r['created_at']))) ?></td>
                  <td>
                    <a class="btn btn-secondary" href="<?= e(BASE_URL . '/bplo/discrepancies.php?view=' . (int) $r['id']) ?>" style="font-size:0.75rem; padding:3px 8px;">View Dossier</a>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <!-- Reports by Station -->
    <div class="bplo-card">
      <div class="bplo-card-header">
        <h2 class="bplo-card-title">Reports by Station (Top 10)</h2>
      </div>
      <?php if ($stationReports === []): ?>
        <div class="bplo-empty-state">No station-level report data.</div>
      <?php else: ?>
        <div class="bplo-table-wrap" style="overflow-x: auto;">
          <table class="bplo-table table-compact">
            <thead>
              <tr>
                <th style="width:26%;">Station</th>
                <th style="width:14%;">Brand</th>
                <th style="width:20%;">Barangay</th>
                <th style="width:12%;">Total Reports</th>
                <th style="width:14%;">Pending</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($stationReports as $s): ?>
                <tr>
                  <td><strong><?= e($s['station_name']) ?></strong></td>
                  <td><?= e($s['brand']) ?></td>
                  <td><?= e($s['barangay']) ?></td>
                  <td><?= (int) $s['report_count'] ?></td>
                  <td><?= (int) $s['pending_count'] ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
  <script>
    (function () {
      var labels = <?= json_encode($trendLabels) ?>;
      var data = <?= json_encode($trendData) ?>;
      var ctx = document.getElementById('reportTrendChart');
      if (ctx && labels.length > 0) {
        new window.Chart(ctx.getContext('2d'), {
          type: 'bar',
          data: {
            labels: labels,
            datasets: [{
              label: 'Reports Received',
              data: data,
              backgroundColor: '#1B365D',
              borderWidth: 0,
              borderRadius: 4,
            }],
          },
          options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
              y: { beginAtZero: true, ticks: { stepSize: 1 }, grid: { color: '#e8edf3' } },
              x: { grid: { display: false } },
            },
          },
        });
      }
    })();
  </script>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
