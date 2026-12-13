<?php
/**
 * BPLO Portal — Module 6: Monitoring Reports
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/station_hours.php';

$bploUser = requireBplo();
$pdo = DatabaseConnection::getInstance();
ensureStationHoursColumns($pdo);

$pageTitle = 'Monitoring Reports';
$activeNav = 'reports';

// Ensure reports storage directory exists (outside public web root)
$reportsDir = ROOT_PATH . '/storage/reports';
if (!is_dir($reportsDir)) {
    @mkdir($reportsDir, 0775, true);
}

// Ensure generated_reports table exists (snapshot registry)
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
$activeSnapshot = null;

$reportTypes = [
    'station_registry'      => 'Station Registry Report',
    'current_prices'        => 'Current Fuel Price Report',
    'price_history'         => 'Fuel Price History Report',
    'price_summary'         => 'Price Summary Report',
    'station_update_status' => 'Station Price Update Report',
];

// ---------- Helpers ----------

function buildReportFilename(string $prefix, string $ext): string
{
    return $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
}

/**
 * Parse and validate optional Y-m-d period bounds.
 *
 * @return array{start: ?DateTimeImmutable, end: ?DateTimeImmutable, errors: array<int, string>}
 */
function parseReportPeriod(string $periodStart, string $periodEnd): array
{
    $errors = [];
    $today = (new DateTimeImmutable())->format('Y-m-d');
    $startDateObj = null;
    $endDateObj = null;

    if ($periodStart !== '') {
        $parsedStart = DateTimeImmutable::createFromFormat('Y-m-d', $periodStart);
        if (!$parsedStart || $parsedStart->format('Y-m-d') !== $periodStart) {
            $errors[] = 'Invalid period start date.';
        } elseif ($periodStart > $today) {
            $errors[] = 'Period start date cannot be in the future.';
        } else {
            $startDateObj = $parsedStart->setTime(0, 0, 0);
        }
    }

    if ($periodEnd !== '') {
        $parsedEnd = DateTimeImmutable::createFromFormat('Y-m-d', $periodEnd);
        if (!$parsedEnd || $parsedEnd->format('Y-m-d') !== $periodEnd) {
            $errors[] = 'Invalid period end date.';
        } elseif ($periodEnd > $today) {
            $errors[] = 'Period end date cannot be in the future.';
        } else {
            $endDateObj = $parsedEnd->setTime(23, 59, 59);
        }
    }

    if ($startDateObj !== null && $endDateObj !== null && $startDateObj > $endDateObj) {
        $errors[] = 'Period start date cannot be after period end date.';
    }

    return ['start' => $startDateObj, 'end' => $endDateObj, 'errors' => $errors];
}

/**
 * Query live MariaDB (gastrak_mati) dataset for a given report type and period.
 *
 * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>, capped: bool}
 */
