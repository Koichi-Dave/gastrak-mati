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
        'emergency_closed' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `stock_status`",
        'emergency_closed_at' => "DATETIME NULL DEFAULT NULL AFTER `emergency_closed`",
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

function stationBusinessTimezone(): DateTimeZone
{
    return new DateTimeZone('Asia/Manila');
}

function stationLegacyOperatingHours(string $hours): array
{
    $hours = trim($hours);
    if (preg_match('/\b24\s*hours?\b/i', $hours) === 1) {
        $dayHours = ['open' => '00:00', 'close' => '00:00'];
    } elseif (preg_match('/^\s*(\d{1,2})\s+hours?\s+per\s+day\s*$/i', $hours, $matches) === 1) {
        $duration = min(24, max(1, (int) $matches[1]));
        $startMinutes = 6 * 60;
        $endMinutes = ($startMinutes + $duration * 60) % 1440;
        $dayHours = [
            'open' => '06:00',
            'close' => sprintf('%02d:%02d', intdiv($endMinutes, 60), $endMinutes % 60),
        ];
    } elseif (preg_match('/^\s*(.+?)\s*(?:-|–|to)\s*(.+?)\s*$/i', $hours, $matches) === 1) {
        $parseTime = static function (string $value): ?string {
            foreach (['!g:i A', '!g:iA', '!H:i'] as $format) {
                $time = DateTimeImmutable::createFromFormat($format, trim($value));
                $errors = DateTimeImmutable::getLastErrors();
                if (
                    $time !== false
                    && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                ) {
                    return $time->format('H:i');
                }
            }
            return null;
        };
        $open = $parseTime($matches[1]);
        $close = $parseTime($matches[2]);
        $dayHours = $open !== null && $close !== null
            ? ['open' => $open, 'close' => $close]
            : ['open' => '06:00', 'close' => '22:00'];
    } else {
        $dayHours = ['open' => '06:00', 'close' => '22:00'];
    }

    return $dayHours;
}

function stationFormatDailyOperatingHours(?array $hours): string
{
    if ($hours === null) {
        return 'Closed';
    }
    if ($hours['open'] === $hours['close']) {
        return '24 hours';
    }

    $open = DateTimeImmutable::createFromFormat('!H:i', $hours['open']);
    $close = DateTimeImmutable::createFromFormat('!H:i', $hours['close']);
    if ($open === false || $close === false) {
        throw new InvalidArgumentException('Invalid station operating schedule time.');
    }

    $label = $open->format('g:i A') . ' - ' . $close->format('g:i A');
    return $hours['close'] < $hours['open'] ? $label . ' (next day)' : $label;
}

function stationFormatOperatingHoursRange(string $open, string $close): string
{
    foreach ([$open, $close] as $time) {
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) !== 1) {
            throw new InvalidArgumentException('Invalid station operating schedule time.');
        }
    }

    return str_replace(
        ' (next day)',
        '',
        stationFormatDailyOperatingHours(['open' => $open, 'close' => $close])
    );
}

function stationScheduleIsOpenAt(array $hours, DateTimeImmutable $now): bool
{
    $minuteOfDay = ((int) $now->format('G') * 60) + (int) $now->format('i');
    $open = ((int) substr($hours['open'], 0, 2) * 60) + (int) substr($hours['open'], 3, 2);
    $close = ((int) substr($hours['close'], 0, 2) * 60) + (int) substr($hours['close'], 3, 2);

    if ($open === $close) {
        return true;
    }

    return $open < $close
        ? $minuteOfDay >= $open && $minuteOfDay < $close
        : $minuteOfDay >= $open || $minuteOfDay < $close;
}

function stationOperatingState(array $station, ?DateTimeImmutable $now = null): array
{
    $timezone = stationBusinessTimezone();
    $now = ($now ?? new DateTimeImmutable('now', $timezone))->setTimezone($timezone);
    $dailyHours = stationLegacyOperatingHours((string) ($station['operating_hours'] ?? ''));
    $temporaryStart = isset($station['temporary_hours_starts_at']) && $station['temporary_hours_starts_at'] !== null
        ? new DateTimeImmutable((string) $station['temporary_hours_starts_at'], $timezone)
        : null;
    $temporaryEnd = isset($station['temporary_hours_ends_at']) && $station['temporary_hours_ends_at'] !== null
        ? new DateTimeImmutable((string) $station['temporary_hours_ends_at'], $timezone)
        : null;
    $temporaryActive = $temporaryStart !== null
        && $temporaryEnd !== null
        && $temporaryStart <= $now
        && $temporaryEnd > $now;
    $emergencyClosed = !empty($station['emergency_closed']);

    $status = $emergencyClosed
        ? 'closed'
        : ($temporaryActive
            ? (string) ($station['temporary_operating_status'] ?? 'closed')
            : (stationScheduleIsOpenAt($dailyHours, $now) ? 'open' : 'closed'));
    $temporaryHours = trim((string) ($station['temporary_operating_hours'] ?? ''));

    return [
        'operating_status' => $status,
        'operating_hours' => $emergencyClosed
            ? 'Emergency closure'
            : ($temporaryActive && $temporaryHours !== ''
                ? $temporaryHours
                : stationFormatDailyOperatingHours($dailyHours)),
        'is_temporary_hours_active' => $temporaryActive,
        'is_emergency_closed' => $emergencyClosed,
    ];
}
