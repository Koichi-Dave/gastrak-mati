<?php
/**
 * Gasoline Station Portal — Price History & Audit Trail
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/fuel_price_history.php';
require_once __DIR__ . '/_layout.php';

$station = requireStation();
$stationId = (int) $station['station_id'];
$pdo = getDB();
ensureFuelPriceHistoryColumns($pdo);

if (isset($_GET['evidence'])) {
    $priceId = filter_var($_GET['evidence'], FILTER_VALIDATE_INT);
    if ($priceId === false || $priceId <= 0) {
        http_response_code(404);
        exit('Evidence not found.');
    }

    $evidenceStmt = $pdo->prepare(
        'SELECT board_photo_path
         FROM fuel_prices
         WHERE id = :price_id
           AND station_id = :station_id
         LIMIT 1'
    );
    $evidenceStmt->execute([
        ':price_id' => $priceId,
        ':station_id' => $stationId,
    ]);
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

function isValidPriceHistoryDate(string $value): bool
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

$fuelTypesStmt = $pdo->prepare(
    'SELECT DISTINCT ft.id, ft.name, ft.code, ft.sort_order
     FROM fuel_prices fp
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
     WHERE fp.station_id = :station_id
     ORDER BY ft.sort_order ASC, ft.name ASC'
);
$fuelTypesStmt->execute([':station_id' => $stationId]);
$historyFuelTypes = $fuelTypesStmt->fetchAll();

$errors = [];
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
$validDateFrom = $dateFrom === '' || isValidPriceHistoryDate($dateFrom);
$validDateTo = $dateTo === '' || isValidPriceHistoryDate($dateTo);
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

$where = ['fp.station_id = :station_id'];
$params = [':station_id' => $stationId];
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
        COALESCE(NULLIF(fp.updated_by_name, ''), sa.full_name) AS manager_name
     FROM fuel_prices fp
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
     LEFT JOIN station_accounts sa ON sa.id = fp.updated_by_account_id
     WHERE {$whereSql}
     ORDER BY fp.created_at DESC, fp.id DESC
     LIMIT :limit OFFSET :offset"
);
foreach ($params as $name => $value) {
    $historyStmt->bindValue($name, $value, $name === ':station_id' || $name === ':fuel_type_id' ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$historyStmt->bindValue(':limit', $pageSize, PDO::PARAM_INT);
$historyStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$historyStmt->execute();
$historyRows = $historyStmt->fetchAll();

$flash = getFlash();
$unreadCount = stationUnreadCount($pdo, $stationId);
$paginationQuery = [
    'fuel_type_id' => $fuelTypeInput,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
];
$paginationQuery = array_filter($paginationQuery, static fn (string $value): bool => $value !== '');

renderStationShellStart($station, 'Price History & Audit Trail', 'history', 'INSIGHTS', $unreadCount);
?>

<div class="page-header">
  <div class="page-eyebrow">STATION / PRICE HISTORY</div>
  <h1 class="page-title">Price History &amp; Audit Trail</h1>
  <p class="page-subtitle">
    Review published fuel prices, price changes, effective and submission times, responsible managers, and uploaded board evidence.
  </p>
</div>

<?php if ($flash !== null): ?>
  <div class="alert alert-<?= e($flash['type'] === 'danger' ? 'danger' : ($flash['type'] === 'warning' ? 'warning' : 'success')) ?>">
    <?= e($flash['message']) ?>
  </div>
<?php endif; ?>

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

<section class="dash-card" aria-labelledby="price-history-heading">
  <div class="dash-card-header">
    <div>
      <h2 class="dash-card-title" id="price-history-heading">Published Price Records</h2>
      <span class="text-muted" style="font-size: 0.82rem;">
        <?= e((string) $totalRecords) ?> record(s)<?= $totalRecords > 0 ? ' · newest first' : '' ?>
      </span>
    </div>
    <a class="dash-card-link" href="<?= e(BASE_URL) ?>/station/prices.php">Update Fuel Prices &rarr;</a>
  </div>

  <form class="history-filters" method="get" action="<?= e(BASE_URL) ?>/station/history.php">
    <div class="form-group">
      <label class="form-label" for="fuel_type_id">Fuel Type</label>
      <select class="form-control" id="fuel_type_id" name="fuel_type_id">
        <option value="">All fuel types</option>
        <?php foreach ($historyFuelTypes as $fuelType): ?>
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
      <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/station/history.php">Clear</a>
    </div>
  </form>

  <?php if (empty($historyRows)): ?>
    <div class="empty-state">
      No price updates match these filters. Try changing the selected fuel type or date range.
      <div style="margin-top: 10px;">
        <a class="btn btn-primary btn-xs" href="<?= e(BASE_URL) ?>/station/prices.php">Manage Fuel Prices</a>
      </div>
    </div>
  <?php else: ?>
    <div class="activity-table-wrap">
      <table class="table activity-table price-history-table">
        <thead>
          <tr>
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
                  <a class="btn btn-secondary btn-xs" href="<?= e(BASE_URL) ?>/station/history.php?evidence=<?= e((string) $record['id']) ?>" target="_blank" rel="noopener">View Photo</a>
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
            <a class="btn btn-secondary btn-xs" href="<?= e(BASE_URL) ?>/station/history.php?<?= e(http_build_query($paginationQuery)) ?>">Previous</a>
          <?php endif; ?>
          <?php if ($currentPage < $totalPages): ?>
            <?php $paginationQuery['page'] = $currentPage + 1; ?>
            <a class="btn btn-secondary btn-xs" href="<?= e(BASE_URL) ?>/station/history.php?<?= e(http_build_query($paginationQuery)) ?>">Next</a>
          <?php endif; ?>
        </div>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php renderStationShellEnd(); ?>