function fetchReportDataset(
    PDO $pdo,
    string $reportType,
    ?DateTimeImmutable $startDateObj,
    ?DateTimeImmutable $endDateObj
): array {
    $conditions = [];
    $params = [];

    if ($startDateObj !== null) {
        $conditions[] = 'fp.effective_at >= :period_start';
        $params[':period_start'] = $startDateObj->format('Y-m-d H:i:s');
    }
    if ($endDateObj !== null) {
        $conditions[] = 'fp.effective_at <= :period_end';
        $params[':period_end'] = $endDateObj->format('Y-m-d H:i:s');
    }

    $whereSql = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';
    $extraAndSql = $conditions !== [] ? 'AND ' . implode(' AND ', $conditions) : '';

    $columns = [];
    $rows = [];

    if ($reportType === 'station_registry') {
        $regConditions = [];
        $regParams = [];
        if ($startDateObj !== null) {
            $regConditions[] = 'gs.created_at >= :period_start';
            $regParams[':period_start'] = $startDateObj->format('Y-m-d H:i:s');
        }
        if ($endDateObj !== null) {
            $regConditions[] = 'gs.created_at <= :period_end';
            $regParams[':period_end'] = $endDateObj->format('Y-m-d H:i:s');
        }
        $regWhere = $regConditions !== [] ? 'WHERE ' . implode(' AND ', $regConditions) : '';

        $sql = '
            SELECT gs.id, gs.operating_hours, gs.operating_status,
                   gs.temporary_operating_hours, gs.temporary_operating_status,
                   gs.temporary_hours_starts_at, gs.temporary_hours_ends_at,
                   gs.emergency_closed, gs.emergency_closed_at,
                   gs.station_name AS "Station Name", gs.brand AS Brand,
                   gs.barangay AS Barangay, gs.address AS Address,
                   gs.permit_number AS "Permit No.", gs.contact_number AS "Contact No.",
                   gs.stock_status AS "Stock Status",
                   sa.full_name AS "Manager Name", sa.email AS "Manager Email",
                   CASE WHEN gs.is_active = 1 THEN \'Active\' ELSE \'Inactive\' END AS "Account Status",
                   CASE WHEN gs.onboarding_completed = 1 THEN \'Onboarded\' ELSE \'Pending\' END AS "Onboarding"
            FROM gasoline_stations gs
            LEFT JOIN station_accounts sa ON sa.station_id = gs.id
            ' . $regWhere . '
            ORDER BY gs.station_name ASC
            LIMIT 10000';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($regParams);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['Operating Status'] = stationOperatingState($row)['operating_status'];
            unset(
                $row['id'],
                $row['operating_hours'],
                $row['operating_status'],
                $row['temporary_operating_hours'],
                $row['temporary_operating_status'],
                $row['temporary_hours_starts_at'],
                $row['temporary_hours_ends_at'],
                $row['emergency_closed'],
                $row['emergency_closed_at']
            );
        }
        unset($row);
        $columns = [
            'Station Name', 'Brand', 'Barangay', 'Address', 'Permit No.', 'Contact No.',
            'Operating Status', 'Stock Status', 'Manager Name', 'Manager Email', 'Account Status', 'Onboarding',
        ];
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
            ' . $extraAndSql . '
            ORDER BY gs.station_name ASC, ft.name ASC
            LIMIT 10000';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        $columns = [
            'Station Name', 'Barangay', 'Address', 'Fuel Type', 'Fuel Code',
            'Latest Price', 'Previous Price', 'Price Change', 'Effective Date', 'Submitted At', 'Submitted By',
        ];
    } elseif ($reportType === 'price_history') {
        $sql = '
            SELECT fp.created_at AS "Submitted At", fp.effective_at AS "Effective Date",
                   gs.station_name AS "Station Name", ft.name AS "Fuel Type", ft.code AS "Fuel Code",
                   fp.previous_price AS "Previous Price", fp.price AS "Submitted Price", fp.price_change AS "Price Change",
                   sa.full_name AS "Submitted By", fp.notes AS "Notes"
            FROM fuel_prices fp
            INNER JOIN gasoline_stations gs ON gs.id = fp.station_id
            INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
            LEFT JOIN station_accounts sa ON sa.station_id = gs.id
            ' . $whereSql . '
            ORDER BY fp.created_at DESC, fp.id DESC
            LIMIT 10000';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        $columns = [
            'Submitted At', 'Effective Date', 'Station Name', 'Fuel Type', 'Fuel Code',
            'Previous Price', 'Submitted Price', 'Price Change', 'Submitted By', 'Notes',
        ];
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
            ' . $extraAndSql . '
            GROUP BY ft.id, ft.name, ft.code, ft.sort_order
            ORDER BY ft.sort_order ASC, ft.id ASC
            LIMIT 10000';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        $columns = ['Fuel Type', 'Fuel Code', 'Reporting Stations', 'Min Price', 'Max Price', 'Avg Price'];
    } elseif ($reportType === 'station_update_status') {
        $refDate = $endDateObj ?? new DateTimeImmutable();
        $outdatedDays = (int) (defined('OUTDATED_DAYS_DEFAULT') ? OUTDATED_DAYS_DEFAULT : 7);
        $cutoff = $refDate->modify('-' . $outdatedDays . ' days')->format('Y-m-d H:i:s');
        $statusParams = [':cutoff_date' => $cutoff];
        $joinRange = '';
        if ($startDateObj !== null) {
            $joinRange .= ' AND fp.effective_at >= :period_start';
            $statusParams[':period_start'] = $startDateObj->format('Y-m-d H:i:s');
        }
        if ($endDateObj !== null) {
            $joinRange .= ' AND fp.effective_at <= :period_end';
            $statusParams[':period_end'] = $endDateObj->format('Y-m-d H:i:s');
        }

        $sql = '
            SELECT gs.station_name AS "Station Name", gs.barangay AS Barangay,
                   COUNT(fp.id) AS "Price Submissions",
                   MAX(fp.effective_at) AS "Last Update",
                   CASE WHEN MAX(fp.effective_at) IS NULL THEN \'Not Updated\'
                        WHEN MAX(fp.effective_at) >= :cutoff_date THEN \'Updated\'
                        ELSE \'Outdated\' END AS "Update Status"
            FROM gasoline_stations gs
            LEFT JOIN fuel_prices fp ON fp.station_id = gs.id AND fp.is_current = 1' . $joinRange . '
            WHERE gs.is_active = 1 AND gs.onboarding_completed = 1
            GROUP BY gs.id, gs.station_name, gs.barangay
            ORDER BY gs.station_name ASC
            LIMIT 10000';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($statusParams);
        $rows = $stmt->fetchAll();
        $columns = ['Station Name', 'Barangay', 'Price Submissions', 'Last Update', 'Update Status'];
    }

    return [
        'columns' => $columns,
        'rows'    => $rows,
        'capped'  => count($rows) >= 10000,
    ];
}

/**
 * Load a single saved snapshot record from generated_reports.
 *
 * @return ?array<string, mixed>
 */
function loadReportSnapshot(PDO $pdo, int $snapshotId): ?array
{
    if ($snapshotId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT gr.*, bu.full_name AS generated_by_name
         FROM generated_reports gr
         LEFT JOIN bplo_users bu ON bu.id = gr.generated_by
         WHERE gr.id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $snapshotId]);
    $row = $stmt->fetch();
    return $row !== false ? $row : null;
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
    $obj2 = '2 0 obj' . "\n" . '<< /Type /Pages /Kids [4 0 R] /Count 1 >>' . "\n" . 'endobj' . "\n";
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

/**
 * Stream a live MariaDB dataset as UTF-8 CSV.
 */
function streamLiveCsv(string $downloadName, array $columns, array $rows): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Cache-Control: no-cache, must-revalidate');
    header('Pragma: no-cache');

    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_map('csvSafe', $columns));
        foreach ($rows as $row) {
            $ordered = [];
            foreach ($columns as $col) {
                $ordered[] = csvSafe($row[$col] ?? '');
            }
            fputcsv($out, $ordered);
        }
        fclose($out);
    }
    exit;
}

/**
 * Render official printable/PDF compliance layout backed by live MariaDB rows.
 */
