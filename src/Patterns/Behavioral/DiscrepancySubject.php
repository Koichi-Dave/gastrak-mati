<?php
/**
 * Behavioral Pattern — Subject (DiscrepancySubject)
 * Maintains and notifies observers when discrepancy reports are submitted or updated.
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Behavioral;

final class DiscrepancySubject
{
    /** @var array<int, DiscrepancyObserverInterface> */
    private array $observers = [];

    /**
     * Attach an observer instance (deduplicated by object ID).
     */
    public function attach(DiscrepancyObserverInterface $observer): void
    {
        $this->observers[spl_object_id($observer)] = $observer;
    }

    /**
     * Detach a previously attached observer instance.
     */
    public function detach(DiscrepancyObserverInterface $observer): void
    {
        unset($this->observers[spl_object_id($observer)]);
    }

    /**
     * Broadcast an event and report payload to all attached observers.
     *
     * @param string               $event
     * @param array<string, mixed> $reportData
     */
    public function notify(string $event, array $reportData): void
    {
        foreach ($this->observers as $observer) {
            $observer->update($event, $reportData);
        }
    }
}
