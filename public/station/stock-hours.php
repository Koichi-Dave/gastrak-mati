<?php
/**
 * Gasoline Station Portal — Live Stock & Operating Hours Management
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/station_hours.php';
require_once __DIR__ . '/_layout.php';

use GasTrak\Patterns\Behavioral\StationHoursAuditObserver;
use GasTrak\Patterns\Behavioral\StationHoursSubject;

$station = requireStation();
$stationId = (int) $station['station_id'];
$accountId = (int) $station['account_id'];
$pdo = getDB();
ensureStationHoursColumns($pdo);

function parseStationHoursDateTime(string $value): ?DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (
        $date === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $date->format('Y-m-d\TH:i') !== $value
    ) {
        return null;
    }

    return $date;
}

function regularOperatingHoursDuration(string $hours): string
{
    if (preg_match('/^\s*(\d{1,2})\s+hours?\s+per\s+day\s*$/i', $hours, $matches)) {
        $duration = (int) $matches[1];
        return $duration >= 1 && $duration <= 24 ? (string) $duration : '';
    }

    $range = preg_split('/\s*(?:-|–|to)\s*/i', trim($hours));
    if (!is_array($range) || count($range) !== 2) {
        return '';
    }

    $start = DateTimeImmutable::createFromFormat('!g:i A', trim($range[0]));
    $end = DateTimeImmutable::createFromFormat('!g:i A', trim($range[1]));
    if ($start === false || $end === false) {
        return '';
    }

    $seconds = $end->getTimestamp() - $start->getTimestamp();
    if ($seconds <= 0) {
        $seconds += 86400;
    }

    return (string) max(1, min(24, (int) round($seconds / 3600)));
}

$stationStmt = $pdo->prepare(
    'SELECT
        station_name,
        operating_hours,
        operating_status,
        stock_status,
        temporary_operating_hours,
        temporary_operating_status,
        temporary_hours_starts_at,
        temporary_hours_ends_at,
        stock_hours_updated_at
     FROM gasoline_stations
     WHERE id = :station_id
     LIMIT 1'
);
$stationStmt->execute([':station_id' => $stationId]);
$stationInfo = $stationStmt->fetch();
if (!$stationInfo) {
    logoutPortalSession('station_user');
    redirect(BASE_URL . '/station/login.php');
}

$fuelStmt = $pdo->prepare(
    'SELECT
        sft.fuel_type_id,
        sft.stock_status,
        sft.updated_at AS stock_updated_at,
        ft.name,
        ft.code
     FROM station_fuel_types sft
     INNER JOIN fuel_types ft ON ft.id = sft.fuel_type_id
     WHERE sft.station_id = :station_id
       AND sft.is_offered = 1
       AND ft.is_active = 1
     ORDER BY ft.sort_order ASC, ft.name ASC'
);
$fuelStmt->execute([':station_id' => $stationId]);
$offeredFuels = $fuelStmt->fetchAll();

$allowedStatuses = ['open', 'closed', 'limited'];
$allowedStockStatuses = ['available', 'low', 'out_of_stock'];
$statusLabels = [
    'open' => 'Open',
    'closed' => 'Closed',
    'limited' => 'Limited Hours',
];
$stockLabels = [
    'available' => 'Available',
    'low' => 'Low Stock',
    'out_of_stock' => 'Out of Stock',
];

$regularHoursInput = regularOperatingHoursDuration((string) $stationInfo['operating_hours']);
$regularStatusInput = (string) $stationInfo['operating_status'];
$temporaryEnabled = $stationInfo['temporary_hours_starts_at'] !== null
    && $stationInfo['temporary_hours_ends_at'] !== null
    && $stationInfo['temporary_operating_status'] !== null;
$temporaryHoursInput = (string) ($stationInfo['temporary_operating_hours'] ?? '');
$temporaryStatusInput = (string) ($stationInfo['temporary_operating_status'] ?? 'closed');
$temporaryStartInput = $stationInfo['temporary_hours_starts_at'] !== null
    ? date('Y-m-d\TH:i', strtotime((string) $stationInfo['temporary_hours_starts_at']))
    : '';