function renderPrintableComplianceReport(
    string $reportTitle,
    string $reportType,
    string $reportTypeLabel,
    string $periodLabel,
    string $generatedAt,
    string $createdAtRaw,
    string $generatedBy,
    array $columns,
    array $rows,
    int $activeStationsCount,
    int $openDiscrepanciesCount,
    ?int $snapshotId = null
): never {
    header('Content-Type: text/html; charset=utf-8');
    $csvHref = $snapshotId !== null
        ? BASE_URL . '/bplo/reports.php?download_csv=' . $snapshotId
        : null;
    $backHref = $snapshotId !== null
        ? BASE_URL . '/bplo/reports.php?snapshot_id=' . $snapshotId
        : BASE_URL . '/bplo/reports.php';
    $rowCount = count($rows);
    $snapNum = str_pad((string) ($snapshotId ?? 0), 3, '0', STR_PAD_LEFT);
    $docYear = date('Y', strtotime($createdAtRaw) ?: time());
    $docDate = date('M j, Y', strtotime($createdAtRaw) ?: time());
    $docNo = 'BPLO-GFM-' . $docYear . '-' . $snapNum;

    $priceCols = [
        'Latest Price',
        'Previous Price',
        'Min Price',
        'Max Price',
        'Avg Price',
        'Submitted Price',
    ];

    $formatPdfCell = static function (string $col, mixed $val) use ($priceCols): string {
        if ($val === null || $val === '') {
            return '—';
        }
        if (in_array($col, $priceCols, true) && is_numeric($val)) {
            return '₱' . number_format((float) $val, 2, '.', ',');
        }
        if ($col === 'Price Change' && is_numeric($val)) {
            $num = (float) $val;
            return ($num >= 0 ? '+₱' : '-₱') . number_format(abs($num), 2, '.', ',');
        }
        return (string) $val;
    };

    // Compute live summary metrics from DB rows for price_summary
    $summaryMin = null;
    $summaryMax = null;
    $summaryAvgList = [];
    if ($reportType === 'price_summary' && $rows !== []) {
        foreach ($rows as $r) {
            if (isset($r['Min Price']) && is_numeric($r['Min Price'])) {
                $v = (float) $r['Min Price'];
                $summaryMin = $summaryMin === null ? $v : min($summaryMin, $v);
            }
            if (isset($r['Max Price']) && is_numeric($r['Max Price'])) {
                $v = (float) $r['Max Price'];
                $summaryMax = $summaryMax === null ? $v : max($summaryMax, $v);
            }
            if (isset($r['Avg Price']) && is_numeric($r['Avg Price'])) {
                $summaryAvgList[] = (float) $r['Avg Price'];
            }
        }
    }
    $summaryAvg = $summaryAvgList !== [] ? round(array_sum($summaryAvgList) / count($summaryAvgList), 2) : null;
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($reportTitle) ?> — <?= e(APP_NAME) ?> BPLO</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --navy: #0f233d;
      --navy-mid: #1b365d;
      --gold: #d9a92f;
      --border: #cbd5e1;
      --border-soft: #e2e8f0;
      --muted: #64748b;
      --text: #0f172a;
      --surface: #f8fafc;
    }
    * { box-sizing: border-box; }
    body {
      font-family: 'Manrope', 'Segoe UI', system-ui, -apple-system, sans-serif;
      color: var(--text);
      margin: 0;
      padding: 20px 16px 36px;
      background-color: #f1f5f9;
      line-height: 1.45;
      -webkit-font-smoothing: antialiased;
    }
    .no-print-bar {
      max-width: 880px;
      margin: 0 auto 14px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      flex-wrap: wrap;
    }
    .bar-actions { display: flex; gap: 8px; flex-wrap: wrap; }
    .btn {
      display: inline-flex;
      align-items: center;
      padding: 8px 14px;
      border-radius: 7px;
      font-family: inherit;
      font-size: 13px;
      font-weight: 600;
      text-decoration: none;
      cursor: pointer;
      border: 1px solid var(--border);
      background: #ffffff;
      color: #1e293b;
    }
    .btn-primary {
      background: var(--navy);
      border-color: var(--navy);
      color: #ffffff;
    }
    .sheet {
      max-width: 880px;
      margin: 0 auto;
      background: #ffffff;
      border: 1px solid var(--border);
      border-radius: 4px;
      padding: 34px 40px 28px;
      box-shadow: 0 2px 10px rgba(15, 23, 42, 0.06);
    }

    /* Official Letterhead */
    .letterhead {
      display: grid;
      grid-template-columns: 74px minmax(0, 1fr) 74px;
      align-items: center;
      gap: 14px;
      padding-bottom: 12px;
    }
    .seal-box {
      width: 68px;
      height: 68px;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .letterhead-center {
      text-align: center;
      line-height: 1.3;
    }
    .lh-republic {
      font-size: 11px;
      font-weight: 600;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      color: #334155;
    }
    .lh-lgu {
      font-size: 11px;
      font-weight: 600;
      letter-spacing: 0.04em;
      text-transform: uppercase;
      color: #334155;
      margin-top: 2px;
    }
    .lh-office {
      font-size: 16.5px;
      font-weight: 700;
      letter-spacing: -0.01em;
      text-transform: uppercase;
      color: var(--text);
      margin-top: 3px;
    }
    .lh-system {
      font-size: 11.5px;
      font-weight: 500;
      color: #475569;
      margin-top: 2px;
    }
    .double-rule {
      border-top: 3px solid var(--navy);
      padding-top: 2px;
      margin-bottom: 18px;
    }
    .double-rule-inner {
      border-top: 2px solid var(--gold);
    }

    /* Title & Doc Meta Strip */
    .doc-banner {
      display: grid;
      grid-template-columns: minmax(0, 1.5fr) minmax(240px, 1fr);
      gap: 18px;
      align-items: start;
      margin-bottom: 16px;
    }
    .doc-title {
      margin: 0;
      font-size: 17px;
      font-weight: 700;
      line-height: 1.25;
      text-transform: uppercase;
      color: var(--text);
      letter-spacing: -0.01em;
    }
    .doc-sub {
      margin-top: 5px;
      font-size: 11.5px;
      color: #475569;
      line-height: 1.45;
    }
    .doc-ref-box {
      border-left: 1px solid var(--border);
      padding-left: 16px;
      font-size: 11.5px;
      line-height: 1.65;
    }
    .doc-ref-box strong {
      color: var(--text);
      font-weight: 700;
      margin-right: 4px;
    }

    /* 4-Column Metadata Grid */
    .meta-table {
      width: 100%;
      border-collapse: collapse;
      margin-bottom: 14px;
      font-size: 11.5px;
    }
    .meta-table th {
      background-color: #f1f5f9;
      color: #334155;
      font-size: 10px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      text-align: left;
      padding: 6px 9px;
      border: 1px solid var(--border);
    }
    .meta-table td {
      padding: 7px 9px;
      border: 1px solid var(--border);
      color: var(--text);
      vertical-align: top;
      line-height: 1.4;
    }

    /* Notice & Regulatory Scope */
    .scope-box {
      background-color: var(--surface);
      border: 1px solid var(--border-soft);
      border-left: 4px solid var(--navy);
      padding: 9px 13px;
      margin-bottom: 16px;
      font-size: 11px;
      color: #334155;
      line-height: 1.5;
    }
    .scope-box strong {
      color: var(--text);
      font-weight: 700;
    }

    /* Data Table */
    .data-table {
      width: 100%;
      border-collapse: collapse;
      font-size: 11.5px;
      font-variant-numeric: tabular-nums;
      margin-bottom: 14px;
    }
    .data-table thead th {
      background-color: var(--navy);
      color: #ffffff;
      font-size: 10px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      text-align: left;
      padding: 8px 9px;
      border: 1px solid var(--navy);
    }
    .data-table tbody td {
      padding: 7px 9px;
      border: 1px solid var(--border);
      color: var(--text);
      vertical-align: top;
    }
    .data-table tbody tr:nth-child(even) {
      background-color: #f8fafc;
    }
    .data-table tfoot td {
      background-color: #eef2f6;
      border: 1px solid var(--border);
      padding: 8px 9px;
      font-weight: 700;
      color: var(--text);
    }
    .empty-row {
      text-align: center;
      color: var(--muted);
      padding: 20px;
    }

    /* Regulatory Notes */
    .reg-notes {
      margin-bottom: 24px;
      font-size: 11.5px;
      color: #334155;
      line-height: 1.5;
    }
    .reg-notes-title {
      font-size: 11px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: var(--text);
      margin-bottom: 3px;
    }

    /* Signatories */
    .signatory-grid {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 28px;
      margin-bottom: 22px;
      padding-top: 6px;
    }
    .sig-col-right {
      border-left: 1px solid var(--border-soft);
      padding-left: 24px;
    }
    .sig-label {
      font-size: 10.5px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: var(--text);
      margin-bottom: 28px;
    }
    .sig-line {
      border-top: 1px solid #475569;
      padding-top: 6px;
      font-size: 11px;
      line-height: 1.4;
      color: #475569;
    }
    .sig-name {
      font-weight: 700;
      color: var(--text);
      text-transform: uppercase;
      font-size: 11.5px;
    }

    /* Official Footer */
    .doc-footer {
      border-top: 1px solid var(--border);
      padding-top: 10px;
      text-align: center;
      font-size: 10px;
      color: #475569;
      line-height: 1.5;
    }
    .doc-footer-title {
      font-weight: 700;
      text-transform: uppercase;
      color: var(--text);
      letter-spacing: 0.02em;
    }

    @media (max-width: 720px) {
      .sheet { padding: 20px 18px; }
      .letterhead { grid-template-columns: 1fr; text-align: center; }
      .seal-box { margin: 0 auto; }
      .doc-banner, .signatory-grid { grid-template-columns: 1fr; }
      .doc-ref-box, .sig-col-right { border-left: 0; padding-left: 0; border-top: 1px solid var(--border-soft); padding-top: 10px; }
    }

    @media print {
      body { background: #ffffff; padding: 0; }
      .no-print-bar { display: none !important; }
      .sheet { max-width: none; border: 0; box-shadow: none; padding: 0; margin: 0; }
      @page { margin: 12mm; }
    }
  </style>
</head>
<body>
  <div class="no-print-bar">
    <a class="btn" href="<?= e($backHref) ?>">&#8592; Back to Monitoring Reports</a>
    <div class="bar-actions">
      <?php if ($csvHref !== null): ?>
        <a class="btn" href="<?= e($csvHref) ?>">Download CSV</a>
      <?php endif; ?>
      <button type="button" class="btn btn-primary" onclick="window.print()">Print / Save as PDF</button>
    </div>
  </div>

  <main class="sheet">
    <!-- Official 3-Column Government Letterhead -->
    <header class="letterhead">
      <div class="seal-box">
        <img src="data:image/png;base64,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" alt="Official Seal of the City of Mati" style="width:68px; height:68px; object-fit:contain; display:block;">
      </div>

      <div class="letterhead-center">
        <div class="lh-republic">Republic of the Philippines</div>
        <div class="lh-lgu">Province of Davao Oriental &middot; City Government of Mati</div>
        <div class="lh-office">Business Permits and Licensing Office (BPLO)</div>
        <div class="lh-system"><?= e(APP_NAME) ?> &mdash; Fuel Price Compliance &amp; Regulatory Monitoring</div>
      </div>

      <div class="seal-box">
        <img src="data:image/png;base64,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" alt="Coat of Arms of the Republic of the Philippines" style="width:68px; height:68px; object-fit:contain; display:block;">
      </div>
    </header>

    <div class="double-rule"><div class="double-rule-inner"></div></div>

    <!-- Document Title & Reference Strip -->
    <section class="doc-banner">
      <div>
        <h1 class="doc-title">
          Official Monitoring Report:<br>
          <?= e(strtoupper($reportTitle)) ?>
        </h1>
        <div class="doc-sub">
          Report Period: <?= e($periodLabel) ?>
          <?php if ($snapshotId !== null): ?>
            &middot; Snapshot ID: #<?= e($snapNum) ?>
          <?php endif; ?>
          <br>(Digital Compliance Archive)
        </div>
      </div>

      <div class="doc-ref-box">
        <div><strong>DOC NO:</strong> <?= e($docNo) ?></div>
        <div><strong>STATUS:</strong> OFFICIALLY FILED</div>
        <div><strong>PORTAL:</strong> GASTRAK MATI BPLO PORTAL</div>
      </div>
    </section>

    <!-- 4-Column Metadata Grid -->
    <table class="meta-table">
      <thead>
        <tr>
          <th style="width:26%;">Report Type</th>
          <th style="width:26%;">Reporting Period</th>
          <th style="width:24%;">Generated Timestamp</th>
          <th style="width:24%;">Prepared By</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td><?= e($reportTypeLabel) ?><br><span style="color:var(--muted);">(Compliance Audit)</span></td>
          <td><?= e($periodLabel) ?></td>
          <td><?= e($generatedAt) ?></td>
          <td><?= e($generatedBy) ?><br><span style="color:var(--muted);">(BPLO Administrator)</span></td>
        </tr>
      </tbody>
    </table>

    <!-- Notice & Regulatory Scope -->
    <div class="scope-box">
      <strong>NOTICE &amp; REGULATORY SCOPE:</strong>
      This report compiles official pump price and compliance records submitted by registered gasoline stations
      across the City of Mati, Davao Oriental, pursuant to BPLO Fuel Price Monitoring guidelines. Data is derived
      directly from live database compliance records in <code>gastrak_mati</code>.
    </div>

    <!-- Main Data Table -->
    <table class="data-table">
      <thead>
        <tr>
          <?php foreach ($columns as $col): ?>
            <th><?= e($col) ?></th>
          <?php endforeach; ?>
        </tr>
      </thead>
      <tbody>
        <?php if ($rows === []): ?>
          <tr>
            <td class="empty-row" colspan="<?= max(1, count($columns)) ?>">No records in gastrak_mati matched this report criteria.</td>
          </tr>
        <?php else: ?>
          <?php foreach ($rows as $row): ?>
            <tr>
              <?php foreach ($columns as $col): ?>
                <td><?= e($formatPdfCell($col, $row[$col] ?? null)) ?></td>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
      <?php if ($rows !== []): ?>
        <tfoot>
          <?php if ($reportType === 'price_summary' && count($columns) === 6): ?>
            <tr>
              <td>TOTAL / CITY AVERAGE</td>
              <td>&mdash;</td>
              <td><?= e((string) $activeStationsCount) ?> Active Station(s) (<?= e((string) $rowCount) ?> Fuels)</td>
              <td><?= e($summaryMin !== null ? '₱' . number_format($summaryMin, 2) : '—') ?></td>
              <td><?= e($summaryMax !== null ? '₱' . number_format($summaryMax, 2) : '—') ?></td>
              <td><?= e($summaryAvg !== null ? '₱' . number_format($summaryAvg, 2) : '—') ?></td>
            </tr>
          <?php else: ?>
            <tr>
              <td colspan="<?= max(1, count($columns) - 1) ?>">TOTAL DATABASE RECORDS</td>
              <td><?= e((string) $rowCount) ?> row(s)</td>
            </tr>
          <?php endif; ?>
        </tfoot>
      <?php endif; ?>
    </table>

    <!-- Regulatory Notes -->
    <section class="reg-notes">
      <div class="reg-notes-title">Regulatory Notes:</div>
      <div>
        Active registered &amp; onboarded stations in Mati City: <?= e((string) $activeStationsCount) ?>.
        Open price discrepancy reports currently under BPLO tracking: <?= e((string) $openDiscrepanciesCount) ?>.
      </div>
      <div>
        Total records compiled in this report: <?= e((string) $rowCount) ?> row(s) matching period criteria (<?= e($periodLabel) ?>).
      </div>
    </section>

    <!-- Signatory Block -->
    <section class="signatory-grid">
      <div>
        <div class="sig-label">Prepared By:</div>
        <div class="sig-line">
          <div class="sig-name"><?= e($generatedBy) ?></div>
          <div>BPLO Administrator</div>
          <div>Date: <?= e($docDate) ?></div>
        </div>
      </div>

      <div class="sig-col-right">
        <div class="sig-label">Reviewed &amp; Noted By:</div>
        <div class="sig-line">
          <div class="sig-name">BPLO Section Head / Licensing Officer</div>
          <div>City Government of Mati</div>
          <div>Date: <?= e($docDate) ?></div>
        </div>
      </div>
    </section>

    <!-- Official Footer -->
    <footer class="doc-footer">
      <div class="doc-footer-title">City Government of Mati &mdash; Business Permits &amp; Licensing Office (BPLO)</div>
      <div>Mati City Hall, Rizal Street, Mati City, Davao Oriental, Philippines &middot; Email: bplo@mati.gov.ph</div>
      <div>Live Database Export [gastrak_mati] &middot; Generated via <?= e(APP_NAME) ?> BPLO Portal &middot; Page 1 of 1</div>
    </footer>
  </main>
</body>
</html>
    <?php
    exit;
}

// ---------- POST: Delete saved snapshot ----------
if (isPost() && isset($_POST['action_delete_snapshot'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    } else {
        $deleteId = (int) ($_POST['snapshot_id'] ?? 0);
        if ($deleteId <= 0) {
            $errors[] = 'Invalid snapshot selected for deletion.';
        } else {
            try {
                $target = loadReportSnapshot($pdo, $deleteId);
                if ($target === null) {
                    $errors[] = 'Saved report snapshot was not found.';
                } else {
                    $pdo->beginTransaction();

                    $delStmt = $pdo->prepare('DELETE FROM generated_reports WHERE id = :id');
                    $delStmt->execute([':id' => $deleteId]);

                    logActivity(
                        $pdo,
                        'bplo_user',
                        (int) $bploUser['id'],
                        'Deleted Report Snapshot',
                        sprintf(
                            'Deleted saved report snapshot #%d ("%s", %s).',
                            $deleteId,
                            (string) $target['report_name'],
                            (string) $target['report_type']
                        )
                    );

                    $pdo->commit();

                    // Remove local snapshot files if stored under $reportsDir
                    $realReportsDir = realpath($reportsDir);
                    foreach (['file_path_csv', 'file_path_pdf'] as $pathCol) {
                        $candidate = (string) ($target[$pathCol] ?? '');
                        if ($candidate !== '' && is_file($candidate)) {
                            $realCandidate = realpath($candidate);
                            if ($realReportsDir !== false && $realCandidate !== false && str_starts_with($realCandidate, $realReportsDir)) {
                                @unlink($realCandidate);
                            }
                        }
                    }

                    setFlash('success', sprintf('Deleted report snapshot "%s".', (string) $target['report_name']));
                    redirect(BASE_URL . '/bplo/reports.php');
                }
            } catch (Throwable) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Unable to delete report snapshot due to a database error.';
            }
        }
    }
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

        if (!array_key_exists($reportType, $reportTypes)) {
            $errors[] = 'Invalid report type selected.';
        }

        $parsedPeriod = parseReportPeriod($periodStart, $periodEnd);
        $errors = array_merge($errors, $parsedPeriod['errors']);
        $startDateObj = $parsedPeriod['start'];
        $endDateObj = $parsedPeriod['end'];

        if ($errors === []) {
            if ($reportName === '') {
                $reportName = $reportTypes[$reportType]
                    . ($periodStart !== '' ? ' (' . $periodStart : '')
                    . ($periodEnd !== '' ? ($periodStart !== '' ? ' to ' : ' (to ') . $periodEnd : '')
                    . ($periodStart !== '' || $periodEnd !== '' ? ')' : '');
            }

            try {
                $pdo->beginTransaction();

                $dataset = fetchReportDataset($pdo, $reportType, $startDateObj, $endDateObj);
                $previewColumns = $dataset['columns'];
                $previewRows = $dataset['rows'];
                $rowCount = count($previewRows);
                $rowsCapped = $dataset['capped'];

                // Save CSV snapshot artifact
                $csvFile = buildReportFilename('report_' . $reportType, 'csv');
                $csvPath = $reportsDir . '/' . $csvFile;
                $csvHandle = fopen($csvPath, 'w');
                if ($csvHandle !== false) {
                    fwrite($csvHandle, "\xEF\xBB\xBF");
                    fputcsv($csvHandle, array_map('csvSafe', $previewColumns));
                    foreach ($previewRows as $row) {
                        $ordered = [];
                        foreach ($previewColumns as $col) {
                            $ordered[] = csvSafe($row[$col] ?? '');
                        }
                        fputcsv($csvHandle, $ordered);
                    }
                    fclose($csvHandle);
                }

                // Save PDF snapshot artifact
                $pdfFile = buildReportFilename('report_' . $reportType, 'pdf');
                $pdfPath = $reportsDir . '/' . $pdfFile;
                $pdfSubtitle = 'Report Type: ' . $reportTypes[$reportType]
                    . ' | Generated: ' . date('M j, Y g:i A')
                    . ' | Rows: ' . $rowCount;
                writePdf($pdfPath, $previewColumns, $previewRows, $reportName, $pdfSubtitle);

                // Insert snapshot registry row in generated_reports
                $filters = [
                    'report_name'  => $reportName,
                    'period_start' => $periodStart,
                    'period_end'   => $periodEnd,
                    'report_type'  => $reportType,
                ];
                $insertStmt = $pdo->prepare(
                    'INSERT INTO generated_reports
                        (report_name, report_type, filters_json, period_start, period_end, row_count, file_path_pdf, file_path_csv, generated_by)
                     VALUES
                        (:report_name, :report_type, :filters_json, :period_start, :period_end, :row_count, :file_path_pdf, :file_path_csv, :generated_by)'
                );
                $insertStmt->execute([
                    ':report_name'   => $reportName,
                    ':report_type'   => $reportType,
                    ':filters_json'  => json_encode($filters),
                    ':period_start'  => $periodStart !== '' ? $periodStart : null,
                    ':period_end'    => $periodEnd !== '' ? $periodEnd : null,
                    ':row_count'     => $rowCount,
                    ':file_path_pdf' => $pdfPath,
                    ':file_path_csv' => $csvPath,
                    ':generated_by'  => (int) $bploUser['id'],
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

                $flashMessage = sprintf('Report "%s" generated with %d row(s).', $reportName, $rowCount);
                if ($rowsCapped) {
                    $flashMessage .= ' Results capped at 10,000 rows.';
                }
                setFlash('success', $flashMessage);
                redirect(BASE_URL . '/bplo/reports.php?snapshot_id=' . $generatedReportId);
            } catch (Throwable) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Unable to generate report due to a database error.';
            }
        }
    }
}

// ---------- GET: Database-backed CSV & PDF/Print exports ----------
$downloadCsvId = filter_input(INPUT_GET, 'download_csv', FILTER_VALIDATE_INT);
$downloadPdfId = filter_input(INPUT_GET, 'download_pdf', FILTER_VALIDATE_INT);

if ($downloadCsvId !== false && $downloadCsvId !== null && $downloadCsvId > 0) {
    $snapshot = loadReportSnapshot($pdo, $downloadCsvId);
    if ($snapshot !== null) {
        $snapStart = (string) ($snapshot['period_start'] ?? '');
        $snapEnd = (string) ($snapshot['period_end'] ?? '');
        $parsed = parseReportPeriod($snapStart, $snapEnd);
        $dataset = fetchReportDataset($pdo, (string) $snapshot['report_type'], $parsed['start'], $parsed['end']);
        $downloadName = preg_replace('/[^a-zA-Z0-9_.-]/', '_', (string) $snapshot['report_name']) . '_' . (int) $snapshot['id'] . '.csv';

        logActivity(
            $pdo,
            'bplo_user',
            (int) $bploUser['id'],
            'Exported Report CSV',
            sprintf('Exported live CSV for report snapshot #%d ("%s").', (int) $snapshot['id'], (string) $snapshot['report_name'])
        );

        streamLiveCsv($downloadName, $dataset['columns'], $dataset['rows']);
    }
    setFlash('error', 'Report snapshot not found for CSV export.');
    redirect(BASE_URL . '/bplo/reports.php');
}

if ($downloadPdfId !== false && $downloadPdfId !== null && $downloadPdfId > 0) {
    $snapshot = loadReportSnapshot($pdo, $downloadPdfId);
    if ($snapshot !== null) {
        $snapStart = (string) ($snapshot['period_start'] ?? '');
        $snapEnd = (string) ($snapshot['period_end'] ?? '');
        $parsed = parseReportPeriod($snapStart, $snapEnd);
        $dataset = fetchReportDataset($pdo, (string) $snapshot['report_type'], $parsed['start'], $parsed['end']);

        $periodLabel = ($snapStart !== '' || $snapEnd !== '')
            ? (($snapStart !== '' ? $snapStart : 'Start') . ' to ' . ($snapEnd !== '' ? $snapEnd : 'Present'))
            : 'All Dates';
        $generatedAt = date('M j, Y g:i A', strtotime((string) $snapshot['created_at']));
        $generatedBy = trim((string) ($snapshot['generated_by_name'] ?? '')) !== ''
            ? (string) $snapshot['generated_by_name']
            : ('BPLO #' . (int) $snapshot['generated_by']);

        $activeStationsCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM gasoline_stations WHERE is_active = 1 AND onboarding_completed = 1'
        )->fetchColumn();
        $openDiscrepanciesCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM price_discrepancy_reports
             WHERE status IN ('Submitted', 'Under Review', 'Contacted Station', 'Referred to DOE')"
        )->fetchColumn();

        logActivity(
            $pdo,
            'bplo_user',
            (int) $bploUser['id'],
            'Exported Report PDF',
            sprintf('Opened printable/PDF compliance view for report snapshot #%d ("%s").', (int) $snapshot['id'], (string) $snapshot['report_name'])
        );

        renderPrintableComplianceReport(
            (string) $snapshot['report_name'],
            (string) $snapshot['report_type'],
            $reportTypes[(string) $snapshot['report_type']] ?? (string) $snapshot['report_type'],
            $periodLabel,
            $generatedAt,
            (string) $snapshot['created_at'],
            $generatedBy,
            $dataset['columns'],
            $dataset['rows'],
            $activeStationsCount,
            $openDiscrepanciesCount,
            (int) $snapshot['id']
        );
    }
    setFlash('error', 'Report snapshot not found for PDF export.');
    redirect(BASE_URL . '/bplo/reports.php');
}

