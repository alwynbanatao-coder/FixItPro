<?php
// FixItPro — Test Single-Submission Targeting & Isolation in Precheck Pipeline
// Strictly executes against isolated test schema fixitpro_identity_phase1_test on port 3307.

if (PHP_SAPI !== 'cli') exit(2);

require_once 'C:/xampp/htdocs/Skilledworkers2/includes/config.php';
require_once 'C:/xampp/htdocs/Skilledworkers2/includes/auth.php';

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

echo "=== TEST: SINGLE-SUBMISSION SCOPING & ISOLATION ===\n\n";

// ── Check 1: CLI Argument Validation ──
$out = [];
$code = 0;
exec('"C:\\xampp\\php\\php.exe" "C:\\xampp\\htdocs\\Skilledworkers2\\cron\\worker_identity_ocr.php" --rehearsal --worker-id=abc --group=123 2>&1', $out, $code);
assertCheck($code === 2, 'Malformed --worker-id / --group arguments rejected with Exit 2');

$out = [];
$code = 0;
exec('"C:\\xampp\\php\\php.exe" "C:\\xampp\\htdocs\\Skilledworkers2\\cron\\worker_identity_ocr.php" --rehearsal --worker-id=22 2>&1', $out, $code);
assertCheck($code === 2, 'Missing companion --group argument rejected with Exit 2');

// ── Check 2: Setup Two Distinct Pending Submissions ──
$workers = $pdo->query("SELECT wp.id as profile_id, wp.user_id, u.name, u.is_verified FROM worker_profiles wp JOIN users u ON wp.user_id = u.id LIMIT 2")->fetchAll();
if (count($workers) < 2) throw new RuntimeException("Need at least 2 workers in {$testDb}");

$workerA = $workers[0];
$workerB = $workers[1];
$initVerifiedA = (int)$workerA['is_verified'];
$initVerifiedB = (int)$workerB['is_verified'];

$groupA = md5('test_group_A_' . microtime(true));
$groupB = md5('test_group_B_' . microtime(true));

// Clean any previous test data for these groups
$pdo->prepare("DELETE FROM worker_identity_precheck_events WHERE precheck_id IN (SELECT id FROM worker_identity_prechecks WHERE submission_group IN (?, ?))")->execute([$groupA, $groupB]);
$pdo->prepare("DELETE FROM worker_identity_prechecks WHERE submission_group IN (?, ?)")->execute([$groupA, $groupB]);
$pdo->prepare("DELETE FROM worker_verifications WHERE submission_group IN (?, ?)")->execute([$groupA, $groupB]);

// Insert 3-piece evidence for Worker A
$vStmt = $pdo->prepare("INSERT INTO worker_verifications (worker_id, document_type, file_path, submission_group, evidence_kind, capture_method, status) VALUES (?, 'Philippine National ID', ?, ?, ?, 'manual_upload', 'pending')");
$vStmt->execute([$workerA['profile_id'], 'assets/uploads/verifications/phase2synthetic_clear.png', $groupA, 'front']);
$vStmt->execute([$workerA['profile_id'], 'assets/uploads/verifications/phase2synthetic_clear.png', $groupA, 'back']);
$vStmt->execute([$workerA['profile_id'], 'assets/uploads/verifications/phase2synthetic_clear.png', $groupA, 'selfie']);

// Insert 3-piece evidence for Worker B
$vStmt->execute([$workerB['profile_id'], 'assets/uploads/verifications/phase2synthetic_clear.png', $groupB, 'front']);
$vStmt->execute([$workerB['profile_id'], 'assets/uploads/verifications/phase2synthetic_clear.png', $groupB, 'back']);
$vStmt->execute([$workerB['profile_id'], 'assets/uploads/verifications/phase2synthetic_clear.png', $groupB, 'selfie']);

assertCheck(true, "Seeded Submission A (Worker {$workerA['profile_id']}, Group {$groupA}) and Submission B (Worker {$workerB['profile_id']}, Group {$groupB})");

// ── Check 3: Execute Scoped Runner for Submission A Only ──
$cmd = sprintf(
    '"C:\\xampp\\php\\php.exe" "C:\\xampp\\htdocs\\Skilledworkers2\\cron\\worker_identity_ocr.php" --rehearsal --worker-id=%d --group=%s 2>&1',
    (int)$workerA['profile_id'],
    $groupA
);
$out = [];
$code = 0;
exec($cmd, $out, $code);
$jsonOutput = implode("\n", $out);
assertCheck($code === 0, "Scoped runner executed with exit code 0: {$jsonOutput}");

$decoded = json_decode($jsonOutput, true);
assertCheck(is_array($decoded) && isset($decoded['target']), 'Output confirms targeted execution metadata');
assertCheck((int)$decoded['target']['worker_id'] === (int)$workerA['profile_id'], 'Target worker_id matches Worker A');
assertCheck($decoded['target']['submission_group'] === $groupA, 'Target submission_group matches Group A');
assertCheck($decoded['ocr']['processed'] === 1, 'Stage 1 processed exactly 1 targeted group');
assertCheck($decoded['checks']['processed'] === 1, 'Stage 2 processed exactly 1 targeted group');

