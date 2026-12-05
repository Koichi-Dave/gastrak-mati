<?php
/**
 * Gasoline Station Portal — Fuel Type Management
 * Allows station managers to view offered fuel grades, register new fuel types
 * (with name, description, stock status, and optional opening price), edit details,
 * and deactivate or re-activate fuel grades. Active fuel types automatically sync
 * to Fuel Price Management and Stock Management.
 * Owner: Developer 2
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 2) . '/includes/fuel_price_history.php';
require_once __DIR__ . '/_layout.php';

use GasTrak\Patterns\Structural\PriceSubmissionFacade;

$station = requireStation();
$stationId = (int) $station['station_id'];
$accountId = (int) $station['account_id'];

$pdo = getDB();
ensureFuelPriceHistoryColumns($pdo);

/**
 * Ensure optional `description` columns exist on fuel_types and station_fuel_types
 * when running against a database imported prior to the schema update.
 */
function ensureFuelDescriptionColumns(PDO $pdo): void
{
    try {
        $ftCol = $pdo->query("SHOW COLUMNS FROM fuel_types LIKE 'description'")->fetch();
        if (!$ftCol) {
            $pdo->exec("ALTER TABLE `fuel_types` ADD COLUMN `description` VARCHAR(255) NULL DEFAULT NULL AFTER `name`");
        }
        $sftCol = $pdo->query("SHOW COLUMNS FROM station_fuel_types LIKE 'description'")->fetch();
        if (!$sftCol) {
            $pdo->exec("ALTER TABLE `station_fuel_types` ADD COLUMN `description` VARCHAR(255) NULL DEFAULT NULL AFTER `stock_status`");
        }
    } catch (Throwable) {
        // Ignore if database user lacks ALTER privilege; handled gracefully in queries below
    }
}

/**
 * Build a clean uppercase fuel code from a fuel type name (e.g. "Euro 5 Diesel" -> "EURO_5_DIESEL").
 */
function generateFuelCodeFromName(PDO $pdo, string $name): string
{
    $base = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', trim($name)));
    $base = trim($base, '_');
    if ($base === '') {
        $base = 'FUEL';
    }
    $base = substr($base, 0, 24);

    $candidate = $base;
    $suffix = 2;
    $checkStmt = $pdo->prepare('SELECT COUNT(*) FROM fuel_types WHERE code = :code');

    while (true) {
        $checkStmt->execute([':code' => $candidate]);
        if ((int) $checkStmt->fetchColumn() === 0) {
            return $candidate;
        }
        $candidate = substr($base, 0, 24) . '_' . $suffix;
        $suffix++;
    }
}

ensureFuelDescriptionColumns($pdo);

$hasFtDesc = (bool) $pdo->query("SHOW COLUMNS FROM fuel_types LIKE 'description'")->fetch();
$hasSftDesc = (bool) $pdo->query("SHOW COLUMNS FROM station_fuel_types LIKE 'description'")->fetch();

$descSelectExpr = ($hasSftDesc && $hasFtDesc)
    ? "COALESCE(NULLIF(sft.description, ''), ft.description) AS description"
    : ($hasFtDesc ? "ft.description AS description" : "NULL AS description");

$allowedStock = ['available', 'low', 'out_of_stock'];
$errors = [];

$formMode = 'add';
$editFuelId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;

$formValues = [
    'fuel_type_id'  => 0,
    'name'          => '',
    'code'          => '',
    'description'   => '',
    'stock_status'  => 'available',
    'initial_price' => '',
];