// ---------- GET: Click-to-Preview saved snapshot from MariaDB ----------
$snapshotIdParam = filter_input(INPUT_GET, 'snapshot_id', FILTER_VALIDATE_INT);
if ($snapshotIdParam !== false && $snapshotIdParam !== null && $snapshotIdParam > 0) {
    $loadedSnapshot = loadReportSnapshot($pdo, $snapshotIdParam);
    if ($loadedSnapshot === null) {
        $errors[] = 'Saved report snapshot #' . $snapshotIdParam . ' was not found.';
    } else {
        $activeSnapshot = $loadedSnapshot;
        $reportType = (string) $loadedSnapshot['report_type'];
        $reportName = (string) $loadedSnapshot['report_name'];
        $periodStart = (string) ($loadedSnapshot['period_start'] ?? '');
        $periodEnd = (string) ($loadedSnapshot['period_end'] ?? '');

        $parsed = parseReportPeriod($periodStart, $periodEnd);
        $dataset = fetchReportDataset($pdo, $reportType, $parsed['start'], $parsed['end']);
        $previewColumns = $dataset['columns'];
        $previewRows = $dataset['rows'];
        $rowCount = count($previewRows);
        $rowsCapped = $dataset['capped'];
    }
}

// ---------- Load saved snapshots from MariaDB ----------
$snapshots = $pdo->query(
    'SELECT gr.id, gr.report_name, gr.report_type, gr.period_start, gr.period_end,
            gr.row_count, gr.generated_by, gr.created_at,
            bu.full_name AS generated_by_name
     FROM generated_reports gr
     LEFT JOIN bplo_users bu ON bu.id = gr.generated_by
     ORDER BY gr.created_at DESC, gr.id DESC
     LIMIT 50'
)->fetchAll();

