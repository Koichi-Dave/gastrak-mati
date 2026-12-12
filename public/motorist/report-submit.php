<?php
/**
 * Motorist Portal — Submit Price Discrepancy Report
 * Protected by requireMotorist(), handles evidence upload via handleSecureUpload(),
 * generates RPT-YYYY-XXXX reference code, inserts report, notifies target station
 * anonymously via StationAlertObserver / notifyStationDiscrepancy(), and logs activity.
 * Scope: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/upload_helper.php';
require_once dirname(__DIR__, 2) . '/includes/notifications.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 2) . '/includes/discrepancy_status.php';
require_once __DIR__ . '/_helpers.php';

use GasTrak\Patterns\Behavioral\DiscrepancyAuditObserver;
use GasTrak\Patterns\Behavioral\DiscrepancySubject;
use GasTrak\Patterns\Behavioral\StationAlertObserver;

$motorist = requireMotorist();
$pdo = getDB();
ensureDiscrepancySchema($pdo);

// Load active stations and active fuel types
$stations = $pdo->query(
    'SELECT id, station_name, brand, barangay, operating_status
     FROM gasoline_stations
     WHERE is_active = 1
     ORDER BY station_name ASC'
)->fetchAll();

$fuelTypes = fetchActiveFuelTypes($pdo);

// Load current posted prices keyed by station_id -> fuel_type_id
$priceRows = $pdo->query(
    'SELECT
        fp.station_id,
        fp.fuel_type_id,
        ft.code AS fuel_code,
        ft.name AS fuel_name,
        fp.price,
        fp.effective_at,
        COALESCE(sft.stock_status, gs.stock_status) AS stock_status
     FROM fuel_prices fp
     INNER JOIN gasoline_stations gs
        ON gs.id = fp.station_id AND gs.is_active = 1
     INNER JOIN fuel_types ft
        ON ft.id = fp.fuel_type_id AND ft.is_active = 1
     LEFT JOIN station_fuel_types sft
        ON sft.station_id = gs.id AND sft.fuel_type_id = ft.id
     WHERE fp.is_current = 1
       AND (sft.is_offered IS NULL OR sft.is_offered = 1)'
)->fetchAll();

$priceLookup = [];
foreach ($priceRows as $pr) {
    $sid = (int) $pr['station_id'];
    $fid = (int) $pr['fuel_type_id'];
    $priceLookup[$sid][$fid] = [
        'fuel_code'    => (string) $pr['fuel_code'],
        'fuel_name'    => (string) $pr['fuel_name'],
        'price'        => (float) $pr['price'],
        'effective_at' => date('M j, Y g:i A', strtotime((string) $pr['effective_at'])),
        'is_outdated'  => isPriceOutdated((string) $pr['effective_at']),
        'stock_status' => (string) $pr['stock_status'],
    ];
}

// Form state defaults (support ?station_id=&fuel_type_id=)
$selectedStationId = 0;
if (isset($_POST['station_id']) && ctype_digit((string) $_POST['station_id'])) {
    $selectedStationId = (int) $_POST['station_id'];
} elseif (isset($_GET['station_id']) && ctype_digit((string) $_GET['station_id'])) {
    $selectedStationId = (int) $_GET['station_id'];
} elseif (!empty($stations)) {
    $selectedStationId = (int) $stations[0]['id'];
}

$selectedFuelId = 0;
if (isset($_POST['fuel_type_id']) && ctype_digit((string) $_POST['fuel_type_id'])) {
    $selectedFuelId = (int) $_POST['fuel_type_id'];
} elseif (isset($_GET['fuel_type_id']) && ctype_digit((string) $_GET['fuel_type_id'])) {
    $selectedFuelId = (int) $_GET['fuel_type_id'];
} elseif (!empty($fuelTypes)) {
    $selectedFuelId = (int) $fuelTypes[0]['id'];
}

$reportedPriceInput = trim((string) ($_POST['reported_price'] ?? ''));
$descriptionInput = trim((string) ($_POST['description'] ?? ''));
$errors = [];

/**
 * Generate a unique reference code matching RPT-YYYY-XXXX.
 */
function generateReportReferenceCode(PDO $pdo): string
{
    $year = date('Y');
    $prefix = 'RPT-' . $year . '-';

    $stmt = $pdo->prepare(
        'SELECT reference_code
         FROM price_discrepancy_reports
         WHERE reference_code LIKE :prefix
         ORDER BY id DESC
         LIMIT 1'
    );
    $stmt->execute([':prefix' => $prefix . '%']);
    $lastCode = $stmt->fetchColumn();

    $nextSeq = 1;
    if (is_string($lastCode) && preg_match('/^RPT-\d{4}-(\d+)$/', $lastCode, $m) === 1) {
        $nextSeq = ((int) $m[1]) + 1;
    }

    $checkStmt = $pdo->prepare('SELECT 1 FROM price_discrepancy_reports WHERE reference_code = :code LIMIT 1');
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $candidate = sprintf('%s%04d', $prefix, $nextSeq + $attempt);
        $checkStmt->execute([':code' => $candidate]);
        if (!$checkStmt->fetchColumn()) {
            return $candidate;
        }
    }

    return $prefix . strtoupper(bin2hex(random_bytes(3)));
}

