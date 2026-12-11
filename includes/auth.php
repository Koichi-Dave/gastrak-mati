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
 * Normalize an email for login-attempt tracking (lowercase + trim).
 */
function normalizeLoginEmail(string $email): string
{
    return strtolower(trim((string) $email));
}

/**
 * Check whether email + IP + role is currently locked or near the limit.
 * Returns an array with 'failed_attempts', 'locked_until', 'remaining_minutes'
 * when locked, or null when no active lock exists.
 */
function checkLoginRateLimit(PDO $pdo, string $email, string $ip, string $role): ?array
{
    $normalizedEmail = normalizeLoginEmail($email);
    $safeRole = in_array($role, ['bplo', 'station_manager'], true) ? $role : 'bplo';

    $stmt = $pdo->prepare(
        'SELECT failed_attempts, locked_until
         FROM login_attempts
         WHERE email = :email AND ip_address = :ip AND role = :role
         LIMIT 1'
    );
    $stmt->execute([
        ':email' => $normalizedEmail,
        ':ip'    => $ip,
        ':role'  => $safeRole,
    ]);
    $row = $stmt->fetch();

    if (!$row) {
        return null;
    }

    $attempts = (int) $row['failed_attempts'];
    $lockedUntil = (string) ($row['locked_until'] ?? '');
    $now = time();

    // If a lockout exists and has expired, treat as unlocked
    if (!empty($lockedUntil) && strtotime($lockedUntil) <= $now) {
        return null;
    }

    // If currently locked, return remaining minutes
    if (!empty($lockedUntil) && strtotime($lockedUntil) > $now) {
        $diff = strtotime($lockedUntil) - $now;
        return [
            'failed_attempts' => $attempts,
            'locked_until'    => $lockedUntil,
            'remaining_minutes' => (int) ceil(max($diff, 1) / 60),
        ];
    }

    // Not locked but at or over the attempt limit -> should be locked
    if ($attempts >= MAX_LOGIN_ATTEMPTS) {
        return [
            'failed_attempts' => $attempts,
            'locked_until'    => null,
            'remaining_minutes' => LOCKOUT_MINUTES,
        ];
    }

    return null;
}

/**
 * Record a login attempt (success or failure) for email + IP + role.
 * On success, clears the tracking row. On failure, increments and
 * applies a lockout when the threshold is reached.
 */
function recordLoginAttempt(PDO $pdo, string $email, string $ip, string $role, bool $success): void
{
    $normalizedEmail = normalizeLoginEmail($email);
    $safeRole = in_array($role, ['bplo', 'station_manager'], true) ? $role : 'bplo';

    if ($success) {
        $pdo->prepare(
            'DELETE FROM login_attempts
             WHERE email = :email AND ip_address = :ip AND role = :role'
        )->execute([
            ':email' => $normalizedEmail,
            ':ip'    => $ip,
            ':role'  => $safeRole,
        ]);
        return;
    }

    // Upsert: insert or increment
    $stmt = $pdo->prepare(
        'INSERT INTO login_attempts (email, ip_address, role, failed_attempts, last_attempt_at, locked_until)
         VALUES (:email, :ip, :role, 1, NOW(), NULL)
         ON DUPLICATE KEY UPDATE
           failed_attempts = failed_attempts + 1,
           last_attempt_at = NOW()'
    );
    $stmt->execute([
        ':email' => $normalizedEmail,
        ':ip'    => $ip,
        ':role'  => $safeRole,
    ]);

    // Fetch updated count
    $row = $pdo->prepare(
        'SELECT failed_attempts FROM login_attempts
         WHERE email = :email AND ip_address = :ip AND role = :role LIMIT 1'
    );
    $row->execute([
        ':email' => $normalizedEmail,
        ':ip'    => $ip,
        ':role'  => $safeRole,
    ]);
    $attempts = (int) ($row->fetchColumn() ?? 0);

    if ($attempts >= MAX_LOGIN_ATTEMPTS) {
        $lockUntil = date('Y-m-d H:i:s', time() + (LOCKOUT_MINUTES * 60));
        $update = $pdo->prepare(
            'UPDATE login_attempts
             SET locked_until = :locked_until
             WHERE email = :email AND ip_address = :ip AND role = :role'
        );
        $update->execute([
            ':locked_until' => $lockUntil,
            ':email'        => $normalizedEmail,
            ':ip'           => $ip,
            ':role'         => $safeRole,
        ]);
    }
}

/**
 * Return remaining lockout minutes from a rate-limit check result.
 */
function getLoginLockoutRemainingMinutes(?array $lockInfo): int
{
    if ($lockInfo === null) {
        return 0;
    }
    return (int) max(1, $lockInfo['remaining_minutes'] ?? 0);
}

/**
 * Clear rate-limit lockout records across all IPs for an account email + role.
 * Called when an administrator unlocks an account or issues a temporary password reset.
 */
function clearLoginRateLimitForAccount(PDO $pdo, string $email, string $role): void
{
    $normalizedEmail = normalizeLoginEmail($email);
    if ($normalizedEmail === '') {
        return;
    }
    $safeRole = in_array($role, ['bplo', 'station_manager'], true) ? $role : 'bplo';

    try {
        $stmt = $pdo->prepare(
            'DELETE FROM login_attempts
             WHERE email = :email AND role = :role'
        );
        $stmt->execute([
            ':email' => $normalizedEmail,
            ':role'  => $safeRole,
        ]);
    } catch (Throwable) {
        // Ignore if login_attempts has not been migrated yet on an older environment.
    }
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
