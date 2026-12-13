<?php
/**
 * BPLO Portal — Module 7.2: Station-Only Announcements
 * Owner: Developer 3 (Dave)
 *
 * Announcements published here are delivered exclusively to the Station Manager Portal
 * and are never exposed on the Public Motorist Portal.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 2) . '/includes/notifications.php';

$bploUser = requireBplo();
$pdo = getDB();

$colStmt = $pdo->query('SHOW COLUMNS FROM `announcements`');
$annCols = $colStmt
    ? array_map(static fn(array $c): string => strtolower((string) $c['Field']), $colStmt->fetchAll())
    : [];

$hasBodyCol = in_array('body', $annCols, true);
$hasMessageCol = in_array('message', $annCols, true);
$hasCreatedByBploCol = in_array('created_by_bplo_id', $annCols, true);
$hasCreatedByCol = in_array('created_by', $annCols, true);
$hasTargetAudienceCol = in_array('target_audience', $annCols, true);
$hasPublishedAtCol = in_array('published_at', $annCols, true);

$errors = [];
$titleInput = '';
$messageInput = '';

if (isPost()) {
    $token = $_POST['csrf_token'] ?? null;

    if (!verifyCsrfToken($token)) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    } elseif (isset($_POST['action_delete_announcement'])) {
        $announcementId = filter_var($_POST['announcement_id'] ?? null, FILTER_VALIDATE_INT);
        if ($announcementId === false || $announcementId <= 0) {
            $errors[] = 'Select a valid announcement to delete.';
        } else {
            try {
                $deletedAnnouncement = deleteStationAnnouncementAndNotifications(
                    $pdo,
                    $announcementId,
                    (int) $bploUser['id']
                );

                if ($deletedAnnouncement === null) {
                    $errors[] = 'The selected announcement was not found.';
                } else {
                    setFlash(
                        'success',
                        sprintf(
                            'Announcement "%s" deleted and removed from Station Manager portals.',
                            $deletedAnnouncement['title']
                        )
                    );
                    redirect(BASE_URL . '/bplo/announcements.php');
                }
            } catch (Throwable $e) {
                error_log('Station announcement deletion failed: ' . $e->getMessage());
                $errors[] = 'Unable to delete the announcement. No changes were saved; please try again.';
            }
        }
    } else {
        $titleInput = trim((string) ($_POST['title'] ?? ''));
        $messageInput = trim((string) ($_POST['message'] ?? ''));

        if ($titleInput === '' || strlen($titleInput) > 180) {
            $errors[] = 'Announcement title is required and must be 180 characters or fewer.';
        }
        if ($messageInput === '') {
            $errors[] = 'Announcement message is required.';
        }

        if ($errors === []) {
            $notifiedStations = 0;

            if ($hasBodyCol && $hasCreatedByBploCol && $hasTargetAudienceCol) {
                $notifiedStations = broadcastStationAnnouncement(
                    $pdo,
                    (int) $bploUser['id'],
                    $titleInput,
                    $messageInput,
                    null
                );
            } else {
                $bodyCol = $hasMessageCol ? 'message' : 'body';
                $authorCol = $hasCreatedByCol ? 'created_by' : 'created_by_bplo_id';

                $cols = ['title', $bodyCol, $authorCol];
                $vals = [':title', ':body', ':author_id'];
                if ($hasTargetAudienceCol) {
                    $cols[] = 'target_audience';
                    $vals[] = "'stations_only'";
                }
                if ($hasPublishedAtCol) {
                    $cols[] = 'published_at';
                    $vals[] = 'NOW()';
                }

                $insertStmt = $pdo->prepare(
                    sprintf('INSERT INTO announcements (%s) VALUES (%s)', implode(', ', $cols), implode(', ', $vals))
                );
                $insertStmt->execute([
                    ':title'     => $titleInput,
                    ':body'      => $messageInput,
                    ':author_id' => (int) $bploUser['id'],
                ]);
            }

            logActivity(
                $pdo,
                'bplo_user',
                (int) $bploUser['id'],
                'Station Announcement Published',
                sprintf(
                    'Published station-only announcement "%s"%s.',
                    $titleInput,
                    $notifiedStations > 0 ? " (delivered to {$notifiedStations} active station(s))" : ''
                )
            );

            $flashMsg = $notifiedStations > 0
                ? "Announcement published exclusively to {$notifiedStations} active Station Manager Portal(s)."
                : 'Announcement published exclusively to the Station Manager Portal.';
            setFlash('success', $flashMsg);
            redirect(BASE_URL . '/bplo/announcements.php');
        }
    }
}

$bodySelect = $hasBodyCol && $hasMessageCol
    ? 'COALESCE(a.body, a.message) AS body_text'
    : ($hasMessageCol ? 'a.message AS body_text' : 'a.body AS body_text');
$authorCol = $hasCreatedByBploCol ? 'created_by_bplo_id' : 'created_by';
$audienceFilter = $hasTargetAudienceCol ? "WHERE a.target_audience = 'stations_only'" : '';

$historySql = "
    SELECT
        a.id,
        a.title,
        {$bodySelect},
        a.created_at,
        " . ($hasPublishedAtCol ? 'a.published_at,' : 'a.created_at AS published_at,') . "
        bu.full_name AS author_name,
        bu.email AS author_email
    FROM announcements a
    LEFT JOIN bplo_users bu ON bu.id = a.{$authorCol}
    {$audienceFilter}
    ORDER BY a.created_at DESC, a.id DESC
";
$announcements = $pdo->query($historySql)->fetchAll();

$pageTitle = 'Station Announcements';
$activeNav = 'announcements';
require __DIR__ . '/_layout_top.php';
?>

<div class="bplo-info-banner" role="note">
  <strong>Station-Only Delivery Notice:</strong> Announcements published on this page are delivered
  <strong>exclusively to the Station Manager Portal</strong> (and station notification inboxes).
  They are <strong>never displayed</strong> on the Public Motorist Portal.
</div>

<?php if ($errors !== []): ?>
  <div class="alert alert-danger" role="alert">
    <ul style="margin:0; padding-left:18px;">
      <?php foreach ($errors as $err): ?>
        <li><?= e($err) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<section class="bplo-grid-2">
  <!-- Publish Announcement Form -->
  <div class="bplo-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Publish Station Announcement</h2>
      <span class="bplo-badge badge-submitted">Stations Only</span>
    </div>

    <form method="post" action="">
      <?= csrfField() ?>

      <div class="form-group">
        <label class="form-label" for="title">Announcement Title</label>
        <input
          class="form-control"
          type="text"
          id="title"
          name="title"
          maxlength="180"
          value="<?= e($titleInput) ?>"
          placeholder="e.g. Weekly Price Submission Deadline Reminder"
          required
        >
      </div>

      <div class="form-group">
        <label class="form-label" for="message">Message</label>
        <textarea
          class="form-control"
          id="message"
          name="message"
          rows="6"
          placeholder="Write the official BPLO advisory for Mati City gasoline station managers..."
          required
        ><?= e($messageInput) ?></textarea>
      </div>

      <div class="bplo-form-actions">
        <button class="btn btn-primary" type="submit">Publish to Station Managers</button>
      </div>
    </form>
  </div>

  <!-- Published Announcements History -->
  <div class="bplo-card">
    <div class="bplo-card-header">
      <h2 class="bplo-card-title">Published Announcements History (<?= e((string) count($announcements)) ?>)</h2>
      <span class="text-muted">Newest first</span>
    </div>

    <?php if ($announcements === []): ?>
      <div class="bplo-empty-state">No station announcements have been published yet.</div>
    <?php else: ?>
      <div>
        <?php foreach ($announcements as $item): ?>
          <article class="bplo-announcement-item">
            <div class="bplo-announcement-item-header">
              <h3 style="margin:0; font-size:0.98rem; color:var(--bplo-navy-800);">
                <?= e((string) $item['title']) ?>
              </h3>
              <div class="bplo-announcement-history-actions">
                <span class="bplo-badge badge-active">Station Portal</span>
                <form method="post" action="" class="bplo-announcement-delete-form">
                  <?= csrfField() ?>
                  <input type="hidden" name="action_delete_announcement" value="1">
                  <input type="hidden" name="announcement_id" value="<?= (int) $item['id'] ?>">
                  <button
                    class="btn btn-secondary bplo-announcement-delete-button"
                    type="submit"
                    onclick="return confirm('Delete this published announcement and remove it from all Station Manager portals?')"
                  >Delete</button>
                </form>
              </div>
            </div>

            <div class="bplo-announcement-meta">
              <span>
                Published by:
                <strong><?= e((string) ($item['author_name'] ?? 'BPLO Administrator')) ?></strong>
              </span>
              <span>&middot;</span>
              <span>
                <?= e(date('M j, Y g:i A', strtotime((string) ($item['created_at'] ?? $item['published_at'])))) ?>
              </span>
            </div>

            <p style="margin:0; font-size:0.9rem; white-space:pre-line; color:var(--bplo-text);">
              <?= e((string) ($item['body_text'] ?? '')) ?>
            </p>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php require __DIR__ . '/_layout_bottom.php'; ?>
