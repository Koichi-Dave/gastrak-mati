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
if ($statusFilterSpec !== 'all' && !array_key_exists($statusFilterSpec, $specStatuses, true)) {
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

if ($viewId !== false && $viewId !== null && $viewId > 0) {
    $stmt = $pdo->prepare(
        'SELECT r.id, r.reference_code, r.motorist_id, r.station_id, r.fuel_type_id,
                r.reported_price, r.posted_price, r.description, r.evidence_path, r.status,
                r.bplo_notes, r.station_response, r.assigned_bplo_user_id, r.resolved_at,
                r.created_at, r.updated_at,
                m.full_name AS motorist_name, m.email AS motorist_email, m.phone AS motorist_phone,
                m.vehicle_type AS motorist_vehicle,
                s.station_name, s.brand, s.permit_number, s.barangay, s.address,
                ft.name AS fuel_name, ft.code AS fuel_code,
                bu.full_name AS assigned_bplo_name
         FROM price_discrepancy_reports r
         LEFT JOIN motorist_users m ON m.id = r.motorist_id
         LEFT JOIN gasoline_stations s ON s.id = r.station_id
         LEFT JOIN fuel_types ft ON ft.id = r.fuel_type_id
         LEFT JOIN bplo_users bu ON bu.id = r.assigned_bplo_user_id
         WHERE r.id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $viewId]);
    $report = $stmt->fetch();

    if ($report !== false) {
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
        $motorist = [
            'id'       => $report['motorist_id'],
            'full_name'=> $report['motorist_name'],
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
        $assignTo = (int) ($_POST['assign_to'] ?? 0);

        if ($reportId <= 0 || !array_key_exists($targetStatus, $specStatuses, true)) {
            $errors[] = 'Invalid report update request.';
        } elseif ($targetStatus === 'Closed' && $closureReason === '') {
            $errors[] = 'Closure reason is mandatory when closing a report.';
        } else {
            try {
                $pdo->beginTransaction();

                $schemaStatus = specToSchema($targetStatus);
                $previousSpecStatus = schemaToSpec($schemaStatus);

                $updateFields = ['status = :status'];
                $updateParams = [':status' => $schemaStatus];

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

                if ($assignTo > 0) {
                    $updateFields[] = 'assigned_bplo_user_id = :assign_to';
                    $updateParams[':assign_to'] = $assignTo;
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
                    ':report_id'         => $reportId,
                    ':previous_status'   => $previousSpecStatus,
                    ':new_status'        => $targetStatus,
                    ':closure_reason'    => $closureReason !== '' ? $closureReason : null,
                    ':changed_by_bplo_id'=> (int) $bploUser['id'],
                ]);

                $row = $pdo->prepare('SELECT reference_code, station_id FROM price_discrepancy_reports WHERE id = :id LIMIT 1');
                $row->execute([':id' => $reportId]);
                $reportRow = $row->fetch();
                $refCode = (string) ($reportRow['reference_code'] ?? '');
                $stationId = (int) ($reportRow['station_id'] ?? 0);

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
                    'actor_id'       => (int) $bploUser['id'],
                    'bplo_user_id'   => (int) $bploUser['id'],
                ]);

                $pdo->commit();
                $success = sprintf('Report %s updated to %s.', $refCode, $targetStatus);
            } catch (Throwable) {
                $pdo->rollBack();
                $errors[] = 'Unable to update report due to a database error.';
            }
        }
    }
}

// ---------- List query ----------
$listConditions = [];
$listParams = [];

