<?php
/**
 * Behavioral Pattern — Abstract Base Discrepancy Observer
 * Provides shared PDO dependency injection for concrete discrepancy observers.
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Behavioral;

use PDO;

abstract class DiscrepancyObserver implements DiscrepancyObserverInterface
{
    protected PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        if ($pdo === null) {
            if (!function_exists('getDB')) {
                require_once dirname(__DIR__, 3) . '/config/database.php';
            }
            $pdo = getDB();
        }

        $this->pdo = $pdo;
    }
}