// Handle POST Actions: add_fuel, edit_fuel, deactivate_fuel, activate_fuel
if (isPost()) {
    $action = (string) ($_POST['action'] ?? '');
    $token = $_POST['csrf_token'] ?? null;

    if (!verifyCsrfToken($token)) {
        $errors[] = 'Your security token expired. Please refresh the page and try again.';
    } elseif ($action === 'add_fuel') {
        $nameInput = trim((string) ($_POST['name'] ?? ''));
        $codeInput = strtoupper(trim((string) ($_POST['code'] ?? '')));
        $descInput = trim((string) ($_POST['description'] ?? ''));
        $stockInput = (string) ($_POST['stock_status'] ?? 'available');
        $initialPriceRaw = trim((string) ($_POST['initial_price'] ?? ''));

        $formValues = [
            'fuel_type_id'  => 0,
            'name'          => $nameInput,
            'code'          => $codeInput,
            'description'   => $descInput,
            'stock_status'  => in_array($stockInput, $allowedStock, true) ? $stockInput : 'available',
            'initial_price' => $initialPriceRaw,
        ];

        if ($nameInput === '') {
            $errors[] = 'Fuel type name is required.';
        } elseif (mb_strlen($nameInput) > 80) {
            $errors[] = 'Fuel type name must be 80 characters or fewer.';
        }

        if ($codeInput !== '' && !preg_match('/^[A-Z0-9_-]{2,30}$/', $codeInput)) {
            $errors[] = 'Fuel code may only contain letters, numbers, hyphens, or underscores (2–30 characters).';
        }

        if (mb_strlen($descInput) > 255) {
            $errors[] = 'Description must be 255 characters or fewer.';
        }

        if (!in_array($stockInput, $allowedStock, true)) {
            $stockInput = 'available';
        }

        $initialPrice = null;
        if ($initialPriceRaw !== '') {
            if (!is_numeric($initialPriceRaw) || (float) $initialPriceRaw <= 0 || (float) $initialPriceRaw > 999.99) {
                $errors[] = 'Initial pump price must be between PHP 0.01 and PHP 999.99 (or leave blank to set later).';
            } else {
                $initialPrice = round((float) $initialPriceRaw, 2);
            }
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                // Reuse matching existing fuel type by code or exact name (case-insensitive) if present
                $existingFuel = null;
                if ($codeInput !== '') {
                    $findByCode = $pdo->prepare('SELECT id, code, name FROM fuel_types WHERE code = :code LIMIT 1');
                    $findByCode->execute([':code' => $codeInput]);
                    $existingFuel = $findByCode->fetch();
                }
                if (!$existingFuel) {
                    $findByName = $pdo->prepare('SELECT id, code, name FROM fuel_types WHERE LOWER(name) = LOWER(:name) LIMIT 1');
                    $findByName->execute([':name' => $nameInput]);
                    $existingFuel = $findByName->fetch();
                }

                if ($existingFuel) {
                    $fuelTypeId = (int) $existingFuel['id'];
                    $finalCode = (string) $existingFuel['code'];
                    $finalName = (string) $existingFuel['name'];

                    $reactivateFuel = $pdo->prepare('UPDATE fuel_types SET is_active = 1 WHERE id = :id');
                    $reactivateFuel->execute([':id' => $fuelTypeId]);

                    if ($hasFtDesc && $descInput !== '') {
                        $fillDesc = $pdo->prepare(
                            'UPDATE fuel_types SET description = :desc WHERE id = :id AND (description IS NULL OR description = \'\')'
                        );
                        $fillDesc->execute([':desc' => $descInput, ':id' => $fuelTypeId]);
                    }
                } else {
                    $finalCode = $codeInput !== '' ? $codeInput : generateFuelCodeFromName($pdo, $nameInput);
                    $finalName = $nameInput;
                    $nextSort = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM fuel_types')->fetchColumn();

                    if ($hasFtDesc) {
                        $insFuel = $pdo->prepare(
                            'INSERT INTO fuel_types (code, name, description, sort_order, is_active)
                             VALUES (:code, :name, :description, :sort_order, 1)'
                        );
                        $insFuel->execute([
                            ':code'        => $finalCode,
                            ':name'        => $finalName,
                            ':description' => $descInput !== '' ? $descInput : null,
                            ':sort_order'  => $nextSort,
                        ]);
                    } else {
                        $insFuel = $pdo->prepare(
                            'INSERT INTO fuel_types (code, name, sort_order, is_active)
                             VALUES (:code, :name, :sort_order, 1)'
                        );
                        $insFuel->execute([
                            ':code'       => $finalCode,
                            ':name'       => $finalName,
                            ':sort_order' => $nextSort,
                        ]);
                    }

                    $fuelTypeId = (int) $pdo->lastInsertId();
                }

                // Link / activate in station_fuel_types so it automatically appears in Fuel Price & Stock Management
                if ($hasSftDesc) {
                    $upsertSft = $pdo->prepare(
                        'INSERT INTO station_fuel_types (station_id, fuel_type_id, is_offered, stock_status, description)
                         VALUES (:station_id, :fuel_type_id, 1, :stock_status, :description)
                         ON DUPLICATE KEY UPDATE
                           is_offered = 1,
                           stock_status = VALUES(stock_status),
                           description = COALESCE(NULLIF(VALUES(description), \'\'), description)'
                    );
                    $upsertSft->execute([
                        ':station_id'   => $stationId,
                        ':fuel_type_id' => $fuelTypeId,
                        ':stock_status' => $stockInput,
                        ':description'  => $descInput !== '' ? $descInput : null,
                    ]);
                } else {
                    $upsertSft = $pdo->prepare(
                        'INSERT INTO station_fuel_types (station_id, fuel_type_id, is_offered, stock_status)
                         VALUES (:station_id, :fuel_type_id, 1, :stock_status)
                         ON DUPLICATE KEY UPDATE
                           is_offered = 1,
                           stock_status = VALUES(stock_status)'
                    );
                    $upsertSft->execute([
                        ':station_id'   => $stationId,
                        ':fuel_type_id' => $fuelTypeId,
                        ':stock_status' => $stockInput,
                    ]);
                }

                // Publish optional initial pump price immediately
                if ($initialPrice !== null) {
                    $facade = new PriceSubmissionFacade($pdo);
                    $pubRes = $facade->publishPrice($stationId, $accountId, $fuelTypeId, $initialPrice, null, null, 'Initial fuel grade price');
                    if (empty($pubRes['success'])) {
                        throw new RuntimeException((string) ($pubRes['error'] ?? 'Failed to publish initial fuel price.'));
                    }
                }

                logActivity(
                    $pdo,
                    'station',
                    $accountId,
                    'FUEL_TYPES_UPDATED',
                    sprintf(
                        'Added/activated fuel type %s (%s) with stock status "%s"%s',
                        $finalName,
                        $finalCode,
                        $stockInput,
                        $initialPrice !== null ? sprintf(' and initial price PHP %.2f/L', $initialPrice) : ''
                    )
                );

                $notifStmt = $pdo->prepare(
                    'INSERT INTO notifications
                        (recipient_type, recipient_id, notification_type, title, message, related_report_id, is_read, email_sent)
                     VALUES
                        (\'station\', :station_id, \'system\', :title, :message, NULL, 0, 0)'
                );
                $notifStmt->execute([
                    ':station_id' => $stationId,
                    ':title'      => 'Fuel Type Added — ' . $finalName,
                    ':message'    => sprintf(
                        '%s (%s) is now active for your station and available in Fuel Price Management and Stock Management.',
                        $finalName,
                        $finalCode
                    ),
                ]);

                $pdo->commit();

                setFlash(
                    'success',
                    sprintf(
                        'Fuel type "%s" (%s) was added and is now available in Fuel Price Management and Stock Management.',
                        $finalName,
                        $finalCode
                    )
                );
                redirect(BASE_URL . '/station/fuel-types.php');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Could not save fuel type: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'edit_fuel') {
        $formMode = 'edit';
        $targetFuelId = (int) ($_POST['fuel_type_id'] ?? 0);
        $nameInput = trim((string) ($_POST['name'] ?? ''));
        $codeInput = strtoupper(trim((string) ($_POST['code'] ?? '')));
        $descInput = trim((string) ($_POST['description'] ?? ''));
        $stockInput = (string) ($_POST['stock_status'] ?? 'available');

        $formValues = [
            'fuel_type_id'  => $targetFuelId,
            'name'          => $nameInput,
            'code'          => $codeInput,
            'description'   => $descInput,
            'stock_status'  => in_array($stockInput, $allowedStock, true) ? $stockInput : 'available',
            'initial_price' => '',
        ];
        $editFuelId = $targetFuelId;

        if ($targetFuelId <= 0) {
            $errors[] = 'Invalid fuel type selected for editing.';
        }
        if ($nameInput === '') {
            $errors[] = 'Fuel type name is required.';
        } elseif (mb_strlen($nameInput) > 80) {
            $errors[] = 'Fuel type name must be 80 characters or fewer.';
        }
        if ($codeInput === '' || !preg_match('/^[A-Z0-9_-]{2,30}$/', $codeInput)) {
            $errors[] = 'Fuel code must be 2–30 uppercase letters, numbers, hyphens, or underscores.';
        }
        if (mb_strlen($descInput) > 255) {
            $errors[] = 'Description must be 255 characters or fewer.';
        }
        if (!in_array($stockInput, $allowedStock, true)) {
            $stockInput = 'available';
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                $currStmt = $pdo->prepare(
                    'SELECT ft.id, ft.code, ft.name
                     FROM fuel_types ft
                     INNER JOIN station_fuel_types sft ON sft.fuel_type_id = ft.id
                     WHERE ft.id = :fid AND sft.station_id = :station_id
                     LIMIT 1'
                );
                $currStmt->execute([
                    ':fid'        => $targetFuelId,
                    ':station_id' => $stationId,
                ]);
                $currentFuel = $currStmt->fetch();

                if (!$currentFuel) {
                    throw new RuntimeException('Selected fuel type is not registered for your station.');
                }

                // Check if any other station references this fuel_type_id
                $sharedSftStmt = $pdo->prepare(
                    'SELECT COUNT(*) FROM station_fuel_types WHERE fuel_type_id = :fid AND station_id <> :station_id'
                );
                $sharedSftStmt->execute([':fid' => $targetFuelId, ':station_id' => $stationId]);
                $sharedFpStmt = $pdo->prepare(
                    'SELECT COUNT(*) FROM fuel_prices WHERE fuel_type_id = :fid AND station_id <> :station_id'
                );
                $sharedFpStmt->execute([':fid' => $targetFuelId, ':station_id' => $stationId]);
                $isSharedWithOtherStations = ((int) $sharedSftStmt->fetchColumn() + (int) $sharedFpStmt->fetchColumn()) > 0;

                $nameOrCodeChanged = (
                    strcasecmp((string) $currentFuel['name'], $nameInput) !== 0
                    || strcasecmp((string) $currentFuel['code'], $codeInput) !== 0
                );

                if (!$isSharedWithOtherStations) {
                    // Check code uniqueness against other fuel_types rows
                    $dupCode = $pdo->prepare('SELECT COUNT(*) FROM fuel_types WHERE code = :code AND id <> :id');
                    $dupCode->execute([':code' => $codeInput, ':id' => $targetFuelId]);
                    if ((int) $dupCode->fetchColumn() > 0) {
                        throw new RuntimeException("Fuel code '{$codeInput}' is already used by another fuel type.");
                    }

                    if ($hasFtDesc) {
                        $updFt = $pdo->prepare(
                            'UPDATE fuel_types SET code = :code, name = :name, description = :desc WHERE id = :id'
                        );
                        $updFt->execute([
                            ':code' => $codeInput,
                            ':name' => $nameInput,
                            ':desc' => $descInput !== '' ? $descInput : null,
                            ':id'   => $targetFuelId,
                        ]);
                    } else {
                        $updFt = $pdo->prepare('UPDATE fuel_types SET code = :code, name = :name WHERE id = :id');
                        $updFt->execute([
                            ':code' => $codeInput,
                            ':name' => $nameInput,
                            ':id'   => $targetFuelId,
                        ]);
                    }

                    if ($hasSftDesc) {
                        $updSft = $pdo->prepare(
                            'UPDATE station_fuel_types
                             SET stock_status = :stock, description = :desc
                             WHERE station_id = :station_id AND fuel_type_id = :fid'
                        );
                        $updSft->execute([
                            ':stock'      => $stockInput,
                            ':desc'       => $descInput !== '' ? $descInput : null,
                            ':station_id' => $stationId,
                            ':fid'        => $targetFuelId,
                        ]);
                    } else {
                        $updSft = $pdo->prepare(
                            'UPDATE station_fuel_types
                             SET stock_status = :stock
                             WHERE station_id = :station_id AND fuel_type_id = :fid'
                        );
                        $updSft->execute([
                            ':stock'      => $stockInput,
                            ':station_id' => $stationId,
                            ':fid'        => $targetFuelId,
                        ]);
                    }
                } elseif (!$nameOrCodeChanged) {
                    // Shared standard grade: update per-station stock status and description without altering other stations
                    if ($hasSftDesc) {
                        $updSft = $pdo->prepare(
                            'UPDATE station_fuel_types
                             SET stock_status = :stock, description = :desc
                             WHERE station_id = :station_id AND fuel_type_id = :fid'
                        );
                        $updSft->execute([
                            ':stock'      => $stockInput,
                            ':desc'       => $descInput !== '' ? $descInput : null,
                            ':station_id' => $stationId,
                            ':fid'        => $targetFuelId,
                        ]);
                    } else {
                        $updSft = $pdo->prepare(
                            'UPDATE station_fuel_types
                             SET stock_status = :stock
                             WHERE station_id = :station_id AND fuel_type_id = :fid'
                        );
                        $updSft->execute([
                            ':stock'      => $stockInput,
                            ':station_id' => $stationId,
                            ':fid'        => $targetFuelId,
                        ]);
                    }
                } else {
                    // Shared grade renamed by this station: create/link dedicated fuel type row without mutating other stations
                    $dupCode = $pdo->prepare('SELECT id FROM fuel_types WHERE code = :code LIMIT 1');
                    $dupCode->execute([':code' => $codeInput]);
                    $collision = $dupCode->fetch();
                    if ($collision) {
                        throw new RuntimeException("Fuel code '{$codeInput}' already exists. Choose a unique code for your custom grade.");
                    }

                    $nextSort = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM fuel_types')->fetchColumn();
                    if ($hasFtDesc) {
                        $insFt = $pdo->prepare(
                            'INSERT INTO fuel_types (code, name, description, sort_order, is_active)
                             VALUES (:code, :name, :desc, :sort_order, 1)'
                        );
                        $insFt->execute([
                            ':code'       => $codeInput,
                            ':name'       => $nameInput,
                            ':desc'       => $descInput !== '' ? $descInput : null,
                            ':sort_order' => $nextSort,
                        ]);
                    } else {
                        $insFt = $pdo->prepare(
                            'INSERT INTO fuel_types (code, name, sort_order, is_active)
                             VALUES (:code, :name, :sort_order, 1)'
                        );
                        $insFt->execute([
                            ':code'       => $codeInput,
                            ':name'       => $nameInput,
                            ':sort_order' => $nextSort,
                        ]);
                    }
                    $newFuelId = (int) $pdo->lastInsertId();

                    // Deactivate old shared grade for this station (keeps historical prices intact) and enable new custom grade
                    $deactOld = $pdo->prepare(
                        'UPDATE station_fuel_types SET is_offered = 0 WHERE station_id = :station_id AND fuel_type_id = :fid'
                    );
                    $deactOld->execute([':station_id' => $stationId, ':fid' => $targetFuelId]);

                    if ($hasSftDesc) {
                        $insNewSft = $pdo->prepare(
                            'INSERT INTO station_fuel_types (station_id, fuel_type_id, is_offered, stock_status, description)
                             VALUES (:station_id, :fid, 1, :stock, :desc)'
                        );
                        $insNewSft->execute([
                            ':station_id' => $stationId,
                            ':fid'        => $newFuelId,
                            ':stock'      => $stockInput,
                            ':desc'       => $descInput !== '' ? $descInput : null,
                        ]);
                    } else {
                        $insNewSft = $pdo->prepare(
                            'INSERT INTO station_fuel_types (station_id, fuel_type_id, is_offered, stock_status)
                             VALUES (:station_id, :fid, 1, :stock)'
                        );
                        $insNewSft->execute([
                            ':station_id' => $stationId,
                            ':fid'        => $newFuelId,
                            ':stock'      => $stockInput,
                        ]);
                    }
                }

                logActivity(
                    $pdo,
                    'station',
                    $accountId,
                    'FUEL_TYPES_UPDATED',
                    sprintf('Updated fuel type "%s" (%s), stock status "%s"', $nameInput, $codeInput, $stockInput)
                );

                $pdo->commit();
                setFlash('success', sprintf('Updated fuel type "%s" (%s).', $nameInput, $codeInput));
                redirect(BASE_URL . '/station/fuel-types.php');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = $e->getMessage();
            }
        }
    } elseif ($action === 'deactivate_fuel') {
        $targetFuelId = (int) ($_POST['fuel_type_id'] ?? 0);
        if ($targetFuelId > 0) {
            $nameStmt = $pdo->prepare('SELECT name, code FROM fuel_types WHERE id = :id LIMIT 1');
            $nameStmt->execute([':id' => $targetFuelId]);
            $ftInfo = $nameStmt->fetch();

            $deactStmt = $pdo->prepare(
                'UPDATE station_fuel_types
                 SET is_offered = 0
                 WHERE station_id = :station_id AND fuel_type_id = :fuel_type_id'
            );
            $deactStmt->execute([
                ':station_id'   => $stationId,
                ':fuel_type_id' => $targetFuelId,
            ]);

            if ($ftInfo) {
                logActivity(
                    $pdo,
                    'station',
                    $accountId,
                    'FUEL_TYPES_UPDATED',
                    sprintf('Deactivated/removed fuel type %s (%s) from station offerings', $ftInfo['name'], $ftInfo['code'])
                );
                setFlash('success', sprintf('"%s" has been deactivated and removed from active price entry.', $ftInfo['name']));
            }
        }
        redirect(BASE_URL . '/station/fuel-types.php');
    } elseif ($action === 'activate_fuel') {
        $targetFuelId = (int) ($_POST['fuel_type_id'] ?? 0);
        if ($targetFuelId > 0) {
            $ftStmt = $pdo->prepare('SELECT id, name, code FROM fuel_types WHERE id = :id AND is_active = 1 LIMIT 1');
            $ftStmt->execute([':id' => $targetFuelId]);
            $ftInfo = $ftStmt->fetch();

            if ($ftInfo) {
                $actStmt = $pdo->prepare(
                    'INSERT INTO station_fuel_types (station_id, fuel_type_id, is_offered, stock_status)
                     VALUES (:station_id, :fuel_type_id, 1, \'available\')
                     ON DUPLICATE KEY UPDATE is_offered = 1'
                );
                $actStmt->execute([
                    ':station_id'   => $stationId,
                    ':fuel_type_id' => $targetFuelId,
                ]);

                logActivity(
                    $pdo,
                    'station',
                    $accountId,
                    'FUEL_TYPES_UPDATED',
                    sprintf('Activated fuel type %s (%s) for station offerings', $ftInfo['name'], $ftInfo['code'])
                );
                setFlash('success', sprintf('"%s" is now active and available in Fuel Price Management.', $ftInfo['name']));
            }
        }
        redirect(BASE_URL . '/station/fuel-types.php');
    }
}

// Fetch currently offered fuel types + active prices
$offeredStmt = $pdo->prepare(
    "SELECT
        ft.id AS fuel_type_id,
        ft.code,
        ft.name,
        {$descSelectExpr},
        sft.stock_status,
        sft.updated_at
     FROM station_fuel_types sft
     INNER JOIN fuel_types ft ON ft.id = sft.fuel_type_id
     WHERE sft.station_id = :station_id
       AND sft.is_offered = 1
       AND ft.is_active = 1
     ORDER BY ft.sort_order ASC, ft.id ASC"
);
$offeredStmt->execute([':station_id' => $stationId]);
$offeredFuels = $offeredStmt->fetchAll();

// Fetch current prices per fuel_type_id
$priceStmt = $pdo->prepare(
    'SELECT fuel_type_id, price, effective_at
     FROM fuel_prices
     WHERE station_id = :station_id AND is_current = 1
     ORDER BY effective_at DESC, id DESC'
);
$priceStmt->execute([':station_id' => $stationId]);
$currentPrices = [];
foreach ($priceStmt->fetchAll() as $pRow) {
    $fid = (int) $pRow['fuel_type_id'];
    if (!isset($currentPrices[$fid])) {
        $currentPrices[$fid] = $pRow;
    }
}

// If editing via GET ?edit=<id>, populate form with current fuel details
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $editFuelId > 0) {
    foreach ($offeredFuels as $row) {
        if ((int) $row['fuel_type_id'] === $editFuelId) {
            $formMode = 'edit';
            $formValues = [
                'fuel_type_id'  => (int) $row['fuel_type_id'],
                'name'          => (string) $row['name'],
                'code'          => (string) $row['code'],
                'description'   => (string) ($row['description'] ?? ''),
                'stock_status'  => (string) $row['stock_status'],
                'initial_price' => '',
            ];
            break;
        }
    }
}

// Fetch inactive / unoffered active catalog fuel types so manager can activate them in one click
$inactiveStmt = $pdo->prepare(
    "SELECT
        ft.id AS fuel_type_id,
        ft.code,
        ft.name,
        {$descSelectExpr},
        sft.is_offered
     FROM fuel_types ft
     LEFT JOIN station_fuel_types sft
       ON sft.fuel_type_id = ft.id AND sft.station_id = :station_id
     WHERE ft.is_active = 1
       AND (sft.id IS NULL OR sft.is_offered = 0)
     ORDER BY ft.sort_order ASC, ft.id ASC"
);
$inactiveStmt->execute([':station_id' => $stationId]);
$unofferedFuels = $inactiveStmt->fetchAll();

$flash = getFlash();
$unreadCount = stationUnreadCount($pdo, $stationId);

$stockBadgeMap = [
    'available'    => ['label' => 'Available',    'class' => 'badge-success'],
    'low'          => ['label' => 'Low Stock',    'class' => 'badge-warning'],
    'out_of_stock' => ['label' => 'Out of Stock', 'class' => 'badge-danger'],
];

renderStationShellStart($station, 'Fuel Type Management', 'fuel-types', 'OPERATIONS', $unreadCount);
?>

<div class="page-header">
  <div class="page-eyebrow">STATION / FUEL TYPE MANAGEMENT</div>
  <h1 class="page-title">Fuel Type Management</h1>
  <p class="page-subtitle">
    <?= e($station['station_name']) ?> &middot; Add, edit, or deactivate fuel grades offered by your station. Active grades automatically appear in Fuel Price Management and Stock Management.
  </p>
</div>

<?php if ($flash !== null): ?>
  <div class="alert alert-<?= e($flash['type'] === 'danger' ? 'danger' : ($flash['type'] === 'warning' ? 'warning' : 'success')) ?>">
    <?= e($flash['message']) ?>
  </div>
<?php endif; ?>

<?php if (!empty($errors)): ?>
  <div class="alert alert-danger">
    <strong>Unable to complete action:</strong>
    <ul style="margin: 6px 0 0; padding-left: 18px;">
      <?php foreach ($errors as $err): ?>
        <li><?= e($err) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<div class="fuel-types-grid">
  <!-- Left: Currently Registered & Offered Fuel Types -->
  <div>
    <section class="dash-card" aria-labelledby="offered-fuels-heading">
      <div class="dash-card-header">
        <div>
          <h2 class="dash-card-title" id="offered-fuels-heading">Registered Fuel Types Offered</h2>
          <span class="text-muted" style="font-size: 0.82rem;">
            <?= e((string) count($offeredFuels)) ?> active grade(s) synchronized with Price &amp; Stock Management
          </span>
        </div>
        <a class="dash-card-link" href="<?= e(BASE_URL) ?>/station/prices.php">Go to Price Management &rarr;</a>
      </div>

      <?php if (empty($offeredFuels)): ?>
        <div class="empty-state">
          No fuel types are currently active for your station. Add a new fuel type on the right or re-activate a standard grade below.
        </div>
      <?php else: ?>
        <div class="activity-table-wrap">
          <table class="table activity-table">
            <thead>
              <tr>
                <th>Fuel Type &amp; Description</th>
                <th>Stock</th>
                <th>Current Price</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($offeredFuels as $fuel): ?>
                <?php
                  $fid = (int) $fuel['fuel_type_id'];
                  $cp = $currentPrices[$fid] ?? null;
                  $sBadge = $stockBadgeMap[$fuel['stock_status']] ?? ['label' => 'Available', 'class' => 'badge-success'];
                ?>
                <tr>
                  <td>
                    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                      <span class="activity-action-title"><?= e($fuel['name']) ?></span>
                      <span class="fuel-code"><?= e($fuel['code']) ?></span>
                    </div>
                    <?php if (!empty($fuel['description'])): ?>
                      <div class="fuel-desc-text"><?= e($fuel['description']) ?></div>
                    <?php else: ?>
                      <div class="fuel-desc-text" style="font-style: italic;">No description provided</div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <span class="badge <?= e($sBadge['class']) ?>"><?= e($sBadge['label']) ?></span>
                  </td>
                  <td style="white-space: nowrap;">
                    <?php if ($cp): ?>
                      <strong><?= e(formatPeso($cp['price'])) ?>/L</strong>
                    <?php else: ?>
                      <a href="<?= e(BASE_URL) ?>/station/prices.php" style="font-size: 0.82rem; font-weight: 600;">Set Price &rarr;</a>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div class="table-actions">
                      <a
                        class="btn btn-secondary btn-xs"
                        href="<?= e(BASE_URL) ?>/station/fuel-types.php?edit=<?= e((string) $fid) ?>"
                      >Edit</a>
                      <form method="post" action="" style="margin: 0;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="deactivate_fuel">
                        <input type="hidden" name="fuel_type_id" value="<?= e((string) $fid) ?>">
                        <button
                          type="submit"
                          class="btn btn-danger-outline btn-xs"
                          data-confirm="Deactivate <?= e($fuel['name']) ?>? It will be removed from Fuel Price Management while keeping historical price logs."
                        >Deactivate</button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

    <!-- Inactive / Standard Unoffered Fuel Types -->
    <?php if (!empty($unofferedFuels)): ?>
      <section class="dash-card" aria-labelledby="inactive-fuels-heading">
        <div class="dash-card-header">
          <h2 class="dash-card-title" id="inactive-fuels-heading">Available / Deactivated Fuel Grades</h2>
        </div>
        <p class="text-muted" style="margin: 0 0 12px; font-size: 0.84rem;">
          Re-activate a previously removed fuel grade or enable another standard fuel type for your station.
        </p>
        <div class="inactive-fuel-list">
          <?php foreach ($unofferedFuels as $uf): ?>
            <div class="inactive-fuel-row">
              <div>
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                  <strong style="font-size: 0.9rem;"><?= e($uf['name']) ?></strong>
                  <span class="fuel-code"><?= e($uf['code']) ?></span>
                </div>
                <?php if (!empty($uf['description'])): ?>
                  <div class="fuel-desc-text"><?= e($uf['description']) ?></div>
                <?php endif; ?>
              </div>
              <form method="post" action="" style="margin: 0; flex-shrink: 0;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="activate_fuel">
                <input type="hidden" name="fuel_type_id" value="<?= e((string) $uf['fuel_type_id']) ?>">
                <button type="submit" class="btn btn-primary btn-xs">Activate</button>
              </form>
            </div>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endif; ?>
  </div>

  <!-- Right: Add / Edit Fuel Type Form -->
  <section class="dash-card" aria-labelledby="fuel-form-heading">
    <div class="dash-card-header">
      <h2 class="dash-card-title" id="fuel-form-heading">
        <?= $formMode === 'edit' ? 'Edit Fuel Type' : 'Add New Fuel Type' ?>
      </h2>
      <?php if ($formMode === 'edit'): ?>
        <a class="dash-card-link" href="<?= e(BASE_URL) ?>/station/fuel-types.php">Cancel Edit</a>
      <?php endif; ?>
    </div>

    <form method="post" action="">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="<?= $formMode === 'edit' ? 'edit_fuel' : 'add_fuel' ?>">
      <?php if ($formMode === 'edit'): ?>
        <input type="hidden" name="fuel_type_id" value="<?= e((string) $formValues['fuel_type_id']) ?>">
      <?php endif; ?>

      <div class="form-group">
        <label class="form-label" for="fuel_name">Fuel Type Name</label>
        <input
          class="form-control"
          type="text"
          id="fuel_name"
          name="name"
          maxlength="80"
          required
          value="<?= e($formValues['name']) ?>"
          placeholder="e.g., Euro 5 Diesel or Premium 95"
        >
      </div>

      <div class="form-group">
        <label class="form-label" for="fuel_description">Description</label>
        <textarea
          class="form-control"
          id="fuel_description"
          name="description"
          rows="3"
          maxlength="255"
          placeholder="Describe fuel grade, octane rating, or formulation..."
        ><?= e($formValues['description']) ?></textarea>
      </div>

      <div class="form-grid-2">
        <div class="form-group">
          <label class="form-label" for="fuel_code">
            Short Code <?= $formMode === 'add' ? '(Optional)' : '' ?>
          </label>
          <input
            class="form-control"
            type="text"
            id="fuel_code"
            name="code"
            maxlength="30"
            <?= $formMode === 'edit' ? 'required' : '' ?>
            value="<?= e($formValues['code']) ?>"
            placeholder="Auto-generated if blank"
            style="text-transform: uppercase;"
          >
        </div>

        <div class="form-group">
          <label class="form-label" for="stock_status">Stock Availability</label>
          <select class="form-control" id="stock_status" name="stock_status">
            <option value="available" <?= $formValues['stock_status'] === 'available' ? 'selected' : '' ?>>Available</option>
            <option value="low" <?= $formValues['stock_status'] === 'low' ? 'selected' : '' ?>>Low Stock</option>
            <option value="out_of_stock" <?= $formValues['stock_status'] === 'out_of_stock' ? 'selected' : '' ?>>Out of Stock</option>
          </select>
        </div>
      </div>

      <?php if ($formMode === 'add'): ?>
        <div class="form-group">
          <label class="form-label" for="initial_price">Opening Pump Price PHP/L (Optional)</label>
          <input
            class="form-control"
            type="number"
            step="0.01"
            min="0.01"
            max="999.99"
            id="initial_price"
            name="initial_price"
            value="<?= e($formValues['initial_price']) ?>"
            placeholder="Leave blank to set in Fuel Price Management"
          >
          <span class="text-muted" style="font-size: 0.78rem;">
            New fuel types automatically appear in Fuel Price Management and Stock Management.
          </span>
        </div>
      <?php endif; ?>

      <div class="action-row" style="margin-bottom: 0; margin-top: 14px;">
        <button type="submit" class="btn btn-primary">
          <?= $formMode === 'edit' ? 'Save Fuel Type Changes' : 'Add Fuel Type' ?>
        </button>
        <?php if ($formMode === 'edit'): ?>
          <a class="btn btn-secondary" href="<?= e(BASE_URL) ?>/station/fuel-types.php">Cancel</a>
        <?php endif; ?>
      </div>
    </form>
  </section>
</div>

<?php
renderStationShellEnd();
