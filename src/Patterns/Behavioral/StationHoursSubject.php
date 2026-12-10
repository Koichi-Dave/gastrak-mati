<?php
/**
 * Behavioral Pattern — Subject for station operating-hours and stock changes.
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Behavioral;

final class StationHoursSubject
{
    /** @var array<int, StationHoursObserverInterface> */
    private array $observers = [];

    public function attach(StationHoursObserverInterface $observer): void
    {
        $this->observers[spl_object_id($observer)] = $observer;
    }

    public function detach(StationHoursObserverInterface $observer): void
    {
        unset($this->observers[spl_object_id($observer)]);
    }

    /**
     * Notify observers about a committed station-hours update.
     *
     * @param array<string, mixed> $eventData
     */
    public function notify(string $event, array $eventData): void
    {
        foreach ($this->observers as $observer) {
            $observer->update($event, $eventData);
        }
    }
}