if (isPost()) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your security token expired or is invalid. Please try again.';
    } else {
        // Verify active station
        $stStmt = $pdo->prepare('SELECT id, station_name FROM gasoline_stations WHERE id = :id AND is_active = 1 LIMIT 1');
        $stStmt->execute([':id' => $selectedStationId]);
        $stationRow = $stStmt->fetch();
        if (!$stationRow) {
            $errors[] = 'Please select a valid active gasoline station.';
        }

        // Verify active fuel type
        $ftStmt = $pdo->prepare('SELECT id, code, name FROM fuel_types WHERE id = :id AND is_active = 1 LIMIT 1');
        $ftStmt->execute([':id' => $selectedFuelId]);
        $fuelRow = $ftStmt->fetch();
        if (!$fuelRow) {
            $errors[] = 'Please select a valid fuel grade.';
        }

        // Validate reported pump price
        if ($reportedPriceInput === '' || !is_numeric($reportedPriceInput)) {
            $errors[] = 'Please enter the observed pump price in PHP.';
        } else {
            $reportedPrice = round((float) $reportedPriceInput, 2);
            if ($reportedPrice <= 0 || $reportedPrice > 999.99) {
                $errors[] = 'Observed pump price must be between ₱0.01 and ₱999.99.';
            }
        }

        // Validate description
        if (mb_strlen($descriptionInput) < 10 || mb_strlen($descriptionInput) > 2000) {
            $errors[] = 'Please describe what you observed on the pump/signage (10 to 2,000 characters).';
        }

        // Authoritative posted price from fuel_prices (never trust client-submitted posted price)
        $authoritativePrice = null;
        if ($stationRow && $fuelRow) {
            $fpStmt = $pdo->prepare(
                'SELECT price
                 FROM fuel_prices
                 WHERE station_id = :station_id
                   AND fuel_type_id = :fuel_type_id
                   AND is_current = 1
                 ORDER BY effective_at DESC, id DESC
                 LIMIT 1'
            );
            $fpStmt->execute([
                ':station_id'   => $selectedStationId,
                ':fuel_type_id' => $selectedFuelId,
            ]);
            $fpVal = $fpStmt->fetchColumn();
            if ($fpVal === false) {
                $errors[] = 'The selected station does not have an active posted price for that fuel grade.';
            } else {
                $authoritativePrice = round((float) $fpVal, 2);
            }
        }

        // Optional evidence image upload via handleSecureUpload()
        $evidenceRelativePath = null;
        $evidenceUpload = $_FILES['photo_proof'] ?? $_FILES['evidence'] ?? null;
        if (empty($errors) && is_array($evidenceUpload) && (int) ($evidenceUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $uploadResult = handleSecureUpload(
                $evidenceUpload,
                'uploads/evidence',
                ['image/jpeg', 'image/png', 'image/webp'],
                5242880
            );
            if (empty($uploadResult['success'])) {
                $errors[] = (string) ($uploadResult['error'] ?? 'Unable to upload photo proof.');
            } else {
                $evidenceRelativePath = (string) $uploadResult['relative_path'];
            }
        }

        if (empty($errors) && $authoritativePrice !== null && isset($reportedPrice) && $stationRow && $fuelRow) {
            $referenceCode = generateReportReferenceCode($pdo);

            $pdo->beginTransaction();
            try {
                $insertStmt = $pdo->prepare(
                    'INSERT INTO price_discrepancy_reports
                        (reference_code, motorist_id, station_id, fuel_type_id,
                         reported_price, posted_price, description, evidence_path, status)
                     VALUES
                        (:reference_code, :motorist_id, :station_id, :fuel_type_id,
                         :reported_price, :posted_price, :description, :evidence_path, :status)'
                );
                $insertStmt->execute([
                    ':reference_code' => $referenceCode,
                    ':motorist_id'    => (int) $motorist['id'],
                    ':station_id'     => $selectedStationId,
                    ':fuel_type_id'   => $selectedFuelId,
                    ':reported_price' => $reportedPrice,
                    ':posted_price'   => $authoritativePrice,
                    ':description'    => $descriptionInput,
                    ':evidence_path'  => $evidenceRelativePath,
                    ':status'         => DISCREPANCY_STATUS_SUBMITTED,
                ]);
                $reportId = (int) $pdo->lastInsertId();

                // Dispatch anonymous station alert + audit log via Behavioral Observer pattern
                $subject = new DiscrepancySubject();
                $subject->attach(new StationAlertObserver($pdo));
                $subject->attach(new DiscrepancyAuditObserver($pdo));
                $subject->notify('discrepancy_submitted', [
                    'report_id'      => $reportId,
                    'reference_code' => $referenceCode,
                    'station_id'     => $selectedStationId,
                    'fuel_name'      => (string) $fuelRow['name'],
                    'reported_price' => $reportedPrice,
                    'posted_price'   => $authoritativePrice,
                    'actor_type'     => 'motorist',
                    'actor_id'       => (int) $motorist['id'],
                    'motorist_id'    => (int) $motorist['id'],
                ]);

                $pdo->commit();

                setFlash(
                    'success',
                    sprintf(
                        'Discrepancy report %s submitted! The station has been notified anonymously and BPLO will review your submission.',
                        $referenceCode
                    )
                );
                redirect(BASE_URL . '/motorist/my-reports.php');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Failed to submit discrepancy report. Please try again.';
            }
        }
    }
}

