<?php
/**
 * REST API Authentication & JSON CRUD Middleware
 * Shared across public/bplo/api/, public/station/api/, and public/motorist/api/.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/constants.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';

/**
 * Send a standardized successful JSON API response and terminate execution.
 */
function apiSuccess(mixed $data = null, int $code = 200, array $meta = []): never
{
    $payload = [
        'success' => true,
        'data'    => $data,
    ];

    if ($meta !== []) {
        $payload['meta'] = $meta;
    }

    http_response_code($code);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Send a standardized JSON error response and terminate execution.
 */
function apiError(string $message, int $code = 400, array $errors = []): never
{
    $payload = [
        'success' => false,
        'error'   => $message,
    ];

    if ($errors !== []) {
        $payload['errors'] = $errors;
    }

    http_response_code($code);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Case-insensitive HTTP request header lookup compatible with Apache/XAMPP and CLI/CGI.
 */
function getApiHeader(string $headerName): ?string
{
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $headerName));
    if (isset($_SERVER[$serverKey]) && trim((string) $_SERVER[$serverKey]) !== '') {
        return trim((string) $_SERVER[$serverKey]);
    }

    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            $target = strtolower($headerName);
            foreach ($headers as $key => $value) {
                if (strtolower((string) $key) === $target && trim((string) $value) !== '') {
                    return trim((string) $value);
                }
            }
        }
    }

    return null;
}

/**
 * Enforce Content-Type: application/json on requests carrying a JSON payload
 * (required on POST/PUT/PATCH, and validated on GET/DELETE if Content-Type is sent).
 */
function requireJsonContentType(bool $allowEmptyBodyOnSafeMethods = true): void
{
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
    $hasBody = ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0)) > 0;

    if ($allowEmptyBodyOnSafeMethods && in_array($method, ['GET', 'HEAD', 'DELETE'], true) && !$hasBody) {
        if ($contentType !== '' && stripos($contentType, 'application/json') === false) {
            apiError('Unsupported Content-Type. Expected application/json.', 415);
        }
        return;
    }

    if (stripos($contentType, 'application/json') === false) {
        apiError('Content-Type header must be application/json.', 415);
    }
}

/**
 * Validate that the incoming HTTP method is permitted for the endpoint.
 * Also enforces JSON Content-Type validation and sets JSON response header.
 *
 * @param array<int, string> $allowedMethods e.g. ['GET', 'POST', 'PUT', 'DELETE']
 */
function requireHttpMethod(array $allowedMethods): string
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }

    $normalized = array_values(array_unique(array_map(
        static fn(string $method): string => strtoupper(trim($method)),
        $allowedMethods
    )));

    $currentMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($currentMethod, $normalized, true)) {
        if (!headers_sent()) {
            header('Allow: ' . implode(', ', $normalized));
        }
        apiError(
            sprintf('Method %s not allowed. Allowed methods: %s.', $currentMethod, implode(', ', $normalized)),
            405
        );
    }

    requireJsonContentType(true);

    return $currentMethod;
}

/**
 * Parse and validate a JSON request body from php://input.
 *
 * @return array<string, mixed>
 */
function getJsonInput(bool $required = true): array
{
    requireJsonContentType(false);

    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        if ($required) {
            apiError('Request body must contain valid JSON.', 400);
        }
        return [];
    }

    $decoded = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        apiError('Invalid JSON payload: ' . json_last_error_msg(), 400);
    }

    return $decoded;
}

/**
 * Authenticate an API request via either:
 * 1) X-API-Key header matching API_SECRET_KEY in .env, OR
 * 2) An active authenticated PHP session + valid X-CSRF-Token header.
 *
 * @param string|null $requiredPortal Optional portal scope: 'bplo', 'station', 'motorist', or null (any)
 * @return array{auth_type: string, portal: string, user: array<string, mixed>|null}
 */
function requireApiAuth(?string $requiredPortal = null): array
{
    $apiKey = getApiHeader('X-API-Key');
    if ($apiKey !== null && $apiKey !== '') {
        $expectedKey = defined('API_SECRET_KEY')
            ? API_SECRET_KEY
            : (string) ($_ENV['API_SECRET_KEY'] ?? getenv('API_SECRET_KEY') ?: '');

        if ($expectedKey === '') {
            apiError('API key authentication is not configured on the server.', 500);
        }

        if (!hash_equals($expectedKey, $apiKey)) {
            apiError('Invalid API key.', 401);
        }

        return [
            'auth_type' => 'api_key',
            'portal'    => $requiredPortal ?? 'api',
            'user'      => null,
        ];
    }

    initSession();

    $portalSessionMap = [
        'bplo'     => 'bplo_user',
        'station'  => 'station_user',
        'motorist' => 'motorist_user',
    ];

    if ($requiredPortal !== null) {
        if (!isset($portalSessionMap[$requiredPortal])) {
            apiError('Invalid portal scope specified for API authentication.', 500);
        }
        $candidates = [$requiredPortal => $portalSessionMap[$requiredPortal]];
    } else {
        $candidates = $portalSessionMap;
    }

    $matchedPortal = null;
    $matchedUser = null;

    foreach ($candidates as $portal => $sessionKey) {
        if (!empty($_SESSION[$sessionKey]) && is_array($_SESSION[$sessionKey])) {
            $matchedPortal = $portal;
            $matchedUser = $_SESSION[$sessionKey];
            break;
        }
    }

    if ($matchedPortal === null || $matchedUser === null) {
        apiError(
            'Authentication required. Supply a valid X-API-Key header or an active session with X-CSRF-Token.',
            401
        );
    }

    $csrfToken = getApiHeader('X-CSRF-Token');
    if (!verifyCsrfToken($csrfToken)) {
        apiError('Missing or invalid X-CSRF-Token header.', 403);
    }

    if ($matchedPortal === 'station') {
        if (
            !empty($matchedUser['must_complete_registration'])
            || empty($matchedUser['onboarding_completed'])
        ) {
            apiError('Complete station registration before using the station API.', 403);
        }
        if (!empty($matchedUser['must_change_password'])) {
            apiError('Change your temporary password before using the station API.', 403);
        }
    }

    return [
        'auth_type' => 'session',
        'portal'    => $matchedPortal,
        'user'      => $matchedUser,
    ];
}
