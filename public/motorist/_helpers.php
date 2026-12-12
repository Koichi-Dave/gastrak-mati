<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/discrepancy_status.php';

if (
    PHP_SAPI !== 'cli'
    && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath(__FILE__) === realpath((string) $_SERVER['SCRIPT_FILENAME'])
) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

function safeMotoristRedirectTarget(?string $rawTarget, string $fallback = ''): string
{
    $default = $fallback !== '' ? $fallback : BASE_URL . '/index.php';
    if ($rawTarget === null) {
        return $default;
    }

    $target = trim($rawTarget);
    if ($target === '' || preg_match('/[\r\n\x00]/', $target) === 1) {
        return $default;
    }

    if (str_starts_with($target, '//')) {
        return $default;
    }

    if (preg_match('#^https?://#i', $target) === 1) {
        if (str_starts_with($target, BASE_URL . '/') || $target === BASE_URL) {
            return $target;
        }
        return $default;
    }

    if (str_starts_with($target, '/')) {
        $basePath = (string) (parse_url(BASE_URL, PHP_URL_PATH) ?? '');
        if ($basePath === '' || str_starts_with($target, $basePath . '/') || $target === $basePath) {
            return $target;
        }
        return $default;
    }

    if (preg_match('#^(index\.php|motorist/[a-zA-Z0-9_-]+\.php)(\?.*)?$#', $target) === 1) {
        return BASE_URL . '/' . $target;
    }

    return $default;
}

function isPriceOutdated(?string $effectiveAt): bool
{
    if ($effectiveAt === null || trim($effectiveAt) === '') {
        return true;
    }

    $ts = strtotime($effectiveAt);
    if ($ts === false) {
        return true;
    }

    $days = (int) floor((time() - $ts) / 86400);
    return $days >= OUTDATED_DAYS_DEFAULT;
}

function getDaysSince(?string $datetime): int
{
    if ($datetime === null || trim($datetime) === '') {
        return 0;
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return 0;
    }
    return max(0, (int) floor((time() - $ts) / 86400));
}

function formatPriceAge(?string $datetime): string
{
    if ($datetime === null || trim($datetime) === '') {
        return 'No date';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return 'Unknown';
    }
    $diffSeconds = max(0, time() - $ts);
    if ($diffSeconds < 3600) {
        $mins = max(1, (int) floor($diffSeconds / 60));
        return $mins . 'm ago';
    }
    if ($diffSeconds < 86400) {
        $hours = (int) floor($diffSeconds / 3600);
        return $hours . 'h ago';
    }
    $days = (int) floor($diffSeconds / 86400);
    return $days === 1 ? '1 day ago' : $days . ' days ago';
}

function formatPriceDelta(float|int|string|null $priceChange): array
{
    if ($priceChange === null || $priceChange === '') {
        return ['text' => '', 'class' => 'delta-flat'];
    }

    $val = (float) $priceChange;
    if ($val > 0.004) {
        return [
            'text'  => '+₱' . number_format($val, 2, '.', ','),
            'class' => 'delta-up',
        ];
    }
    if ($val < -0.004) {
        return [
            'text'  => '-₱' . number_format(abs($val), 2, '.', ','),
            'class' => 'delta-down',
        ];
    }
    return ['text' => '', 'class' => 'delta-flat'];
}

function operatingStatusMeta(string $status): array
{
    return match ($status) {
        'open'    => ['label' => 'Open', 'class' => 'badge-success'],
        'limited' => ['label' => 'Limited Hours', 'class' => 'badge-warning'],
        'closed'  => ['label' => 'Closed', 'class' => 'badge-danger'],
        default   => ['label' => ucfirst($status), 'class' => 'badge-neutral'],
    };
}

function stockStatusMeta(string $status): array
{
    return match ($status) {
        'available'    => ['label' => 'Available', 'class' => 'badge-success'],
        'low'          => ['label' => 'Low Stock', 'class' => 'badge-warning'],
        'out_of_stock' => ['label' => 'Out of Stock', 'class' => 'badge-danger'],
        default        => ['label' => ucfirst(str_replace('_', ' ', $status)), 'class' => 'badge-neutral'],
    };
}

