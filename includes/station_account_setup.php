<?php
/**
 * Station-account first-registration schema compatibility.
 */

declare(strict_types=1);

function ensureStationAccountSetupColumns(PDO $pdo): void
{
    $columns = [
        'must_complete_registration' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `password_hash`",
        'must_change_password' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `must_complete_registration`",
    ];
    $existingColumns = array_fill_keys(
        array_column(
            $pdo->query('SHOW COLUMNS FROM `station_accounts`')->fetchAll(PDO::FETCH_ASSOC),
            'Field'
        ),
        true
    );

    foreach ($columns as $column => $definition) {
        if (isset($existingColumns[$column])) {
            continue;
        }

        try {
            $pdo->exec("ALTER TABLE `station_accounts` ADD COLUMN `{$column}` {$definition}");
            $existingColumns[$column] = true;
        } catch (PDOException $e) {
            $existingColumns = array_fill_keys(
                array_column(
                    $pdo->query('SHOW COLUMNS FROM `station_accounts`')->fetchAll(PDO::FETCH_ASSOC),
                    'Field'
                ),
                true
            );
            if (!isset($existingColumns[$column])) {
                throw $e;
            }
        }
    }
}
