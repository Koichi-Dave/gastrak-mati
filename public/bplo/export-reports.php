<?php
/**
 * BPLO Portal — Discrepancy Report Export
 * Uses the report exporter factory to select CSV or print-ready HTML output.
 * Owner: Developer 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/discrepancy_status.php';

use GasTrak\Patterns\Creational\ReportExporterFactory;

$bploUser = requireBplo();
$formatInput = strtolower(trim((string) ($_GET['format'] ?? '')));
$errors = [];

if ($formatInput !== '') {
    if (!in_array($formatInput, ['csv', 'html', 'print'], true)) {
        http_response_code(422);
        $errors[] = 'Choose CSV or print-ready HTML as the export format.';
    } else {
        $pdo = getDB();
        ensureDiscrepancySchema($pdo);
        $reportStmt = $pdo->query(
            'SELECT
                r.reference_code,
                gs.station_name,
                gs.barangay,
                ft.name AS fuel_name,
                r.reported_price,
                r.posted_price,
                r.status,
                r.created_at
             FROM price_discrepancy_reports r
             INNER JOIN gasoline_stations gs ON gs.id = r.station_id
             INNER JOIN fuel_types ft ON ft.id = r.fuel_type_id
             ORDER BY r.created_at DESC, r.id DESC'
        );

        $rows = [];
        foreach ($reportStmt->fetchAll() as $report) {
            $reportedPrice = (float) $report['reported_price'];
            $postedPrice = (float) $report['posted_price'];
            $rows[] = [
                (string) $report['reference_code'],
                (string) $report['station_name'],
                (string) $report['barangay'],
                (string) $report['fuel_name'],
                number_format($reportedPrice, 2, '.', ''),
                number_format($postedPrice, 2, '.', ''),
                number_format($reportedPrice - $postedPrice, 2, '.', ''),
                normalizeDiscrepancyStatus((string) $report['status']),
                (string) $report['created_at'],
            ];
        }

        // Factory Method selects the concrete exporter without coupling this route to its implementation.
        $exporter = ReportExporterFactory::create($formatInput);
        $exporter->export(
            'City-Wide Price Discrepancy Reports',
            [
                'Reference',
                'Station',
                'Barangay',
                'Fuel Type',
                'Reported Price (PHP/L)',
                'Posted Price (PHP/L)',
                'Difference (PHP/L)',
                'Status',
                'Submitted At',
            ],
            $rows
        );
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Export Reports — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css?v=<?= e((string) (@filemtime(ROOT_PATH . '/assets/css/main.css') ?: '1')) ?>">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css?v=<?= e((string) (@filemtime(ROOT_PATH . '/assets/css/bplo.css') ?: '1')) ?>">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/bplo/index.php"><?= e(APP_NAME) ?> — BPLO Portal</a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/bplo/reports.php">Reports</a>
      <a href="<?= e(BASE_URL) ?>/bplo/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <section class="card">
      <h1 class="card-title">Export Discrepancy Reports</h1>
      <p class="text-muted">
        Download a formula-safe CSV or open a print-ready report containing station, fuel, reported and posted prices, status, and submission time.
      </p>

      <?php if (!empty($errors)): ?>
        <div class="alert alert-danger">
          <?php foreach ($errors as $error): ?>
            <div><?= e($error) ?></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <div class="action-row">
        <a class="btn btn-primary" href="<?= e(BASE_URL) ?>/bplo/export-reports.php?format=csv">Download CSV</a>
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/export-reports.php?format=html" target="_blank" rel="noopener">Open Print-Ready Report</a>
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/reports.php">Back to Reports</a>
      </div>
      <p class="text-muted" style="font-size: 0.8rem; margin-bottom: 0;">
        Signed in as <?= e($bploUser['full_name']) ?>.
      </p>
    </section>
  </main>
</body>
</html>
