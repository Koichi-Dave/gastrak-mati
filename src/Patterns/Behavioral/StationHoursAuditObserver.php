<?php
/**
 * Behavioral Pattern — Audit observer for station operating-hours updates.
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Behavioral;

use PDO;
use RuntimeException;

final class StationHoursAuditObserver implements StationHoursObserverInterface
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Record the committed station-hours event in the activity log.
     *
     * @param array<string, mixed> $eventData
     */
    public function update(string $event, array $eventData): void
    {
        if ($event !== 'stock_hours_updated') {
            return;
        }

        if (!function_exists('logActivity')) {
            require_once dirname(__DIR__, 3) . '/includes/audit_logger.php';
        }

        $actorId = (int) ($eventData['account_id'] ?? 0);
        $details = (string) ($eventData['details'] ?? '');
        if ($actorId <= 0 || $details === '') {
            throw new RuntimeException('Station-hours audit event is missing its actor or change details.');
        }

        if (!logActivity($this->pdo, 'station', $actorId, 'STOCK_HOURS_UPDATED', $details)) {
            throw new RuntimeException('Unable to write the station-hours activity log.');
        }
    }
}
