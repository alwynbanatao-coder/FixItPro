<?php
declare(strict_types=1);

/**
 * FixItPro — Phase 4A Worker Resume & Skills Profiling Test Suite
 *
 * Runs exclusively against the isolated test database: fixitpro_phase3_test on port 3307.
 * Validates:
 * 1. Profile creation & editing with 0 years experience (beginner support).
 * 2. Saving declared skills, tools, and platform/category safety pledges.
 * 3. General category eligibility transitions (House Cleaning, Carpentry, etc.).
 * 4. Restricted category pending-review transitions (Plumbing, Electrical, HVAC).
 * 5. Optional PDF resume upload and persistence.
 * 6. Tenant-isolated resume document serving and customer denial (403).
 * 7. Safe preservation of existing category configurations.
 */

// Strict safety check: Isolated test database only
putenv('DB_NAME=fixitpro_phase3_test');
putenv('DB_PORT=3307');

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/classes/WorkerCategoryEligibilityService.php';
require_once __DIR__ . '/../includes/classes/WorkerResumeService.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
require_once __DIR__ . '/../includes/numeric_validation.php';
require_once __DIR__ . '/../includes/profile_uploads.php';

$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=fixitpro_phase3_test;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

// Verify database identity
$currentDb = $pdo->query('SELECT DATABASE()')->fetchColumn();
$currentPort = (int)$pdo->query('SELECT @@port')->fetchColumn();

if ($currentDb !== 'fixitpro_phase3_test' || $currentPort !== 3307) {
    echo "FATAL SAFETY VIOLATION: Connected to {$currentDb} on port {$currentPort}. Expected fixitpro_phase3_test on port 3307.\n";
    exit(1);
}

echo "=== FIXITPRO PHASE 4A WORKER RESUME & SKILLS PROFILING TEST SUITE ===\n";
echo "Target Database: {$currentDb} (Port {$currentPort})\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(bool $condition, string $testName, string $details = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo "[PASS] {$testName}\n";
    } else {
        $failCount++;
        echo "[FAIL] {$testName}" . ($details ? ": {$details}" : '') . "\n";
    }
}

// Helper: Seed or reset a synthetic test worker
function seedSyntheticWorker(PDO $pdo, string $email, string $name, bool $isVerified = true): array {
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $userId = (int)$stmt->fetchColumn();

    if ($userId > 0) {
        $stmtWp = $pdo->prepare('SELECT id FROM worker_profiles WHERE user_id = ?');
        $stmtWp->execute([$userId]);
        $wpId = (int)$stmtWp->fetchColumn();

        if ($wpId === 0) {
            $pdo->prepare('INSERT INTO worker_profiles (user_id, hourly_rate, minimum_billable_hours, experience_years, bio) VALUES (?, 350.00, 1, 0, "")')->execute([$userId]);
            $wpId = (int)$pdo->lastInsertId();
        } else {
            $pdo->prepare('DELETE FROM worker_services WHERE worker_id = ?')->execute([$wpId]);
            $pdo->prepare('DELETE FROM worker_certifications WHERE worker_id = ?')->execute([$wpId]);
            $pdo->prepare('UPDATE worker_profiles SET bio="", experience_years=0, resume_completed_at=NULL, safety_pledge_agreed_at=NULL, resume_file_path=NULL, work_history_json=NULL, tools_declared_json=NULL WHERE id=?')
                ->execute([$wpId]);
        }

        $pdo->prepare('UPDATE users SET is_active=1, is_verified=?, email_verified_at=NOW() WHERE id=?')
            ->execute([$isVerified ? 1 : 0, $userId]);
    } else {
        $pdo->prepare(
            'INSERT INTO users (name, email, password, phone, role, is_active, is_verified, email_verified_at, created_at)
             VALUES (?, ?, ?, "09170001111", "worker", 1, ?, NOW(), NOW())'
        )->execute([$name, $email, password_hash('SecretPassword123!', PASSWORD_DEFAULT), $isVerified ? 1 : 0]);
        $userId = (int)$pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO worker_profiles (user_id, hourly_rate, minimum_billable_hours, experience_years, bio)
             VALUES (?, 350.00, 1, 0, "")'
        )->execute([$userId]);
        $wpId = (int)$pdo->lastInsertId();
    }

    $uStmt = $pdo->prepare('SELECT * FROM users WHERE id=?'); $uStmt->execute([$userId]); $u = $uStmt->fetch();
    $wStmt = $pdo->prepare('SELECT * FROM worker_profiles WHERE id=?'); $wStmt->execute([$wpId]); $w = $wStmt->fetch();
    return [$u, $w];
}

