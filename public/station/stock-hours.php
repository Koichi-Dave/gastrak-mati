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
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, stationBusinessTimezone());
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
        emergency_closed,
        emergency_closed_at,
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

$operatingHours = stationLegacyOperatingHours((string) $stationInfo['operating_hours']);
$openingTimeInput = $operatingHours['open'];
$closingTimeInput = $operatingHours['close'];
$temporaryEnabled = $stationInfo['temporary_hours_starts_at'] !== null
    && $stationInfo['temporary_hours_ends_at'] !== null
    && $stationInfo['temporary_operating_status'] !== null;
$temporaryHoursInput = (string) ($stationInfo['temporary_operating_hours'] ?? '');
$temporaryStatusInput = (string) ($stationInfo['temporary_operating_status'] ?? 'closed');
$temporaryStartInput = $stationInfo['temporary_hours_starts_at'] !== null
    ? (new DateTimeImmutable((string) $stationInfo['temporary_hours_starts_at'], stationBusinessTimezone()))->format('Y-m-d\TH:i')
    : '';
$temporaryEndInput = $stationInfo['temporary_hours_ends_at'] !== null
    ? (new DateTimeImmutable((string) $stationInfo['temporary_hours_ends_at'], stationBusinessTimezone()))->format('Y-m-d\TH:i')
    : '';
$stockByFuel = [];
foreach ($offeredFuels as $fuel) {
    $stockByFuel[(int) $fuel['fuel_type_id']] = (string) $fuel['stock_status'];
}
$originalStockByFuel = $stockByFuel;
$errors = [];

