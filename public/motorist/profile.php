<?php
/**
 * Motorist Portal — Profile Management (Stub)
 * Owner: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$motorist = requireMotorist();

// TODO (Dev 1): Allow motorist to update full_name, phone, vehicle_type, and password.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>My Profile — <?= e(APP_NAME) ?></title>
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
      <h1 class="card-title">Motorist Profile (Starter Stub)</h1>
      <p class="text-muted">Signed in as <?= e($motorist['full_name'] ?? 'Motorist') ?>. <strong>TODO (Dev 1):</strong> Profile &amp; vehicle settings form.</p>
    </div>
  </main>
</body>
</html>
