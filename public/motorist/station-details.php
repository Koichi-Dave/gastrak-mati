<?php
/**
- Motorist Portal — Station Details Screen
- Displays full station profile, offered fuel grades, price deltas, stock status,
- board photo, copyable GPS, price history log, and discrepancy report CTA.
- Scope: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/discrepancy_status.php';
require_once dirname(__DIR__, 2) . '/includes/station_hours.php';
require_once __DIR__ . '/_helpers.php';

initSession();
$pdo = getDB();
ensureDiscrepancySchema($pdo);
$motorist = $_SESSION['motorist_user'] ?? null;
ensureStationHoursColumns($pdo);

$stationIdRaw = $_GET['id'] ?? '';
$stationId = (ctype_digit((string) $stationIdRaw) && (int) $stationIdRaw > 0)
    ? (int) $stationIdRaw
    : 0;

$station = null;
if ($stationId > 0) {
    $stmt = $pdo->prepare(
        'SELECT id, station_name, brand, permit_number, barangay, address,
                latitude, longitude, contact_number, operating_hours,
                operating_status, temporary_operating_hours,
                temporary_operating_status, temporary_hours_starts_at, temporary_hours_ends_at,
                emergency_closed, emergency_closed_at,
                stock_status, board_photo_path, updated_at
         FROM gasoline_stations
         WHERE id = :id AND is_active = 1
         LIMIT 1'
    );
    $stmt->execute([':id' => $stationId]);
    $station = $stmt->fetch() ?: null;
}

if (!$station) {
    $allStations = $pdo->query(
        'SELECT id, station_name, brand, barangay, operating_status
         FROM gasoline_stations
         WHERE is_active = 1
         ORDER BY station_name ASC'
    )->fetchAll();

    renderMotoristHeader('Station Not Found', 'prices');
    ?>
    <main class="container">
      <?php renderMotoristFlash(); ?>
      <div class="card">
        <h1 class="card-title">Station Not Found</h1>
        <p class="text-muted">
          The requested gasoline station does not exist or is currently inactive. Select an active Mati City station below:
        </p>
        <div class="station-quick-list">
          <?php foreach ($allStations as $st): ?>
            <a class="quick-station-link" href="<?= e(BASE_URL) ?>/motorist/station-details.php?id=<?= e((string) $st['id']) ?>">
              <strong><?= e($st['station_name']) ?></strong>
              <span class="text-muted"><?= e($st['brand']) ?> &bull; Brgy. <?= e($st['barangay']) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
        <div style="margin-top:16px;">
          <a href="<?= e(BASE_URL) ?>/index.php" class="btn btn-primary">Back to Price Board</a>
        </div>
      </div>
    </main>
    <?php
    renderMotoristFooter();
    exit;
}

$station = array_merge($station, stationOperatingState($station));

$benchmarks = fetchCitywideLowestPrices($pdo);

// Current offered fuels & prices
$stmtCurrent = $pdo->prepare(
    'SELECT
        ft.id AS fuel_type_id,
        ft.code AS fuel_code,
        ft.name AS fuel_name,
        COALESCE(sft.stock_status, gs.stock_status) AS stock_status,
        sft.updated_at AS stock_updated_at,
        fp.id AS price_id,
        fp.price,
        fp.previous_price,
        fp.price_change,
        fp.effective_at,
        fp.notes
     FROM station_fuel_types sft
     INNER JOIN gasoline_stations gs
        ON gs.id = sft.station_id
     INNER JOIN fuel_types ft
        ON ft.id = sft.fuel_type_id AND ft.is_active = 1
     LEFT JOIN fuel_prices fp
        ON fp.station_id = sft.station_id
       AND fp.fuel_type_id = sft.fuel_type_id
       AND fp.is_current = 1
     WHERE sft.station_id = :station_id
       AND sft.is_offered = 1
     ORDER BY ft.sort_order ASC, ft.id ASC'
);
$stmtCurrent->execute([':station_id' => $stationId]);
$currentFuels = $stmtCurrent->fetchAll();

$stationHasOutdated = false;
foreach ($currentFuels as &$cf) {
    $effectiveAt = $cf['effective_at'] !== null ? (string) $cf['effective_at'] : null;
    $isOutdated = ($effectiveAt !== null) && isPriceOutdated($effectiveAt);
    if ($isOutdated) {
        $stationHasOutdated = true;
    }
    $fid = (int) $cf['fuel_type_id'];
    $cityLowest = $benchmarks[$fid]['lowest_price'] ?? null;
    $cf['is_outdated'] = $isOutdated;
    $cf['age_label'] = $effectiveAt !== null ? formatPriceAge($effectiveAt) : 'No price posted';
    $cf['is_lowest'] = (
        $cf['price'] !== null
        && $cityLowest !== null
        && (string) $cf['stock_status'] !== 'out_of_stock'
        && abs((float) $cf['price'] - (float) $cityLowest) < 0.001
    );
}
unset($cf);

// Recent price history log from fuel_prices
$stmtHistory = $pdo->prepare(
    'SELECT
        fp.id,
        ft.code AS fuel_code,
        ft.name AS fuel_name,
        fp.price,
        fp.previous_price,
        fp.price_change,
        fp.effective_at,
        fp.is_current,
        fp.notes
     FROM fuel_prices fp
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
     WHERE fp.station_id = :station_id
     ORDER BY fp.effective_at DESC, fp.id DESC
     LIMIT 25'
);
$stmtHistory->execute([':station_id' => $stationId]);
$priceHistory = $stmtHistory->fetchAll();

// Anonymized discrepancy report summary for this station
$stmtReportSummary = $pdo->prepare(
    'SELECT
        COUNT(*) AS total_reports,
        SUM(CASE WHEN status IN (\'Submitted\', \'Under Review\', \'Contacted Station\') THEN 1 ELSE 0 END) AS open_reports,
        SUM(CASE WHEN status IN (\'Resolved\', \'Referred to DOE\') THEN 1 ELSE 0 END) AS verified_resolved
     FROM price_discrepancy_reports
     WHERE station_id = :station_id'
);
$stmtReportSummary->execute([':station_id' => $stationId]);
$reportSummary = $stmtReportSummary->fetch() ?: ['total_reports' => 0, 'open_reports' => 0, 'verified_resolved' => 0];

$opMeta = operatingStatusMeta((string) $station['operating_status']);
$overallStockMeta = stockStatusMeta((string) $station['stock_status']);

$hasBoardPhoto = false;
if (!empty($station['board_photo_path'])) {
    $cleanBoard = ltrim(str_replace(['\\', '..'], ['/', ''], (string) $station['board_photo_path']), '/');
    $boardFull = STORAGE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanBoard);
    $hasBoardPhoto = is_file($boardFull);
}

$lat = $station['latitude'] !== null ? (float) $station['latitude'] : null;
$lng = $station['longitude'] !== null ? (float) $station['longitude'] : null;
$hasCoords = ($lat !== null && $lng !== null);

$reportCtaHref = $motorist
    ? BASE_URL . '/motorist/report-submit.php?station_id=' . $stationId
    : BASE_URL . '/motorist/auth.php?next=' . rawurlencode('motorist/report-submit.php?station_id=' . $stationId);

renderMotoristHeader((string) $station['station_name'], 'prices', ['withLeaflet' => $hasCoords]);
?>

  <main class="container">
    <?php renderMotoristFlash(); ?>

    <div class="breadcrumb-bar">
      <a href="<?= e(BASE_URL) ?>/index.php">&larr; Back to Mati City Fuel Price Board</a>
    </div>

    <!-- Station Profile Header Card -->
    <section class="card station-detail-hero">
      <div class="station-detail-top">
        <div>
          <div class="station-brand-row">
            <span class="brand-chip"><?= e($station['brand']) ?></span>
            <span class="badge <?= e($opMeta['class']) ?>"><?= e($opMeta['label']) ?></span>
            <?php if ((string) $station['stock_status'] !== 'available'): ?>
              <span class="badge <?= e($overallStockMeta['class']) ?>">Overall: <?= e($overallStockMeta['label']) ?></span>
            <?php endif; ?>
            <?php if ($stationHasOutdated): ?>
              <span class="badge badge-outdated">Outdated Listing (<?= e((string) OUTDATED_DAYS_DEFAULT) ?>+ days)</span>
            <?php endif; ?>
          </div>
          <h1 class="detail-title"><?= e($station['station_name']) ?></h1>
          <p class="detail-address">
            Brgy. <?= e($station['barangay']) ?> &bull; <?= e($station['address']) ?>
          </p>
        </div>

        <div class="detail-cta-group">
          <?php if ($hasCoords): ?>
            <a
              href="https://www.google.com/maps/dir/?api=1&destination=<?= e(rawurlencode($lat . ',' . $lng)) ?>"
              target="_blank"
              rel="noopener noreferrer"
              class="btn btn-secondary"
            >
              Get Directions
            </a>
          <?php endif; ?>
          <a href="<?= e(BASE_URL) ?>/motorist/estimator.php?station_id=<?= e((string) $stationId) ?>" class="btn btn-secondary">
            Estimate Fuel Cost
          </a>
          <a href="<?= e($reportCtaHref) ?>" class="btn btn-primary">
            <?= $motorist ? 'Report Price Discrepancy' : 'Sign In to Report Discrepancy' ?>
          </a>
        </div>
      </div>

      <div class="detail-info-grid">
        <div class="detail-info-item">
          <span class="info-label">BPLO Permit Number</span>
          <span class="info-value"><?= e($station['permit_number']) ?></span>
        </div>
        <div class="detail-info-item">
          <span class="info-label">Daily Operating Hours</span>
          <span class="info-value"><?= e($station['operating_hours']) ?></span>
        </div>
        <div class="detail-info-item">
          <span class="info-label">Contact Number</span>
          <span class="info-value"><?= !empty($station['contact_number']) ? e($station['contact_number']) : 'Not listed' ?></span>
        </div>
        <div class="detail-info-item">
          <span class="info-label">Discrepancy Transparency</span>
          <span class="info-value">
            <?= e((string) ((int) $reportSummary['total_reports'])) ?> total report(s)
            (<?= e((string) ((int) $reportSummary['open_reports'])) ?> open,
            <?= e((string) ((int) $reportSummary['verified_resolved'])) ?> resolved / referred)
          </span>
        </div>
        <div class="detail-info-item detail-info-wide">
          <span class="info-label">GPS Coordinates</span>
          <?php if ($hasCoords): ?>
            <div class="gps-copy-row">
              <code id="gpsCoordsText"><?= e(number_format($lat, 7, '.', '')) ?>, <?= e(number_format($lng, 7, '.', '')) ?></code>
              <button type="button" id="copyGpsBtn" class="btn btn-secondary btn-sm">Copy GPS</button>
              <a
                href="https://www.google.com/maps/search/?api=1&query=<?= e(rawurlencode($lat . ',' . $lng)) ?>"
                target="_blank"
                rel="noopener noreferrer"
                class="btn btn-secondary btn-sm"
              >
                Open in Google Maps
              </a>
            </div>
          <?php else: ?>
            <span class="text-muted">Coordinates not yet pinned.</span>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <?php if ($stationHasOutdated): ?>
      <div class="alert alert-warning">
        <strong>Notice — Outdated Listing (<?= e((string) OUTDATED_DAYS_DEFAULT) ?>+ days):</strong>
        One or more fuel grades at this station have not been updated within the past <?= e((string) OUTDATED_DAYS_DEFAULT) ?> days.
        Verify the pump board price on site and file a discrepancy report if pump rates differ.
      </div>
    <?php endif; ?>

    <!-- Current Offered Fuels Table -->
    <section class="card">
      <div class="section-header-inline">
        <div>
          <h2 class="card-title">Current Offered Fuel Prices</h2>
          <p class="text-muted">Authoritative pump prices submitted by the station account.</p>
        </div>
      </div>

      <?php if (empty($currentFuels)): ?>
        <p class="text-muted">No active fuel grades are currently listed for this station.</p>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table">
            <thead>
              <tr>
                <th>Fuel Grade</th>
                <th>Current Price</th>
                <th>Previous Price</th>
                <th>Change</th>
                <th>Stock Status</th>
                <th>Effective Timestamp</th>
                <th>Notes</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($currentFuels as $cf): ?>
                <?php
                  $delta = formatPriceDelta($cf['price_change']);
                ?>
                <tr class="<?= $cf['is_lowest'] ? 'row-best-value' : '' ?>">
                  <td>
                    <strong><?= e($cf['fuel_code']) ?></strong>
                    <div class="text-muted"><?= e($cf['fuel_name']) ?></div>
                  </td>
                  <td>
                    <?php if ($cf['price'] !== null): ?>
                      <span class="table-price"><?= e(formatPeso($cf['price'])) ?>/L</span>
                    <?php else: ?>
                      <span class="text-muted">Not posted</span>
                    <?php endif; ?>
                  </td>
                  <td><?= e(formatPeso($cf['previous_price'])) ?></td>
                  <td>
                    <span class="price-delta <?= e($delta['class']) ?>"><?= e($delta['text']) ?></span>
                  </td>
                  <td>
                    <?php if ((string) $cf['stock_status'] === 'out_of_stock'): ?>
                      <span class="badge badge-danger">Out of Stock</span>
                    <?php elseif ((string) $cf['stock_status'] === 'low'): ?>
                      <span class="badge badge-warning">Low Stock</span>
                    <?php else: ?>
                      <span class="text-muted">—</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if ($cf['effective_at'] !== null): ?>
                      <div><?= e(date('M j, Y g:i A', strtotime((string) $cf['effective_at']))) ?></div>
                      <div class="text-muted">
                        <?= e($cf['age_label']) ?>
                        <?php if ($cf['is_outdated']): ?>
                          <span class="badge badge-outdated">Outdated (<?= e((string) OUTDATED_DAYS_DEFAULT) ?>+ days)</span>
                        <?php endif; ?>
                      </div>
                    <?php else: ?>
                      <span class="text-muted">—</span>
                    <?php endif; ?>
                  </td>
                  <td><?= !empty($cf['notes']) ? e($cf['notes']) : '<span class="text-muted">—</span>' ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

    <!-- Location Map & Optional Station Price Board Photo -->
    <div class="detail-two-col">
      <section class="card">
        <h2 class="card-title">Station Location Map</h2>
        <?php if ($hasCoords): ?>
          <div id="stationDetailMap" class="detail-mini-map"></div>
        <?php else: ?>
          <p class="text-muted">GPS coordinates are unavailable for this station.</p>
        <?php endif; ?>
      </section>

      <section class="card">
        <h2 class="card-title">Station Price Board Photo</h2>
        <?php if ($hasBoardPhoto): ?>
          <div class="board-photo-wrap">
            <img
              src="<?= e(BASE_URL) ?>/motorist/media.php?type=board&station_id=<?= e((string) $stationId) ?>"
              alt="Price board at <?= e($station['station_name']) ?>"
              class="board-photo-img"
            >
          </div>
          <p class="text-muted" style="margin-top:8px;">Latest verified price board photo uploaded by the station.</p>
        <?php else: ?>
          <div class="empty-photo-box">
            <p class="text-muted">No station price-board photo uploaded yet.</p>
          </div>
        <?php endif; ?>
      </section>
    </div>

    <!-- Recent Price History Log -->
    <section class="card">
      <h2 class="card-title">Recent Fuel Price History</h2>

      <?php if (empty($priceHistory)): ?>
        <p class="text-muted">No historical price entries recorded yet.</p>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table">
            <thead>
              <tr>
                <th>Effective Date</th>
                <th>Fuel Grade</th>
                <th>Price</th>
                <th>Previous</th>
                <th>Delta</th>
                <th>Status</th>
                <th>Notes</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($priceHistory as $hist): ?>
                <?php $hDelta = formatPriceDelta($hist['price_change']); ?>
                <tr>
                  <td><?= e(date('M j, Y g:i A', strtotime((string) $hist['effective_at']))) ?></td>
                  <td><strong><?= e($hist['fuel_code']) ?></strong> <span class="text-muted">(<?= e($hist['fuel_name']) ?>)</span></td>
                  <td><strong><?= e(formatPeso($hist['price'])) ?>/L</strong></td>
                  <td><?= e(formatPeso($hist['previous_price'])) ?></td>
                  <td><span class="price-delta <?= e($hDelta['class']) ?>"><?= e($hDelta['text']) ?></span></td>
                  <td>
                    <?php if ((int) $hist['is_current'] === 1): ?>
                      <span class="badge badge-success">Current</span>
                    <?php else: ?>
                      <span class="badge badge-neutral">Historical</span>
                    <?php endif; ?>
                  </td>
                  <td><?= !empty($hist['notes']) ? e($hist['notes']) : '<span class="text-muted">—</span>' ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  </main>

  <script>
  (function () {
    const copyBtn = document.getElementById('copyGpsBtn');
    const coordsEl = document.getElementById('gpsCoordsText');
    if (copyBtn && coordsEl) {
      copyBtn.addEventListener('click', async () => {
        const text = coordsEl.textContent.trim();
        try {
          if (navigator.clipboard && navigator.clipboard.writeText) {
            await navigator.clipboard.writeText(text);
          } else {
            const ta = document.createElement('textarea');
            ta.value = text;
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
          }
          const orig = copyBtn.textContent;
          copyBtn.textContent = 'Copied!';
          setTimeout(() => { copyBtn.textContent = orig; }, 1800);
        } catch (err) {
          copyBtn.textContent = 'Copy Failed';
        }
      });
    }

    <?php if ($hasCoords): ?>
    const mapEl = document.getElementById('stationDetailMap');
    if (typeof window.L !== 'undefined' && mapEl) {
      const lat = <?= json_encode($lat) ?>;
      const lng = <?= json_encode($lng) ?>;
      const map = L.map('stationDetailMap').setView([lat, lng], 15);
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors'
      }).addTo(map);

      const popupNode = document.createElement('div');
      const titleEl = document.createElement('strong');
      titleEl.textContent = <?= json_encode((string) $station['station_name']) ?>;
      popupNode.appendChild(titleEl);
      popupNode.appendChild(document.createElement('br'));
      popupNode.appendChild(document.createTextNode(<?= json_encode((string) $station['address']) ?>));

      L.marker([lat, lng]).addTo(map)
        .bindPopup(popupNode)
        .openPopup();
    } else if (mapEl) {
      mapEl.innerHTML = '<div class="map-offline-fallback">Map preview unavailable offline. Use the GPS coordinates above.</div>';
    }
    <?php endif; ?>
  })();
  </script>

<?php renderMotoristFooter($hasCoords); ?>