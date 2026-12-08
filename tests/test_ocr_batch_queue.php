<?php
/**
 * FixItPro — Automated OCR Queue & Batch Processing Integration Test Suite
 *
 * Exercises the production-equivalent batch pipeline (--rehearsal) against
 * the isolated database (fixitpro_identity_phase1_test).
 *
 * Verifies:
 * 1. Multiple pending submissions are selected and processed correctly.
 * 2. Maximum batch size (LIMIT 20) is strictly enforced.
 * 3. Completed submissions are not processed repeatedly (idempotence).
 * 4. Concurrent executions cannot overlap (exclusive MySQL GET_LOCK).
 * 5. Stale processing jobs (> 10 minutes) recover safely while active jobs (< 10 minutes) are skipped.
 * 6. Failed submissions do not block other eligible submissions in the batch.
 * 7. Final administrator decisions and users.is_verified remain completely protected.
 * 8. Previously approved workers are never reprocessed.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FATAL: CLI-only execution is permitted.\n");
    exit(2);
}

require_once __DIR__ . '/../includes/config.php';

$pdo = new PDO(
    'mysql:host=127.0.0.1;port=3307;dbname=fixitpro_identity_phase1_test;charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);

// 1. Strict database safety guard
$identity = $pdo->query('SELECT DATABASE() db, @@port port, @@datadir dir')->fetch();
if ($identity['db'] !== 'fixitpro_identity_phase1_test' || (int)$identity['port'] !== 3307
    || strcasecmp(rtrim(str_replace('/', '\\', $identity['dir']), '\\'), 'C:\\xampp\\mysql\\data') !== 0) {
    fwrite(STDERR, "FATAL: Refusing execution against unauthorized database: {$identity['db']}\n");
    exit(1);
}

function assertCheck(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "PASS: {$label}\n";
}

echo "==========================================================\n";
echo "FixItPro: Automated Queue & Batch Processing Test Suite\n";
echo "Database: fixitpro_identity_phase1_test on 127.0.0.1:3307\n";
echo "==========================================================\n\n";

// ── Clean up any previous test synthetic users and precheck events safely ──
function cleanSyntheticTestRecords(PDO $pdo): void {
    $pdo->exec("
        DELETE e FROM worker_identity_precheck_events e
        JOIN worker_identity_prechecks p ON p.id = e.precheck_id
        JOIN worker_profiles wp ON wp.id = p.worker_id
        JOIN users u ON u.id = wp.user_id
        WHERE u.email LIKE 'batch-queue-%@example.test'
           OR u.email LIKE 'fault-queue-%@example.test'
           OR u.email LIKE 'stale-queue-%@example.test'
           OR u.email LIKE 'approved-queue-%@example.test'
    ");
    $pdo->exec("
        DELETE p FROM worker_identity_prechecks p
        JOIN worker_profiles wp ON wp.id = p.worker_id
        JOIN users u ON u.id = wp.user_id
        WHERE u.email LIKE 'batch-queue-%@example.test'
           OR u.email LIKE 'fault-queue-%@example.test'
           OR u.email LIKE 'stale-queue-%@example.test'
           OR u.email LIKE 'approved-queue-%@example.test'
    ");
    $pdo->exec("
        DELETE FROM users
        WHERE email LIKE 'batch-queue-%@example.test'
           OR email LIKE 'fault-queue-%@example.test'
           OR email LIKE 'stale-queue-%@example.test'
           OR email LIKE 'approved-queue-%@example.test'
    ");
}
cleanSyntheticTestRecords($pdo);

// Verify test fixtures exist
$fixtureClear = 'assets/uploads/verifications/phase2synthetic_clear.png';
$fixtureBlank = 'assets/uploads/verifications/phase2synthetic_blank.png';
if (!is_file(__DIR__ . '/../' . $fixtureClear) || !is_file(__DIR__ . '/../' . $fixtureBlank)) {
    fwrite(STDERR, "FATAL: Synthetic verification fixtures are missing.\n");
    exit(1);
}

// Helper to seed a synthetic worker with verification evidence
function seedWorker(PDO $pdo, string $prefix, int $index, string $frontFile, string $backFile, string $selfieFile, string $status = 'pending', int $isVerified = 0): array
{
    $tag = bin2hex(random_bytes(4));
    $email = "{$prefix}-{$index}-{$tag}@example.test";
    $name = "Synthetic {$prefix} {$index}";

    $stmt = $pdo->prepare("INSERT INTO users(name, email, password, role, is_active, is_verified, email_verified_at) VALUES (?, ?, ?, 'worker', 1, ?, NOW())");
    $stmt->execute([$name, $email, password_hash('TestPass123!', PASSWORD_DEFAULT), $isVerified]);
    $userId = (int)$pdo->lastInsertId();

    $stmt = $pdo->prepare("INSERT INTO worker_profiles(user_id) VALUES (?)");
    $stmt->execute([$userId]);
    $workerId = (int)$pdo->lastInsertId();

    $group = bin2hex(random_bytes(16));

    $evStmt = $pdo->prepare("INSERT INTO worker_verifications(worker_id, document_type, file_path, submission_group, evidence_kind, capture_method, status) VALUES (?, 'Philippine National ID', ?, ?, ?, 'manual_upload', ?)");
    $evStmt->execute([$workerId, $frontFile, $group, 'front', $status]);
    $evStmt->execute([$workerId, $backFile, $group, 'back', $status]);
    $evStmt->execute([$workerId, $selfieFile, $group, 'selfie', $status]);

    return [
        'user_id' => $userId,
        'worker_id' => $workerId,
        'group' => $group,
        'name' => $name,
        'email' => $email,
    ];
}

// Helper to run runner via CLI in rehearsal mode
function runRunner(string $mode = '--rehearsal', array $extraArgs = []): array
{
    $cmd = ['C:\\xampp\\php\\php.exe', __DIR__ . '/../cron/worker_identity_ocr.php', $mode];
    foreach ($extraArgs as $arg) {
        $cmd[] = $arg;
    }

    $pipes = [];
    $proc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    $json = null;
    if ($stdout !== '') {
        $json = json_decode(trim($stdout), true);
    }

    return [
        'code' => $code,
        'stdout' => $stdout,
        'stderr' => $stderr,
        'json' => $json,
    ];
}

// =========================================================================
// TEST 1 & 2: Batch Size Enforcement (LIMIT 20) & Idempotence
// =========================================================================
echo "[1] Seeding 25 pending synthetic submissions for batch size test...\n";
$batchWorkers = [];
for ($i = 1; $i <= 25; $i++) {
    $batchWorkers[] = seedWorker($pdo, 'batch-queue', $i, $fixtureClear, $fixtureBlank, $fixtureBlank);
}
assertCheck(count($batchWorkers) === 25, "Seeded 25 pending worker submissions");

echo "[2] Running first rehearsal batch (should process exactly 20)...\n";
$res1 = runRunner('--rehearsal');
assertCheck($res1['code'] === 0, "First batch exited with code 0");
assertCheck(isset($res1['json']['ocr']), "First batch returned OCR summary");
assertCheck($res1['json']['ocr']['processed'] === 20, "Enforced LIMIT 20: OCR processed exactly 20 (got {$res1['json']['ocr']['processed']})");
assertCheck($res1['json']['checks']['processed'] === 20, "Enforced LIMIT 20: Checks processed exactly 20 (got {$res1['json']['checks']['processed']})");

// Verify 20 precheck records exist in ready_for_review and 5 remain pending
$processedCount = (int)$pdo->query("
    SELECT COUNT(*) FROM worker_identity_prechecks p
    JOIN worker_profiles wp ON wp.id = p.worker_id
    JOIN users u ON u.id = wp.user_id
    WHERE u.email LIKE 'batch-queue-%@example.test' AND p.status = 'ready_for_review'
")->fetchColumn();
assertCheck($processedCount === 20, "Exactly 20 prechecks in ready_for_review status");

echo "[3] Running second rehearsal batch (should process remaining 5)...\n";
$res2 = runRunner('--rehearsal');
assertCheck($res2['code'] === 0, "Second batch exited with code 0");
assertCheck($res2['json']['ocr']['processed'] === 5, "Second batch processed remaining 5 (got {$res2['json']['ocr']['processed']})");
assertCheck($res2['json']['checks']['processed'] === 5, "Second batch checks processed remaining 5 (got {$res2['json']['checks']['processed']})");

$totalProcessed = (int)$pdo->query("
    SELECT COUNT(*) FROM worker_identity_prechecks p
    JOIN worker_profiles wp ON wp.id = p.worker_id
    JOIN users u ON u.id = wp.user_id
    WHERE u.email LIKE 'batch-queue-%@example.test' AND p.status = 'ready_for_review'
")->fetchColumn();
assertCheck($totalProcessed === 25, "All 25 prechecks now in ready_for_review status");

echo "[4] Running third rehearsal batch (Idempotence: should process 0)...\n";
$res3 = runRunner('--rehearsal');
assertCheck($res3['code'] === 0, "Third batch exited with code 0");
assertCheck($res3['json']['ocr']['processed'] === 0, "Idempotence: 0 OCR processed on 3rd run (got {$res3['json']['ocr']['processed']})");
assertCheck($res3['json']['checks']['processed'] === 0, "Idempotence: 0 Checks processed on 3rd run (got {$res3['json']['checks']['processed']})");

// =========================================================================
// TEST 3: Concurrency Protection (Advisory Locking)
// =========================================================================
echo "\n[5] Testing concurrency protection with active MySQL GET_LOCK...\n";
$lockAcquired = (int)$pdo->query("SELECT GET_LOCK('fixitpro_identity_ocr_rehearsal', 0)")->fetchColumn();
assertCheck($lockAcquired === 1, "Acquired rehearsal lock in test harness");

$resLock = runRunner('--rehearsal');
assertCheck($resLock['code'] === 0, "Concurrent runner exited with code 0");
assertCheck(str_contains($resLock['stderr'], "Another OCR batch is currently running"), "Concurrent runner reported active batch and skipped execution");

$pdo->query("SELECT RELEASE_LOCK('fixitpro_identity_ocr_rehearsal')");
echo "PASS: Concurrency lock prevents overlapping batch runs.\n";

// =========================================================================
// TEST 4: Stale Processing Job Recovery
// =========================================================================
echo "\n[6] Testing stale job recovery (> 10 minutes vs < 10 minutes)...\n";
$workerStale = seedWorker($pdo, 'stale-queue', 1, $fixtureClear, $fixtureBlank, $fixtureBlank);
$workerActive = seedWorker($pdo, 'stale-queue', 2, $fixtureClear, $fixtureBlank, $fixtureBlank);

// Seed Stale Worker precheck: status='processing', updated_at = 15 minutes ago
$stmt = $pdo->prepare("
    INSERT INTO worker_identity_prechecks (worker_id, submission_group, status, created_at, updated_at)
    VALUES (?, ?, 'processing', DATE_SUB(NOW(), INTERVAL 15 MINUTE), DATE_SUB(NOW(), INTERVAL 15 MINUTE))
");
$stmt->execute([$workerStale['worker_id'], $workerStale['group']]);

// Seed Active Worker precheck: status='processing', updated_at = 2 minutes ago
$stmt = $pdo->prepare("
    INSERT INTO worker_identity_prechecks (worker_id, submission_group, status, created_at, updated_at)
    VALUES (?, ?, 'processing', DATE_SUB(NOW(), INTERVAL 2 MINUTE), DATE_SUB(NOW(), INTERVAL 2 MINUTE))
");
$stmt->execute([$workerActive['worker_id'], $workerActive['group']]);

echo "Running runner to test stale recovery...\n";
$resStale = runRunner('--rehearsal');
assertCheck($resStale['code'] === 0, "Stale test batch exited with code 0");

// Check stale worker: should now be recovered to ready_for_review
$staleStatus = $pdo->query("SELECT status FROM worker_identity_prechecks WHERE worker_id = {$workerStale['worker_id']}")->fetchColumn();
assertCheck($staleStatus === 'ready_for_review', "Stale job (>10m) recovered to 'ready_for_review' (got '{$staleStatus}')");

// Check active worker: should still be in 'processing' (not touched)
$activeStatus = $pdo->query("SELECT status FROM worker_identity_prechecks WHERE worker_id = {$workerActive['worker_id']}")->fetchColumn();
assertCheck($activeStatus === 'processing', "Active job (<10m) untouched in 'processing' (got '{$activeStatus}')");

// Clean up active worker so it doesn't leave stray processing state
$pdo->exec("DELETE FROM worker_identity_prechecks WHERE worker_id = {$workerActive['worker_id']}");

// =========================================================================
// TEST 5: Fault Isolation (Failed Item Does Not Block Queue)
// =========================================================================
echo "\n[7] Testing fault isolation (invalid account state & unreadable files do not block batch)...\n";
// Worker 1: Account role changed to 'customer' after submission (DomainException in recordWorkerIdentityPrecheck)
// Verifies that Stage 1 catch block catches the error, logs it safely, and isolates the fault
$workerInvalidRole = seedWorker($pdo, 'fault-queue', 1, $fixtureClear, $fixtureBlank, $fixtureBlank);
$pdo->prepare("UPDATE users SET role = 'customer' WHERE id = ?")
    ->execute([$workerInvalidRole['user_id']]);

// Worker 2: Missing file on disk (verifying graceful degradation to file_unavailable -> processing_failed)
$workerMissing = seedWorker($pdo, 'fault-queue', 2, 'assets/uploads/verifications/non_existent_file_xyz.png', $fixtureBlank, $fixtureBlank);

// Worker 3: Normal valid submission (must process successfully despite faults in the same batch)
$workerNormal = seedWorker($pdo, 'fault-queue', 3, $fixtureClear, $fixtureBlank, $fixtureBlank);

$resFault = runRunner('--rehearsal');
assertCheck($resFault['code'] === 0, "Fault test batch exited with code 0");
assertCheck($resFault['json']['ocr']['failed'] >= 1, "Runner caught exception on invalid worker account (got failed={$resFault['json']['ocr']['failed']})");
assertCheck($resFault['json']['ocr']['processed'] >= 1, "Runner successfully processed eligible items despite failure (got processed={$resFault['json']['ocr']['processed']})");

// Normal worker should have reached ready_for_review
$normalStatus = $pdo->query("SELECT status FROM worker_identity_prechecks WHERE worker_id = {$workerNormal['worker_id']}")->fetchColumn();
assertCheck($normalStatus === 'ready_for_review', "Normal worker processed despite adjacent faulty item (got '{$normalStatus}')");

// Missing file worker should have automated checks recommendation = processing_failed
$missingChecks = $pdo->query("SELECT JSON_UNQUOTE(JSON_EXTRACT(ocr_results, '$.automated_checks.recommendation')) FROM worker_identity_prechecks WHERE worker_id = {$workerMissing['worker_id']}")->fetchColumn();
assertCheck($missingChecks === 'processing_failed', "Missing file worker correctly flagged as 'processing_failed' (got '{$missingChecks}')");

// =========================================================================
// TEST 6: Protected Final Decisions & users.is_verified Invariant
// =========================================================================
echo "\n[8] Testing human authority and is_verified immutability...\n";
$verifiedCount = (int)$pdo->query("
    SELECT COUNT(*) FROM users
    WHERE (email LIKE 'batch-queue-%@example.test'
       OR email LIKE 'fault-queue-%@example.test'
       OR email LIKE 'stale-queue-%@example.test')
    AND is_verified = 1
")->fetchColumn();
assertCheck($verifiedCount === 0, "Human authority preserved: 0 synthetic workers automatically verified");

$evidenceModified = (int)$pdo->query("
    SELECT COUNT(*) FROM worker_verifications v
    JOIN worker_profiles wp ON wp.id = v.worker_id
    JOIN users u ON u.id = wp.user_id
    WHERE u.email LIKE 'batch-queue-%@example.test'
      AND v.status <> 'pending'
")->fetchColumn();
assertCheck($evidenceModified === 0, "Evidence status preserved: all 25 evidence sets remain strictly 'pending'");

// =========================================================================
// TEST 7: Approved Workers Are Never Reprocessed
// =========================================================================
echo "\n[9] Testing that approved workers are excluded from queue selection...\n";
$workerApproved = seedWorker($pdo, 'approved-queue', 1, $fixtureClear, $fixtureBlank, $fixtureBlank, 'approved', 1);

$resApproved = runRunner('--rehearsal');
assertCheck($resApproved['code'] === 0, "Approved test batch exited with code 0");
assertCheck($resApproved['json']['ocr']['processed'] === 0, "Approved worker was NOT selected for OCR (got {$resApproved['json']['ocr']['processed']})");

$approvedPrecheckExists = (int)$pdo->query("
    SELECT COUNT(*) FROM worker_identity_prechecks
    WHERE worker_id = {$workerApproved['worker_id']}
")->fetchColumn();
assertCheck($approvedPrecheckExists === 0, "Zero precheck records created for previously approved worker");

// ── Clean up synthetic test records ──
cleanSyntheticTestRecords($pdo);

echo "\n==========================================================\n";
echo "ALL QUEUE & BATCH PROCESSING TESTS PASSED (100% PASS)\n";
echo "==========================================================\n";
