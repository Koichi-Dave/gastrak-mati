<?php
/**
 * Gasoline Station Portal — Shared Sidebar & Topbar Layout Shell
 * Owner: Developer 2
 *
 * Expected variables before requiring this partial:
 * - array  $station       Authenticated station session payload from requireStation()
 * - string $pageTitle     Document <title> prefix
 * - string $activeNav     Active sidebar route key ('dashboard', 'prices', 'stock-hours', 'fuel-types', 'history', 'analytics', 'profile', 'inbox')
 * - string $sectionLabel  Breadcrumb section text (default: 'OPERATIONS')
 * - int    $unreadNotifs  Unread notification badge count (optional)
 */

declare(strict_types=1);

$sectionLabel = $sectionLabel ?? 'OPERATIONS';
$activeNav = $activeNav ?? 'dashboard';
$unreadNotifs = (int) ($unreadNotifs ?? 0);

if (!function_exists('stationUnreadCount')) {
    /**
     * Fetch unread notification count for the current station.
     */
    function stationUnreadCount(PDO $pdo, int $stationId): int
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM notifications
             WHERE recipient_type = \'station\'
               AND recipient_id = :station_id
               AND is_read = 0'
        );
        $stmt->execute([':station_id' => $stationId]);
        return (int) $stmt->fetchColumn();
    }
}

/**
 * Render the opening Station Portal shell (sidebar + topbar + <main>).
 */
