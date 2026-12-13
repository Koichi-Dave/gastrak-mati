<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/cookies.php';
require_once dirname(__DIR__) . '/includes/station_hours.php';
require_once __DIR__ . '/motorist/_helpers.php';

initSession();
setLastPortalHint('motorist');

$pdo = getDB();
ensureStationHoursColumns($pdo);
$motorist = $_SESSION['motorist_user'] ?? null;

const MATI_DEFAULT_LAT = 6.9551200;
const MATI_DEFAULT_LNG = 126.2165800;

$fuelTypes = fetchActiveFuelTypes($pdo);
$barangays = fetchActiveBarangays($pdo);
$benchmarks = fetchCitywideLowestPrices($pdo);

$searchQuery = trim((string) ($_GET['q'] ?? ''));
$selectedBarangay = trim((string) ($_GET['barangay'] ?? ''));
$fuelTypeParam = $_GET['fuel_type_id'] ?? '';
$selectedFuelId = (ctype_digit((string) $fuelTypeParam) && (int) $fuelTypeParam > 0)
    ? (int) $fuelTypeParam
    : null;

$userLat = is_numeric($_GET['lat'] ?? null) ? (float) $_GET['lat'] : null;
$userLng = is_numeric($_GET['lng'] ?? null) ? (float) $_GET['lng'] : null;
$hasCustomCoords = ($userLat !== null && $userLng !== null && $userLat >= -90 && $userLat <= 90 && $userLng >= -180 && $userLng <= 180);
$refLat = $hasCustomCoords ? $userLat : MATI_DEFAULT_LAT;
$refLng = $hasCustomCoords ? $userLng : MATI_DEFAULT_LNG;

if (isset($_GET['barangay']) || isset($_GET['fuel_type_id'])) {
    setMotoristPreferences($selectedFuelId, $selectedBarangay !== '' ? $selectedBarangay : null);
}
$savedPrefs = getMotoristPreferences();

$stationSql = '
    SELECT
        gs.id,
        gs.station_name,
        gs.brand,
        gs.permit_number,
        gs.barangay,
        gs.address,
        gs.latitude,
        gs.longitude,
        gs.contact_number,
        gs.operating_hours,
        gs.operating_status,
        gs.temporary_operating_hours,
        gs.temporary_operating_status,
        gs.temporary_hours_starts_at,
        gs.temporary_hours_ends_at,
        gs.emergency_closed,
        gs.emergency_closed_at,
        gs.stock_status
    FROM gasoline_stations gs
    WHERE gs.is_active = 1
    ORDER BY gs.station_name ASC
';
$rawStations = $pdo->query($stationSql)->fetchAll();

$pricesSql = '
    SELECT
        fp.station_id,
        fp.fuel_type_id,
        ft.code AS fuel_code,
        ft.name AS fuel_name,
        ft.sort_order,
        fp.price,
        fp.previous_price,
        fp.price_change,
        fp.effective_at,
        fp.notes,
        COALESCE(sft.stock_status, gs.stock_status) AS stock_status
    FROM fuel_prices fp
    INNER JOIN gasoline_stations gs
        ON gs.id = fp.station_id AND gs.is_active = 1
    INNER JOIN fuel_types ft
        ON ft.id = fp.fuel_type_id AND ft.is_active = 1
    LEFT JOIN station_fuel_types sft
        ON sft.station_id = gs.id AND sft.fuel_type_id = ft.id
    WHERE fp.is_current = 1
      AND (sft.is_offered IS NULL OR sft.is_offered = 1)
    ORDER BY ft.sort_order ASC, ft.id ASC
';
$rawPrices = $pdo->query($pricesSql)->fetchAll();

$pricesByStation = [];
foreach ($rawPrices as $pRow) {
    $sid = (int) $pRow['station_id'];
    $fid = (int) $pRow['fuel_type_id'];
    $price = (float) $pRow['price'];
    $stockStatus = (string) $pRow['stock_status'];
    $effectiveAt = (string) $pRow['effective_at'];
    $isOutdated = isPriceOutdated($effectiveAt);

    $cityLowest = $benchmarks[$fid]['lowest_price'] ?? null;
    $isLowest = (
        $cityLowest !== null
        && $stockStatus !== 'out_of_stock'
        && abs($price - (float) $cityLowest) < 0.001
    );

    $pricesByStation[$sid][] = [
        'fuel_type_id'   => $fid,
        'fuel_code'      => (string) $pRow['fuel_code'],
        'fuel_name'      => (string) $pRow['fuel_name'],
        'price'          => $price,
        'previous_price' => $pRow['previous_price'] !== null ? (float) $pRow['previous_price'] : null,
        'price_change'   => $pRow['price_change'] !== null ? (float) $pRow['price_change'] : null,
        'effective_at'   => $effectiveAt,
        'age_label'      => formatPriceAge($effectiveAt),
        'days_since'     => getDaysSince($effectiveAt),
        'is_outdated'    => $isOutdated,
        'stock_status'   => $stockStatus,
        'is_lowest'      => $isLowest,
    ];
}

$stations = [];
$maxLowestCount = 0;
$initialVisibleCount = 0;

foreach ($rawStations as $st) {
    $sid = (int) $st['id'];
    $operatingState = stationOperatingState($st);
    $offeredFuels = $pricesByStation[$sid] ?? [];

    $matchesBarangay = ($selectedBarangay === '' || strcasecmp((string) $st['barangay'], $selectedBarangay) === 0);
    $matchesQuery = true;
    if ($searchQuery !== '') {
        $needle = mb_strtolower($searchQuery);
        $haystack = mb_strtolower(
            $st['station_name'] . ' ' . $st['barangay'] . ' ' . $st['brand'] . ' ' . $st['address']
        );
        $matchesQuery = str_contains($haystack, $needle);
    }

    $matchesFuel = ($selectedFuelId === null);
    if (!$matchesFuel) {
        foreach ($offeredFuels as $f) {
            if ($f['fuel_type_id'] === $selectedFuelId) {
                $matchesFuel = true;
                break;
            }
        }
    }

    $matchesInitial = ($matchesBarangay && $matchesQuery && $matchesFuel);
    if ($matchesInitial) {
        $initialVisibleCount++;
    }

    $lowestCount = 0;
    $hasOutdated = false;
    $minAvailablePrice = null;
    $selectedFuelPrice = null;
    $latestEffectiveAt = null;

    foreach ($offeredFuels as $f) {
        if ($f['is_lowest']) {
            $lowestCount++;
        }
        if ($f['is_outdated']) {
            $hasOutdated = true;
        }
        if ($f['stock_status'] !== 'out_of_stock') {
            if ($minAvailablePrice === null || $f['price'] < $minAvailablePrice) {
                $minAvailablePrice = $f['price'];
            }
        }
        if ($selectedFuelId !== null && $f['fuel_type_id'] === $selectedFuelId) {
            $selectedFuelPrice = $f['stock_status'] === 'out_of_stock' ? ($f['price'] + 10000) : $f['price'];
        }
        if ($latestEffectiveAt === null || strtotime($f['effective_at']) > strtotime($latestEffectiveAt)) {
            $latestEffectiveAt = $f['effective_at'];
        }
    }

    if ($lowestCount > $maxLowestCount) {
        $maxLowestCount = $lowestCount;
    }

    $lat = $st['latitude'] !== null ? (float) $st['latitude'] : null;
    $lng = $st['longitude'] !== null ? (float) $st['longitude'] : null;

    $matiBarangayCoords = [
        'Central' => [6.9551200, 126.2165800],
        'Matiao'  => [6.9498500, 126.2084200],
        'Dahican' => [6.9312400, 126.2569100],
        'Sainz'   => [6.9614800, 126.2241100],
        'Badas'   => [6.9721000, 126.1852300],
        'Madang'  => [6.9608280, 126.2046470],
        'Bobon'   => [6.9125000, 126.2882000],
        'Mayo'    => [6.9854000, 126.2540000],
    ];
    $coordsValid = ($lat !== null && $lng !== null && $lat >= 6.60 && $lat <= 7.25 && $lng >= 125.90 && $lng <= 126.60);
    if (!$coordsValid) {
        $brgyKey = ucfirst(strtolower(trim((string) $st['barangay'])));
        [$lat, $lng] = $matiBarangayCoords[$brgyKey] ?? [MATI_DEFAULT_LAT, MATI_DEFAULT_LNG];
    }

    $distanceKm = haversineDistanceKm($refLat, $refLng, $lat, $lng);

    $stations[] = [
        'id'                  => $sid,
        'station_name'        => (string) $st['station_name'],
        'brand'               => (string) $st['brand'],
        'permit_number'       => (string) $st['permit_number'],
        'barangay'            => (string) $st['barangay'],
        'address'             => (string) $st['address'],
        'latitude'            => $lat,
        'longitude'           => $lng,
        'contact_number'      => (string) ($st['contact_number'] ?? ''),
        'operating_hours'     => $operatingState['operating_hours'],
        'operating_status'    => $operatingState['operating_status'],
        'stock_status'        => (string) $st['stock_status'],
        'fuels'               => $offeredFuels,
        'lowest_count'        => $lowestCount,
        'has_outdated'        => $hasOutdated,
        'latest_effective_at' => $latestEffectiveAt,
        'min_available_price' => $minAvailablePrice,
        'selected_fuel_price' => $selectedFuelPrice,
        'distance_km'         => $distanceKm,
        'matches_initial'     => $matchesInitial,
    ];
}

