<?php
/**
 * BPLO Portal — Module 7.1: Discrepancy Report Management
 * Owner: Developer 3 (Dave)
 *
 * Discrepancy reports originate exclusively from registered motorists on the
 * Public Motorist Portal. BPLO receives, reviews, logs findings/actions,
 * and updates case status/closure. BPLO does NOT create or originate reports.
 */

declare(strict_types=1);

use GasTrak\Patterns\Behavioral\DiscrepancyAuditObserver;
use GasTrak\Patterns\Behavioral\DiscrepancySubject;

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';

$bploUser = requireBplo();
$pdo = getDB();

$pageTitle = 'Discrepancy Reports';
$activeNav = 'discrepancies';

$errors = [];
$success = null;
$viewId = filter_input(INPUT_GET, 'view', FILTER_VALIDATE_INT);

// ---------- Filters (list view) ----------
$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? 'all');
$stationFilter = (string) ($_GET['station_id'] ?? '');
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));

// ---------- Spec status mapping (schema ENUM values: pending, under_review, clarification_requested, verified, resolved, dismissed) ----------
// Spec-facing labels (exact): Submitted, Under Review, Contacted Station, Resolved, Referred to DOE, Closed.
// 'Closed' is persisted as schema value 'dismissed'; there is no separate 'Dismissed' spec status.
$specStatuses = [
    'Submitted'      => 'pending',
    'Under Review'   => 'under_review',
    'Contacted Station' => 'clarification_requested',
    'Resolved'       => 'resolved',
    'Referred to DOE' => 'verified',
    'Closed'         => 'dismissed',
];
$schemaToSpec = [
    'pending'             => 'Submitted',
    'under_review'        => 'Under Review',
    'clarification_requested' => 'Contacted Station',
    'resolved'            => 'Resolved',
    'verified'            => 'Referred to DOE',
    'dismissed'           => 'Closed',
];

function specToSchema(string $specStatus): string
{
    global $specStatuses;
    return $specStatuses[$specStatus] ?? 'pending';
}

function schemaToSpec(string $schemaStatus): string
{
    global $schemaToSpec;
    return $schemaToSpec[$schemaStatus] ?? $schemaStatus;
}

$validSchemaStatuses = array_values($specStatuses);
$statusFilterSpec = (string) ($_GET['status'] ?? 'all');
if ($statusFilterSpec !== 'all' && !array_key_exists($statusFilterSpec, $specStatuses)) {
    $statusFilterSpec = 'all';
}
$statusFilterSchema = $statusFilterSpec !== 'all' ? specToSchema($statusFilterSpec) : 'all';

// ---------- Detail view: 6-section dossier ----------
$report = null;
$motorist = null;
$station = null;
$fuelType = null;
$assignedBplo = null;
$notifications = [];
$statusHistory = [];

$specBadgeClass = static function (string $spec): string {
    return match ($spec) {
        'Submitted'         => 'badge-submitted',
        'Under Review'      => 'badge-under-review',
        'Contacted Station' => 'badge-contacted-station',
        'Resolved'          => 'badge-resolved',
        'Referred to DOE'   => 'badge-referred-doe',
        'Closed'            => 'badge-closed',
        default             => 'badge-under-review',
    };
};

