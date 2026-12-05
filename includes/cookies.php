<?php
/**
 * PHP Cookie Management Helpers
 * Stores user preferences securely using HttpOnly, SameSite=Lax, 30-day expiry cookies.
 */

declare(strict_types=1);

const GASTRAK_COOKIE_TTL_SECONDS = 30 * 24 * 60 * 60; // 30 days
const GASTRAK_COOKIE_PREF_FUEL = 'gastrak_pref_fuel';
const GASTRAK_COOKIE_PREF_BARANGAY = 'gastrak_pref_barangay';
const GASTRAK_COOKIE_LAST_PORTAL = 'gastrak_last_portal';

/**
 * Set or clear a cookie with HttpOnly, SameSite=Lax, and conditional Secure flag.
 */
function setSecurePreferenceCookie(
    string $name,
    string $value,
    int $ttlSeconds = GASTRAK_COOKIE_TTL_SECONDS
): bool {
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $isDeleting = ($value === '');

    if ($isDeleting) {
        unset($_COOKIE[$name]);
    } else {
        $_COOKIE[$name] = $value;
    }

    if (headers_sent()) {
        return false;
    }

    return setcookie($name, $value, [
        'expires'  => $isDeleting ? time() - 3600 : time() + $ttlSeconds,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * Persist the motorist's preferred fuel type and barangay filter across visits (30 days).
 */
function setMotoristPreferences(?int $fuelTypeId, ?string $barangay): void
{
    if ($fuelTypeId !== null && $fuelTypeId > 0) {
        setSecurePreferenceCookie(GASTRAK_COOKIE_PREF_FUEL, (string) $fuelTypeId);
    } else {
        setSecurePreferenceCookie(GASTRAK_COOKIE_PREF_FUEL, '');
    }

    $cleanBarangay = $barangay !== null
        ? trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $barangay))
        : '';

    if ($cleanBarangay !== '') {
        setSecurePreferenceCookie(GASTRAK_COOKIE_PREF_BARANGAY, substr($cleanBarangay, 0, 100));
    } else {
        setSecurePreferenceCookie(GASTRAK_COOKIE_PREF_BARANGAY, '');
    }
}

/**
 * Retrieve the motorist's saved fuel type ID and barangay preference from cookies.
 *
 * @return array{fuel_type_id: int|null, barangay: string|null}
 */
function getMotoristPreferences(): array
{
    $rawFuel = $_COOKIE[GASTRAK_COOKIE_PREF_FUEL] ?? '';
    $fuelTypeId = (is_string($rawFuel) && ctype_digit($rawFuel) && (int) $rawFuel > 0)
        ? (int) $rawFuel
        : null;

    $rawBarangay = $_COOKIE[GASTRAK_COOKIE_PREF_BARANGAY] ?? '';
    $barangay = is_string($rawBarangay) ? trim($rawBarangay) : '';
    $barangay = $barangay !== '' ? substr($barangay, 0, 100) : null;

    return [
        'fuel_type_id' => $fuelTypeId,
        'barangay'     => $barangay,
    ];
}

/**
 * Remember the user's last visited portal ('motorist', 'station', or 'bplo') for 30 days.
 */
function setLastPortalHint(string $portal): void
{
    $normalized = strtolower(trim($portal));
    $allowedPortals = ['motorist', 'station', 'bplo'];

    if (!in_array($normalized, $allowedPortals, true)) {
        return;
    }

    setSecurePreferenceCookie(GASTRAK_COOKIE_LAST_PORTAL, $normalized);
}

/**
 * Retrieve the user's last visited portal hint, or null if unset/invalid.
 */
function getLastPortalHint(): ?string
{
    $raw = $_COOKIE[GASTRAK_COOKIE_LAST_PORTAL] ?? '';
    if (!is_string($raw)) {
        return null;
    }

    $normalized = strtolower(trim($raw));
    return in_array($normalized, ['motorist', 'station', 'bplo'], true) ? $normalized : null;
}