foreach ($stations as &$stRef) {
    $stRef['is_most_lowest'] = ($maxLowestCount > 0 && $stRef['lowest_count'] === $maxLowestCount);
}
unset($stRef);

usort($stations, static function (array $a, array $b) use ($selectedFuelId): int {
    if ($selectedFuelId !== null) {
        $pa = $a['selected_fuel_price'] ?? 99999.0;
        $pb = $b['selected_fuel_price'] ?? 99999.0;
        if (abs($pa - $pb) > 0.0001) {
            return $pa <=> $pb;
        }
    }

    if ($a['lowest_count'] !== $b['lowest_count']) {
        return $b['lowest_count'] <=> $a['lowest_count'];
    }

    $pa = $a['min_available_price'] ?? 99999.0;
    $pb = $b['min_available_price'] ?? 99999.0;
    if (abs($pa - $pb) > 0.0001) {
        return $pa <=> $pb;
    }

    return strcasecmp($a['station_name'], $b['station_name']);
});

$mapStationsPayload = array_map(static function (array $s) use ($motorist): array {
    $reportTarget = $motorist
        ? BASE_URL . '/motorist/report-submit.php?station_id=' . $s['id']
        : BASE_URL . '/motorist/auth.php?next=' . rawurlencode('motorist/report-submit.php?station_id=' . $s['id']);

    $directionsUrl = ($s['latitude'] !== null && $s['longitude'] !== null)
        ? 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode((string) $s['latitude'] . ',' . (string) $s['longitude'])
        : null;

    return [
        'id'                  => $s['id'],
        'station_name'        => $s['station_name'],
        'brand'               => $s['brand'],
        'barangay'            => $s['barangay'],
        'address'             => $s['address'],
        'latitude'            => $s['latitude'],
        'longitude'           => $s['longitude'],
        'operating_hours'     => $s['operating_hours'],
        'operating_status'    => $s['operating_status'],
        'lowest_count'        => $s['lowest_count'],
        'is_most_lowest'      => $s['is_most_lowest'],
        'has_outdated'        => $s['has_outdated'],
        'min_available_price' => $s['min_available_price'],
        'distance_km'         => $s['distance_km'] !== null ? round($s['distance_km'], 2) : null,
        'matches_initial'     => $s['matches_initial'],
        'search_text'         => strtolower($s['station_name'] . ' ' . $s['barangay'] . ' ' . $s['brand'] . ' ' . $s['address']),
        'details_url'         => BASE_URL . '/motorist/station-details.php?id=' . $s['id'],
        'estimator_url'       => BASE_URL . '/motorist/estimator.php?station_id=' . $s['id'],
        'report_url'          => $reportTarget,
        'directions_url'      => $directionsUrl,
        'fuels'               => array_map(static function (array $f): array {
            return [
                'fuel_type_id' => $f['fuel_type_id'],
                'fuel_code'    => $f['fuel_code'],
                'fuel_name'    => $f['fuel_name'],
                'price'        => $f['price'],
                'price_change' => $f['price_change'],
                'stock_status' => $f['stock_status'],
                'is_lowest'    => $f['is_lowest'],
                'is_outdated'  => $f['is_outdated'],
                'age_label'    => $f['age_label'],
            ];
        }, $s['fuels']),
    ];
}, $stations);

