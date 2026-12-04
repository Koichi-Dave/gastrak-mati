<?php
/**
 * BPLO Portal — Mandatory Password Change Gate (Stub)
 * Owner: Developer 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$bploUser = requireBplo(allowPasswordGate: true);

// TODO (Dev 3): Implement current/new password validation, update bplo_users.password_hash & must_change_password = 0,
// update $_SESSION['bplo_user']['must_change_password'] = 0, call logActivity(), and redirect to index.php.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Change Password — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
</head>
<body>
  <header class="topbar">
    <span class="topbar-brand"><?= e(APP_NAME) ?> — BPLO Password Gate</span>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/bplo/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="auth-wrapper">
    <div class="card">
      <h1 class="card-title">Password Change Required</h1>
      <p class="text-muted">Signed in as <?= e($bploUser['full_name']) ?>. <strong>TODO (Dev 3):</strong> Build password update form to clear <code>must_change_password</code>.</p>
    </div>
  </main>
</body>
</html>