$eligibilityService = new WorkerCategoryEligibilityService($pdo);

// -----------------------------------------------------------------------------
// Test 1: Worker Profile Creation & Editing with Beginner Experience (0 Years)
// -----------------------------------------------------------------------------
echo "--- Test Group 1: Beginner Profile Creation & Editing ---\n";
[$user1, $wp1] = seedSyntheticWorker($pdo, 'beginner.worker@example.test', 'Juan Beginner', true);

$revision1 = workerProfileRevision($pdo, $user1, $wp1);
$input1 = [
    'profile_revision' => $revision1,
    'name' => 'Juan Beginner',
    'phone' => '09171234567',
    'address' => 'Bacolod City',
    'experience_years' => 0,
    'bio' => 'Eager entry-level cleaner dedicated to spotless homes and professional service.',
    'work_history' => 'Informal residential cleaning for family and neighbors (2024-2026)',
    'tools_declared' => 'Heavy-duty mop, broom, microfiber cloths, scrub brushes, vacuum',
    'agree_safety_pledge' => '1',
    'hourly_rate' => '250.00',
    'minimum_billable_hours' => '1',
    'service_radius_km' => '10',
    'services' => [3], // House Cleaning (General)
    'category_skills' => [3 => 'Floor scrubbing, tile descaling, window washing'],
    'category_tools' => [3 => 'Vacuum cleaner, mop, squeegee, sanitizing kit'],
    'category_safety' => [3 => '1'],
];

$saveResult1 = saveWorkerProfile($pdo, (int)$user1['id'], $input1);
assertTest($saveResult1['password_changed'] === false, 'TC-01: Profile saved successfully without error');

// Verify database values
$wpCheckStmt = $pdo->prepare('SELECT * FROM worker_profiles WHERE id=?');
$wpCheckStmt->execute([$wp1['id']]);
$updatedWp1 = $wpCheckStmt->fetch();

assertTest((int)$updatedWp1['experience_years'] === 0, 'TC-02: Beginner experience 0 years persisted correctly');
assertTest(!empty($updatedWp1['resume_completed_at']), 'TC-03: resume_completed_at timestamp recorded');
assertTest(!empty($updatedWp1['safety_pledge_agreed_at']), 'TC-04: safety_pledge_agreed_at timestamp recorded');
assertTest(str_contains((string)$updatedWp1['tools_declared_json'], 'Heavy-duty mop'), 'TC-05: tools_declared_json contains declared tool items');
assertTest(str_contains((string)$updatedWp1['work_history_json'], 'Informal residential cleaning'), 'TC-06: work_history_json contains declared work history');

// -----------------------------------------------------------------------------
// Test 2: General Category Eligibility Transitions
// -----------------------------------------------------------------------------
echo "\n--- Test Group 2: General Category Eligibility Transitions ---\n";

$svcCheckStmt = $pdo->prepare('SELECT * FROM worker_services WHERE worker_id=? AND category_id=3');
$svcCheckStmt->execute([$wp1['id']]);
$svc1 = $svcCheckStmt->fetch();

assertTest($svc1 !== false, 'TC-07: worker_services row created for category 3 (House Cleaning)');
assertTest($svc1['status'] === 'eligible', 'TC-08: General category status transitioned to "eligible"');
assertTest($svc1['declared_skills'] === 'Floor scrubbing, tile descaling, window washing', 'TC-09: Category declared skills saved');
assertTest($svc1['declared_tools'] === 'Vacuum cleaner, mop, squeegee, sanitizing kit', 'TC-10: Category declared tools saved');
assertTest(!empty($svc1['safety_pledged_at']), 'TC-11: Category safety pledge timestamp recorded');

// Backend evaluator confirmation
$eval1 = $eligibilityService->evaluateCategoryEligibility((int)$wp1['id'], 3);
assertTest($eval1['eligible'] === true && $eval1['state'] === 'eligible', 'TC-12: Central evaluator confirms House Cleaning is eligible');

