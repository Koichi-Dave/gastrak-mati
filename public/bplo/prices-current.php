<?php
/**
 * BPLO Portal — Module 3.1: Current Fuel Prices
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

use Bplo\Preferences\BploPortalPreferences;

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/fuel_price_history.php';
require_once dirname(__DIR__, 2) . '/includes/upload_helper.php';

$bploUser = requireBplo();
$pdo = getDB();
ensureFuelPriceHistoryColumns($pdo);

if (isset($_GET['board_photo_price_id'])) {
    $priceId = filter_input(INPUT_GET, 'board_photo_price_id', FILTER_VALIDATE_INT);
    if ($priceId === false || $priceId === null || $priceId <= 0) {
        http_response_code(400);
        exit('Invalid price ID.');
    }
    $photoStmt = $pdo->prepare(
        'SELECT COALESCE(NULLIF(fp.board_photo_path, \'\'), gs.board_photo_path) AS board_photo_path
         FROM fuel_prices fp
         INNER JOIN gasoline_stations gs ON gs.id = fp.station_id
         WHERE fp.id = :id
         LIMIT 1'
    );
    $photoStmt->execute([':id' => $priceId]);
    streamStoredBoardPhoto((string) ($photoStmt->fetchColumn() ?: ''));
}

$pageTitle = 'Current Fuel Prices';
$activeNav = 'prices-current';

$outdatedDays = (int) (defined('OUTDATED_DAYS_DEFAULT') ? OUTDATED_DAYS_DEFAULT : 7);
$cutoffDate = (new DateTimeImmutable())->modify('-' . $outdatedDays . ' days')->format('Y-m-d H:i:s');

if (isset($_GET['clear'])) {
    BploPortalPreferences::setTableFilter('prices-current', []);
    redirect(BASE_URL . '/bplo/prices-current.php');
}

// Filters: explicit ?-parameters win; otherwise restore from the admin's
// saved cookie preference (PHP Cookie Management: setcookie() / $_COOKIE).
$cookieFilters = BploPortalPreferences::getTableFilter('prices-current');
$hasExplicitFilter = isset($_GET['fuel_type']) || isset($_GET['price_status']) || isset($_GET['search']);

if (!$hasExplicitFilter && $cookieFilters !== []) {
    $fuelFilter = $cookieFilters['fuel_type'] ?? 'all';
    $priceStatusFilter = $cookieFilters['price_status'] ?? 'all';
    $searchFilter = $cookieFilters['search'] ?? '';
} else {
    $fuelFilter = (string) ($_GET['fuel_type'] ?? 'all');
    $priceStatusFilter = (string) ($_GET['price_status'] ?? 'all');
    $searchFilter = trim((string) ($_GET['search'] ?? ''));
}

// Build conditions with UNIQUE named placeholders (PDO::ATTR_EMULATE_PREPARES = false)
$conditions = ['gs.is_active = 1 AND gs.onboarding_completed = 1', 'sft.is_offered = 1', 'ft.is_active = 1', 'fp.is_current = 1'];
$params = [];

if ($fuelFilter !== 'all') {
    $conditions[] = 'ft.id = :fuel_type_id';
    $params[':fuel_type_id'] = (int) $fuelFilter;
}
if ($priceStatusFilter === 'updated') {
    $conditions[] = 'fp.created_at >= :cutoff_date';
    $params[':cutoff_date'] = $cutoffDate;
} elseif ($priceStatusFilter === 'outdated') {
    $conditions[] = 'fp.created_at < :cutoff_date';
    $params[':cutoff_date'] = $cutoffDate;
}
if ($searchFilter !== '') {
    $conditions[] = '(gs.station_name LIKE :search_name OR gs.barangay LIKE :search_barangay OR gs.address LIKE :search_address)';
    $searchLike = '%' . $searchFilter . '%';
    $params[':search_name'] = $searchLike;
    $params[':search_barangay'] = $searchLike;
    $params[':search_address'] = $searchLike;
}

$whereSql = 'WHERE ' . implode(' AND ', $conditions);

$stmt = $pdo->prepare(
    'SELECT fp.id, fp.station_id, fp.fuel_type_id, fp.price, fp.previous_price, fp.price_change,
            fp.effective_at, fp.created_at AS submitted_at, fp.notes,
            COALESCE(NULLIF(fp.board_photo_path, \'\'), gs.board_photo_path) AS board_photo_path,
            gs.station_name, gs.barangay, gs.address,
            ft.name AS fuel_name, ft.code AS fuel_code,
            sa.full_name AS manager_name
     FROM fuel_prices fp
     INNER JOIN gasoline_stations gs ON gs.id = fp.station_id
     INNER JOIN station_fuel_types sft ON sft.station_id = fp.station_id AND sft.fuel_type_id = fp.fuel_type_id
     INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
     LEFT JOIN station_accounts sa ON sa.station_id = gs.id
     ' . $whereSql . '
     ORDER BY gs.station_name ASC, ft.name ASC'
);
$stmt->execute($params);
$currentPrices = $stmt->fetchAll();

// Remember the admin's effective filter selection as a secure preference cookie.
BploPortalPreferences::setTableFilter('prices-current', [
    'fuel_type'     => $fuelFilter,
    'price_status'  => $priceStatusFilter,
    'search'        => $searchFilter,
]);

// Fuel types for filter dropdown
$fuelTypes = $pdo->query('SELECT id, name, code FROM fuel_types WHERE is_active = 1 ORDER BY sort_order ASC, id ASC')->fetchAll();

// Per-fuel-type summary cards
$fuelSummaries = [];
foreach ($currentPrices as $p) {
    $fid = (int) $p['fuel_type_id'];
    if (!isset($fuelSummaries[$fid])) {
        $fuelSummaries[$fid] = [
            'name' => $p['fuel_name'],
            'code' => $p['fuel_code'],
            'lowest' => null, 'lowestStation' => '',
            'highest' => null, 'highestStation' => '',
            'prices' => [],
            'updated' => 0, 'outdated' => 0,
        ];
    }
    $sum = &$fuelSummaries[$fid];
    $price = (float) $p['price'];
    $isUpdated = strtotime($p['submitted_at']) >= strtotime($cutoffDate);
    if ($isUpdated) {
        $sum['updated']++;
    } else {
        $sum['outdated']++;
    }
    $sum['prices'][] = $price;
    if ($sum['lowest'] === null || $price < $sum['lowest']) {
        $sum['lowest'] = $price;
        $sum['lowestStation'] = $p['station_name'];
    }
    if ($sum['highest'] === null || $price > $sum['highest']) {
        $sum['highest'] = $price;
        $sum['highestStation'] = $p['station_name'];
    }
}
unset($sum);

require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card">
    <div class="bplo-card-header">
      </div>

    <form method="get" action="" class="bplo-toolbar" style="margin-bottom:16px; gap:8px; flex-wrap:wrap;">
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">Fuel Type</label>
        <select name="fuel_type" class="form-control" style="width:170px; display:inline-block;">
          <option value="all" <?= $fuelFilter === 'all' ? 'selected' : '' ?>>All Fuel Types</option>
          <?php foreach ($fuelTypes as $ft): ?>
            <option value="<?= (int) $ft['id'] ?>" <?= $fuelFilter == (int) $ft['id'] ? 'selected' : '' ?>><?= e($ft['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">Price Status</label>
        <select name="price_status" class="form-control" style="width:150px; display:inline-block;">
          <option value="all" <?= $priceStatusFilter === 'all' ? 'selected' : '' ?>>All</option>
          <option value="updated" <?= $priceStatusFilter === 'updated' ? 'selected' : '' ?>>Updated</option>
          <option value="outdated" <?= $priceStatusFilter === 'outdated' ? 'selected' : '' ?>>Outdated</option>
        </select>
      </div>
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">Search</label>
        <input class="form-control" type="text" name="search" value="<?= e($searchFilter) ?>" placeholder="Station name, barangay, or address" style="width:220px; display:inline-block;">
      </div>
      <button class="btn btn-primary" type="submit">Filter</button>
      <?php if ($fuelFilter !== 'all' || $priceStatusFilter !== 'all' || $searchFilter !== ''): ?>
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/prices-current.php?clear=1">Clear</a>
      <?php endif; ?>
    </form>

    <?php if ($fuelSummaries === []): ?>
      <div class="bplo-empty-state">No current fuel prices match the selected filters.</div>
    <?php else: ?>
      <?php $showCards = $fuelFilter === 'all'; ?>
      <?php if ($showCards): ?>
        <div class="bplo-kpi-grid" style="margin-bottom:20px;">
          <?php foreach ($fuelSummaries as $sum): ?>
            <?php
              $avg = array_sum($sum['prices']) / count($sum['prices']);
              $updatedCount = (int) $sum['updated'];
              $outdatedCount = (int) $sum['outdated'];
            ?>
            <div class="bplo-card" style="margin-bottom:0; padding:16px; min-width:0;">
              <h3 class="bplo-card-title" style="font-size:0.95rem; margin-top:0;"><?= e($sum['name']) ?> <span class="text-muted" style="font-size:0.75rem; font-weight:400;">(<?= e($sum['code']) ?>)</span></h3>
              <div style="display:flex; flex-wrap:wrap; gap:8px; margin-top:8px;">
                <div style="flex:1; min-width:120px;">
                  <div class="bplo-kpi-label" style="font-size:0.7rem;">Lowest</div>
                  <div class="bplo-kpi-value" style="font-size:1.2rem;"><?= e(formatPeso($sum['lowest'])) ?></div>
                  <div class="text-muted" style="font-size:0.72rem;"><?= e($sum['lowestStation']) ?></div>
                </div>
                <div style="flex:1; min-width:120px;">
                  <div class="bplo-kpi-label" style="font-size:0.7rem;">Highest</div>
                  <div class="bplo-kpi-value" style="font-size:1.2rem;"><?= e(formatPeso($sum['highest'])) ?></div>
                  <div class="text-muted" style="font-size:0.72rem;"><?= e($sum['highestStation']) ?></div>
                </div>
                <div style="flex:1; min-width:120px;">
                  <div class="bplo-kpi-label" style="font-size:0.7rem;">Citywide Avg</div>
                  <div class="bplo-kpi-value" style="font-size:1.2rem;"><?= e(formatPeso(round($avg, 2))) ?></div>
                  <div class="text-muted" style="font-size:0.72rem;"><?= (int) count($sum['prices']) ?> station(s)</div>
                </div>
                <div style="flex:1; min-width:120px;">
                  <div class="bplo-kpi-label" style="font-size:0.7rem;">Updated / Outdated</div>
                  <div class="bplo-kpi-value" style="font-size:1.2rem;">
                    <span class="bplo-badge badge-active"><?= $updatedCount ?></span>
                    <span class="bplo-badge badge-inactive"><?= $outdatedCount ?></span>
                  </div>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <div class="bplo-table-wrap">
        <table class="bplo-table table-compact">
          <thead>
            <tr>
              <th style="width:14%; white-space: nowrap;">Station Name</th>
              <th style="width:18%; white-space: nowrap;">Address / Barangay</th>
              <th style="width:9%; white-space: nowrap;">Fuel Type</th>
              <th style="width:12%; white-space: nowrap;">Latest Submitted Price</th>
              <th style="width:10%; white-space: nowrap;">Change vs. Prior</th>
              <th style="width:13%; white-space: nowrap;">Updated By (Manager)</th>
              <th style="width:12%; white-space: nowrap;">Last Updated / Effective</th>
              <th style="width:8%; white-space: nowrap;">Price Status</th>
              <th style="width:6%; white-space: nowrap;">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($currentPrices as $p): ?>
              <?php
                $isUpdated = strtotime($p['submitted_at']) >= strtotime($cutoffDate);
                $delta = $p['price_change'] !== null ? (float) $p['price_change'] : 0.0;
              ?>
              <tr>
                <td><strong><?= e($p['station_name']) ?></strong></td>
                <td><?= e($p['barangay']) ?>, <?= e($p['address']) ?></td>
                <td>
                  <strong><?= e($p['fuel_name']) ?></strong>
                  <span class="text-muted" style="font-size:0.72rem;">(<?= e($p['fuel_code']) ?>)</span>
                </td>
                <td><strong><?= e(formatPeso($p['price'])) ?></strong></td>
                <td>
                  <?php if ($p['price_change'] !== null): ?>
                    <span style="font-weight:600; color:<?= $delta >= 0 ? '#146c2e' : '#a51d24' ?>;">
                      <?= $delta >= 0 ? '+₱' : '-₱' ?> <?= e(number_format(abs($delta), 2)) ?>
                    </span>
                  <?php else: ?>
                    —
                  <?php endif; ?>
                </td>
                <td><?= e($p['manager_name'] ?? '—') ?></td>
                <td>
                  <div><?= e(date('M j, Y g:i A', strtotime($p['submitted_at']))) ?></div>
                  <div class="text-muted" style="font-size:0.72rem;">Effective: <?= e(date('M j, Y', strtotime($p['effective_at']))) ?></div>
                </td>
                <td>
                  <span class="bplo-badge <?= $isUpdated ? 'badge-active' : 'badge-inactive' ?>">
                    <?= $isUpdated ? 'Updated' : 'Outdated' ?>
                  </span>
                </td>
                <td>
                  <div style="display:flex; gap:4px; flex-wrap:wrap;">
                    <a class="btn btn-secondary" href="<?= e(BASE_URL . '/bplo/station-profile.php?id=' . (int) $p['station_id']) ?>" style="font-size:0.75rem; padding:3px 8px;">View Profile</a>
                    <?php if (!empty($p['board_photo_path']) && resolveStoredBoardPhoto((string) $p['board_photo_path']) !== null): ?>
                      <button class="btn btn-secondary" type="button" style="font-size:0.75rem; padding:3px 8px;" onclick="showPhoto('<?= e(BASE_URL . '/bplo/prices-current.php?board_photo_price_id=' . (int) $p['id']) ?>', '<?= e($p['station_name']) ?> - <?= e($p['fuel_name']) ?>')">View Photo</button>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <div id="photoModal" style="display:none; position:fixed; z-index:200; left:0; top:0; width:100%; height:100%; background-color:rgba(0,0,0,0.7); align-items:center; justify-content:center;">
    <div style="background:#fff; padding:20px; border-radius:6px; max-width:90vw; max-height:90vh; display:flex; flex-direction:column; align-items:center;">
      <button onclick="closePhoto()" style="align-self:flex-end; background:none; border:none; font-size:1.5rem;">&times;</button>
      <h3 style="margin-top:0;">Price Board Photo</h3>
      <img id="photoImg" src="" alt="Price board" style="max-width:600px; max-height:400px; border:1px solid var(--bplo-border); border-radius:4px;">
      <p id="photoCap" style="margin-top:10px; font-size:0.85rem; color:var(--bplo-muted);"></p>
    </div>
  </div>

  <script>
    function showPhoto(src, caption) {
      document.getElementById('photoImg').src = src;
      document.getElementById('photoCap').textContent = caption;
      document.getElementById('photoModal').style.display = 'flex';
    }
    function closePhoto() {
      document.getElementById('photoModal').style.display = 'none';
    }
  </script>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
