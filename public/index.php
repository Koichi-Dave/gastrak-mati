<?php
/**
 * Motorist Public Portal — Home / Price Comparison Board (Screen 3.1 Stub)
 * Owner: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
initSession();

// TODO (Dev 1 - Screen 3.1): Load active stations, current fuel prices, brand/barangay/fuel filters,
// outdated-price badges (> OUTDATED_DAYS_DEFAULT days), and cheapest-station highlights.
$motorist = $_SESSION['motorist_user'] ?? null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e(APP_NAME) ?> — Mati City Fuel Price Board</title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/public.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/index.php"><?= e(APP_NAME) ?></a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/index.php">Fuel Prices</a>
      <a href="<?= e(BASE_URL) ?>/motorist/estimator.php">Trip Estimator</a>
      <a href="<?= e(BASE_URL) ?>/motorist/report-submit.php">Report Price</a>
      <?php if ($motorist): ?>
        <a href="<?= e(BASE_URL) ?>/motorist/my-reports.php">My Reports</a>
        <a href="<?= e(BASE_URL) ?>/motorist/profile.php">Profile</a>
      <?php else: ?>
        <a href="<?= e(BASE_URL) ?>/motorist/auth.php">Motorist Sign In</a>
      <?php endif; ?>
      <a href="<?= e(BASE_URL) ?>/station/login.php">Station Portal</a>
      <a href="<?= e(BASE_URL) ?>/bplo/login.php">BPLO Portal</a>
    </nav>
  </header>

  <main class="container">
    <section class="public-hero">
      <h1>City of Mati — Fuel Price Transparency Board</h1>
      <p>Motorist Portal 3.1 Starter Stub. Compare real-time pump prices across licensed Mati City stations.</p>
    </section>

    <div class="card">
      <h2 class="card-title">Public Fuel Price Board (Starter Stub)</h2>
      <p class="text-muted">
        <strong>TODO (Dev 1):</strong> Implement station search, barangay/fuel-type filters, live cheapest-price cards,
        outdated-listing indicators (<?= e((string) OUTDATED_DAYS_DEFAULT) ?>+ days), and links to
        <a href="<?= e(BASE_URL) ?>/motorist/station-details.php">station-details.php</a>.
      </p>
    </div>
  </main>

  <script src="<?= e(ASSETS_URL) ?>/js/app.js"></script>
</body>
</html>
