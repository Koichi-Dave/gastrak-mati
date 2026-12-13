<?php
/**
 * Gasoline Station Portal — Notifications & Announcements
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/discrepancy_status.php';
require_once __DIR__ . '/_layout.php';

$station = requireStation();
$stationId = (int) $station['station_id'];
$pdo = getDB();
ensureDiscrepancySchema($pdo);
$errors = [];

if (isPost()) {
    $action = (string) ($_POST['action'] ?? '');
    $token = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null;

    if (!verifyCsrfToken($token)) {
        $errors[] = 'Your security token expired. Please refresh the page and try again.';
    } elseif ($action === 'mark_read') {
        $notificationId = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT);
        if ($notificationId === false || $notificationId <= 0) {
            $errors[] = 'Select a valid notification to mark as read.';
        } else {
            $markReadStmt = $pdo->prepare(
                'UPDATE notifications
                 SET is_read = 1
                 WHERE id = :notification_id
                   AND recipient_type = \'station\'
                   AND recipient_id = :station_id
                   AND is_read = 0'
            );
            $markReadStmt->execute([
                ':notification_id' => $notificationId,
                ':station_id' => $stationId,
            ]);
            setFlash('success', $markReadStmt->rowCount() > 0
                ? 'Notification marked as read.'
                : 'That notification is already read or no longer available.');
            redirect(BASE_URL . '/station/inbox.php');
        }
    } elseif ($action === 'mark_all_read') {
        $markAllReadStmt = $pdo->prepare(
            'UPDATE notifications
             SET is_read = 1
             WHERE recipient_type = \'station\'
               AND recipient_id = :station_id
               AND is_read = 0'
        );
        $markAllReadStmt->execute([':station_id' => $stationId]);
        setFlash('success', sprintf('%d notification(s) marked as read.', $markAllReadStmt->rowCount()));
        redirect(BASE_URL . '/station/inbox.php');
    } else {
        $errors[] = 'The requested inbox action is not supported.';
    }
}

$filter = (string) ($_GET['filter'] ?? 'all');
if (!in_array($filter, ['all', 'unread', 'read'], true)) {
    $filter = 'all';
}

$where = [
    'n.recipient_type = \'station\'',
    'n.recipient_id = :station_id',
];
$params = [':station_id' => $stationId];
if ($filter === 'unread') {
    $where[] = 'n.is_read = 0';
} elseif ($filter === 'read') {
    $where[] = 'n.is_read = 1';
}
$whereSql = implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications n WHERE {$whereSql}");
$countStmt->execute($params);
$totalNotifications = (int) $countStmt->fetchColumn();

$pageSize = 25;
$totalPages = max(1, (int) ceil($totalNotifications / $pageSize));
$requestedPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$currentPage = $requestedPage === false || $requestedPage < 1 ? 1 : min($requestedPage, $totalPages);
$offset = ($currentPage - 1) * $pageSize;

$notificationStmt = $pdo->prepare(
    "SELECT
        n.id,
        n.notification_type,
        n.title,
        n.message,
        n.related_report_id,
        n.is_read,
        n.created_at,
        r.reference_code,
        r.reported_price,
        r.posted_price,
        r.status AS report_status,
        r.closure_reason,
        r.created_at AS report_created_at,
        ft.name AS fuel_name,
        ft.code AS fuel_code
     FROM notifications n
     LEFT JOIN price_discrepancy_reports r
       ON r.id = n.related_report_id
      AND r.station_id = n.recipient_id
     LEFT JOIN fuel_types ft ON ft.id = r.fuel_type_id
     WHERE {$whereSql}
     ORDER BY
       CASE
         WHEN n.is_read = 0 AND n.notification_type IN ('clarification_prompt', 'discrepancy_alert') THEN 0
         WHEN n.is_read = 0 THEN 1
         ELSE 2
       END,
       n.created_at DESC,
       n.id DESC
     LIMIT :limit OFFSET :offset"
);
foreach ($params as $name => $value) {
    $notificationStmt->bindValue($name, $value, PDO::PARAM_INT);
}
$notificationStmt->bindValue(':limit', $pageSize, PDO::PARAM_INT);
$notificationStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$notificationStmt->execute();
$notifications = $notificationStmt->fetchAll();

$unreadCount = stationUnreadCount($pdo, $stationId);
$allCountStmt = $pdo->prepare(
    'SELECT COUNT(*)
     FROM notifications
     WHERE recipient_type = \'station\'
       AND recipient_id = :station_id'
);
$allCountStmt->execute([':station_id' => $stationId]);
$allCount = (int) $allCountStmt->fetchColumn();
$readCount = $allCount - $unreadCount;

$announcementStmt = $pdo->prepare(
    'SELECT a.id, a.title, a.body AS message, a.published_at AS created_at
     FROM announcements a
     WHERE a.target_audience IN (\'stations_only\', \'all\')
       AND (a.target_station_id IS NULL OR a.target_station_id = :station_id)
       AND NOT EXISTS (
           SELECT 1
           FROM notifications n
           WHERE n.recipient_type = \'station\'
             AND n.recipient_id = :notification_station_id
             AND n.notification_type = \'announcement\'
             AND n.title = a.title
             AND n.message = a.body
       )
     ORDER BY a.published_at DESC, a.id DESC'
);
$announcementStmt->execute([
    ':station_id' => $stationId,
    ':notification_station_id' => $stationId,
]);
$archivedAnnouncements = $announcementStmt->fetchAll();

$stationReportsStmt = $pdo->prepare(
    'SELECT
        r.id,
        r.reference_code,
        r.reported_price,
        r.posted_price,
        r.status,
        r.closure_reason,
        COALESCE(
            (
                SELECT n.message
                FROM notifications n
                WHERE n.related_report_id = r.id
                  AND n.recipient_type = \'station\'
                  AND n.recipient_id = r.station_id
                  AND n.notification_type = \'clarification_prompt\'
                ORDER BY n.created_at DESC, n.id DESC
                LIMIT 1
            ),
            CASE WHEN r.status = \'Contacted Station\' THEN r.bplo_notes END
        ) AS bplo_instructions,
        r.resolved_at,
        r.created_at,
        ft.name AS fuel_name,
        ft.code AS fuel_code
     FROM price_discrepancy_reports r
     INNER JOIN fuel_types ft ON ft.id = r.fuel_type_id
     WHERE r.station_id = :station_id
     ORDER BY r.created_at DESC, r.id DESC
     LIMIT 50'
);
$stationReportsStmt->execute([':station_id' => $stationId]);
$stationDiscrepancyReports = $stationReportsStmt->fetchAll();

$flash = getFlash();
$notificationMeta = [
    'announcement' => ['label' => 'BPLO Announcement', 'class' => 'badge-info'],
    'system' => ['label' => 'Price Update Confirmation', 'class' => 'badge-success'],
    'weekly_reminder' => ['label' => 'Weekly Reminder', 'class' => 'badge-warning'],
    'clarification_prompt' => ['label' => 'BPLO Clarification Request', 'class' => 'badge-danger'],
    'discrepancy_alert' => ['label' => 'Consumer Discrepancy Alert', 'class' => 'badge-danger'],
];
$reportStatusMeta = [
    DISCREPANCY_STATUS_SUBMITTED         => ['label' => DISCREPANCY_STATUS_SUBMITTED,         'class' => 'badge-warning'],
    DISCREPANCY_STATUS_UNDER_REVIEW      => ['label' => DISCREPANCY_STATUS_UNDER_REVIEW,      'class' => 'badge-info'],
    DISCREPANCY_STATUS_CONTACTED_STATION => ['label' => DISCREPANCY_STATUS_CONTACTED_STATION, 'class' => 'badge-warning'],
    DISCREPANCY_STATUS_RESOLVED          => ['label' => DISCREPANCY_STATUS_RESOLVED,          'class' => 'badge-success'],
    DISCREPANCY_STATUS_REFERRED_TO_DOE   => ['label' => DISCREPANCY_STATUS_REFERRED_TO_DOE,   'class' => 'badge-info'],
    DISCREPANCY_STATUS_DISMISSED         => ['label' => DISCREPANCY_STATUS_DISMISSED,         'class' => 'badge-neutral'],
];
$filterLabels = [
    'all' => 'All',
    'unread' => 'Unread',
    'read' => 'Previously Received',
];

renderStationShellStart($station, 'Notifications & Announcements', 'inbox', 'STATION', $unreadCount);
?>

<div class="page-header">
  <div class="page-eyebrow"></div>
  <h1 class="page-title">Notifications &amp; Announcements</h1>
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
    <strong>Unable to update notifications:</strong>
    <ul style="margin: 6px 0 0; padding-left: 18px;">
      <?php foreach ($errors as $error): ?>
        <li><?= e($error) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<section class="dash-card" aria-labelledby="station-inbox-heading">
  <div class="dash-card-header inbox-heading">
    <div>
      <h2 class="dash-card-title" id="station-inbox-heading">Station Inbox</h2>
      <span class="text-muted" style="font-size: 0.82rem;">
        <?= e((string) $unreadCount) ?> unread · <?= e((string) $readCount) ?> previously received
      </span>
    </div>
    <?php if ($unreadCount > 0): ?>
      <form method="post" action="<?= e(BASE_URL) ?>/station/inbox.php" style="margin: 0;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="mark_all_read">
        <button type="submit" class="btn btn-secondary btn-xs">Mark All Read</button>
      </form>
    <?php endif; ?>
  </div>

  <nav class="inbox-filter-tabs" aria-label="Filter inbox">
    <?php foreach ($filterLabels as $filterKey => $label): ?>
      <a
        class="inbox-filter-tab<?= $filter === $filterKey ? ' is-active' : '' ?>"
        href="<?= e(BASE_URL) ?>/station/inbox.php?filter=<?= e($filterKey) ?>"
        <?= $filter === $filterKey ? 'aria-current="page"' : '' ?>
      ><?= e($label) ?><?= $filterKey === 'unread' ? ' (' . e((string) $unreadCount) . ')' : '' ?></a>
    <?php endforeach; ?>
  </nav>

  <?php if (empty($notifications)): ?>
    <div class="empty-state">No <?= e(strtolower($filterLabels[$filter])) ?> notifications found.</div>
  <?php else: ?>
    <div class="notif-list">
      <?php foreach ($notifications as $notification): ?>
        <?php
          $type = (string) $notification['notification_type'];
          $meta = $notificationMeta[$type] ?? ['label' => 'Notice', 'class' => 'badge-neutral'];
          $isUnread = (int) $notification['is_read'] === 0;
          $rawReportStatus = (string) ($notification['report_status'] ?? '');
          $reportStatus = $rawReportStatus !== '' ? normalizeDiscrepancyStatus($rawReportStatus) : '';
          $reportBadgeMeta = $reportStatus !== ''
              ? ($reportStatusMeta[$reportStatus] ?? ['label' => $reportStatus, 'class' => 'badge-neutral'])
              : null;
          $closureReason = trim((string) ($notification['closure_reason'] ?? ''));
        ?>
        <article class="notif-item<?= $isUnread ? ' is-unread' : '' ?>">
          <div class="notif-item-header">
            <span class="badge <?= e($meta['class']) ?>"><?= e($meta['label']) ?></span>
            <div class="inbox-item-status">
              <?php if (in_array($type, ['discrepancy_alert', 'clarification_prompt'], true) && $reportBadgeMeta !== null): ?>
                <span class="badge <?= e($reportBadgeMeta['class']) ?>"><?= e($reportBadgeMeta['label']) ?></span>
              <?php endif; ?>
              <?php if ($isUnread): ?>
                <span class="badge badge-neutral">Unread</span>
              <?php else: ?>
                <span class="badge badge-success">Read</span>
              <?php endif; ?>
            </div>
          </div>
          <h3 class="notif-item-title"><?= e($notification['title']) ?></h3>
          <?php if ($type === 'clarification_prompt'): ?>
            <div class="inbox-clarification-instructions" role="note">
              <strong>BPLO Clarification / Action Instructions</strong>
              <div><?= nl2br(e($notification['message'])) ?></div>
            </div>
          <?php else: ?>
            <p class="notif-item-body"><?= nl2br(e($notification['message'])) ?></p>
          <?php endif; ?>

          <?php if (in_array($type, ['discrepancy_alert', 'clarification_prompt'], true) && $notification['related_report_id'] !== null): ?>
            <dl class="inbox-report-details">
              <?php if (!empty($notification['reference_code'])): ?>
                <div><dt>Reference</dt><dd><?= e($notification['reference_code']) ?></dd></div>
              <?php endif; ?>
              <?php if (!empty($notification['fuel_name'])): ?>
                <div><dt>Reported Fuel</dt><dd><?= e($notification['fuel_name']) ?> (<?= e($notification['fuel_code']) ?>)</dd></div>
              <?php endif; ?>
              <?php if ($notification['reported_price'] !== null): ?>
                <div><dt>Reported Price</dt><dd><?= e(formatPeso($notification['reported_price'])) ?>/L</dd></div>
              <?php endif; ?>
              <?php if ($notification['posted_price'] !== null): ?>
                <div><dt>Posted Price</dt><dd><?= e(formatPeso($notification['posted_price'])) ?>/L</dd></div>
              <?php endif; ?>
              <?php if (!empty($notification['report_created_at'])): ?>
                <div><dt>Report Submitted</dt><dd><?= e(date('M j, Y · g:i A', strtotime((string) $notification['report_created_at']))) ?></dd></div>
              <?php endif; ?>
              <?php if ($reportStatus !== ''): ?>
                <div><dt>Report Status</dt><dd><?= e($reportStatus) ?></dd></div>
              <?php endif; ?>
            </dl>
            <?php if ($reportStatus === DISCREPANCY_STATUS_DISMISSED && $closureReason !== ''): ?>
              <div class="inbox-closure-reason" role="note">
                <strong>BPLO Dismissal / Closure Reason</strong>
                <div><?= nl2br(e($closureReason)) ?></div>
              </div>
            <?php endif; ?>
            <p class="inbox-privacy-note">Consumer identity and contact information are not shown in this station notification.</p>
          <?php endif; ?>

          <div class="notif-item-footer">
            <span>Received <?= e(date('M j, Y · g:i A', strtotime((string) $notification['created_at']))) ?></span>
            <?php if ($isUnread): ?>
              <form method="post" action="<?= e(BASE_URL) ?>/station/inbox.php" style="margin: 0;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="mark_read">
                <input type="hidden" name="notification_id" value="<?= e((string) $notification['id']) ?>">
                <button type="submit" class="btn btn-secondary btn-xs">Mark Read</button>
              </form>
            <?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
    </div>

    <?php if ($totalPages > 1): ?>
      <nav class="history-pagination" aria-label="Inbox pages">
        <span class="text-muted">Page <?= e((string) $currentPage) ?> of <?= e((string) $totalPages) ?></span>
        <div>
          <?php if ($currentPage > 1): ?>
            <a class="btn btn-secondary btn-xs" href="<?= e(BASE_URL) ?>/station/inbox.php?<?= e(http_build_query(['filter' => $filter, 'page' => $currentPage - 1])) ?>">Previous</a>
          <?php endif; ?>
          <?php if ($currentPage < $totalPages): ?>
            <a class="btn btn-secondary btn-xs" href="<?= e(BASE_URL) ?>/station/inbox.php?<?= e(http_build_query(['filter' => $filter, 'page' => $currentPage + 1])) ?>">Next</a>
          <?php endif; ?>
        </div>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</section>

<section class="dash-card station-reports-card" aria-labelledby="station-reports-heading">
  <div class="dash-card-header">
    <div>
      <h2 class="dash-card-title" id="station-reports-heading">Discrepancy Reports Against Your Station</h2>
      <span class="text-muted" style="font-size: 0.82rem;">Read-only case statuses and BPLO clarification or dismissal notes (reporter identity remains confidential).</span>
    </div>
  </div>
  <?php if ($stationDiscrepancyReports === []): ?>
    <div class="empty-state">No consumer discrepancy reports have been recorded for your station.</div>
  <?php else: ?>
    <div class="station-reports-list">
      <?php foreach ($stationDiscrepancyReports as $sr): ?>
        <?php
          $srStatus = normalizeDiscrepancyStatus((string) $sr['status']);
          $srMeta = $reportStatusMeta[$srStatus] ?? ['label' => $srStatus, 'class' => 'badge-neutral'];
          $srClosure = trim((string) ($sr['closure_reason'] ?? ''));
          $srBploInstructions = trim((string) ($sr['bplo_instructions'] ?? ''));
        ?>
        <article class="station-report-row">
          <div class="station-report-row-head">
            <div class="station-report-row-meta">
              <strong><?= e($sr['reference_code']) ?></strong>
              <span class="badge <?= e($srMeta['class']) ?>"><?= e($srMeta['label']) ?></span>
              <span class="text-muted" style="font-size: 0.82rem;"><?= e($sr['fuel_name']) ?> (<?= e($sr['fuel_code']) ?>)</span>
            </div>
            <span class="text-muted" style="font-size: 0.78rem;">
              Submitted <?= e(date('M j, Y · g:i A', strtotime((string) $sr['created_at']))) ?>
            </span>
          </div>
          <dl class="inbox-report-details">
            <div><dt>Reported Pump Price</dt><dd><?= e(formatPeso($sr['reported_price'])) ?>/L</dd></div>
            <div><dt>Posted Online Price</dt><dd><?= e(formatPeso($sr['posted_price'])) ?>/L</dd></div>
            <div><dt>Case Status</dt><dd><?= e($srStatus) ?></dd></div>
            <?php if (!empty($sr['resolved_at'])): ?>
              <div><dt>Closed / Resolved</dt><dd><?= e(date('M j, Y · g:i A', strtotime((string) $sr['resolved_at']))) ?></dd></div>
            <?php endif; ?>
          </dl>
          <?php if ($srStatus === DISCREPANCY_STATUS_CONTACTED_STATION && $srBploInstructions !== ''): ?>
            <div class="inbox-clarification-instructions" role="note">
              <strong>Latest BPLO Clarification / Action Instructions</strong>
              <div><?= nl2br(e($srBploInstructions)) ?></div>
            </div>
          <?php endif; ?>
          <?php if ($srStatus === DISCREPANCY_STATUS_DISMISSED && $srClosure !== ''): ?>
            <div class="inbox-closure-reason" role="note">
              <strong>BPLO Dismissal / Closure Reason</strong>
              <div><?= nl2br(e($srClosure)) ?></div>
            </div>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<?php if ($archivedAnnouncements !== []): ?>
  <section class="dash-card inbox-announcement-archive" aria-labelledby="announcement-archive-heading">
    <div class="dash-card-header">
      <div>
        <h2 class="dash-card-title" id="announcement-archive-heading">Announcement Archive</h2>
        <span class="text-muted" style="font-size: 0.82rem;">Published announcements not already delivered as inbox notifications.</span>
      </div>
    </div>
    <div class="notif-list">
      <?php foreach ($archivedAnnouncements as $announcement): ?>
        <article class="notif-item">
          <div class="notif-item-header">
            <span class="badge badge-info">BPLO Announcement</span>
            <span class="badge badge-success">Read</span>
          </div>
          <h3 class="notif-item-title"><?= e($announcement['title']) ?></h3>
          <p class="notif-item-body"><?= nl2br(e($announcement['message'])) ?></p>
          <div class="notif-item-footer">
            <span>Published <?= e(date('M j, Y · g:i A', strtotime((string) $announcement['created_at']))) ?></span>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  </section>
<?php endif; ?>

<?php renderStationShellEnd(); ?>