function renderStationShellStart(
    array $station,
    string $pageTitle,
    string $activeNav = 'dashboard',
    string $sectionLabel = 'OPERATIONS',
    int $unreadNotifs = 0
): void {
    $stationName = (string) ($station['station_name'] ?? 'Station');
    $managerName = (string) ($station['full_name'] ?? 'Station Manager');
    // Strip trailing station label in parentheses if seeded like "Marco Santos (Petron Central)"
    $shortManager = trim((string) preg_replace('/\s*\([^)]*\)\s*$/', '', $managerName));
    if ($shortManager === '') {
        $shortManager = $managerName;
    }

    $navGroups = [
        'OPERATIONS' => [
            ['key' => 'dashboard',   'label' => 'Dashboard',            'href' => BASE_URL . '/station/index.php'],
            ['key' => 'prices',      'label' => 'Fuel Price Updates',        'href' => BASE_URL . '/station/prices.php'],
            ['key' => 'stock-hours', 'label' => 'Live Stock & Operating Hours', 'href' => BASE_URL . '/station/stock-hours.php'],
            ['key' => 'fuel-types',  'label' => 'Manage Fuel Types',         'href' => BASE_URL . '/station/fuel-types.php'],
        ],
        'INSIGHTS' => [
            ['key' => 'history',     'label' => 'Price History & Audit Trail',  'href' => BASE_URL . '/station/history.php'],
            ['key' => 'analytics',   'label' => 'Analytics',            'href' => BASE_URL . '/station/analytics.php'],
        ],
        'STATION' => [
            ['key' => 'profile',     'label' => 'Profile & Settings',   'href' => BASE_URL . '/station/profile.php'],
        ],
    ];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= e(csrfToken()) ?>">
  <title><?= e($pageTitle) ?> — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css?v=<?= e((string) (@filemtime(ROOT_PATH . '/assets/css/main.css') ?: '1')) ?>">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/station.css?v=<?= e((string) (@filemtime(ROOT_PATH . '/assets/css/station.css') ?: '1')) ?>">
</head>
<body>
  <div class="station-shell" id="stationShell">
    <aside class="station-sidebar" aria-label="Station Portal Navigation">
      <a class="sidebar-brand" href="<?= e(BASE_URL) ?>/station/index.php">
        <span class="sidebar-brand-icon" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M3 22V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v18"/>
            <path d="M3 22h12"/>
            <path d="M15 7h2a2 2 0 0 1 2 2v7a2 2 0 0 0 2 2 2 2 0 0 0 2-2V9.83a2 2 0 0 0-.59-1.42L19 5"/>
            <rect x="6" y="6" width="6" height="5" rx="1"/>
          </svg>
        </span>
        <span>
          <span class="sidebar-brand-title"><?= e(APP_NAME) ?></span>
          <span class="sidebar-brand-sub">Station Manager Portal</span>
        </span>
      </a>

      <nav class="sidebar-nav">
        <?php foreach ($navGroups as $groupLabel => $items): ?>
          <div class="sidebar-section-label"><?= e($groupLabel) ?></div>
          <?php foreach ($items as $item): ?>
            <?php $isActive = ($item['key'] === $activeNav); ?>
            <a
              class="sidebar-link<?= $isActive ? ' is-active' : '' ?>"
              href="<?= e($item['href']) ?>"
              <?= $isActive ? 'aria-current="page"' : '' ?>
            >
              <span><?= e($item['label']) ?></span>
              <?php if (!empty($item['badge']) && (int) $item['badge'] > 0): ?>
                <span class="sidebar-badge"><?= e((string) $item['badge']) ?></span>
              <?php endif; ?>
            </a>
          <?php endforeach; ?>
        <?php endforeach; ?>
      </nav>

      <div class="sidebar-footer">
        <div>City Government of Mati</div>
        <a class="sidebar-footer-link" href="<?= e(BASE_URL) ?>/index.php">Public Price Board &rarr;</a>
      </div>
    </aside>

    <div class="station-main">
      <header class="station-topbar">
        <div class="topbar-left">
          <button
            type="button"
            class="sidebar-toggle"
            id="sidebarToggleBtn"
            aria-label="Toggle navigation menu"
            aria-expanded="false"
          >&#9776;</button>
          <span class="topbar-breadcrumb"><?= e(strtoupper($stationName)) ?></span>
        </div>
        <div class="topbar-actions">
          <a class="topbar-pill-btn" href="<?= e(BASE_URL) ?>/station/profile.php">
            <?= e($shortManager) ?> &middot; Settings
          </a>
          <a
            class="topbar-notification-link<?= $activeNav === 'inbox' ? ' is-active' : '' ?>"
            href="<?= e(BASE_URL) ?>/station/inbox.php"
            aria-label="Notifications<?= $unreadNotifs > 0 ? ', ' . e((string) $unreadNotifs) . ' unread' : '' ?>"
            title="Notifications"
            <?= $activeNav === 'inbox' ? 'aria-current="page"' : '' ?>
          >
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9" />
              <path d="M10 21h4" />
            </svg>
            <?php if ($unreadNotifs > 0): ?>
              <span class="topbar-notification-badge"><?= e($unreadNotifs > 99 ? '99+' : (string) $unreadNotifs) ?></span>
            <?php endif; ?>
          </a>
          <a class="topbar-pill-btn" href="<?= e(BASE_URL) ?>/station/login.php?logout=1">Logout</a>
        </div>
      </header>

      <main class="station-content">
    <?php
}

/**
 * Render the closing Station Portal shell and mobile drawer script.
 */
function renderStationShellEnd(): void
{
    ?>
      </main>
    </div>
  </div>

  <script src="<?= e(ASSETS_URL) ?>/js/app.js"></script>
  <script>
    document.addEventListener('DOMContentLoaded', () => {
      const shell = document.getElementById('stationShell');
      const toggleBtn = document.getElementById('sidebarToggleBtn');
      if (!shell || !toggleBtn) return;

      toggleBtn.addEventListener('click', () => {
        const isOpen = shell.classList.toggle('sidebar-open');
        toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
      });

      document.addEventListener('click', (event) => {
        if (window.innerWidth > 860 || !shell.classList.contains('sidebar-open')) {
          return;
        }
        if (!event.target.closest('.station-sidebar') && !event.target.closest('#sidebarToggleBtn')) {
          shell.classList.remove('sidebar-open');
          toggleBtn.setAttribute('aria-expanded', 'false');
        }
      });
    });
  </script>
</body>
</html>
    <?php
}
