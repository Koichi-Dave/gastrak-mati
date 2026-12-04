<?php
/**
 * BPLO Portal — Market & Compliance Analytics (Stub)
 * Owner: Developer 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$bploUser = requireBplo();

// TODO (Dev 3): Barangay price variance, brand spread, and compliance metrics powered by assets/js/charts.js.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>BPLO Analytics — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/bplo/index.php"><?= e(APP_NAME) ?> — BPLO Portal</a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/bplo/forecasting.php">Forecasting</a>
      <a href="<?= e(BASE_URL) ?>/bplo/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">Fuel Market Analytics (Starter Stub)</h1>
      <p class="text-muted"><strong>TODO (Dev 3):</strong> Price spread charts, barangay comparisons, and weekly update compliance analytics.</p>
    </div>
  </main>
</body>
</html>
