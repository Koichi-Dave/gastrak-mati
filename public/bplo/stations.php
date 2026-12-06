<?php
/**
 * BPLO Portal — Module 2.2: Station Records
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

use Bplo\Preferences\BploPortalPreferences;

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$bploUser = requireBplo();
$pdo = getDB();

$pageTitle = 'Station Records';
$activeNav = 'stations';

$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = (string) ($_GET['account_status'] ?? 'all');
$onboardingFilter = (string) ($_GET['onboarding'] ?? 'all');

// Restore from the admin's saved cookie preference when no explicit ?-filters are given
// (PHP Cookie Management: setcookie() / $_COOKIE with HttpOnly, SameSite=Lax).
$cookieFilters = BploPortalPreferences::getTableFilter('stations');
$cookieRestored = false;
if ($_GET['account_status'] ?? null === null) {
    $statusFilter = $cookieFilters['account_status'] ?? 'all';
    $cookieRestored = true;
}
if ($_GET['onboarding'] ?? null === null) {
    $onboardingFilter = $cookieFilters['onboarding'] ?? 'all';
    if (!isset($_GET['account_status'])) {
        $cookieRestored = true;
    }
}

$conditions = [];
$params = [];

if ($search !== '') {
    $conditions[] = '(gs.station_name LIKE :search_name OR gs.brand LIKE :search_brand OR gs.barangay LIKE :search_barangay OR gs.address LIKE :search_address)';
    $searchLike = '%' . $search . '%';
    $params[':search_name'] = $searchLike;
    $params[':search_brand'] = $searchLike;
    $params[':search_barangay'] = $searchLike;
    $params[':search_address'] = $searchLike;
}
if ($statusFilter === 'active') {
    $conditions[] = 'gs.is_active = 1';
} elseif ($statusFilter === 'inactive') {
    $conditions[] = 'gs.is_active = 0';
}
if ($onboardingFilter === 'onboarded') {
    $conditions[] = 'gs.onboarding_completed = 1';
} elseif ($onboardingFilter === 'pending') {
    $conditions[] = 'gs.onboarding_completed = 0';
}

$whereSql = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';

// Remember the admin's effective filter selection as a secure preference cookie.
BploPortalPreferences::setTableFilter('stations', [
    'account_status' => $statusFilter,
    'onboarding'     => $onboardingFilter,
    'search'         => $search,
]);

$stmt = $pdo->prepare(
    'SELECT gs.id, gs.station_name, gs.brand, gs.barangay, gs.address, gs.contact_number,
            gs.permit_number, gs.onboarding_completed, gs.is_active,
            sa.full_name AS manager_name,
            (SELECT GROUP_CONCAT(ft.name ORDER BY ft.sort_order SEPARATOR \', \')
             FROM station_fuel_types sft
             INNER JOIN fuel_types ft ON ft.id = sft.fuel_type_id
             WHERE sft.station_id = gs.id AND sft.is_offered = 1 AND ft.is_active = 1) AS fuel_types
     FROM gasoline_stations gs
     LEFT JOIN station_accounts sa ON sa.station_id = gs.id
     ' . $whereSql . '
     ORDER BY gs.station_name ASC'
);
$stmt->execute($params);
$stations = $stmt->fetchAll();

require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Station Records</h2>
      <?php if ($cookieRestored): ?>
        <span class="bplo-badge badge-submitted" style="font-size:0.7rem; margin-left:8px;">
          Filter restored from your saved preference (cookie)
        </span>
      <?php endif; ?>
    </div>

    <form method="get" action="" class="bplo-toolbar" style="margin-bottom:16px; gap:8px;">
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">Search</label>
        <input class="form-control" type="text" name="search" value="<?= e($search) ?>" placeholder="Station name, brand, or address" style="width:260px; display:inline-block;">
      </div>
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">Status</label>
        <select name="account_status" class="form-control" style="width:140px; display:inline-block;">
          <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All</option>
          <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
          <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
        </select>
      </div>
      <div class="form-group" style="display:inline-flex; align-items:center; gap:8px; margin:0;">
        <label class="form-label" style="margin:0; font-size:0.85rem;">Onboarding</label>
        <select name="onboarding" class="form-control" style="width:160px; display:inline-block;">
          <option value="all" <?= $onboardingFilter === 'all' ? 'selected' : '' ?>>All</option>
          <option value="onboarded" <?= $onboardingFilter === 'onboarded' ? 'selected' : '' ?>>Onboarded</option>
          <option value="pending" <?= $onboardingFilter === 'pending' ? 'selected' : '' ?>>Pending Onboarding</option>
        </select>
      </div>
      <button class="btn btn-primary" type="submit">Filter</button>
      <?php if ($search !== '' || $statusFilter !== 'all' || $onboardingFilter !== 'all'): ?>
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/stations.php">Clear</a>
      <?php endif; ?>
    </form>

    <?php if ($stations === []): ?>
      <div class="bplo-empty-state">No stations match the current filters.</div>
    <?php else: ?>
      <div class="table-responsive" style="overflow-x: auto;">
        <table class="bplo-table">
          <thead>
            <tr>
              <th>Station</th>
              <th>Brand</th>
              <th>Barangay &amp; Address</th>
              <th>Contact Number</th>
              <th>Operator</th>
              <th>Offered Fuel Types</th>
              <th>Account Status</th>
              <th>Onboarding</th>
              <th style="width:160px;">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($stations as $s): ?>
              <tr>
                <td><strong><?= e($s['station_name']) ?></strong></td>
                <td><?= e($s['brand']) ?></td>
                <td><?= e($s['barangay']) ?>, <?= e($s['address']) ?></td>
                <td><?= e($s['contact_number']) ?></td>
                <td><?= e($s['manager_name'] ?? '—') ?></td>
                <td><?= e($s['fuel_types'] ?? '—') ?></td>
                <td>
                  <span class="bplo-badge <?= (int) $s['is_active'] === 1 ? 'badge-active' : 'badge-inactive' ?>">
                    <?= (int) $s['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                  </span>
                </td>
                <td>
                  <span class="bplo-badge <?= (int) $s['onboarding_completed'] === 1 ? 'badge-active' : 'badge-inactive' ?>">
                    <?= (int) $s['onboarding_completed'] === 1 ? 'Onboarded' : 'Pending' ?>
                  </span>
                </td>
                <td>
                  <a class="btn btn-secondary" href="<?= e(BASE_URL . '/bplo/station-profile.php?id=' . (int) $s['id']) ?>">View Station Profile</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
