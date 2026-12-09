<?php
/**
 * Motorist Portal — Authenticated & Safe Storage Media Proxy
 * Serves uploaded discrepancy evidence (motorist-owned only) and active station board photos
 * from STORAGE_PATH outside public/.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
initSession();

$type = strtolower(trim((string) ($_GET['type'] ?? '')));
$pdo = getDB();

$relativePath = '';
$expectedBaseDir = '';

if ($type === 'evidence') {
    $motorist = requireMotorist();
    $reportIdRaw = $_GET['report_id'] ?? '';
    if (!ctype_digit((string) $reportIdRaw) || (int) $reportIdRaw <= 0) {
        http_response_code(400);
        exit('Invalid report ID.');
    }

    $stmt = $pdo->prepare(
        'SELECT evidence_path
         FROM price_discrepancy_reports
         WHERE id = :id AND motorist_id = :motorist_id
         LIMIT 1'
    );
    $stmt->execute([
        ':id'          => (int) $reportIdRaw,
        ':motorist_id' => (int) $motorist['id'],
    ]);
    $row = $stmt->fetch();
    if (!$row || empty($row['evidence_path'])) {
        http_response_code(404);
        exit('Evidence file not found.');
    }

    $relativePath = (string) $row['evidence_path'];
    $expectedBaseDir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'evidence';
} elseif ($type === 'board') {
    $stationIdRaw = $_GET['station_id'] ?? '';
    if (!ctype_digit((string) $stationIdRaw) || (int) $stationIdRaw <= 0) {
        http_response_code(400);
        exit('Invalid station ID.');
    }

    $stmt = $pdo->prepare(
        'SELECT board_photo_path
         FROM gasoline_stations
         WHERE id = :id AND is_active = 1
         LIMIT 1'
    );
    $stmt->execute([':id' => (int) $stationIdRaw]);
    $row = $stmt->fetch();
    if (!$row || empty($row['board_photo_path'])) {
        http_response_code(404);
        exit('Station board photo not found.');
    }

    $relativePath = (string) $row['board_photo_path'];
    $expectedBaseDir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'boards';
} else {
    http_response_code(400);
    exit('Unsupported media type.');
}

$cleanRelative = ltrim(str_replace(['\\', '..'], ['/', ''], $relativePath), '/');
$candidatePath = STORAGE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanRelative);

$realBase = realpath($expectedBaseDir);
$realFile = realpath($candidatePath);

if (
    $realBase === false
    || $realFile === false
    || !is_file($realFile)
    || !str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)
) {
    http_response_code(404);
    exit('Media file unavailable.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($realFile);
$allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];

if ($mime === false || !in_array($mime, $allowedMimes, true)) {
    http_response_code(415);
    exit('Unsupported media format.');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($realFile));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
readfile($realFile);
exit;
