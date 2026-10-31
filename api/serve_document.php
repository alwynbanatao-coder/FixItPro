<?php
/**
 * FixItPro — Authenticated Document & Media Viewer
 * GET /api/serve_document.php?type=verification|certification|proof|portfolio&id=X
 */
require_once __DIR__ . '/../includes/auth.php';

// Approved work samples remain public; every other document requires an active account.
if (($_GET['type'] ?? '') !== 'portfolio' || isLoggedIn()) {
    requireLogin();
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$userRole = $_SESSION['user_role'] ?? '';
$pdo = getDB();

$type = $_GET['type'] ?? '';
$id   = (int)($_GET['id'] ?? 0);
$fileParam = $_GET['file'] ?? '';

$filePath = null;
$mimeType = null;
$downloadName = null;

if ($type === 'verification' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT v.file_path, v.document_type, wp.user_id AS worker_user_id
        FROM worker_verifications v
        JOIN worker_profiles wp ON wp.id = v.worker_id
        WHERE v.id = ?
    ');
    $stmt->execute([$id]);
    $doc = $stmt->fetch();

    if (!$doc) {
        http_response_code(404);
        die('Verification document not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$doc['worker_user_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $doc['file_path'];
    $downloadName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $doc['document_type']);
} elseif ($type === 'certification' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT c.file_path, c.cert_name, wp.user_id AS worker_user_id
        FROM worker_certifications c
        JOIN worker_profiles wp ON wp.id = c.worker_id
        WHERE c.id = ?
    ');
    $stmt->execute([$id]);
    $doc = $stmt->fetch();

    if (!$doc) {
        http_response_code(404);
        die('Certification document not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$doc['worker_user_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $doc['file_path'];
    $downloadName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $doc['cert_name']);
} elseif ($type === 'proof' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT b.proof_image, b.customer_id, b.worker_id
        FROM bookings b
        WHERE b.id = ?
    ');
    $stmt->execute([$id]);
    $booking = $stmt->fetch();

    if (!$booking || empty($booking['proof_image'])) {
        http_response_code(404);
        die('Completion proof image not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$booking['customer_id'] !== $userId && (int)$booking['worker_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $booking['proof_image'];
    $downloadName = 'booking_' . $id . '_proof';
} elseif ($type === 'job' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT b.job_photo, b.customer_id, b.worker_id
        FROM bookings b
        WHERE b.id = ?
    ');
    $stmt->execute([$id]);
    $booking = $stmt->fetch();

    if (!$booking || empty($booking['job_photo'])) {
        http_response_code(404);
        die('Job photo not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$booking['customer_id'] !== $userId && (int)$booking['worker_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $booking['job_photo'];
    $downloadName = 'booking_' . $id . '_job';
} elseif ($type === 'complaint' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT c.evidence_file, c.complainant_id, c.against_id
        FROM complaints c
        WHERE c.id = ?
    ');
    $stmt->execute([$id]);
    $complaint = $stmt->fetch();

    if (!$complaint || empty($complaint['evidence_file'])) {
        http_response_code(404);
        die('Evidence file not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$complaint['complainant_id'] !== $userId && (int)$complaint['against_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $complaint['evidence_file'];
    $downloadName = 'complaint_' . $id . '_evidence';
} elseif ($type === 'portfolio' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT p.file_path, p.status, wp.user_id AS worker_user_id
        FROM portfolio_images p
        JOIN worker_profiles wp ON wp.id = p.worker_id
        WHERE p.id = ?
    ');
    $stmt->execute([$id]);
    $img = $stmt->fetch();

    if (!$img) {
        http_response_code(404);
        die('Portfolio image not found.');
    }

    // Approved portfolio images are public; pending/rejected require Admin or owner
    if ($img['status'] !== 'approved') {
        if ($userRole !== ROLE_ADMIN && (int)$img['worker_user_id'] !== $userId) {
            http_response_code(403);
            die('Access denied.');
        }
    }

    $filePath = $img['file_path'];
    $downloadName = 'portfolio_' . $id;
} elseif ($type === 'worker_id_doc' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT wp.id_document, wp.user_id AS worker_user_id
        FROM worker_profiles wp
        WHERE wp.user_id = ?
    ');
    $stmt->execute([$id]);
    $doc = $stmt->fetch();

    if (!$doc || empty($doc['id_document'])) {
        http_response_code(404);
        die('Worker ID document not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$doc['worker_user_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $doc['id_document'];
    $downloadName = 'worker_' . $id . '_id_document';
}

if (!$filePath) {
    http_response_code(400);
    die('Invalid document request parameters.');
}

// Normalize path
$baseDir = realpath(dirname(__DIR__));
// Ensure relative path uses correct directory separators
$normalizedRelPath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($filePath, '/\\'));
$fullPath = $baseDir . DIRECTORY_SEPARATOR . $normalizedRelPath;

// Fallback search in assets/uploads/verifications/ or assets/uploads/ if plain filename stored
if (!file_exists($fullPath)) {
    $basename = basename($filePath);
    $possiblePaths = [
        $baseDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'verifications' . DIRECTORY_SEPARATOR . $basename,
        $baseDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'certifications' . DIRECTORY_SEPARATOR . $basename,
        $baseDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'proofs' . DIRECTORY_SEPARATOR . $basename,
        $baseDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . $basename,
    ];
    foreach ($possiblePaths as $cand) {
        if (file_exists($cand)) {
            $fullPath = $cand;
            break;
        }
    }
}

$realFullPath = realpath($fullPath);
$realUploadsDir = realpath($baseDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads');

// Prevent path traversal attacks
if (!$realUploadsDir || !$realFullPath || !str_starts_with($realFullPath, $realUploadsDir . DIRECTORY_SEPARATOR) || !is_file($realFullPath)) {
    http_response_code(404);
    die('The requested file could not be found on disk.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($realFullPath);
$ext = pathinfo($realFullPath, PATHINFO_EXTENSION);
$filename = ($downloadName ?: 'document') . '.' . $ext;

// Send headers
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($realFullPath));
header('Content-Disposition: inline; filename="' . addslashes($filename) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

readfile($realFullPath);
exit;
