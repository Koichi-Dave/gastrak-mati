<?php
/**
 * BPLO Portal — Redirect to BPLO User Accounts (bplo-users.php)
 * Owner: Developer 3 (Dave)
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

requireBplo();
redirect(BASE_URL . '/bplo/bplo-users.php');
