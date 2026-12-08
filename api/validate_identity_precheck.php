<?php
// FixItPro — Instant Government ID Pre-Submission Validation API
// Runs photo-quality, document-type classification, and registered-name matching
// BEFORE the worker submits verification.
header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/worker_identity_ocr.php';
require_once __DIR__ . '/../includes/worker_identity_checks.php';

function precheckJsonResponse(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    precheckJsonResponse(['success' => false, 'error' => 'Method not allowed'], 405);
}

// 1. CSRF Protection
$csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
if (!is_string($csrfHeader) || !hash_equals((string)csrf(), $csrfHeader)) {
    precheckJsonResponse(['success' => false, 'error' => 'Invalid or expired session token. Please refresh.'], 403);
}

// 2. Rate limiting / Anti-hammering (IP persistent window + session burst protection)
$now = microtime(true);
$clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
$rateLimitDir = __DIR__ . '/../storage/private/rate_limits';
$ipKey = hash('sha256', 'ocr_precheck_' . $clientIp);
$rateFile = $rateLimitDir . '/' . $ipKey . '.json';

$ipData = ['ts' => 0.0, 'hits' => []];
if (file_exists($rateFile)) {
    $raw = @file_get_contents($rateFile);
    if ($raw) {
        $decoded = @json_decode($raw, true);
        if (is_array($decoded)) {
            $ipData = $decoded;
        }
    }
}

// Sub-second burst protection (0.5s minimum gap between OCR invocations from same IP)
if (($now - (float)($ipData['ts'] ?? 0)) < 0.5) {
    precheckJsonResponse(['success' => false, 'error' => 'Please wait a moment before trying again.'], 429);
}

// Sliding window: max 30 OCR requests per 10 minutes per IP (persists across session resets)
$window = 600.0;
$cutoff = $now - $window;
$hits = array_values(array_filter($ipData['hits'] ?? [], fn($t) => is_numeric($t) && (float)$t >= $cutoff));
if (count($hits) >= 30) {
    precheckJsonResponse(['success' => false, 'error' => 'Too many verification attempts from your connection. Please wait a few minutes before trying again.'], 429);
}

$hits[] = $now;
$ipData['ts'] = $now;
$ipData['hits'] = $hits;
@file_put_contents($rateFile, json_encode($ipData), LOCK_EX);
$_SESSION['last_identity_precheck_ts'] = $now;

// 3. Authentication & Context Check
$user = getCurrentUser();
$isRegistration = false;
$registeredName = '';
$userId = 0;

$postedFirst = trim((string)($_POST['reg_first_name'] ?? ($_POST['first_name'] ?? '')));
$postedLast  = trim((string)($_POST['reg_last_name'] ?? ($_POST['last_name'] ?? '')));

if ($postedFirst !== '' && $postedLast !== '') {
    // 1. Explicit registration inputs take precedence when provided (e.g. on register.php)
    $isRegistration = true;
    $registeredName = trim($postedFirst . ' ' . $postedLast);
    $userId = $user ? (int)($user['id'] ?? 0) : 0;
} elseif ($user && ($user['role'] ?? '') === ROLE_WORKER) {
    // 2. Existing authenticated worker profile (e.g. on worker/verification.php)
    $registeredName = (string)($user['name'] ?? '');
    $userId = (int)($user['id'] ?? 0);
} elseif (!empty($_SESSION['registration_temp_worker'])) {
    $isRegistration = true;
    $registeredName = (string)($_SESSION['registration_temp_worker']['name'] ?? '');
    $userId = 0;
} else {
    $isRegistration = true;
    $registeredName = '';
    $userId = 0;
}

// 4. Validate Inputs
$clientSeq = (int)($_POST['client_seq'] ?? 0);
$evidenceKind = (string)($_POST['evidence_kind'] ?? 'front');
if (!in_array($evidenceKind, ['front', 'back'], true)) {
    precheckJsonResponse(['success' => false, 'error' => 'Invalid evidence kind.'], 400);
}

$supportedTypes = ['Philippine National ID', 'Philippine Passport', "Driver's License", 'PRC Professional ID', 'UMID'];
$selectedDocType = (string)($_POST['document_type'] ?? '');
if (!in_array($selectedDocType, $supportedTypes, true)) {
    precheckJsonResponse(['success' => false, 'error' => 'Please select a supported government ID type.'], 400);
}