if ($search !== '') {
    $listConditions[] = '(r.reference_code LIKE :search_ref OR s.station_name LIKE :search_station OR m.full_name LIKE :search_motorist)';
    $searchLike = '%' . $search . '%';
    $listParams[':search_ref'] = $searchLike;
    $listParams[':search_station'] = $searchLike;
    $listParams[':search_motorist'] = $searchLike;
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

// Dropdown data
$stations = $pdo->query('SELECT id, station_name FROM gasoline_stations WHERE is_active = 1 ORDER BY station_name ASC')->fetchAll();
$bploUsers = $pdo->query('SELECT id, full_name, email, role FROM bplo_users WHERE is_active = 1 ORDER BY full_name ASC')->fetchAll();

require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Discrepancy Reports</h2>
      <span class="text-muted" style="font-size:0.8rem;">
        Reports originate from the Public Motorist Portal. BPLO receives, reviews, and case-manages each submission.
      </span>
    </div>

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
      <div class="bplo-empty-state">Discrepancy report not found.</div>
      <div class="bplo-form-actions" style="margin-top:12px;">
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/discrepancies.php">Back to Report List</a>
      </div>
    <?php elseif ($report !== null): ?>
      <!-- ============ 6-SECTION DOSSIER VIEW ============ -->
      <div style="margin-bottom:20px;">
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/discrepancies.php">&#8592; Back to Report List</a>
      </div>

      <div class="bplo-grid-2" style="margin-bottom:20px;">
        <div class="bplo-card" style="margin-bottom:0; padding:0;">
          <div class="bplo-card-header" style="padding:16px 20px;">
            <h2 class="bplo-card-title" style="margin:0; font-size:1rem;">Report #<?= e($report['reference_code']) ?></h2>
            <span class="bplo-badge badge-under-review" style="float:right;">
              <?= e($report['status_spec']) ?>
            </span>
          </div>
          <div style="padding:16px 20px;">
            <table class="bplo-table table-compact" style="margin:0;">
              <tbody>
                <tr>
                  <th style="width:34%;">Reference Code</th>
                  <td><?= e($report['reference_code']) ?></td>
                </tr>
                <tr>
                  <th>Status</th>
                  <td>
                    <span class="bplo-badge badge-under-review"><?= e($report['status_spec']) ?></span>
                  </td>
                </tr>
                <tr>
                  <th>Station</th>
                  <td><?= e($report['station_name']) ?> <span class="text-muted" style="font-size:0.78rem;">(<?= e($report['brand']) ?> · <?= e($report['permit_number']) ?>)</span></td>
                </tr>
                <tr>
                  <th>Fuel Type</th>
                  <td><?= e($report['fuel_name']) ?> <span class="text-muted" style="font-size:0.78rem;">(<?= e($report['fuel_code'] ?? '') ?>)</span></td>
                </tr>
                <tr>
                  <th>Reported Price</th>
                  <td><strong><?= e(formatPeso($report['reported_price'])) ?></strong></td>
                </tr>
                <tr>
                  <th>Posted Price</th>
                  <td><strong><?= e(formatPeso($report['posted_price'])) ?></strong></td>
                </tr>
                <tr>
                  <th>Submitted</th>
                  <td><?= e(date('M j, Y g:i A', strtotime($report['created_at']))) ?></td>
                </tr>
                <tr>
                  <th>Assigned BPLO</th>
                  <td><?= e($assignedBplo['full_name'] ?? 'Unassigned') ?></td>
                </tr>
                <tr>
                  <th>Resolved At</th>
                  <td><?= $report['resolved_at'] !== null ? e(date('M j, Y g:i A', strtotime($report['resolved_at']))) : '—' ?></td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <div class="bplo-card" style="margin-bottom:0; padding:0;">
          <div class="bplo-card-header" style="padding:16px 20px;">
            <h2 class="bplo-card-title" style="margin:0; font-size:1rem;">Update Case Status</h2>
          </div>
          <div style="padding:16px 20px;">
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
                <span class="text-muted" style="font-size:0.78rem; display:block; margin-top:4px;">
                  Setting to Closed records a resolution timestamp and requires a closure reason in BPLO Notes.
                </span>
              </div>

              <div class="form-group">
                <label class="form-label" for="assign_to">Assign BPLO User</label>
                <select class="form-control" id="assign_to" name="assign_to">
                  <option value="0"><?= e($assignedBplo['full_name'] ?? 'Unassigned') ?></option>
                  <?php foreach ($bploUsers as $bu): ?>
                    <option value="<?= (int) $bu['id'] ?>" <?= (!empty($assignedBplo['id']) && $assignedBplo['id'] === (int) $bu['id']) ? 'selected' : '' ?>><?= e($bu['full_name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="form-group">
                <label class="form-label" for="bplo_notes">BPLO Notes / Closure Reason</label>
                <textarea class="form-control" id="bplo_notes" name="bplo_notes" rows="3"><?= e($report['bplo_notes'] ?? '') ?></textarea>
                <span class="text-muted" style="font-size:0.78rem; display:block; margin-top:4px;">
                  Review findings, actions taken, DOE referral notes, and closure reason (mandatory when status is Closed).
                </span>
              </div>

              <div class="form-group">
                <label class="form-label" for="closure_reason">Closure Reason</label>
                <textarea class="form-control" id="closure_reason" name="closure_reason" rows="2"><?= e($report['closure_reason'] ?? '') ?></textarea>
                <span class="text-muted" style="font-size:0.78rem; display:block; margin-top:4px;">
                  Mandatory, immutable closure rationale recorded when the case is set to Closed.
                </span>
              </div>

              <div class="bplo-form-actions">
                <button class="btn btn-primary" type="submit">Save Case Update</button>
              </div>
            </form>
          </div>
        </div>
      </div>

      <!-- Section 1: Report Information (with BPLO-only motorist profile) -->
      <div class="bplo-card" style="margin-top:20px;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">1. Report Information</h2>
        </div>
        <div class="bplo-grid-2" style="margin-top:12px;">
          <div class="bplo-card" style="margin-bottom:0; padding:16px;">
            <p><strong>Reported By:</strong> <?= e($motorist['full_name'] ?? '—') ?></p>
            <p><strong>Motorist Reference:</strong> Motorist #<?= e((string) ($motorist['id'] ?? '')) ?></p>
          </div>
          <div class="bplo-card" style="margin-bottom:0; padding:16px;">
            <p><strong>Station:</strong> <?= e($report['station_name']) ?></p>
            <p><strong>Brand:</strong> <?= e($report['brand']) ?></p>
            <p><strong>Barangay / Address:</strong> <?= e($report['barangay']) ?>, <?= e($report['address']) ?></p>
            <p><strong>Permit No.:</strong> <?= e($report['permit_number']) ?></p>
          </div>
        </div>
      </div>

      <!-- Section 2: Motorist Description -->
      <div class="bplo-card" style="margin-top:20px;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">2. Motorist Description</h2>
        </div>
        <div style="padding:16px 20px;">
          <p style="white-space:pre-wrap; font-size:0.89rem;"><?= e($report['description']) ?></p>
        </div>
      </div>

      <!-- Section 3: Submitted Evidence -->
      <div class="bplo-card" style="margin-top:20px;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">3. Submitted Evidence</h2>
        </div>
        <div style="padding:16px 20px;">
          <?php if ($report['evidence_path'] !== null && $report['evidence_path'] !== '' && preg_match('/\.(jpg|jpeg|png|webp)$/i', $report['evidence_path'])): ?>
            <img src="<?= e($report['evidence_path']) ?>" alt="Submitted evidence" style="max-width:300px; max-height:200px; border:1px solid var(--bplo-border); border-radius:4px;">
          <?php else: ?>
            <span class="text-muted">No evidence image submitted.</span>
          <?php endif; ?>
        </div>
      </div>

      <!-- Section 4: Initial Review Findings -->
      <div class="bplo-card" style="margin-top:20px;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">4. Initial Review Findings</h2>
        </div>
        <div style="padding:16px 20px;">
          <p><strong>Reported Price:</strong> <?= e(formatPeso($report['reported_price'])) ?></p>
          <p><strong>Posted Price:</strong> <?= e(formatPeso($report['posted_price'])) ?></p>
          <p><strong>Price Delta:</strong>
            <span style="font-weight:600; color:<?= ($report['reported_price'] > $report['posted_price'] ? '#a51d24' : '#146c2e') ?>;">
              <?= e(sprintf('%+₱%.2f', $report['reported_price'] - $report['posted_price'])) ?>/L
            </span>
          </p>
          <p><strong>Station Response:</strong><br>
            <?= $report['station_response'] !== null && $report['station_response'] !== ''
              ? e($report['station_response'])
              : '<span class="text-muted">No station response yet.</span>' ?>
          </p>
          <p><strong>BPLO Notes:</strong><br>
            <?= $report['bplo_notes'] !== null && $report['bplo_notes'] !== ''
              ? e($report['bplo_notes'])
              : '<span class="text-muted">No BPLO notes yet.</span>' ?>
          </p>
        </div>
      </div>

      <!-- Section 5: Actions Taken (Gmail clarification prompts) -->
      <div class="bplo-card" style="margin-top:20px;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">5. Actions Taken</h2>
        </div>
        <div style="padding:16px 20px;">
          <p class="text-muted" style="font-size:0.85rem;">
            Clarification prompts are sent to the station via Gmail with reported details only —
            no motorist identity is disclosed and there is no in-app reply channel from BPLO to the motorist.
          </p>
          <?php if ($notifications === []): ?>
            <div class="bplo-empty-state" style="text-align:left;">No actions logged for this report yet.</div>
          <?php else: ?>
            <table class="bplo-table table-compact" style="margin:0;">
              <thead>
                <tr>
                  <th style="width:22%;">Type</th>
                  <th style="width:26%;">Title</th>
                  <th style="width:22%;">Read</th>
                  <th style="width:16%;">Email Sent</th>
                  <th style="width:14%;">Created</th>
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
          <?php endif; ?>
        </div>
      </div>

      <!-- Section 6: DOE Referral Information -->
      <div class="bplo-card" style="margin-top:20px;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">6. DOE Referral Information</h2>
        </div>
        <div style="padding:16px 20px;">
          <p><strong>Status Transitions:</strong> Submitted &rarr; Under Review &rarr; Contacted Station &rarr; Resolved &rarr; Referred to DOE &rarr; Closed/Dismissed</p>
          <p><strong>Current Status:</strong>
            <span class="bplo-badge badge-under-review"><?= e($report['status_spec']) ?></span>
          </p>
          <p><strong>Closure Reason (BPLO Notes):</strong><br>
            <?= ($report['status_spec'] === 'Closed' || $report['status_spec'] === 'Dismissed') && !empty($report['closure_reason'])
              ? e($report['closure_reason'])
              : (($report['status_spec'] === 'Closed' || $report['status_spec'] === 'Dismissed') && !empty($report['bplo_notes'])
                  ? e($report['bplo_notes'])
                  : '<span class="text-muted">Not yet closed — closure reason required when status is Closed or Dismissed.</span>') ?>
          </p>
        </div>
      </div>

    <?php else: ?>
      <!-- ============ LIST VIEW ============ -->
      <form method="get" action="" class="bplo-toolbar" style="margin-bottom:16px; gap:8px; flex-wrap:wrap;">
        <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
          <label class="form-label" style="margin:0; font-size:0.85rem;">Search</label>
          <input class="form-control" type="text" name="search" value="<?= e($search) ?>" placeholder="Ref code (RPT-2026-XXXX), station, or motorist" style="width:260px; display:inline-block;">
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
        <div class="bplo-table-wrap" style="overflow-x: auto;">
          <table class="bplo-table table-compact">
            <thead>
              <tr>
                <th style="width:14%;">Reference</th>
                <th style="width:18%;">Station</th>
                <th style="width:16%;">Motorist</th>
                <th style="width:14%;">Fuel Type</th>
                <th style="width:12%;">Reported Price</th>
                <th style="width:12%;">Posted Price</th>
                <th style="width:12%;">Status</th>
                <th style="width:12%;">Assigned To</th>
                <th style="width:12%;">Created</th>
                <th style="width:14%;">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($reports as $r): ?>
                <tr>
                  <td><strong><?= e($r['reference_code']) ?></strong></td>
                  <td><?= e($r['station_name']) ?></td>
                  <td><?= e($r['motorist_name'] ?? '—') ?></td>
                  <td><?= e($r['fuel_name']) ?> <span class="text-muted" style="font-size:0.72rem;">(<?= e($r['fuel_code'] ?? '') ?>)</span></td>
                  <td><?= e(formatPeso($r['reported_price'])) ?></td>
                  <td><?= e(formatPeso($r['posted_price'])) ?></td>
                  <td>
                    <span class="bplo-badge badge-under-review"><?= e($r['status_spec']) ?></span>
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
    <?php endif; ?>
  </div>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
