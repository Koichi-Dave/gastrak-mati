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

$pendingDiscrepanciesBadge = 0;
try {
    if (function_exists('getDB')) {
        $shellPdo = getDB();
        $tblCheck = $shellPdo->query("SHOW TABLES LIKE 'price_discrepancy_reports'");
        if ($tblCheck !== false && $tblCheck->fetchColumn() !== false) {
            $pendingDiscrepanciesBadge = (int) $shellPdo->query(
                "SELECT COUNT(*) FROM price_discrepancy_reports
                 WHERE status IN ('pending', 'under_review', 'clarification_requested', 'verified')"
            )->fetchColumn();
        }
    }
} catch (Throwable) {
    $pendingDiscrepanciesBadge = 0;
}

// 'icon' = Bootstrap Icons class (purely visual; does not affect routing or active state)
$navGroups = [
    [
        'label' => 'Overview',
        'items' => [
            ['keys' => ['dashboard', 'index', 'index.php'], 'label' => 'Dashboard', 'href' => 'index.php', 'icon' => 'bi-grid-1x2'],
        ],
    ],
    [
        'label' => 'Stations',
        'items' => [
            ['keys' => ['stations', 'stations.php', 'station-profile', 'station-profile.php'], 'label' => 'Station Records', 'href' => 'stations.php', 'icon' => 'bi-buildings'],
            ['keys' => ['station-accounts', 'station-accounts.php'], 'label' => 'Station Accounts', 'href' => 'station-accounts.php', 'icon' => 'bi-person-gear'],
        ],
    ],
    [
        'label' => 'Price Monitoring',
        'items' => [
            ['keys' => ['prices-current', 'prices-current.php'], 'label' => 'Current Fuel Prices', 'href' => 'prices-current.php', 'icon' => 'bi-fuel-pump'],
            ['keys' => ['prices-history', 'prices-history.php'], 'label' => 'Price Submission History', 'href' => 'prices-history.php', 'icon' => 'bi-clock-history'],
        ],
    ],
    [
        'label' => 'Analytics & Forecasting',
        'items' => [
            ['keys' => ['analytics', 'analytics.php'], 'label' => 'Price Analytics', 'href' => 'analytics.php', 'icon' => 'bi-bar-chart-line'],
            ['keys' => ['forecasting', 'forecasting.php'], 'label' => 'Price Forecasting', 'href' => 'forecasting.php', 'icon' => 'bi-graph-up-arrow'],
        ],
    ],
    [
        'label' => 'Discrepancy Reports',
        'items' => [
            [
                'keys'  => ['discrepancies', 'discrepancies.php'],
                'label' => 'Discrepancy Records',
                'href'  => 'discrepancies.php',
                'icon'  => 'bi-exclamation-octagon',
                'count' => $pendingDiscrepanciesBadge,
            ],
            ['keys' => ['report-monitoring', 'report-monitoring.php'], 'label' => 'Report Monitoring', 'href' => 'report-monitoring.php', 'icon' => 'bi-clipboard-data'],
        ],
    ],
    [
        'label' => 'Reports',
        'items' => [
            ['keys' => ['reports', 'reports.php'], 'label' => 'Monitoring Reports', 'href' => 'reports.php', 'icon' => 'bi-file-earmark-text'],
        ],
    ],
    [
        'label' => 'Administration',
        'items' => [
            ['keys' => ['bplo-users', 'bplo-users.php', 'users', 'users.php'], 'label' => 'BPLO User Accounts', 'href' => 'bplo-users.php', 'icon' => 'bi-people'],
            ['keys' => ['announcements', 'announcements.php'], 'label' => 'Station Announcements', 'href' => 'announcements.php', 'icon' => 'bi-megaphone'],
            ['keys' => ['activity-logs', 'activity-logs.php'], 'label' => 'Activity Logs', 'href' => 'activity-logs.php', 'icon' => 'bi-journal-text'],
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
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
  <?php if (!empty($extraHead)): ?>
    <?= $extraHead ?>
  <?php endif; ?>
</head>
<body class="bplo-body">
  <div class="bplo-shell">
    <aside class="bplo-sidebar" id="bploSidebar" aria-label="BPLO Portal Navigation">
      <a class="bplo-sidebar-brand" href="<?= e(BASE_URL) ?>/bplo/index.php">
        <span class="bplo-brand-mark" aria-hidden="true"><i class="bi bi-fuel-pump-fill"></i></span>
        <span class="bplo-brand-text">
          <span class="bplo-brand-title"><?= e(APP_NAME) ?></span>
          <span class="bplo-brand-sub">BPLO Regulatory Portal</span>
        </span>
      </a>

      <nav class="bplo-nav">
        <?php foreach ($navGroups as $group): ?>
          <div class="bplo-nav-group">
            <div class="bplo-nav-label"><?= e($group['label']) ?></div>
            <ul class="bplo-nav-list">
              <?php foreach ($group['items'] as $item): ?>
                <?php
                  $isActive = in_array($resolvedActiveNav, $item['keys'], true);
                  $itemCount = (int) ($item['count'] ?? 0);
                ?>
                <li>
                  <a
                    class="bplo-nav-link<?= $isActive ? ' is-active' : '' ?>"
                    href="<?= e(BASE_URL . '/bplo/' . $item['href']) ?>"
                    <?= $isActive ? 'aria-current="page"' : '' ?>
                  >
                    <span class="bplo-nav-text">
                      <?php if (!empty($item['icon'])): ?>
                        <i class="bi <?= e($item['icon']) ?>" aria-hidden="true"></i>
                      <?php endif; ?>
                      <span><?= e($item['label']) ?></span>
                    </span>
                    <?php if ($itemCount > 0): ?>
                      <span class="bplo-nav-count"><?= e((string) $itemCount) ?></span>
                    <?php endif; ?>
                  </a>
                </li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endforeach; ?>
      </nav>

      <div class="bplo-sidebar-footer">
        <div class="bplo-sidebar-footer-label">City Government of Mati</div>
        <a class="bplo-sidebar-footer-link" href="<?= e(BASE_URL) ?>/index.php">
          <span>Public Price Board</span>
          <span aria-hidden="true">&rarr;</span>
        </a>
      </div>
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
          ><i class="bi bi-list" aria-hidden="true"></i></button>
          <span class="bplo-header-context">City Government of Mati &middot; BPLO</span>
        </div>

        <div class="bplo-header-actions">
          <a
            class="bplo-header-btn bplo-header-btn-settings"
            href="<?= e(BASE_URL) ?>/bplo/change-password.php"
            title="Account Password &amp; Security Settings"
          >
            <?= e($bploUser['full_name'] ?? 'BPLO Staff') ?> &middot; Settings
          </a>

          <a
            class="bplo-bell-btn"
            href="<?= e(BASE_URL) ?>/bplo/discrepancies.php"
            aria-label="Open discrepancy reports queue<?= $pendingDiscrepanciesBadge > 0 ? ' (' . $pendingDiscrepanciesBadge . ' pending)' : '' ?>"
            title="Discrepancy Reports Queue"
          >
            <i class="bi bi-bell" aria-hidden="true"></i>
            <?php if ($pendingDiscrepanciesBadge > 0): ?>
              <span class="bplo-bell-badge"><?= e((string) ($pendingDiscrepanciesBadge > 99 ? '99+' : $pendingDiscrepanciesBadge)) ?></span>
            <?php endif; ?>
          </a>

          <a
            class="bplo-header-btn"
            href="<?= e(BASE_URL) ?>/bplo/logout.php"
            data-confirm="Sign out of the BPLO Portal?"
          >Logout</a>
        </div>
      </header>

      <main class="bplo-main">
        <div class="bplo-page-title-bar">
          <h1 class="bplo-page-title"><?= e($resolvedTitle) ?></h1>
        </div>

        <?php if ($flash !== null): ?>
          <div class="alert <?= e($flashAlertClass) ?>" role="status">
            <?= e((string) ($flash['message'] ?? '')) ?>
          </div>
        <?php endif; ?>
