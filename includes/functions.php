<?php
/**
 * Shared Utility & Formatting Helpers
 */

declare(strict_types=1);

/**
 * HTML-escape output safely.
 */
function e(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Format numeric amount in Philippine Peso.
 */
function formatPeso(float|int|string|null $amount, int $decimals = 2): string
{
    if ($amount === null || $amount === '') {
        return '—';
    }
    return '₱' . number_format((float) $amount, $decimals, '.', ',');
}

/**
 * Neutralize spreadsheet formula injection in CSV cell exports.
 */
function csvSafe(string|int|float|null $value): string
{
    $str = (string) ($value ?? '');
    if ($str !== '' && preg_match('/^[\s]*[=+\-@\t\r]/', $str) === 1) {
        return "'" . $str;
    }
    return $str;
}

/**
 * Redirect and halt execution.
 */
function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/**
 * Check if current HTTP request uses POST.
 */
function isPost(): bool
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/**
 * Store a one-time flash message in session.
 */
function setFlash(string $type, string $message): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['_flash'] = [
            'type'    => $type,
            'message' => $message,
        ];
    }
}

/**
 * Retrieve and clear the current flash message.
 */
function getFlash(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['_flash'])) {
        return null;
    }

    $flash = $_SESSION['_flash'];
    unset($_SESSION['_flash']);
    return $flash;
}

/**
 * Send a JSON response and exit.
 */
function jsonResponse(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}
