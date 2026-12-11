<?php
/**
 * Behavioral Pattern — Concrete Observer (DiscrepancyAuditObserver)
 * Records discrepancy report submissions and BPLO investigation status transitions
 * into the activity_logs audit table via logActivity().
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Behavioral;

final class DiscrepancyAuditObserver extends DiscrepancyObserver
{
    private const SUBMISSION_EVENTS = [
        'discrepancy_submitted',
        'report_submitted',
        'submitted',
        'created',
    ];

    private const STATUS_EVENTS = [
        'status_changed',
        'discrepancy_status_changed',
        'bplo_status_updated',
        'status_updated',
    ];

    private const ALLOWED_BPLO_STATUSES = [
        'Submitted',
        'Under Review',
        'Contacted Station',
        'Resolved',
        'Referred to DOE',
        'Dismissed',
        'pending',
        'under_review',
        'clarification_requested',
        'verified',
        'resolved',
        'dismissed',
    ];

    /**
     * Record discrepancy submissions and BPLO status changes in activity_logs.
     *
     * @param string               $event
     * @param array<string, mixed> $reportData
     */
    public function update(string $event, array $reportData): void
    {
        if (!function_exists('logActivity')) {
            require_once dirname(__DIR__, 3) . '/includes/audit_logger.php';
        }

        $normalizedEvent = strtolower(trim($event));
        $referenceCode = trim((string) ($reportData['reference_code'] ?? 'UNKNOWN'));
        $stationId = (int) ($reportData['station_id'] ?? 0);

        if (in_array($normalizedEvent, self::SUBMISSION_EVENTS, true)) {
            $actorType = (string) ($reportData['actor_type'] ?? 'motorist');
            $actorId = (int) ($reportData['actor_id'] ?? $reportData['motorist_id'] ?? 0);
            $fuelName = trim((string) ($reportData['fuel_name'] ?? 'Fuel'));
            $reportedPrice = (float) ($reportData['reported_price'] ?? 0.0);
            $postedPrice = (float) ($reportData['posted_price'] ?? 0.0);

            $details = sprintf(
                'Discrepancy report %s submitted for station #%d (%s: reported PHP %.2f vs posted PHP %.2f)',
                $referenceCode,
                $stationId,
                $fuelName !== '' ? $fuelName : 'Fuel',
                $reportedPrice,
                $postedPrice
            );

            logActivity($this->pdo, $actorType, $actorId, 'discrepancy_submitted', $details);
            return;
        }

        $status = trim((string) ($reportData['new_status'] ?? $reportData['status'] ?? ''));
        if (in_array($normalizedEvent, self::STATUS_EVENTS, true) || in_array($status, self::ALLOWED_BPLO_STATUSES, true)) {
            $actorType = 'bplo_user';
            $actorId = (int) ($reportData['actor_id'] ?? $reportData['bplo_user_id'] ?? 0);
            $previousStatus = trim((string) ($reportData['previous_status'] ?? ''));
            $notes = trim((string) ($reportData['notes'] ?? $reportData['bplo_notes'] ?? ''));

            $transition = $previousStatus !== ''
                ? sprintf('%s -> %s', $previousStatus, $status !== '' ? $status : 'Updated')
                : ($status !== '' ? $status : 'Updated');

            $details = sprintf(
                'Discrepancy report %s (station #%d) status updated: %s%s',
                $referenceCode,
                $stationId,
                $transition,
                $notes !== '' ? ' | Notes: ' . $notes : ''
            );

            logActivity($this->pdo, $actorType, $actorId, 'discrepancy_status_updated', $details);
        }
    }
}
