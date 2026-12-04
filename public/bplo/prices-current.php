<?php
/**
 * BPLO Portal — Current Prices Matrix (Stub)
 * Owner: Developer 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$bploUser = requireBplo();

// TODO (Dev 3): Render current fuel_prices across all stations, flag outdated entries (> OUTDATED_DAYS_DEFAULT days), and trigger weekly reminders via sendWeeklyPriceReminder().
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Current Prices — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/bplo/index.php"><?= e(APP_NAME) ?> — BPLO Portal</a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/bplo/prices-history.php">Price History</a>
      <a href="<?= e(BASE_URL) ?>/bplo/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">Current Fuel Prices Matrix (Starter Stub)</h1>
      <p class="text-muted"><strong>TODO (Dev 3):</strong> Side-by-side station price matrix, freshness status badges, and reminder actions.</p>
    </div>
  </main>
</body>
</html>
