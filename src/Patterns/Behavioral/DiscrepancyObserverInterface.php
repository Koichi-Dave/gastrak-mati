<?php
/**
 * Behavioral Pattern — Observer Contract for Discrepancy Lifecycle Events
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Behavioral;

interface DiscrepancyObserverInterface
{
    /**
     * React to a discrepancy report lifecycle event (submission or BPLO status change).
     *
     * @param string               $event      Event identifier (e.g. 'discrepancy_submitted', 'status_changed')
     * @param array<string, mixed> $reportData Contextual discrepancy payload
     */
    public function update(string $event, array $reportData): void;
}
