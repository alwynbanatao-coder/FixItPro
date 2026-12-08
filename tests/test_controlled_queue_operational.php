<?php
// FixItPro — Controlled Queue Operational Validation Script
// Strictly runs against fixitpro_identity_phase1_test on port 3307

if (PHP_SAPI !== 'cli') exit(2);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
require_once __DIR__ . '/../includes/worker_identity_ocr.php';
require_once __DIR__ . '/../includes/worker_identity_checks.php';

$testDb = 'fixitpro_identity_phase1_test';
$pdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname={$testDb};charset=utf8mb4", DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// Identity guard
$ident = $pdo->query('SELECT DATABASE() db, @@port port')->fetch();
if ($ident['db'] !== $testDb || (int)$ident['port'] !== 3307) {
    throw new RuntimeException("Test identity check failed! Connected to {$ident['db']}");
}

function assertCheck(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException("FAIL: {$label}");
    echo "PASS: {$label}\n";
}

echo "=== FIXITPRO CONTROLLED QUEUE OPERATIONAL TEST ===\n\n";

// 1. Setup a fresh synthetic worker
$tag = bin2hex(random_bytes(4));
$workerEmail = "operational-test-worker-{$tag}@example.test";
$workerName = "Juan Dela Cruz";

$pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES (?, ?, ?, 'worker', 1, 0, NOW())")
    ->execute([$workerName, $workerEmail, password_hash('Pass123!', PASSWORD_DEFAULT)]);
$userId = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO worker_profiles (user_id) VALUES (?)")->execute([$userId]);
$workerProfileId = (int)$pdo->lastInsertId();

$group = md5("op_test_group_{$tag}");
$frontPath = 'assets/uploads/verifications/phase2synthetic_clear.png';
$selfiePath = 'assets/uploads/verifications/phase2synthetic_blank.png';

$vStmt = $pdo->prepare("INSERT INTO worker_verifications (worker_id, document_type, file_path, submission_group, evidence_kind, capture_method, status) VALUES (?, 'Philippine National ID', ?, ?, ?, 'manual_upload', 'pending')");
$vStmt->execute([$workerProfileId, $frontPath, $group, 'front']);
$vStmt->execute([$workerProfileId, $selfiePath, $group, 'selfie']);

assertCheck(true, "Seeded synthetic pending submission (Worker ID {$workerProfileId}, Group {$group})");

// 2. Pre-execution State Verification
$preQuery = $pdo->prepare("SELECT COUNT(*) FROM worker_identity_prechecks WHERE worker_id = ? AND submission_group = ?");
$preQuery->execute([$workerProfileId, $group]);
assertCheck((int)$preQuery->fetchColumn() === 0, "No precheck record exists before queue execution");

$vCount = $pdo->prepare("SELECT COUNT(*) FROM worker_verifications WHERE worker_id = ? AND submission_group = ? AND status = 'pending'");
$vCount->execute([$workerProfileId, $group]);
assertCheck((int)$vCount->fetchColumn() === 2, "Both verification records (front, selfie) are in pending status");

// 3. Controlled Execution via Scoped Rehearsal
$cmd = sprintf(
    '"C:\\xampp\\php\\php.exe" "C:\\xampp\\htdocs\\Skilledworkers2\\cron\\worker_identity_ocr.php" --rehearsal --worker-id=%d --group=%s 2>&1',
    $workerProfileId,
    $group
);
$out = [];
$code = 0;
exec($cmd, $out, $code);
$rawOutput = implode("\n", $out);
assertCheck($code === 0, "OCR runner executed with exit code 0: {$rawOutput}");

$json = json_decode($rawOutput, true);
assertCheck(is_array($json), "Runner returned valid JSON payload");
assertCheck($json['ocr']['processed'] === 1, "OCR processed exactly 1 submission");
assertCheck($json['checks']['processed'] === 1, "Checks processed exactly 1 submission");

// 4. Post-execution Database Verification
$preStmt = $pdo->prepare("SELECT * FROM worker_identity_prechecks WHERE worker_id = ? AND submission_group = ?");
$preStmt->execute([$workerProfileId, $group]);
$precheck = $preStmt->fetch();
assertCheck(!empty($precheck), "Precheck record created in database");
assertCheck($precheck['status'] === 'ready_for_review', "Precheck status transitioned to ready_for_review");

// Verify OCR results
$ocrData = json_decode($precheck['ocr_results'], true);
assertCheck(isset($ocrData['images']['front']), "OCR extracted data for ID front");
assertCheck(!isset($ocrData['images']['selfie']), "Selfie was NOT processed by OCR (Security/Performance invariant)");

// Verify Automated Checks
$checks = $ocrData['automated_checks'] ?? null;
assertCheck(is_array($checks), "Automated screening checks payload attached");
assertCheck(in_array($checks['recommendation'], ['resubmission_recommended', 'needs_manual_review']), "Advisory recommendation computed");

// Verify Audit Trail
$eventCountStmt = $pdo->prepare("SELECT COUNT(*) FROM worker_identity_precheck_events WHERE precheck_id = ?");
$eventCountStmt->execute([$precheck['id']]);
assertCheck((int)$eventCountStmt->fetchColumn() >= 2, "State transitions tracked in audit events table");

// Verify NO Automated Approval Occurred
$userVerified = (int)$pdo->query("SELECT is_verified FROM users WHERE id = {$userId}")->fetchColumn();
assertCheck($userVerified === 0, "Worker is_verified remains strictly 0 (No automated approval)");

$vStatusAfter = $pdo->prepare("SELECT DISTINCT status FROM worker_verifications WHERE worker_id = ? AND submission_group = ?");
$vStatusAfter->execute([$workerProfileId, $group]);
$statuses = $vStatusAfter->fetchAll(PDO::FETCH_COLUMN);
assertCheck(count($statuses) === 1 && $statuses[0] === 'pending', "Verifications remain pending for administrator decision");

// 5. Test Administrator Decision (Approval)
$admin = $pdo->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1")->fetch();
$adminId = (int)$admin['id'];
$_SESSION['user_id'] = $adminId;
$_SESSION['user_role'] = 'admin';

$frontRow = $pdo->query("SELECT id FROM worker_verifications WHERE worker_id = {$workerProfileId} AND submission_group = '{$group}' AND evidence_kind = 'front'")->fetch();
$frontId = (int)$frontRow['id'];

moderateWorkerSubmission($pdo, $adminId, 'verification', $frontId, 'approve', 'Identity verified in controlled operational test');

$userVerifiedAfter = (int)$pdo->query("SELECT is_verified FROM users WHERE id = {$userId}")->fetchColumn();
assertCheck($userVerifiedAfter === 1, "Administrator approval successfully activated worker is_verified = 1");

$vStatusApproved = $pdo->prepare("SELECT DISTINCT status FROM worker_verifications WHERE worker_id = ? AND submission_group = ?");
$vStatusApproved->execute([$workerProfileId, $group]);
$appStatuses = $vStatusApproved->fetchAll(PDO::FETCH_COLUMN);
assertCheck(count($appStatuses) === 1 && $appStatuses[0] === 'approved', "All evidence records atomically transitioned to approved");

echo "\n=== ALL CONTROLLED QUEUE OPERATIONAL CHECKS PASSED ===\n";