require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card">
    <div class="bplo-card-header">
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
      <!-- Report Builder -->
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
              <label class="form-label" for="period_start" style="display:block; margin-bottom:4px; font-size:0.85rem;">Period Start</label>
              <input class="form-control" type="date" id="period_start" name="period_start" value="<?= e($periodStart) ?>">
            </div>
            <div style="flex:1; min-width:140px;">
              <label class="form-label" for="period_end" style="display:block; margin-bottom:4px; font-size:0.85rem;">Period End</label>
              <input class="form-control" type="date" id="period_end" name="period_end" value="<?= e($periodEnd) ?>">
            </div>
          </div>

          <div class="bplo-form-actions" style="margin-top:16px;">
            <button class="btn btn-primary" type="submit">Generate &amp; Preview Report</button>
          </div>
        </form>
      </div>

      <!-- Preview Panel -->
      <div class="bplo-card" style="margin-bottom:0;">
        <div class="bplo-card-header">
          <h2 class="bplo-card-title">
            Preview<?= $activeSnapshot !== null ? ': ' . e((string) $activeSnapshot['report_name']) : '' ?>
          </h2>
          <?php if ($activeSnapshot !== null): ?>
            <div class="bplo-inline-actions">
              <a class="bplo-btn-sm" href="<?= e(BASE_URL . '/bplo/reports.php?download_csv=' . (int) $activeSnapshot['id']) ?>">Export CSV</a>
              <a class="bplo-btn-sm" href="<?= e(BASE_URL . '/bplo/reports.php?download_pdf=' . (int) $activeSnapshot['id']) ?>" target="_blank">Print / PDF</a>
            </div>
          <?php endif; ?>
        </div>

        <?php if ($activeSnapshot === null && $previewRows === []): ?>
          <div class="bplo-empty-state">Generate a report or click any saved snapshot below to load its live preview.</div>
        <?php else: ?>
          <?php if ($activeSnapshot !== null): ?>
            <div class="bplo-preview-meta">
              <span>Snapshot <strong>#<?= e((string) $activeSnapshot['id']) ?></strong></span>
              <span>Type: <strong><?= e($reportTypes[(string) $activeSnapshot['report_type']] ?? (string) $activeSnapshot['report_type']) ?></strong></span>
              <span>
                Period:
                <strong>
                  <?= ($periodStart !== '' || $periodEnd !== '')
                    ? e(($periodStart !== '' ? $periodStart : 'Start') . ' to ' . ($periodEnd !== '' ? $periodEnd : 'Present'))
                    : 'All Dates' ?>
                </strong>
              </span>
              <span>Rows: <strong><?= e((string) $rowCount) ?></strong></span>
              <span>Generated: <strong><?= e(date('M j, Y g:i A', strtotime((string) $activeSnapshot['created_at']))) ?></strong></span>
            </div>
          <?php endif; ?>

          <?php if ($rowsCapped): ?>
            <div class="alert alert-warning" role="status" style="margin-bottom:12px;">
              Result set capped at 10,000 rows.
            </div>
          <?php endif; ?>

          <div style="overflow-x: auto; max-height: 380px;">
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
                  <tr>
                    <td colspan="<?= max(1, count($previewColumns)) ?>" class="bplo-empty-state" style="text-align:center; padding:16px;">
                      No records in gastrak_mati matched this report criteria.
                    </td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($previewRows as $row): ?>
                    <tr>
                      <?php foreach ($previewColumns as $col): ?>
                        <td><?= e((string) ($row[$col] ?? '—')) ?></td>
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
        <h2 class="bplo-card-title">Saved Report Snapshots (<?= e((string) count($snapshots)) ?>)</h2>
      </div>

      <?php if ($snapshots === []): ?>
        <div class="bplo-empty-state">No saved report snapshots yet.</div>
      <?php else: ?>
        <div class="bplo-table-wrap" style="overflow-x: auto;">
          <table class="bplo-table table-compact">
            <thead>
              <tr>
                <th style="width:24%;">Report Name</th>
                <th style="width:16%;">Report Type</th>
                <th style="width:11%;">Period Start</th>
                <th style="width:11%;">Period End</th>
                <th style="width:7%;">Rows</th>
                <th style="width:14%;">Generated</th>
                <th style="width:17%;">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($snapshots as $snap): ?>
                <?php
                  $isSelected = ($activeSnapshot !== null && (int) $activeSnapshot['id'] === (int) $snap['id']);
                  $snapshotUrl = BASE_URL . '/bplo/reports.php?snapshot_id=' . (int) $snap['id'];
                ?>
                <tr class="bplo-snapshot-row<?= $isSelected ? ' is-selected' : '' ?>" data-snapshot-url="<?= e($snapshotUrl) ?>">
                  <td>
                    <a
                      class="bplo-snapshot-link"
                      href="<?= e($snapshotUrl) ?>"
                      title="Load snapshot preview"
                    ><?= e((string) $snap['report_name']) ?></a>
                    <?php if ($isSelected): ?>
                      <span class="bplo-badge badge-submitted" style="margin-left:6px;">Viewing</span>
                    <?php endif; ?>
                  </td>
                  <td><?= e($reportTypes[(string) $snap['report_type']] ?? (string) $snap['report_type']) ?></td>
                  <td><?= $snap['period_start'] !== null ? e((string) $snap['period_start']) : '—' ?></td>
                  <td><?= $snap['period_end'] !== null ? e((string) $snap['period_end']) : '—' ?></td>
                  <td><?= (int) $snap['row_count'] ?></td>
                  <td><?= e(date('M j, Y g:i A', strtotime((string) $snap['created_at']))) ?></td>
                  <td>
                    <div class="bplo-inline-actions">
                      <form method="post" action="" style="display:inline; margin:0;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action_delete_snapshot" value="1">
                        <input type="hidden" name="snapshot_id" value="<?= (int) $snap['id'] ?>">
                        <button
                          type="submit"
                          class="bplo-btn-sm bplo-btn-sm-danger"
                          data-confirm="<?= e('Delete saved report snapshot "' . $snap['report_name'] . '"?') ?>"
                        >Delete</button>
                      </form>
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

  <script>
    (function () {
      document.querySelectorAll('tr.bplo-snapshot-row[data-snapshot-url]').forEach(function (row) {
        row.addEventListener('click', function (e) {
          if (e.target && e.target.closest('a, button, form, input')) {
            return;
          }
          var url = row.getAttribute('data-snapshot-url');
          if (url) {
            window.location.href = url;
          }
        });
      });
    })();
  </script>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