// Applicable single-side document formats are not unnecessarily rejected or asked for back side
if ($evidenceKind === 'back' && $selectedDocType === 'Philippine Passport') {
    precheckJsonResponse(['success' => false, 'error' => 'Philippine Passport is a single-sided document. Only the photo page is required.'], 400);
}

if (!isset($_FILES['photo']) || !is_array($_FILES['photo']) || ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    precheckJsonResponse(['success' => false, 'error' => 'No image file uploaded.'], 400);
}

$uploadedFile = $_FILES['photo'];
$tmpPath = $uploadedFile['tmp_name'];
if (!is_uploaded_file($tmpPath)) {
    precheckJsonResponse(['success' => false, 'error' => 'Invalid file upload.'], 400);
}

$fileSize = (int)$uploadedFile['size'];
if ($fileSize < 1 || $fileSize > MAX_UPLOAD_BYTES) {
    precheckJsonResponse(['success' => false, 'error' => 'Image must be between 1 byte and 5 MB.'], 400);
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($tmpPath);
if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
    precheckJsonResponse(['success' => false, 'error' => 'Only JPG and PNG images are supported.'], 400);
}

$dimensions = @getimagesize($tmpPath);
if (!is_array($dimensions) || $dimensions[0] < 300 || $dimensions[1] < 300) {
    precheckJsonResponse(['success' => false, 'error' => 'Image resolution is too low. Please upload a clear photo of at least 400x300 pixels.'], 400);
}

// 5. Save to private temporary staging
$stagingDir = __DIR__ . '/../storage/private/identity_prechecks';
if (!is_dir($stagingDir)) {
    @mkdir($stagingDir, 0750, true);
    @file_put_contents($stagingDir . '/.htaccess', "Require all denied\nDeny from all\n");
}

$token = bin2hex(random_bytes(16));
$ext = $mime === 'image/png' ? 'png' : 'jpg';
$stagedFilePath = $stagingDir . '/' . $token . '_' . $evidenceKind . '.' . $ext;
if (!@move_uploaded_file($tmpPath, $stagedFilePath)) {
    precheckJsonResponse(['success' => false, 'error' => 'Could not stage image for processing.'], 500);
}

$fileHash = hash_file('sha256', $stagedFilePath);

// 6. Run Tesseract OCR (with timeout & OMP_THREAD_LIMIT=1)
$tesseractExe = 'C:\\Program Files\\Tesseract-OCR\\tesseract.exe';
$ocrStartedAt = microtime(true);
$primaryPsm = ($selectedDocType === 'Philippine National ID') ? '11' : '6';
$ocrResult = workerIdentityOcrImage($stagedFilePath, $tesseractExe, 15, ['preprocess' => true, 'psm' => $primaryPsm]);
$ocrDurationMs = (int)round((microtime(true) - $ocrStartedAt) * 1000);
$ocrStatus = $ocrResult['status'] ?? 'engine_error';

// 7. Assess capture quality using the actual OCR outcome, not a presumed pass.
$quality = workerIdentityImageQuality($stagedFilePath, $ocrStatus);
$qualityReasons = $quality['reasons'] ?? [];
$qualityStatus = 'readable';
if (($quality['status'] ?? '') === 'invalid' || $ocrStatus === 'unsupported_image'
    || array_intersect(['severe_blur','too_dark','overexposed'], $qualityReasons)) {
    $qualityStatus = 'retake_required';
} elseif ($qualityReasons || $ocrStatus === 'unreadable') {
    $qualityStatus = 'inconclusive';
}

$ocrImages = [$evidenceKind => $ocrResult];

// 8. Run Document-Type Matching
$docTypeCheck = workerIdentityClassifyDocument($ocrImages, $selectedDocType);
$docTypeStatus = $docTypeCheck['status'] ?? 'inconclusive'; // 'match', 'mismatch', 'inconclusive'
$detectName = $docTypeCheck['detected'] ?? '';

