<?php
/**
 * Gasoline Station Portal — Fuel Price Management
 * Allows station managers to update pump prices, attach price-board photo evidence,
 * set effective dates, publish immediately (no BPLO approval gate), automatically
 * notify BPLO staff, and synchronize live rates with the Motorist Portal.
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 2) . '/includes/fuel_price_history.php';
require_once dirname(__DIR__, 2) . '/includes/upload_helper.php';
require_once __DIR__ . '/_layout.php';

use GasTrak\Patterns\Structural\PriceSubmissionFacade;

$station = requireStation();
$stationId = (int) $station['station_id'];
$accountId = (int) $station['account_id'];

$pdo = getDB();
ensureFuelPriceHistoryColumns($pdo);

// Securely stream the station's uploaded price-board photo (stored outside public/)
if (isset($_GET['board_photo'])) {
    $photoStmt = $pdo->prepare(
        'SELECT board_photo_path FROM gasoline_stations WHERE id = :station_id LIMIT 1'
    );
    $photoStmt->execute([':station_id' => $stationId]);
    $relPath = trim((string) ($photoStmt->fetchColumn() ?: ''));

    if ($relPath === '' || !str_starts_with($relPath, 'uploads/boards/')) {
        http_response_code(404);
        exit('Photo not found.');
    }

    $baseBoardsDir = realpath(STORAGE_PATH . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'boards');
    $targetFile = realpath(STORAGE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath));

    if (
        $baseBoardsDir === false
        || $targetFile === false
        || !str_starts_with($targetFile, $baseBoardsDir . DIRECTORY_SEPARATOR)
        || !is_file($targetFile)
    ) {
        http_response_code(404);
        exit('Photo not found.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($targetFile);
    $allowedServeMimes = ['image/jpeg', 'image/png', 'image/webp'];
    if ($mime === false || !in_array($mime, $allowedServeMimes, true)) {
        http_response_code(403);
        exit('Unsupported media type.');
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) filesize($targetFile));
    header('Cache-Control: private, max-age=300');
    readfile($targetFile);
    exit;
}

// Fetch station metadata
$stationStmt = $pdo->prepare(
    'SELECT id, station_name, brand, barangay, board_photo_path, operating_status, stock_status
     FROM gasoline_stations
     WHERE id = :station_id
     LIMIT 1'
);
$stationStmt->execute([':station_id' => $stationId]);
$stationMeta = $stationStmt->fetch();

if (!$stationMeta) {
    logoutPortalSession('station_user');
    redirect(BASE_URL . '/station/login.php');
}

// Fetch offered fuel types for this station (include description if schema has description columns)
$hasFtDesc = (bool) $pdo->query("SHOW COLUMNS FROM fuel_types LIKE 'description'")->fetch();
$hasSftDesc = (bool) $pdo->query("SHOW COLUMNS FROM station_fuel_types LIKE 'description'")->fetch();
$descExpr = ($hasSftDesc && $hasFtDesc)
    ? "COALESCE(NULLIF(sft.description, ''), ft.description) AS description"
    : ($hasFtDesc ? "ft.description AS description" : "NULL AS description");

$offeredStmt = $pdo->prepare(
    "SELECT
        ft.id AS fuel_type_id,
        ft.code,
        ft.name,
        {$descExpr},
        ft.sort_order,
        sft.stock_status
     FROM station_fuel_types sft
     INNER JOIN fuel_types ft ON ft.id = sft.fuel_type_id
     WHERE sft.station_id = :station_id
       AND sft.is_offered = 1
       AND ft.is_active = 1
     ORDER BY ft.sort_order ASC, ft.id ASC"
);
$offeredStmt->execute([':station_id' => $stationId]);
$offeredFuels = $offeredStmt->fetchAll();

// Fetch current active fuel prices (is_current = 1)
$currentStmt = $pdo->prepare(
    'SELECT fuel_type_id, price, previous_price, price_change, effective_at, notes
     FROM fuel_prices
     WHERE station_id = :station_id
       AND is_current = 1
     ORDER BY effective_at DESC, id DESC'
);
$currentStmt->execute([':station_id' => $stationId]);
$currentByFuel = [];
foreach ($currentStmt->fetchAll() as $row) {
    $fid = (int) $row['fuel_type_id'];
    if (!isset($currentByFuel[$fid])) {
        $currentByFuel[$fid] = $row;
    }
}

$offeredMap = [];
foreach ($offeredFuels as &$fuelRow) {
    $fid = (int) $fuelRow['fuel_type_id'];
    $cp = $currentByFuel[$fid] ?? null;
    $fuelRow['current_price'] = $cp['price'] ?? null;
    $fuelRow['previous_price'] = $cp['previous_price'] ?? null;
    $fuelRow['price_change'] = $cp['price_change'] ?? null;
    $fuelRow['effective_at'] = $cp['effective_at'] ?? null;
    $fuelRow['notes'] = $cp['notes'] ?? null;
    $offeredMap[$fid] = $fuelRow;
}
unset($fuelRow);

$errors = [];
$submittedPrices = [];
$effectiveInput = date('Y-m-d\TH:i');
$notesInput = '';

if (isPost()) {
    $token = $_POST['csrf_token'] ?? null;
    $effectiveInput = trim((string) ($_POST['effective_at'] ?? ''));
    $notesInput = trim((string) ($_POST['notes'] ?? ''));
    $rawPrices = is_array($_POST['prices'] ?? null) ? $_POST['prices'] : [];

    if (!verifyCsrfToken($token)) {
        $errors[] = 'Your security token expired. Please refresh and try again.';
    }

    if (empty($offeredMap)) {
        $errors[] = 'No offered fuel types are enabled for your station yet. Enable at least one fuel grade first.';
    }

    // Validate effective date/time
    $effectiveAtSql = null;
    if ($effectiveInput === '') {
        $effectiveAtSql = date('Y-m-d H:i:s');
        $effectiveInput = date('Y-m-d\TH:i');
    } else {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $effectiveInput)
            ?: DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $effectiveInput);
        if ($dt === false) {
            try {
                $dt = new DateTimeImmutable($effectiveInput);
            } catch (Throwable) {
                $dt = false;
            }
        }
        if ($dt === false) {
            $errors[] = 'Please provide a valid effective date and time.';
        } else {
            $effectiveAtSql = $dt->format('Y-m-d H:i:s');
        }
    }

    // Validate submitted fuel prices
    $pricesToPublish = [];
    foreach ($rawPrices as $fuelIdRaw => $priceRaw) {
        $fid = (int) $fuelIdRaw;
        $valStr = trim((string) $priceRaw);
        $submittedPrices[$fid] = $valStr;

        if ($valStr === '') {
            continue;
        }

        if (!isset($offeredMap[$fid])) {
            $errors[] = 'One of the selected fuel types is not offered by this station.';
            continue;
        }

        if (!is_numeric($valStr)) {
            $errors[] = sprintf('%s price must be a valid number.', (string) $offeredMap[$fid]['name']);
            continue;
        }

        $numericPrice = round((float) $valStr, 2);
        if ($numericPrice <= 0.0 || $numericPrice > 999.99) {
            $errors[] = sprintf('%s price must be between PHP 0.01 and PHP 999.99.', (string) $offeredMap[$fid]['name']);
            continue;
        }

        $pricesToPublish[$fid] = $numericPrice;
    }

    if (empty($errors) && empty($pricesToPublish)) {
        $errors[] = 'Enter at least one new fuel price to publish.';
    }

    // Validate & store optional price-board photo evidence
    $uploadedPhotoPath = null;
    if (
        empty($errors)
        && isset($_FILES['board_photo'])
        && is_array($_FILES['board_photo'])
        && ($_FILES['board_photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
    ) {
        $uploadResult = handleSecureUpload(
            $_FILES['board_photo'],
            'uploads/boards',
            ['image/jpeg', 'image/png', 'image/webp'],
            5242880
        );
        if (empty($uploadResult['success'])) {
            $errors[] = 'Price board photo error: ' . (string) ($uploadResult['error'] ?? 'Upload failed.');
        } else {
            $uploadedPhotoPath = (string) $uploadResult['relative_path'];
        }
    }

    if (empty($errors) && $effectiveAtSql !== null) {
        $facade = new PriceSubmissionFacade($pdo);
        $publishedResults = [];

        try {
            $pdo->beginTransaction();

            foreach ($pricesToPublish as $fid => $newPrice) {
                $result = $facade->publishPrice(
                    $stationId,
                    $accountId,
                    $fid,
                    $newPrice,
                    $effectiveAtSql,
                    $uploadedPhotoPath,
                    $notesInput !== '' ? $notesInput : null
                );

                if (empty($result['success'])) {
                    throw new RuntimeException((string) ($result['error'] ?? 'Failed to publish price.'));
                }

                $publishedResults[] = $result;
            }

            // Build concise summary of published prices for confirmation & BPLO alert
            $summaryParts = [];
            foreach ($publishedResults as $res) {
                $deltaStr = '';
                if ($res['price_change'] !== null && abs((float) $res['price_change']) > 0.001) {
                    $deltaStr = sprintf(' (%+.2f)', (float) $res['price_change']);
                }
                $summaryParts[] = sprintf('%s: PHP %.2f/L%s', $res['fuel_code'], (float) $res['price'], $deltaStr);
            }
            $summaryLine = implode(', ', $summaryParts);
            $effectiveDisplay = date('M j, Y g:i A', strtotime($effectiveAtSql));
            $photoNote = $uploadedPhotoPath !== null ? ' Price board photo evidence attached.' : '';

            // 1) Station confirmation notification (shown in Dashboard & Inbox)
            $stationNotifStmt = $pdo->prepare(
                'INSERT INTO notifications
                    (recipient_type, recipient_id, notification_type, title, message, related_report_id, is_read, email_sent)
                 VALUES
                    (\'station\', :station_id, \'system\', :title, :message, NULL, 0, 0)'
            );
            $stationNotifStmt->execute([
                ':station_id' => $stationId,
                ':title'      => 'Fuel Prices Published Live',
                ':message'    => sprintf(
                    'Your updated prices (%s) are now live on the Mati City Motorist Board as of %s.%s',
                    $summaryLine,
                    $effectiveDisplay,
                    $photoNote
                ),
            ]);

            // 2) Automatically notify all active BPLO staff (no approval gate required)
            $bploIdsStmt = $pdo->query('SELECT id FROM bplo_users WHERE is_active = 1');
            $bploUserIds = array_map('intval', $bploIdsStmt->fetchAll(PDO::FETCH_COLUMN));

            if (!empty($bploUserIds)) {
                $bploNotifStmt = $pdo->prepare(
                    'INSERT INTO notifications
                        (recipient_type, recipient_id, notification_type, title, message, related_report_id, is_read, email_sent)
                     VALUES
                        (\'bplo\', :bplo_id, \'system\', :title, :message, NULL, 0, 0)'
                );
                $bploTitle = sprintf('Price Update Published — %s', (string) $stationMeta['station_name']);
                $bploMessage = sprintf(
                    '%s (Brgy. %s) published updated pump prices: %s. Effective: %s.%s',
                    (string) $stationMeta['station_name'],
                    (string) $stationMeta['barangay'],
                    $summaryLine,
                    $effectiveDisplay,
                    $photoNote
                );

                foreach ($bploUserIds as $bploUserId) {
                    $bploNotifStmt->execute([
                        ':bplo_id' => $bploUserId,
                        ':title'   => substr($bploTitle, 0, 180),
                        ':message' => $bploMessage,
                    ]);
                }
            }

            $pdo->commit();

            setFlash(
                'success',
                sprintf(
                    'Published %d fuel price update(s) immediately (%s). BPLO has been notified and rates are synchronized with the Motorist Portal.',
                    count($publishedResults),
                    $summaryLine
                )
            );
            redirect(BASE_URL . '/station/prices.php');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            // Clean up uploaded file if DB transaction rolled back
            if ($uploadedPhotoPath !== null) {
                $orphanPath = STORAGE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $uploadedPhotoPath);
                if (is_file($orphanPath)) {
                    @unlink($orphanPath);
                }
            }

            $errors[] = $e->getMessage();
        }
    }
}

$flash = getFlash();
$unreadCount = stationUnreadCount($pdo, $stationId);

// Latest effective timestamp across station's fuel_prices
$lastEffStmt = $pdo->prepare('SELECT MAX(effective_at) FROM fuel_prices WHERE station_id = :station_id');
$lastEffStmt->execute([':station_id' => $stationId]);
$lastEffectiveRaw = $lastEffStmt->fetchColumn() ?: null;

$stockBadgeMap = [
    'available'    => ['label' => 'Available',    'class' => 'badge-success'],
    'low'          => ['label' => 'Low Stock',    'class' => 'badge-warning'],
    'out_of_stock' => ['label' => 'Out of Stock', 'class' => 'badge-danger'],
];

renderStationShellStart($station, 'Fuel Price Management', 'prices', 'OPERATIONS', $unreadCount);
?>

<div class="page-header">
  <div class="page-eyebrow">STATION / FUEL PRICE MANAGEMENT</div>
  <h1 class="page-title">Fuel Price Management</h1>
  <p class="page-subtitle">
    <?= e($stationMeta['station_name']) ?> &middot; Publish live pump rates, attach board evidence, and sync with the Motorist &amp; BPLO portals.
  </p>
</div>

<?php if ($flash !== null): ?>
  <div class="alert alert-<?= e($flash['type'] === 'danger' ? 'danger' : ($flash['type'] === 'warning' ? 'warning' : 'success')) ?>">
    <?= e($flash['message']) ?>
  </div>
<?php endif; ?>

<?php if (!empty($errors)): ?>
  <div class="alert alert-danger">
    <strong>Unable to publish prices:</strong>
    <ul style="margin: 6px 0 0; padding-left: 18px;">
      <?php foreach ($errors as $err): ?>
        <li><?= e($err) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<div class="prices-layout-grid">
  <!-- Main Price Update Form -->
  <section class="dash-card" aria-labelledby="update-prices-heading">
    <div class="dash-card-header">
      <h2 class="dash-card-title" id="update-prices-heading">Update &amp; Publish Pump Prices</h2>
      <div style="display: flex; align-items: center; gap: 10px;">
        <a class="dash-card-link" href="<?= e(BASE_URL) ?>/station/fuel-types.php">Manage Fuel Types &rarr;</a>
        <?php if (!empty($offeredFuels)): ?>
          <button type="button" class="btn btn-secondary btn-xs" id="fillCurrentPricesBtn">
            Prefill Current Rates
          </button>
        <?php endif; ?>
      </div>
    </div>

    <?php if (empty($offeredFuels)): ?>
      <div class="empty-state">
        You have not enabled any fuel grades yet.
        <div style="margin-top: 10px;">
          <a class="btn btn-primary btn-xs" href="<?= e(BASE_URL) ?>/station/fuel-types.php">Enable Fuel Types</a>
        </div>
      </div>
    <?php else: ?>
      <form method="post" action="" enctype="multipart/form-data" id="publishPricesForm">
        <?= csrfField() ?>

        <div class="activity-table-wrap" style="margin-bottom: 16px;">
          <table class="table price-entry-table">
            <thead>
              <tr>
                <th>Fuel Type</th>
                <th>Current Price</th>
                <th>New Price (PHP / L)</th>
                <th>Change</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($offeredFuels as $fuel): ?>
                <?php
                  $fid = (int) $fuel['fuel_type_id'];
                  $currentVal = $fuel['current_price'] !== null ? number_format((float) $fuel['current_price'], 2, '.', '') : '';
                  $inputVal = $submittedPrices[$fid] ?? '';
                  $sBadge = $stockBadgeMap[$fuel['stock_status']] ?? ['label' => 'Available', 'class' => 'badge-success'];
                ?>
                <tr>
                  <td>
                    <div class="activity-action-title"><?= e($fuel['name']) ?></div>
                    <?php if (!empty($fuel['description'])): ?>
                      <div class="fuel-desc-text"><?= e($fuel['description']) ?></div>
                    <?php endif; ?>
                    <div style="display: flex; align-items: center; gap: 6px; margin-top: 4px;">
                      <span class="fuel-code"><?= e($fuel['code']) ?></span>
                      <span class="badge <?= e($sBadge['class']) ?>"><?= e($sBadge['label']) ?></span>
                    </div>
                  </td>
                  <td>
                    <?php if ($fuel['current_price'] !== null): ?>
                      <strong><?= e(formatPeso($fuel['current_price'])) ?>/L</strong>
                      <?php if (!empty($fuel['effective_at'])): ?>
                        <div class="text-muted" style="font-size: 0.76rem;">
                          <?= e(date('M j, g:i A', strtotime((string) $fuel['effective_at']))) ?>
                        </div>
                      <?php endif; ?>
                    <?php else: ?>
                      <span class="text-muted">Not yet posted</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div class="price-input-wrap">
                      <span class="price-currency-prefix">&#8369;</span>
                      <input
                        type="number"
                        step="0.01"
                        min="0.01"
                        max="999.99"
                        name="prices[<?= e((string) $fid) ?>]"
                        value="<?= e($inputVal) ?>"
                        placeholder="<?= e($currentVal !== '' ? $currentVal : '0.00') ?>"
                        class="form-control price-input js-price-input"
                        data-fuel-id="<?= e((string) $fid) ?>"
                        data-current-price="<?= e($currentVal) ?>"
                        aria-label="New price for <?= e($fuel['name']) ?>"
                      >
                    </div>
                  </td>
                  <td>
                    <span class="delta-preview text-muted" id="delta-<?= e((string) $fid) ?>">&mdash;</span>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <div class="form-grid-2">
          <div class="form-group">
            <label class="form-label" for="effective_at">Effective Date &amp; Time</label>
            <input
              class="form-control"
              type="datetime-local"
              id="effective_at"
              name="effective_at"
              value="<?= e($effectiveInput) ?>"
              required
            >
            <span class="text-muted" style="font-size: 0.78rem;">Applies immediately upon submission.</span>
          </div>

          <div class="form-group">
            <label class="form-label" for="notes">Adjustment Notes (Optional)</label>
            <input
              class="form-control"
              type="text"
              id="notes"
              name="notes"
              maxlength="255"
              value="<?= e($notesInput) ?>"
              placeholder="e.g., Weekly DOE pump price adjustment"
            >
          </div>
        </div>

        <div class="form-group">
          <label class="form-label" for="board_photo">Price Board Photo Evidence (Optional)</label>
          <input
            class="form-control"
            type="file"
            id="board_photo"
            name="board_photo"
            accept="image/jpeg,image/png,image/webp"
          >
          <span class="text-muted" style="font-size: 0.78rem;">
            Accepted formats: JPG, PNG, or WebP (max 5 MB). Stored securely as compliance evidence.
          </span>
          <div class="board-photo-preview" id="newPhotoPreviewWrap" style="display: none;">
            <img id="newPhotoPreviewImg" src="" alt="Selected price board preview">
            <div class="board-photo-caption">Selected price board photo ready for upload</div>
          </div>
        </div>

        <div class="action-row" style="margin-bottom: 0; margin-top: 16px;">
          <button type="submit" class="btn btn-primary">Publish Prices Immediately</button>
          <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/station/index.php">Back to Dashboard</a>
        </div>
      </form>
    <?php endif; ?>
  </section>

  <!-- Right Column: Publication Sync & Current Board Photo Evidence -->
  <div>
    <section class="dash-card" aria-labelledby="sync-status-heading">
      <div class="dash-card-header">
        <h2 class="dash-card-title" id="sync-status-heading">Live Publication &amp; Portal Sync</h2>
        <span class="badge badge-success">Instant</span>
      </div>

      <ul class="sync-checklist">
        <li>
          <span class="sync-check-dot">&#10003;</span>
          <div>
            <strong>Immediate Publication:</strong> New rates take effect right away with no manual BPLO approval hold.
          </div>
        </li>
        <li>
          <span class="sync-check-dot">&#10003;</span>
          <div>
            <strong>Automatic BPLO Notification:</strong> BPLO staff are automatically alerted in their portal when prices update.
          </div>
        </li>
        <li>
          <span class="sync-check-dot">&#10003;</span>
          <div>
            <strong>Motorist Portal Sync:</strong> Active rates (<code>is_current = 1</code>) and station status synchronize immediately with the public price board.
          </div>
        </li>
      </ul>

      <div style="margin-top: 14px; padding-top: 12px; border-top: 1px solid var(--border-color); font-size: 0.82rem;">
        <div class="text-muted">
          Last synced update:
          <strong><?= e($lastEffectiveRaw ? date('M j, Y · g:i A', strtotime((string) $lastEffectiveRaw)) : 'Not yet published') ?></strong>
        </div>
        <div style="margin-top: 8px; display: flex; gap: 12px; flex-wrap: wrap;">
          <a href="<?= e(BASE_URL) ?>/index.php" target="_blank" rel="noopener">View Public Price Board &rarr;</a>
          <a href="<?= e(BASE_URL) ?>/motorist/station-details.php?id=<?= e((string) $stationId) ?>" target="_blank" rel="noopener">Motorist Station Page &rarr;</a>
        </div>
      </div>
    </section>

    <section class="dash-card" aria-labelledby="board-evidence-heading">
      <div class="dash-card-header">
        <h2 class="dash-card-title" id="board-evidence-heading">Current Price Board Evidence</h2>
      </div>

      <?php if (!empty($stationMeta['board_photo_path'])): ?>
        <div class="board-photo-preview" style="margin-top: 0;">
          <img
            src="<?= e(BASE_URL) ?>/station/prices.php?board_photo=1&amp;t=<?= e((string) time()) ?>"
            alt="Latest uploaded price board photo for <?= e($stationMeta['station_name']) ?>"
          >
          <div class="board-photo-caption">
            Latest price-board photo on file for <?= e($stationMeta['station_name']) ?>. Upload a new image to replace it.
          </div>
        </div>
      <?php else: ?>
        <div class="empty-state">
          No price-board photo uploaded yet. Attach a clear photo of your station price board when updating rates.
        </div>
      <?php endif; ?>
    </section>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const inputs = document.querySelectorAll('.js-price-input');
  const prefillBtn = document.getElementById('fillCurrentPricesBtn');
  const photoInput = document.getElementById('board_photo');
  const photoPreviewWrap = document.getElementById('newPhotoPreviewWrap');
  const photoPreviewImg = document.getElementById('newPhotoPreviewImg');

  function updateDelta(input) {
    const fid = input.getAttribute('data-fuel-id');
    const currentRaw = input.getAttribute('data-current-price');
    const deltaEl = document.getElementById('delta-' + fid);
    if (!deltaEl) return;

    const val = parseFloat(input.value);
    if (input.value.trim() === '' || Number.isNaN(val)) {
      deltaEl.className = 'delta-preview text-muted';
      deltaEl.textContent = '—';
      return;
    }

    if (!currentRaw) {
      deltaEl.className = 'delta-preview badge badge-info';
      deltaEl.textContent = 'Initial price';
      return;
    }

    const current = parseFloat(currentRaw);
    const diff = val - current;
    if (Math.abs(diff) < 0.005) {
      deltaEl.className = 'delta-preview text-muted';
      deltaEl.textContent = 'No change (confirm)';
    } else if (diff > 0) {
      deltaEl.className = 'delta-preview price-delta-up';
      deltaEl.textContent = '▲ +₱' + diff.toFixed(2);
    } else {
      deltaEl.className = 'delta-preview price-delta-down';
      deltaEl.textContent = '▼ -₱' + Math.abs(diff).toFixed(2);
    }
  }

  inputs.forEach((input) => {
    input.addEventListener('input', () => updateDelta(input));
    updateDelta(input);
  });

  if (prefillBtn) {
    prefillBtn.addEventListener('click', () => {
      inputs.forEach((input) => {
        const currentRaw = input.getAttribute('data-current-price');
        if (currentRaw && input.value.trim() === '') {
          input.value = currentRaw;
          updateDelta(input);
        }
      });
    });
  }

  if (photoInput && photoPreviewWrap && photoPreviewImg) {
    photoInput.addEventListener('change', () => {
      const file = photoInput.files && photoInput.files[0];
      if (!file) {
        photoPreviewWrap.style.display = 'none';
        photoPreviewImg.src = '';
        return;
      }
      const reader = new FileReader();
      reader.onload = (e) => {
        photoPreviewImg.src = String(e.target && e.target.result ? e.target.result : '');
        photoPreviewWrap.style.display = 'block';
      };
      reader.readAsDataURL(file);
    });
  }
});
</script>

<?php
renderStationShellEnd();