// ── Check 4: Verify Submission A was processed & Submission B remained UNTOUCHED ──
// Submission A
$precheckA = $pdo->prepare("SELECT * FROM worker_identity_prechecks WHERE worker_id = ? AND submission_group = ?");
$precheckA->execute([$workerA['profile_id'], $groupA]);
$rowA = $precheckA->fetch();
assertCheck($rowA !== false, 'Worker A precheck record was created in database');
assertCheck(in_array($rowA['status'], ['ready_for_review', 'needs_resubmission'], true), "Worker A precheck status is {$rowA['status']}");

// Submission B Isolation Check
$precheckB = $pdo->prepare("SELECT * FROM worker_identity_prechecks WHERE worker_id = ? AND submission_group = ?");
$precheckB->execute([$workerB['profile_id'], $groupB]);
$rowB = $precheckB->fetch();
assertCheck($rowB === false, 'CRITICAL ISOLATION: Worker B has ZERO rows in worker_identity_prechecks');

$verifsB = $pdo->prepare("SELECT DISTINCT status FROM worker_verifications WHERE worker_id = ? AND submission_group = ?");
$verifsB->execute([$workerB['profile_id'], $groupB]);
$statusesB = $verifsB->fetchAll(PDO::FETCH_COLUMN);
assertCheck($statusesB === ['pending'], 'CRITICAL ISOLATION: Worker B verifications remain strictly pending');

$eventsB = $pdo->prepare("SELECT COUNT(*) FROM worker_identity_precheck_events e JOIN worker_identity_prechecks p ON e.precheck_id = p.id WHERE p.submission_group = ?");
$eventsB->execute([$groupB]);
assertCheck((int)$eventsB->fetchColumn() === 0, 'CRITICAL ISOLATION: Worker B has ZERO precheck audit events');

// Check events created during Run 1
$eventCountRun1 = (int)$pdo->query("SELECT COUNT(*) FROM worker_identity_precheck_events WHERE precheck_id = {$rowA['id']}")->fetchColumn();
assertCheck($eventCountRun1 > 0, "Run 1 created audit event trail (Count = {$eventCountRun1})");

// ── Check 5: Idempotence & Second Execution Safety (Requirement 12) ──
$out2 = [];
$code2 = 0;
exec($cmd, $out2, $code2);
$jsonOutput2 = implode("\n", $out2);
assertCheck($code2 === 0, "Second execution ran cleanly: {$jsonOutput2}");
$decoded2 = json_decode($jsonOutput2, true);
assertCheck($decoded2['ocr']['processed'] === 0, 'Second run Stage 1 made 0 duplicate OCR extractions (query excluded already-completed precheck)');
assertCheck($decoded2['checks']['processed'] === 0, 'Second run Stage 2 made 0 duplicate check executions');

// Verify precheck row count for Worker A is STILL 1
$countA = (int)$pdo->query("SELECT COUNT(*) FROM worker_identity_prechecks WHERE submission_group = '{$groupA}'")->fetchColumn();
assertCheck((int)$countA === 1, 'Second run did not create duplicate precheck rows (Count = 1)');

// Verify events count for Worker A did not grow
$eventCountRun2 = (int)$pdo->query("SELECT COUNT(*) FROM worker_identity_precheck_events WHERE precheck_id = {$rowA['id']}")->fetchColumn();
assertCheck($eventCountRun1 === $eventCountRun2, "Audit event trail preserved without duplicate transitions (Run 1: {$eventCountRun1}, Run 2: {$eventCountRun2})");

// ── Check 6: users.is_verified Immutability ──
$userA = (int)$pdo->query("SELECT is_verified FROM users WHERE id = {$workerA['user_id']}")->fetchColumn();
$userB = (int)$pdo->query("SELECT is_verified FROM users WHERE id = {$workerB['user_id']}")->fetchColumn();
assertCheck($userA === $initVerifiedA, "Worker A users.is_verified unchanged (Initial: {$initVerifiedA}, After: {$userA})");
assertCheck($userB === $initVerifiedB, "Worker B users.is_verified unchanged (Initial: {$initVerifiedB}, After: {$userB})");

// ── Clean Up Test Data ──
$pdo->prepare("DELETE FROM worker_identity_precheck_events WHERE precheck_id IN (SELECT id FROM worker_identity_prechecks WHERE submission_group IN (?, ?))")->execute([$groupA, $groupB]);
$pdo->prepare("DELETE FROM worker_identity_prechecks WHERE submission_group IN (?, ?)")->execute([$groupA, $groupB]);
$pdo->prepare("DELETE FROM worker_verifications WHERE submission_group IN (?, ?)")->execute([$groupA, $groupB]);
echo "\nCleaned up synthetic test records from {$testDb}.\n";

echo "\n=== ALL 14 SINGLE-SUBMISSION TARGETING & ISOLATION TESTS PASSED ===\n";