$temporaryEndInput = $stationInfo['temporary_hours_ends_at'] !== null
    ? date('Y-m-d\TH:i', strtotime((string) $stationInfo['temporary_hours_ends_at']))
    : '';
$stockByFuel = [];
foreach ($offeredFuels as $fuel) {
    $stockByFuel[(int) $fuel['fuel_type_id']] = (string) $fuel['stock_status'];
}
$originalStockByFuel = $stockByFuel;
$errors = [];

if (isPost()) {
    if (!verifyCsrfToken(isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null)) {
        $errors[] = 'Your security token expired. Please refresh the page and try again.';
    } else {
        $regularHoursInput = trim((string) ($_POST['operating_hours'] ?? ''));
        $regularStatusInput = (string) ($_POST['operating_status'] ?? '');
        $temporaryEnabled = ($_POST['temporary_enabled'] ?? '') === '1';
        $temporaryHoursInput = trim((string) ($_POST['temporary_operating_hours'] ?? ''));
        $temporaryStatusInput = (string) ($_POST['temporary_operating_status'] ?? '');
        $temporaryStartInput = trim((string) ($_POST['temporary_hours_starts_at'] ?? ''));
        $temporaryEndInput = trim((string) ($_POST['temporary_hours_ends_at'] ?? ''));

        if (!preg_match('/^(?:[1-9]|1\d|2[0-4])$/D', $regularHoursInput)) {
            $errors[] = 'Select regular operating hours from 1 to 24 hours per day.';
        } else {
            $regularHoursInput = (string) ((int) $regularHoursInput);
        }
        if (!in_array($regularStatusInput, $allowedStatuses, true)) {
            $errors[] = 'Select a valid regular operating status.';
        }

        if ($temporaryEnabled) {
            if (!in_array($temporaryStatusInput, $allowedStatuses, true)) {
                $errors[] = 'Select a valid temporary operating status.';
            }
            if (mb_strlen($temporaryHoursInput) > 100) {
                $errors[] = 'Temporary operating hours must be 100 characters or fewer.';
            }
            if ($temporaryStatusInput === 'limited' && $temporaryHoursInput === '') {
                $errors[] = 'Enter the adjusted hours when the temporary status is Limited Hours.';
            }
            $temporaryStart = parseStationHoursDateTime($temporaryStartInput);
            $temporaryEnd = parseStationHoursDateTime($temporaryEndInput);
            if ($temporaryStart === null || $temporaryEnd === null) {
                $errors[] = 'Enter valid start and end dates for the temporary change.';
            } elseif ($temporaryEnd <= $temporaryStart) {
                $errors[] = 'The temporary change end time must be after its start time.';
            }
        } else {
            $temporaryStart = null;
            $temporaryEnd = null;
        }

        $submittedStocks = $_POST['fuel_stock'] ?? [];
        if (!is_array($submittedStocks)) {
            $submittedStocks = [];
            $errors[] = 'Fuel stock values were invalid. Please try again.';
        }
        $newStockByFuel = [];
        foreach ($offeredFuels as $fuel) {
            $fuelId = (int) $fuel['fuel_type_id'];
            $rawStatus = $submittedStocks[(string) $fuelId] ?? null;
            if (!is_string($rawStatus) || !in_array($rawStatus, $allowedStockStatuses, true)) {
                $errors[] = sprintf('Select a valid availability for %s.', (string) $fuel['name']);
                continue;
            }
            $newStockByFuel[$fuelId] = $rawStatus;
            $stockByFuel[$fuelId] = $rawStatus;
        }
        foreach (array_keys($submittedStocks) as $submittedFuelId) {
            if (!ctype_digit((string) $submittedFuelId) || !isset($stockByFuel[(int) $submittedFuelId])) {
                $errors[] = 'A selected fuel type is not currently offered by this station.';
                break;
            }
        }

        if ($newStockByFuel !== [] && empty($errors)) {
            $allOutOfStock = count(array_filter($newStockByFuel, static fn (string $status): bool => $status === 'out_of_stock')) === count($newStockByFuel);
            $anyNonAvailable = count(array_filter($newStockByFuel, static fn (string $status): bool => $status !== 'available')) > 0;
            $overallStockStatus = $allOutOfStock ? 'out_of_stock' : ($anyNonAvailable ? 'low' : 'available');
        } else {
            $overallStockStatus = (string) $stationInfo['stock_status'];
        }

        if (empty($errors)) {
            $newRegularHours = $regularHoursInput . ' hours per day';
            $newTemporaryHours = $temporaryEnabled && $temporaryHoursInput !== '' ? $temporaryHoursInput : null;
            $newTemporaryStatus = $temporaryEnabled ? $temporaryStatusInput : null;
            $newTemporaryStart = $temporaryEnabled ? $temporaryStart->format('Y-m-d H:i:s') : null;
            $newTemporaryEnd = $temporaryEnabled ? $temporaryEnd->format('Y-m-d H:i:s') : null;
            $changes = [];

            $stationFields = [
                'Regular operating hours' => [(string) $stationInfo['operating_hours'], $newRegularHours],
                'Regular operating status' => [(string) $stationInfo['operating_status'], $regularStatusInput],
                'Temporary hours' => [$stationInfo['temporary_operating_hours'], $newTemporaryHours],
                'Temporary status' => [$stationInfo['temporary_operating_status'], $newTemporaryStatus],
                'Temporary start' => [$stationInfo['temporary_hours_starts_at'], $newTemporaryStart],
                'Temporary end' => [$stationInfo['temporary_hours_ends_at'], $newTemporaryEnd],
                'Overall fuel availability' => [(string) $stationInfo['stock_status'], $overallStockStatus],
            ];
            foreach ($stationFields as $label => [$oldValue, $newValue]) {
                if ($oldValue !== $newValue) {
                    $changes[$label] = ['from' => $oldValue, 'to' => $newValue];
                }
            }
            foreach ($newStockByFuel as $fuelId => $newStatus) {
                if ($originalStockByFuel[$fuelId] !== $newStatus) {
                    $fuelName = '';
                    foreach ($offeredFuels as $fuel) {
                        if ((int) $fuel['fuel_type_id'] === $fuelId) {
                            $fuelName = (string) $fuel['name'];
                            break;
                        }
                    }
                    $changes['Fuel availability: ' . $fuelName] = [
                        'from' => $originalStockByFuel[$fuelId],
                        'to' => $newStatus,
                    ];
                }
            }

            if ($changes === []) {
                setFlash('success', 'Stock and operating hours are already up to date.');
                redirect(BASE_URL . '/station/stock-hours.php');
            }

            try {
                $pdo->beginTransaction();
                $updateStation = $pdo->prepare(
                    'UPDATE gasoline_stations
                     SET operating_hours = :operating_hours,
                         operating_status = :operating_status,
                         stock_status = :stock_status,
                         temporary_operating_hours = :temporary_operating_hours,
                         temporary_operating_status = :temporary_operating_status,
                         temporary_hours_starts_at = :temporary_hours_starts_at,
                         temporary_hours_ends_at = :temporary_hours_ends_at,
                         stock_hours_updated_at = CURRENT_TIMESTAMP
                     WHERE id = :station_id'
                );
                $updateStation->execute([
                    ':operating_hours' => $newRegularHours,
                    ':operating_status' => $regularStatusInput,
                    ':stock_status' => $overallStockStatus,
                    ':temporary_operating_hours' => $newTemporaryHours,
                    ':temporary_operating_status' => $newTemporaryStatus,
                    ':temporary_hours_starts_at' => $newTemporaryStart,
                    ':temporary_hours_ends_at' => $newTemporaryEnd,
                    ':station_id' => $stationId,
                ]);

                $updateFuel = $pdo->prepare(
                    'UPDATE station_fuel_types
                     SET stock_status = :stock_status
                     WHERE station_id = :station_id
                       AND fuel_type_id = :fuel_type_id
                       AND is_offered = 1'
                );
                foreach ($newStockByFuel as $fuelId => $stockStatus) {
                    $updateFuel->execute([
                        ':stock_status' => $stockStatus,
                        ':station_id' => $stationId,
                        ':fuel_type_id' => $fuelId,
                    ]);
                    if ($updateFuel->rowCount() > 0) {
                        continue;
                    }
                    $verifyFuel = $pdo->prepare(
                        'SELECT COUNT(*)
                         FROM station_fuel_types
                         WHERE station_id = :station_id
                           AND fuel_type_id = :fuel_type_id
                           AND is_offered = 1'
                    );
                    $verifyFuel->execute([
                        ':station_id' => $stationId,
                        ':fuel_type_id' => $fuelId,
                    ]);
                    if ((int) $verifyFuel->fetchColumn() !== 1) {
                        throw new RuntimeException('An offered fuel type changed during the update. Please reload and try again.');
                    }
                }

                $details = json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                if ($details === false) {
                    throw new RuntimeException('Unable to encode stock and operating-hours changes for the activity log.');
                }
                // Behavioral Observer writes the audit event before commit so failures roll back the update.
                $subject = new StationHoursSubject();
                $subject->attach(new StationHoursAuditObserver($pdo));
                $subject->notify('stock_hours_updated', [
                    'account_id' => $accountId,
                    'details' => $details,
                ]);
                $pdo->commit();

                setFlash('success', 'Fuel availability and operating hours have been updated and are now reflected in the public price interface.');
                redirect(BASE_URL . '/station/stock-hours.php');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Station stock and operating hours update failed: ' . $e->getMessage());
                $errors[] = 'Unable to save these changes right now. No changes were saved; please try again.';
            }
        }
    }
}

