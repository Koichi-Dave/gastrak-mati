<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/upload_helper.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 2) . '/includes/discrepancy_status.php';
require_once __DIR__ . '/_helpers.php';

$motorist = requireMotorist();
$motoristId = (int) $motorist['id'];
$pdo = getDB();
ensureDiscrepancySchema($pdo);

$editErrors = [];
$editFormState = null;
$editModalReportId = 0;
$removeStoredEvidence = static function (?string $relativePath): bool {
    if ($relativePath === null || trim($relativePath) === '') {
        return true;
    }

    $cleanRelative = ltrim(str_replace(['\\', '..'], ['/', ''], $relativePath), '/');
    if (!str_starts_with($cleanRelative, 'uploads/evidence/')) {
        return false;
    }

    $basePath = realpath(STORAGE_PATH . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'evidence');
    $filePath = realpath(STORAGE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanRelative));
    if ($filePath === false) {
        return true;
    }
    if (
        $basePath === false
        || !is_file($filePath)
        || !str_starts_with($filePath, $basePath . DIRECTORY_SEPARATOR)
    ) {
        return false;
    }

    return unlink($filePath);
};

if (isPost() && ($_POST['action'] ?? null) === 'edit_report') {
    $rawReportId = is_scalar($_POST['report_id'] ?? null) ? (string) $_POST['report_id'] : '';
    $reportId = ctype_digit($rawReportId) ? (int) $rawReportId : 0;
    $reportedPriceInput = is_scalar($_POST['reported_price'] ?? null)
        ? trim((string) $_POST['reported_price'])
        : '';
    $descriptionInput = is_scalar($_POST['description'] ?? null)
        ? trim((string) $_POST['description'])
        : '';
    $editModalReportId = $reportId;
    $editFormState = [
        'report_id' => $reportId,
        'reported_price' => $reportedPriceInput,
        'description' => $descriptionInput,
    ];

    $csrfToken = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null;
    if (!verifyCsrfToken($csrfToken)) {
        $editErrors[] = 'Your security token expired or is invalid. Please try again.';
    }
    if ($reportId <= 0) {
        $editErrors[] = 'Select a valid report to edit.';
    }

    $reportedPrice = null;
    if ($reportedPriceInput === '' || !is_numeric($reportedPriceInput)) {
        $editErrors[] = 'Enter a valid reported pump price.';
    } else {
        $reportedPrice = round((float) $reportedPriceInput, 2);
        if ($reportedPrice < 0.01 || $reportedPrice > 999.99) {
            $editErrors[] = 'Reported pump price must be between ₱0.01 and ₱999.99.';
        }
    }
    if ($descriptionInput === '') {
        $editErrors[] = 'Your Observation is required.';
    } elseif (mb_strlen($descriptionInput) > 2000) {
        $editErrors[] = 'Your Observation must not exceed 2,000 characters.';
    }

    $existingReport = null;
    if ($editErrors === []) {
        try {
            $existingStmt = $pdo->prepare(
                'SELECT id, status
                 FROM price_discrepancy_reports
                 WHERE id = :id AND motorist_id = :motorist_id
                 LIMIT 1'
            );
            $existingStmt->execute([
                ':id' => $reportId,
                ':motorist_id' => $motoristId,
            ]);
            $existingReport = $existingStmt->fetch();
            if ($existingReport === false) {
                $editErrors[] = 'Report not found or you do not have permission to edit it.';
                $existingReport = null;
            } elseif (!in_array(
                normalizeDiscrepancyStatus((string) $existingReport['status']),
                [DISCREPANCY_STATUS_SUBMITTED, DISCREPANCY_STATUS_DISMISSED],
                true
            )) {
                $editErrors[] = 'This report can no longer be edited because BPLO review has started.';
                $existingReport = null;
            }
        } catch (PDOException $e) {
            error_log('Motorist report edit lookup failed: ' . $e->getMessage());
            $editErrors[] = 'Unable to load this report for editing. Please try again.';
        }
    }

    $newEvidencePath = null;
    $evidenceUpload = $_FILES['evidence'] ?? null;
    if ($editErrors === [] && $evidenceUpload !== null && !is_array($evidenceUpload)) {
        $editErrors[] = 'The replacement photo upload is invalid.';
    }
    if (
        $editErrors === []
        && is_array($evidenceUpload)
        && ($evidenceUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
    ) {
        $uploadResult = handleSecureUpload(
            $evidenceUpload,
            'uploads/evidence',
            ['image/jpeg', 'image/png', 'image/webp'],
            5242880
        );
        if (empty($uploadResult['success'])) {
            $editErrors[] = (string) ($uploadResult['error'] ?? 'Unable to upload replacement photo proof.');
        } else {
            $newEvidencePath = (string) $uploadResult['relative_path'];
        }
    }

    if ($editErrors === [] && $existingReport !== null && $reportedPrice !== null) {
        $commitSucceeded = false;
        $previousEvidencePath = null;

        try {
            $pdo->beginTransaction();
            $lockedStmt = $pdo->prepare(
                'SELECT reference_code, assigned_bplo_user_id, status,
                        reported_price, description, evidence_path
                 FROM price_discrepancy_reports
                 WHERE id = :id AND motorist_id = :motorist_id
                 LIMIT 1
                 FOR UPDATE'
            );
            $lockedStmt->execute([
                ':id' => $reportId,
                ':motorist_id' => $motoristId,
            ]);
            $lockedReport = $lockedStmt->fetch();

            if ($lockedReport === false) {
                throw new RuntimeException('Owned discrepancy report was not found during edit.');
            }

            $lockedStatus = normalizeDiscrepancyStatus((string) $lockedReport['status']);
            if (!in_array($lockedStatus, [DISCREPANCY_STATUS_SUBMITTED, DISCREPANCY_STATUS_DISMISSED], true)) {
                throw new RuntimeException('Discrepancy report status changed and no longer permits editing.');
            }

            $previousEvidencePath = !empty($lockedReport['evidence_path'])
                ? (string) $lockedReport['evidence_path']
                : null;
            $storedEvidencePath = $newEvidencePath
                ?? (!empty($lockedReport['evidence_path']) ? (string) $lockedReport['evidence_path'] : null);
            $changedFields = [];
            $changeSummary = [];

            if (
                number_format((float) $lockedReport['reported_price'], 2, '.', '')
                !== number_format($reportedPrice, 2, '.', '')
            ) {
                $changedFields[] = 'reported_price';
                $changeSummary[] = sprintf(
                    'Reported price changed from PHP %.2f to PHP %.2f.',
                    (float) $lockedReport['reported_price'],
                    $reportedPrice
                );
            }
            if ($descriptionInput !== (string) $lockedReport['description']) {
                $changedFields[] = 'description';
                $changeSummary[] = 'Observation text updated.';
            }
            if ($newEvidencePath !== null) {
                $changedFields[] = 'evidence';
                $changeSummary[] = 'Replacement photo proof uploaded.';
            }
            if ($lockedStatus === DISCREPANCY_STATUS_DISMISSED) {
                $changedFields[] = 'status';
                $changeSummary[] = 'Report resubmitted from Dismissed status.';
            }
            if ($changedFields === []) {
                $pdo->rollBack();
                setFlash('info', sprintf('No changes were made to report %s.', (string) $lockedReport['reference_code']));
                redirect(BASE_URL . '/motorist/my-reports.php');
            }

            if ($lockedStatus === DISCREPANCY_STATUS_DISMISSED) {
                $updateStmt = $pdo->prepare(
                    'UPDATE price_discrepancy_reports
                     SET reported_price = :reported_price,
                         description = :description,
                         evidence_path = :evidence_path,
                         status = :status,
                         closure_reason = NULL,
                         resolved_at = NULL,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id AND motorist_id = :motorist_id'
                );
            } else {
                $updateStmt = $pdo->prepare(
                    'UPDATE price_discrepancy_reports
                     SET reported_price = :reported_price,
                         description = :description,
                         evidence_path = :evidence_path,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id AND motorist_id = :motorist_id'
                );
            }
            $updateParams = [
                ':reported_price' => $reportedPrice,
                ':description' => $descriptionInput,
                ':evidence_path' => $storedEvidencePath,
                ':id' => $reportId,
                ':motorist_id' => $motoristId,
            ];
            if ($lockedStatus === DISCREPANCY_STATUS_DISMISSED) {
                $updateParams[':status'] = DISCREPANCY_STATUS_SUBMITTED;
            }
            $updateStmt->execute($updateParams);

            $notificationTitle = sprintf(
                'Discrepancy Report Updated by Motorist — %s',
                (string) $lockedReport['reference_code']
            );
            $changeSummaryText = implode(' ', $changeSummary);
            $notificationMessage = sprintf(
                'Report %s was updated by its reporter. %s Please review the updated submission.',
                (string) $lockedReport['reference_code'],
                $changeSummaryText
            );
            if (!empty($lockedReport['assigned_bplo_user_id'])) {
                $bploNotificationStmt = $pdo->prepare(
                    'INSERT INTO notifications
                        (recipient_type, recipient_id, notification_type, title, message, related_report_id, is_read, email_sent)
                     VALUES
                        (\'bplo\', :recipient_id, \'system\', :title, :message, :report_id, 0, 0)'
                );
                $bploNotificationStmt->execute([
                    ':recipient_id' => (int) $lockedReport['assigned_bplo_user_id'],
                    ':title' => $notificationTitle,
                    ':message' => $notificationMessage,
                    ':report_id' => $reportId,
                ]);
            } else {
                $bploNotificationStmt = $pdo->prepare(
                    'INSERT INTO notifications
                        (recipient_type, recipient_id, notification_type, title, message, related_report_id, is_read, email_sent)
                     SELECT
                        \'bplo\', bu.id, \'system\', :title, :message, :report_id, 0, 0
                     FROM bplo_users bu
                     WHERE bu.is_active = 1'
                );
                $bploNotificationStmt->execute([
                    ':title' => $notificationTitle,
                    ':message' => $notificationMessage,
                    ':report_id' => $reportId,
                ]);
            }

            $auditDetails = sprintf(
                'Discrepancy report %s edited by motorist #%d; changed fields: %s.',
                (string) $lockedReport['reference_code'],
                $motoristId,
                implode(', ', $changedFields)
            );
            if (!logActivity($pdo, 'motorist', $motoristId, 'discrepancy_edited', $auditDetails)) {
                throw new RuntimeException('Unable to write discrepancy edit audit entry.');
            }

            $pdo->commit();
            $commitSucceeded = true;
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Motorist discrepancy edit failed: ' . $e->getMessage());
            $editErrors[] = 'Unable to save your report changes. Please try again.';
        }

        if ($commitSucceeded) {
            if ($newEvidencePath !== null && $previousEvidencePath !== null && $previousEvidencePath !== $newEvidencePath) {
                if (!$removeStoredEvidence($previousEvidencePath)) {
                    error_log('Unable to remove replaced evidence for discrepancy report #' . $reportId . '.');
                }
            }

            setFlash(
                'success',
                $lockedStatus === DISCREPANCY_STATUS_DISMISSED
                    ? sprintf('Report %s was updated and resubmitted to BPLO.', (string) $lockedReport['reference_code'])
                    : sprintf('Report %s was updated successfully. BPLO has been notified to review it.', (string) $lockedReport['reference_code'])
            );
            redirect(BASE_URL . '/motorist/my-reports.php');
        }
    }

    if ($newEvidencePath !== null && $editErrors !== []) {
        if (!$removeStoredEvidence($newEvidencePath)) {
            error_log('Unable to remove temporary evidence upload for discrepancy report #' . $reportId . '.');
        }
    }
    if ($editErrors !== []) {
        setFlash('danger', implode(' ', array_unique($editErrors)));
    }
}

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
              $canEditReport = in_array(
                  $canonicalStatus,
                  [DISCREPANCY_STATUS_SUBMITTED, DISCREPANCY_STATUS_DISMISSED],
                  true
              );
              $editStateMatchesReport = is_array($editFormState)
                  && (int) ($editFormState['report_id'] ?? 0) === (int) $rep['id'];
              $editReportedPrice = $editStateMatchesReport
                  ? (string) $editFormState['reported_price']
                  : (string) $rep['reported_price'];
              $editDescription = $editStateMatchesReport
                  ? (string) $editFormState['description']
                  : (string) $rep['description'];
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
                  <?php if ($canEditReport): ?>
                    <button
                      type="button"
                      class="btn btn-sm btn-secondary report-edit-trigger"
                      data-edit-report-target="editReportDialog-<?= (int) $rep['id'] ?>"
                    ><?= $canonicalStatus === DISCREPANCY_STATUS_DISMISSED ? 'Edit &amp; Resubmit' : 'Edit Report' ?></button>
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

              <?php if ($canEditReport): ?>
                <dialog
                  class="report-edit-dialog"
                  id="editReportDialog-<?= (int) $rep['id'] ?>"
                  aria-labelledby="editReportTitle-<?= (int) $rep['id'] ?>"
                >
                  <form method="POST" action="<?= e(BASE_URL) ?>/motorist/my-reports.php" enctype="multipart/form-data">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="edit_report">
                    <input type="hidden" name="report_id" value="<?= (int) $rep['id'] ?>">
                    <div class="report-edit-dialog-header">
                      <div>
                        <span class="hero-eyebrow"><?= e($rep['reference_code']) ?></span>
                        <h2 id="editReportTitle-<?= (int) $rep['id'] ?>">
                          <?= $canonicalStatus === DISCREPANCY_STATUS_DISMISSED ? 'Edit &amp; Resubmit Report' : 'Edit Report' ?>
                        </h2>
                      </div>
                      <button type="button" class="btn btn-sm btn-secondary" data-close-edit-report aria-label="Close edit report form">Close</button>
                    </div>
                    <div class="report-edit-dialog-body">
                      <p class="text-muted">You can edit this report while it is Submitted or Dismissed. Once BPLO review starts, editing is locked.</p>
                      <div class="form-group">
                        <label class="form-label" for="editReportedPrice-<?= (int) $rep['id'] ?>">Reported Pump Price (₱ per Liter)</label>
                        <input
                          class="form-control"
                          type="number"
                          id="editReportedPrice-<?= (int) $rep['id'] ?>"
                          name="reported_price"
                          min="0.01"
                          max="999.99"
                          step="0.01"
                          value="<?= e($editReportedPrice) ?>"
                          required
                        >
                        <small class="text-muted">Posted price snapshot: <?= e(formatPeso($posted)) ?>/L. The variance will update when saved.</small>
                      </div>
                      <div class="form-group">
                        <label class="form-label" for="editDescription-<?= (int) $rep['id'] ?>">Your Observation</label>
                        <textarea
                          class="form-control"
                          id="editDescription-<?= (int) $rep['id'] ?>"
                          name="description"
                          rows="4"
                          maxlength="2000"
                          required
                        ><?= e($editDescription) ?></textarea>
                      </div>
                      <div class="form-group">
                        <label class="form-label" for="editEvidence-<?= (int) $rep['id'] ?>">Replacement Photo Proof (Optional)</label>
                        <?php if ($hasEvidence): ?>
                          <p class="report-edit-existing-evidence">
                            Current photo is on file. Leave this empty to keep it.
                            <a href="<?= e(BASE_URL) ?>/motorist/media.php?type=evidence&amp;report_id=<?= (int) $rep['id'] ?>" target="_blank" rel="noopener noreferrer">View current photo</a>
                          </p>
                        <?php else: ?>
                          <p class="report-edit-existing-evidence">No photo is currently on file.</p>
                        <?php endif; ?>
                        <input
                          class="form-control"
                          type="file"
                          id="editEvidence-<?= (int) $rep['id'] ?>"
                          name="evidence"
                          accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                        >
                        <small class="text-muted">JPG, PNG, or WebP; maximum 5 MB.</small>
                      </div>
                    </div>
                    <div class="report-edit-dialog-footer">
                      <button type="button" class="btn btn-secondary" data-close-edit-report>Cancel</button>
                      <button type="submit" class="btn btn-primary">
                        <?= $canonicalStatus === DISCREPANCY_STATUS_DISMISSED ? 'Save &amp; Resubmit' : 'Save Changes' ?>
                      </button>
                    </div>
                  </form>
                </dialog>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </main>

  <script>
  (function () {
    document.querySelectorAll('[data-edit-report-target]').forEach(function (trigger) {
      var dialog = document.getElementById(trigger.getAttribute('data-edit-report-target'));
      if (!dialog || typeof dialog.showModal !== 'function') {
        return;
      }

      trigger.addEventListener('click', function () {
        dialog.showModal();
      });
      dialog.querySelectorAll('[data-close-edit-report]').forEach(function (closeButton) {
        closeButton.addEventListener('click', function () {
          dialog.close();
        });
      });
      dialog.addEventListener('click', function (event) {
        if (event.target === dialog) {
          dialog.close();
        }
      });
    });

    var failedDialogId = <?= json_encode(
        $editModalReportId > 0 ? 'editReportDialog-' . $editModalReportId : '',
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    ) ?>;
    var failedDialog = failedDialogId ? document.getElementById(failedDialogId) : null;
    if (failedDialog && typeof failedDialog.showModal === 'function') {
      failedDialog.showModal();
    }
  })();
  </script>

<?php renderMotoristFooter(); ?>
