<?php
/**
 * BPLO Portal — Registered Stations Directory (Stub)
 * Owner: Developer 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$bploUser = requireBplo();

// TODO (Dev 3): List/create/filter gasoline_stations with barangay, permit number, active status, and link to station-profile.php.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Stations Registry — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/bplo/index.php"><?= e(APP_NAME) ?> — BPLO Portal</a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/bplo/index.php">Dashboard</a>
      <a href="<?= e(BASE_URL) ?>/bplo/station-accounts.php">Station Accounts</a>
      <a href="<?= e(BASE_URL) ?>/bplo/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">Gasoline Stations Registry (Starter Stub)</h1>
      <p class="text-muted"><strong>TODO (Dev 3):</strong> CRUD &amp; compliance status overview for licensed Mati City stations.</p>
    </div>
  </main>
</body>
</html>
