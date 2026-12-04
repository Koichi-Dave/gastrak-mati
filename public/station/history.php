<?php
/**
 * Gasoline Station Portal — Price Update History (Stub)
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$station = requireStation();

// TODO (Dev 2): Query historical fuel_prices rows for $station['station_id'] with date/fuel filters.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Price History — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/station.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/station/index.php"><?= e($station['station_name']) ?></a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/station/index.php">Dashboard</a>
      <a href="<?= e(BASE_URL) ?>/station/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">Station Price History (Starter Stub)</h1>
      <p class="text-muted"><strong>TODO (Dev 2):</strong> Paginated audit table of past price postings and price deltas.</p>
    </div>
  </main>
</body>
</html>