// 9. Run Registered-Name Matching
$nameCheck = [];
if ($evidenceKind === 'back') {
    $nameStatus = 'not_applicable';
    $extractedCandidate = null;
} elseif ($registeredName === '') {
    $nameStatus = 'inconclusive';
    $extractedCandidate = null;
} else {
    $nameCheck = workerIdentityCompareName($registeredName, $ocrImages, $selectedDocType);
    $nameStatus = match($nameCheck['status'] ?? '') {
        'match' => 'match',
        'mismatch' => 'mismatch',
        default => 'inconclusive'
    };
    $extractedCandidate = $nameCheck['candidate'] ?? null;
}

// 9b. Adaptive fallback OCR pass if primary pass was inconclusive on name or document type
if (($nameStatus !== 'match' || $docTypeStatus === 'inconclusive')
    && $evidenceKind !== 'back'
    && (microtime(true) - $ocrStartedAt) < 9.0) {
    $fallbackPsm = ($primaryPsm === '11') ? '6' : '11';
    $remainingTimeout = max(3, (int)floor(15 - (microtime(true) - $ocrStartedAt)));
    $ocrResult2 = workerIdentityOcrImage($stagedFilePath, $tesseractExe, $remainingTimeout, ['preprocess' => true, 'psm' => $fallbackPsm]);
    if (($ocrResult2['status'] ?? '') === 'ok') {
        $ocrImages2 = [$evidenceKind => $ocrResult2];
        $docTypeCheck2 = workerIdentityClassifyDocument($ocrImages2, $selectedDocType);
        $nameCheck2 = ($registeredName !== '') ? workerIdentityCompareName($registeredName, $ocrImages2, $selectedDocType) : [];
        $nameStatus2 = match($nameCheck2['status'] ?? '') {
            'match' => 'match',
            'mismatch' => 'mismatch',
            default => 'inconclusive'
        };
        if ($nameStatus2 === 'match' || ($nameStatus !== 'match' && !empty($nameCheck2['candidate']))) {
            $ocrResult = $ocrResult2;
            $ocrImages = $ocrImages2;
            $ocrDurationMs = (int)round((microtime(true) - $ocrStartedAt) * 1000);
            if (($docTypeCheck2['status'] ?? '') === 'match') {
                $docTypeCheck = $docTypeCheck2;
                $docTypeStatus = 'match';
                $detectName = $docTypeCheck2['detected'] ?? '';
            }
            $nameCheck = $nameCheck2;
            $nameStatus = $nameStatus2;
            $extractedCandidate = $nameCheck2['candidate'] ?? null;
        } elseif ($docTypeStatus === 'inconclusive' && ($docTypeCheck2['status'] ?? '') === 'match') {
            $docTypeCheck = $docTypeCheck2;
            $docTypeStatus = 'match';
            $detectName = $docTypeCheck2['detected'] ?? '';
        }
    }
}

$confidentWords = array_values(array_filter($ocrResult['words'] ?? [],
    static fn($word): bool => is_array($word) && (float)($word['confidence'] ?? 0) >= 55));
$recognizedLines = array_unique(array_column($confidentWords, 'line'));
$idTextSupported = $ocrStatus === 'ok' && count($confidentWords) >= 4
    && count($recognizedLines) >= 2
    && ($docTypeStatus !== 'inconclusive' || $extractedCandidate !== null);
$documentMarkersRecognized = $idTextSupported && $docTypeStatus !== 'inconclusive';
$holderFieldsRecognized = $extractedCandidate !== null;

// 10. Attempt Tracking & Three-Inconclusive-Attempt Policy
if (!isset($_SESSION['identity_precheck_attempts']) || !is_array($_SESSION['identity_precheck_attempts'])) {
    $_SESSION['identity_precheck_attempts'] = [];
}
$attemptKey = workerIdentityPrecheckAttemptKey($userId, $registeredName, $selectedDocType, $evidenceKind);
if (!isset($_SESSION['identity_precheck_attempts'][$attemptKey])) {
    $_SESSION['identity_precheck_attempts'][$attemptKey] = [
        'count' => 0,
        'counted_hashes' => []
    ];
}