// -----------------------------------------------------------------------------
// Test 3: Missing Required Fields Fails Closed to "Incomplete"
// -----------------------------------------------------------------------------
echo "\n--- Test Group 3: Missing Required Fields Fails Closed ---\n";
[$user2, $wp2] = seedSyntheticWorker($pdo, 'incomplete.worker@example.test', 'Pedro Incomplete', true);

$revision2 = workerProfileRevision($pdo, $user2, $wp2);
$input2 = [
    'profile_revision' => $revision2,
    'name' => 'Pedro Incomplete',
    'phone' => '09172223333',
    'address' => 'Bacolod City',
    'experience_years' => 2,
    'bio' => 'Experienced helper',
    'agree_safety_pledge' => '1',
    'hourly_rate' => '300.00',
    'minimum_billable_hours' => '1',
    'service_radius_km' => '10',
    'services' => [4], // Carpentry (General)
    'category_skills' => [4 => ''], // Empty skills
    'category_tools' => [4 => 'Hammer, saw'],
    'category_safety' => [4 => '1'],
];

saveWorkerProfile($pdo, (int)$user2['id'], $input2);

$svcCheckStmt->execute([$wp2['id']]);
$svc2Stmt = $pdo->prepare('SELECT status FROM worker_services WHERE worker_id=? AND category_id=4');
$svc2Stmt->execute([$wp2['id']]);
$svc2Status = $svc2Stmt->fetchColumn();

assertTest($svc2Status === 'incomplete', 'TC-13: Missing category skills results in status "incomplete"');
$eval2 = $eligibilityService->evaluateCategoryEligibility((int)$wp2['id'], 4);
assertTest($eval2['eligible'] === false && $eval2['state'] === 'incomplete', 'TC-14: Central evaluator blocks booking with state "incomplete"');

// -----------------------------------------------------------------------------
// Test 4: Unverified Government Identity Fails Closed
// -----------------------------------------------------------------------------
echo "\n--- Test Group 4: Unverified Legal Identity Fails Closed ---\n";
[$user3, $wp3] = seedSyntheticWorker($pdo, 'unverified.worker@example.test', 'Maria Unverified', false); // is_verified = 0

$revision3 = workerProfileRevision($pdo, $user3, $wp3);
$input3 = [
    'profile_revision' => $revision3,
    'name' => 'Maria Unverified',
    'phone' => '09173334444',
    'address' => 'Bacolod City',
    'experience_years' => 1,
    'bio' => 'Ready to clean and organize homes.',
    'agree_safety_pledge' => '1',
    'hourly_rate' => '250.00',
    'minimum_billable_hours' => '1',
    'service_radius_km' => '10',
    'services' => [3],
    'category_skills' => [3 => 'Dusting, sweeping, laundry'],
    'category_tools' => [3 => 'Broom, duster, iron'],
    'category_safety' => [3 => '1'],
];

saveWorkerProfile($pdo, (int)$user3['id'], $input3);

$svc3Stmt = $pdo->prepare('SELECT status FROM worker_services WHERE worker_id=? AND category_id=3');
$svc3Stmt->execute([$wp3['id']]);
$svc3Status = $svc3Stmt->fetchColumn();

assertTest($svc3Status === 'incomplete', 'TC-15: Unverified identity prevents general service from becoming eligible');
$eval3 = $eligibilityService->evaluateCategoryEligibility((int)$wp3['id'], 3);
assertTest($eval3['eligible'] === false, 'TC-16: Central evaluator confirms unverified worker is not eligible');
assertTest(str_contains($eval3['reason'], 'identity has not been verified'), 'TC-17: Evaluator returns clear identity verification guidance');

// -----------------------------------------------------------------------------
// Test 5: Restricted Categories Require Trade Credentials
// -----------------------------------------------------------------------------
echo "\n--- Test Group 5: Restricted Trade Credential Gating ---\n";
[$user4, $wp4] = seedSyntheticWorker($pdo, 'plumber.worker@example.test', 'Carlos Plumber', true);

