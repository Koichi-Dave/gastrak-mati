<?php
/**
 * Motorist Portal — Submit Price Discrepancy Report (Stub)
 * Owner: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$motorist = requireMotorist();

// TODO (Dev 1): Build discrepancy report submission form (station, fuel type, observed pump price, notes, evidence photo via handleSecureUpload(..., 'uploads/evidence')).
// On submit: insert into price_discrepancy_reports, call notifyStationDiscrepancy() (never exposing motorist identity), and logActivity().
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Report Price Discrepancy — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/public.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/index.php"><?= e(APP_NAME) ?></a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/motorist/my-reports.php">My Reports</a>
      <a href="<?= e(BASE_URL) ?>/motorist/auth.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">Submit Price Discrepancy Report (Starter Stub)</h1>
      <p class="text-muted"><strong>TODO (Dev 1):</strong> Form for station, fuel type, observed pump price, description, and photo evidence upload.</p>
    </div>
  </main>
</body>
</html>