if (isPost() && isset($_POST['emergency_action'])) {
    $emergencyAction = is_string($_POST['emergency_action']) ? $_POST['emergency_action'] : '';
    if (!verifyCsrfToken(isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null)) {
        $errors[] = 'Your security token expired. Please refresh the page and try again.';
    } elseif (!in_array($emergencyAction, ['close_now', 'resume_schedule'], true)) {
        $errors[] = 'Select a valid emergency closure action.';
    } else {
        $shouldClose = $emergencyAction === 'close_now';
        $currentlyClosed = !empty($stationInfo['emergency_closed']);
        if ($shouldClose === $currentlyClosed) {
            setFlash('success', $shouldClose ? 'The emergency closure is already active.' : 'The emergency closure is already cleared.');
            redirect(BASE_URL . '/station/stock-hours.php');
        }

        try {
            $pdo->beginTransaction();
            $emergencyUpdate = $pdo->prepare(
                'UPDATE gasoline_stations
                 SET emergency_closed = :emergency_closed,
                     emergency_closed_at = :emergency_closed_at,
                     stock_hours_updated_at = CURRENT_TIMESTAMP
                 WHERE id = :station_id'
            );
            $emergencyUpdate->execute([
                ':emergency_closed' => $shouldClose ? 1 : 0,
                ':emergency_closed_at' => $shouldClose
                    ? (new DateTimeImmutable('now', stationBusinessTimezone()))->format('Y-m-d H:i:s')
                    : null,
                ':station_id' => $stationId,
            ]);

            $details = json_encode([
                'Emergency closure' => [
                    'from' => $currentlyClosed ? 'closed' : 'regular schedule',
                    'to' => $shouldClose ? 'closed' : 'regular schedule',
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $subject = new StationHoursSubject();
            $subject->attach(new StationHoursAuditObserver($pdo));
            $subject->notify('stock_hours_updated', [
                'account_id' => $accountId,
                'details' => $details,
            ]);
            $pdo->commit();

            setFlash('success', $shouldClose
                ? 'The station is now marked Closed. Resume scheduled hours when it reopens.'
                : 'The emergency closure is cleared. Scheduled operating hours now determine status.');
            redirect(BASE_URL . '/station/stock-hours.php');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Emergency station closure update failed: ' . $e->getMessage());
            $errors[] = 'Unable to update the emergency closure right now. No changes were saved; please try again.';
        }
    }
}

if (isPost() && !isset($_POST['emergency_action'])) {
    if (!verifyCsrfToken(isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null)) {
        $errors[] = 'Your security token expired. Please refresh the page and try again.';
    } else {
        $openingTimeInput = is_string($_POST['opening_time'] ?? null) ? $_POST['opening_time'] : '';
        $closingTimeInput = is_string($_POST['closing_time'] ?? null) ? $_POST['closing_time'] : '';
        $temporaryEnabled = ($_POST['temporary_enabled'] ?? '') === '1';
        $temporaryHoursInput = trim((string) ($_POST['temporary_operating_hours'] ?? ''));
        $temporaryStatusInput = (string) ($_POST['temporary_operating_status'] ?? '');
        $temporaryStartInput = trim((string) ($_POST['temporary_hours_starts_at'] ?? ''));
        $temporaryEndInput = trim((string) ($_POST['temporary_hours_ends_at'] ?? ''));

        $validTime = static fn (string $time): bool =>
            preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) === 1;
        if (!$validTime($openingTimeInput) || !$validTime($closingTimeInput)) {
            $errors[] = 'Select valid daily opening and closing times.';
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
            $newRegularHours = stationFormatOperatingHoursRange($openingTimeInput, $closingTimeInput);
            $newTemporaryHours = $temporaryEnabled && $temporaryHoursInput !== '' ? $temporaryHoursInput : null;
            $newTemporaryStatus = $temporaryEnabled ? $temporaryStatusInput : null;
            $newTemporaryStart = $temporaryEnabled ? $temporaryStart->format('Y-m-d H:i:s') : null;
            $newTemporaryEnd = $temporaryEnabled ? $temporaryEnd->format('Y-m-d H:i:s') : null;
            $changes = [];

            $stationFields = [
                'Regular operating hours' => [(string) $stationInfo['operating_hours'], $newRegularHours],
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
$now = new DateTimeImmutable('now', stationBusinessTimezone());
$currentOperatingState = stationOperatingState($stationInfo, $now);
$temporaryActive = $currentOperatingState['is_temporary_hours_active'];
$emergencyClosed = $currentOperatingState['is_emergency_closed'];
$currentHours = $currentOperatingState['operating_hours'];
$currentStatus = $currentOperatingState['operating_status'];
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
        <legend class="form-label">Daily Operating Hours</legend>
        <p class="text-muted">These hours apply every day of the week. A closing time earlier than the opening time means the station closes the next day. Use the same opening and closing time for 24-hour operation.</p>
        <div class="form-grid-2">
          <div class="form-group">
            <label class="form-label" for="opening_time">Opens</label>
            <input class="form-control" type="time" id="opening_time" name="opening_time" value="<?= e($openingTimeInput) ?>" required>
          </div>
          <div class="form-group">
            <label class="form-label" for="closing_time">Closes</label>
            <input class="form-control" type="time" id="closing_time" name="closing_time" value="<?= e($closingTimeInput) ?>" required>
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
      <?php if ($emergencyClosed && $stationInfo['emergency_closed_at'] !== null): ?>
        <p class="stock-hours-active-notice">
          Emergency closure started <?= e((new DateTimeImmutable((string) $stationInfo['emergency_closed_at'], stationBusinessTimezone()))->format('M j, Y · g:i A')) ?>.
        </p>
      <?php endif; ?>
      <?php if ($emergencyClosed): ?>
        <p class="stock-hours-active-notice">Emergency closure overrides the daily hours and any temporary status change.</p>
      <?php elseif ($temporaryActive): ?>
        <p class="stock-hours-active-notice">
          Temporary schedule active until <?= e((new DateTimeImmutable((string) $temporaryEndValue, stationBusinessTimezone()))->format('M j, Y · g:i A')) ?>.
        </p>
      <?php elseif ($temporaryEnabled && new DateTimeImmutable((string) $temporaryStartValue, stationBusinessTimezone()) > $now): ?>
        <p class="text-muted">Temporary change starts <?= e((new DateTimeImmutable((string) $temporaryStartValue, stationBusinessTimezone()))->format('M j, Y · g:i A')) ?>.</p>
      <?php elseif ($temporaryEnabled): ?>
        <p class="text-muted">The scheduled temporary change has ended; regular hours are in effect.</p>
      <?php else: ?>
        <p class="text-muted">Regular operating schedule is in effect.</p>
      <?php endif; ?>
      <form method="post" action="" style="margin-top:14px;">
        <?= csrfField() ?>
        <button
          class="btn <?= $emergencyClosed ? 'btn-secondary' : 'btn-primary' ?>"
          type="submit"
          name="emergency_action"
          value="<?= $emergencyClosed ? 'resume_schedule' : 'close_now' ?>"
        >
          <?= $emergencyClosed ? 'Resume scheduled hours' : 'Close station now' ?>
        </button>
      </form>
      <p class="text-muted" style="font-size:0.82rem; margin-top:8px;">
        Emergency closure takes effect immediately and stays active until a manager resumes scheduled hours.
      </p>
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
