<?php
/**
 * PHP Session & Cookie Management — BPLO Portal Preferences
 *
 * Persists the authenticated BPLO admin's last-used table filter preferences
 * (e.g. Current Prices / Station Records filters) as HttpOnly, SameSite=Lax
 * cookies with a 30-day expiration. Values are JSON-encoded and validated on
 * retrieval so cookie tampering cannot influence queries.
 *
 * Cookies are set via setcookie() and read back via $_COOKIE, satisfying the
 * ITPE 130 "PHP Session and Cookie Management" requirement for the BPLO portal.
 *
 * @requirement PHP Session & Cookie Management (setting, storing, retrieving)
 */

declare(strict_types=1);

namespace Bplo\Preferences;

final class BploPortalPreferences
{
    private const COOKIE_PREFIX = 'bplo_pref_';
    private const TTL_SECONDS = 30 * 24 * 60 * 60; // 30 days

    /**
     * Allowed filter keys per portal page (whitelist prevents cookie-driven
     * injection of arbitrary query parameters).
     *
     * @var array<string, array<int, string>>
     */
    private static array $allowedKeys = [
        'prices-current' => ['fuel_type', 'price_status', 'search'],
        'stations'       => ['account_status', 'onboarding', 'search'],
    ];

    /**
     * Set (or clear) the saved table-filter preference for a BPLO portal page.
     *
     * @param array<string, string|int> $filters
     */
    public static function setTableFilter(string $page, array $filters): void
    {
        if (!isset(self::$allowedKeys[$page])) {
            return;
        }

        $clean = [];
        foreach (self::$allowedKeys[$page] as $key) {
            if (isset($filters[$key]) && $filters[$key] !== '' && $filters[$key] !== null) {
                $clean[$key] = (string) $filters[$key];
            }
        }

        $name = self::COOKIE_PREFIX . $page;
        $value = $clean !== [] ? json_encode($clean, JSON_UNESCAPED_UNICODE) : '';
        $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

        if ($value === '') {
            unset($_COOKIE[$name]);
            if (!headers_sent()) {
                setcookie($name, '', [
                    'expires'  => time() - 3600,
                    'path'     => '/',
                    'secure'   => $isHttps,
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
            return;
        }

        $_COOKIE[$name] = $value;
        if (!headers_sent()) {
            setcookie($name, $value, [
                'expires'  => time() + self::TTL_SECONDS,
                'path'     => '/',
                'secure'   => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    /**
     * Retrieve the saved table-filter preference for a BPLO portal page.
     *
     * @return array<string, string>
     */
    public static function getTableFilter(string $page): array
    {
        if (!isset(self::$allowedKeys[$page])) {
            return [];
        }

        $name = self::COOKIE_PREFIX . $page;
        $raw = $_COOKIE[$name] ?? '';
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $clean = [];
        foreach (self::$allowedKeys[$page] as $key) {
            if (isset($decoded[$key]) && is_string($decoded[$key]) && $decoded[$key] !== '') {
                $clean[$key] = $decoded[$key];
            }
        }
        return $clean;
    }
}
