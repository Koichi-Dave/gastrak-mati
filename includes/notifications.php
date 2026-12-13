<?php
/**
 * Notification Helpers
 * Discrepancy alerts (anonymous to motorist identity), Gmail clarification prompts,
 * weekly posting reminders, and station-only BPLO announcements.
 */

declare(strict_types=1);

/**
 * Notify a gasoline station about a reported price discrepancy.
 * Privacy rule: ONLY reported pricing/fuel details are shared — NEVER motorist identity.
 */
function notifyStationDiscrepancy(
    PDO $pdo,
    int $stationId,
    int $reportId,
    string $referenceCode,
    string $fuelName,
    float $reportedPrice,
    float $postedPrice
): bool {
    $title = sprintf('Price Discrepancy Alert (%s)', $referenceCode);
    $message = sprintf(
        'A price discrepancy was flagged for %s: reported pump price PHP %.2f vs. posted price PHP %.2f. Please verify your pump board and posted rates.',
        $fuelName,
        $reportedPrice,
        $postedPrice
    );

    $stmt = $pdo->prepare(
        'INSERT INTO notifications
            (recipient_type, recipient_id, notification_type, title, message, related_report_id, is_read, email_sent)
         VALUES
            (\'station\', :station_id, \'discrepancy_alert\', :title, :message, :report_id, 0, 0)'
    );

    return $stmt->execute([
        ':station_id' => $stationId,
        ':title'      => $title,
        ':message'    => $message,
        ':report_id'  => $reportId,
    ]);
}

/**
 * Publish a station-only BPLO announcement and fan out in-app notifications.
 * Returns the number of station notifications created.
 */
function broadcastStationAnnouncement(
    PDO $pdo,
    int $bploUserId,
    string $title,
    string $body,
    ?int $targetStationId = null
): int {
    $insertAnnouncement = $pdo->prepare(
        'INSERT INTO announcements
            (title, body, target_audience, target_station_id, created_by_bplo_id, published_at)
         VALUES
            (:title, :body, \'stations_only\', :target_station_id, :bplo_id, NOW())'
    );
    $insertAnnouncement->execute([
        ':title'             => $title,
        ':body'              => $body,
        ':target_station_id' => $targetStationId,
        ':bplo_id'           => $bploUserId,
    ]);

    if ($targetStationId !== null) {
        $stationIds = [$targetStationId];
    } else {
        $stmt = $pdo->query('SELECT id FROM gasoline_stations WHERE is_active = 1');
        $stationIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    $insertNotif = $pdo->prepare(
        'INSERT INTO notifications
            (recipient_type, recipient_id, notification_type, title, message, related_report_id, is_read, email_sent)
         VALUES
            (\'station\', :station_id, \'announcement\', :title, :message, NULL, 0, 0)'
    );

    $count = 0;
    foreach ($stationIds as $stationId) {
        if ($insertNotif->execute([
            ':station_id' => $stationId,
            ':title'      => $title,
            ':message'    => $body,
        ])) {
            $count++;
        }
    }

    return $count;
}

/**
 * Delete a station announcement and the matching notification fan-out atomically.
 *
 * @return array{id: int, title: string, notifications_deleted: int}|null
 */
function deleteStationAnnouncementAndNotifications(PDO $pdo, int $announcementId, int $bploUserId): ?array
{
    if ($pdo->inTransaction()) {
        throw new LogicException('Announcement deletion must own its database transaction.');
    }

    $pdo->beginTransaction();

    try {
        $columnsStmt = $pdo->query('SHOW COLUMNS FROM `announcements`');
        $columns = array_map(
            static fn(array $column): string => strtolower((string) $column['Field']),
            $columnsStmt->fetchAll()
        );
        $hasBody = in_array('body', $columns, true);
        $hasMessage = in_array('message', $columns, true);
        $hasPublishedAt = in_array('published_at', $columns, true);
        $hasCreatedAt = in_array('created_at', $columns, true);
        $hasTargetStation = in_array('target_station_id', $columns, true);

        if (!$hasBody && !$hasMessage) {
            throw new RuntimeException('The announcements table has no body or message column.');
        }
        if (!$hasPublishedAt && !$hasCreatedAt) {
            throw new RuntimeException('The announcements table has no publication timestamp column.');
        }

        $bodyExpression = $hasBody && $hasMessage
            ? 'COALESCE(body, message)'
            : ($hasBody ? 'body' : 'message');
        $publishedAtExpression = $hasPublishedAt && $hasCreatedAt
            ? 'COALESCE(published_at, created_at)'
            : ($hasPublishedAt ? 'published_at' : 'created_at');
        $targetStationExpression = $hasTargetStation ? 'target_station_id' : 'NULL';

        $announcementStmt = $pdo->prepare(
            'SELECT id, title, ' . $bodyExpression . ' AS body,
                    ' . $publishedAtExpression . ' AS published_at,
                    ' . $targetStationExpression . ' AS target_station_id
             FROM announcements
             WHERE id = :id
             LIMIT 1
             FOR UPDATE'
        );
        $announcementStmt->execute([':id' => $announcementId]);
        $announcement = $announcementStmt->fetch();

        if ($announcement === false) {
            $pdo->rollBack();
            return null;
        }

        $notificationSql =
            'DELETE FROM notifications
             WHERE recipient_type = \'station\'
               AND notification_type = \'announcement\'
               AND title = :title
               AND message = :message
               AND created_at >= DATE_SUB(:published_at_from, INTERVAL 1 SECOND)
               AND created_at <= DATE_ADD(:published_at_to, INTERVAL 60 SECOND)';
        $notificationParams = [
            ':title'             => (string) $announcement['title'],
            ':message'           => (string) $announcement['body'],
            ':published_at_from' => (string) $announcement['published_at'],
            ':published_at_to'   => (string) $announcement['published_at'],
        ];

        if ($hasTargetStation && $announcement['target_station_id'] !== null) {
            $notificationSql .= ' AND recipient_id = :target_station_id';
            $notificationParams[':target_station_id'] = (int) $announcement['target_station_id'];
        }

        $notificationStmt = $pdo->prepare($notificationSql);
        $notificationStmt->execute($notificationParams);
        $deletedNotifications = $notificationStmt->rowCount();

        $deleteStmt = $pdo->prepare('DELETE FROM announcements WHERE id = :id');
        $deleteStmt->execute([':id' => $announcementId]);
        if ($deleteStmt->rowCount() !== 1) {
            throw new RuntimeException('The announcement could not be deleted.');
        }

        if (!function_exists('logActivity')) {
            require_once __DIR__ . '/audit_logger.php';
        }

        $title = (string) $announcement['title'];
        if (!logActivity(
            $pdo,
            'bplo_user',
            $bploUserId,
            'Station Announcement Deleted',
            sprintf(
                'Deleted station announcement #%d ("%s") and %d matching station notification(s).',
                $announcementId,
                $title,
                $deletedNotifications
            )
        )) {
            throw new RuntimeException('Unable to write the announcement deletion audit log.');
        }

        $pdo->commit();

        return [
            'id' => $announcementId,
            'title' => $title,
            'notifications_deleted' => $deletedNotifications,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
