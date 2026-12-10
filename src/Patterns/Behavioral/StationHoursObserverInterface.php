<?php
/**
 * Behavioral Pattern — Observer contract for station-hours updates.
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Behavioral;

interface StationHoursObserverInterface
{
    /**
     * React to a station-hours event.
     *
     * @param array<string, mixed> $eventData
     */
    public function update(string $event, array $eventData): void;
}