function reportStatusMeta(string $status): array
{
    $canonical = normalizeDiscrepancyStatus($status);

    return match ($canonical) {
        DISCREPANCY_STATUS_SUBMITTED         => ['label' => DISCREPANCY_STATUS_SUBMITTED,         'class' => 'badge-warning'],
        DISCREPANCY_STATUS_UNDER_REVIEW      => ['label' => DISCREPANCY_STATUS_UNDER_REVIEW,      'class' => 'badge-info'],
        DISCREPANCY_STATUS_CONTACTED_STATION => ['label' => DISCREPANCY_STATUS_CONTACTED_STATION, 'class' => 'badge-warning'],
        DISCREPANCY_STATUS_RESOLVED          => ['label' => DISCREPANCY_STATUS_RESOLVED,          'class' => 'badge-success'],
        DISCREPANCY_STATUS_REFERRED_TO_DOE   => ['label' => DISCREPANCY_STATUS_REFERRED_TO_DOE,   'class' => 'badge-doe'],
        DISCREPANCY_STATUS_DISMISSED         => ['label' => DISCREPANCY_STATUS_DISMISSED,         'class' => 'badge-neutral'],
        default                              => ['label' => $canonical,                           'class' => 'badge-neutral'],
    };
}

function haversineDistanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earthRadiusKm = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);

    $a = sin($dLat / 2) * sin($dLat / 2)
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
        * sin($dLon / 2) * sin($dLon / 2);

    $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
    return $earthRadiusKm * $c;
}

function fetchActiveFuelTypes(PDO $pdo): array
{
    $stmt = $pdo->query(
        'SELECT id, code, name, sort_order
         FROM fuel_types
         WHERE is_active = 1
         ORDER BY sort_order ASC, id ASC'
    );
    return $stmt->fetchAll();
}

