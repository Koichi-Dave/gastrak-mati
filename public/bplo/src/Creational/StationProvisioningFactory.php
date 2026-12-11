<?php
/**
 * Creational Pattern — Factory (StationProvisioningFactory)
 *
 * Creates the 1:1 station + station account records required by BPLO Station
 * 1:1 Governance: a gasoline_stations placeholder row (onboarding_completed = 0)
 * paired with exactly one station_accounts credential row (email-only provisioning,
 * must_change_password = 1, random temporary password).
 *
 * @pattern Creational — Factory
 */

declare(strict_types=1);

namespace Bplo\Creational;

use PDO;
use Throwable;

final class StationProvisioningFactory
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        if ($pdo === null) {
            if (!function_exists('getDB')) {
                require_once dirname(__DIR__, 4) . '/config/database.php';
            }
            $this->pdo = getDB();
        } else {
            $this->pdo = $pdo;
        }
    }

    /**
     * Provision a new 1:1 station account from an email address only.
     *
     * Workflow:
     * 1. Validate email uniqueness on station_accounts.
     * 2. Insert gasoline_stations placeholder row (onboarding_completed = 0,
     *    is_active = 1, all general details "Pending" — BPLO cannot edit them).
     * 3. Insert station_accounts row (must_change_password = 1, is_active = 1)
     *    with a hashed random temporary password.
     * 4. Return the temporary plaintext password once for out-of-band delivery.
     *
     * @param string $email Station login email (unique)
     * @return array{
     *     success:     bool,
     *     station_id?: int,
     *     account_id?: int,
     *     temporary_password?: string,
     *     error?:      string
     * }
     */
    public function provision(string $email): array
    {
        $email = trim($email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => 'A valid station login email is required.'];
        }

        try {
            $this->pdo->beginTransaction();

            $existing = $this->pdo->prepare('SELECT id FROM station_accounts WHERE email = :email LIMIT 1');
            $existing->execute([':email' => $email]);
            if ($existing->fetch()) {
                $this->pdo->rollBack();
                return ['success' => false, 'error' => 'A station account with this email already exists.'];
            }

            $tempPassword = $this->generateTemporaryPassword();
            $shortCode = $this->generateShortCode();

            $stationStmt = $this->pdo->prepare(
                'INSERT INTO gasoline_stations
                    (station_name, brand, permit_number, barangay, address, contact_number,
                     operating_hours, operating_status, stock_status, onboarding_completed, is_active)
                 VALUES
                    (:station_name, :brand, :permit_number, :barangay, :address, :contact_number,
                     :operating_hours, :operating_status, :stock_status, :onboarding_completed, :is_active)'
            );
            $stationStmt->execute([
                ':station_name'     => 'Pending Registration (' . $email . ')',
                ':brand'            => 'Pending',
                ':permit_number'    => 'PENDING-' . $shortCode,
                ':barangay'         => 'Pending',
                ':address'          => 'Pending first-login onboarding',
                ':contact_number'   => '',
                ':operating_hours'  => '06:00 AM - 10:00 PM',
                ':operating_status' => 'open',
                ':stock_status'     => 'available',
                ':onboarding_completed' => 0,
                ':is_active'        => 1,
            ]);
            $stationId = (int) $this->pdo->lastInsertId();

            $accountStmt = $this->pdo->prepare(
                'INSERT INTO station_accounts
                    (station_id, full_name, email, password_hash, must_change_password, is_active)
                 VALUES
                    (:station_id, :full_name, :email, :password_hash, :must_change_password, :is_active)'
            );
            $accountStmt->execute([
                ':station_id'          => $stationId,
                ':full_name'           => 'Pending Onboarding',
                ':email'               => $email,
                ':password_hash'       => password_hash($tempPassword, PASSWORD_DEFAULT),
                ':must_change_password'=> 1,
                ':is_active'           => 1,
            ]);
            $accountId = (int) $this->pdo->lastInsertId();

            $this->pdo->commit();

            return [
                'success'             => true,
                'station_id'          => $stationId,
                'account_id'          => $accountId,
                'temporary_password'  => $tempPassword,
            ];
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            return ['success' => false, 'error' => 'Unable to provision station account due to a database error.'];
        }
    }

    private function generateTemporaryPassword(int $length = 10): string
    {
        $upper = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $lower = 'abcdefghijklmnopqrstuvwxyz';
        $digits = '0123456789';
        $pool = $upper . $lower . $digits;
        $password = $upper[random_int(0, strlen($upper) - 1)]
            . $lower[random_int(0, strlen($lower) - 1)]
            . $digits[random_int(0, strlen($digits) - 1)];
        for ($i = 3; $i < $length; $i++) {
            $password .= $pool[random_int(0, strlen($pool) - 1)];
        }
        return str_shuffle($password);
    }

    private function generateShortCode(int $length = 6): string
    {
        $pool = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= $pool[random_int(0, strlen($pool) - 1)];
        }
        return $code;
    }
}
