<?php
/**
 * BPLO Portal — Executive Dashboard (Stub)
 * Owner: Developer 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$bploUser = requireBplo();

// TODO (Dev 3): Display active station counts, outdated station alerts (> OUTDATED_DAYS_DEFAULT days), pending discrepancy reports, and city-wide fuel price averages.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>BPLO Dashboard — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/bplo/index.php"><?= e(APP_NAME) ?> — BPLO Portal</a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/bplo/stations.php">Stations</a>
      <a href="<?= e(BASE_URL) ?>/bplo/station-accounts.php">Station Accounts</a>
      <a href="<?= e(BASE_URL) ?>/bplo/prices-current.php">Current Prices</a>
      <a href="<?= e(BASE_URL) ?>/bplo/reports.php">Reports</a>
      <a href="<?= e(BASE_URL) ?>/bplo/analytics.php">Analytics</a>
      <a href="<?= e(BASE_URL) ?>/bplo/announcements.php">Announcements</a>
      <a href="<?= e(BASE_URL) ?>/bplo/activity-logs.php">Logs</a>
      <a href="<?= e(BASE_URL) ?>/bplo/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">BPLO Regulatory Dashboard (Starter Stub)</h1>
      <p class="text-muted">Signed in as <?= e($bploUser['full_name']) ?> (<?= e($bploUser['role']) ?>). <strong>TODO (Dev 3):</strong> Build KPI cards, compliance watchlist, and recent report queue.</p>
    </div>
  </main>
</body>
</html>
