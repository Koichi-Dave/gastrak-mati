<?php
/**
 * Motorist Portal — Station Details Screen (Stub)
 * Owner: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
initSession();

// TODO (Dev 1): Fetch station by ?id=, display offered fuels, current prices, stock status, operating hours, and map coordinates.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Station Details — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/public.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/index.php"><?= e(APP_NAME) ?></a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/index.php">Fuel Prices</a>
      <a href="<?= e(BASE_URL) ?>/motorist/estimator.php">Estimator</a>
      <a href="<?= e(BASE_URL) ?>/motorist/report-submit.php">Report Price</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">Station Details (Starter Stub)</h1>
      <p class="text-muted"><strong>TODO (Dev 1):</strong> Render selected station profile, all offered fuel prices, stock status badge, and quick link to report a discrepancy.</p>
    </div>
  </main>
</body>
</html>
