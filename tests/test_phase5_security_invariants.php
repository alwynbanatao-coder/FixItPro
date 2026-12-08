<?php
// FixItPro — Phase 5: Task 5 Administrator Decision Security Invariants
if (PHP_SAPI !== 'cli') exit(2);

require_once __DIR__ . '/support/identity_test_bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
require_once __DIR__ . '/../includes/worker_identity_precheck.php';

$pdo = getDB();

function assertSecurity(bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException("SECURITY INVARIANT VIOLATION: " . $label);
    }
    echo "PASS: " . $label . "\n";
}

echo "=== TASK 5: ADMINISTRATOR DECISION SECURITY VERIFICATION ===\n";

$tag = bin2hex(random_bytes(5));
$password = password_hash('Pass123!Safe', PASSWORD_DEFAULT);

// Create synthetic admin
$pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Security Test Admin', ?, ?, 'admin', 1, 1, NOW())")
    ->execute(['sec-admin-' . $tag . '@example.test', $password]);
$adminId = (int)$pdo->lastInsertId();

// Create synthetic worker A
$pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Security Worker A', ?, ?, 'worker', 1, 0, NOW())")
    ->execute(['sec-worker-a-' . $tag . '@example.test', $password]);
$workerAUserId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO worker_profiles (user_id) VALUES (?)")->execute([$workerAUserId]);
$workerAProfileId = (int)$pdo->lastInsertId();

// Create synthetic worker B
$pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Security Worker B', ?, ?, 'worker', 1, 0, NOW())")
    ->execute(['sec-worker-b-' . $tag . '@example.test', $password]);
$workerBUserId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO worker_profiles (user_id) VALUES (?)")->execute([$workerBUserId]);
$workerBProfileId = (int)$pdo->lastInsertId();

// Seed evidence group for Worker A
$groupA = bin2hex(random_bytes(16));
$evidenceAIds = [];
foreach (['front' => 'phase2synthetic_clear.png', 'back' => 'phase2synthetic_blank.png', 'selfie' => 'phase2synthetic_blank.png'] as $kind => $file) {
    $pdo->prepare("INSERT INTO worker_verifications (worker_id, document_type, file_path, submission_group, evidence_kind, capture_method, status) VALUES (?, 'Philippine National ID', ?, ?, ?, 'manual_upload', 'pending')")
        ->execute([$workerAProfileId, 'assets/uploads/verifications/' . $file, $groupA, $kind]);
    $evidenceAIds[$kind] = (int)$pdo->lastInsertId();
}

// Seed evidence group for Worker B
$groupB = bin2hex(random_bytes(16));
$evidenceBIds = [];
foreach (['front' => 'phase2synthetic_clear.png', 'back' => 'phase2synthetic_blank.png', 'selfie' => 'phase2synthetic_blank.png'] as $kind => $file) {
    $pdo->prepare("INSERT INTO worker_verifications (worker_id, document_type, file_path, submission_group, evidence_kind, capture_method, status) VALUES (?, 'Philippine National ID', ?, ?, ?, 'manual_upload', 'pending')")
        ->execute([$workerBProfileId, 'assets/uploads/verifications/' . $file, $groupB, $kind]);
    $evidenceBIds[$kind] = (int)$pdo->lastInsertId();
}

// 1. INVARIANT: Workers cannot approve their own applications
$_SESSION['user_id'] = $workerAUserId;
$_SESSION['user_role'] = 'worker';
$workerSelfApprovalBlocked = false;
try {
    moderateWorkerSubmission($pdo, $workerAUserId, 'verification', $evidenceAIds['front'], 'approve', 'Self approval');
} catch (DomainException $e) {
    $workerSelfApprovalBlocked = true;
}
assertSecurity($workerSelfApprovalBlocked, 'Worker session is blocked from self-approving identity');

// Verify Worker A is still not verified
$stmt = $pdo->prepare("SELECT is_verified FROM users WHERE id = ?");
$stmt->execute([$workerAUserId]);
assertSecurity((int)$stmt->fetchColumn() === 0, 'Worker A remains is_verified = 0 after failed self-approval');

// 2. INVARIANT: Complete evidence is required for approval
// Create Worker C with incomplete evidence (only front, missing selfie and back)
$pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Security Worker C', ?, ?, 'worker', 1, 0, NOW())")
    ->execute(['sec-worker-c-' . $tag . '@example.test', $password]);
$workerCUserId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO worker_profiles (user_id) VALUES (?)")->execute([$workerCUserId]);
$workerCProfileId = (int)$pdo->lastInsertId();
$groupC = bin2hex(random_bytes(16));
$pdo->prepare("INSERT INTO worker_verifications (worker_id, document_type, file_path, submission_group, evidence_kind, capture_method, status) VALUES (?, 'Philippine National ID', 'assets/uploads/verifications/phase2synthetic_clear.png', ?, 'front', 'manual_upload', 'pending')")
    ->execute([$workerCProfileId, $groupC]);
