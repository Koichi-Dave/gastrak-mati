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
