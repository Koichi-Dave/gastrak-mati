<?php
/**
 * BPLO Portal — BPLO Staff Users Management (Stub)
 * Owner: Developer 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$bploUser = requireBplo();

// TODO (Dev 3): Restrict to super_admin role; create/deactivate bplo_users, trigger must_change_password = 1, and unlock lockouts.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>BPLO Users — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/bplo/index.php"><?= e(APP_NAME) ?> — BPLO Portal</a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/bplo/index.php">Dashboard</a>
      <a href="<?= e(BASE_URL) ?>/bplo/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <div class="card">
      <h1 class="card-title">BPLO Users Management (Starter Stub)</h1>
      <p class="text-muted"><strong>TODO (Dev 3):</strong> Manage BPLO staff accounts, roles (<code>super_admin</code>, <code>inspector</code>, <code>analyst</code>), and password resets.</p>
    </div>
  </main>
</body>
</html>
