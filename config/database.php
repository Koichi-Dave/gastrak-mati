<?php
/**
 * Database Connection Singleton (PDO / MySQL)
 */

declare(strict_types=1);

require_once __DIR__ . '/env.php';

date_default_timezone_set('Asia/Manila');

/**
 * Creational Pattern — Singleton Database Connection
 * Ensures a single shared PDO connection across the entire HTTP request lifecycle.
 */
final class DatabaseConnection
{
    private static ?PDO $instance = null;

    private function __construct()
    {
    }

    private function __clone()
    {
    }

    public function __wakeup(): void
    {
        throw new LogicException('Cannot unserialize a singleton DatabaseConnection.');
    }

    /**
     * Return the shared PDO instance connected to the configured MySQL database.
     */
    public static function getInstance(): PDO
    {
        if (self::$instance instanceof PDO) {
            return self::$instance;
        }

        $host = $_ENV['DB_HOST'] ?? '127.0.0.1';
        $port = $_ENV['DB_PORT'] ?? '3306';
        $name = $_ENV['DB_NAME'] ?? 'gastrak_mati';
        $user = $_ENV['DB_USER'] ?? 'root';
        $pass = $_ENV['DB_PASS'] ?? '';

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $host,
            $port,
            $name
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        self::$instance = new PDO($dsn, $user, $pass, $options);
        self::$instance->exec("SET time_zone = '+08:00'");

        return self::$instance;
    }
}

/**
 * Convenience helper returning the singleton PDO connection.
 */
function getDB(): PDO
{
    return DatabaseConnection::getInstance();
}