// 5A: Restricted category with NO credential
$revision4 = workerProfileRevision($pdo, $user4, $wp4);
$input4A = [
    'profile_revision' => $revision4,
    'name' => 'Carlos Plumber',
    'phone' => '09175556666',
    'address' => 'Bacolod City',
    'experience_years' => 5,
    'bio' => 'Master of residential plumbing.',
    'agree_safety_pledge' => '1',
    'hourly_rate' => '500.00',
    'minimum_billable_hours' => '1',
    'service_radius_km' => '10',
    'services' => [1], // Plumbing (Restricted)
    'category_skills' => [1 => 'PPR pipe installation, faucet repair, unclogging'],
    'category_tools' => [1 => 'Pipe wrench, plunger, heat fusion machine'],
    'category_safety' => [1 => '1'],
];

saveWorkerProfile($pdo, (int)$user4['id'], $input4A);

$svc4Stmt = $pdo->prepare('SELECT status FROM worker_services WHERE worker_id=? AND category_id=1');
$svc4Stmt->execute([$wp4['id']]);
$svc4AStatus = $svc4Stmt->fetchColumn();

assertTest($svc4AStatus === 'incomplete', 'TC-18: Restricted category without credential fails closed to "incomplete"');
$eval4A = $eligibilityService->evaluateCategoryEligibility((int)$wp4['id'], 1);
assertTest($eval4A['eligible'] === false && $eval4A['state'] === 'incomplete', 'TC-19: Evaluator reports missing trade credential');

// 5B: Restricted category with PENDING credential
$pdo->prepare(
    'INSERT INTO worker_certifications (worker_id, category_id, credential_type, regulatory_scope, cert_name, issuing_body, certificate_number, supervision_status, requires_expiry_date, expiry_date, file_path, status, created_at)
     VALUES (?, 1, "prc_license", "prc_master_plumber", "PRC Master Plumber", "PRC", "LMP-98765", "not_required", 1, "2028-12-31", "assets/uploads/certifications/carlos_cert.jpg", "pending", NOW())'
)->execute([$wp4['id']]);
$pendingCertId = (int)$pdo->lastInsertId();

$u4Check = $pdo->query("SELECT * FROM users WHERE id={$user4['id']}")->fetch();
$w4Check = $pdo->query("SELECT * FROM worker_profiles WHERE id={$wp4['id']}")->fetch();
$rev4B = workerProfileRevision($pdo, $u4Check, $w4Check);

$input4B = $input4A;
$input4B['profile_revision'] = $rev4B;
$input4B['category_cert'] = [1 => $pendingCertId];

saveWorkerProfile($pdo, (int)$user4['id'], $input4B);

$svc4Stmt->execute([$wp4['id']]);
$svc4BStatus = $svc4Stmt->fetchColumn();

assertTest($svc4BStatus === 'pending_review', 'TC-20: Restricted category with pending credential transitions to "pending_review"');
$eval4B = $eligibilityService->evaluateCategoryEligibility((int)$wp4['id'], 1);
assertTest($eval4B['eligible'] === false && $eval4B['state'] === 'pending_review', 'TC-21: Evaluator blocks booking with state "pending_review"');

// 5C: Restricted category with APPROVED credential
$pdo->prepare('UPDATE worker_certifications SET status="approved" WHERE id=?')->execute([$pendingCertId]);

$u4Check2 = $pdo->query("SELECT * FROM users WHERE id={$user4['id']}")->fetch();
$w4Check2 = $pdo->query("SELECT * FROM worker_profiles WHERE id={$wp4['id']}")->fetch();
$rev4C = workerProfileRevision($pdo, $u4Check2, $w4Check2);

$input4C = $input4B;
$input4C['profile_revision'] = $rev4C;

saveWorkerProfile($pdo, (int)$user4['id'], $input4C);

$svc4Stmt->execute([$wp4['id']]);
$svc4CStatus = $svc4Stmt->fetchColumn();

assertTest($svc4CStatus === 'eligible', 'TC-22: Restricted category with approved credential transitions to "eligible"');
$eval4C = $eligibilityService->evaluateCategoryEligibility((int)$wp4['id'], 1);
assertTest($eval4C['eligible'] === true && $eval4C['state'] === 'eligible', 'TC-23: Evaluator authorizes booking for approved restricted category');