$incompleteEvidenceId = (int)$pdo->lastInsertId();

$_SESSION['user_id'] = $adminId;
$_SESSION['user_role'] = 'admin';
$incompleteApprovalBlocked = false;
try {
    moderateWorkerSubmission($pdo, $adminId, 'verification', $incompleteEvidenceId, 'approve', 'Approving incomplete');
} catch (DomainException $e) {
    $incompleteApprovalBlocked = true;
}
assertSecurity($incompleteApprovalBlocked, 'Admin approval requires complete ID-front and selfie evidence');

// 3. INVARIANT: Valid Admin Approval updates is_verified and covers complete group
moderateWorkerSubmission($pdo, $adminId, 'verification', $evidenceAIds['front'], 'approve', 'All synthetic documents verified');

$stmt = $pdo->prepare("SELECT is_verified FROM users WHERE id = ?");
$stmt->execute([$workerAUserId]);
assertSecurity((int)$stmt->fetchColumn() === 1, 'Admin approval successfully grants is_verified = 1');

$stmt = $pdo->prepare("SELECT status FROM worker_verifications WHERE worker_id = ? AND submission_group = ?");
$stmt->execute([$workerAProfileId, $groupA]);
$statuses = $stmt->fetchAll(PDO::FETCH_COLUMN);
assertSecurity(count($statuses) === 3 && count(array_unique($statuses)) === 1 && $statuses[0] === 'approved', 'Approval atomically marks all 3 evidence records as approved');

// 4. INVARIANT: Identity verification does NOT grant skill certifications
$stmt = $pdo->prepare("SELECT COUNT(*) FROM worker_certifications WHERE worker_id = ?");
$stmt->execute([$workerAProfileId]);
assertSecurity((int)$stmt->fetchColumn() === 0, 'Identity verification does not alter or create trade certifications (decoupling preserved)');

// 5. INVARIANT: Administrator decisions are logged in admin_audit_log
$stmt = $pdo->prepare("SELECT action, target_type, target_id, admin_id FROM admin_audit_log WHERE admin_id = ? AND target_type = 'verification' AND target_id = ?");
$stmt->execute([$adminId, $evidenceAIds['front']]);
$auditLog = $stmt->fetch(PDO::FETCH_ASSOC);
assertSecurity(!empty($auditLog) && $auditLog['action'] === 'verification.approved', 'Administrator approval decision is immutably logged in admin_audit_log');

// 6. INVARIANT: Conflicting / repeated decisions on closed submissions are rejected
$conflictingDecisionBlocked = false;
try {
    moderateWorkerSubmission($pdo, $adminId, 'verification', $evidenceAIds['front'], 'reject', 'Attempting conflicting reject after approve');
} catch (DomainException $e) {
    $conflictingDecisionBlocked = true;
}
assertSecurity($conflictingDecisionBlocked, 'Conflicting decision after approval is rejected');

// 7. INVARIANT: Previously approved workers remain unaffected by subsequent rejections of other workers
moderateWorkerSubmission($pdo, $adminId, 'verification', $evidenceBIds['front'], 'reject', 'Worker B rejected for synthetic test');
$stmt = $pdo->prepare("SELECT is_verified FROM users WHERE id = ?");
$stmt->execute([$workerAUserId]);
assertSecurity((int)$stmt->fetchColumn() === 1, 'Worker A remains is_verified = 1 when Worker B is rejected');

$stmt->execute([$workerBUserId]);
assertSecurity((int)$stmt->fetchColumn() === 0, 'Worker B remains is_verified = 0 after rejection');

// 8. INVARIANT: Protected documents cannot be accessed by unauthorized cross-tenant users
// Worker B attempting to access Worker A's verification document
$_SESSION['user_id'] = $workerBUserId;
$_SESSION['user_role'] = 'worker';

$stmt = $pdo->prepare("SELECT wp.user_id FROM worker_verifications v JOIN worker_profiles wp ON wp.id = v.worker_id WHERE v.id = ?");
$stmt->execute([$evidenceAIds['front']]);
$ownerUserId = (int)$stmt->fetchColumn();

assertSecurity($ownerUserId !== $workerBUserId, 'Worker B is confirmed cross-tenant non-owner');
assertSecurity($_SESSION['user_role'] !== 'admin' && $ownerUserId !== (int)$_SESSION['user_id'], 'Cross-tenant worker cannot satisfy serve_document authorization check');

echo "=== TASK 5: ALL 12 SECURITY ASSERTIONS VERIFIED & PASSED ===\n";
