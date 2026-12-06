<?php
/**
 * Operating-hours schema compatibility and effective public values.
 */

declare(strict_types=1);

function ensureStationHoursColumns(PDO $pdo): void
{
    $columns = [
        'temporary_operating_hours' => "VARCHAR(100) NULL DEFAULT NULL AFTER `operating_hours`",
        'temporary_operating_status' => "ENUM('open', 'closed', 'limited') NULL DEFAULT NULL AFTER `operating_status`",
        'temporary_hours_starts_at' => "DATETIME NULL DEFAULT NULL AFTER `temporary_operating_status`",
        'temporary_hours_ends_at' => "DATETIME NULL DEFAULT NULL AFTER `temporary_hours_starts_at`",
        'stock_hours_updated_at' => "DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `updated_at`",
    ];
    $existingColumns = array_column(
        $pdo->query('SHOW COLUMNS FROM `gasoline_stations`')->fetchAll(PDO::FETCH_ASSOC),
        'Field'
    );
    $existingColumns = array_fill_keys($existingColumns, true);

    foreach ($columns as $column => $definition) {
        if (isset($existingColumns[$column])) {
            continue;
        }

        try {
            $pdo->exec("ALTER TABLE `gasoline_stations` ADD COLUMN `{$column}` {$definition}");
            $existingColumns[$column] = true;
        } catch (PDOException $e) {
            $existingColumns = array_fill_keys(
                array_column(
                    $pdo->query('SHOW COLUMNS FROM `gasoline_stations`')->fetchAll(PDO::FETCH_ASSOC),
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

function stationEffectiveOperatingHoursSql(string $alias = 'gs'): string
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias)) {
        throw new InvalidArgumentException('Invalid station table alias.');
    }

    return "CASE
        WHEN {$alias}.temporary_hours_starts_at <= NOW()
         AND {$alias}.temporary_hours_ends_at > NOW()
        THEN COALESCE(NULLIF({$alias}.temporary_operating_hours, ''), {$alias}.operating_hours)
        ELSE {$alias}.operating_hours
    END";
}

function stationEffectiveOperatingStatusSql(string $alias = 'gs'): string
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias)) {
        throw new InvalidArgumentException('Invalid station table alias.');
    }

    return "CASE
        WHEN {$alias}.temporary_hours_starts_at <= NOW()
         AND {$alias}.temporary_hours_ends_at > NOW()
        THEN COALESCE({$alias}.temporary_operating_status, {$alias}.operating_status)
        ELSE {$alias}.operating_status
    END";
}
