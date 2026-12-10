<?php
/**
 * Fuel-price history schema compatibility helpers.
 */

declare(strict_types=1);

/**
 * Add history fields to databases created before price evidence and manager
 * snapshots were stored with each fuel-price record.
 */
function ensureFuelPriceHistoryColumns(PDO $pdo): void
{
    $columns = [
        'updated_by_name' => "VARCHAR(120) NULL DEFAULT NULL AFTER `updated_by_account_id`",
        'board_photo_path' => "VARCHAR(255) NULL DEFAULT NULL AFTER `notes`",
    ];

    foreach ($columns as $column => $definition) {
        $check = $pdo->query("SHOW COLUMNS FROM `fuel_prices` LIKE '{$column}'");
        if ($check->fetch()) {
            continue;
        }

        try {
            $pdo->exec("ALTER TABLE `fuel_prices` ADD COLUMN `{$column}` {$definition}");
        } catch (PDOException $e) {
            $check = $pdo->query("SHOW COLUMNS FROM `fuel_prices` LIKE '{$column}'");
            if (!$check->fetch()) {
                throw $e;
            }
        }
    }
}