$flash = getFlash();
$unreadCount = stationUnreadCount($pdo, $stationId);
$temporaryStartValue = $stationInfo['temporary_hours_starts_at'];
$temporaryEndValue = $stationInfo['temporary_hours_ends_at'];
$now = new DateTimeImmutable();
$temporaryActive = $temporaryStartValue !== null
    && $temporaryEndValue !== null
    && new DateTimeImmutable((string) $temporaryStartValue) <= $now
    && new DateTimeImmutable((string) $temporaryEndValue) > $now;
$currentHours = $temporaryActive && !empty($stationInfo['temporary_operating_hours'])
    ? (string) $stationInfo['temporary_operating_hours']
    : (string) $stationInfo['operating_hours'];
$currentStatus = $temporaryActive && $stationInfo['temporary_operating_status'] !== null
    ? (string) $stationInfo['temporary_operating_status']
    : (string) $stationInfo['operating_status'];
$statusBadgeClass = [
    'open' => 'badge-success',
    'closed' => 'badge-danger',
    'limited' => 'badge-warning',
];
$stockBadgeClass = [
    'available' => 'badge-success',
    'low' => 'badge-warning',
    'out_of_stock' => 'badge-danger',
];

renderStationShellStart($station, 'Live Stock & Operating Hours', 'stock-hours', 'OPERATIONS', $unreadCount);
?>

