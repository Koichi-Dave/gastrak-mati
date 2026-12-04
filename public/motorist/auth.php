<?php
/**
 * Motorist Portal — Login & Registration (Stub)
 * Owner: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
initSession();

if (isset($_GET['logout'])) {
    logoutPortalSession('motorist_user');
    redirect(BASE_URL . '/motorist/auth.php');
}

// TODO (Dev 1): Implement motorist login + registration against motorist_users with CSRF, lockout helpers, and logActivity().
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Motorist Sign In — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/public.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/index.php"><?= e(APP_NAME) ?></a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/index.php">Back to Fuel Board</a>
    </nav>
  </header>
  <main class="auth-wrapper">
    <div class="card">
      <h1 class="card-title">Motorist Sign In / Register (Starter Stub)</h1>
      <p class="text-muted"><strong>TODO (Dev 1):</strong> Build motorist login and registration tabs using <code>motorist_users</code>, <code>csrfField()</code>, and lockout helpers.</p>
    </div>
  </main>
</body>
</html>
