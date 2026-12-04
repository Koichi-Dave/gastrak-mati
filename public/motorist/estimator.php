<?php
/**
 * Motorist Portal — Fuel Cost & Trip Estimator (Stub)
 * Owner: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
initSession();

// TODO (Dev 1): Implement fuel cost calculator using live station prices from fuel_prices + fuel_types.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Fuel Cost Estimator — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/public.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/index.php"><?= e(APP_NAME) ?></a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/index.php">Fuel Prices</a>
      <a href="<?= e(BASE_URL) ?>/motorist/estimator.php">Estimator</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">Fuel &amp; Trip Cost Estimator (Starter Stub)</h1>
      <p class="text-muted"><strong>TODO (Dev 1):</strong> Compute estimated liters and PHP cost across Mati City stations for a given budget, tank volume, or distance.</p>
    </div>
  </main>
</body>
</html>
