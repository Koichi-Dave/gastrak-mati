<?php
/**
 * Application Constants
 */

declare(strict_types=1);

require_once __DIR__ . '/env.php';

date_default_timezone_set('Asia/Manila');

if (!defined('APP_NAME')) {
    define('APP_NAME', $_ENV['APP_NAME'] ?? 'GasTrak Mati');
}

if (!defined('BASE_URL')) {
    $appUrl = $_ENV['APP_URL'] ?? 'http://localhost/gastrak-mati/public';
    define('BASE_URL', rtrim($appUrl, '/'));
}

if (!defined('ASSETS_URL')) {
    define(
        'ASSETS_URL',
        str_ends_with(BASE_URL, '/public')
            ? substr(BASE_URL, 0, -7) . '/assets'
            : BASE_URL . '/assets'
    );
}

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__));
}

if (!defined('PUBLIC_PATH')) {
    define('PUBLIC_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'public');
}

if (!defined('STORAGE_PATH')) {
    define('STORAGE_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'storage');
}

if (!defined('SRC_PATH')) {
    define('SRC_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'src');
}

if (!defined('API_SECRET_KEY')) {
    define('API_SECRET_KEY', (string) ($_ENV['API_SECRET_KEY'] ?? getenv('API_SECRET_KEY') ?: ''));
}

if (!defined('OUTDATED_DAYS_DEFAULT')) {
    define('OUTDATED_DAYS_DEFAULT', 7);
}

if (!defined('SESSION_TIMEOUT_SECONDS')) {
    define('SESSION_TIMEOUT_SECONDS', 1800);
}

if (!defined('MAX_LOGIN_ATTEMPTS')) {
    define('MAX_LOGIN_ATTEMPTS', 5);
}

if (!defined('LOCKOUT_MINUTES')) {
    define('LOCKOUT_MINUTES', 15);
}

if (!defined('DIRECTION_THRESHOLD_DEFAULT')) {
    define('DIRECTION_THRESHOLD_DEFAULT', 0.50);
}

// Lightweight PSR-4 Autoloader for GasTrak\* classes under src/
if (!defined('GASTRAK_AUTOLOADER_REGISTERED')) {
    define('GASTRAK_AUTOLOADER_REGISTERED', true);

    spl_autoload_register(static function (string $class): void {
        $prefixes = [
            'GasTrak\\'  => SRC_PATH . DIRECTORY_SEPARATOR,
            'Patterns\\' => SRC_PATH . DIRECTORY_SEPARATOR . 'Patterns' . DIRECTORY_SEPARATOR,
            'Bplo\\'     => PUBLIC_PATH . DIRECTORY_SEPARATOR . 'bplo' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR,
        ];

        foreach ($prefixes as $prefix => $baseDir) {
            if (str_starts_with($class, $prefix)) {
                $relativeClass = substr($class, strlen($prefix));
                $file = $baseDir . str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';
                if (is_file($file)) {
                    require_once $file;
                    return;
                }
            }
        }
    });
}
