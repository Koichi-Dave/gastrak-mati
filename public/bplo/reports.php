<?php
/**
 * BPLO Portal — Module 6: Monitoring Reports
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

$bploUser = requireBplo();
$pdo = getDB();

$pageTitle = 'Monitoring Reports';
$activeNav = 'reports';

// Ensure reports storage directory exists (outside public web root)
$reportsDir = ROOT_PATH . '/storage/reports';
if (!is_dir($reportsDir)) {
    @mkdir($reportsDir, 0775, true);
}

// Ensure generated_reports table exists (immutable snapshot registry)
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS `generated_reports` (
      `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `report_name` VARCHAR(255) NOT NULL,
      `report_type` ENUM('station_registry','current_prices','price_history','price_summary','station_update_status') NOT NULL,
      `filters_json` TEXT NULL,
      `period_start` DATE NULL,
      `period_end` DATE NULL,
      `row_count` INT UNSIGNED NOT NULL DEFAULT 0,
      `file_path_pdf` VARCHAR(500) NULL,
      `file_path_csv` VARCHAR(500) NULL,
      `generated_by` INT UNSIGNED NOT NULL,
      `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `idx_gr_type` (`report_type`),
      KEY `idx_gr_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$errors = [];
$success = null;
$previewRows = [];
$previewColumns = [];
$reportName = '';
$reportType = 'station_registry';
$periodStart = '';
$periodEnd = '';
$rowCount = 0;
$rowsCapped = false;
$generatedReportId = null;

$reportTypes = [
    'station_registry'     => 'Station Registry Report',
    'current_prices'       => 'Current Fuel Price Report',
    'price_history'        => 'Fuel Price History Report',
    'price_summary'        => 'Price Summary Report',
    'station_update_status'=> 'Station Price Update Report',
];

// ---------- Helpers ----------

function buildReportFilename(string $prefix, string $ext): string
{
    return $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
}

function writePdf(string $path, array $columns, array $rows, string $title, string $subtitle): bool
{
    $titleEsc = addcslashes($title, '()\\');
    $subEsc = addcslashes($subtitle, '()\\');
    $colsEsc = addcslashes(implode('   ', $columns), '()\\');

    $textStream = 'BT' . "\n" . '/F1 12 Tf' . "\n" . '50 750 Td' . "\n" . '(' . $titleEsc . ') Tj' . "\n" . '0 -20 Td' . "\n" . '/F1 10 Tf' . "\n" . '(' . $subEsc . ') Tj' . "\n" . '0 -30 Td' . "\n";
    $textStream .= '/F1 10 Tf' . "\n" . '(' . $colsEsc . ') Tj' . "\n" . '0 -15 Td' . "\n";

    $lineNum = 0;
    $maxPerPage = 45;
    foreach ($rows as $row) {
        if ($lineNum++ >= $maxPerPage) {
            $textStream .= 'ET' . "\n" . 'showpage' . "\n" . 'BT' . "\n" . '/F1 10 Tf' . "\n" . '50 750 Td' . "\n" . '0 -20 Td' . "\n" . '/F1 10 Tf' . "\n" . '(' . $colsEsc . ') Tj' . "\n" . '0 -15 Td' . "\n";
            $lineNum = 0;
        }
        $line = implode('   ', array_map(
            static fn($c) => substr(addcslashes((string) ($row[$c] ?? ''), '()\\'), 0, 40),
            $columns
        ));
        $textStream .= '(' . addcslashes($line, '()\\') . ') Tj' . "\n" . '0 -12 Td' . "\n";
    }
    $textStream .= 'ET' . "\n";

    $streamLength = strlen($textStream);
    $streamObjNum = 3;

    $obj1 = '1 0 obj' . "\n" . '<< /Type /Catalog /Pages 2 0 R >>' . "\n" . 'endobj' . "\n";
    $obj2 = '2 0 obj' . "\n" . '<< /Type /Pages /Kids [3 0 R] /Count 1 >>' . "\n" . 'endobj' . "\n";
    $obj3 = $streamObjNum . ' 0 obj' . "\n" . '<< /Length ' . $streamLength . ' >>' . "\n" . 'stream' . "\n" . $textStream . 'endstream' . "\n" . 'endobj' . "\n";
    $pageObj = '4 0 obj' . "\n" . '<< /Type /Page /Parent 2 0 R /Resources << /Font << /F1 5 0 R >> >> /MediaBox [0 0 612 792] /Contents ' . $streamObjNum . ' 0 R >>' . "\n" . 'endobj' . "\n";
    $fontObj = '5 0 obj' . "\n" . '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>' . "\n" . 'endobj' . "\n";

    $pdfHeader = '%PDF-1.4' . "\n";
    $objects = [$obj1, $obj2, $obj3, $pageObj, $fontObj];
    $offset = strlen($pdfHeader);
    $xref = [];
    foreach ($objects as $obj) {
        $xref[] = $offset;
        $offset += strlen($obj);
    }
    $xrefOffset = strlen($pdfHeader);
    foreach ($objects as $obj) {
        $xrefOffset += strlen($obj);
    }

    $pdf = $pdfHeader . implode('', $objects);
    $pdf .= 'xref' . "\n" . '0 ' . (count($objects) + 1) . "\n" . '0000000000 65535 f ' . "\n";
    foreach ($xref as $off) {
        $pdf .= sprintf('%010d 00000 n ' . "\n", $off);
    }
    $pdf .= 'trailer' . "\n" . '<< /Size ' . (count($objects) + 1) . ' /Root 1 0 R >>' . "\n" . 'startxref' . "\n" . $xrefOffset . "\n" . '%%EOF';

    return (bool) @file_put_contents($path, $pdf);
}

function csvSafeLocal(string|int|float|null $value): string
{
    $str = (string) ($value ?? '');
    if ($str !== '' && preg_match('/^[\s]*[=+\-@\t\r]/', $str) === 1) {
        return "'" . $str;
    }
    return $str;
}

// ---------- POST: Generate report ----------
if (isPost() && isset($_POST['action_generate'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    } else {
        $reportName = trim((string) ($_POST['report_name'] ?? ''));
        $reportType = (string) ($_POST['report_type'] ?? 'station_registry');
        $periodStart = trim((string) ($_POST['period_start'] ?? ''));
        $periodEnd = trim((string) ($_POST['period_end'] ?? ''));

        if (!array_key_exists($reportType, $reportTypes, true)) {
            $errors[] = 'Invalid report type selected.';
        }

        $today = (new DateTimeImmutable())->format('Y-m-d');
        $startDateObj = null;
        $endDateObj = null;

        if ($periodStart !== '') {
            if (!DateTimeImmutable::createFromFormat('Y-m-d', $periodStart)) {
                $errors[] = 'Invalid period start date.';
            } elseif ($periodStart > $today) {
                $errors[] = 'Period start date cannot be in the future.';
            } else {
                $startDateObj = new DateTimeImmutable($periodStart . ' 00:00:00');
            }
        }
        if ($periodEnd !== '') {
            if (!DateTimeImmutable::createFromFormat('Y-m-d', $periodEnd)) {
                $errors[] = 'Invalid period end date.';
            } elseif ($periodEnd > $today) {
                $errors[] = 'Period end date cannot be in the future.';
            } else {
                $endDateObj = new DateTimeImmutable($periodEnd . ' 23:59:59');
            }
        }
        if ($startDateObj !== null && $endDateObj !== null && $startDateObj > $endDateObj) {
            $errors[] = 'Period start date cannot be after period end date.';
        }

        if ($errors === []) {
            if ($reportName === '') {
                $reportName = ucfirst(str_replace('_', ' ', $reportType)) . ' Report'
                    . ($periodStart !== '' ? ' (' . $periodStart : '')
                    . ($periodEnd !== '' ? ' to ' . $periodEnd : '')
                    . ($periodStart !== '' || $periodEnd !== '' ? ')' : '');
            }

            try {
                $pdo->beginTransaction();

                $conditions = [];
                $params = [];
                $whereSql = '';

                if ($startDateObj !== null) {
                    $conditions[] = 'fp.effective_at >= :period_start';
                    $params[':period_start'] = $startDateObj->format('Y-m-d H:i:s');
                }
                if ($endDateObj !== null) {
                    $conditions[] = 'fp.effective_at <= :period_end';
                    $params[':period_end'] = $endDateObj->format('Y-m-d H:i:s');
                }
                if ($conditions !== []) {
                    $whereSql = 'WHERE ' . implode(' AND ', $conditions);
                }

                if ($reportType === 'station_registry') {
                    $sql = '
                        SELECT gs.station_name AS "Station Name", gs.brand AS Brand,
                               gs.barangay AS Barangay, gs.address AS Address,
                               gs.permit_number AS "Permit No.", gs.contact_number AS "Contact No.",
                               gs.operating_status AS "Operating Status", gs.stock_status AS "Stock Status",
                               sa.full_name AS "Manager Name", sa.email AS "Manager Email",
                               CASE WHEN gs.is_active = 1 THEN \'Active\' ELSE \'Inactive\' END AS "Account Status",
                               CASE WHEN gs.onboarding_completed = 1 THEN \'Onboarded\' ELSE \'Pending\' END AS "Onboarding"
                        FROM gasoline_stations gs
                        LEFT JOIN station_accounts sa ON sa.station_id = gs.id
                        ORDER BY gs.station_name ASC
                        LIMIT 10000';
                    $stmt = $pdo->query($sql);
                    $previewColumns = ['Station Name','Brand','Barangay','Address','Permit No.','Contact No.','Operating Status','Stock Status','Manager Name','Manager Email','Account Status','Onboarding'];
                } elseif ($reportType === 'current_prices') {
                    $sql = '
                        SELECT gs.station_name AS "Station Name", gs.barangay AS Barangay, gs.address AS Address,
                               ft.name AS "Fuel Type", ft.code AS "Fuel Code",
                               fp.price AS "Latest Price", fp.previous_price AS "Previous Price", fp.price_change AS "Price Change",
                               fp.effective_at AS "Effective Date", fp.created_at AS "Submitted At",
                               sa.full_name AS "Submitted By"
                        FROM fuel_prices fp
                        INNER JOIN gasoline_stations gs ON gs.id = fp.station_id
                        INNER JOIN station_fuel_types sft ON sft.station_id = fp.station_id AND sft.fuel_type_id = fp.fuel_type_id
                        INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
                        LEFT JOIN station_accounts sa ON sa.station_id = gs.id
                        WHERE fp.is_current = 1 AND gs.is_active = 1 AND ft.is_active = 1 AND sft.is_offered = 1
                        ' . $whereSql . '
                        ORDER BY gs.station_name ASC, ft.name ASC
                        LIMIT 10000';
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $previewColumns = ['Station Name','Barangay','Address','Fuel Type','Fuel Code','Latest Price','Previous Price','Price Change','Effective Date','Submitted At','Submitted By'];
                } elseif ($reportType === 'price_history') {
                    $sql = '
                        SELECT fp.created_at AS "Submitted At", fp.effective_at AS "Effective Date",
                               gs.station_name AS "Station Name", ft.name AS "Fuel Type", ft.code AS "Fuel Code",
                               fp.previous_price AS "Previous Price", fp.price AS "Submitted Price", fp.price_change AS "Price Change",
                               sa.full_name AS "Submitted By", fp.notes AS "Board Photo"
                        FROM fuel_prices fp
                        INNER JOIN gasoline_stations gs ON gs.id = fp.station_id
                        INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
                        LEFT JOIN station_accounts sa ON sa.station_id = gs.id
                        ' . $whereSql . '
                        ORDER BY fp.created_at DESC, fp.id DESC
                        LIMIT 10000';
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $previewColumns = ['Submitted At','Effective Date','Station Name','Fuel Type','Fuel Code','Previous Price','Submitted Price','Price Change','Submitted By','Board Photo'];
                } elseif ($reportType === 'price_summary') {
                    $sql = '
                        SELECT ft.name AS "Fuel Type", ft.code AS "Fuel Code",
                               COUNT(DISTINCT fp.station_id) AS "Reporting Stations",
                               ROUND(MIN(fp.price), 2) AS "Min Price", ROUND(MAX(fp.price), 2) AS "Max Price",
                               ROUND(AVG(fp.price), 2) AS "Avg Price"
                        FROM fuel_prices fp
                        INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
                        INNER JOIN gasoline_stations gs ON gs.id = fp.station_id
                        WHERE gs.is_active = 1 AND ft.is_active = 1 AND fp.is_current = 1
                        ' . $whereSql . '
                        GROUP BY ft.id, ft.name, ft.code
                        ORDER BY ft.sort_order ASC, ft.id ASC
                        LIMIT 10000';
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $previewColumns = ['Fuel Type','Fuel Code','Reporting Stations','Min Price','Max Price','Avg Price'];
                } elseif ($reportType === 'station_update_status') {
                    $sql = '
                        SELECT gs.station_name AS "Station Name", gs.barangay AS Barangay,
                               COUNT(fp.id) AS "Price Submissions",
                               MAX(fp.effective_at) AS "Last Update",
                               CASE WHEN MAX(fp.effective_at) IS NULL THEN \'Not Updated\'
                                    WHEN MAX(fp.effective_at) >= :cutoff_date THEN \'Updated\'
                                    ELSE \'Outdated\' END AS "Update Status"
                        FROM gasoline_stations gs
                        LEFT JOIN fuel_prices fp ON fp.station_id = gs.id AND fp.is_current = 1
                        WHERE gs.is_active = 1 AND gs.onboarding_completed = 1
                        GROUP BY gs.id, gs.station_name, gs.barangay
                        ORDER BY gs.station_name ASC
                        LIMIT 10000';
                    $cutoff = (new DateTimeImmutable('-7 days'))->format('Y-m-d H:i:s');
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute([':cutoff_date' => $cutoff]);
                    $previewColumns = ['Station Name','Barangay','Price Submissions','Last Update','Update Status'];
                }

                $previewRows = $stmt->fetchAll();
                $rowCount = count($previewRows);
                $rowsCapped = $rowCount >= 10000;

                // Save CSV snapshot
                $csvFile = buildReportFilename('report_' . $reportType, 'csv');
                $csvPath = $reportsDir . '/' . $csvFile;
                $csvHandle = fopen($csvPath, 'w');
                if ($csvHandle !== false) {
                    fputcsv($csvHandle, array_map('csvSafeLocal', $previewColumns));
                    foreach ($previewRows as $row) {
                        fputcsv($csvHandle, array_map('csvSafeLocal', array_values($row)));
                    }
                    fclose($csvHandle);
                }

                // Save PDF snapshot
                $pdfFile = buildReportFilename('report_' . $reportType, 'pdf');
                $pdfPath = $reportsDir . '/' . $pdfFile;
                $pdfTitle = $reportName;
                $pdfSubtitle = 'Report Type: ' . $reportTypes[$reportType]
                    . ' | Generated: ' . date('M j, Y g:i A')
                    . ' | Rows: ' . $rowCount;
                writePdf($pdfPath, $previewColumns, $previewRows, $pdfTitle, $pdfSubtitle);

                // Insert registry row
                $filters = [
                    'report_name' => $reportName,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'report_type' => $reportType,
                ];
                $insertStmt = $pdo->prepare(
                    'INSERT INTO generated_reports
                        (report_name, report_type, filters_json, period_start, period_end, row_count, file_path_pdf, file_path_csv, generated_by)
                     VALUES
                        (:report_name, :report_type, :filters_json, :period_start, :period_end, :row_count, :file_path_pdf, :file_path_csv, :generated_by)'
                );
                $periodStartDb = $periodStart !== '' ? $periodStart : null;
                $periodEndDb = $periodEnd !== '' ? $periodEnd : null;
                $insertStmt->execute([
                    ':report_name'      => $reportName,
                    ':report_type'      => $reportType,
                    ':filters_json'     => json_encode($filters),
                    ':period_start'     => $periodStartDb,
                    ':period_end'       => $periodEndDb,
                    ':row_count'        => $rowCount,
                    ':file_path_pdf'    => $pdfPath,
                    ':file_path_csv'    => $csvPath,
                    ':generated_by'     => (int) $bploUser['id'],
                ]);
                $generatedReportId = (int) $pdo->lastInsertId();

                logActivity(
                    $pdo,
                    'bplo_user',
                    (int) $bploUser['id'],
                    'Generated Report',
                    sprintf('Generated "%s" (%s) with %d row(s).', $reportName, $reportTypes[$reportType], $rowCount)
                );

                $pdo->commit();
                $success = sprintf('Report "%s" generated with %d row(s).', $reportName, $rowCount);
                if ($rowsCapped) {
                    $success .= ' Results capped at 10,000 rows.';
                }
            } catch (Throwable) {
                $pdo->rollBack();
                $errors[] = 'Unable to generate report due to a database error.';
            }
        }
    }
}

// ---------- GET: Download snapshot ----------
$downloadId = filter_input(INPUT_GET, 'download_csv', FILTER_VALIDATE_INT);
$isPdf = false;
if ($downloadId === false || $downloadId === null) {
    $downloadId = filter_input(INPUT_GET, 'download_pdf', FILTER_VALIDATE_INT);
    $isPdf = true;
}

if ($downloadId !== false && $downloadId !== null && $downloadId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM generated_reports WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $downloadId]);
    $snapshot = $stmt->fetch();
    if ($snapshot !== false) {
        $filePath = $isPdf ? $snapshot['file_path_pdf'] : $snapshot['file_path_csv'];
        $mime = $isPdf ? 'application/pdf' : 'text/csv';
        $ext = $isPdf ? 'pdf' : 'csv';
        $downloadName = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $snapshot['report_name']) . '_' . $snapshot['id'] . '.' . $ext;
        if (is_file($filePath)) {
            logActivity(
                $pdo,
                'bplo_user',
                (int) $bploUser['id'],
                'Downloaded Report Snapshot',
                sprintf('Downloaded %s snapshot of report id %d ("%s").', $isPdf ? 'PDF' : 'CSV', $downloadId, $snapshot['report_name'])
            );
            header('Content-Type: ' . $mime);
            header('Content-Disposition: attachment; filename="' . $downloadName . '"');
            header('Content-Length: ' . filesize($filePath));
            header('Cache-Control: no-cache, must-revalidate');
            readfile($filePath);
            exit;
        }
    }
    header('Location: ' . BASE_URL . '/bplo/reports.php');
    exit;
}

// ---------- Load saved snapshots ----------
$snapshots = $pdo->query(
    'SELECT id, report_name, report_type, period_start, period_end, row_count, created_at
     FROM generated_reports
     ORDER BY created_at DESC
     LIMIT 50'
)->fetchAll();

require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Monitoring Reports</h2>
      <span class="text-muted" style="font-size:0.8rem;">
        Build, preview, and export immutable monitoring report snapshots.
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

    <div class="bplo-grid-2" style="margin-top:16px;">
      <div class="bplo-card" style="margin-bottom:0;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">Report Builder</h2>
        </div>
        <form method="post" action="" novalidate>
          <?= csrfField() ?>
          <input type="hidden" name="action_generate" value="1">

          <div class="form-group">
            <label class="form-label" for="report_type">Report Type</label>
            <select class="form-control" id="report_type" name="report_type" required>
              <?php foreach ($reportTypes as $type => $label): ?>
                <option value="<?= e($type) ?>" <?= $reportType === $type ? 'selected' : '' ?>><?= e($label) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-group">
            <label class="form-label" for="report_name">Report Name (optional)</label>
            <input class="form-control" type="text" id="report_name" name="report_name" value="<?= e($reportName) ?>" placeholder="Auto-generated if blank">
          </div>

          <div class="form-group" style="display:flex; gap:12px; flex-wrap:wrap;">
            <div style="flex:1; min-width:140px;">
              <label class="form-label" style="display:block; margin-bottom:4px; font-size:0.85rem;">Period Start</label>
              <input class="form-control" type="date" id="period_start" name="period_start" value="<?= e($periodStart) ?>">
            </div>
            <div style="flex:1; min-width:140px;">
              <label class="form-label" style="display:block; margin-bottom:4px; font-size:0.85rem;">Period End</label>
              <input class="form-control" type="date" id="period_end" name="period_end" value="<?= e($periodEnd) ?>">
            </div>
          </div>

          <div class="bplo-form-actions" style="margin-top:16px;">
            <button class="btn btn-primary" type="submit">Generate &amp; Preview Report</button>
          </div>
        </form>
      </div>

      <div class="bplo-card" style="margin-bottom:0;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">Preview</h2>
        </div>
        <?php if ($previewRows === [] && $success === null): ?>
          <div class="bplo-empty-state">Generate a report to see the on-screen preview.</div>
        <?php else: ?>
          <?php if ($rowsCapped): ?>
            <div class="alert alert-warning" role="status" style="margin-bottom:12px;">
              Result set capped at 10,000 rows.
            </div>
          <?php endif; ?>
          <div style="overflow-x: auto;">
            <table class="bplo-table table-compact">
              <thead>
                <tr>
                  <?php foreach ($previewColumns as $col): ?>
                    <th><?= e($col) ?></th>
                  <?php endforeach; ?>
                </tr>
              </thead>
              <tbody>
                <?php if ($previewRows === []): ?>
                  <tr><td colspan="<?= count($previewColumns) ?>" class="bplo-empty-state" style="text-align:center; padding:16px;">No data found for the selected filters.</td></tr>
                <?php else: ?>
                  <?php foreach ($previewRows as $row): ?>
                    <tr>
                      <?php foreach ($previewColumns as $col): ?>
                        <td><?= e($row[$col] ?? '—') ?></td>
                      <?php endforeach; ?>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <!-- Saved Snapshots -->
    <div class="bplo-card" style="margin-top:20px;">
      <div class="bplo-card-header">
        <h2 class="bplo-card-title">Saved Report Snapshots</h2>
      </div>
      <?php if ($snapshots === []): ?>
        <div class="bplo-empty-state">No saved report snapshots yet.</div>
      <?php else: ?>
        <div style="overflow-x: auto;">
          <table class="bplo-table table-compact">
            <thead>
              <tr>
                <th style="width:26%;">Report Name</th>
                <th style="width:14%;">Report Type</th>
                <th style="width:14%;">Period Start</th>
                <th style="width:14%;">Period End</th>
                <th style="width:10%;">Rows</th>
                <th style="width:12%;">Generated</th>
                <th style="width:10%;">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($snapshots as $snap): ?>
                <tr>
                  <td><strong><?= e($snap['report_name']) ?></strong></td>
                  <td><?= e($reportTypes[$snap['report_type']] ?? $snap['report_type']) ?></td>
                  <td><?= $snap['period_start'] !== null ? e($snap['period_start']) : '—' ?></td>
                  <td><?= $snap['period_end'] !== null ? e($snap['period_end']) : '—' ?></td>
                  <td><?= (int) $snap['row_count'] ?></td>
                  <td><?= e(date('M j, Y g:i A', strtotime($snap['created_at']))) ?></td>
                  <td>
                    <div style="display:flex; gap:4px;">
                      <?php if (!empty($snap['file_path_csv']) && is_file($snap['file_path_csv'])): ?>
                        <a class="btn btn-secondary" href="<?= e(BASE_URL . '/bplo/reports.php?download_csv=' . (int) $snap['id']) ?>" style="font-size:0.72rem; padding:2px 6px;">CSV</a>
                      <?php endif; ?>
                      <?php if (!empty($snap['file_path_pdf']) && is_file($snap['file_path_pdf'])): ?>
                        <a class="btn btn-secondary" href="<?= e(BASE_URL . '/bplo/reports.php?download_pdf=' . (int) $snap['id']) ?>" style="font-size:0.72rem; padding:2px 6px;">PDF</a>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
