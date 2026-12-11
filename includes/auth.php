<?php
/**
 * Authentication, Session Timeout, CSRF, Lockout & Portal Guards
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/constants.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/functions.php';

/**
 * Initialize PHP session with secure defaults and 30-minute inactivity timeout.
 */
function initSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    $now = time();
    if (isset($_SESSION['last_activity']) && ($now - (int) $_SESSION['last_activity']) > SESSION_TIMEOUT_SECONDS) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                $now - 42000,
                $params['path'],
                $params['domain'] ?? '',
                $params['secure'],
                $params['httponly']
            );
        }
        session_destroy();
        session_start();
        session_regenerate_id(true);
        $_SESSION['_session_expired'] = true;
    }

    $_SESSION['last_activity'] = $now;
}

/**
 * Generate or return the current session CSRF token.
 */
function csrfToken(): string
{
    initSession();
    if (empty($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf_token'];
}

/**
 * Verify a submitted CSRF token against the session token.
 */
function verifyCsrfToken(?string $token): bool
{
    initSession();
    if (empty($token) || empty($_SESSION['_csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['_csrf_token'], $token);
}

/**
 * Render hidden CSRF input field for HTML forms.
 */
function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

/**
 * Determine whether an account record is currently locked out.
 */
function isAccountLocked(array $account): bool
{
    if (empty($account['locked_until'])) {
        return false;
    }
    return strtotime((string) $account['locked_until']) > time();
}

/**
 * Return remaining lockout duration in whole minutes (minimum 1 if still locked).
 */
function getRemainingLockoutMinutes(array $account): int
{
    if (empty($account['locked_until'])) {
        return 0;
    }
    $diff = strtotime((string) $account['locked_until']) - time();
    if ($diff <= 0) {
        return 0;
    }
    return (int) ceil($diff / 60);
}

/**
 * Increment failed login counter and apply 15-minute lockout after MAX_LOGIN_ATTEMPTS.
 * Returns the updated attempt count.
 */
function recordFailedLogin(PDO $pdo, string $table, int $accountId): int
{
    $allowedTables = [
        'bplo_users'       => 'bplo_users',
        'station_accounts' => 'station_accounts',
        'motorist_users'   => 'motorist_users',
    ];

    if (!isset($allowedTables[$table])) {
        throw new InvalidArgumentException('Unsupported auth table for lockout tracking.');
    }

    $safeTable = $allowedTables[$table];
    $stmt = $pdo->prepare("SELECT failed_login_attempts, locked_until FROM {$safeTable} WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $accountId]);
    $row = $stmt->fetch();

    if (!$row) {
        return 0;
    }

    // Reset counter if an old lockout has already expired
    $attempts = (int) $row['failed_login_attempts'];
    if (!empty($row['locked_until']) && strtotime((string) $row['locked_until']) <= time()) {
        $attempts = 0;
    }

    $attempts++;
    $lockUntil = null;
    if ($attempts >= MAX_LOGIN_ATTEMPTS) {
        $lockUntil = date('Y-m-d H:i:s', time() + (LOCKOUT_MINUTES * 60));
    }

    $update = $pdo->prepare(
        "UPDATE {$safeTable}
         SET failed_login_attempts = :attempts,
             locked_until = :locked_until
         WHERE id = :id"
    );
    $update->execute([
        ':attempts'     => $attempts,
        ':locked_until' => $lockUntil,
        ':id'           => $accountId,
    ]);

    return $attempts;
}

/**
 * Reset failed login counter and record last login timestamp on successful auth.
 */
function resetLoginAttempts(PDO $pdo, string $table, int $accountId): void
{
    $allowedTables = [
        'bplo_users'       => 'bplo_users',
        'station_accounts' => 'station_accounts',
        'motorist_users'   => 'motorist_users',
    ];

    if (!isset($allowedTables[$table])) {
        throw new InvalidArgumentException('Unsupported auth table for login reset.');
    }

    $safeTable = $allowedTables[$table];
    $stmt = $pdo->prepare(
        "UPDATE {$safeTable}
         SET failed_login_attempts = 0,
             locked_until = NULL,
             last_login_at = NOW()
         WHERE id = :id"
    );
    $stmt->execute([':id' => $accountId]);
}

/**
 * Require an authenticated BPLO user.
 * Enforces mandatory password-change gate unless $allowPasswordGate is true.
 */
function requireBplo(bool $allowPasswordGate = false): array
{
    initSession();

    if (empty($_SESSION['bplo_user'])) {
        redirect(BASE_URL . '/login.php?role=bplo');
    }

    $user = $_SESSION['bplo_user'];
    if (!$allowPasswordGate && !empty($user['must_change_password'])) {
        redirect(BASE_URL . '/bplo/change-password.php');
    }

    return $user;
}

/**
 * Require an authenticated Station account and enforce registration/password gates.
 */
function requireStation(bool $allowOnboarding = false, bool $allowPasswordChange = false): array
{
    initSession();

    if (empty($_SESSION['station_user'])) {
        redirect(BASE_URL . '/login.php?role=station');
    }

    $stationUser = $_SESSION['station_user'];
    $registrationRequired = !empty($stationUser['must_complete_registration']);
    if (!$allowOnboarding && ($registrationRequired || empty($stationUser['onboarding_completed']))) {
        redirect(BASE_URL . '/station/onboarding.php');
    }
    if (
        !$allowOnboarding
        && !$allowPasswordChange
        && !$registrationRequired
        && !empty($stationUser['must_change_password'])
    ) {
        redirect(BASE_URL . '/station/change-password.php');
    }

    return $stationUser;
}

/**
 * Require an authenticated Motorist user.
 */
function requireMotorist(): array
{
    initSession();

    if (empty($_SESSION['motorist_user'])) {
        redirect(BASE_URL . '/motorist/auth.php');
    }

    return $_SESSION['motorist_user'];
}

/**
 * Clear a single portal session key safely.
 */
function logoutPortalSession(string $sessionKey): void
{
    initSession();
    unset($_SESSION[$sessionKey]);
    session_regenerate_id(true);
}
