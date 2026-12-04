<?php
/**
 * Environment Loader
 * Loads key=value pairs from project root .env into $_ENV and putenv().
 */

declare(strict_types=1);

if (!defined('ENV_LOADED')) {
    define('ENV_LOADED', true);

    $envFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';

    if (is_file($envFile) && is_readable($envFile)) {
        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines !== false) {
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }

                $separatorPos = strpos($trimmed, '=');
                if ($separatorPos === false) {
                    continue;
                }

                $key = trim(substr($trimmed, 0, $separatorPos));
                $value = trim(substr($trimmed, $separatorPos + 1));

                // Strip surrounding single or double quotes
                if (
                    (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                    (str_starts_with($value, "'") && str_ends_with($value, "'"))
                ) {
                    $value = substr($value, 1, -1);
                }

                if ($key !== '' && !array_key_exists($key, $_ENV)) {
                    $_ENV[$key] = $value;
                    $_SERVER[$key] = $value;
                    putenv("{$key}={$value}");
                }
            }
        }
    }
}
