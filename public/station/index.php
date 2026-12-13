<?php
/**
 * Gasoline Station Portal — Station Dashboard
 * Displays Station Overview, Current Fuel Prices, Last Price Update,
 * Recent Station Activities, and BPLO/System Notifications.
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/station_hours.php';
require_once __DIR__ . '/_layout.php';

$station = requireStation();
$stationId = (int) $station['station_id'];
$accountId = (int) $station['account_id'];

$pdo = getDB();
ensureStationHoursColumns($pdo);

// Handle inline notification mark-as-read actions
if (isPost()) {
    $action = (string) ($_POST['action'] ?? '');
    $token = $_POST['csrf_token'] ?? null;

    if (!verifyCsrfToken($token)) {
        setFlash('danger', 'Security token expired. Please try again.');
        redirect(BASE_URL . '/station/index.php');
    }

    if ($action === 'mark_read') {
        $notifId = (int) ($_POST['notification_id'] ?? 0);
        if ($notifId > 0) {
            $markStmt = $pdo->prepare(
                'UPDATE notifications
                 SET is_read = 1
                 WHERE id = :id
                   AND recipient_type = \'station\'
                   AND recipient_id = :station_id'
            );
            $markStmt->execute([
                ':id'         => $notifId,
                ':station_id' => $stationId,
            ]);
            setFlash('success', 'Notification marked as read.');
        }
        redirect(BASE_URL . '/station/index.php');
    }

    if ($action === 'mark_all_read') {
        $markAllStmt = $pdo->prepare(
            'UPDATE notifications
             SET is_read = 1
             WHERE recipient_type = \'station\'
               AND recipient_id = :station_id
               AND is_read = 0'
        );
        $markAllStmt->execute([':station_id' => $stationId]);
        setFlash('success', 'All notifications marked as read.');
        redirect(BASE_URL . '/station/index.php');
    }
}

$flash = getFlash();

// 1. Station Overview (fresh from DB for live status & manager details)
$overviewStmt = $pdo->prepare(
    "SELECT
        gs.id,
        gs.station_name,
        gs.brand,
        gs.permit_number,
        gs.barangay,
        gs.address,
        gs.contact_number,
        gs.operating_hours,
        gs.operating_status,
        gs.temporary_operating_hours,
        gs.temporary_operating_status,
        gs.temporary_hours_starts_at,
        gs.temporary_hours_ends_at,
        gs.emergency_closed,
        gs.emergency_closed_at,
        gs.stock_status,
        sa.id AS account_id,
        sa.full_name AS manager_name,
        sa.email AS manager_email,
        sa.last_login_at
     FROM gasoline_stations gs
     INNER JOIN station_accounts sa ON sa.station_id = gs.id
     WHERE gs.id = :station_id
       AND sa.id = :account_id
     LIMIT 1"
);
$overviewStmt->execute([
    ':station_id' => $stationId,
    ':account_id' => $accountId,
]);
$overview = $overviewStmt->fetch();

if (!$overview) {
    logoutPortalSession('station_user');
    redirect(BASE_URL . '/station/login.php');
}

$operatingState = stationOperatingState($overview);
$overview = array_merge($overview, $operatingState);
$temporaryHoursActive = $operatingState['is_temporary_hours_active'];

// Keep session snapshot aligned with current DB profile
$_SESSION['station_user']['station_name'] = $overview['station_name'];
$_SESSION['station_user']['brand'] = $overview['brand'];
$_SESSION['station_user']['barangay'] = $overview['barangay'];
$_SESSION['station_user']['full_name'] = $overview['manager_name'];
$station = $_SESSION['station_user'];

// Clean display name for manager (strips optional trailing "(Station)" label used in seed data)
$managerDisplayName = trim((string) preg_replace('/\s*\([^)]*\)\s*$/', '', (string) $overview['manager_name']));
if ($managerDisplayName === '') {
    $managerDisplayName = (string) $overview['manager_name'];
}

// 2. Current Prices of All Fuel Types
$fuelMetaStmt = $pdo->prepare(
    'SELECT
        ft.id AS fuel_type_id,
        ft.code,
        ft.name,
        ft.sort_order,
        COALESCE(sft.is_offered, 0) AS is_offered,
        COALESCE(sft.stock_status, \'available\') AS fuel_stock_status
     FROM fuel_types ft
     LEFT JOIN station_fuel_types sft
       ON sft.fuel_type_id = ft.id AND sft.station_id = :station_id
     WHERE ft.is_active = 1
     ORDER BY COALESCE(sft.is_offered, 0) DESC, ft.sort_order ASC, ft.id ASC'
);
$fuelMetaStmt->execute([':station_id' => $stationId]);
$fuelTypesList = $fuelMetaStmt->fetchAll();

$currentPriceStmt = $pdo->prepare(
    'SELECT fuel_type_id, price, previous_price, price_change, effective_at, notes
     FROM fuel_prices
     WHERE station_id = :station_id
       AND is_current = 1
     ORDER BY effective_at DESC, id DESC'
);
$currentPriceStmt->execute([':station_id' => $stationId]);
$currentPricesByFuel = [];
foreach ($currentPriceStmt->fetchAll() as $cpRow) {
    $fid = (int) $cpRow['fuel_type_id'];
    if (!isset($currentPricesByFuel[$fid])) {
        $currentPricesByFuel[$fid] = $cpRow;
    }
}

$fuelPrices = [];
foreach ($fuelTypesList as $ftRow) {
    $fid = (int) $ftRow['fuel_type_id'];
    $cp = $currentPricesByFuel[$fid] ?? null;
    $fuelPrices[] = [
        'fuel_type_id'      => $fid,
        'code'              => $ftRow['code'],
        'name'              => $ftRow['name'],
        'sort_order'        => $ftRow['sort_order'],
        'is_offered'        => $ftRow['is_offered'],
        'fuel_stock_status' => $ftRow['fuel_stock_status'],
        'price'             => $cp['price'] ?? null,
        'previous_price'    => $cp['previous_price'] ?? null,
        'price_change'      => $cp['price_change'] ?? null,
        'effective_at'      => $cp['effective_at'] ?? null,
        'notes'             => $cp['notes'] ?? null,
    ];
}

// 3. Last Price Update (most recent effective_at across station's fuel_prices)
$lastUpdateStmt = $pdo->prepare(
    'SELECT MAX(effective_at) AS last_effective_at, MAX(created_at) AS last_created_at
     FROM fuel_prices
     WHERE station_id = :station_id'
);
$lastUpdateStmt->execute([':station_id' => $stationId]);
$lastUpdateRow = $lastUpdateStmt->fetch();

$lastUpdateRaw = $lastUpdateRow['last_effective_at'] ?? null;
$lastUpdateFormatted = 'No price updates yet';
$lastUpdateRelative = 'Publish opening fuel prices to appear on the public board';
$daysSinceUpdate = null;
$isOutdated = true;

if (!empty($lastUpdateRaw)) {
    $lastTs = strtotime((string) $lastUpdateRaw);
    if ($lastTs !== false) {
        $lastUpdateFormatted = date('M j, Y · g:i A', $lastTs);
        $diffSeconds = max(0, time() - $lastTs);
        $daysSinceUpdate = (int) floor($diffSeconds / 86400);
        $isOutdated = $daysSinceUpdate > OUTDATED_DAYS_DEFAULT;

        if ($daysSinceUpdate === 0) {
            $hoursAgo = (int) floor($diffSeconds / 3600);
            $lastUpdateRelative = $hoursAgo <= 1 ? 'Updated within the last hour' : "Updated {$hoursAgo} hours ago";
        } elseif ($daysSinceUpdate === 1) {
            $lastUpdateRelative = 'Updated 1 day ago';
        } else {
            $lastUpdateRelative = "Updated {$daysSinceUpdate} days ago";
        }
    }
}

// 4. Recent Activities (activity_logs + fallback/supplement from recent fuel_prices updates)
$activityStmt = $pdo->prepare(
    'SELECT action, details, created_at
     FROM activity_logs
     WHERE actor_type = \'station\'
       AND actor_id = :account_id
     ORDER BY created_at DESC, id DESC
     LIMIT 8'
);
$activityStmt->execute([':account_id' => $accountId]);
$rawLogs = $activityStmt->fetchAll();

$actionLabels = [
    'price_published'       => 'Fuel Price Updated',
    'PRICE_PUBLISHED'       => 'Fuel Price Updated',
    'STATION_LOGIN_SUCCESS' => 'Manager Signed In',
    'STATION_LOGIN_FAILED'  => 'Failed Sign-In Attempt',
    'PROFILE_UPDATED'       => 'Station Profile Updated',
    'STOCK_HOURS_UPDATED'   => 'Stock & Operating Hours Updated',
    'FUEL_TYPES_UPDATED'    => 'Fuel Types Updated',
    'ONBOARDING_COMPLETED'  => 'Station Onboarding Completed',
    'PASSWORD_CHANGED'      => 'Account Password Changed',
    'CLARIFICATION_REPLIED' => 'BPLO Clarification Submitted',
];

$formatAuditValue = static function (mixed $value): string {
    if ($value === null || $value === '') {
        return 'Not set';
    }

    $value = (string) $value;
    $statusLabels = [
        'available' => 'Available',
        'low' => 'Low Stock',
        'out_of_stock' => 'Out of Stock',
        'open' => 'Open',
        'limited' => 'Limited',
        'closed' => 'Closed',
    ];
    if (isset($statusLabels[$value])) {
        return $statusLabels[$value];
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) === 1) {
        return date('M j, Y · g:i A', strtotime($value));
    }

    return $value;
};
$formatAuditDetails = static function (string $details) use ($formatAuditValue): string {
    $changes = json_decode($details, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($changes) || $changes === []) {
        return $details;
    }

    $formatted = [];
    foreach ($changes as $field => $change) {
        if (
            !is_string($field)
            || !is_array($change)
            || !array_key_exists('from', $change)
            || !array_key_exists('to', $change)
        ) {
            return $details;
        }

        if ($field === 'Overall fuel availability') {
            $field = 'Overall stock';
        } elseif (str_starts_with($field, 'Fuel availability: ')) {
            $field = substr($field, strlen('Fuel availability: ')) . ' stock';
        }

        $formatted[] = $field . ': '
            . $formatAuditValue($change['from'])
            . ' → '
            . $formatAuditValue($change['to']);
    }

    return implode(' · ', $formatted);
};

$recentActivities = [];
$hasLoggedPriceUpdate = false;

foreach ($rawLogs as $log) {
    $code = (string) $log['action'];
    if (stripos($code, 'price') !== false) {
        $hasLoggedPriceUpdate = true;
    }
    $label = $actionLabels[$code] ?? ucwords(strtolower(str_replace('_', ' ', $code)));
    $recentActivities[] = [
        'timestamp' => (string) $log['created_at'],
        'activity'  => $label,
        'details'   => $formatAuditDetails((string) ($log['details'] ?? '')),
        'manager'   => $managerDisplayName,
    ];
}

// If no price audit log rows exist yet (e.g., freshly seeded DB), include recent fuel_prices postings
if (!$hasLoggedPriceUpdate) {
    $fpActivityStmt = $pdo->prepare(
        'SELECT
            fp.price,
            fp.price_change,
            fp.effective_at,
            fp.notes,
            ft.name AS fuel_name,
            ft.code AS fuel_code,
            sa.full_name AS actor_name
         FROM fuel_prices fp
         INNER JOIN fuel_types ft ON ft.id = fp.fuel_type_id
         LEFT JOIN station_accounts sa ON sa.id = fp.updated_by_account_id
         WHERE fp.station_id = :station_id
         ORDER BY fp.effective_at DESC, fp.id DESC
         LIMIT 6'
    );
    $fpActivityStmt->execute([':station_id' => $stationId]);

    foreach ($fpActivityStmt->fetchAll() as $fpRow) {
        $actorRaw = (string) ($fpRow['actor_name'] ?? $managerDisplayName);
        $actorClean = trim((string) preg_replace('/\s*\([^)]*\)\s*$/', '', $actorRaw));
        $deltaText = $fpRow['price_change'] !== null
            ? sprintf(' (%+.2f)', (float) $fpRow['price_change'])
            : '';
        $noteText = !empty($fpRow['notes']) ? ' · ' . $fpRow['notes'] : '';

        $recentActivities[] = [
            'timestamp' => (string) $fpRow['effective_at'],
            'activity'  => 'Fuel Price Posted — ' . (string) $fpRow['fuel_name'],
            'details'   => sprintf('%s set to %s/L%s%s', (string) $fpRow['fuel_code'], formatPeso($fpRow['price']), $deltaText, $noteText),
            'manager'   => $actorClean !== '' ? $actorClean : $managerDisplayName,
        ];
    }

    usort($recentActivities, static function (array $a, array $b): int {
        return strtotime($b['timestamp']) <=> strtotime($a['timestamp']);
    });
    $recentActivities = array_slice($recentActivities, 0, 8);
}

// 5. Notifications (BPLO announcements, confirmations, reminders, clarification requests, discrepancy alerts)
$unreadCount = stationUnreadCount($pdo, $stationId);

$notifStmt = $pdo->prepare(
    'SELECT id, notification_type, title, message, related_report_id, is_read, created_at
     FROM notifications
     WHERE recipient_type = \'station\'
       AND recipient_id = :station_id
     ORDER BY CASE
                WHEN is_read = 0 AND notification_type IN (\'clarification_prompt\', \'discrepancy_alert\') THEN 0
                WHEN notification_type = \'weekly_reminder\' THEN 1
                ELSE 2
              END,
              created_at DESC,
              id DESC
     LIMIT 6'
);
$notifStmt->execute([':station_id' => $stationId]);
$notifications = $notifStmt->fetchAll();

// Ensure station-targeted BPLO announcements are visible even if not fanned out into notifications (e.g. baseline seed)
$existingTitles = [];
foreach ($notifications as $n) {
    $existingTitles[strtolower(trim((string) $n['title']))] = true;
}

$annStmt = $pdo->prepare(
    'SELECT id, title, body, published_at
     FROM announcements
     WHERE target_audience IN (\'stations_only\', \'all\')
       AND (target_station_id IS NULL OR target_station_id = :station_id)
     ORDER BY published_at DESC, id DESC
     LIMIT 3'
);
$annStmt->execute([':station_id' => $stationId]);

foreach ($annStmt->fetchAll() as $ann) {
    $normTitle = strtolower(trim((string) $ann['title']));
    if (!isset($existingTitles[$normTitle])) {
        $notifications[] = [
            'id'                => null,
            'notification_type' => 'announcement',
            'title'             => (string) $ann['title'],
            'message'           => (string) $ann['body'],
            'related_report_id' => null,
            'is_read'           => 1,
            'created_at'        => (string) $ann['published_at'],
        ];
    }
}

usort($notifications, static function (array $a, array $b): int {
    $aIsUrgent = empty($a['is_read'])
        && in_array($a['notification_type'], ['clarification_prompt', 'discrepancy_alert'], true);
    $bIsUrgent = empty($b['is_read'])
        && in_array($b['notification_type'], ['clarification_prompt', 'discrepancy_alert'], true);
    if ($aIsUrgent !== $bIsUrgent) {
        return $aIsUrgent ? -1 : 1;
    }

    $aIsReminder = $a['notification_type'] === 'weekly_reminder';
    $bIsReminder = $b['notification_type'] === 'weekly_reminder';
    if ($aIsReminder !== $bIsReminder) {
        return $aIsReminder ? -1 : 1;
    }
    $dateCmp = strtotime((string) $b['created_at']) <=> strtotime((string) $a['created_at']);
    if ($dateCmp !== 0) {
        return $dateCmp;
    }
    return (int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0);
});
$notifications = array_slice($notifications, 0, 6);

// Determine top banner state (urgent clarification/discrepancy -> outdated warning -> weekly reminder)
$urgentNotification = null;
foreach ($notifications as $n) {
    if (empty($n['is_read']) && in_array($n['notification_type'], ['clarification_prompt', 'discrepancy_alert'], true)) {
        $urgentNotification = $n;
        break;
    }
}

$notifMeta = [
    'announcement'         => ['label' => 'BPLO Announcement',   'class' => 'badge-info'],
    'system'               => ['label' => 'Update Confirmation', 'class' => 'badge-success'],
    'weekly_reminder'      => ['label' => 'Reminder',            'class' => 'badge-warning'],
    'clarification_prompt' => ['label' => 'BPLO Clarification Request', 'class' => 'badge-danger'],
    'discrepancy_alert'    => ['label' => 'Discrepancy Alert',   'class' => 'badge-danger'],
];

$opStatusBadge = [
    'open'    => ['label' => 'Open',    'class' => 'badge-success'],
    'limited' => ['label' => 'Limited', 'class' => 'badge-warning'],
    'closed'  => ['label' => 'Closed',  'class' => 'badge-danger'],
];
$stockStatusBadge = [
    'available'    => ['label' => 'Available',    'class' => 'badge-success'],
    'low'          => ['label' => 'Low Stock',    'class' => 'badge-warning'],
    'out_of_stock' => ['label' => 'Out of Stock', 'class' => 'badge-danger'],
];

$stationOpBadge = $opStatusBadge[$overview['operating_status']] ?? ['label' => ucfirst((string) $overview['operating_status']), 'class' => 'badge-neutral'];
$stationStockBadge = $stockStatusBadge[$overview['stock_status']] ?? ['label' => ucfirst((string) $overview['stock_status']), 'class' => 'badge-neutral'];

renderStationShellStart($station, 'Station Dashboard', 'dashboard', 'OPERATIONS', $unreadCount);
?>

<div class="page-header">
  <div class="page-eyebrow"></div>
  <h1 class="page-title">Station Dashboard</h1>
</div>

<?php if ($flash !== null): ?>
  <div class="alert alert-<?= e($flash['type'] === 'danger' ? 'danger' : ($flash['type'] === 'warning' ? 'warning' : 'success')) ?>">
    <?= e($flash['message']) ?>
  </div>
<?php endif; ?>

<?php if ($urgentNotification !== null): ?>
  <div class="reminder-banner is-danger">
    <span><?= e($urgentNotification['title']) ?> &middot; <?= e($urgentNotification['message']) ?></span>
    <a class="btn btn-secondary btn-xs" href="<?= e(BASE_URL) ?>/station/inbox.php">Review in Inbox</a>
  </div>
<?php elseif ($lastUpdateRaw === null): ?>
  <div class="reminder-banner">
    <span>Initial Price Posting Pending &middot; Post your opening pump prices so Mati City motorists can view your rates.</span>
  </div>
<?php elseif ($isOutdated): ?>
  <div class="reminder-banner">
    <span>Weekly Price Review Reminder &middot; Your posted prices are <?= e((string) $daysSinceUpdate) ?> days old (over <?= e((string) OUTDATED_DAYS_DEFAULT) ?> days). Review and confirm your pump rates.</span>
  </div>
<?php else: ?>
  <div class="reminder-banner">
    <span>Weekly Price Review Reminder &middot; Review your posted pump prices for this week.</span>
  </div>
<?php endif; ?>

<div class="action-row">
  <a class="btn btn-primary" href="<?= e(BASE_URL) ?>/station/history.php">Review Prices Now</a>
  <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/station/stock-hours.php">Update Stock &amp; Hours</a>
</div>

<!-- Station Overview & Last Price Update -->
<section class="dash-card" aria-labelledby="station-overview-heading">
  <div class="dash-card-header">
    <div class="overview-title-group">
      <h2 class="dash-card-title" id="station-overview-heading">Station Overview</h2>
      <div class="overview-status-badges" role="group" aria-label="Station live status">
        <span class="badge status-pill-emphasis <?= e($stationOpBadge['class']) ?>">Status: <?= e($stationOpBadge['label']) ?></span>
        <span class="badge status-pill-emphasis <?= e($stationStockBadge['class']) ?>">Overall Stock: <?= e($stationStockBadge['label']) ?></span>
      </div>
    </div>
    <a class="dash-card-link" href="<?= e(BASE_URL) ?>/station/profile.php">Edit Profile &rarr;</a>
  </div>

  <div class="overview-grid">
    <div class="overview-primary">
      <p>
        <strong><?= e($overview['station_name']) ?></strong> &middot;
        <?= e($overview['brand']) ?> &middot;
        Brgy. <?= e($overview['barangay']) ?>
      </p>
      <p><?= e($overview['address']) ?></p>
      <p>
        Assigned manager: <strong><?= e($managerDisplayName) ?></strong>
        (<?= e($overview['manager_email']) ?>)
        <?php if (!empty($overview['contact_number'])): ?>
          &middot; <?= e($overview['contact_number']) ?>
        <?php endif; ?>
      </p>
      <p>
        Permit No.: <strong><?= e($overview['permit_number']) ?></strong> &middot;
        Hours: <?= e($overview['operating_hours']) ?>
        <?php if ($temporaryHoursActive): ?>
          <span class="badge badge-warning">Temporary Schedule</span>
        <?php endif; ?>
      </p>
    </div>

    <div class="overview-meta-box">
      <div class="overview-meta-label">Last Price Update</div>
      <div class="overview-meta-value"><?= e($lastUpdateFormatted) ?></div>
      <div class="overview-meta-sub"><?= e($lastUpdateRelative) ?></div>
      <div style="margin-top: 8px;">
        <?php if ($lastUpdateRaw === null): ?>
          <span class="badge badge-warning">No Prices Posted</span>
        <?php elseif ($isOutdated): ?>
          <span class="badge badge-danger">Outdated (&gt;<?= e((string) OUTDATED_DAYS_DEFAULT) ?> days)</span>
        <?php else: ?>
          <span class="badge badge-success">Up to Date</span>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>

<!-- Current Prices of All Fuel Types -->
<section aria-labelledby="current-prices-heading">
  <div class="dash-card-header" style="margin-bottom: 10px;">
    <h2 class="dash-card-title" id="current-prices-heading">Current Fuel Prices</h2>
    <a class="dash-card-link" href="<?= e(BASE_URL) ?>/station/fuel-types.php">Manage Fuel Types &rarr;</a>
  </div>

  <?php if (empty($fuelPrices)): ?>
    <div class="dash-card">
      <div class="empty-state">No active fuel types are configured in the system yet.</div>
    </div>
  <?php else: ?>
    <div class="fuel-price-grid">
      <?php foreach ($fuelPrices as $fuel): ?>
        <?php
          $isOffered = !empty($fuel['is_offered']);
          $hasPrice = $fuel['price'] !== null;
          $fStock = $stockStatusBadge[$fuel['fuel_stock_status']] ?? ['label' => 'Available', 'class' => 'badge-success'];
          $delta = $fuel['price_change'] !== null ? (float) $fuel['price_change'] : null;
        ?>
        <article class="fuel-price-card<?= $isOffered ? '' : ' is-unoffered' ?>">
          <div>
            <div class="fuel-price-top">
              <span class="fuel-name"><?= e($fuel['name']) ?></span>
              <span class="fuel-code"><?= e($fuel['code']) ?></span>
            </div>

            <?php if ($hasPrice): ?>
              <div class="fuel-amount"><?= e(formatPeso($fuel['price'])) ?>/L</div>
            <?php else: ?>
              <div class="fuel-amount is-empty"><?= $isOffered ? 'Not yet posted' : 'Not offered' ?></div>
            <?php endif; ?>
          </div>

          <div class="fuel-meta">
            <?php if (!$isOffered): ?>
              <span class="badge badge-neutral">Not Offered</span>
            <?php else: ?>
              <span class="badge <?= e($fStock['class']) ?>"><?= e($fStock['label']) ?></span>
            <?php endif; ?>

            <?php if ($hasPrice && $delta !== null && abs($delta) > 0.001): ?>
              <span class="<?= $delta > 0 ? 'price-delta-up' : 'price-delta-down' ?>">
                <?= $delta > 0 ? '&#9650; +' : '&#9660; ' ?><?= e(formatPeso(abs($delta))) ?>
              </span>
            <?php elseif ($hasPrice && !empty($fuel['effective_at'])): ?>
              <span><?= e(date('M j, g:i A', strtotime((string) $fuel['effective_at']))) ?></span>
            <?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="action-row">
    <a class="btn btn-primary" href="<?= e(BASE_URL) ?>/station/prices.php">Update Price</a>
  </div>
</section>

<!-- Lower Grid: Recent Station Activities & Notifications -->
<div class="dash-lower-grid">
  <!-- Recent Activities -->
  <section class="dash-card" aria-labelledby="recent-activities-heading">
    <div class="dash-card-header">
      <h2 class="dash-card-title" id="recent-activities-heading">Recent Station Activities</h2>
      <a class="dash-card-link" href="<?= e(BASE_URL) ?>/station/history.php">View History &rarr;</a>
    </div>

    <?php if (empty($recentActivities)): ?>
      <div class="empty-state">No recent manager activities recorded yet.</div>
    <?php else: ?>
      <div class="activity-table-wrap">
        <table class="table activity-table">
          <thead>
            <tr>
              <th>Timestamp</th>
              <th>Activity</th>
              <th>Manager</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($recentActivities as $act): ?>
              <tr>
                <td style="white-space: nowrap;">
                  <?= e(date('M j, Y', strtotime($act['timestamp']))) ?><br>
                  <span class="text-muted" style="font-size: 0.78rem;"><?= e(date('g:i A', strtotime($act['timestamp']))) ?></span>
                </td>
                <td>
                  <div class="activity-action-title"><?= e($act['activity']) ?></div>
                  <?php if ($act['details'] !== ''): ?>
                    <div class="activity-action-detail"><?= e($act['details']) ?></div>
                  <?php endif; ?>
                </td>
                <td><?= e($act['manager']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <!-- Notifications -->
  <section class="dash-card" aria-labelledby="notifications-heading">
    <div class="dash-card-header">
      <div style="display: flex; align-items: center; gap: 8px;">
        <h2 class="dash-card-title" id="notifications-heading">Notifications</h2>
        <?php if ($unreadCount > 0): ?>
          <span class="badge badge-info"><?= e((string) $unreadCount) ?> unread</span>
        <?php endif; ?>
      </div>
      <div style="display: flex; align-items: center; gap: 10px;">
        <?php if ($unreadCount > 0): ?>
          <form method="post" action="" style="margin: 0;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="mark_all_read">
            <button type="submit" class="btn btn-secondary btn-xs">Mark All Read</button>
          </form>
        <?php endif; ?>
        <a class="dash-card-link" href="<?= e(BASE_URL) ?>/station/inbox.php">All Notifications &rarr;</a>
      </div>
    </div>

    <?php if (empty($notifications)): ?>
      <div class="empty-state">No BPLO notices, reminders, or alerts right now.</div>
    <?php else: ?>
      <div class="notif-list">
        <?php foreach ($notifications as $notif): ?>
          <?php
            $type = (string) $notif['notification_type'];
            $meta = $notifMeta[$type] ?? ['label' => 'Notice', 'class' => 'badge-neutral'];
            $isUnread = empty($notif['is_read']);
          ?>
          <article class="notif-item<?= $isUnread ? ' is-unread' : '' ?>">
            <div class="notif-item-header">
              <span class="badge <?= e($meta['class']) ?>"><?= e($meta['label']) ?></span>
              <?php if ($isUnread): ?>
                <span class="badge badge-neutral">Unread</span>
              <?php endif; ?>
            </div>
            <h3 class="notif-item-title"><?= e($notif['title']) ?></h3>
            <p class="notif-item-body"><?= nl2br(e($notif['message'])) ?></p>
            <div class="notif-item-footer">
              <span><?= e(date('M j, Y · g:i A', strtotime((string) $notif['created_at']))) ?></span>
              <div style="display: flex; align-items: center; gap: 8px;">
                <?php if ($type === 'clarification_prompt' || $type === 'discrepancy_alert'): ?>
                  <a href="<?= e(BASE_URL) ?>/station/inbox.php">Respond in Inbox</a>
                <?php endif; ?>
                <?php if ($isUnread && !empty($notif['id'])): ?>
                  <form method="post" action="" style="margin: 0;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="mark_read">
                    <input type="hidden" name="notification_id" value="<?= e((string) $notif['id']) ?>">
                    <button type="submit" class="btn btn-secondary btn-xs">Mark Read</button>
                  </form>
                <?php endif; ?>
              </div>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>

<?php
renderStationShellEnd();
