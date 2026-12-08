<?php
// FixItPro — Phase 5: Task 2 Worker Registration End-to-End Verification
if (PHP_SAPI !== 'cli') exit(2);

require_once __DIR__ . '/support/identity_test_bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
require_once __DIR__ . '/../includes/worker_identity_precheck.php';

$pdo = getDB();

function assertCheck(bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException("FAIL: " . $label);
    }
    echo "PASS: " . $label . "\n";
}

echo "=== TASK 2: WORKER REGISTRATION VERIFICATION ===\n";

// 1. Prepare synthetic file fixtures
$clearImg = realpath(__DIR__ . '/../assets/uploads/verifications/phase2synthetic_clear.png');
$blankImg = realpath(__DIR__ . '/../assets/uploads/verifications/phase2synthetic_blank.png');

if (!$clearImg || !$blankImg) {
    throw new RuntimeException("Synthetic fixtures missing.");
}

$tag = bin2hex(random_bytes(5));
$workerEmail = 'phase5-reg-' . $tag . '@example.test';
$workerName = 'Synthetic Phase5 Registered Worker';

// 2. Test Incomplete Upload (Missing Selfie)
$filesMissingSelfie = [
    'identity_front' => [
        'name' => 'national_id_front.png',
        'tmp_name' => $clearImg,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($clearImg),
        'type' => 'image/png'
    ],
    'identity_back' => [
        'name' => 'national_id_back.png',
        'tmp_name' => $blankImg,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($blankImg),
        'type' => 'image/png'
    ]
];

// Create synthetic user in registration state
$pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES (?, ?, ?, 'worker', 1, 0, NOW())")
    ->execute([$workerName, $workerEmail, password_hash('Pass123!Safe', PASSWORD_DEFAULT)]);
$userId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO worker_profiles (user_id) VALUES (?)")->execute([$userId]);
$workerProfileId = (int)$pdo->lastInsertId();

$input = [
    'identity_type' => 'Philippine National ID',
    'capture_mode'  => 'manual'
];

$missingRejected = false;
try {
    submitWorkerIdentityEvidence($pdo, $userId, $input, $filesMissingSelfie);
} catch (RuntimeException $e) {
    $missingRejected = true;
}
assertCheck($missingRejected, 'Missing selfie upload is strictly rejected');

$stmt = $pdo->prepare("SELECT COUNT(*) FROM worker_verifications WHERE worker_id = ?");
$stmt->execute([$workerProfileId]);
assertCheck((int)$stmt->fetchColumn() === 0, 'Incomplete upload creates 0 evidence rows in database');

// 3. Test Invalid Mime / Fake File
$fakeFile = tempnam(sys_get_temp_dir(), 'fake_id');
file_put_contents($fakeFile, 'THIS_IS_NOT_AN_IMAGE_FILE_JUST_PLAIN_TEXT');
$filesInvalid = [
    'identity_front' => [
        'name' => 'fake.png',
        'tmp_name' => $fakeFile,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($fakeFile),
        'type' => 'image/png'
    ],
    'identity_back' => [
        'name' => 'back.png',
        'tmp_name' => $blankImg,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($blankImg),
        'type' => 'image/png'
    ],
    'identity_selfie' => [
        'name' => 'selfie.png',
        'tmp_name' => $blankImg,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($blankImg),
        'type' => 'image/png'
    ]
];

$invalidRejected = false;
try {
    submitWorkerIdentityEvidence($pdo, $userId, $input, $filesInvalid);
} catch (DomainException | RuntimeException $e) {
    $invalidRejected = true;
} finally {
    @unlink($fakeFile);
}
assertCheck($invalidRejected, 'Corrupt / non-image upload is rejected by secure validator');

// 4. Test Complete Valid Worker Submission
$validFiles = [
    'identity_front' => [
        'name' => 'id_front.png',
        'tmp_name' => $clearImg,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($clearImg),
        'type' => 'image/png'
    ],
    'identity_back' => [
        'name' => 'id_back.png',
        'tmp_name' => $blankImg,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($blankImg),
        'type' => 'image/png'
    ],
    'identity_selfie' => [
        'name' => 'selfie.png',
        'tmp_name' => $blankImg,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($blankImg),
        'type' => 'image/png'
    ]
];

submitWorkerIdentityEvidence($pdo, $userId, $input, $validFiles);

$stmt = $pdo->prepare("SELECT id, document_type, file_path, submission_group, evidence_kind, capture_method, status FROM worker_verifications WHERE worker_id = ? ORDER BY id");
$stmt->execute([$workerProfileId]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

assertCheck(count($rows) === 2, 'Complete submission records exactly 2 evidence items (front, selfie)');

$group = $rows[0]['submission_group'];
assertCheck(!empty($group) && strlen($group) === 32, 'Submission group UUID hash is correctly assigned');

foreach ($rows as $row) {
    assertCheck($row['submission_group'] === $group, 'Evidence item shares the same submission group: ' . $row['evidence_kind']);
    assertCheck($row['status'] === 'pending', 'Initial evidence status is strictly pending: ' . $row['evidence_kind']);
    assertCheck($row['capture_method'] === 'manual_upload', 'Capture method is correctly recorded: ' . $row['evidence_kind']);
    assertCheck(str_starts_with($row['file_path'], 'assets/uploads/verifications/'), 'File stored in protected verifications folder: ' . $row['evidence_kind']);
    assertCheck(file_exists(__DIR__ . '/../' . $row['file_path']), 'Uploaded physical file exists on disk: ' . $row['file_path']);
}

// Check worker is still unverified
$stmt = $pdo->prepare("SELECT is_verified FROM users WHERE id = ?");
$stmt->execute([$userId]);
assertCheck((int)$stmt->fetchColumn() === 0, 'Worker remains is_verified = 0 after registration and submission');

// 5. Test Duplicate Submission Attempt while Pending
$duplicateRejected = false;
try {
    submitWorkerIdentityEvidence($pdo, $userId, $input, $validFiles);
} catch (DomainException $e) {
    $duplicateRejected = true;
}
assertCheck($duplicateRejected, 'Duplicate submission while pending is cleanly rejected');

// Ensure still exactly 3 records
$stmt = $pdo->prepare("SELECT COUNT(*) FROM worker_verifications WHERE worker_id = ?");
$stmt->execute([$workerProfileId]);
assertCheck((int)$stmt->fetchColumn() === 2, 'Duplicate attempt preserves original evidence group without clutter');

echo "=== TASK 2 REGISTRATION VERIFICATION: ALL CHECKS PASSED ===\n";

