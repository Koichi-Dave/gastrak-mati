<?php
/**
 * Structural Pattern — Facade (PriceSubmissionFacade)
 * Encapsulates the atomic multi-step fuel price update workflow behind a single method.
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Structural;

use DateTimeImmutable;
use PDO;
use Throwable;

final class PriceSubmissionFacade
{
    private PDO $pdo;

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

    /**
     * Atomically publish a new fuel price for a gasoline station inside a PDO transaction.
     *
     * Workflow:
     * 1. Validate fuel type and positive pump price.
     * 2. Lock & fetch the existing current fuel_prices row (is_current = 1) to compute previous_price and price_change.
     * 3. Mark prior active rows as historical (is_current = 0).
     * 4. Insert the new active fuel_prices row with manager and evidence snapshots.
     * 5. Optionally update gasoline_stations.board_photo_path when a price-board photo is provided.
     * 6. Record the change in activity_logs via logActivity().
     *
     * @return array<string, mixed>
     */
    public function publishPrice(
        int $stationId,
        int $accountId,
        int $fuelTypeId,
        float $newPrice,
        ?string $effectiveDate = null,
        ?string $photoPath = null,
        ?string $notes = null
    ): array {
        if ($stationId <= 0 || $accountId <= 0 || $fuelTypeId <= 0) {
            return [
                'success' => false,
                'error'   => 'Invalid station, account, or fuel type identifier.',
            ];
        }

        $roundedNewPrice = round($newPrice, 2);
        if ($roundedNewPrice <= 0.0) {
            return [
                'success' => false,
                'error'   => 'Fuel price must be greater than zero.',
            ];
        }

        if (!function_exists('logActivity')) {
            require_once dirname(__DIR__, 3) . '/includes/audit_logger.php';
        }

        $effectiveAt = $this->normalizeEffectiveDate($effectiveDate);
        $startedTransaction = !$this->pdo->inTransaction();

        try {
            if ($startedTransaction) {
                $this->pdo->beginTransaction();
            }

            $fuelStmt = $this->pdo->prepare(
                'SELECT id, code, name FROM fuel_types WHERE id = :fuel_type_id AND is_active = 1 LIMIT 1'
            );
            $fuelStmt->execute([':fuel_type_id' => $fuelTypeId]);
            $fuelType = $fuelStmt->fetch();

            if (!$fuelType) {
                if ($startedTransaction && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                return [
                    'success' => false,
                    'error'   => 'Selected fuel type does not exist or is inactive.',
                ];
            }

            // Lock the current active price row to ensure consistent previous_price / price_change
            $currentStmt = $this->pdo->prepare(
                'SELECT id, price
                 FROM fuel_prices
                 WHERE station_id = :station_id
                   AND fuel_type_id = :fuel_type_id
                   AND is_current = 1
                 ORDER BY id DESC
                 LIMIT 1
                 FOR UPDATE'
            );
            $currentStmt->execute([
                ':station_id'   => $stationId,
                ':fuel_type_id' => $fuelTypeId,
            ]);
            $currentRow = $currentStmt->fetch();

            $previousPrice = $currentRow ? round((float) $currentRow['price'], 2) : null;
            $priceChange = $previousPrice !== null ? round($roundedNewPrice - $previousPrice, 2) : null;

            $accountStmt = $this->pdo->prepare(
                'SELECT full_name
                 FROM station_accounts
                 WHERE id = :account_id
                   AND station_id = :station_id
                 LIMIT 1
                 FOR UPDATE'
            );
            $accountStmt->execute([
                ':account_id' => $accountId,
                ':station_id' => $stationId,
            ]);
            $managerName = $accountStmt->fetchColumn();
            if ($managerName === false) {
                throw new \RuntimeException('Station manager account could not be verified.');
            }

            $deactivateStmt = $this->pdo->prepare(
                'UPDATE fuel_prices
                 SET is_current = 0
                 WHERE station_id = :station_id
                   AND fuel_type_id = :fuel_type_id
                   AND is_current = 1'
            );
            $deactivateStmt->execute([
                ':station_id'   => $stationId,
                ':fuel_type_id' => $fuelTypeId,
            ]);

            $cleanPhotoPath = $photoPath !== null ? trim($photoPath) : '';
            $insertStmt = $this->pdo->prepare(
                'INSERT INTO fuel_prices
                    (station_id, fuel_type_id, price, previous_price, price_change, effective_at, is_current, updated_by_account_id, updated_by_name, notes, board_photo_path)
                 VALUES
                    (:station_id, :fuel_type_id, :price, :previous_price, :price_change, :effective_at, 1, :account_id, :manager_name, :notes, :photo_path)'
            );
            $insertStmt->execute([
                ':station_id'     => $stationId,
                ':fuel_type_id'   => $fuelTypeId,
                ':price'          => $roundedNewPrice,
                ':previous_price' => $previousPrice,
                ':price_change'   => $priceChange,
                ':effective_at'   => $effectiveAt,
                ':account_id'     => $accountId,
                ':manager_name'   => substr((string) $managerName, 0, 120),
                ':notes'          => $notes !== null && trim($notes) !== '' ? substr(trim($notes), 0, 255) : null,
                ':photo_path'     => $cleanPhotoPath !== '' ? substr($cleanPhotoPath, 0, 255) : null,
            ]);

            $newPriceId = (int) $this->pdo->lastInsertId();

            if ($cleanPhotoPath !== '') {
                $photoStmt = $this->pdo->prepare(
                    'UPDATE gasoline_stations SET board_photo_path = :photo_path WHERE id = :station_id'
                );
                $photoStmt->execute([
                    ':photo_path' => substr($cleanPhotoPath, 0, 255),
                    ':station_id' => $stationId,
                ]);
            }

            $details = sprintf(
                'Station #%d published %s (%s) price PHP %.2f (previous: %s, change: %s, effective: %s)',
                $stationId,
                (string) $fuelType['name'],
                (string) $fuelType['code'],
                $roundedNewPrice,
                $previousPrice !== null ? sprintf('PHP %.2f', $previousPrice) : 'N/A',
                $priceChange !== null ? sprintf('%+.2f', $priceChange) : 'N/A',
                $effectiveAt
            );

            logActivity($this->pdo, 'station', $accountId, 'price_published', $details);

            if ($startedTransaction) {
                $this->pdo->commit();
            }

            return [
                'success'        => true,
                'price_id'       => $newPriceId,
                'station_id'     => $stationId,
                'fuel_type_id'   => $fuelTypeId,
                'fuel_code'      => (string) $fuelType['code'],
                'fuel_name'      => (string) $fuelType['name'],
                'price'          => $roundedNewPrice,
                'previous_price' => $previousPrice,
                'price_change'   => $priceChange,
                'effective_at'   => $effectiveAt,
                'photo_path'     => $cleanPhotoPath !== '' ? $cleanPhotoPath : null,
            ];
        } catch (Throwable $e) {
            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            return [
                'success' => false,
                'error'   => 'Failed to publish fuel price: ' . $e->getMessage(),
            ];
        }
    }

    private function normalizeEffectiveDate(?string $effectiveDate): string
    {
        if ($effectiveDate === null || trim($effectiveDate) === '') {
            return date('Y-m-d H:i:s');
        }

        try {
            $dt = new DateTimeImmutable(trim($effectiveDate));
            return $dt->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return date('Y-m-d H:i:s');
        }
    }
}
