<?php
/**
 * Application Constants
 */

declare(strict_types=1);

require_once __DIR__ . '/env.php';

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
