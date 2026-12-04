<?php
/**
 * BPLO Portal — Fuel Price Trend & Direction Forecasting (Stub)
 * Owner: Developer 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$bploUser = requireBplo();

// TODO (Dev 3): Compute short-term price trend direction using DIRECTION_THRESHOLD_DEFAULT (0.50 PHP/L) across historical fuel_prices.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Price Forecasting — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/bplo/index.php"><?= e(APP_NAME) ?> — BPLO Portal</a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/bplo/analytics.php">Analytics</a>
      <a href="<?= e(BASE_URL) ?>/bplo/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">Fuel Price Forecasting (Starter Stub)</h1>
      <p class="text-muted"><strong>TODO (Dev 3):</strong> Moving-average trend &amp; direction indicators (threshold: <?= e(number_format(DIRECTION_THRESHOLD_DEFAULT, 2)) ?> PHP/L).</p>
    </div>
  </main>
</body>
</html>
