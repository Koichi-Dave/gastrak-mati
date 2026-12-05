<?php
/**
 * BPLO Portal — Module 7.3: Unified Cross-Portal Activity & Audit Logs
 * Owner: Developer 3 (Dave)
 *
 * Read-only, append-only audit trail across BPLO, Station, Motorist, and System actors.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$bploUser = requireBplo();
$pdo = getDB();

// Inspect station_accounts columns for manager_name vs full_name compatibility
$saColsStmt = $pdo->query('SHOW COLUMNS FROM `station_accounts`');
$saCols = $saColsStmt
    ? array_map(static fn(array $c): string => strtolower((string) $c['Field']), $saColsStmt->fetchAll())
    : [];
$saNameCol = in_array('manager_name', $saCols, true) ? 'manager_name' : 'full_name';

// Filters (GET)
$actorFilter = strtolower(trim((string) ($_GET['actor_type'] ?? '')));
$allowedActorFilters = ['', 'bplo_user', 'station_account', 'motorist', 'system', 'bplo', 'station'];
if (!in_array($actorFilter, $allowedActorFilters, true)) {
    $actorFilter = '';
}
// Normalize legacy aliases into canonical filter options
if ($actorFilter === 'bplo') {
    $actorFilter = 'bplo_user';
} elseif ($actorFilter === 'station') {
    $actorFilter = 'station_account';
}

$searchInput = trim((string) ($_GET['q'] ?? ''));

$dateFromRaw = trim((string) ($_GET['date_from'] ?? ''));
$dateToRaw = trim((string) ($_GET['date_to'] ?? ''));
$dateFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFromRaw) === 1 ? $dateFromRaw : '';
$dateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateToRaw) === 1 ? $dateToRaw : '';

$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;

// Build WHERE clause with unique named PDO placeholders (EMULATE_PREPARES = false)
$whereClauses = [];
$params = [];

if ($actorFilter === 'bplo_user') {
    $whereClauses[] = "al.actor_type IN ('bplo', 'bplo_user')";
} elseif ($actorFilter === 'station_account') {
    $whereClauses[] = "al.actor_type IN ('station', 'station_account')";
} elseif ($actorFilter === 'motorist') {
    $whereClauses[] = 'al.actor_type = :actor_motorist';
    $params[':actor_motorist'] = 'motorist';
} elseif ($actorFilter === 'system') {
    $whereClauses[] = 'al.actor_type = :actor_system';
    $params[':actor_system'] = 'system';
}

if ($searchInput !== '') {
    $likeTerm = '%' . $searchInput . '%';
    $whereClauses[] = '(al.action LIKE :search_action OR al.details LIKE :search_details)';
    $params[':search_action'] = $likeTerm;
    $params[':search_details'] = $likeTerm;
}

if ($dateFrom !== '') {
    $whereClauses[] = 'al.created_at >= :date_from';
    $params[':date_from'] = $dateFrom . ' 00:00:00';
}

if ($dateTo !== '') {
    $whereClauses[] = 'al.created_at <= :date_to';
    $params[':date_to'] = $dateTo . ' 23:59:59';
}

$whereSql = $whereClauses !== [] ? ('WHERE ' . implode(' AND ', $whereClauses)) : '';

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM activity_logs al {$whereSql}");
$countStmt->execute($params);
$totalLogs = (int) $countStmt->fetchColumn();

$totalPages = max(1, (int) ceil($totalLogs / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$logsSql = "
    SELECT
        al.id,
        al.actor_type,
        al.actor_id,
        al.action,
        al.details,
        al.ip_address,
        al.created_at,
        bu.full_name AS bplo_name,
        bu.email AS bplo_email,
        sa.{$saNameCol} AS station_manager_name,
        gs.station_name AS station_name,
        mu.full_name AS motorist_name
    FROM activity_logs al
    LEFT JOIN bplo_users bu
        ON al.actor_type IN ('bplo', 'bplo_user') AND bu.id = al.actor_id
    LEFT JOIN station_accounts sa
        ON al.actor_type IN ('station', 'station_account') AND sa.id = al.actor_id
    LEFT JOIN gasoline_stations gs
        ON gs.id = sa.station_id
    LEFT JOIN motorist_users mu
        ON al.actor_type = 'motorist' AND mu.id = al.actor_id
    {$whereSql}
    ORDER BY al.created_at DESC, al.id DESC
    LIMIT :limit_rows OFFSET :offset_rows
";

$logsStmt = $pdo->prepare($logsSql);
foreach ($params as $key => $val) {
    $logsStmt->bindValue($key, $val, PDO::PARAM_STR);
}
$logsStmt->bindValue(':limit_rows', $perPage, PDO::PARAM_INT);
$logsStmt->bindValue(':offset_rows', $offset, PDO::PARAM_INT);
$logsStmt->execute();
$logs = $logsStmt->fetchAll();

$buildPageUrl = static function (int $targetPage) use ($actorFilter, $searchInput, $dateFrom, $dateTo): string {
    $query = array_filter([
        'actor_type' => $actorFilter !== '' ? $actorFilter : null,
        'q'          => $searchInput !== '' ? $searchInput : null,
        'date_from'  => $dateFrom !== '' ? $dateFrom : null,
        'date_to'    => $dateTo !== '' ? $dateTo : null,
        'page'       => $targetPage > 1 ? (string) $targetPage : null,
    ], static fn($v): bool => $v !== null);

    $qs = http_build_query($query);
    return BASE_URL . '/bplo/activity-logs.php' . ($qs !== '' ? '?' . $qs : '');
};

$pageTitle = 'Activity Logs';
$activeNav = 'activity-logs';
require __DIR__ . '/_layout_top.php';
?>

<div class="bplo-info-banner" role="note">
  <strong>Read-Only Audit Trail:</strong> System activity records across BPLO, Station, and Motorist portals are
  append-only and cannot be edited or deleted.
</div>

<!-- Filter Bar -->
<section class="bplo-card">
  <div class="bplo-card-header">
    <h2 class="bplo-card-title">Filter Audit Records</h2>
    <span class="text-muted"><?= e((string) $totalLogs) ?> matching record(s)</span>
  </div>

  <form method="get" action="">
    <div class="bplo-filter-row">
      <div class="form-group" style="margin-bottom:0;">
        <label class="form-label" for="actor_type">Actor Type</label>
        <select class="form-control" id="actor_type" name="actor_type">
          <option value="" <?= $actorFilter === '' ? 'selected' : '' ?>>All</option>
          <option value="bplo_user" <?= $actorFilter === 'bplo_user' ? 'selected' : '' ?>>bplo_user (BPLO Admin)</option>
          <option value="station_account" <?= $actorFilter === 'station_account' ? 'selected' : '' ?>>station_account (Station)</option>
          <option value="motorist" <?= $actorFilter === 'motorist' ? 'selected' : '' ?>>motorist (Motorist)</option>
          <option value="system" <?= $actorFilter === 'system' ? 'selected' : '' ?>>system (Automated)</option>
        </select>
      </div>

      <div class="form-group" style="margin-bottom:0;">
        <label class="form-label" for="q">Search Action / Details</label>
        <input
          class="form-control"
          type="text"
          id="q"
          name="q"
          value="<?= e($searchInput) ?>"
          placeholder="Keyword in action or details..."
        >
      </div>

      <div class="form-group" style="margin-bottom:0;">
        <label class="form-label" for="date_from">Date From</label>
        <input
          class="form-control"
          type="date"
          id="date_from"
          name="date_from"
          value="<?= e($dateFrom) ?>"
        >
      </div>

      <div class="form-group" style="margin-bottom:0;">
        <label class="form-label" for="date_to">Date To</label>
        <input
          class="form-control"
          type="date"
          id="date_to"
          name="date_to"
          value="<?= e($dateTo) ?>"
        >
      </div>

      <div class="bplo-inline-actions">
        <button class="btn btn-primary" type="submit">Apply Filters</button>
        <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/bplo/activity-logs.php">Reset</a>
      </div>
    </div>
  </form>
</section>

<!-- Append-Only Audit Log Table (viewport-fit, no horizontal scroll) -->
<section class="bplo-card">
  <div class="bplo-card-header">
    <h2 class="bplo-card-title">Unified Cross-Portal Audit Log</h2>
    <span class="text-muted">Page <?= e((string) $page) ?> of <?= e((string) $totalPages) ?></span>
  </div>

  <?php if ($logs === []): ?>
    <div class="bplo-empty-state">No activity log entries matched the selected filters.</div>
  <?php else: ?>
    <div style="border:1px solid var(--bplo-border); border-radius:6px; overflow:hidden; background:#fff;">
      <table class="bplo-table-logs">
        <thead>
          <tr>
            <th style="width:16%;">Timestamp</th>
            <th style="width:22%;">Actor</th>
            <th style="width:18%;">Action</th>
            <th style="width:32%;">Details</th>
            <th style="width:12%;">IP Address</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($logs as $log): ?>
            <?php
              $rawActorType = (string) ($log['actor_type'] ?? 'system');
              $actorId = (int) ($log['actor_id'] ?? 0);

              $badgeClass = 'badge-inactive';
              $actorTypeLabel = $rawActorType;
              $actorResolved = 'System';

              if ($rawActorType === 'bplo' || $rawActorType === 'bplo_user') {
                  $badgeClass = 'badge-submitted';
                  $actorTypeLabel = 'bplo_user';
                  $name = trim((string) ($log['bplo_name'] ?? ''));
                  $actorResolved = $name !== '' ? "{$name} (#{$actorId})" : "BPLO Admin #{$actorId}";
              } elseif ($rawActorType === 'station' || $rawActorType === 'station_account') {
                  $badgeClass = 'badge-under-review';
                  $actorTypeLabel = 'station_account';
                  $mgr = trim((string) ($log['station_manager_name'] ?? ''));
                  $st = trim((string) ($log['station_name'] ?? ''));
                  $actorResolved = $mgr !== '' ? "{$mgr} (#{$actorId})" : "Station Account #{$actorId}";
                  if ($st !== '') {
                      $actorResolved .= ' — ' . $st;
                  }
              } elseif ($rawActorType === 'motorist') {
                  $badgeClass = 'badge-active';
                  $actorTypeLabel = 'motorist';
                  $mName = trim((string) ($log['motorist_name'] ?? ''));
                  $actorResolved = $mName !== '' ? "{$mName} (#{$actorId})" : "Motorist #{$actorId}";
              } else {
                  $actorTypeLabel = 'system';
                  $actorResolved = $actorId > 0 ? "System (#{$actorId})" : 'System';
              }
            ?>
            <tr>
              <td>
                <div><?= e(date('M j, Y', strtotime((string) $log['created_at']))) ?></div>
                <div class="text-muted" style="font-size:0.78rem;">
                  <?= e(date('g:i:s A', strtotime((string) $log['created_at']))) ?>
                </div>
              </td>
              <td>
                <span class="bplo-badge <?= e($badgeClass) ?>"><?= e($actorTypeLabel) ?></span>
                <div style="margin-top:4px; font-weight:600; font-size:0.84rem;">
                  <?= e($actorResolved) ?>
                </div>
              </td>
              <td>
                <strong><?= e((string) $log['action']) ?></strong>
              </td>
              <td>
                <?= !empty($log['details']) ? e((string) $log['details']) : '<span class="text-muted">—</span>' ?>
              </td>
              <td>
                <code><?= e((string) ($log['ip_address'] ?? '—')) ?></code>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($totalPages > 1): ?>
      <div class="bplo-pagination">
        <span>Showing <?= e((string) ($offset + 1)) ?>–<?= e((string) min($totalLogs, $offset + count($logs))) ?> of <?= e((string) $totalLogs) ?> entries</span>
        <div class="bplo-inline-actions">
          <?php if ($page > 1): ?>
            <a class="bplo-btn-sm" href="<?= e($buildPageUrl($page - 1)) ?>">&laquo; Previous</a>
          <?php endif; ?>
          <?php if ($page < $totalPages): ?>
            <a class="bplo-btn-sm" href="<?= e($buildPageUrl($page + 1)) ?>">Next &raquo;</a>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/_layout_bottom.php'; ?>
