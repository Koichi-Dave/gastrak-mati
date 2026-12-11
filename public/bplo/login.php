<?php
/**
 * BPLO Admin & Regulatory Portal — Login Redirect
 * Routes BPLO authentication and logout through the unified login portal.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';

initSession();

if (isset($_GET['logout'])) {
    if (!empty($_SESSION['bplo_user']) && is_array($_SESSION['bplo_user'])) {
        $bploUserId = (int) ($_SESSION['bplo_user']['id'] ?? 0);
        $bploEmail = (string) ($_SESSION['bplo_user']['email'] ?? '');

        if ($bploUserId > 0) {
            try {
                logActivity(
                    getDB(),
                    'bplo_user',
                    $bploUserId,
                    'BPLO Logout',
                    $bploEmail !== '' ? "BPLO user {$bploEmail} signed out." : 'BPLO user signed out.'
                );
            } catch (Throwable) {
                // Proceed with session termination even if audit logging fails.
            }
        }
    }

    unset($_SESSION['must_change_password']);
    logoutPortalSession('bplo_user');
    redirect(BASE_URL . '/login.php?role=bplo&logged_out=1');
}

redirect(BASE_URL . '/login.php?role=bplo');
