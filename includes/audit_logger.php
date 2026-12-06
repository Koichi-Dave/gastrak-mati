<?php
/**
 * Audit Logger
 * Records portal and system actions to the activity_logs table.
 */

declare(strict_types=1);

/**
 * Append an audit entry to activity_logs.
 */
function logActivity(
    PDO $pdo,
    string $actorType,
    int $actorId,
    string $action,
    ?string $details = null
): bool {
    $allowedActors = ['bplo', 'bplo_user', 'station', 'motorist', 'system'];
    if (!in_array($actorType, $allowedActors, true)) {
        $actorType = 'system';
    }

    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null;

    $stmt = $pdo->prepare(
        'INSERT INTO activity_logs (actor_type, actor_id, action, details, ip_address)
         VALUES (:actor_type, :actor_id, :action, :details, :ip_address)'
    );

    return $stmt->execute([
        ':actor_type' => $actorType,
        ':actor_id'   => $actorId,
        ':action'     => substr($action, 0, 100),
        ':details'    => $details,
        ':ip_address' => $ipAddress !== null ? substr((string) $ipAddress, 0, 45) : null,
    ]);
}