if ($viewId !== false && $viewId !== null && $viewId > 0) {
    $stmt = $pdo->prepare(
        'SELECT r.id, r.reference_code, r.station_id, r.fuel_type_id,
                r.reported_price, r.posted_price, r.description, r.evidence_path, r.status,
                r.bplo_notes, r.closure_reason, r.station_response, r.assigned_bplo_user_id, r.resolved_at,
                r.created_at, r.updated_at,
                s.station_name, s.brand, s.permit_number, s.barangay, s.address,
                ft.name AS fuel_name, ft.code AS fuel_code,
                bu.full_name AS assigned_bplo_name
         FROM price_discrepancy_reports r
         LEFT JOIN gasoline_stations s ON s.id = r.station_id
         LEFT JOIN fuel_types ft ON ft.id = r.fuel_type_id
         LEFT JOIN bplo_users bu ON bu.id = r.assigned_bplo_user_id
         WHERE r.id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $viewId]);
    $fetchedReport = $stmt->fetch();
    $report = $fetchedReport !== false ? $fetchedReport : null;

    if ($report !== null) {
        $report['status_spec'] = schemaToSpec((string) $report['status']);
        $station = [
            'id' => $report['station_id'],
            'station_name' => $report['station_name'],
            'brand' => $report['brand'],
            'permit_number' => $report['permit_number'],
            'barangay' => $report['barangay'],
            'address' => $report['address'],
        ];
        $fuelType = [
            'id' => $report['fuel_type_id'],
            'name' => $report['fuel_name'],
            'code' => $report['fuel_code'],
        ];
        $assignedBplo = [
            'id' => $report['assigned_bplo_user_id'],
            'full_name' => $report['assigned_bplo_name'],
        ];

        $notifications = $pdo->prepare(
            'SELECT id, notification_type, title, message, is_read, email_sent, created_at
             FROM notifications
             WHERE related_report_id = :id
             ORDER BY created_at DESC'
        );
        $notifications->execute([':id' => $viewId]);
        $notifications = $notifications->fetchAll();

        $historyQuery = $pdo->prepare(
            'SELECT rsh.id, rsh.previous_status, rsh.new_status, rsh.closure_reason,
                    rsh.changed_by_bplo_id, rsh.changed_at,
                    bu.full_name AS changed_by_name
             FROM report_status_history rsh
             LEFT JOIN bplo_users bu ON bu.id = rsh.changed_by_bplo_id
             WHERE rsh.report_id = :id
             ORDER BY rsh.changed_at DESC, rsh.id DESC'
        );
        $historyQuery->execute([':id' => $viewId]);
        $statusHistory = $historyQuery->fetchAll();
    }
}

// ---------- POST: Update review / case handling ----------
if (isPost() && isset($_POST['action_update_report'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    } else {
        $reportId = (int) ($_POST['report_id'] ?? 0);
        $targetStatus = (string) ($_POST['target_status'] ?? '');
        $bploNotes = trim((string) ($_POST['bplo_notes'] ?? ''));
        $closureReason = trim((string) ($_POST['closure_reason'] ?? ''));
        // Always derive acting & assigned BPLO officer server-side from the authenticated session
        $actingBploId = (int) ($bploUser['id'] ?? 0);

        if ($actingBploId <= 0) {
            $errors[] = 'Authenticated BPLO session is required.';
        } elseif ($reportId <= 0 || !array_key_exists($targetStatus, $specStatuses)) {
            $errors[] = 'Invalid report update request.';
        } elseif ($targetStatus === 'Closed' && $closureReason === '') {
            $errors[] = 'Closure reason is mandatory when closing a report.';
        } else {
            try {
                $pdo->beginTransaction();

                $existingStmt = $pdo->prepare(
                    'SELECT reference_code, station_id, status
                     FROM price_discrepancy_reports
                     WHERE id = :id
                     LIMIT 1'
                );
                $existingStmt->execute([':id' => $reportId]);
                $reportRow = $existingStmt->fetch();
                if ($reportRow === false) {
                    $pdo->rollBack();
                    $errors[] = 'Discrepancy report not found.';
                } else {
                    $refCode = (string) ($reportRow['reference_code'] ?? '');
                    $stationId = (int) ($reportRow['station_id'] ?? 0);
                    $previousSpecStatus = schemaToSpec((string) ($reportRow['status'] ?? 'pending'));

                    $schemaStatus = specToSchema($targetStatus);

                    $updateFields = [
                        'status = :status',
                        'assigned_bplo_user_id = :assigned_bplo_user_id',
                    ];
                    $updateParams = [
                        ':status'                 => $schemaStatus,
                        ':assigned_bplo_user_id'  => $actingBploId,
                    ];

                    $isTerminal = in_array($schemaStatus, ['resolved', 'dismissed'], true);
                    if ($isTerminal) {
                        $updateFields[] = 'resolved_at = NOW()';
                    }
                    if ($bploNotes !== '') {
                        $updateFields[] = 'bplo_notes = :bplo_notes';
                        $updateParams[':bplo_notes'] = $bploNotes;
                    }
                    if ($targetStatus === 'Closed') {
                        $updateFields[] = 'closure_reason = :closure_reason';
                        $updateParams[':closure_reason'] = $closureReason;
                    }

                    $updateParams[':id'] = $reportId;
                    $stmt = $pdo->prepare(
                        'UPDATE price_discrepancy_reports
                         SET ' . implode(', ', $updateFields) . ',
                             updated_at = CURRENT_TIMESTAMP
                         WHERE id = :id'
                    );
                    $stmt->execute($updateParams);

                    // Immutable status transition audit trail (report_status_history)
                    $historyStmt = $pdo->prepare(
                        'INSERT INTO report_status_history
                            (report_id, previous_status, new_status, closure_reason, changed_by_bplo_id)
                         VALUES
                            (:report_id, :previous_status, :new_status, :closure_reason, :changed_by_bplo_id)'
                    );
                    $historyStmt->execute([
                        ':report_id'          => $reportId,
                        ':previous_status'    => $previousSpecStatus,
                        ':new_status'         => $targetStatus,
                        ':closure_reason'     => $closureReason !== '' ? $closureReason : null,
                        ':changed_by_bplo_id' => $actingBploId,
                    ]);

                    // Behavioral Pattern — Observer: notify DiscrepancyAuditObserver
                    // (activity_logs) when a BPLO user changes a discrepancy status.
                    // @pattern Behavioral — Observer
                    $subject = new DiscrepancySubject();
                    $subject->attach(new DiscrepancyAuditObserver($pdo));
                    $subject->notify('status_changed', [
                        'reference_code' => $refCode,
                        'station_id'     => $stationId,
                        'previous_status'=> $previousSpecStatus,
                        'new_status'     => $targetStatus,
                        'notes'          => $bploNotes,
                        'actor_type'     => 'bplo_user',
                        'actor_id'       => $actingBploId,
                        'bplo_user_id'   => $actingBploId,
                    ]);

                    $pdo->commit();
                    setFlash('success', sprintf('Report %s updated to %s.', $refCode, $targetStatus));
                    redirect(BASE_URL . '/bplo/discrepancies.php?view=' . $reportId);
                }
            } catch (Throwable) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Unable to update report due to a database error.';
            }
        }
    }
}

