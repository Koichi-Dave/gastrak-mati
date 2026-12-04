<?php
/**
 * Gasoline Station Portal — Dashboard (Stub)
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$station = requireStation();

// TODO (Dev 2): Display current pump prices, days since last update, unread discrepancy alerts/inbox count, and quick status controls.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Station Dashboard — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/station.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/station/index.php"><?= e($station['station_name']) ?></a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/station/prices.php">Update Prices</a>
      <a href="<?= e(BASE_URL) ?>/station/stock-hours.php">Stock &amp; Hours</a>
      <a href="<?= e(BASE_URL) ?>/station/fuel-types.php">Fuel Types</a>
      <a href="<?= e(BASE_URL) ?>/station/history.php">History</a>
      <a href="<?= e(BASE_URL) ?>/station/analytics.php">Analytics</a>
      <a href="<?= e(BASE_URL) ?>/station/inbox.php">Inbox</a>
      <a href="<?= e(BASE_URL) ?>/station/profile.php">Profile</a>
      <a href="<?= e(BASE_URL) ?>/station/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">Station Dashboard (Starter Stub)</h1>
      <p class="text-muted">Logged in as <?= e($station['full_name']) ?> (Brgy. <?= e($station['barangay']) ?>). <strong>TODO (Dev 2):</strong> Build station summary KPIs and quick price update widget.</p>
    </div>
  </main>
</body>
</html>