<div class="page-header">
  <div class="page-eyebrow"></div>
  <h1 class="page-title">Live Stock &amp; Operating Hours</h1>
  <p class="page-subtitle">
  </p>
</div>

<?php if ($flash !== null): ?>
  <div class="alert alert-<?= e($flash['type'] === 'danger' ? 'danger' : ($flash['type'] === 'warning' ? 'warning' : 'success')) ?>">
    <?= e($flash['message']) ?>
  </div>
<?php endif; ?>

<?php if (!empty($errors)): ?>
  <div class="alert alert-danger">
    <strong>Unable to update station availability:</strong>
    <ul style="margin: 6px 0 0; padding-left: 18px;">
      <?php foreach ($errors as $error): ?>
        <li><?= e($error) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<div class="stock-hours-layout">
  <section class="dash-card" aria-labelledby="stock-hours-form-heading">
    <div class="dash-card-header">
      <div>
        <h2 class="dash-card-title" id="stock-hours-form-heading">Availability &amp; Schedule</h2>
        <span class="text-muted" style="font-size: 0.82rem;">  
          Update the station's fuel availability and operating hours.
        </span>
      </div>
    </div>

    <form method="post" action="">
      <?= csrfField() ?>

      <fieldset class="stock-hours-fieldset">
        <legend class="form-label">Fuel Availability by Grade</legend>
        <?php if (empty($offeredFuels)): ?>
          <div class="empty-state">
            No active fuel types are offered yet.
            <div style="margin-top: 10px;">
              <a class="btn btn-primary btn-xs" href="<?= e(BASE_URL) ?>/station/fuel-types.php">Manage Fuel Types</a>
            </div>
          </div>
        <?php else: ?>
          <div class="stock-hours-fuel-list">
            <?php foreach ($offeredFuels as $fuel): ?>
              <?php $fuelId = (int) $fuel['fuel_type_id']; ?>
              <div class="stock-hours-fuel-row">
                <div>
                  <strong><?= e($fuel['name']) ?></strong>
                  <span class="fuel-code"><?= e($fuel['code']) ?></span>
                  <div class="activity-action-detail">
                    Last updated: <?= e(date('M j, Y · g:i A', strtotime((string) $fuel['stock_updated_at']))) ?>
                  </div>
                </div>
                <div class="stock-hours-status-control">
                  <span class="badge <?= e($stockBadgeClass[$stockByFuel[$fuelId]] ?? 'badge-neutral') ?>">
                    <?= e($stockLabels[$stockByFuel[$fuelId]] ?? ucfirst($stockByFuel[$fuelId])) ?>
                  </span>
                  <label class="sr-only" for="fuel_stock_<?= e((string) $fuelId) ?>"><?= e($fuel['name']) ?> availability</label>
                  <select class="form-control" id="fuel_stock_<?= e((string) $fuelId) ?>" name="fuel_stock[<?= e((string) $fuelId) ?>]">
                    <?php foreach ($stockLabels as $value => $label): ?>
                      <option value="<?= e($value) ?>" <?= $stockByFuel[$fuelId] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </fieldset>

      <fieldset class="stock-hours-fieldset">
        <legend class="form-label">Regular Operating Schedule</legend>
        <div class="form-grid-2">
          <div class="form-group">
            <label class="form-label" for="operating_hours">Regular Hours Open per Day</label>
            <select class="form-control" id="operating_hours" name="operating_hours" required>
              <option value="">Select daily operating hours</option>
              <?php for ($hours = 1; $hours <= 24; $hours++): ?>
                <option value="<?= e((string) $hours) ?>" <?= $regularHoursInput === (string) $hours ? 'selected' : '' ?>>
                  <?= e((string) $hours) ?> <?= $hours === 1 ? 'hour' : 'hours' ?> per day
                </option>
              <?php endfor; ?>
            </select>
            <span class="text-muted" style="font-size: 0.78rem;">Choose the total number of hours the station is open each day.</span>
          </div>
          <div class="form-group">
            <label class="form-label" for="operating_status">Regular Status</label>
            <select class="form-control" id="operating_status" name="operating_status" required>
              <?php foreach ($statusLabels as $value => $label): ?>
                <option value="<?= e($value) ?>" <?= $regularStatusInput === $value ? 'selected' : '' ?>><?= e($label) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </fieldset>

      <fieldset class="stock-hours-fieldset">
        <legend class="form-label">Temporary Schedule Change</legend>
        <label class="stock-hours-toggle">
          <input type="checkbox" id="temporary_enabled" name="temporary_enabled" value="1" <?= $temporaryEnabled ? 'checked' : '' ?>>
          <span>Schedule a temporary operating-hours or status change</span>
        </label>
        <div id="temporaryScheduleFields" class="temporary-hours-fields" <?= $temporaryEnabled ? '' : 'hidden' ?>>
          <div class="form-grid-2">
            <div class="form-group">
              <label class="form-label" for="temporary_operating_status">Temporary Status</label>
              <select class="form-control" id="temporary_operating_status" name="temporary_operating_status" <?= $temporaryEnabled ? 'required' : 'disabled' ?>>
                <?php foreach ($statusLabels as $value => $label): ?>
                  <option value="<?= e($value) ?>" <?= $temporaryStatusInput === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label" for="temporary_operating_hours">Temporary Hours <span class="text-muted">(optional when closed)</span></label>
              <input class="form-control" type="text" id="temporary_operating_hours" name="temporary_operating_hours" maxlength="100" value="<?= e($temporaryHoursInput) ?>" placeholder="e.g. 8:00 AM - 5:00 PM" <?= $temporaryEnabled ? '' : 'disabled' ?>>
            </div>
          </div>
          <div class="form-grid-2">
            <div class="form-group">
              <label class="form-label" for="temporary_hours_starts_at">Change Starts</label>
              <input class="form-control" type="datetime-local" id="temporary_hours_starts_at" name="temporary_hours_starts_at" value="<?= e($temporaryStartInput) ?>" <?= $temporaryEnabled ? 'required' : 'disabled' ?>>
            </div>
            <div class="form-group">
              <label class="form-label" for="temporary_hours_ends_at">Change Ends</label>
              <input class="form-control" type="datetime-local" id="temporary_hours_ends_at" name="temporary_hours_ends_at" value="<?= e($temporaryEndInput) ?>" <?= $temporaryEnabled ? 'required' : 'disabled' ?>>
            </div>
          </div>
          <p class="text-muted stock-hours-help"></p>
        </div>
      </fieldset>

      <div class="stock-hours-form-footer">
        <button type="submit" class="btn btn-primary">Save Availability &amp; Hours</button>
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/station/index.php">Back to Dashboard</a>
      </div>
    </form>
  </section>

  <aside class="stock-hours-aside">
    <section class="dash-card" aria-labelledby="live-status-heading">
      <div class="dash-card-header">
        <h2 class="dash-card-title" id="live-status-heading">Current Public Status</h2>
        <span class="badge <?= e($statusBadgeClass[$currentStatus] ?? 'badge-neutral') ?>"><?= e($statusLabels[$currentStatus] ?? ucfirst($currentStatus)) ?></span>
      </div>
      <p class="stock-hours-current-hours"><strong><?= e($currentHours) ?></strong></p>
      <?php if ($temporaryActive): ?>
        <p class="stock-hours-active-notice">
          Temporary schedule active until <?= e(date('M j, Y · g:i A', strtotime((string) $temporaryEndValue))) ?>.
        </p>
      <?php elseif ($temporaryEnabled && strtotime((string) $temporaryStartValue) > time()): ?>
        <p class="text-muted">Temporary change starts <?= e(date('M j, Y · g:i A', strtotime((string) $temporaryStartValue))) ?>.</p>
      <?php elseif ($temporaryEnabled): ?>
        <p class="text-muted">The scheduled temporary change has ended; regular hours are in effect.</p>
      <?php else: ?>
        <p class="text-muted">Regular operating schedule is in effect.</p>
      <?php endif; ?>
      <div class="stock-hours-updated">
        <span>Last updated</span>
        <strong><?= e(date('M j, Y · g:i:s A', strtotime((string) $stationInfo['stock_hours_updated_at']))) ?></strong>
      </div>
    </section>

    <section class="dash-card" aria-labelledby="overall-stock-heading">
      <div class="dash-card-header">
        <h2 class="dash-card-title" id="overall-stock-heading">Overall Fuel Availability</h2>
        <?php $overallBadgeClass = $stockBadgeClass[$stationInfo['stock_status']] ?? 'badge-neutral'; ?>
        <span class="badge <?= e($overallBadgeClass) ?>"><?= e($stockLabels[$stationInfo['stock_status']] ?? ucfirst((string) $stationInfo['stock_status'])) ?></span>
      </div>
      <p class="text-muted" style="font-size: 0.84rem; margin-bottom: 0;">
        Overall availability is derived from the offered fuel grades. Any low or mixed availability is shown as Low Stock; it is Out of Stock only when every offered grade is out.
      </p>
    </section>
  </aside>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const toggle = document.getElementById('temporary_enabled');
  const fields = document.getElementById('temporaryScheduleFields');
  if (!toggle || !fields) return;

  const inputs = fields.querySelectorAll('input, select');
  const syncFields = () => {
    fields.hidden = !toggle.checked;
    inputs.forEach((input) => {
      input.disabled = !toggle.checked;
      if (input.id === 'temporary_operating_status' || input.id === 'temporary_hours_starts_at' || input.id === 'temporary_hours_ends_at') {
        input.required = toggle.checked;
      }
    });
  };
  toggle.addEventListener('change', syncFields);
  syncFields();
});
</script>

<?php renderStationShellEnd(); ?>