renderMotoristHeader('Report Price Discrepancy', 'report');
?>
  <main class="container">
    <?php renderMotoristFlash(); ?>

    <div class="breadcrumb-bar">
      <a href="<?= e(BASE_URL) ?>/index.php">&larr; Back to Fuel Price Board</a>
    </div>

    <div class="report-layout">
      <section class="card">
        <h1 class="card-title">Report a Pump Price Discrepancy</h1>
        <p class="text-muted">
          Spot a difference between the station's physical pump/signage and the posted rate on <?= e(APP_NAME) ?>?
          Submit a report for BPLO verification.
        </p>

        <?php if (!empty($errors)): ?>
          <div class="alert alert-danger" role="alert">
            <ul class="error-list">
              <?php foreach ($errors as $err): ?>
                <li><?= e($err) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>

        <form method="POST" action="<?= e(BASE_URL) ?>/motorist/report-submit.php" enctype="multipart/form-data" id="reportSubmitForm">
          <?= csrfField() ?>

          <div class="form-row-two">
            <div class="form-group">
              <label for="stationSelect" class="form-label">Gasoline Station *</label>
              <select id="stationSelect" name="station_id" class="form-control" required>
                <?php foreach ($stations as $st): ?>
                  <option value="<?= e((string) $st['id']) ?>" <?= $selectedStationId === (int) $st['id'] ? 'selected' : '' ?>>
                    <?= e($st['station_name']) ?> (Brgy. <?= e($st['barangay']) ?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="form-group">
              <label for="fuelSelect" class="form-label">Fuel Grade *</label>
              <select id="fuelSelect" name="fuel_type_id" class="form-control" required>
                <?php foreach ($fuelTypes as $ft): ?>
                  <option value="<?= e((string) $ft['id']) ?>" <?= $selectedFuelId === (int) $ft['id'] ? 'selected' : '' ?>>
                    <?= e($ft['code']) ?> — <?= e($ft['name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <!-- Dynamic Current Posted Price Box -->
          <div id="postedPriceBanner" class="posted-price-box" aria-live="polite">
            <div>
              <span class="posted-price-label">Current Posted Online Price</span>
              <strong id="postedPriceValue" class="posted-price-amount">—</strong>
            </div>
            <div id="postedPriceMeta" class="text-muted">Select a station and fuel grade to load the posted rate.</div>
          </div>

          <div class="form-row-two">
            <div class="form-group">
              <label for="reportedPrice" class="form-label">Observed Pump Price (₱ per Liter) *</label>
              <div class="report-input-frame">
                <input
                  type="number"
                  id="reportedPrice"
                  name="reported_price"
                  class="form-control report-input-native"
                  step="0.01"
                  min="1"
                  max="999.99"
                  placeholder="e.g. 64.50"
                  value="<?= e($reportedPriceInput) ?>"
                  required
                >
              </div>
              <small id="priceDiffHint" class="text-muted"></small>
            </div>

            <div class="form-group">
              <label for="photoProof" class="form-label">Photo Proof (Optional)</label>
              <label for="photoProof" class="gt-file-picker" role="button" tabindex="0" aria-label="Choose a photo proof file">
                <input
                  type="file"
                  id="photoProof"
                  name="photo_proof"
                  accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                  hidden
                >
                <span class="gt-file-btn">Choose File</span>
                <span id="photoProofName" class="gt-file-name" aria-live="polite">No file chosen</span>
              </label>
              <small class="text-muted">JPG, PNG, or WebP (max 5 MB). A photo of the pump meter or station signage helps BPLO verify faster.</small>
            </div>
          </div>

          <div class="form-group">
            <label for="description" class="form-label">Observation Details *</label>
            <textarea
              id="description"
              name="description"
              class="form-control"
              rows="4"
              minlength="10"
              maxlength="2000"
              placeholder="Indicate the pump/lane number, date/time observed, and what the pump display or price board showed..."
              required
            ><?= e($descriptionInput) ?></textarea>
          </div>

          <div class="form-submit-bar">
            <button type="submit" class="btn btn-primary" id="submitReportBtn">Submit Discrepancy Report</button>
            <a href="<?= e(BASE_URL) ?>/motorist/my-reports.php" class="btn btn-secondary">View My Reports</a>
          </div>
        </form>
      </section>

      <aside class="card report-sidebar-card">
        <h2 class="card-title">How Reporting Works</h2>
        <ol class="howto-list">
          <li><strong>Select Station &amp; Fuel:</strong> We automatically compare your observed pump price against the station's current posted rate.</li>
          <li><strong>Anonymous Station Alert:</strong> The station receives a price mismatch alert with <em>zero</em> motorist personal details.</li>
          <li><strong>BPLO Verification:</strong> Mati City BPLO inspectors review your report, request station clarification if needed, and update your report status.</li>
        </ol>
        <div class="auth-privacy-note">
          Filing as: <strong><?= e($motorist['full_name']) ?></strong> (<?= e($motorist['email']) ?>)
        </div>
      </aside>
    </div>
  </main>

  <script>
  (function () {
    const priceLookup = <?= json_encode($priceLookup, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const stationSelect = document.getElementById('stationSelect');
    const fuelSelect = document.getElementById('fuelSelect');
    const postedBanner = document.getElementById('postedPriceBanner');
    const postedValEl = document.getElementById('postedPriceValue');
    const postedMetaEl = document.getElementById('postedPriceMeta');
    const reportedInput = document.getElementById('reportedPrice');
    const diffHintEl = document.getElementById('priceDiffHint');
    const photoProofInput = document.getElementById('photoProof');
    const photoProofName = document.getElementById('photoProofName');
    const photoProofPicker = document.querySelector('.gt-file-picker');

    let activePostedPrice = null;

    if (photoProofInput && photoProofName) {
      photoProofInput.addEventListener('change', () => {
        const selectedFile = photoProofInput.files && photoProofInput.files[0];
        photoProofName.textContent = selectedFile ? selectedFile.name : 'No file chosen';
      });
    }

    if (photoProofInput && photoProofPicker) {
      photoProofPicker.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          photoProofInput.click();
        }
      });
    }

    function updateDiffHint() {
      if (!diffHintEl || !reportedInput) return;
      const reported = parseFloat(reportedInput.value || '');
      if (activePostedPrice === null || Number.isNaN(reported) || reported <= 0) {
        diffHintEl.textContent = '';
        diffHintEl.className = 'text-muted';
        return;
      }
      const diff = reported - activePostedPrice;
      if (Math.abs(diff) < 0.005) {
        diffHintEl.textContent = 'Matches posted price (₱0.00 difference).';
        diffHintEl.className = 'text-muted';
      } else if (diff > 0) {
        diffHintEl.textContent = `+₱${diff.toFixed(2)}/L higher than posted rate.`;
        diffHintEl.className = 'delta-up';
      } else {
        diffHintEl.textContent = `-₱${Math.abs(diff).toFixed(2)}/L lower than posted rate.`;
        diffHintEl.className = 'delta-down';
      }
    }

    function updatePostedPrice() {
      if (!stationSelect || !fuelSelect) return;
      const sid = stationSelect.value;
      const fid = fuelSelect.value;
      const entry = (priceLookup[sid] && priceLookup[sid][fid]) ? priceLookup[sid][fid] : null;

      if (!entry) {
        activePostedPrice = null;
        postedBanner.classList.add('is-missing');
        postedValEl.textContent = 'Not Offered / No Active Price';
        postedMetaEl.textContent = 'This station has no current posted rate for the selected fuel grade.';
      } else {
        activePostedPrice = Number(entry.price);
        postedBanner.classList.remove('is-missing');
        postedValEl.textContent = `₱${activePostedPrice.toFixed(2)} / L`;
        const outdatedNote = entry.is_outdated ? ' • ⚠ Outdated (7+ days)' : '';
        postedMetaEl.textContent = `${entry.fuel_code} (${entry.fuel_name}) • Updated ${entry.effective_at}${outdatedNote}`;
      }
      updateDiffHint();
    }

    if (stationSelect) stationSelect.addEventListener('change', updatePostedPrice);
    if (fuelSelect) fuelSelect.addEventListener('change', updatePostedPrice);
    if (reportedInput) reportedInput.addEventListener('input', updateDiffHint);

    updatePostedPrice();
  })();
  </script>

<?php renderMotoristFooter(); ?>
