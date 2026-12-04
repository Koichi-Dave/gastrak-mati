<?php
/**
 * Secure File Upload Helper
 * Validates real MIME type and byte size, storing files under storage/ outside public/.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/constants.php';

/**
 * Validate and store an uploaded file inside STORAGE_PATH/<subDir>.
 *
 * @param array<string, mixed> $file         Entry from $_FILES['field']
 * @param string               $subDir       Relative directory under storage/ (e.g. 'uploads/boards')
 * @param array<string>        $allowedMimes Allowed MIME types
 * @param int                  $maxBytes     Max file size in bytes (default 5 MB)
 * @return array{success: bool, relative_path?: string, filename?: string, error?: string}
 */
function handleSecureUpload(
    array $file,
    string $subDir,
    array $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'],
    int $maxBytes = 5242880
): array {
    if (!isset($file['error']) || is_array($file['error'])) {
        return ['success' => false, 'error' => 'Invalid file upload payload.'];
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'error' => 'File upload failed with code ' . (int) $file['error'] . '.'];
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        return ['success' => false, 'error' => 'File size exceeds allowed limit.'];
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        return ['success' => false, 'error' => 'Invalid uploaded temporary file.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo->file($tmpName);

    $mimeToExt = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    ];

    if ($detectedMime === false || !in_array($detectedMime, $allowedMimes, true) || !isset($mimeToExt[$detectedMime])) {
        return ['success' => false, 'error' => 'Unsupported or disallowed file type.'];
    }

    // Prevent directory traversal outside storage/
    $cleanSubDir = trim(str_replace(['\\', '..'], ['/', ''], $subDir), '/');
    if ($cleanSubDir === '') {
        return ['success' => false, 'error' => 'Invalid storage target directory.'];
    }

    $targetDir = STORAGE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanSubDir);
    if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
        return ['success' => false, 'error' => 'Unable to initialize upload directory.'];
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $mimeToExt[$detectedMime];
    $destination = $targetDir . DIRECTORY_SEPARATOR . $filename;

    if (!move_uploaded_file($tmpName, $destination)) {
        return ['success' => false, 'error' => 'Failed to move uploaded file into storage.'];
    }

    return [
        'success'       => true,
        'filename'      => $filename,
        'relative_path' => $cleanSubDir . '/' . $filename,
    ];
}
