<?php
/**
 * Gasoline Station Portal — First-Time Onboarding Gate (Stub)
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$station = requireStation(allowOnboarding: true);

// TODO (Dev 2): Build first-time station onboarding form (confirm hours, offered fuel types, initial prices, optional price board photo via handleSecureUpload(..., 'uploads/boards')),
// then set gasoline_stations.onboarding_completed = 1 and $_SESSION['station_user']['onboarding_completed'] = 1.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Station Onboarding — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/station.css">
</head>
<body>
  <header class="topbar">
    <span class="topbar-brand"><?= e(APP_NAME) ?> — Station Onboarding</span>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/station/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">Welcome, <?= e($station['station_name']) ?></h1>
      <p class="text-muted">
        <strong>TODO (Dev 2):</strong> Complete initial station setup (operating hours, offered fuel types, opening pump prices, and board photo) before unlocking the dashboard.
      </p>
    </div>
  </main>
</body>
</html>
