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
function handleSecureUpload(
    array $file,
    string $destinationSubdir = '',
    array $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']
): string {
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

    if ($file['size'] > MAX_UPLOAD_BYTES) {
        throw new RuntimeException('File size must not exceed 5MB.');
    }

    $isCli = (php_sapi_name() === 'cli');
    if (!$isCli && !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('Possible file upload attack detected.');
    }

    // Inspect real MIME type via finfo
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo->file($file['tmp_name']);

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

    $baseUploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads';
    $targetDir = $baseUploadDir;
    if ($destinationSubdir !== '') {
        $cleanSubdir = str_replace(['..', '/', '\\'], '', $destinationSubdir);
        $targetDir = $baseUploadDir . DIRECTORY_SEPARATOR . $cleanSubdir;
    }

    if (!is_dir($targetDir)) {
        if (!mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Failed to create target upload directory.');
        }
    }

    // Generate cryptographically random filename
    $filename = bin2hex(random_bytes(16)) . '.' . $extension;
    $destinationPath = $targetDir . DIRECTORY_SEPARATOR . $filename;

    $saved = $isCli ? copy($file['tmp_name'], $destinationPath) : move_uploaded_file($file['tmp_name'], $destinationPath);
    if (!$saved) {
        throw new RuntimeException('Failed to save uploaded file to destination.');
    }

    @chmod($destinationPath, 0644);

    $relativeDir = 'assets/uploads' . ($destinationSubdir !== '' ? '/' . str_replace(['..', '/', '\\'], '', $destinationSubdir) : '');
    return $relativeDir . '/' . $filename;
}
