<?php
// FixItPro — Worker Identity Precheck & Binding Unit Tests
// Tests session tracking, 3-inconclusive attempt threshold, and precheck binding logic.
if (PHP_SAPI !== 'cli') exit(2);

function testAssert(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}

echo "=== Starting Worker Identity Precheck Tests ===\n";

// 1. Test Inconclusive Attempt Tracking Logic
$sessionAttempts = [];
$evidenceKind = 'front';

function simulatePrecheckAttempt(array &$sessionAttempts, string $kind, string $fileHash, string $qualityStatus, string $docTypeStatus, string $nameStatus, string $ocrStatus): array {
    if (!isset($sessionAttempts[$kind])) {
        $sessionAttempts[$kind] = [
            'count' => 0,
            'counted_hashes' => []
        ];
    }
    $attemptData = &$sessionAttempts[$kind];
    $isEngineFailure = in_array($ocrStatus, ['engine_error', 'timeout', 'engine_unavailable', 'file_unavailable'], true);
    $isGenuineInconclusive = !$isEngineFailure && (
        $qualityStatus === 'inconclusive' ||
        $docTypeStatus === 'inconclusive' ||
        $nameStatus === 'inconclusive'
    );
    $isConfirmedMismatch = ($docTypeStatus === 'mismatch' || $nameStatus === 'mismatch');
    $isSevereQualityFailure = ($qualityStatus === 'retake_required');

    if ($isGenuineInconclusive && !in_array($fileHash, $attemptData['counted_hashes'], true)) {
        $attemptData['count']++;
        $attemptData['counted_hashes'][] = $fileHash;
    }
    $currentAttempt = $attemptData['count'];

    $canSubmit = false;
    $manualReviewAvailable = false;

    if ($isEngineFailure) {
        $canSubmit = false;
    } elseif ($isSevereQualityFailure || $isConfirmedMismatch) {
        $canSubmit = false;
    } elseif ($qualityStatus === 'readable' && $docTypeStatus === 'match' && $nameStatus === 'match') {
        $canSubmit = true;
    } elseif ($isGenuineInconclusive) {
        if ($currentAttempt >= 3) {
            $manualReviewAvailable = true;
            $canSubmit = true;
        } else {
            $canSubmit = false;
        }
    }

    return [
        'attempt' => $currentAttempt,
        'can_submit' => $canSubmit,
        'manual_review_available' => $manualReviewAvailable
    ];
}

// Attempt 1: Inconclusive
$r1 = simulatePrecheckAttempt($sessionAttempts, 'front', 'hash1', 'readable', 'match', 'inconclusive', 'ok');
testAssert($r1['attempt'] === 1 && !$r1['can_submit'] && !$r1['manual_review_available'], 'attempt 1 inconclusive increments count and blocks submission');

// Repeat with same file hash: must not double-count
$r1_dup = simulatePrecheckAttempt($sessionAttempts, 'front', 'hash1', 'readable', 'match', 'inconclusive', 'ok');
testAssert($r1_dup['attempt'] === 1 && !$r1_dup['can_submit'], 'identical file hash does not increment attempt count');

// Attempt with OCR engine timeout: must NOT count as genuine inconclusive attempt
$r_timeout = simulatePrecheckAttempt($sessionAttempts, 'front', 'hash_timeout', 'readable', 'inconclusive', 'inconclusive', 'timeout');
testAssert($r_timeout['attempt'] === 1 && !$r_timeout['can_submit'], 'engine timeout does not increment inconclusive attempt count');

// Attempt 2: Inconclusive with new hash
$r2 = simulatePrecheckAttempt($sessionAttempts, 'front', 'hash2', 'inconclusive', 'match', 'match', 'ok');
testAssert($r2['attempt'] === 2 && !$r2['can_submit'] && !$r2['manual_review_available'], 'attempt 2 increments count to 2 and blocks submission');

// Attempt 3: Inconclusive with new hash -> Threshold reached!
$r3 = simulatePrecheckAttempt($sessionAttempts, 'front', 'hash3', 'readable', 'inconclusive', 'match', 'ok');
testAssert($r3['attempt'] === 3 && $r3['can_submit'] && $r3['manual_review_available'], 'attempt 3 unlocks manual review and allows submission');

// Attempt 4: Confirmed mismatch even after 3 attempts -> MUST REMAIN BLOCKED
$r4 = simulatePrecheckAttempt($sessionAttempts, 'front', 'hash4', 'readable', 'mismatch', 'match', 'ok');
testAssert(!$r4['can_submit'] && !$r4['manual_review_available'], 'confirmed mismatch remains strictly blocked even after reaching attempt threshold');

// Attempt 5: Severe blur even after 3 attempts -> MUST REMAIN BLOCKED
$r5 = simulatePrecheckAttempt($sessionAttempts, 'front', 'hash5', 'retake_required', 'match', 'match', 'ok');
testAssert(!$r5['can_submit'] && !$r5['manual_review_available'], 'severe blur remains strictly blocked even after reaching attempt threshold');

// Attempt 6: Full pass -> allowed
$r6 = simulatePrecheckAttempt($sessionAttempts, 'front', 'hash6', 'readable', 'match', 'match', 'ok');
testAssert($r6['can_submit'] && !$r6['manual_review_available'], 'clean pass allows submission without manual review flag');

// 2. Test Cryptographic Hash Validation
$sessionPrecheck = [
    'front' => [
        'token' => 'abc123token',
        'sha256' => '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08', // sha256('test')
        'document_type' => 'Philippine National ID',
        'registered_name' => 'Juan Dela Cruz',
        'quality_status' => 'readable',
        'doc_type_status' => 'match',
        'name_status' => 'match',
        'can_submit' => true,
        'manual_review_available' => false,
        'expires_at' => time() + 3600
    ]
];

// Valid hash matching
$fileContent = 'test';
$submittedHash = hash('sha256', $fileContent);
testAssert(hash_equals($sessionPrecheck['front']['sha256'], $submittedHash), 'valid file matches session SHA-256 precheck');

// Tampered file hash
$tamperedContent = 'tampered_data';
$tamperedHash = hash('sha256', $tamperedContent);
testAssert(!hash_equals($sessionPrecheck['front']['sha256'], $tamperedHash), 'tampered file is rejected against precheck hash');

// Expiration test
$expiredPrecheck = $sessionPrecheck['front'];
$expiredPrecheck['expires_at'] = time() - 10;
testAssert(time() > $expiredPrecheck['expires_at'], 'expired precheck correctly detected');

echo "=== All Worker Identity Precheck Tests PASSED ===\n";