function fetchActiveBarangays(PDO $pdo): array
{
    $stmt = $pdo->query(
        'SELECT DISTINCT barangay
         FROM gasoline_stations
         WHERE is_active = 1 AND barangay <> \'\'
         ORDER BY barangay ASC'
    );
    return array_map(static fn (mixed $v): string => (string) $v, $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function fetchCitywideLowestPrices(PDO $pdo): array
{
    $sql = '
        SELECT
            ft.id AS fuel_type_id,
            ft.code AS fuel_code,
            ft.name AS fuel_name,
            ft.sort_order,
            fp.price,
            fp.effective_at,
            gs.id AS station_id,
            gs.station_name,
            gs.barangay,
            COALESCE(sft.stock_status, gs.stock_status) AS effective_stock_status
        FROM fuel_types ft
        LEFT JOIN fuel_prices fp
            ON fp.fuel_type_id = ft.id AND fp.is_current = 1
        LEFT JOIN gasoline_stations gs
            ON gs.id = fp.station_id AND gs.is_active = 1
        LEFT JOIN station_fuel_types sft
            ON sft.station_id = gs.id AND sft.fuel_type_id = ft.id
        WHERE ft.is_active = 1
        ORDER BY ft.sort_order ASC, fp.price ASC, gs.station_name ASC
    ';

    $rows = $pdo->query($sql)->fetchAll();
    $benchmarks = [];

    foreach ($rows as $row) {
        $fid = (int) $row['fuel_type_id'];
        if (!isset($benchmarks[$fid])) {
            $benchmarks[$fid] = [
                'fuel_type_id'  => $fid,
                'fuel_code'     => (string) $row['fuel_code'],
                'fuel_name'     => (string) $row['fuel_name'],
                'lowest_price'  => null,
                'stations'      => [],
                'is_outdated'   => false,
                'station_count' => 0,
            ];
        }

        if ($row['station_id'] === null || $row['price'] === null) {
            continue;
        }

        $stock = (string) $row['effective_stock_status'];
        if ($stock === 'out_of_stock') {
            continue;
        }

        $price = (float) $row['price'];
        $benchmarks[$fid]['station_count']++;

        if (
            $benchmarks[$fid]['lowest_price'] === null
            || $price < $benchmarks[$fid]['lowest_price']
        ) {
            $benchmarks[$fid]['lowest_price'] = $price;
            $benchmarks[$fid]['stations'] = [
                [
                    'station_id'   => (int) $row['station_id'],
                    'station_name' => (string) $row['station_name'],
                    'barangay'     => (string) $row['barangay'],
                    'effective_at' => (string) $row['effective_at'],
                    'is_outdated'  => isPriceOutdated((string) $row['effective_at']),
                ],
            ];
            $benchmarks[$fid]['is_outdated'] = isPriceOutdated((string) $row['effective_at']);
        } elseif (abs($price - $benchmarks[$fid]['lowest_price']) < 0.001) {
            $benchmarks[$fid]['stations'][] = [
                'station_id'   => (int) $row['station_id'],
                'station_name' => (string) $row['station_name'],
                'barangay'     => (string) $row['barangay'],
                'effective_at' => (string) $row['effective_at'],
                'is_outdated'  => isPriceOutdated((string) $row['effective_at']),
            ];
            if (!isPriceOutdated((string) $row['effective_at'])) {
                $benchmarks[$fid]['is_outdated'] = false;
            }
        }
    }

    return $benchmarks;
}

function renderMotoristHeader(string $pageTitle, string $activeNav = 'prices', array $options = []): void
{
    initSession();
    $motorist = $_SESSION['motorist_user'] ?? null;
    $withLeaflet = !empty($options['withLeaflet']);
    $bodyClass = trim((string) ($options['bodyClass'] ?? ''));
    $csrf = csrfToken();

    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= e($csrf) ?>">
  <title><?= e($pageTitle) ?> — <?= e(APP_NAME) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Google+Sans:wght@400;500;600;700&display=swap">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css?v=11">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/public.css?v=56">
  <?php if ($withLeaflet): ?>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
  <script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
  <?php endif; ?>
</head>
<body<?= $bodyClass !== '' ? ' class="' . e($bodyClass) . '"' : '' ?>>
  <header class="topbar">
    <div class="topbar-inner">
      <div class="topbar-left">
        <a class="topbar-brand" href="<?= e(BASE_URL) ?>/index.php">
          <span class="brand-mark" aria-hidden="true">
            <img src="<?= e(ASSETS_URL) ?>/img/gastrak-fuel-logo.jpeg" alt="">
          </span>
          <span class="brand-wordmark"><span class="brand-word-gastrak">GasTrak</span> <span class="brand-word-mati">Mati</span></span>
        </a>
      </div>

      <nav class="desktop-pill-nav" aria-label="Primary Navigation">
        <a href="<?= e(BASE_URL) ?>/index.php" class="<?= $activeNav === 'prices' ? 'is-active' : '' ?>">
          <svg class="nav-link-icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M4 21V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16M4 10h12M2 21h16M16 7h2l2 2v7a2 2 0 0 0 4 0v-5l-3-3"></path>
          </svg>
          <span>Fuel Prices</span>
        </a>
        <a href="<?= e(BASE_URL) ?>/motorist/estimator.php" class="<?= $activeNav === 'estimator' ? 'is-active' : '' ?>">
          <svg class="nav-link-icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <rect x="5" y="3" width="14" height="18" rx="2"></rect>
            <path d="M8 7h8M8 11h.01M12 11h.01M16 11h.01M8 15h.01M12 15h.01M16 15h.01"></path>
          </svg>
          <span>Fuel Calculator</span>
        </a>
        <a href="<?= e(BASE_URL) ?>/motorist/report-submit.php" class="<?= $activeNav === 'report' ? 'is-active' : '' ?>">
          <svg class="nav-link-icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M5 21V4m0 1s2-2 6-1 6 2 8 0v12s-2 2-6 1-6-2-8 1"></path>
          </svg>
          <span>Report Price</span>
        </a>
      </nav>

      <div class="topbar-right">
        <button
          type="button"
          class="header-about-btn"
          id="aboutGasTrakBtn"
          title="About GasTrak Mati"
          aria-label="About GasTrak Mati"
          aria-haspopup="dialog"
          aria-controls="aboutGasTrakModal"
        >
          <svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="12" cy="12" r="9"></circle>
            <path d="M12 11v5"></path>
            <path d="M12 8h.01"></path>
          </svg>
        </button>
        <?php if ($motorist): ?>
          <div class="account-menu" id="motoristAccountMenu">
            <button
              type="button"
              class="account-trigger header-action-pill header-icon-action <?= in_array($activeNav, ['my-reports', 'profile'], true) ? 'is-active' : '' ?>"
              id="accountMenuBtn"
              title="Account"
              aria-label="Account"
              aria-expanded="false"
              aria-haspopup="true"
            >
              <svg class="header-user-icon" viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="12" cy="8" r="4"></circle>
                <path d="M5 21v-1a7 7 0 0 1 14 0v1"></path>
              </svg>
            </button>

            <div class="account-dropdown" id="accountDropdown" role="menu">
              <div class="account-dropdown-header">
                <strong><?= e((string) ($motorist['full_name'] ?? 'Motorist')) ?></strong>
                <span><?= e((string) ($motorist['email'] ?? '')) ?></span>
              </div>
              <a href="<?= e(BASE_URL) ?>/motorist/my-reports.php" role="menuitem" class="<?= $activeNav === 'my-reports' ? 'is-active' : '' ?>">
                My Discrepancy Reports
              </a>
              <a href="<?= e(BASE_URL) ?>/motorist/profile.php" role="menuitem" class="<?= $activeNav === 'profile' ? 'is-active' : '' ?>">
                Account Profile
              </a>
              <div class="account-dropdown-divider"></div>
              <a href="<?= e(BASE_URL) ?>/motorist/auth.php?logout=1" role="menuitem" class="is-danger">
                Sign Out
              </a>
            </div>
          </div>
        <?php else: ?>
          <a href="<?= e(BASE_URL) ?>/motorist/auth.php" class="btn-signin-pill header-action-pill header-icon-action <?= $activeNav === 'auth' ? 'is-active' : '' ?>" title="Motorist Sign In" aria-label="Motorist Sign In">
            <svg class="header-user-icon" viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <circle cx="12" cy="8" r="4"></circle>
              <path d="M5 21v-1a7 7 0 0 1 14 0v1"></path>
            </svg>
          </a>
        <?php endif; ?>
      </div>
    </div>
  </header>

  <nav class="mobile-bottom-nav" aria-label="Mobile Navigation">
    <a href="<?= e(BASE_URL) ?>/index.php" class="mobile-tab <?= $activeNav === 'prices' ? 'is-active' : '' ?>">
      <svg class="mobile-tab-svg" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M3 22V6a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16"/>
        <path d="M3 12h12"/>
        <path d="M15 8h2a2 2 0 0 1 2 2v5a1.5 1.5 0 0 0 3 0V9l-3-3"/>
        <path d="M2 22h14"/>
      </svg>
      <span>Prices</span>
    </a>
    <a href="<?= e(BASE_URL) ?>/motorist/estimator.php" class="mobile-tab <?= $activeNav === 'estimator' ? 'is-active' : '' ?>">
      <svg class="mobile-tab-svg" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <rect x="4" y="2" width="16" height="20" rx="2"/>
        <line x1="8" y1="6" x2="16" y2="6"/>
        <line x1="8" y1="11" x2="8.01" y2="11"/>
        <line x1="12" y1="11" x2="12.01" y2="11"/>
        <line x1="16" y1="11" x2="16.01" y2="11"/>
        <line x1="8" y1="15" x2="8.01" y2="15"/>
        <line x1="12" y1="15" x2="12.01" y2="15"/>
        <line x1="16" y1="15" x2="16.01" y2="15"/>
      </svg>
      <span>Calculator</span>
    </a>
    <a href="<?= e(BASE_URL) ?>/motorist/report-submit.php" class="mobile-tab <?= $activeNav === 'report' ? 'is-active' : '' ?>">
      <svg class="mobile-tab-svg" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/>
        <line x1="4" y1="22" x2="4" y2="15"/>
      </svg>
      <span>Report</span>
    </a>
    <?php if ($motorist): ?>
      <a href="<?= e(BASE_URL) ?>/motorist/my-reports.php" class="mobile-tab <?= $activeNav === 'my-reports' ? 'is-active' : '' ?>">
        <svg class="mobile-tab-svg" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
          <polyline points="14 2 14 8 20 8"/>
          <line x1="16" y1="13" x2="8" y2="13"/>
          <line x1="16" y1="17" x2="8" y2="17"/>
        </svg>
        <span>My Reports</span>
      </a>
    <?php else: ?>
      <a href="<?= e(BASE_URL) ?>/motorist/auth.php" class="mobile-tab <?= $activeNav === 'auth' ? 'is-active' : '' ?>">
        <svg class="mobile-tab-svg" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
          <circle cx="12" cy="7" r="4"/>
        </svg>
        <span>Sign In</span>
      </a>
    <?php endif; ?>
  </nav>

  <div class="about-modal-backdrop" id="aboutGasTrakModal" aria-hidden="true">
    <section class="about-modal" role="dialog" aria-modal="true" aria-labelledby="aboutGasTrakTitle" aria-describedby="aboutGasTrakDescription">
      <header class="about-modal-header">
        <div>
          <span class="about-modal-badge">CITY GOVERNMENT OF MATI</span>
          <h2 id="aboutGasTrakTitle">About GasTrak Mati</h2>
        </div>
        <button type="button" class="about-modal-close" id="aboutGasTrakClose" aria-label="Close About GasTrak Mati">
          <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
            <path d="M6 6l12 12M18 6L6 18"></path>
          </svg>
        </button>
      </header>
      <div class="about-modal-body" id="aboutGasTrakDescription">
        <section class="about-modal-section">
          <h3>History &amp; Purpose</h3>
          <p>GasTrak Mati was conceptualized by Mark Dave B. Tamala as a final project for Integrative Programming 2, born out of a goal to bridge local fuel price transparency and practical civic utility in Mati City. Designed in alignment with the City Government of Mati's public service initiatives, the platform empowers motorists to compare verified retail fuel prices across barangays, calculate refueling expenses, and report pump price discrepancies in real time.</p>
        </section>
        <section class="about-modal-section">
          <h3>Development Team</h3>
          <ul class="about-team-list">
            <li><strong>Mark Dave B. Tamala</strong></li>
            <li><strong>Gerald Maynocao</strong></li>
            <li><strong>Ariel Cristian Romano</strong></li>
            <li><strong>Eric Milan Tucoyo</strong></li>
            <li><strong>Junnryn Manuel</strong></li>
            <li><strong>Maykyla Villamero</strong></li>
          </ul>
          <p class="about-team-note">Developed collaboratively by the BSIT Business Analytics student development team to modernize local fuel price transparency and public service delivery in Mati City.</p>
        </section>
      </div>
    </section>
  </div>

  <script>
  (function () {
    const btn = document.getElementById('accountMenuBtn');
    const dropdown = document.getElementById('accountDropdown');

    function toggleDropdown(open) {
      if (!btn || !dropdown) return;
      dropdown.classList.toggle('is-open', open);
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    if (btn && dropdown) {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        toggleDropdown(!dropdown.classList.contains('is-open'));
      });

      document.addEventListener('click', (e) => {
        if (dropdown.classList.contains('is-open') && !dropdown.contains(e.target) && !btn.contains(e.target)) {
          toggleDropdown(false);
        }
      });

      document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && dropdown.classList.contains('is-open')) {
          toggleDropdown(false);
        }
      });
    }

    const aboutBtn = document.getElementById('aboutGasTrakBtn');
    const aboutModal = document.getElementById('aboutGasTrakModal');
    const aboutCloseBtn = document.getElementById('aboutGasTrakClose');
    let lastAboutFocus = null;

    function setAboutModalOpen(open) {
      if (!aboutModal || !aboutBtn) return;
      aboutModal.classList.toggle('is-open', open);
      aboutModal.setAttribute('aria-hidden', open ? 'false' : 'true');
      document.body.classList.toggle('about-modal-open', open);
      if (open) {
        lastAboutFocus = document.activeElement;
        aboutCloseBtn?.focus();
      } else {
        (lastAboutFocus instanceof HTMLElement ? lastAboutFocus : aboutBtn).focus();
      }
    }

    if (aboutBtn && aboutModal && aboutCloseBtn) {
      aboutBtn.addEventListener('click', () => setAboutModalOpen(true));
      aboutCloseBtn.addEventListener('click', () => setAboutModalOpen(false));
      aboutModal.addEventListener('click', (event) => {
        if (event.target === aboutModal) setAboutModalOpen(false);
      });
      aboutModal.addEventListener('keydown', (event) => {
        if (event.key !== 'Tab') return;
        const focusable = aboutModal.querySelectorAll('button:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])');
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
          event.preventDefault();
          last?.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
          event.preventDefault();
          first?.focus();
        }
      });
      document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && aboutModal.classList.contains('is-open')) {
          setAboutModalOpen(false);
        }
      });
    }
  })();
  </script>
