<?php
/**
 * BPLO Portal — Shared Enterprise Admin Shell (Top)
 * Owner: Developer 3 (Dave)
 *
 * Expected variables from caller:
 *   - string $pageTitle  Page heading & HTML <title>
 *   - string $activeNav  Active sidebar key or filename (e.g. 'dashboard', 'stations', 'change-password')
 *   - array  $bploUser   Authenticated BPLO user array from requireBplo()
 *   - string $extraHead  Optional extra <head> markup (e.g. Chart.js / Leaflet CSS)
 */

declare(strict_types=1);

if (!isset($bploUser) || !is_array($bploUser)) {
    require_once dirname(__DIR__, 2) . '/includes/auth.php';
    $bploUser = requireBplo();
}

$resolvedTitle = isset($pageTitle) && trim((string) $pageTitle) !== ''
    ? (string) $pageTitle
    : 'BPLO Regulatory Portal';

$resolvedActiveNav = strtolower(trim((string) ($activeNav ?? '')));

$navGroups = [
    [
        'label' => 'Overview',
        'items' => [
            ['keys' => ['dashboard', 'index', 'index.php'], 'label' => 'Dashboard', 'href' => 'index.php'],
        ],
    ],
    [
        'label' => 'Stations',
        'items' => [
            ['keys' => ['stations', 'stations.php', 'station-profile', 'station-profile.php'], 'label' => 'Station Records', 'href' => 'stations.php'],
            ['keys' => ['station-accounts', 'station-accounts.php'], 'label' => 'Station Accounts', 'href' => 'station-accounts.php'],
        ],
    ],
    [
        'label' => 'Price Monitoring',
        'items' => [
            ['keys' => ['prices-current', 'prices-current.php'], 'label' => 'Current Fuel Prices', 'href' => 'prices-current.php'],
            ['keys' => ['prices-history', 'prices-history.php'], 'label' => 'Price Submission History', 'href' => 'prices-history.php'],
        ],
    ],
    [
        'label' => 'Analytics & Forecasting',
        'items' => [
            ['keys' => ['analytics', 'analytics.php'], 'label' => 'Price Analytics', 'href' => 'analytics.php'],
            ['keys' => ['forecasting', 'forecasting.php'], 'label' => 'Price Forecasting', 'href' => 'forecasting.php'],
        ],
    ],
    [
        'label' => 'Discrepancy Reports',
        'items' => [
            ['keys' => ['reports', 'reports.php', 'report-details', 'report-details.php'], 'label' => 'Discrepancy Records', 'href' => 'reports.php'],
            ['keys' => ['report-monitor', 'report-monitor.php'], 'label' => 'Report Monitoring', 'href' => 'report-monitor.php'],
        ],
    ],
    [
        'label' => 'Reports',
        'items' => [
            ['keys' => ['export-reports', 'export-reports.php'], 'label' => 'Monitoring Reports', 'href' => 'export-reports.php'],
        ],
    ],
    [
        'label' => 'Administration',
        'items' => [
            ['keys' => ['users', 'users.php'], 'label' => 'BPLO User Accounts', 'href' => 'users.php'],
            ['keys' => ['announcements', 'announcements.php'], 'label' => 'Station Announcements', 'href' => 'announcements.php'],
            ['keys' => ['activity-logs', 'activity-logs.php'], 'label' => 'Activity Logs', 'href' => 'activity-logs.php'],
        ],
    ],
];

$flash = getFlash();
$flashAlertClass = 'alert-success';
if ($flash !== null) {
    $flashType = strtolower((string) ($flash['type'] ?? 'info'));
    $flashAlertClass = match ($flashType) {
        'error', 'danger' => 'alert-danger',
        'warning'         => 'alert-warning',
        default           => 'alert-success',
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= e(csrfToken()) ?>">
  <title><?= e($resolvedTitle) ?> — <?= e(APP_NAME) ?> BPLO</title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
  <?php if (!empty($extraHead)): ?>
    <?= $extraHead ?>
  <?php endif; ?>
</head>
<body class="bplo-body">
  <div class="bplo-shell">
    <aside class="bplo-sidebar" id="bploSidebar" aria-label="BPLO Portal Navigation">
      <a class="bplo-sidebar-brand" href="<?= e(BASE_URL) ?>/bplo/index.php">
        <span class="bplo-brand-title"><?= e(APP_NAME) ?></span>
        <span class="bplo-brand-sub">City of Mati — BPLO Portal</span>
      </a>

      <nav class="bplo-nav">
        <?php foreach ($navGroups as $group): ?>
          <div class="bplo-nav-group">
            <div class="bplo-nav-label"><?= e($group['label']) ?></div>
            <ul class="bplo-nav-list">
              <?php foreach ($group['items'] as $item): ?>
                <?php $isActive = in_array($resolvedActiveNav, $item['keys'], true); ?>
                <li>
                  <a
                    class="bplo-nav-link<?= $isActive ? ' is-active' : '' ?>"
                    href="<?= e(BASE_URL . '/bplo/' . $item['href']) ?>"
                    <?= $isActive ? 'aria-current="page"' : '' ?>
                  >
                    <span><?= e($item['label']) ?></span>
                  </a>
                </li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endforeach; ?>
      </nav>
    </aside>

    <div class="bplo-workspace">
      <header class="bplo-header">
        <div class="bplo-header-left">
          <button
            type="button"
            class="bplo-sidebar-toggle"
            id="bploSidebarToggle"
            aria-label="Toggle navigation menu"
            aria-controls="bploSidebar"
            aria-expanded="false"
          >&#9776;</button>
          <h1 class="bplo-page-heading"><?= e($resolvedTitle) ?></h1>
        </div>

        <div class="bplo-header-actions">
          <div class="bplo-user-chip">
            <span class="bplo-user-name"><?= e($bploUser['full_name'] ?? 'BPLO Staff') ?></span>
            <?php if (!empty($bploUser['role'])): ?>
              <span class="bplo-user-role"><?= e(str_replace('_', ' ', (string) $bploUser['role'])) ?></span>
            <?php endif; ?>
          </div>
          <a class="bplo-header-link" href="<?= e(BASE_URL) ?>/bplo/change-password.php">Change Password</a>
          <a
            class="bplo-header-link bplo-header-link-danger"
            href="<?= e(BASE_URL) ?>/bplo/logout.php"
            data-confirm="Sign out of the BPLO Portal?"
          >Logout</a>
        </div>
      </header>

      <main class="bplo-main">
        <?php if ($flash !== null): ?>
          <div class="alert <?= e($flashAlertClass) ?>" role="status">
            <?= e((string) ($flash['message'] ?? '')) ?>
          </div>
        <?php endif; ?>