// ---------- List query ----------
$listConditions = [];
$listParams = [];

if ($search !== '') {
    $listConditions[] = '(r.reference_code LIKE :search_ref OR s.station_name LIKE :search_station)';
    $searchLike = '%' . $search . '%';
    $listParams[':search_ref'] = $searchLike;
    $listParams[':search_station'] = $searchLike;
}
if ($statusFilterSpec !== 'all') {
    $listConditions[] = 'r.status = :status';
    $listParams[':status'] = $statusFilterSchema;
}
if ($stationFilter !== '') {
    $listConditions[] = 'r.station_id = :station_id';
    $listParams[':station_id'] = (int) $stationFilter;
}
if ($dateFrom !== '') {
    $listConditions[] = 'r.created_at >= :date_from';
    $listParams[':date_from'] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '') {
    $listConditions[] = 'r.created_at <= :date_to';
    $listParams[':date_to'] = $dateTo . ' 23:59:59';
}

$listWhereSql = $listConditions !== [] ? 'WHERE ' . implode(' AND ', $listConditions) : '';

$stmt = $pdo->prepare(
    'SELECT r.id, r.reference_code, r.motorist_id, r.station_id, r.fuel_type_id,
            r.reported_price, r.posted_price, r.description, r.evidence_path, r.status,
            r.bplo_notes, r.station_response, r.assigned_bplo_user_id, r.resolved_at,
            r.created_at, r.updated_at,
            m.full_name AS motorist_name,
            s.station_name, s.brand,
            ft.name AS fuel_name, ft.code AS fuel_code,
            bu.full_name AS assigned_bplo_name
     FROM price_discrepancy_reports r
     LEFT JOIN motorist_users m ON m.id = r.motorist_id
     LEFT JOIN gasoline_stations s ON s.id = r.station_id
     LEFT JOIN fuel_types ft ON ft.id = r.fuel_type_id
     LEFT JOIN bplo_users bu ON bu.id = r.assigned_bplo_user_id
     ' . $listWhereSql . '
     ORDER BY r.created_at DESC, r.id DESC
     LIMIT 200'
);
$stmt->execute($listParams);
$reports = $stmt->fetchAll();
foreach ($reports as &$r) {
    $r['status_spec'] = schemaToSpec((string) $r['status']);
}
unset($r);