$attemptData = &$_SESSION['identity_precheck_attempts'][$attemptKey];
$isEngineFailure = !in_array($ocrStatus, ['ok', 'unreadable', 'unsupported_image'], true);
$isRejectedImage = $ocrStatus === 'unsupported_image' || ($quality['status'] ?? '') === 'invalid';
$isSevereQualityFailure = ($qualityStatus === 'retake_required');
$isGenuineInconclusive = !$isRejectedImage && workerIdentityPrecheckAttemptEligible($ocrStatus,
    $qualityStatus, $docTypeStatus, $nameStatus, $evidenceKind === 'front' && $registeredName !== '');
$isConfirmedMismatch = ($docTypeStatus === 'mismatch' || ($evidenceKind === 'front' && $nameStatus === 'mismatch'));

// Increment attempt counter for genuine inconclusive results with a new photo
if ($isGenuineInconclusive && !in_array($fileHash, $attemptData['counted_hashes'], true)) {
    $attemptData['count']++;
    $attemptData['counted_hashes'][] = $fileHash;
}
$currentAttempt = $attemptData['count'];

// Determine submission eligibility
$canSubmit = false;
$manualReviewAvailable = false;
$guidance = '';

if ($isEngineFailure) {
    $guidance = 'OCR engine was busy or timed out. Please try capturing or uploading again.';
} elseif ($isRejectedImage) {
    $guidance = 'This image cannot be processed as a valid ID photo. Please upload a clear JPG or PNG image.';
} elseif ($isSevereQualityFailure) {
    $canSubmit = false;
    $guidance = in_array('severe_blur', $qualityReasons, true)
        ? 'Your ID photo is too blurry. Please hold steady and upload a clearer, focused image.'
        : (in_array('too_dark', $qualityReasons, true)
            ? 'The photo is too dark. Please take the photo in good lighting.'
            : 'The photo has severe glare or overexposure. Please avoid bright reflections.');
} elseif ($isConfirmedMismatch) {
    $canSubmit = false;
    if ($docTypeStatus === 'mismatch') {
        $guidance = 'The uploaded document appears to be ' . ($detectName ?: 'a different document') . ', not ' . $selectedDocType . '. Please upload the correct ID.';
    } else {
        $guidance = 'The name on the ID does not match your registered account name (' . $registeredName . '). Please verify your information or upload your own ID.';
    }
} elseif ($evidenceKind === 'back') {
    if ($qualityStatus === 'readable' && $docTypeStatus !== 'mismatch') {
        $canSubmit = true;
        $guidance = 'Back ID photo quality verified. Ready for submission.';
    } elseif ($isGenuineInconclusive) {
        if ($currentAttempt >= 3) {
            $manualReviewAvailable = true;
            $canSubmit = true;
            $guidance = 'You have reached 3 attempts with inconclusive automated screening. You may submit this photo for manual review.';
        } else {
            $remaining = 3 - $currentAttempt;
            $guidance = 'Some details could not be read clearly on the back of your ID. Please retake the photo in flat, well-lit conditions (' . $remaining . ' attempt' . ($remaining === 1 ? '' : 's') . ' remaining before manual review option).';
        }
    }
} elseif ($registeredName === '') {
    $canSubmit = false;
    $guidance = 'Photo quality and document type verified. Please enter your First Name and Last Name above so we can verify that the name matches your ID.';
} elseif ($qualityStatus === 'readable' && $docTypeStatus === 'match' && $nameStatus === 'match') {
    // Full automated pass
    $canSubmit = true;
    $guidance = 'All checks passed. Your ID is ready for submission.';
} elseif ($isGenuineInconclusive) {
    if ($currentAttempt >= 3) {
        $manualReviewAvailable = true;
        $canSubmit = true;
        $guidance = 'You have reached 3 attempts with inconclusive automated screening. You may submit this photo for manual review by platform administrators.';
    } else {
        $remaining = 3 - $currentAttempt;
        $guidance = 'Some details could not be read clearly. Please retake the photo in flat, well-lit conditions (' . $remaining . ' attempt' . ($remaining === 1 ? '' : 's') . ' remaining before manual review option).';
    }
} else {
    $guidance = 'Please review your document photo.';
}
if ((int)($ocrResult['orientation_degrees'] ?? 0) !== 0) {
    $guidance .= ' OCR rotated a temporary copy for screening; the preview still shows your original photo.';
}

// 11. Bind validated result to Session for final submission verification
if (!isset($_SESSION['identity_precheck_results']) || !is_array($_SESSION['identity_precheck_results'])) {
    $_SESSION['identity_precheck_results'] = [];
}