// -----------------------------------------------------------------------------
// Test 6: Optional PDF Resume Upload & File Persistence
// -----------------------------------------------------------------------------
echo "\n--- Test Group 6: Optional PDF Resume Upload & Privacy ---\n";

// Create a synthetic dummy PDF file
$tmpPdfPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_resume_' . bin2hex(random_bytes(4)) . '.pdf';
file_put_contents($tmpPdfPath, "%PDF-1.4\n%synthetic test resume content\n%%EOF");

$simulatedUpload = [
    'resume_pdf' => [
        'name' => 'Juan_Resume.pdf',
        'type' => 'application/pdf',
        'tmp_name' => $tmpPdfPath,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($tmpPdfPath),
    ]
];

$u1Check = $pdo->query("SELECT * FROM users WHERE id={$user1['id']}")->fetch();
$w1Check = $pdo->query("SELECT * FROM worker_profiles WHERE id={$wp1['id']}")->fetch();
$revResume = workerProfileRevision($pdo, $u1Check, $w1Check);

$inputResume = $input1;
$inputResume['profile_revision'] = $revResume;

saveWorkerProfile($pdo, (int)$user1['id'], $inputResume, $simulatedUpload);

$wpCheckResume = $pdo->query("SELECT resume_file_path FROM worker_profiles WHERE id={$wp1['id']}")->fetchColumn();
assertTest(!empty($wpCheckResume) && str_contains($wpCheckResume, 'assets/uploads/resumes/'), 'TC-24: Resume keeps the existing assets/uploads/resumes/ database path');
assertTest(is_file(profileUploadFile($wpCheckResume, 'resumes')), 'TC-25: Resume resolves from private storage or the legacy fallback');

// -----------------------------------------------------------------------------
// Test 7: Resume Privacy & Authorization Isolation
// -----------------------------------------------------------------------------
echo "\n--- Test Group 7: Resume Privacy & Authorization Gates ---\n";
$resumeService = new WorkerResumeService($pdo);

// Owning worker session
$workerSession = ['id' => $user1['id'], 'role' => 'worker'];
assertTest($resumeService->canAccessPrivateResume($workerSession, (int)$wp1['id']) === true, 'TC-26: Owning worker is authorized to access own resume');

// Admin session
$adminSession = ['id' => 999, 'role' => 'admin'];
assertTest($resumeService->canAccessPrivateResume($adminSession, (int)$wp1['id']) === true, 'TC-27: Administrator is authorized to access worker resume');

// Other worker session
$otherWorkerSession = ['id' => $user2['id'], 'role' => 'worker'];
assertTest($resumeService->canAccessPrivateResume($otherWorkerSession, (int)$wp1['id']) === false, 'TC-28: Other worker is forbidden from accessing worker resume');

// Customer session
$customerSession = ['id' => 888, 'role' => 'customer'];
assertTest($resumeService->canAccessPrivateResume($customerSession, (int)$wp1['id']) === false, 'TC-29: Customer is strictly forbidden from accessing worker resume');

// Public profile sanitization
$publicProfile = $resumeService->sanitizeProfileForPublic($pdo->query("SELECT * FROM worker_profiles WHERE id={$wp1['id']}")->fetch());
assertTest(!isset($publicProfile['resume_file_path']), 'TC-30: Public profile view strips confidential resume_file_path');
assertTest($publicProfile['is_self_declared'] === true, 'TC-31: Public profile explicitly marks claims as self-declared');

// Clean up temporary dummy upload
if (file_exists($tmpPdfPath)) {
    @unlink($tmpPdfPath);
}

// -----------------------------------------------------------------------------
// Summary
// -----------------------------------------------------------------------------
echo "\n=======================================================\n";
echo "PHASE 4A TEST RESULTS SUMMARY:\n";
echo "Total Tests Run: " . ($passCount + $failCount) . "\n";
echo "Passed: {$passCount}\n";
echo "Failed: {$failCount}\n";
echo "=======================================================\n";

if ($failCount === 0) {
    echo "VERDICT: 100% PASS (All Phase 4A requirements verified)\n";
    exit(0);
} else {
    echo "VERDICT: FAIL ({$failCount} tests failed)\n";
    exit(1);
}
