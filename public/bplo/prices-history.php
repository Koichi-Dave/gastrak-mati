<?php
/**
 * BPLO Portal — City-Wide Historical Price Ledger
 * Owner: Developer 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/fuel_price_history.php';

$bploUser = requireBplo();
$pdo = getDB();
ensureFuelPriceHistoryColumns($pdo);

if (isset($_GET['evidence'])) {
    $priceId = filter_var($_GET['evidence'], FILTER_VALIDATE_INT);
    if ($priceId === false || $priceId <= 0) {
        http_response_code(404);
        exit('Evidence not found.');
    }

    $evidenceStmt = $pdo->prepare('SELECT board_photo_path FROM fuel_prices WHERE id = :price_id LIMIT 1');
    $evidenceStmt->execute([':price_id' => $priceId]);
    $relativePath = trim((string) ($evidenceStmt->fetchColumn() ?: ''));
    if ($relativePath === '' || !str_starts_with($relativePath, 'uploads/boards/')) {
        http_response_code(404);
        exit('Evidence not found.');
    }

    $boardsDirectory = realpath(STORAGE_PATH . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'boards');
    $photoFile = realpath(STORAGE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
    if (
        $boardsDirectory === false
        || $photoFile === false
        || !str_starts_with($photoFile, $boardsDirectory . DIRECTORY_SEPARATOR)
        || !is_file($photoFile)
    ) {
        http_response_code(404);
        exit('Evidence not found.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($photoFile);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(403);
        exit('Unsupported media type.');
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) filesize($photoFile));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');
    readfile($photoFile);
    exit;
}

function isValidBploPriceHistoryDate(string $value): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
        return false;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();
    return $date !== false
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
        && $date->format('Y-m-d') === $value;
}

$stations = $pdo->query(
    'SELECT id, station_name, barangay
     FROM gasoline_stations
     ORDER BY station_name ASC'
)->fetchAll();
$fuelTypes = $pdo->query(
    'SELECT DISTINCT ft.id, ft.name, ft.code, ft.sort_order
     FROM fuel_prices fp
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
     ORDER BY ft.sort_order ASC, ft.name ASC'
)->fetchAll();

$errors = [];
$stationInput = trim((string) ($_GET['station_id'] ?? ''));
$stationFilter = 0;
if ($stationInput !== '') {
    $parsedStation = filter_var($stationInput, FILTER_VALIDATE_INT);
    if ($parsedStation === false || $parsedStation < 1) {
        $errors[] = 'Select a valid station.';
    } else {
        $stationFilter = $parsedStation;
    }
}

$fuelTypeInput = trim((string) ($_GET['fuel_type_id'] ?? ''));
$fuelTypeFilter = 0;
if ($fuelTypeInput !== '') {
    $parsedFuelType = filter_var($fuelTypeInput, FILTER_VALIDATE_INT);
    if ($parsedFuelType === false || $parsedFuelType < 1) {
        $errors[] = 'Select a valid fuel type.';
    } else {
        $fuelTypeFilter = $parsedFuelType;
    }
}

$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));
$validDateFrom = $dateFrom === '' || isValidBploPriceHistoryDate($dateFrom);
$validDateTo = $dateTo === '' || isValidBploPriceHistoryDate($dateTo);
if (!$validDateFrom) {
    $errors[] = 'Enter a valid start date.';
}
if (!$validDateTo) {
    $errors[] = 'Enter a valid end date.';
}
if ($validDateFrom && $validDateTo && $dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    $errors[] = 'The start date must be on or before the end date.';
    $validDateFrom = false;
    $validDateTo = false;
}

$where = ['1 = 1'];
$params = [];
if ($stationFilter > 0) {
    $where[] = 'fp.station_id = :station_id';
    $params[':station_id'] = $stationFilter;
}
if ($fuelTypeFilter > 0) {
    $where[] = 'fp.fuel_type_id = :fuel_type_id';
    $params[':fuel_type_id'] = $fuelTypeFilter;
}
if ($validDateFrom && $dateFrom !== '') {
    $where[] = 'fp.created_at >= :date_from';
    $params[':date_from'] = $dateFrom . ' 00:00:00';
}
if ($validDateTo && $dateTo !== '') {
    $dateToExclusive = (new DateTimeImmutable($dateTo))->modify('+1 day')->format('Y-m-d');
    $where[] = 'fp.created_at < :date_to';
    $params[':date_to'] = $dateToExclusive . ' 00:00:00';
}
$whereSql = implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM fuel_prices fp WHERE {$whereSql}");
$countStmt->execute($params);
$totalRecords = (int) $countStmt->fetchColumn();

$pageSize = 25;
$totalPages = max(1, (int) ceil($totalRecords / $pageSize));
$requestedPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$currentPage = $requestedPage === false || $requestedPage < 1 ? 1 : min($requestedPage, $totalPages);
$offset = ($currentPage - 1) * $pageSize;

$historyStmt = $pdo->prepare(
    "SELECT
        fp.id,
        fp.station_id,
        fp.price,
        fp.previous_price,
        fp.price_change,
        fp.effective_at,
        fp.created_at,
        fp.is_current,
        fp.updated_by_account_id,
        fp.updated_by_name,
        fp.notes,
        fp.board_photo_path,
        ft.name AS fuel_name,
        ft.code AS fuel_code,
        gs.station_name,
        gs.barangay,
        COALESCE(NULLIF(fp.updated_by_name, ''), sa.full_name) AS manager_name
     FROM fuel_prices fp
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
     INNER JOIN gasoline_stations gs ON gs.id = fp.station_id
     LEFT JOIN station_accounts sa ON sa.id = fp.updated_by_account_id
     WHERE {$whereSql}
     ORDER BY fp.created_at DESC, fp.id DESC
     LIMIT :limit OFFSET :offset"
);
foreach ($params as $name => $value) {
    $historyStmt->bindValue($name, in_array($name, [':station_id', ':fuel_type_id'], true) ? (int) $value : $value, in_array($name, [':station_id', ':fuel_type_id'], true) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$historyStmt->bindValue(':limit', $pageSize, PDO::PARAM_INT);
$historyStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$historyStmt->execute();
$historyRows = $historyStmt->fetchAll();

$paginationQuery = [
    'station_id' => $stationInput,
    'fuel_type_id' => $fuelTypeInput,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
];
$paginationQuery = array_filter($paginationQuery, static fn (string $value): bool => $value !== '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Price History — <?= e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/main.css">
  <link rel="stylesheet" href="<?= e(ASSETS_URL) ?>/css/bplo.css">
</head>
<body>
  <header class="topbar">
    <a class="topbar-brand" href="<?= e(BASE_URL) ?>/bplo/index.php"><?= e(APP_NAME) ?> — BPLO Portal</a>
    <nav class="topbar-nav">
      <a href="<?= e(BASE_URL) ?>/bplo/prices-current.php">Current Prices</a>
      <a href="<?= e(BASE_URL) ?>/bplo/login.php?logout=1">Sign Out</a>
    </nav>
  </header>
  <main class="container">
    <div class="bplo-history-header">
      <h1>City-Wide Price History</h1>
      <p>Review station price changes, posting times, responsible managers, and submitted board evidence.</p>
    </div>

    <?php if (!empty($errors)): ?>
      <div class="alert alert-danger">
        <strong>Check the selected filters:</strong>
        <ul style="margin: 6px 0 0; padding-left: 18px;">
          <?php foreach ($errors as $error): ?>
            <li><?= e($error) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <section class="card" aria-labelledby="city-price-history-heading">
      <div class="dash-card-header">
        <div>
          <h2 class="card-title" id="city-price-history-heading">Published Price Records</h2>
          <span class="text-muted" style="font-size: 0.82rem;">
            <?= e((string) $totalRecords) ?> record(s)<?= $totalRecords > 0 ? ' · newest first' : '' ?>
          </span>
        </div>
      </div>

      <form class="bplo-history-filters" method="get" action="<?= e(BASE_URL) ?>/bplo/prices-history.php">
        <div class="form-group">
          <label class="form-label" for="station_id">Station</label>
          <select class="form-control" id="station_id" name="station_id">
            <option value="">All stations</option>
            <?php foreach ($stations as $stationRow): ?>
              <option value="<?= e((string) $stationRow['id']) ?>" <?= $stationFilter === (int) $stationRow['id'] ? 'selected' : '' ?>>
                <?= e($stationRow['station_name']) ?> — <?= e($stationRow['barangay']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label" for="fuel_type_id">Fuel Type</label>
          <select class="form-control" id="fuel_type_id" name="fuel_type_id">
            <option value="">All fuel types</option>
            <?php foreach ($fuelTypes as $fuelType): ?>
              <option value="<?= e((string) $fuelType['id']) ?>" <?= $fuelTypeFilter === (int) $fuelType['id'] ? 'selected' : '' ?>>
                <?= e($fuelType['name']) ?> (<?= e($fuelType['code']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label" for="date_from">Submitted From</label>
          <input class="form-control" type="date" id="date_from" name="date_from" value="<?= e($dateFrom) ?>">
        </div>
        <div class="form-group">
          <label class="form-label" for="date_to">Submitted To</label>
          <input class="form-control" type="date" id="date_to" name="date_to" value="<?= e($dateTo) ?>">
        </div>
        <div class="history-filter-actions">
          <button class="btn btn-primary" type="submit">Apply Filters</button>
          <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/prices-history.php">Clear</a>
        </div>
      </form>

      <?php if (empty($historyRows)): ?>
        <div class="empty-state">No price updates match these filters. Try changing the selected station, fuel type, or date range.</div>
      <?php else: ?>
        <div class="activity-table-wrap">
          <table class="table activity-table bplo-price-history-table">
            <thead>
              <tr>
                <th>Station</th>
                <th>Fuel Type</th>
                <th>Previous Price</th>
                <th>New Price / Change</th>
                <th>Effective</th>
                <th>Submitted / Published</th>
                <th>Manager</th>
                <th>Evidence</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($historyRows as $record): ?>
                <?php
                  $change = $record['price_change'] === null ? null : (float) $record['price_change'];
                  if ($change === null) {
                      $changeLabel = 'Initial price';
                      $changeClass = 'history-change-neutral';
                  } elseif ($change > 0) {
                      $changeLabel = '▲ +' . formatPeso($change);
                      $changeClass = 'price-delta-up';
                  } elseif ($change < 0) {
                      $changeLabel = '▼ -' . formatPeso(abs($change));
                      $changeClass = 'price-delta-down';
                  } else {
                      $changeLabel = 'No change';
                      $changeClass = 'history-change-neutral';
                  }
                ?>
                <tr>
                  <td>
                    <strong><?= e($record['station_name']) ?></strong>
                    <div class="activity-action-detail"><?= e($record['barangay']) ?></div>
                  </td>
                  <td>
                    <strong><?= e($record['fuel_name']) ?></strong>
                    <span class="fuel-code"><?= e($record['fuel_code']) ?></span>
                    <?php if ((int) $record['is_current'] === 1): ?>
                      <span class="badge badge-success">Current</span>
                    <?php endif; ?>
                    <?php if (!empty($record['notes'])): ?>
                      <div class="activity-action-detail"><?= e($record['notes']) ?></div>
                    <?php endif; ?>
                  </td>
                  <td><?= $record['previous_price'] === null ? '—' : e(formatPeso($record['previous_price'])) ?></td>
                  <td>
                    <strong><?= e(formatPeso($record['price'])) ?>/L</strong>
                    <div class="<?= e($changeClass) ?> history-change-label"><?= e($changeLabel) ?></div>
                  </td>
                  <td><?= e(date('M j, Y · g:i A', strtotime((string) $record['effective_at']))) ?></td>
                  <td><?= e(date('M j, Y · g:i:s A', strtotime((string) $record['created_at']))) ?></td>
                  <td>
                    <?= e($record['manager_name'] ?: 'Manager unavailable') ?>
                    <?php if ($record['updated_by_account_id'] !== null): ?>
                      <div class="activity-action-detail">Account #<?= e((string) $record['updated_by_account_id']) ?></div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if (!empty($record['board_photo_path'])): ?>
                      <a class="btn btn-secondary btn-xs" href="<?= e(BASE_URL) ?>/bplo/prices-history.php?evidence=<?= e((string) $record['id']) ?>" target="_blank" rel="noopener">View Photo</a>
                    <?php else: ?>
                      <span class="text-muted">None</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <?php if ($totalPages > 1): ?>
          <nav class="history-pagination" aria-label="Price history pages">
            <span class="text-muted">Page <?= e((string) $currentPage) ?> of <?= e((string) $totalPages) ?></span>
            <div>
              <?php if ($currentPage > 1): ?>
                <?php $paginationQuery['page'] = $currentPage - 1; ?>
                <a class="btn btn-secondary btn-xs" href="<?= e(BASE_URL) ?>/bplo/prices-history.php?<?= e(http_build_query($paginationQuery)) ?>">Previous</a>
              <?php endif; ?>
              <?php if ($currentPage < $totalPages): ?>
                <?php $paginationQuery['page'] = $currentPage + 1; ?>
                <a class="btn btn-secondary btn-xs" href="<?= e(BASE_URL) ?>/bplo/prices-history.php?<?= e(http_build_query($paginationQuery)) ?>">Next</a>
              <?php endif; ?>
            </div>
          </nav>
        <?php endif; ?>
      <?php endif; ?>
    </section>
  </main>
</body>
</html>