$_SESSION['identity_precheck_results'][$evidenceKind] = [
    'token' => $token,
    'sha256' => $fileHash,
    'staged_path' => $stagedFilePath,
    'document_type' => $selectedDocType,
    'worker_id' => $userId,
    'registration_precheck' => $isRegistration,
    'registered_name' => $registeredName,
    'quality_status' => $qualityStatus,
    'quality_reasons' => $qualityReasons,
    'doc_type_status' => $docTypeStatus,
    'name_status' => $nameStatus,
    'extracted_candidate' => $extractedCandidate,
    'can_submit' => $canSubmit,
    'manual_review_available' => $manualReviewAvailable,
    'ocr_orientation_degrees' => (int)($ocrResult['orientation_degrees'] ?? 0),
    // Privacy-safe diagnostics stay in the bound session. Never persist OCR words,
    // personal text, or image content in application logs.
    'diagnostics' => [
        'ocr_status' => $ocrStatus,
        'ocr_duration_ms' => $ocrDurationMs,
        'ocr_word_count' => count($ocrResult['words'] ?? []),
        'confident_word_count' => count($confidentWords),
        'capture_quality_acceptable' => $qualityStatus === 'readable',
        'document_text_recognized' => $idTextSupported,
        'document_markers_recognized' => $documentMarkersRecognized,
        'holder_name_fields_recognized' => $holderFieldsRecognized,
        'identity_comparison_completed' => in_array($nameStatus, ['match','mismatch'], true),
        'document_type_reason' => (string)($docTypeCheck['reason'] ?? 'document_type_unconfirmed'),
        'name_reason' => (string)($nameCheck['reason'] ?? ($evidenceKind === 'back' ? 'not_applicable' : 'registered_name_incomplete')),
        'name_source' => (string)($nameCheck['source'] ?? ''),
        'document_profile' => (string)($docTypeCheck['profile'] ?? 'unknown'),
    ],
    'attempt_count' => $currentAttempt,
    'created_at' => time(),
    'expires_at' => time() + 3600,
    'ocr_text' => mb_substr($ocrResult['text'] ?? '', 0, 1000)
];

// 12. Cleanup old staged files (> 1 hour old)
try {
    $existingStaged = @glob($stagingDir . '/*_*.*');
    if ($existingStaged) {
        $oneHourAgo = time() - 3600;
        foreach ($existingStaged as $oldFile) {
            if (is_file($oldFile) && @filemtime($oldFile) < $oneHourAgo) {
                @unlink($oldFile);
            }
        }
    }
} catch (Throwable $ignore) {}

// 13. Output JSON Response
precheckJsonResponse([
    'success' => true,
    'client_seq' => $clientSeq,
    'kind' => $evidenceKind,
    'token' => $token,
    'quality' => [
        'status' => $qualityStatus,
        'label' => match($qualityStatus) {
            'readable' => $documentMarkersRecognized ? 'Image clear · ID markers read' : 'Image clear · ID text uncertain',
            'retake_required' => 'Retake Required',
            default => 'Inconclusive'
        },
        'reasons' => $qualityReasons
    ],
    'text_readability' => ['status'=>$idTextSupported ? 'supported' : 'uncertain',
        'label'=>$documentMarkersRecognized ? 'ID markers read' : ($idTextSupported ? 'Name fields read' : 'ID text uncertain')],
    'document_type' => [
        'status' => $docTypeStatus,
        'label' => match($docTypeStatus) {
            'match' => 'Match',
            'mismatch' => 'Mismatch',
            default => 'Inconclusive'
        },
        'detected' => $detectName,
        'selected' => $selectedDocType
    ],
    'name' => [
        'status' => $nameStatus,
        'label' => match($nameStatus) {
            'match' => 'Match',
            'mismatch' => 'Mismatch',
            'not_applicable' => 'Not Applicable',
            default => 'Inconclusive'
        },
        'candidate' => $extractedCandidate ? mb_substr($extractedCandidate, 0, 50) : null
    ],
    'can_submit' => $canSubmit,
    'manual_review_available' => $manualReviewAvailable,
    'attempt' => $currentAttempt,
    'guidance' => $guidance
]);
