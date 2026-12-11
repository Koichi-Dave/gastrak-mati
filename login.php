<?php
/**
 * Convenience root login redirect to the unified portal login page.
 */

declare(strict_types=1);

$query = isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== ''
    ? '?' . $_SERVER['QUERY_STRING']
    : '';

header('Location: public/login.php' . $query);
exit;