// Dropdown data (stations for list filter) + verified logged-in BPLO officer record
$stations = $pdo->query('SELECT id, station_name FROM gasoline_stations WHERE is_active = 1 ORDER BY station_name ASC')->fetchAll();
$actingOfficerStmt = $pdo->prepare('SELECT id, full_name FROM bplo_users WHERE id = :id LIMIT 1');
$actingOfficerStmt->execute([':id' => (int) ($bploUser['id'] ?? 0)]);
$actingOfficer = $actingOfficerStmt->fetch();
$actingOfficerName = $actingOfficer ? (string) $actingOfficer['full_name'] : (string) ($bploUser['full_name'] ?? 'BPLO Officer');

require __DIR__ . '/_layout_top.php';
?>
  <?php if ($errors !== []): ?>
    <div class="alert alert-danger" role="alert">
      <ul style="margin:0; padding-left:18px;">
        <?php foreach ($errors as $err): ?>
          <li><?= e($err) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <?php if ($success !== null): ?>
    <div class="alert alert-success" role="status"><?= e($success) ?></div>
  <?php endif; ?>

  <?php if ($report === null && $viewId !== false && $viewId !== null && $viewId > 0): ?>
    <div class="bplo-card">
      <div class="bplo-empty-state">Discrepancy report not found.</div>
      <div class="bplo-form-actions" style="margin-top:12px; justify-content:center;">
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/discrepancies.php">Back to Report List</a>
      </div>
    </div>
  <?php elseif ($report !== null): ?>
    <?php
      $priceDelta = (float) $report['reported_price'] - (float) $report['posted_price'];
      $deltaClass = $priceDelta > 0 ? 'is-up' : ($priceDelta < 0 ? 'is-down' : '');
      $deltaFormatted = ($priceDelta >= 0 ? '+₱' : '-₱') . number_format(abs($priceDelta), 2);
      $currentBadgeClass = $specBadgeClass((string) $report['status_spec']);
    ?>
    <!-- ============ COMPACT TOP CASE HEADER BANNER ============ -->
    <section class="bplo-card bplo-case-banner" aria-label="Case Summary Banner">
      <div class="bplo-case-banner-top">
        <div class="bplo-case-banner-id">
          <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/discrepancies.php">&#8592; Back to Report List</a>
          <h2 class="bplo-case-ref">#<?= e($report['reference_code']) ?></h2>
          <span class="bplo-badge <?= e($currentBadgeClass) ?>"><?= e($report['status_spec']) ?></span>
        </div>
        <span class="text-muted" style="font-size:0.8rem;">
          Submitted <?= e(date('M j, Y g:i A', strtotime($report['created_at']))) ?>
        </span>
      </div>

      <div class="bplo-case-banner-bottom">
        <div class="bplo-case-banner-station">
          <span class="bplo-case-station-name">
            <?= e($report['station_name']) ?>
            <span class="text-muted" style="font-weight:500; font-size:0.84rem;">
              &middot; <?= e($report['brand']) ?> &middot; <?= e($report['permit_number']) ?>
            </span>
          </span>
          <span class="bplo-case-station-sub">
            <?= e($report['fuel_name']) ?> (<?= e($report['fuel_code'] ?? '') ?>)
            &middot; Assigned: <strong><?= e($assignedBplo['full_name'] ?? 'Unassigned') ?></strong>
          </span>
        </div>

        <div class="bplo-case-metrics" aria-label="Price Comparison">
          <div class="bplo-metric-chip">
            <span class="bplo-metric-chip-label">Reported</span>
            <span class="bplo-metric-chip-val"><?= e(formatPeso($report['reported_price'])) ?>/L</span>
          </div>
          <div class="bplo-metric-chip">
            <span class="bplo-metric-chip-label">Posted</span>
            <span class="bplo-metric-chip-val"><?= e(formatPeso($report['posted_price'])) ?>/L</span>
          </div>
          <div class="bplo-metric-chip">
            <span class="bplo-metric-chip-label">Delta</span>
            <span class="bplo-metric-chip-val <?= e($deltaClass) ?>"><?= e($deltaFormatted) ?>/L</span>
          </div>
        </div>
      </div>
    </section>

    <!-- ============ 2-COLUMN CASE WORKSPACE (65% LEFT / 35% STICKY RIGHT) ============ -->
    <div class="bplo-case-workspace">
      <!-- LEFT COLUMN: 65% DOSSIER -->
      <div class="bplo-case-main">
        <!-- Card 1: 1. Report Information & 2. Motorist Description -->
        <section class="bplo-card" aria-label="Report Information and Motorist Description">
          <div class="bplo-card-header">
            <h2 class="bplo-card-title">1. Report Information</h2>
          </div>

          <div class="bplo-case-meta-grid">
            <div class="bplo-case-meta-item">
              <span class="bplo-case-meta-label">Station</span>
              <span class="bplo-case-meta-value"><?= e($report['station_name']) ?></span>
            </div>
            <div class="bplo-case-meta-item">
              <span class="bplo-case-meta-label">Brand</span>
              <span class="bplo-case-meta-value"><?= e($report['brand']) ?></span>
            </div>
            <div class="bplo-case-meta-item">
              <span class="bplo-case-meta-label">Barangay &amp; Address</span>
              <span class="bplo-case-meta-value"><?= e($report['barangay']) ?>, <?= e($report['address']) ?></span>
            </div>
            <div class="bplo-case-meta-item">
              <span class="bplo-case-meta-label">Permit No.</span>
              <span class="bplo-case-meta-value"><?= e($report['permit_number']) ?></span>
            </div>
            <div class="bplo-case-meta-item">
              <span class="bplo-case-meta-label">Date Submitted</span>
              <span class="bplo-case-meta-value"><?= e(date('M j, Y g:i A', strtotime($report['created_at']))) ?></span>
            </div>
            <div class="bplo-case-meta-item">
              <span class="bplo-case-meta-label">Reference Code</span>
              <span class="bplo-case-meta-value"><?= e($report['reference_code']) ?></span>
            </div>
          </div>

          <div class="bplo-case-callout">
            <h3 class="bplo-case-callout-title">2. Motorist Description</h3>
            <p class="bplo-case-callout-body"><?= e($report['description']) ?></p>
          </div>
        </section>

        <!-- Card 2: 3. Submitted Evidence & 4. Initial Review Findings -->
        <section class="bplo-card" aria-label="Submitted Evidence and Initial Review Findings">
          <div class="bplo-card-header">
            <h2 class="bplo-card-title">Evidence &amp; Review Findings</h2>
          </div>

          <div class="bplo-case-split">
            <div>
              <h3 class="bplo-case-subhead">3. Submitted Evidence</h3>
              <div class="bplo-case-evidence-box">
                <?php if ($report['evidence_path'] !== null && $report['evidence_path'] !== '' && preg_match('/\.(jpg|jpeg|png|webp)$/i', $report['evidence_path'])): ?>
                  <img src="<?= e($report['evidence_path']) ?>" alt="Submitted evidence">
                <?php else: ?>
                  <span class="text-muted" style="font-size:0.84rem;">No evidence image submitted.</span>
                <?php endif; ?>
              </div>
            </div>

            <div>
              <h3 class="bplo-case-subhead">4. Initial Review Findings</h3>
              <div class="bplo-findings-list">
                <div class="bplo-finding-row">
                  <span class="bplo-finding-label">Price Variance</span>
                  <span>
                    Reported <strong><?= e(formatPeso($report['reported_price'])) ?></strong>
                    vs. Posted <strong><?= e(formatPeso($report['posted_price'])) ?></strong>
                    &middot; <strong style="color:<?= ($priceDelta > 0 ? '#b91c1c' : '#146c2e') ?>;"><?= e($deltaFormatted) ?>/L</strong>
                  </span>
                </div>

                <div class="bplo-finding-row">
                  <span class="bplo-finding-label">Station Response</span>
                  <div>
                    <?= $report['station_response'] !== null && $report['station_response'] !== ''
                      ? nl2br(e($report['station_response']))
                      : '<span class="text-muted">None recorded yet.</span>' ?>
                  </div>
                </div>

                <div class="bplo-finding-row">
                  <span class="bplo-finding-label">BPLO Notes</span>
                  <div>
                    <?= $report['bplo_notes'] !== null && $report['bplo_notes'] !== ''
                      ? nl2br(e($report['bplo_notes']))
                      : '<span class="text-muted">None logged yet.</span>' ?>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </section>

        <!-- Card 3: 5. Actions Taken & Status History -->
        <section class="bplo-card" aria-label="Actions Taken and Status History">
          <div class="bplo-card-header">
            <h2 class="bplo-card-title">5. Actions Taken &amp; Status History</h2>
            <span class="text-muted" style="font-size:0.78rem;">Station-only alerts (motorist identity hidden)</span>
          </div>

          <div class="bplo-lifecycle-pills" aria-label="Status Progression">
            <?php
              $lifecycleSteps = ['Submitted', 'Under Review', 'Contacted Station', 'Resolved', 'Referred to DOE', 'Closed'];
              foreach ($lifecycleSteps as $idx => $stepLabel):
                  $isCurrentStep = ($report['status_spec'] === $stepLabel);
            ?>
              <?php if ($idx > 0): ?>
                <span class="bplo-lifecycle-arrow" aria-hidden="true">&rarr;</span>
              <?php endif; ?>
              <span class="bplo-lifecycle-pill<?= $isCurrentStep ? ' is-current' : '' ?>"><?= e($stepLabel) ?></span>
            <?php endforeach; ?>
          </div>

          <div class="bplo-case-subblock">
            <h3 class="bplo-case-subhead">Station Alert &amp; Clarification Dispatches</h3>
            <?php if ($notifications === []): ?>
              <div class="bplo-empty-state" style="text-align:left; padding:8px 0;">No dispatches logged yet.</div>
            <?php else: ?>
              <div class="bplo-table-wrap">
                <table class="bplo-table table-compact">
                  <thead>
                    <tr>
                      <th style="width:22%;">Type</th>
                      <th style="width:32%;">Title</th>
                      <th style="width:12%;">Read</th>
                      <th style="width:14%;">Email</th>
                      <th style="width:20%;">Created</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($notifications as $notif): ?>
                      <tr>
                        <td><?= e(ucfirst(str_replace('_', ' ', $notif['notification_type']))) ?></td>
                        <td><?= e($notif['title']) ?></td>
                        <td><?= (int) $notif['is_read'] === 1 ? 'Yes' : 'No' ?></td>
                        <td><?= (int) $notif['email_sent'] === 1 ? 'Yes' : 'No' ?></td>
                        <td><?= e(date('M j, Y g:i A', strtotime($notif['created_at']))) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </div>

          <div class="bplo-case-subblock">
            <h3 class="bplo-case-subhead">Status Transition Audit Trail</h3>
            <?php if ($statusHistory === []): ?>
              <div class="bplo-empty-state" style="text-align:left; padding:8px 0;">No status transitions recorded yet.</div>
            <?php else: ?>
              <div class="bplo-table-wrap">
                <table class="bplo-table table-compact">
                  <thead>
                    <tr>
                      <th style="width:22%;">Timestamp</th>
                      <th style="width:30%;">Transition</th>
                      <th style="width:22%;">Updated By</th>
                      <th style="width:26%;">Closure Reason</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($statusHistory as $hist): ?>
                      <tr>
                        <td><?= e(date('M j, Y g:i A', strtotime((string) $hist['changed_at']))) ?></td>
                        <td>
                          <span class="bplo-badge <?= e($specBadgeClass((string) $hist['previous_status'])) ?>"><?= e((string) $hist['previous_status']) ?></span>
                          <span aria-hidden="true">&rarr;</span>
                          <span class="bplo-badge <?= e($specBadgeClass((string) $hist['new_status'])) ?>"><?= e((string) $hist['new_status']) ?></span>
                        </td>
                        <td><?= e($hist['changed_by_name'] ?? ('BPLO #' . (int) $hist['changed_by_bplo_id'])) ?></td>
                        <td><?= !empty($hist['closure_reason']) ? e((string) $hist['closure_reason']) : '<span class="text-muted">&mdash;</span>' ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </div>
        </section>
      </div>

      <!-- RIGHT COLUMN: 35% STICKY ACTION PANEL -->
      <aside class="bplo-case-aside" aria-label="Case Actions and Lifecycle">
        <!-- Card 4: Update Case Status -->
        <section class="bplo-card">
          <div class="bplo-card-header">
            <h2 class="bplo-card-title">Update Case Status</h2>
          </div>

          <div class="bplo-officer-box">
            <div>
              <span class="bplo-officer-label">Assigned / Updating As</span>
              <span class="bplo-officer-name"><?= e($actingOfficerName) ?></span>
            </div>
            <span class="bplo-badge badge-active">Session Verified</span>
          </div>

          <form method="post" action="" novalidate>
            <?= csrfField() ?>
            <input type="hidden" name="action_update_report" value="1">
            <input type="hidden" name="report_id" value="<?= (int) $report['id'] ?>">

            <div class="form-group">
              <label class="form-label" for="target_status">Case Status</label>
              <select class="form-control" id="target_status" name="target_status" required>
                <?php foreach (array_keys($specStatuses) as $specStatus): ?>
                  <option value="<?= e($specStatus) ?>" <?= $report['status_spec'] === $specStatus ? 'selected' : '' ?>><?= e($specStatus) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="form-group">
              <label class="form-label" for="bplo_notes">BPLO Notes</label>
              <textarea class="form-control" id="bplo_notes" name="bplo_notes" rows="3" placeholder="Findings, actions taken, or DOE referral notes..."><?= e($report['bplo_notes'] ?? '') ?></textarea>
            </div>

            <div class="form-group" id="closureReasonGroup" style="<?= ($report['status_spec'] === 'Closed' || !empty($report['closure_reason'])) ? '' : 'display:none;' ?>">
              <label class="form-label" for="closure_reason">Closure Reason</label>
              <textarea class="form-control" id="closure_reason" name="closure_reason" rows="2" placeholder="Required when closing a case..."><?= e($report['closure_reason'] ?? '') ?></textarea>
              <span class="text-muted" style="font-size:0.76rem; display:block; margin-top:4px;">
                Required when status is Closed.
              </span>
            </div>

            <div class="bplo-form-actions">
              <button class="btn btn-primary bplo-btn-block" type="submit">Save Case Update</button>
            </div>
          </form>
        </section>

        <!-- Card 5: 6. DOE Referral Information -->
        <section class="bplo-card">
          <div class="bplo-card-header">
            <h2 class="bplo-card-title">6. DOE Referral Information</h2>
          </div>

          <div class="bplo-findings-list">
            <div class="bplo-finding-row">
              <span class="bplo-finding-label">Current Status</span>
              <span class="bplo-badge <?= e($currentBadgeClass) ?>"><?= e($report['status_spec']) ?></span>
            </div>

            <div class="bplo-finding-row">
              <span class="bplo-finding-label">Resolved At</span>
              <span><?= $report['resolved_at'] !== null ? e(date('M j, Y g:i A', strtotime($report['resolved_at']))) : '<span class="text-muted">Pending</span>' ?></span>
            </div>

            <div class="bplo-finding-row">
              <span class="bplo-finding-label">Closure Rationale</span>
              <span>
                <?= !empty($report['closure_reason'])
                  ? e($report['closure_reason'])
                  : '<span class="text-muted">None recorded</span>' ?>
              </span>
            </div>
          </div>
        </section>
      </aside>
    </div>

    <script>
      (function () {
        var statusSelect = document.getElementById('target_status');
        var closureGroup = document.getElementById('closureReasonGroup');
        var closureInput = document.getElementById('closure_reason');
        if (!statusSelect || !closureGroup) { return; }

        function syncClosureField() {
          var isClosed = statusSelect.value === 'Closed';
          var hasValue = closureInput && closureInput.value.trim() !== '';
          closureGroup.style.display = (isClosed || hasValue) ? '' : 'none';
          if (closureInput) {
            closureInput.required = isClosed;
          }
        }

        statusSelect.addEventListener('change', syncClosureField);
        syncClosureField();
      })();
    </script>

  <?php else: ?>
    <div class="bplo-card">
      <div class="bplo-card-header">
        <h2 class="bplo-card-title">Discrepancy Reports</h2>
        <span class="text-muted" style="font-size:0.8rem;">
          Reports originate from the Public Motorist Portal. BPLO receives, reviews, and case-manages each submission.
        </span>
      </div>

      <!-- ============ LIST VIEW ============ -->
      <form method="get" action="" class="bplo-toolbar" style="margin-bottom:16px; gap:8px; flex-wrap:wrap;">
        <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
          <label class="form-label" style="margin:0; font-size:0.85rem;">Search</label>
          <input class="form-control" type="text" name="search" value="<?= e($search) ?>" placeholder="Ref code (RPT-2026-XXXX) or station" style="width:260px; display:inline-block;">
        </div>
        <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
          <label class="form-label" style="margin:0; font-size:0.85rem;">Status</label>
          <select name="status" class="form-control" style="width:160px; display:inline-block;">
            <option value="all" <?= $statusFilterSpec === 'all' ? 'selected' : '' ?>>All Statuses</option>
            <?php foreach (array_keys($specStatuses) as $specStatus): ?>
              <option value="<?= e($specStatus) ?>" <?= $statusFilterSpec === $specStatus ? 'selected' : '' ?>><?= e($specStatus) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
          <label class="form-label" style="margin:0; font-size:0.85rem;">Station</label>
          <select name="station_id" class="form-control" style="width:180px; display:inline-block;">
            <option value="" <?= $stationFilter === '' ? 'selected' : '' ?>>All Stations</option>
            <?php foreach ($stations as $s): ?>
              <option value="<?= (int) $s['id'] ?>" <?= $stationFilter == (int) $s['id'] ? 'selected' : '' ?>><?= e($s['station_name']) ?></option>
            <?php endforeach; ?>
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
        <button class="btn btn-primary" type="submit">Filter</button>
        <?php if ($search !== '' || $statusFilterSpec !== 'all' || $stationFilter !== '' || $dateFrom !== '' || $dateTo !== ''): ?>
          <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/discrepancies.php">Clear</a>
        <?php endif; ?>
      </form>

      <?php if ($reports === []): ?>
        <div class="bplo-empty-state">No discrepancy reports match the selected filters.</div>
      <?php else: ?>
        <div class="bplo-table-wrap">
          <table class="bplo-table table-compact">
            <thead>
              <tr>
                <th style="width:11%;">Reference</th>
                <th style="width:16%;">Station</th>
                <th style="width:11%;">Fuel Type</th>
                <th style="width:10%;">Reported Price</th>
                <th style="width:10%;">Posted Price</th>
                <th style="width:10%;">Status</th>
                <th style="width:13%;">Assigned To</th>
                <th style="width:12%;">Created</th>
                <th style="width:11%;">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($reports as $r): ?>
                <tr>
                  <td><strong><?= e($r['reference_code']) ?></strong></td>
                  <td><?= e($r['station_name']) ?></td>
                  <td><?= e($r['fuel_name']) ?> <span class="text-muted" style="font-size:0.72rem;">(<?= e($r['fuel_code'] ?? '') ?>)</span></td>
                  <td><?= e(formatPeso($r['reported_price'])) ?></td>
                  <td><?= e(formatPeso($r['posted_price'])) ?></td>
                  <td>
                    <span class="bplo-badge <?= e($specBadgeClass((string) $r['status_spec'])) ?>"><?= e($r['status_spec']) ?></span>
                  </td>
                  <td><?= e($r['assigned_bplo_name'] ?? 'Unassigned') ?></td>
                  <td><?= e(date('M j, Y', strtotime($r['created_at']))) ?></td>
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
  <?php endif; ?>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
