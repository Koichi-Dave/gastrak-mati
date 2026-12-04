<?php
/**
 * Motorist Portal — My Submitted Reports (Stub)
 * Owner: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$motorist = requireMotorist();

// TODO (Dev 1): Query price_discrepancy_reports WHERE motorist_id = $motorist['id'] and show status badges & BPLO resolution notes.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>My Reports — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/public.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/index.php"><?= e(APP_NAME) ?></a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/motorist/report-submit.php">New Report</a>
      <a href="<?= e(BASE_URL) ?>/motorist/profile.php">Profile</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">My Discrepancy Reports (Starter Stub)</h1>
      <p class="text-muted"><strong>TODO (Dev 1):</strong> Display reference code, station, reported vs. posted price, and live verification status.</p>
    </div>
  </main>
</body>
</html>
