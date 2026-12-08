<?php
/**
 * FixItPro — Centralized Secure File Upload Helper
 * Enforces MIME checking via PHP finfo, size limits, and randomized filenames.
 */

if (!defined('MAX_UPLOAD_BYTES')) {
    define('MAX_UPLOAD_BYTES', 5 * 1024 * 1024); // 5 MB
}

/**
 * Validates and securely saves an uploaded file.
 *
 * @param array  $file              The $_FILES item (e.g. $_FILES['document'])
 * @param string $destinationSubdir Subdirectory relative to assets/uploads/ (e.g. 'verifications', 'certifications', 'proofs', 'portfolio')
 * @param array  $allowedMimes      List of allowed MIME types (default: JPEG, PNG, WebP, PDF)
 * @return string                   Relative path from project root (e.g. 'assets/uploads/verifications/abc123.jpg')
 * @throws RuntimeException         On invalid upload, unacceptable MIME, or move failure
 */
function inspectSecureUpload(
    array $file,
    array $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']
): array {
    if (!isset($file['error']) || is_array($file['error'])) {
        throw new RuntimeException('Invalid file upload parameters.');
    }

    switch ($file['error']) {
        case UPLOAD_ERR_OK:
            break;
        case UPLOAD_ERR_NO_FILE:
            throw new RuntimeException('No file was uploaded.');
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            throw new RuntimeException('Uploaded file exceeds the maximum allowed size (5MB).');
        default:
            throw new RuntimeException('An error occurred during file upload (Code: ' . $file['error'] . ').');
    }

    if (!is_string($file['tmp_name'] ?? null) || !is_string($file['name'] ?? null)
        || !is_file($file['tmp_name']) || !is_readable($file['tmp_name'])) {
        throw new RuntimeException('The uploaded file could not be read. Please upload it again.');
    }
    $actualSize = @filesize($file['tmp_name']);
    if ($actualSize === false || $actualSize < 1 || $actualSize > MAX_UPLOAD_BYTES) {
        throw new RuntimeException('File size must not exceed 5MB.');
    }

    $isCli = (php_sapi_name() === 'cli');
    if (!$isCli && !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('Possible file upload attack detected.');
    }

    // Inspect real MIME type via finfo
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detectedMime = @$finfo->file($file['tmp_name']);

    if (!in_array($detectedMime, $allowedMimes, true)) {
        $allowedExtStr = implode(', ', array_map(function($m) {
            return match($m) {
                'image/jpeg' => 'JPG/JPEG',
                'image/png'  => 'PNG',
                'image/webp' => 'WebP',
                'application/pdf' => 'PDF',
                default => $m
            };
        }, $allowedMimes));
        throw new RuntimeException("Invalid file format ($detectedMime). Allowed formats: $allowedExtStr.");
    }

    // Map MIME to canonical safe extension
    $extension = match ($detectedMime) {
        'image/jpeg'        => 'jpg',
        'image/png'         => 'png',
        'image/webp'        => 'webp',
        'application/pdf'   => 'pdf',
        default             => null,
    };

    if (!$extension) {
        throw new RuntimeException('Unsupported file type.');
    }

    // Double-check original client filename does not attempt double-extension or executable tricks
    $clientExt = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    $validClientExts = match ($extension) {
        'jpg'  => ['jpg', 'jpeg'],
        'png'  => ['png'],
        'webp' => ['webp'],
        'pdf'  => ['pdf'],
        default => []
    };
    if (!in_array($clientExt, $validClientExts, true)) {
        throw new RuntimeException('File extension does not match its detected MIME type.');
    }

    $hash = @hash_file('sha256', $file['tmp_name']);
    if (!is_string($hash)) throw new RuntimeException('The uploaded file could not be read. Please upload it again.');
    return ['extension' => $extension, 'size' => $actualSize, 'hash' => $hash];
}

function handleSecureUpload(
    array $file,
    string $destinationSubdir = '',
    array $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'],
    ?callable $beforeMove = null
): string {
    $checked = inspectSecureUpload($file, $allowedMimes);
    $extension = $checked['extension'];
    $isCli = PHP_SAPI === 'cli';
    $baseUploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads';
    $cleanSubdir = preg_replace('/[^A-Za-z0-9_-]/', '', $destinationSubdir);
    $privateSubdirectories = ['verifications', 'resumes'];
    $storePrivately = in_array($cleanSubdir, $privateSubdirectories, true)
        && defined('PRIVATE_STORAGE_PATH')
        && is_string(PRIVATE_STORAGE_PATH)
        && PRIVATE_STORAGE_PATH !== '';
    $targetDir = $baseUploadDir;
    if ($storePrivately) {
        $targetDir = PRIVATE_STORAGE_PATH . DIRECTORY_SEPARATOR . $cleanSubdir;
    } elseif ($destinationSubdir !== '') {
        $targetDir = $baseUploadDir . DIRECTORY_SEPARATOR . $cleanSubdir;
    }

    if (!is_dir($targetDir)) {
        if (!@mkdir($targetDir, $storePrivately ? 0700 : 0755, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Failed to create target upload directory.');
        }
    }

    // Generate cryptographically random filename
    $filename = bin2hex(random_bytes(16)) . '.' . $extension;
    $destinationPath = $targetDir . DIRECTORY_SEPARATOR . $filename;

    $relativeDir = 'assets/uploads' . ($cleanSubdir !== '' ? '/' . $cleanSubdir : '');
    $relativePath = $relativeDir . '/' . $filename;
    // Recovery intent must be durable before a caller-coordinated filesystem move.
    if ($beforeMove !== null) $beforeMove($relativePath);

    $saved = $isCli ? @copy($file['tmp_name'], $destinationPath) : @move_uploaded_file($file['tmp_name'], $destinationPath);
    if (!$saved) {
        throw new RuntimeException('Failed to save uploaded file to destination.');
    }

    @chmod($destinationPath, 0644);
    if (!is_readable($destinationPath) || filesize($destinationPath) !== $checked['size']
        || !hash_equals($checked['hash'], hash_file('sha256', $destinationPath))) {
        throw new RuntimeException('The uploaded file could not be saved completely. Please try again.');
    }
    return $relativePath;
}
