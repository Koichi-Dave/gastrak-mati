<?php
/**
 * Gasoline Station Portal — Update Fuel Prices (Stub)
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$station = requireStation();

// TODO (Dev 2): Render offered fuel types with current prices, mark old fuel_prices.is_current = 0, insert new price rows, and call logActivity().
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Update Prices — <?= e(APP_NAME) ?></title>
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
      <h1 class="card-title">Update Pump Prices (Starter Stub)</h1>
      <p class="text-muted"><strong>TODO (Dev 2):</strong> Allow station to update per-fuel pump rates with effective timestamp and optional price-board photo upload.</p>
    </div>
  </main>
</body>
</html>
