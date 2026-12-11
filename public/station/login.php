<?php
/**
 * Gasoline Station Portal — Login Redirect
 * Routes Station Manager authentication and logout through the unified login portal.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

initSession();

if (isset($_GET['logout'])) {
    logoutPortalSession('station_user');
    redirect(BASE_URL . '/login.php?role=station&logged_out=1');
}

redirect(BASE_URL . '/login.php?role=station');
