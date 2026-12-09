<?php
/**
 * Motorist Portal — Shared Layout, Formatting & Query Helpers
 * Scope: Public & Motorist Portal (Developer 1)
 */

declare(strict_types=1);

if (
    PHP_SAPI !== 'cli'
    && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath(__FILE__) === realpath((string) $_SERVER['SCRIPT_FILENAME'])
) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

/**
 * Resolve a safe internal redirect path so open redirects are prevented.
 */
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

    // Disallow scheme-relative or external URLs unless they match BASE_URL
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

    // Relative path within public/ or motorist/
    if (preg_match('#^(index\.php|motorist/[a-zA-Z0-9_-]+\.php)(\?.*)?$#', $target) === 1) {
        return BASE_URL . '/' . $target;
    }

    return $default;
}

/**
 * Determine whether a fuel price timestamp is outdated (> OUTDATED_DAYS_DEFAULT days).
 */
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

/**
 * Return integer whole days since a given datetime.
 */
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

/**
 * Format relative age label for price updates.
 */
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

/**
 * Format price_change delta with arrow & CSS class.
 *
 * @return array{text: string, class: string}
 */
function formatPriceDelta(float|int|string|null $priceChange): array
{
    if ($priceChange === null || $priceChange === '') {
        return ['text' => 'No change', 'class' => 'delta-flat'];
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
    return ['text' => '₱0.00', 'class' => 'delta-flat'];
}

/**
 * Badge metadata for station operating_status.
 *
 * @return array{label: string, class: string}
 */
function operatingStatusMeta(string $status): array
{
    return match ($status) {
        'open'    => ['label' => 'Open', 'class' => 'badge-success'],
        'limited' => ['label' => 'Limited Hours', 'class' => 'badge-warning'],
        'closed'  => ['label' => 'Closed', 'class' => 'badge-danger'],
        default   => ['label' => ucfirst($status), 'class' => 'badge-neutral'],
    };
}

/**
 * Badge metadata for fuel/station stock_status.
 *
 * @return array{label: string, class: string}
 */
function stockStatusMeta(string $status): array
{
    return match ($status) {
        'available'    => ['label' => 'Available', 'class' => 'badge-success'],
        'low'          => ['label' => 'Low Stock', 'class' => 'badge-warning'],
        'out_of_stock' => ['label' => 'Out of Stock', 'class' => 'badge-danger'],
        default        => ['label' => ucfirst(str_replace('_', ' ', $status)), 'class' => 'badge-neutral'],
    };
}

/**
 * Badge metadata for discrepancy report status.
 *
 * @return array{label: string, class: string}
 */
function reportStatusMeta(string $status): array
{
    return match ($status) {
        'pending'                 => ['label' => 'Pending Review', 'class' => 'badge-warning'],
        'under_review'            => ['label' => 'Under Review', 'class' => 'badge-info'],
        'clarification_requested' => ['label' => 'Clarification Requested', 'class' => 'badge-warning'],
        'verified'                => ['label' => 'Verified', 'class' => 'badge-danger'],
        'resolved'                => ['label' => 'Resolved', 'class' => 'badge-success'],
        'dismissed'               => ['label' => 'Dismissed', 'class' => 'badge-neutral'],
        default                   => ['label' => ucfirst(str_replace('_', ' ', $status)), 'class' => 'badge-neutral'],
    };
}

/**
 * Compute Haversine distance in kilometers between two GPS coordinates.
 */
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

/**
 * Fetch all active fuel types ordered by sort_order.
 *
 * @return array<int, array<string, mixed>>
 */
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

/**
 * Fetch distinct active barangays from gasoline_stations.
 *
 * @return array<int, string>
 */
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

/**
 * Compute citywide lowest current price per active fuel type, excluding out_of_stock fuels.
 *
 * @return array<int, array<string, mixed>> Keyed by fuel_type_id
 */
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

/**
 * Render shared top header and navigation for the Public & Motorist Portal.
 *
 * @param array{withLeaflet?: bool, bodyClass?: string} $options
 */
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
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/public.css">
  <?php if ($withLeaflet): ?>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
  <script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
  <?php endif; ?>
</head>
<body<?= $bodyClass !== '' ? ' class="' . e($bodyClass) . '"' : '' ?>>
  <header class="topbar">
    <div class="topbar-left">
      <a class="topbar-brand" href="<?= e(BASE_URL) ?>/index.php">
        <span class="brand-mark" aria-hidden="true">⛽</span>
        <span><?= e(APP_NAME) ?></span>
      </a>
      <span class="topbar-subtitle">City of Mati BPLO</span>
    </div>
    <nav class="topbar-nav" aria-label="Motorist Portal Navigation">
      <a href="<?= e(BASE_URL) ?>/index.php" class="<?= $activeNav === 'prices' ? 'is-active' : '' ?>">Fuel Prices</a>
      <a href="<?= e(BASE_URL) ?>/motorist/estimator.php" class="<?= $activeNav === 'estimator' ? 'is-active' : '' ?>">Fuel Calculator</a>
      <a href="<?= e(BASE_URL) ?>/motorist/report-submit.php" class="<?= $activeNav === 'report' ? 'is-active' : '' ?>">Report Price</a>
      <?php if ($motorist): ?>
        <a href="<?= e(BASE_URL) ?>/motorist/my-reports.php" class="<?= $activeNav === 'my-reports' ? 'is-active' : '' ?>">My Reports</a>
        <a href="<?= e(BASE_URL) ?>/motorist/profile.php" class="<?= $activeNav === 'profile' ? 'is-active' : '' ?>">Profile</a>
        <a href="<?= e(BASE_URL) ?>/motorist/auth.php?logout=1" class="nav-pill-auth">Sign Out</a>
      <?php else: ?>
        <a href="<?= e(BASE_URL) ?>/motorist/auth.php" class="nav-pill-auth <?= $activeNav === 'auth' ? 'is-active' : '' ?>">Motorist Sign In</a>
      <?php endif; ?>
    </nav>
  </header>
<?php
}

/**
 * Render one-time flash message banner if present in session.
 */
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

/**
 * Render shared footer and script tags for the Public & Motorist Portal.
 */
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