renderMotoristHeader('Mati City Fuel Price Board', 'prices', ['withLeaflet' => true]);
?>

  <style>
    .board-split {
      display: grid;
      grid-template-columns: minmax(0, 1.35fr) minmax(340px, 0.85fr);
      gap: 1.25rem;
      align-items: start;
    }

    .board-split .stations-pane {
      grid-column: 2;
      grid-row: 1;
      min-width: 0;
    }

    .board-split .map-section {
      grid-column: 1;
      grid-row: 1;
      position: sticky;
      top: 88px;
      min-width: 0;
    }

    .board-split .station-cards-grid {
      grid-template-columns: 1fr;
    }

    .board-split .mati-map {
      height: min(58vh, 560px);
      min-height: 400px;
    }

    @media (max-width: 1024px) {
      .board-split {
        grid-template-columns: 1fr;
      }

      .board-split .map-section,
      .board-split .stations-pane {
        grid-column: 1;
      }

      .board-split .map-section {
        grid-row: 1;
        position: static;
      }

      .board-split .stations-pane {
        grid-row: 2;
      }

      .board-split .mati-map {
        height: min(48vh, 420px);
        min-height: 300px;
      }
    }
  </style>

  <main class="container">
    <?php renderMotoristFlash(); ?>

    <section class="public-hero">
      <div class="hero-content">
        <div>
          <span class="hero-eyebrow">City Government of Mati — BPLO</span>
          <h1>Looking for the best fuel prices in Mati?</h1>
          <p>Compare fuel prices, find nearby gasoline stations, and make smarter refueling decisions.</p>
        </div>
      </div>
    </section>

    <section class="section-block" aria-labelledby="benchmark-heading">
      <div class="section-header">
        <div>
          <h2 id="benchmark-heading" class="section-title">Citywide Lowest Price Benchmarks</h2>
        </div>
      </div>

      <div class="benchmark-grid">
        <?php foreach ($benchmarks as $bm): ?>
          <?php
            $isActiveFuelCard = ($selectedFuelId === (int) $bm['fuel_type_id']);
            $hasLowestPrice = ($bm['lowest_price'] !== null);
            $cardFilterUrl = BASE_URL . '/index.php?fuel_type_id=' . (int) $bm['fuel_type_id']
                . ($selectedBarangay !== '' ? '&barangay=' . rawurlencode($selectedBarangay) : '');
          ?>
          <div class="benchmark-card <?= $hasLowestPrice ? 'has-lowest' : '' ?> <?= $isActiveFuelCard ? 'is-selected' : '' ?>" data-fuel-id="<?= e((string) $bm['fuel_type_id']) ?>">
            <div class="benchmark-top">
              <span class="fuel-code-pill"><?= e($bm['fuel_name']) ?></span>
              <?php if ($bm['is_outdated']): ?>
                <span class="badge badge-warning" title="Lowest benchmark price was updated 7+ days ago">7+ days</span>
              <?php endif; ?>
            </div>
            <?php if ($hasLowestPrice): ?>
              <div class="benchmark-price"><?= e(formatPeso($bm['lowest_price'])) ?><span class="per-liter">/L</span></div>
              <div class="benchmark-station">
                <?php
                  $firstSt = $bm['stations'][0];
                  $tieCount = count($bm['stations']);
                ?>
                <a href="<?= e(BASE_URL) ?>/motorist/station-details.php?id=<?= e((string) $firstSt['station_id']) ?>">
                  <?= e($firstSt['station_name']) ?>
                </a>
                <span class="text-muted">(<?= e($firstSt['barangay']) ?>)</span>
                <?php if ($tieCount > 1): ?>
                  <span class="text-muted">+<?= e((string) ($tieCount - 1)) ?> more</span>
                <?php endif; ?>
              </div>
              <div class="benchmark-footer">
                <a href="<?= e($cardFilterUrl) ?>" class="benchmark-filter-link js-benchmark-filter" data-fuel-id="<?= e((string) $bm['fuel_type_id']) ?>">Filter &amp; compare &rarr;</a>
              </div>
            <?php else: ?>
              <div class="benchmark-price text-muted">—</div>
              <div class="benchmark-station text-muted">No in-stock listings</div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <section class="card filter-card" aria-label="Search and filter stations">
      <form method="GET" action="<?= e(BASE_URL) ?>/index.php" class="filter-form" id="boardFilterForm">
        <div class="filter-intro">
          <svg viewBox="0 0 24 24" width="27" height="27" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="11" cy="11" r="7"></circle>
            <path d="m20 20-4-4"></path>
          </svg>
          <span>
            <strong>Search and Filters</strong>
            <small>Find stations by name, barangay, or fuel grade.</small>
          </span>
        </div>

        <div class="filter-field filter-search">
          <label for="q" class="form-label">Search Station or Barangay</label>
          <div class="filter-search-control">
            <svg class="filter-search-icon" viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <circle cx="11" cy="11" r="7"></circle>
              <path d="m20 20-4-4"></path>
            </svg>
            <input
              type="search"
              id="q"
              name="q"
              class="form-control"
              value="<?= e($searchQuery) ?>"
              placeholder="Type station name, brand, or barangay..."
              autocomplete="off"
            >
          </div>
        </div>

        <div class="filter-field">
          <label for="barangay" class="form-label">Barangay</label>
          <select id="barangay" name="barangay" class="form-control">
            <option value="">All Barangays</option>
            <?php foreach ($barangays as $brgy): ?>
              <option value="<?= e($brgy) ?>" <?= $selectedBarangay === $brgy ? 'selected' : '' ?>>
                Brgy. <?= e($brgy) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="filter-field">
          <label for="fuel_type_id" class="form-label">Fuel Grade</label>
          <select id="fuel_type_id" name="fuel_type_id" class="form-control">
            <option value="">All Fuel Grades</option>
            <?php foreach ($fuelTypes as $ft): ?>
              <option value="<?= e((string) $ft['id']) ?>" <?= $selectedFuelId === (int) $ft['id'] ? 'selected' : '' ?>>
                <?= e($ft['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <?php if ($hasCustomCoords): ?>
          <input type="hidden" name="lat" id="filterLat" value="<?= e((string) $userLat) ?>">
          <input type="hidden" name="lng" id="filterLng" value="<?= e((string) $userLng) ?>">
        <?php else: ?>
          <input type="hidden" name="lat" id="filterLat" value="">
          <input type="hidden" name="lng" id="filterLng" value="">
        <?php endif; ?>

        <?php
          $hasAnyFilter = ($searchQuery !== '' || $selectedBarangay !== '' || $selectedFuelId !== null);
        ?>
        <div class="filter-actions">
          <button type="button" id="resetFiltersBtn" class="btn btn-secondary <?= $hasAnyFilter ? '' : 'is-hidden' ?>">
            Clear Filters
          </button>
        </div>
      </form>

      <?php if ($selectedFuelId === null && $selectedBarangay === '' && (!empty($savedPrefs['fuel_type_id']) || !empty($savedPrefs['barangay']))): ?>
        <div class="saved-pref-bar">
          <span class="text-muted">Saved preference:</span>
          <?php
            $prefUrl = BASE_URL . '/index.php?';
            $prefQueryParts = [];
            $prefParts = [];
            if (!empty($savedPrefs['barangay'])) {
                $prefParts[] = 'Brgy. ' . $savedPrefs['barangay'];
                $prefQueryParts[] = 'barangay=' . rawurlencode((string) $savedPrefs['barangay']);
            }
            if (!empty($savedPrefs['fuel_type_id'])) {
                foreach ($fuelTypes as $ft) {
                    if ((int) $ft['id'] === (int) $savedPrefs['fuel_type_id']) {
                        $prefParts[] = $ft['name'];
                        $prefQueryParts[] = 'fuel_type_id=' . (int) $ft['id'];
                        break;
                    }
                }
            }
            $prefUrl .= implode('&', $prefQueryParts);
          ?>
          <?php if (!empty($prefParts)): ?>
            <a href="<?= e($prefUrl) ?>" class="pref-chip">Apply <?= e(implode(' · ', $prefParts)) ?></a>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </section>

    <div class="board-split">

    <section class="card map-section" aria-labelledby="map-heading">
      <div class="map-toolbar">
        <div>
          <h2 id="map-heading" class="card-title map-heading">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"></path>
              <circle cx="12" cy="10" r="2.5"></circle>
            </svg>
            Mati City Station Map
          </h2>
          <p class="text-muted map-subtitle" id="locationStatusText">
            <?php if ($hasCustomCoords): ?>
              Distances measured from your current GPS location (<?= e(number_format((float) $refLat, 4)) ?>, <?= e(number_format((float) $refLng, 4)) ?>).
            <?php else: ?>
              Distances measured from Mati City Poblacion center. Click "Near Me" to use your live GPS.
            <?php endif; ?>
          </p>
        </div>
        <div class="map-toolbar-actions">
          <button type="button" id="nearMeBtn" class="btn btn-near-me">📍 Near Me</button>
          <button type="button" id="fullscreenMapBtn" class="btn btn-primary">⛶ Full Screen Map</button>
        </div>
      </div>

      <div id="mapWrapper" class="map-wrapper">
        <div class="map-fullscreen-bar">
          <div class="map-fs-title">
            <strong><?= e(APP_NAME) ?> — Mati City Fuel Map</strong>
            <span class="text-muted">(<?= e((string) count($stations)) ?> stations shown)</span>
          </div>
          <div class="map-fs-controls">
            <button type="button" id="nearMeFsBtn" class="btn btn-near-me btn-sm">📍 Near Me</button>
            <button type="button" id="exitFullscreenBtn" class="btn btn-primary btn-sm">✕ Exit Full Screen (Esc)</button>
          </div>
        </div>

        <div id="matiMap" class="mati-map" aria-label="Interactive map of Mati City gasoline stations"></div>

        <div class="map-legend" aria-label="Map marker legend">
          <span><i class="map-legend-dot is-regular"></i> Station</span>
          <span><i class="map-legend-dot is-lowest" aria-hidden="true"></i> Most lowest prices</span>
          <span><i class="map-legend-dot is-outdated" aria-hidden="true"></i> Outdated price</span>
        </div>

        <aside id="mapSelectedCard" class="map-floating-card is-hidden" aria-live="polite">
          <button type="button" id="mapSheetHandle" class="map-sheet-handle" aria-label="Collapse station summary" aria-expanded="true">
            <span class="map-sheet-grabber" aria-hidden="true"></span>
          </button>
          <div class="map-sheet-content">
            <div class="map-floating-header">
              <div>
                <h3 id="mfcTitle">Select a station</h3>
                <p id="mfcSubtitle" class="text-muted"></p>
              </div>
              <button type="button" id="mfcCloseBtn" class="map-floating-close" aria-label="Close station summary">&times;</button>
            </div>
            <div id="mfcBadges" class="badge-row"></div>
            <div id="mfcFuels" class="mfc-fuels-list"></div>
            <div class="mfc-actions">
              <a id="mfcDetailsLink" href="#" class="btn btn-primary btn-sm">Details</a>
              <a id="mfcDirectionsLink" href="#" target="_blank" rel="noopener" class="btn btn-secondary btn-sm">Directions</a>
              <a id="mfcReportLink" href="#" class="btn btn-outline-danger btn-sm">Report</a>
            </div>
          </div>
        </aside>
      </div>
    </section>

    <section class="section-block stations-pane" aria-labelledby="stations-heading">
      <div class="section-header">
        <div>
          <h2 id="stations-heading" class="section-title">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M4 21V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16M4 10h12M2 21h16M16 7h2l2 2v7a2 2 0 0 0 4 0v-5l-3-3"></path>
            </svg>
            Gasoline Stations
            <span class="count-pill" id="stationsCountPill"><?= e((string) $initialVisibleCount) ?></span>
          </h2>
        </div>
      </div>

      <div id="liveEmptyState" class="card empty-state <?= $initialVisibleCount > 0 ? 'is-hidden' : '' ?>">
        <h3>No matching gasoline stations found</h3>
        <p class="text-muted">Try clearing your search term or selecting a different barangay or fuel grade.</p>
        <button type="button" id="emptyResetBtn" class="btn btn-primary">Show All Stations</button>
      </div>

      <div class="station-cards-grid" id="stationCardsGrid">
        <?php foreach ($stations as $station): ?>
          <?php
            $opMeta = operatingStatusMeta($station['operating_status']);
            $reportHref = $motorist
                ? BASE_URL . '/motorist/report-submit.php?station_id=' . $station['id']
                : BASE_URL . '/motorist/auth.php?next=' . rawurlencode('motorist/report-submit.php?station_id=' . $station['id']);
          ?>
          <article
            class="card station-card <?= $station['is_most_lowest'] ? 'station-card-featured' : '' ?> <?= $station['matches_initial'] ? '' : 'is-hidden' ?>"
            data-station-id="<?= e((string) $station['id']) ?>"
            data-lat="<?= $station['latitude'] !== null ? e((string) $station['latitude']) : '' ?>"
            data-lng="<?= $station['longitude'] !== null ? e((string) $station['longitude']) : '' ?>"
          >
              <div class="station-card-header">
                <div class="station-card-title-wrap">
                  <div class="station-brand-row">
                    <span class="badge <?= e($opMeta['class']) ?>"><?= e($opMeta['label']) ?></span>
                    <?php if ($station['is_most_lowest']): ?>
                      <span class="badge badge-star">★ Most Lowest Prices</span>
                    <?php elseif ($station['lowest_count'] > 0): ?>
                      <span class="badge badge-success">★ <?= e((string) $station['lowest_count']) ?> Lowest</span>
                    <?php endif; ?>
                    <?php if ($station['has_outdated']): ?>
                      <span class="badge badge-outdated">⚠ Outdated Listing (<?= e((string) OUTDATED_DAYS_DEFAULT) ?>+ days)</span>
                    <?php endif; ?>
                  </div>
                  <div class="station-name-row">
                    <h3 class="station-card-name">
                      <a href="<?= e(BASE_URL) ?>/motorist/station-details.php?id=<?= e((string) $station['id']) ?>">
                        <?= e($station['station_name']) ?>
                      </a>
                    </h3>
                    <?php if ($station['distance_km'] !== null): ?>
                      <span class="distance-pill" data-distance-pill>
                        <?= e(number_format((float) $station['distance_km'], 2)) ?> km
                      </span>
                    <?php endif; ?>
                  </div>
                  <p class="station-meta-line">
                    Brgy. <?= e($station['barangay']) ?> &bull; <?= e($station['address']) ?>
                  </p>
                </div>

                <div class="station-meta-right">
                  <span class="hours-text"><?= e($station['operating_hours']) ?></span>
                </div>
              </div>

              <?php if (empty($station['fuels'])): ?>
                <p class="text-muted">No current fuel prices posted yet.</p>
              <?php else: ?>
                <div class="fuel-grades-grid">
                  <?php foreach ($station['fuels'] as $fuel): ?>
                    <?php
                      $delta = formatPriceDelta($fuel['price_change']);
                      $isHighlightedFuel = ($selectedFuelId !== null && $fuel['fuel_type_id'] === $selectedFuelId);
                    ?>
                    <div
                      class="fuel-grade-tile <?= $fuel['is_lowest'] ? 'is-lowest' : '' ?> <?= $isHighlightedFuel ? 'is-filtered' : '' ?> <?= $fuel['stock_status'] === 'out_of_stock' ? 'is-oos' : '' ?>"
                      data-fuel-id="<?= e((string) $fuel['fuel_type_id']) ?>"
                    >
                      <div class="fuel-tile-top">
                        <span class="fuel-tile-code"><?= e($fuel['fuel_name']) ?></span>
                        <div class="fuel-tile-tags">
                          <?php if ($fuel['stock_status'] === 'out_of_stock'): ?>
                            <span class="badge badge-danger">Out of Stock</span>
                          <?php elseif ($fuel['stock_status'] === 'low'): ?>
                            <span class="badge badge-warning">Low Stock</span>
                          <?php endif; ?>
                        </div>
                      </div>

                      <div class="fuel-tile-price-row">
                        <div class="fuel-tile-price">
                          <?= e(formatPeso($fuel['price'])) ?><span>/L</span>
                        </div>
                        <span class="price-delta <?= e($delta['class']) ?>">
                          <?php if ($fuel['price_change'] !== null && (float) $fuel['price_change'] > 0.004): ?>
                            &#9650; <?= e($delta['text']) ?>
                          <?php elseif ($fuel['price_change'] !== null && (float) $fuel['price_change'] < -0.004): ?>
                            &#9660; <?= e($delta['text']) ?>
                          <?php else: ?>
                            <?= e($delta['text']) ?>
                          <?php endif; ?>
                        </span>
                      </div>

                      <div class="fuel-tile-age <?= $fuel['is_outdated'] ? 'is-outdated-text' : '' ?>">
                        Updated <?= e($fuel['age_label']) ?>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>

              <div class="station-card-actions">
                <a href="<?= e(BASE_URL) ?>/motorist/station-details.php?id=<?= e((string) $station['id']) ?>" class="btn btn-primary btn-sm">
                  Station Details &amp; History
                </a>
                <a href="<?= e(BASE_URL) ?>/motorist/estimator.php?station_id=<?= e((string) $station['id']) ?>" class="btn btn-secondary btn-sm">
                  Estimate Fuel Cost
                </a>
                <a href="<?= e($reportHref) ?>" class="btn btn-outline-danger btn-sm">
                  Report Discrepancy
                </a>
                <?php if ($station['latitude'] !== null && $station['longitude'] !== null): ?>
                  <button
                    type="button"
                    class="btn btn-secondary btn-sm js-focus-map-btn"
                    data-station-id="<?= e((string) $station['id']) ?>"
                  >
                    Locate on Map
                  </button>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
      </div>
    </section>

    </div><!-- /.board-split -->

  </main>

  <script>
  (function () {
    const stationsData = <?= json_encode($mapStationsPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const defaultLat = <?= json_encode(MATI_DEFAULT_LAT) ?>;
    const defaultLng = <?= json_encode(MATI_DEFAULT_LNG) ?>;
    const initialRefLat = <?= json_encode($refLat) ?>;
    const initialRefLng = <?= json_encode($refLng) ?>;
    const hasCustomCoords = <?= json_encode($hasCustomCoords) ?>;

    const mapContainer = document.getElementById('matiMap');
    const mapWrapper = document.getElementById('mapWrapper');
    const fsBtn = document.getElementById('fullscreenMapBtn');
    const exitFsBtn = document.getElementById('exitFullscreenBtn');
    const nearMeBtn = document.getElementById('nearMeBtn');
    const nearMeFsBtn = document.getElementById('nearMeFsBtn');
    const locationStatusText = document.getElementById('locationStatusText');
    const floatingCard = document.getElementById('mapSelectedCard');
    const mfcCloseBtn = document.getElementById('mfcCloseBtn');
    const sheetHandle = document.getElementById('mapSheetHandle');

    function setSheetCollapsed(collapsed) {
      if (!floatingCard || !sheetHandle) return;
      floatingCard.classList.toggle('is-collapsed', collapsed);
      sheetHandle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
      sheetHandle.setAttribute('aria-label', collapsed ? 'Expand station summary' : 'Collapse station summary');
    }

    function escapeHtml(str) {
      return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    }

    function haversineKm(lat1, lon1, lat2, lon2) {
      const R = 6371;
      const toRad = (deg) => (deg * Math.PI) / 180;
      const dLat = toRad(lat2 - lat1);
      const dLon = toRad(lon2 - lon1);
      const a = Math.sin(dLat / 2) ** 2
        + Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLon / 2) ** 2;
      return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(Math.max(0, 1 - a)));
    }

    function formatPesoJs(val) {
      return '₱' + Number(val).toFixed(2);
    }

    function stockBadgeHtml(status) {
      if (status === 'low') return '<span class="badge badge-warning">Low Stock</span>';
      if (status === 'out_of_stock') return '<span class="badge badge-danger">Out of Stock</span>';
      return '';
    }

    function openFloatingCard(station) {
      if (!floatingCard || !station) return;
      document.getElementById('mfcTitle').textContent = station.station_name;
      const distLabel = station.distance_km !== null ? ` • ${Number(station.distance_km).toFixed(2)} km away` : '';
      document.getElementById('mfcSubtitle').textContent =
        `Brgy. ${station.barangay} • ${station.operating_hours}${distLabel}`;

      const badges = [];
      badges.push(`<span class="badge badge-neutral">${escapeHtml(station.brand)}</span>`);
      let operatingBadge;
      if (station.operating_status === 'open') {
        operatingBadge = { label: 'Open now', className: 'badge-success' };
      } else if (station.operating_status === 'limited') {
        operatingBadge = { label: 'Limited Hours', className: 'badge-warning' };
      } else {
        operatingBadge = { label: 'Closed now', className: 'badge-danger' };
      }
      badges.push(
        `<span class="badge ${operatingBadge.className}">${operatingBadge.label}</span>`
      );
      if (station.is_most_lowest) {
        badges.push('<span class="badge badge-star">★ Most Lowest Prices</span>');
      } else if (station.lowest_count > 0) {
        badges.push(`<span class="badge badge-success">★ ${station.lowest_count} Lowest</span>`);
      }
      if (station.has_outdated) {
        badges.push('<span class="badge badge-outdated">⚠ Outdated (7+ days)</span>');
      }
      document.getElementById('mfcBadges').innerHTML = badges.join(' ');

      const fuelsEl = document.getElementById('mfcFuels');
      if (!station.fuels || station.fuels.length === 0) {
        fuelsEl.innerHTML = '<p class="text-muted">No active price listings.</p>';
      } else {
        fuelsEl.innerHTML = station.fuels.map((f) => {
          const lowestTag = (f.is_lowest && f.stock_status !== 'out_of_stock') ? '<span class="lowest-tag">LOWEST</span>' : '';
          const stockTag = stockBadgeHtml(f.stock_status);
          return `
            <div class="mfc-fuel-row">
              <div>
                <strong>${escapeHtml(f.fuel_name)}</strong>
                ${lowestTag}
                ${stockTag ? `<div class="mfc-fuel-sub">${stockTag}</div>` : ''}
              </div>
              <div class="mfc-fuel-price">${formatPesoJs(f.price)}/L</div>
            </div>
          `;
        }).join('');
      }

      document.getElementById('mfcDetailsLink').href = station.details_url;
      document.getElementById('mfcReportLink').href = station.report_url;

      const dirLink = document.getElementById('mfcDirectionsLink');
      if (dirLink) {
        if (station.directions_url) {
          dirLink.href = station.directions_url;
          dirLink.classList.remove('is-hidden');
        } else {
          dirLink.classList.add('is-hidden');
        }
      }

      floatingCard.classList.remove('is-hidden');
      setSheetCollapsed(false);
    }

    if (mfcCloseBtn && floatingCard) {
      mfcCloseBtn.addEventListener('click', () => {
        floatingCard.classList.add('is-hidden');
      });
    }

    if (sheetHandle && floatingCard) {
      let pointerStartY = null;
      let pointerDragged = false;
      let suppressClick = false;

      sheetHandle.addEventListener('pointerdown', (event) => {
        pointerStartY = event.clientY;
        pointerDragged = false;
        sheetHandle.setPointerCapture(event.pointerId);
      });

      sheetHandle.addEventListener('pointerup', (event) => {
        if (pointerStartY === null) return;
        const deltaY = event.clientY - pointerStartY;
        pointerStartY = null;
        if (Math.abs(deltaY) > 24) {
          setSheetCollapsed(deltaY > 0);
          pointerDragged = true;
          suppressClick = true;
          window.setTimeout(() => {
            suppressClick = false;
            pointerDragged = false;
          }, 300);
        }
      });

      sheetHandle.addEventListener('pointercancel', () => {
        pointerStartY = null;
      });

      sheetHandle.addEventListener('click', () => {
        if (suppressClick || pointerDragged) return;
        setSheetCollapsed(!floatingCard.classList.contains('is-collapsed'));
      });
    }

    let map = null;
    let userMarker = null;
    let accuracyCircle = null;
    let liveWatchId = null;
    let lastUserLat = null;
    let lastUserLng = null;
    let selectedStationId = null;
    let sortByNearestActive = false;
    const markersByStationId = {};

    function upsertUserMarker(lat, lng, label, accuracyMeters, openPopupNow) {
      if (!map) return;

      if (userMarker) {
        userMarker.setLatLng([lat, lng]).setPopupContent(label);
        if (openPopupNow) {
          userMarker.openPopup();
        }
      } else {
        const userIcon = L.divIcon({
          className: 'user-location-pin-wrap',
          html: '<span class="user-location-pin" title="Your live location"></span>',
          iconSize: [22, 22],
          iconAnchor: [11, 11]
        });
        userMarker = L.marker([lat, lng], {
          icon: userIcon,
          zIndexOffset: 1000
        }).addTo(map).bindPopup(label);
        if (openPopupNow) {
          userMarker.openPopup();
        }
      }

      const circleRadius = (accuracyMeters && accuracyMeters > 20 && accuracyMeters < 5000)
        ? accuracyMeters
        : 800;

      if (accuracyCircle) {
        accuracyCircle.setLatLng([lat, lng]).setRadius(circleRadius);
      } else {
        accuracyCircle = L.circle([lat, lng], {
          radius: circleRadius,
          color: '#2563eb',
          fillColor: '#3b82f6',
          fillOpacity: 0.12,
          weight: 1.5,
          dashArray: '5, 5'
        }).addTo(map);
      }
    }

    if (typeof window.L !== 'undefined' && mapContainer) {
      map = L.map('matiMap').setView([initialRefLat, initialRefLng], 13);
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors'
      }).addTo(map);

      const pumpSvg = '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true"><path d="M19.77 7.23l.01-.01-3.72-3.72L15 4.56l2.11 2.11c-.94.36-1.61 1.26-1.61 2.33a2.5 2.5 0 0 0 2.5 2.5c.36 0 .69-.08 1-.21v7.21c0 .55-.45 1-1 1s-1-.45-1-1V14c0-1.1-.9-2-2-2h-1V5c0-1.1-.9-2-2-2H6c-1.1 0-2 .9-2 2v16h10v-7.5h1.5v5a2.5 2.5 0 0 0 5 0V9c0-.69-.28-1.32-.73-1.77zM12 10H6V5h6v5zm6 0c-.55 0-1-.45-1-1s.45-1 1-1 1 .45 1 1-.45 1-1 1z"/></svg>';
      const bounds = [];
      stationsData.forEach((st) => {
        if (st.latitude === null || st.longitude === null) return;
        const pinModifier = st.is_most_lowest ? 'is-lowest-pin' : (st.has_outdated ? 'is-outdated-pin' : '');
        const stationIcon = L.divIcon({
          className: 'station-map-pin-wrap',
          html: `<span class="station-map-pin ${pinModifier}">${pumpSvg}</span>`,
          iconSize: [34, 34],
          iconAnchor: [17, 17]
        });

        const marker = L.marker([st.latitude, st.longitude], {
          icon: stationIcon,
          title: st.station_name
        }).addTo(map);

        marker.on('click', () => {
          selectedStationId = st.id;
          openFloatingCard(st);
        });

        markersByStationId[st.id] = marker;
        if (st.matches_initial) {
          bounds.push([st.latitude, st.longitude]);
        } else {
          map.removeLayer(marker);
        }
      });

      if (hasCustomCoords) {
        upsertUserMarker(initialRefLat, initialRefLng, '📍 Your Location', null, false);
        bounds.push([initialRefLat, initialRefLng]);
      }

      if (bounds.length > 1) {
        map.fitBounds(bounds, { padding: [40, 40], maxZoom: 15 });
      } else if (bounds.length === 1) {
        map.setView(bounds[0], 15);
      }

      // Make sure Leaflet measures the container after the side-by-side layout settles
      setTimeout(() => map.invalidateSize(true), 200);
      window.addEventListener('resize', () => map.invalidateSize(true));
    } else if (mapContainer) {
      mapContainer.innerHTML = '<div class="map-offline-fallback">Interactive map tiles require internet access. Station GPS coordinates are listed on each card and Station Details page.</div>';
    }

    document.querySelectorAll('.js-focus-map-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        const sid = Number(btn.getAttribute('data-station-id'));
        const st = stationsData.find((item) => item.id === sid);
        if (!st) return;
        selectedStationId = st.id;
        openFloatingCard(st);
        if (map && markersByStationId[sid]) {
          mapWrapper.scrollIntoView({ behavior: 'smooth', block: 'center' });
          map.setView([st.latitude, st.longitude], 15);
        }
      });
    });

    function setFullscreen(enable) {
      if (!mapWrapper) return;
      mapWrapper.classList.toggle('is-fullscreen', enable);
      document.body.classList.toggle('map-fullscreen-open', enable);
      if (!enable && floatingCard) {
        setSheetCollapsed(false);
      }
      if (map) {
        setTimeout(() => map.invalidateSize(true), 250);
      }
      if (!enable && fsBtn) {
        fsBtn.focus();
      } else if (enable && exitFsBtn) {
        exitFsBtn.focus();
      }
    }

    if (fsBtn) {
      fsBtn.addEventListener('click', () => setFullscreen(true));
    }
    if (exitFsBtn) {
      exitFsBtn.addEventListener('click', () => setFullscreen(false));
    }
    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && mapWrapper && mapWrapper.classList.contains('is-fullscreen')) {
        setFullscreen(false);
      }
    });

    function applyCoordinates(lat, lng, usedFallback, statusLabel, accuracyMeters, options = {}) {
      const panMap = options.panMap !== false;
      const openPopupNow = Boolean(options.openPopup);
      const showNearestCard = Boolean(options.showNearestCard);

      stationsData.forEach((st) => {
        if (st.latitude !== null && st.longitude !== null) {
          st.distance_km = Number(haversineKm(lat, lng, st.latitude, st.longitude).toFixed(2));
        }
      });

      document.querySelectorAll('.station-card').forEach((card) => {
        const sLat = parseFloat(card.getAttribute('data-lat') || '');
        const sLng = parseFloat(card.getAttribute('data-lng') || '');
        const pill = card.querySelector('[data-distance-pill]');
        if (!Number.isNaN(sLat) && !Number.isNaN(sLng) && pill) {
          const d = haversineKm(lat, lng, sLat, sLng);
          pill.textContent = d.toFixed(2) + ' km';
        }
      });

      const latInput = document.getElementById('filterLat');
      const lngInput = document.getElementById('filterLng');
      if (latInput) latInput.value = lat.toFixed(7);
      if (lngInput) lngInput.value = lng.toFixed(7);

      sortByNearestActive = true;
      applyLiveFilters(true);

      if (map) {
        const markerLabel = usedFallback
          ? '📍 Mati City Poblacion (Reference Center)'
          : '📍 Your Live Location';
        upsertUserMarker(lat, lng, markerLabel, accuracyMeters, openPopupNow);
        if (panMap) {
          if (lastUserLat === null) {
            map.setView([lat, lng], 14);
          } else {
            map.panTo([lat, lng], { animate: true });
          }
        }
      }

      lastUserLat = lat;
      lastUserLng = lng;

      if (locationStatusText) {
        locationStatusText.textContent = usedFallback
          ? `${statusLabel || 'Location unavailable'} — using Mati City Poblacion center and sorted nearest first.`
          : `${statusLabel || 'Live location active'} (${lat.toFixed(4)}, ${lng.toFixed(4)}).`;
      }

      if (selectedStationId !== null) {
        const selected = stationsData.find((s) => s.id === selectedStationId);
        if (selected && floatingCard && !floatingCard.classList.contains('is-hidden')) {
          openFloatingCard(selected);
        }
      } else if (showNearestCard) {
        const nearestStation = stationsData
          .filter((s) => s.distance_km !== null)
          .sort((a, b) => a.distance_km - b.distance_km)[0];
        if (nearestStation) {
          selectedStationId = nearestStation.id;
          openFloatingCard(nearestStation);
        }
      }
    }

    function startLiveTracking() {
      if (!navigator.geolocation || !window.isSecureContext) return;
      if (liveWatchId !== null) {
        navigator.geolocation.clearWatch(liveWatchId);
      }

      [nearMeBtn, nearMeFsBtn].forEach((b) => {
        if (b) b.classList.add('is-tracking');
      });

      liveWatchId = navigator.geolocation.watchPosition(
        (pos) => {
          if (!pos || !pos.coords) return;
          const newLat = pos.coords.latitude;
          const newLng = pos.coords.longitude;
          const movedKm = (lastUserLat !== null && lastUserLng !== null)
            ? haversineKm(lastUserLat, lastUserLng, newLat, newLng)
            : 1;
          const acc = Math.round(pos.coords.accuracy || 0);
          const accText = acc > 0
            ? `Live tracking active (~${acc}m accuracy)`
            : 'Live tracking active';

          applyCoordinates(newLat, newLng, false, accText, pos.coords.accuracy, {
            panMap: movedKm > 0.015,
            openPopup: false,
            showNearestCard: false
          });
        },
        () => {},
        {
          enableHighAccuracy: true,
          timeout: 15000,
          maximumAge: 3000
        }
      );
    }

    function getBrowserPosition(options) {
      return new Promise((resolve, reject) => {
        navigator.geolocation.getCurrentPosition(resolve, reject, options);
      });
    }

    async function lookupIpLocation() {
      const endpoints = [
        { url: 'https://ipwho.is/', parse: (d) => (d && d.success !== false ? { lat: Number(d.latitude), lng: Number(d.longitude), city: d.city || '' } : null) },
        { url: 'https://ipapi.co/json/', parse: (d) => (d && !d.error ? { lat: Number(d.latitude), lng: Number(d.longitude), city: d.city || '' } : null) }
      ];

      for (const ep of endpoints) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 3500);
        try {
          const res = await fetch(ep.url, { signal: controller.signal });
          clearTimeout(timer);
          if (!res.ok) continue;
          const data = await res.json();
          const parsed = ep.parse(data);
          if (parsed && Number.isFinite(parsed.lat) && Number.isFinite(parsed.lng)) {
            const distFromMati = haversineKm(defaultLat, defaultLng, parsed.lat, parsed.lng);
            return { ...parsed, withinMati: distFromMati <= 80 };
          }
        } catch (_) {
          clearTimeout(timer);
        }
      }
      return null;
    }

    function setNearMeBusy(busy) {
      [nearMeBtn, nearMeFsBtn].forEach((b) => {
        if (!b) return;
        b.disabled = busy;
        b.textContent = busy
          ? '⏳ Detecting...'
          : (liveWatchId !== null ? '📍 Near Me (Live)' : '📍 Near Me');
      });
    }

    async function triggerNearMe() {
      setNearMeBusy(true);

      try {
        if (locationStatusText) {
          locationStatusText.textContent = 'Detecting your location...';
        }

        if (!navigator.geolocation) {
          const ipLoc = await lookupIpLocation();
          if (ipLoc && ipLoc.withinMati) {
            applyCoordinates(ipLoc.lat, ipLoc.lng, false, `Network location detected (${ipLoc.city || 'Mati area'})`, null, { showNearestCard: true, openPopup: true });
          } else {
            applyCoordinates(defaultLat, defaultLng, true, 'Browser geolocation unsupported', null, { showNearestCard: true, openPopup: true });
          }
          return;
        }

        if (!window.isSecureContext) {
          const ipLoc = await lookupIpLocation();
          if (ipLoc && ipLoc.withinMati) {
            applyCoordinates(ipLoc.lat, ipLoc.lng, false, `Network location detected (${ipLoc.city || 'Mati area'})`, null, { showNearestCard: true, openPopup: true });
          } else {
            applyCoordinates(defaultLat, defaultLng, true, 'Live browser GPS requires localhost or HTTPS', null, { showNearestCard: true, openPopup: true });
          }
          return;
        }

        if (navigator.permissions && navigator.permissions.query) {
          try {
            const perm = await navigator.permissions.query({ name: 'geolocation' });
            if (perm.state === 'denied') {
              const ipLoc = await lookupIpLocation();
              if (ipLoc && ipLoc.withinMati) {
                applyCoordinates(ipLoc.lat, ipLoc.lng, false, `Browser GPS blocked; using network location (${ipLoc.city || 'Mati area'})`, null, { showNearestCard: true, openPopup: true });
              } else {
                applyCoordinates(defaultLat, defaultLng, true, 'Location permission is blocked in your browser', null, { showNearestCard: true, openPopup: true });
              }
              return;
            }
            if (perm.state === 'prompt' && locationStatusText) {
              locationStatusText.textContent = 'Please click "Allow" on the browser location prompt...';
            }
          } catch (_) {}
        }

        let pos = null;
        let lastErr = null;

        try {
          pos = await getBrowserPosition({
            enableHighAccuracy: false,
            timeout: 8000,
            maximumAge: 60000
          });
        } catch (err1) {
          lastErr = err1;
          if (err1 && err1.code !== 1) {
            if (locationStatusText) {
              locationStatusText.textContent = 'Retrying with high-accuracy GPS...';
            }
            try {
              pos = await getBrowserPosition({
                enableHighAccuracy: true,
                timeout: 9000,
                maximumAge: 0
              });
            } catch (err2) {
              lastErr = err2;
            }
          }
        }

        if (pos && pos.coords) {
          const acc = Math.round(pos.coords.accuracy || 0);
          const accText = acc > 0
            ? `Live tracking active (~${acc}m accuracy)`
            : 'Live tracking active';
          applyCoordinates(pos.coords.latitude, pos.coords.longitude, false, accText, pos.coords.accuracy, {
            panMap: true,
            openPopup: true,
            showNearestCard: true
          });
          startLiveTracking();
          return;
        }

        const errCode = lastErr ? lastErr.code : 0;
        const baseReason = errCode === 1
          ? 'Location permission denied'
          : (errCode === 3 ? 'GPS detection timed out' : 'Device GPS unavailable');

        if (locationStatusText) {
          locationStatusText.textContent = `${baseReason} — checking network location...`;
        }

        const ipLoc = await lookupIpLocation();
        if (ipLoc && ipLoc.withinMati) {
          applyCoordinates(ipLoc.lat, ipLoc.lng, false, `Network location detected (${ipLoc.city || 'Mati area'})`, null, { showNearestCard: true, openPopup: true });
        } else if (ipLoc && !ipLoc.withinMati && ipLoc.city) {
          applyCoordinates(defaultLat, defaultLng, true, `${baseReason} (IP routed via ${ipLoc.city})`, null, { showNearestCard: true, openPopup: true });
        } else {
          applyCoordinates(defaultLat, defaultLng, true, baseReason, null, { showNearestCard: true, openPopup: true });
        }
      } finally {
        setNearMeBusy(false);
      }
    }

    const filterForm = document.getElementById('boardFilterForm');
    const searchInput = document.getElementById('q');
    const barangaySelect = document.getElementById('barangay');
    const fuelSelect = document.getElementById('fuel_type_id');
    const resetFiltersBtn = document.getElementById('resetFiltersBtn');
    const emptyResetBtn = document.getElementById('emptyResetBtn');
    const stationsCountPill = document.getElementById('stationsCountPill');
    const liveEmptyState = document.getElementById('liveEmptyState');

    function getSortPrice(st, selectedFuelId) {
      if (selectedFuelId > 0) {
        const match = (st.fuels || []).find((f) => Number(f.fuel_type_id) === selectedFuelId);
        if (!match) return 99999;
        return match.stock_status === 'out_of_stock' ? (Number(match.price) + 10000) : Number(match.price);
      }
      const inStockPrices = (st.fuels || [])
        .filter((f) => f.stock_status !== 'out_of_stock')
        .map((f) => Number(f.price))
        .filter((p) => Number.isFinite(p));
      if (inStockPrices.length > 0) {
        return Math.min(...inStockPrices);
      }
      return st.min_available_price !== null ? Number(st.min_available_price) : 99999;
    }

    function applyLiveFilters(syncUrl = true) {
      const q = (searchInput ? searchInput.value : '').trim().toLowerCase();
      const brgy = barangaySelect ? barangaySelect.value.trim() : '';
      const fuelId = fuelSelect && fuelSelect.value !== '' ? Number(fuelSelect.value) : 0;

      const matchedById = {};
      let visibleCount = 0;

      stationsData.forEach((st) => {
        const matchesQ = q === '' || (st.search_text || '').includes(q);
        const matchesBrgy = brgy === '' || st.barangay.toLowerCase() === brgy.toLowerCase();
        const matchesFuel = fuelId === 0 || (st.fuels || []).some((f) => Number(f.fuel_type_id) === fuelId);
        const isVisible = matchesQ && matchesBrgy && matchesFuel;

        matchedById[st.id] = isVisible;
        if (isVisible) visibleCount++;

        const marker = markersByStationId[st.id];
        if (map && marker) {
          if (isVisible) {
            if (!map.hasLayer(marker)) marker.addTo(map);
          } else {
            if (map.hasLayer(marker)) map.removeLayer(marker);
          }
        }
      });

      const grid = document.getElementById('stationCardsGrid');
      if (grid) {
        const cards = Array.from(grid.querySelectorAll('.station-card'));
        const stationMap = {};
        stationsData.forEach((s) => { stationMap[Number(s.id)] = s; });

        cards.sort((a, b) => {
          const sa = stationMap[Number(a.getAttribute('data-station-id'))];
          const sb = stationMap[Number(b.getAttribute('data-station-id'))];
          if (!sa || !sb) return 0;

          if (sortByNearestActive) {
            const da = sa.distance_km !== null ? Number(sa.distance_km) : 99999;
            const db = sb.distance_km !== null ? Number(sb.distance_km) : 99999;
            if (Math.abs(da - db) > 0.0001) return da - db;
          } else if (fuelId > 0) {
            const pa = getSortPrice(sa, fuelId);
            const pb = getSortPrice(sb, fuelId);
            if (Math.abs(pa - pb) > 0.0001) return pa - pb;
          }

          const diffLowest = Number(sb.lowest_count || 0) - Number(sa.lowest_count || 0);
          if (diffLowest !== 0) return diffLowest;

          const pa = getSortPrice(sa, fuelId);
          const pb = getSortPrice(sb, fuelId);
          if (Math.abs(pa - pb) > 0.0001) return pa - pb;

          return sa.station_name.localeCompare(sb.station_name);
        });

        cards.forEach((card) => {
          const sid = Number(card.getAttribute('data-station-id'));
          const show = Boolean(matchedById[sid]);
          card.classList.toggle('is-hidden', !show);
          card.querySelectorAll('.fuel-grade-tile[data-fuel-id]').forEach((tile) => {
            const tileFuelId = Number(tile.getAttribute('data-fuel-id'));
            tile.classList.toggle('is-filtered', fuelId > 0 && tileFuelId === fuelId);
          });
          grid.appendChild(card);
        });
      }

      document.querySelectorAll('.benchmark-card[data-fuel-id]').forEach((bmCard) => {
        const bmFuelId = Number(bmCard.getAttribute('data-fuel-id'));
        bmCard.classList.toggle('is-selected', fuelId > 0 && bmFuelId === fuelId);
      });

      if (stationsCountPill) {
        stationsCountPill.textContent = String(visibleCount);
      }
      if (liveEmptyState) {
        liveEmptyState.classList.toggle('is-hidden', visibleCount > 0);
      }

      const hasFilters = q !== '' || brgy !== '' || fuelId > 0 || sortByNearestActive;
      if (resetFiltersBtn) {
        resetFiltersBtn.classList.toggle('is-hidden', !hasFilters);
      }

      if (syncUrl && window.history && window.history.replaceState) {
        const params = new URLSearchParams();
        if (q !== '') params.set('q', searchInput.value.trim());
        if (brgy !== '') params.set('barangay', brgy);
        if (fuelId > 0) params.set('fuel_type_id', String(fuelId));
        const latInput = document.getElementById('filterLat');
        const lngInput = document.getElementById('filterLng');
        if (latInput && latInput.value) params.set('lat', latInput.value);
        if (lngInput && lngInput.value) params.set('lng', lngInput.value);
        const qs = params.toString();
        const nextUrl = window.location.pathname + (qs ? '?' + qs : '');
        window.history.replaceState(null, '', nextUrl);
      }
    }

    function clearAllFilters() {
      sortByNearestActive = false;
      if (searchInput) searchInput.value = '';
      if (barangaySelect) barangaySelect.value = '';
      if (fuelSelect) fuelSelect.value = '';
      applyLiveFilters(true);
    }

    if (filterForm) {
      filterForm.addEventListener('submit', (e) => {
        e.preventDefault();
        applyLiveFilters(true);
      });
    }
    if (searchInput) searchInput.addEventListener('input', () => applyLiveFilters(true));
    if (barangaySelect) barangaySelect.addEventListener('change', () => applyLiveFilters(true));
    if (fuelSelect) {
      fuelSelect.addEventListener('change', () => {
        sortByNearestActive = false;
        applyLiveFilters(true);
      });
    }
    if (resetFiltersBtn) resetFiltersBtn.addEventListener('click', clearAllFilters);
    if (emptyResetBtn) emptyResetBtn.addEventListener('click', clearAllFilters);

    document.querySelectorAll('.js-benchmark-filter').forEach((link) => {
      link.addEventListener('click', (e) => {
        e.preventDefault();
        sortByNearestActive = false;
        const fid = link.getAttribute('data-fuel-id') || '';
        if (fuelSelect) fuelSelect.value = fid;
        applyLiveFilters(true);
        const gridEl = document.getElementById('stationCardsGrid');
        if (gridEl) gridEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    });

    if (nearMeBtn) nearMeBtn.addEventListener('click', triggerNearMe);
    if (nearMeFsBtn) nearMeFsBtn.addEventListener('click', triggerNearMe);
  })();
  </script>

<?php renderMotoristFooter(true); ?>