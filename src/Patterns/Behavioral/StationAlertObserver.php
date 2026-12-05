<?php
/**
 * Behavioral Pattern — Concrete Observer (StationAlertObserver)
 * Dispatches a sanitized discrepancy alert to the target station via notifyStationDiscrepancy().
 * Privacy guarantee: motorist identity is NEVER forwarded to the station notification.
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Behavioral;

final class StationAlertObserver extends DiscrepancyObserver
{
    private const SUBMISSION_EVENTS = [
        'discrepancy_submitted',
        'report_submitted',
        'submitted',
        'created',
    ];

    /**
     * Notify the target gasoline station when a new price discrepancy report is submitted.
     *
     * @param string               $event
     * @param array<string, mixed> $reportData
     */
    public function update(string $event, array $reportData): void
    {
        $normalizedEvent = strtolower(trim($event));
        if (!in_array($normalizedEvent, self::SUBMISSION_EVENTS, true)) {
            return;
        }

        $stationId = (int) ($reportData['station_id'] ?? 0);
        $reportId = (int) ($reportData['report_id'] ?? $reportData['id'] ?? 0);
        $referenceCode = trim((string) ($reportData['reference_code'] ?? ''));
        $fuelName = trim((string) ($reportData['fuel_name'] ?? 'Fuel'));
        $reportedPrice = (float) ($reportData['reported_price'] ?? 0.0);
        $postedPrice = (float) ($reportData['posted_price'] ?? 0.0);

        if ($stationId <= 0 || $reportId <= 0 || $referenceCode === '') {
            return;
        }

        if (!function_exists('notifyStationDiscrepancy')) {
            require_once dirname(__DIR__, 3) . '/includes/notifications.php';
        }

        // Only pass sanitized pricing & reference fields — never motorist identity.
        notifyStationDiscrepancy(
            $this->pdo,
            $stationId,
            $reportId,
            $referenceCode,
            $fuelName !== '' ? $fuelName : 'Fuel',
            $reportedPrice,
            $postedPrice
        );
    }
}