<?php
}

function renderMotoristFlash(): void
{
    $flash = getFlash();
    if (!$flash) {
        return;
    }
    $type = $flash['type'] ?? 'info';
    $alertClass = match ($type) {
        'success' => 'alert-success',
        'warning' => 'alert-warning',
        'danger', 'error' => 'alert-danger',
        default   => 'alert-info',
    };
    ?>
    <div class="alert <?= e($alertClass) ?>" role="alert">
      <?= e((string) ($flash['message'] ?? '')) ?>
    </div>
    <?php
}

function renderMotoristFooter(bool $withLeaflet = false): void
{
    ?>
  <footer class="public-footer">
    <div class="container public-footer-inner">
      <div>
        <strong><?= e(APP_NAME) ?></strong> — City Government of Mati, Business Permits and Licensing Office (BPLO)
        <p class="text-muted footer-note">
          Prices shown are submitted by licensed gasoline stations. Spot a pump mismatch? Sign in and file a discrepancy report.
        </p>
      </div>
      <div class="footer-links">
        <a href="<?= e(BASE_URL) ?>/index.php">Price Board</a>
        <a href="<?= e(BASE_URL) ?>/motorist/estimator.php">Fuel Calculator</a>
        <a href="<?= e(BASE_URL) ?>/motorist/report-submit.php">Report Discrepancy</a>
        <a href="<?= e(BASE_URL) ?>/motorist/auth.php">Motorist Portal</a>
      </div>
    </div>
  </footer>
  <script src="<?= e(ASSETS_URL) ?>/js/app.js"></script>
</body>
</html>
<?php
}