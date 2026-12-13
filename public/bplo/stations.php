<?php
/**
 * BPLO Portal — Module 2.2: Station Records
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

use Bplo\Preferences\BploPortalPreferences;

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/station_hours.php';

$bploUser = requireBplo();
$pdo = getDB();
ensureStationHoursColumns($pdo);

$pageTitle = 'Station Records';
$activeNav = 'stations';

if (isset($_GET['clear'])) {
    BploPortalPreferences::setTableFilter('stations', []);
    redirect(BASE_URL . '/bplo/stations.php');
}

$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = (string) ($_GET['account_status'] ?? 'all');
$onboardingFilter = (string) ($_GET['onboarding'] ?? 'all');

// Restore from the admin's saved cookie preference when no explicit ?-filters are given
// (PHP Cookie Management: setcookie() / $_COOKIE with HttpOnly, SameSite=Lax).
$cookieFilters = BploPortalPreferences::getTableFilter('stations');
$hasExplicitFilter = isset($_GET['account_status']) || isset($_GET['onboarding']) || isset($_GET['search']);
if (!$hasExplicitFilter && $cookieFilters !== []) {
    $statusFilter = $cookieFilters['account_status'] ?? 'all';
    $onboardingFilter = $cookieFilters['onboarding'] ?? 'all';
    $search = $cookieFilters['search'] ?? '';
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
            gs.operating_hours, gs.operating_status,
            gs.temporary_operating_hours, gs.temporary_operating_status,
            gs.temporary_hours_starts_at, gs.temporary_hours_ends_at,
            gs.emergency_closed, gs.emergency_closed_at,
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
foreach ($stations as &$stationRow) {
    $stationRow = array_merge($stationRow, stationOperatingState($stationRow));
}
unset($stationRow);

require __DIR__ . '/_layout_top.php';
?>
  <div class="bplo-card">
    <div class="bplo-card-header">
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
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/stations.php?clear=1">Clear</a>
      <?php endif; ?>
    </form>

    <?php if ($stations === []): ?>
      <div class="bplo-empty-state">No stations match the current filters.</div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="bplo-table" style="table-layout: auto; width: 100%; word-break: break-word;">
          <thead>
            <tr>
              <th style="width:18%; padding: 16px 14px 16px 20px; vertical-align: middle;">Station</th>
              <th style="width:21%; padding: 16px 14px; vertical-align: middle;">Barangay &amp; Address</th>
              <th style="width:13%; padding: 16px 14px; vertical-align: middle; white-space: nowrap;">Contact Number</th>
              <th style="width:16%; padding: 16px 14px; vertical-align: middle;">Offered Fuel Types</th>
              <th style="width:9%; padding: 16px 14px; vertical-align: middle; white-space: nowrap;">Status</th>
              <th style="width:11%; padding: 16px 14px; vertical-align: middle; white-space: nowrap;">Onboarding</th>
              <th style="width:9%; padding: 16px 20px 16px 14px; vertical-align: middle; white-space: nowrap; text-align: right;">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($stations as $s): ?>
              <tr style="vertical-align: middle;">
                <td style="padding: 16px 14px 16px 20px; vertical-align: middle;"><strong><?= e($s['station_name']) ?></strong></td>
                <td style="padding: 16px 14px; vertical-align: middle;"><?= e($s['barangay']) ?>, <?= e($s['address']) ?></td>
                <td style="padding: 16px 14px; vertical-align: middle; white-space: nowrap;"><?= e($s['contact_number']) ?></td>
                <td style="padding: 16px 14px; vertical-align: middle;"><?= e($s['fuel_types'] ?? '—') ?></td>
                <td style="padding: 16px 14px; vertical-align: middle; white-space: nowrap;">
                  <span class="bplo-badge <?= (int) $s['is_active'] === 1 ? 'badge-active' : 'badge-inactive' ?>">
                    <?= (int) $s['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                  </span>
                  <?php if ((int) $s['is_active'] === 1): ?>
                    <span class="bplo-badge <?= $s['operating_status'] === 'open' ? 'badge-active' : ($s['operating_status'] === 'limited' ? 'badge-under-review' : 'badge-outdated') ?>">
                      <?= !empty($s['is_emergency_closed']) ? 'Emergency Closure' : ($s['operating_status'] === 'open' ? 'Open now' : ($s['operating_status'] === 'limited' ? 'Limited' : 'Closed now')) ?>
                    </span>
                  <?php endif; ?>
                </td>
                <td style="padding: 16px 14px; vertical-align: middle; white-space: nowrap;">
                  <span class="bplo-badge <?= (int) $s['onboarding_completed'] === 1 ? 'badge-active' : 'badge-inactive' ?>">
                    <?= (int) $s['onboarding_completed'] === 1 ? 'Onboarded' : 'Pending' ?>
                  </span>
                </td>
                <td style="padding: 16px 20px 16px 14px; vertical-align: middle; white-space: nowrap; text-align: right;">
                  <a class="btn btn-secondary" href="<?= e(BASE_URL . '/bplo/station-profile.php?id=' . (int) $s['id']) ?>">View Station</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
<?php require __DIR__ . '/_layout_bottom.php'; ?>
