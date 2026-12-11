<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/discrepancy_status.php';
require_once __DIR__ . '/_helpers.php';

$motorist = requireMotorist();
$pdo = getDB();
ensureDiscrepancySchema($pdo);

$allowedStatuses = canonicalDiscrepancyStatuses();
$rawStatusFilter = trim((string) ($_GET['status'] ?? ''));
$statusFilter = $rawStatusFilter !== '' ? normalizeDiscrepancyStatus($rawStatusFilter) : '';
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

$countStmt = $pdo->prepare(
    'SELECT
        COUNT(*) AS total_count,
        SUM(CASE WHEN status IN (\'Submitted\', \'Under Review\', \'Contacted Station\') THEN 1 ELSE 0 END) AS active_count,
        SUM(CASE WHEN status IN (\'Resolved\', \'Referred to DOE\') THEN 1 ELSE 0 END) AS resolved_count,
        SUM(CASE WHEN status = \'Dismissed\' THEN 1 ELSE 0 END) AS dismissed_count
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
        r.closure_reason,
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

renderMotoristHeader('My Discrepancy Reports', 'my-reports');
?>
  <main class="container">
    <?php renderMotoristFlash(); ?>

    <section class="public-hero hero-compact">
      <div class="hero-content">
        <div>
          <span class="hero-eyebrow">Discrepancy Tracker</span>
          <h1>My Discrepancy Reports</h1>
          <p>
            Track BPLO inspection progress, station responses, and official resolution notes for your submitted reports.
          </p>
        </div>
        <div class="hero-actions">
          <a href="<?= e(BASE_URL) ?>/motorist/report-submit.php" class="btn btn-hero-accent">+ Submit New Report</a>
        </div>
      </div>
    </section>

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
        <span class="kpi-label">Resolved / Referred to DOE</span>
        <strong class="kpi-value"><?= e((string) ((int) $summaryCounts['resolved_count'])) ?></strong>
      </div>
      <div class="card summary-kpi">
        <span class="kpi-label">Dismissed</span>
        <strong class="kpi-value"><?= e((string) ((int) $summaryCounts['dismissed_count'])) ?></strong>
      </div>
    </section>

    <section class="card">
      <div class="reports-toolbar">
        <div>
          <h2 class="card-title" style="margin: 0;">
            Submitted Reports (<?= e((string) count($reports)) ?>)
          </h2>
        </div>

        <form method="GET" action="<?= e(BASE_URL) ?>/motorist/my-reports.php" class="inline-filter-form">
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

      <?php if (empty($reports)): ?>
        <div class="empty-state">
          <h3>No discrepancy reports found</h3>
          <p class="text-muted">You have not filed any reports matching this filter yet.</p>
          <a href="<?= e(BASE_URL) ?>/motorist/report-submit.php" class="btn btn-primary">File a Price Discrepancy Report</a>
        </div>
      <?php else: ?>
        <div class="reports-list">
          <?php foreach ($reports as $rep): ?>
            <?php
              $canonicalStatus = normalizeDiscrepancyStatus((string) $rep['status']);
              $stMeta = reportStatusMeta($canonicalStatus);
              $reported = (float) $rep['reported_price'];
              $posted = (float) $rep['posted_price'];
              $variance = $reported - $posted;
              $hasEvidence = false;
              if (!empty($rep['evidence_path'])) {
                  $cleanPath = ltrim(str_replace(['\\', '..'], ['/', ''], (string) $rep['evidence_path']), '/');
                  $fullPath = STORAGE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanPath);
                  $hasEvidence = is_file($fullPath);
              }
              $closureReason = trim((string) ($rep['closure_reason'] ?? ''));

              $currentStepIndex = match ($canonicalStatus) {
                  DISCREPANCY_STATUS_SUBMITTED         => 1,
                  DISCREPANCY_STATUS_UNDER_REVIEW      => 2,
                  DISCREPANCY_STATUS_CONTACTED_STATION => 3,
                  DISCREPANCY_STATUS_RESOLVED,
                  DISCREPANCY_STATUS_REFERRED_TO_DOE,
                  DISCREPANCY_STATUS_DISMISSED         => 4,
                  default                              => 1,
              };
              $step4Label = in_array($canonicalStatus, [
                  DISCREPANCY_STATUS_RESOLVED,
                  DISCREPANCY_STATUS_REFERRED_TO_DOE,
                  DISCREPANCY_STATUS_DISMISSED,
              ], true) ? $canonicalStatus : 'Final Outcome';
              $step4OutcomeClass = match ($canonicalStatus) {
                  DISCREPANCY_STATUS_RESOLVED        => ' is-outcome-resolved',
                  DISCREPANCY_STATUS_REFERRED_TO_DOE => ' is-outcome-doe',
                  DISCREPANCY_STATUS_DISMISSED       => ' is-outcome-dismissed',
                  default                            => '',
              };
              $progressSteps = [
                  1 => ['label' => DISCREPANCY_STATUS_SUBMITTED, 'extraClass' => ''],
                  2 => ['label' => DISCREPANCY_STATUS_UNDER_REVIEW, 'extraClass' => ''],
                  3 => ['label' => DISCREPANCY_STATUS_CONTACTED_STATION, 'extraClass' => ''],
                  4 => ['label' => $step4Label, 'extraClass' => $step4OutcomeClass],
              ];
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
                    <div class="text-muted"><?= $canonicalStatus === DISCREPANCY_STATUS_DISMISSED ? 'Dismissed' : 'Resolved' ?> <?= e(date('M j, Y g:i A', strtotime((string) $rep['resolved_at']))) ?></div>
                  <?php endif; ?>
                </div>
              </div>

              <div class="report-progress-wrap" aria-label="Discrepancy Report Progress">
                <ol class="report-progress-steps">
                  <?php foreach ($progressSteps as $stepNum => $stepInfo): ?>
                    <?php
                      $isCompleted = $stepNum < $currentStepIndex;
                      $isCurrent = $stepNum === $currentStepIndex;
                      $stateClass = $isCompleted ? 'is-completed' : ($isCurrent ? 'is-current' : 'is-upcoming');
                      $extraClass = $isCurrent ? $stepInfo['extraClass'] : '';
                    ?>
                    <li
                      class="report-progress-step <?= e($stateClass . $extraClass) ?>"
                      <?= $isCurrent ? 'aria-current="step"' : '' ?>
                    >
                      <span class="step-node" aria-hidden="true"><?= $isCompleted ? '&#10003;' : e((string) $stepNum) ?></span>
                      <span class="step-label"><?= e($stepInfo['label']) ?></span>
                    </li>
                  <?php endforeach; ?>
                </ol>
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

              <?php if (!empty($rep['description'])): ?>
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

              <?php if (
                  !empty($rep['station_response'])
                  || !empty($rep['bplo_notes'])
                  || ($canonicalStatus === DISCREPANCY_STATUS_DISMISSED && $closureReason !== '')
              ): ?>
                <div class="report-responses-grid">
                  <?php if ($canonicalStatus === DISCREPANCY_STATUS_DISMISSED && $closureReason !== ''): ?>
                    <div class="response-callout response-dismissal" role="note">
                      <strong>BPLO Dismissal / Closure Reason</strong>
                      <p><?= nl2br(e($closureReason)) ?></p>
                    </div>
                  <?php endif; ?>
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