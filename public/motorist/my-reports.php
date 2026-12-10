<?php
/**
 * Motorist Portal — My Discrepancy Reports & Public Transparency Log
 * Shows the logged-in motorist's submitted reports with evidence preview, status badges,
 * station response, and BPLO resolution notes, plus an anonymized citywide transparency log.
 * Scope: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once __DIR__ . '/_helpers.php';

$motorist = requireMotorist();
$pdo = getDB();

$view = ($_GET['view'] ?? 'mine') === 'public' ? 'public' : 'mine';
$allowedStatuses = ['pending', 'under_review', 'clarification_requested', 'verified', 'resolved', 'dismissed'];
$statusFilter = trim((string) ($_GET['status'] ?? ''));
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

// Fetch motorist's own summary counts
$countStmt = $pdo->prepare(
    'SELECT
        COUNT(*) AS total_count,
        SUM(CASE WHEN status IN (\'pending\', \'under_review\', \'clarification_requested\') THEN 1 ELSE 0 END) AS active_count,
        SUM(CASE WHEN status IN (\'verified\', \'resolved\') THEN 1 ELSE 0 END) AS resolved_count,
        SUM(CASE WHEN status = \'dismissed\' THEN 1 ELSE 0 END) AS dismissed_count
     FROM price_discrepancy_reports
     WHERE motorist_id = :motorist_id'
);
$countStmt->execute([':motorist_id' => (int) $motorist['id']]);
$summaryCounts = $countStmt->fetch() ?: [
    'total_count'     => 0,
    'active_count'    => 0,
    'resolved_count'  => 0,
    'dismissed_count' => 0,
];

// Query reports based on active view tab
$reports = [];
if ($view === 'mine') {
    $sql = '
        SELECT
            r.id,
            r.reference_code,
            r.station_id,
            gs.station_name,
            gs.brand,
            gs.barangay,
            ft.code AS fuel_code,
            ft.name AS fuel_name,
            r.reported_price,
            r.posted_price,
            r.description,
            r.evidence_path,
            r.status,
            r.bplo_notes,
            r.station_response,
            r.resolved_at,
            r.created_at
        FROM price_discrepancy_reports r
        INNER JOIN gasoline_stations gs ON gs.id = r.station_id
        INNER JOIN fuel_types ft ON ft.id = r.fuel_type_id
        WHERE r.motorist_id = :motorist_id
    ';
    $params = [':motorist_id' => (int) $motorist['id']];

    if ($statusFilter !== '') {
        $sql .= ' AND r.status = :status';
        $params[':status'] = $statusFilter;
    }

    $sql .= ' ORDER BY r.created_at DESC, r.id DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $reports = $stmt->fetchAll();
} else {
    // Anonymized citywide public transparency log (never selects or exposes motorist PII)
    $sql = '
        SELECT
            r.id,
            r.reference_code,
            r.station_id,
            gs.station_name,
            gs.brand,
            gs.barangay,
            ft.code AS fuel_code,
            ft.name AS fuel_name,
            r.reported_price,
            r.posted_price,
            r.status,
            r.bplo_notes,
            r.station_response,
            r.resolved_at,
            r.created_at
        FROM price_discrepancy_reports r
        INNER JOIN gasoline_stations gs ON gs.id = r.station_id AND gs.is_active = 1
        INNER JOIN fuel_types ft ON ft.id = r.fuel_type_id
        WHERE 1 = 1
    ';
    $params = [];

    if ($statusFilter !== '') {
        $sql .= ' AND r.status = :status';
        $params[':status'] = $statusFilter;
    }

    $sql .= ' ORDER BY r.created_at DESC, r.id DESC LIMIT 50';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $reports = $stmt->fetchAll();
}

renderMotoristHeader('My Discrepancy Reports', 'my-reports');
?>
  <main class="container">
    <?php renderMotoristFlash(); ?>

    <section class="public-hero hero-compact">
      <div class="hero-content">
        <div>
          <span class="hero-eyebrow">Discrepancy Tracker &amp; Transparency</span>
          <h1>My Discrepancy Reports</h1>
          <p>
            Track BPLO inspection progress, station responses, and Mati City's anonymized public discrepancy log.
          </p>
        </div>
        <div class="hero-actions">
          <a href="<?= e(BASE_URL) ?>/motorist/report-submit.php" class="btn btn-hero-accent">+ Submit New Report</a>
        </div>
      </div>
    </section>

    <!-- Summary KPI Cards -->
    <section class="estimator-summary-grid" style="grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));">
      <div class="card summary-kpi">
        <span class="kpi-label">My Total Reports</span>
        <strong class="kpi-value"><?= e((string) ((int) $summaryCounts['total_count'])) ?></strong>
      </div>
      <div class="card summary-kpi">
        <span class="kpi-label">In Progress</span>
        <strong class="kpi-value"><?= e((string) ((int) $summaryCounts['active_count'])) ?></strong>
      </div>
      <div class="card summary-kpi">
        <span class="kpi-label">Verified / Resolved</span>
        <strong class="kpi-value"><?= e((string) ((int) $summaryCounts['resolved_count'])) ?></strong>
      </div>
      <div class="card summary-kpi">
        <span class="kpi-label">Dismissed</span>
        <strong class="kpi-value"><?= e((string) ((int) $summaryCounts['dismissed_count'])) ?></strong>
      </div>
    </section>

    <!-- View Tabs & Status Filter -->
    <section class="card">
      <div class="reports-toolbar">
        <div class="view-tabs" role="tablist">
          <a
            href="<?= e(BASE_URL) ?>/motorist/my-reports.php?view=mine<?= $statusFilter !== '' ? '&status=' . e(rawurlencode($statusFilter)) : '' ?>"
            class="view-tab-link <?= $view === 'mine' ? 'is-active' : '' ?>"
          >
            My Submitted Reports (<?= e((string) ((int) $summaryCounts['total_count'])) ?>)
          </a>
          <a
            href="<?= e(BASE_URL) ?>/motorist/my-reports.php?view=public<?= $statusFilter !== '' ? '&status=' . e(rawurlencode($statusFilter)) : '' ?>"
            class="view-tab-link <?= $view === 'public' ? 'is-active' : '' ?>"
          >
            Citywide Transparency Log
          </a>
        </div>

        <form method="GET" action="<?= e(BASE_URL) ?>/motorist/my-reports.php" class="inline-filter-form">
          <input type="hidden" name="view" value="<?= e($view) ?>">
          <label for="statusFilter" class="sr-only">Filter by status</label>
          <select id="statusFilter" name="status" class="form-control" onchange="this.form.submit()">
            <option value="">All Statuses</option>
            <?php foreach ($allowedStatuses as $stOpt): ?>
              <?php $meta = reportStatusMeta($stOpt); ?>
              <option value="<?= e($stOpt) ?>" <?= $statusFilter === $stOpt ? 'selected' : '' ?>>
                <?= e($meta['label']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </form>
      </div>

      <?php if ($view === 'public'): ?>
        <p class="text-muted" style="margin-bottom:16px;">
          Citywide log of recent discrepancy submissions across Mati City stations. Reporter identities are kept strictly confidential.
        </p>
      <?php endif; ?>

      <?php if (empty($reports)): ?>
        <div class="empty-state">
          <h3><?= $view === 'mine' ? 'No discrepancy reports found' : 'No matching public log entries' ?></h3>
          <p class="text-muted">
            <?= $view === 'mine'
                ? 'You have not filed any reports matching this filter yet.'
                : 'Try selecting All Statuses to view recent citywide discrepancy activity.' ?>
          </p>
          <?php if ($view === 'mine'): ?>
            <a href="<?= e(BASE_URL) ?>/motorist/report-submit.php" class="btn btn-primary">File a Price Discrepancy Report</a>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="reports-list">
          <?php foreach ($reports as $rep): ?>
            <?php
              $stMeta = reportStatusMeta((string) $rep['status']);
              $reported = (float) $rep['reported_price'];
              $posted = (float) $rep['posted_price'];
              $variance = $reported - $posted;
              $hasEvidence = false;
              if ($view === 'mine' && !empty($rep['evidence_path'])) {
                  $cleanPath = ltrim(str_replace(['\\', '..'], ['/', ''], (string) $rep['evidence_path']), '/');
                  $fullPath = STORAGE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanPath);
                  $hasEvidence = is_file($fullPath);
              }
            ?>
            <article class="report-item-card">
              <div class="report-item-header">
                <div>
                  <div class="report-ref-row">
                    <span class="ref-code"><?= e($rep['reference_code']) ?></span>
                    <span class="badge <?= e($stMeta['class']) ?>"><?= e($stMeta['label']) ?></span>
                    <span class="fuel-code-pill"><?= e($rep['fuel_code']) ?></span>
                  </div>
                  <h3 class="report-station-title">
                    <a href="<?= e(BASE_URL) ?>/motorist/station-details.php?id=<?= e((string) $rep['station_id']) ?>">
                      <?= e($rep['station_name']) ?>
                    </a>
                    <span class="text-muted">&bull; <?= e($rep['brand']) ?> (Brgy. <?= e($rep['barangay']) ?>)</span>
                  </h3>
                </div>

                <div class="report-dates">
                  <div>Submitted <?= e(date('M j, Y g:i A', strtotime((string) $rep['created_at']))) ?></div>
                  <?php if (!empty($rep['resolved_at'])): ?>
                    <div class="text-muted">Resolved <?= e(date('M j, Y g:i A', strtotime((string) $rep['resolved_at']))) ?></div>
                  <?php endif; ?>
                </div>
              </div>

              <div class="report-price-compare">
                <div class="price-box">
                  <span class="price-box-label">Posted Online</span>
                  <strong><?= e(formatPeso($posted)) ?>/L</strong>
                </div>
                <div class="price-box">
                  <span class="price-box-label">Reported Pump Price</span>
                  <strong><?= e(formatPeso($reported)) ?>/L</strong>
                </div>
                <div class="price-box">
                  <span class="price-box-label">Variance</span>
                  <strong class="<?= $variance > 0.004 ? 'delta-up' : ($variance < -0.004 ? 'delta-down' : 'delta-flat') ?>">
                    <?= $variance >= 0 ? '+' : '-' ?><?= e(formatPeso(abs($variance))) ?>/L
                  </strong>
                </div>
              </div>

              <?php if ($view === 'mine' && !empty($rep['description'])): ?>
                <div class="report-body-block">
                  <strong>Your Observation:</strong>
                  <p><?= e($rep['description']) ?></p>
                </div>
              <?php endif; ?>

              <?php if ($hasEvidence): ?>
                <div class="report-evidence-block">
                  <strong>Uploaded Photo Proof:</strong>
                  <div class="evidence-thumb-wrap">
                    <a
                      href="<?= e(BASE_URL) ?>/motorist/media.php?type=evidence&report_id=<?= e((string) $rep['id']) ?>"
                      target="_blank"
                      rel="noopener noreferrer"
                    >
                      <img
                        src="<?= e(BASE_URL) ?>/motorist/media.php?type=evidence&report_id=<?= e((string) $rep['id']) ?>"
                        alt="Evidence photo for <?= e($rep['reference_code']) ?>"
                        class="evidence-thumb"
                      >
                    </a>
                  </div>
                </div>
              <?php endif; ?>

              <?php if (!empty($rep['station_response']) || !empty($rep['bplo_notes'])): ?>
                <div class="report-responses-grid">
                  <?php if (!empty($rep['station_response'])): ?>
                    <div class="response-callout response-station">
                      <strong>Station Response</strong>
                      <p><?= e($rep['station_response']) ?></p>
                    </div>
                  <?php endif; ?>
                  <?php if (!empty($rep['bplo_notes'])): ?>
                    <div class="response-callout response-bplo">
                      <strong>BPLO Official Notes</strong>
                      <p><?= e($rep['bplo_notes']) ?></p>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </main>

<?php renderMotoristFooter(); ?>
