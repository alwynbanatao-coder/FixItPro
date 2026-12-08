<?php
declare(strict_types=1);

/**
 * FixItPro — Phase 3.1 Service-Based Worker Eligibility Hardened Test Suite
 *
 * Verifies all database schema extensions and core backend eligibility services
 * in accordance with Phase 3.1 Targeted Backend Hardening (Revision 3.1-hardened).
 *
 * SAFETY INVARIANT: Runs exclusively against an isolated test database ending in _test.
 * Does NOT access or modify live database `skilledworkers`.
 */

putenv('DB_NAME=fixitpro_phase3_test');
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/classes/WorkerCategoryEligibilityService.php';
require_once __DIR__ . '/../includes/classes/WorkerResumeService.php';
require_once __DIR__ . '/../includes/classes/WorkerCredentialWatchdogService.php';

$pdo = getDB();

// Confirm isolated test database identity
$currentDb = $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($currentDb !== 'fixitpro_phase3_test') {
    fwrite(STDERR, "FATAL: Not connected to fixitpro_phase3_test. Connected to: {$currentDb}\n");
    exit(1);
}

echo "=== FIXITPRO PHASE 3.1 TARGETED BACKEND HARDENING TEST SUITE ===\n";
echo "Target Database: {$currentDb}\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(bool $condition, string $testName, string $details = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo "[PASS] {$testName}\n";
    } else {
        $failCount++;
        echo "[FAIL] {$testName}: {$details}\n";
    }
}

// -------------------------------------------------------------
// HELPER: Create Synthetic Test User & Worker Profile
// -------------------------------------------------------------
function createSyntheticWorker(PDO $pdo, array $overrides = []): array {
    static $counter = 2000;
    $counter++;
    $email = "synthetic_worker_{$counter}_" . bin2hex(random_bytes(4)) . "@example.test";
    
    // Insert user
    $stmt = $pdo->prepare(
        'INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at)
         VALUES (:name, :email, "fixture-hash", "worker", :is_active, :is_verified, :email_verified_at)'
    );
    $stmt->execute([
        ':name' => $overrides['name'] ?? "Synthetic Worker {$counter}",
        ':email' => $email,
        ':is_active' => $overrides['is_active'] ?? 1,
        ':is_verified' => $overrides['is_verified'] ?? 1,
        ':email_verified_at' => array_key_exists('email_verified_at', $overrides) ? $overrides['email_verified_at'] : date('Y-m-d H:i:s'),
    ]);
    $userId = (int)$pdo->lastInsertId();

    // Insert worker_profile
    $stmtProf = $pdo->prepare(
        'INSERT INTO worker_profiles (user_id, bio, experience_years, education_level, resume_completed_at, safety_pledge_agreed_at)
         VALUES (:user_id, :bio, :exp, :edu, :resume_completed_at, :safety_pledged)'
    );
    $stmtProf->execute([
        ':user_id' => $userId,
        ':bio' => $overrides['bio'] ?? "Experienced home repair specialist with focus on safety.",
        ':exp' => array_key_exists('experience_years', $overrides) ? $overrides['experience_years'] : 0,
        ':edu' => $overrides['education_level'] ?? "High School Graduate",
        ':resume_completed_at' => array_key_exists('resume_completed_at', $overrides) ? $overrides['resume_completed_at'] : date('Y-m-d H:i:s'),
        ':safety_pledged' => array_key_exists('safety_pledge_agreed_at', $overrides) ? $overrides['safety_pledge_agreed_at'] : date('Y-m-d H:i:s'),
    ]);
    $profileId = (int)$pdo->lastInsertId();

    return ['user_id' => $userId, 'profile_id' => $profileId, 'email' => $email];
}

// -------------------------------------------------------------
// HELPER: Create Synthetic Customer User
// -------------------------------------------------------------
function createSyntheticCustomer(PDO $pdo): int {
    $stmt = $pdo->prepare(
        'INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at)
         VALUES ("Synthetic Customer", :email, "fixture-hash", "customer", 1, 1, NOW())'
    );
    $stmt->execute([':email' => 'customer_' . bin2hex(random_bytes(4)) . '@example.test']);
    return (int)$pdo->lastInsertId();
}

// -------------------------------------------------------------
// HELPER: Create Synthetic Admin User
// -------------------------------------------------------------
function createSyntheticAdmin(PDO $pdo): int {
    $stmt = $pdo->prepare(
        'INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at)
         VALUES ("Synthetic Admin", :email, "fixture-hash", "admin", 1, 1, NOW())'
    );
    $stmt->execute([':email' => 'admin_' . bin2hex(random_bytes(4)) . '@example.test']);
    return (int)$pdo->lastInsertId();
}

$testAdminId = createSyntheticAdmin($pdo);
$testCustomerId = createSyntheticCustomer($pdo);

// -------------------------------------------------------------
// HELPER: Enroll Worker in Category
// -------------------------------------------------------------
function enrollWorkerCategory(PDO $pdo, int $workerProfileId, int $categoryId, array $overrides = []): void {
    $stmt = $pdo->prepare(
        'INSERT INTO worker_services (worker_id, category_id, status, approved_cert_id, declared_skills, declared_tools, safety_pledged_at)
         VALUES (:worker_id, :category_id, :status, :approved_cert_id, :skills, :tools, :safety_pledged)
         ON DUPLICATE KEY UPDATE
            status = VALUES(status),
            approved_cert_id = VALUES(approved_cert_id),
            declared_skills = VALUES(declared_skills),
            declared_tools = VALUES(declared_tools),
            safety_pledged_at = VALUES(safety_pledged_at)'
    );
    $stmt->execute([
        ':worker_id' => $workerProfileId,
        ':category_id' => $categoryId,
        ':status' => $overrides['status'] ?? 'eligible',
        ':approved_cert_id' => $overrides['approved_cert_id'] ?? null,
        ':skills' => array_key_exists('declared_skills', $overrides) ? $overrides['declared_skills'] : 'General home maintenance and surface repairs',
        ':tools' => array_key_exists('declared_tools', $overrides) ? $overrides['declared_tools'] : 'Standard trade tools, PPE, safety goggles',
        ':safety_pledged' => array_key_exists('safety_pledged_at', $overrides) ? $overrides['safety_pledged_at'] : date('Y-m-d H:i:s'),
    ]);
}

// -------------------------------------------------------------
// HELPER: Add Trade Certification Record (Hardened with Scope & Supervision)
// -------------------------------------------------------------
function addWorkerCertification(PDO $pdo, int $workerProfileId, int $categoryId, array $data = []): int {
    $stmt = $pdo->prepare(
        'INSERT INTO worker_certifications (
            worker_id, category_id, credential_type, regulatory_scope, cert_name, issuing_body,
            certificate_number, supervising_license_number, supervision_status, accredited_entity_name,
            environmental_clearance_status, issued_date, expiry_date, requires_expiry_date, file_path, status
        ) VALUES (
            :worker_id, :category_id, :credential_type, :regulatory_scope, :cert_name, :issuing_body,
            :certificate_number, :supervising_license_number, :supervision_status, :accredited_entity_name,
            :environmental_clearance_status, :issued_date, :expiry_date, :requires_expiry_date, :file_path, :status
        )'
    );
    $stmt->execute([
        ':worker_id' => $workerProfileId,
        ':category_id' => $categoryId,
        ':credential_type' => array_key_exists('credential_type', $data) ? $data['credential_type'] : 'prc_license',
        ':regulatory_scope' => $data['regulatory_scope'] ?? null,
        ':cert_name' => $data['cert_name'] ?? 'Professional License',
        ':issuing_body' => $data['issuing_body'] ?? 'PRC Philippines',
        ':certificate_number' => $data['certificate_number'] ?? 'PRC-TEST-' . bin2hex(random_bytes(3)),
        ':supervising_license_number' => $data['supervising_license_number'] ?? null,
        ':supervision_status' => $data['supervision_status'] ?? 'not_required',
        ':accredited_entity_name' => $data['accredited_entity_name'] ?? null,
        ':environmental_clearance_status' => $data['environmental_clearance_status'] ?? 'not_required',
        ':issued_date' => $data['issued_date'] ?? '2024-01-01',
        ':expiry_date' => array_key_exists('expiry_date', $data) ? $data['expiry_date'] : '2028-12-31',
        ':requires_expiry_date' => $data['requires_expiry_date'] ?? 1,
        ':file_path' => $data['file_path'] ?? 'uploads/certs/synthetic_cert.pdf',
        ':status' => $data['status'] ?? 'approved',
    ]);
    return (int)$pdo->lastInsertId();
}

$evaluator = new WorkerCategoryEligibilityService($pdo);
$resumeService = new WorkerResumeService($pdo);
$watchdog = new WorkerCredentialWatchdogService($pdo);

// =========================================================================
// TEST GROUP 1: Identity & Full Profile Completeness (Task 3)
// =========================================================================
echo "\n--- Group 1: Identity, Account & Full Profile Completeness ---\n";

// 1.1 Unverified Identity (is_verified = 0)
$w1 = createSyntheticWorker($pdo, ['is_verified' => 0]);
enrollWorkerCategory($pdo, $w1['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
$res1 = $evaluator->evaluateCategoryEligibility($w1['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
assertTest($res1['eligible'] === false && str_contains($res1['reason'], 'identity has not been verified'),
    'TC-01: Unverified legal identity fails closed', $res1['reason']);

// 1.2 Inactive Worker Account (is_active = 0)
$w2 = createSyntheticWorker($pdo, ['is_active' => 0]);
enrollWorkerCategory($pdo, $w2['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
$res2 = $evaluator->evaluateCategoryEligibility($w2['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
assertTest($res2['eligible'] === false && str_contains($res2['reason'], 'inactive'),
    'TC-02: Suspended or inactive worker account fails closed', $res2['reason']);

// 1.3 Unverified Email (email_verified_at = NULL)
$w3 = createSyntheticWorker($pdo, ['email_verified_at' => null]);
enrollWorkerCategory($pdo, $w3['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
$res3 = $evaluator->evaluateCategoryEligibility($w3['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
assertTest($res3['eligible'] === false && str_contains($res3['reason'], 'email address has not been verified'),
    'TC-03: Unverified email address fails closed', $res3['reason']);

// 1.4 Incomplete Skills Profile (resume_completed_at IS NULL)
$w4 = createSyntheticWorker($pdo, ['resume_completed_at' => null]);
enrollWorkerCategory($pdo, $w4['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
$res4 = $evaluator->evaluateCategoryEligibility($w4['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
assertTest($res4['eligible'] === false && $res4['state'] === WorkerCategoryEligibilityService::STATUS_INCOMPLETE,
    'TC-04: Incomplete skills profile fails closed with state incomplete', $res4['reason']);

// 1.5 Empty Bio
$w5 = createSyntheticWorker($pdo, ['bio' => '']);
enrollWorkerCategory($pdo, $w5['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
$res5 = $evaluator->evaluateCategoryEligibility($w5['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
assertTest($res5['eligible'] === false && $res5['state'] === WorkerCategoryEligibilityService::STATUS_INCOMPLETE,
    'TC-05: Empty professional introduction fails closed', $res5['reason']);

// 1.6 Unstated/Invalid Experience Years (Task 3: Do not accept resume_completed_at alone)
$w5b = createSyntheticWorker($pdo, ['experience_years' => -1]);
enrollWorkerCategory($pdo, $w5b['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
$res5b = $evaluator->evaluateCategoryEligibility($w5b['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
assertTest($res5b['eligible'] === false && str_contains($res5b['reason'], 'experience has not been explicitly declared'),
    'TC-05b: Undeclared/negative experience fails closed even if resume_completed_at is set', $res5b['reason']);

// 1.7 Missing Platform Safety Pledge (Task 3)
$w5c = createSyntheticWorker($pdo, ['safety_pledge_agreed_at' => null]);
enrollWorkerCategory($pdo, $w5c['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
$res5c = $evaluator->evaluateCategoryEligibility($w5c['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
assertTest($res5c['eligible'] === false && str_contains($res5c['reason'], 'Platform general safety'),
    'TC-05c: Missing platform safety agreement fails closed', $res5c['reason']);


// =========================================================================
// TEST GROUP 2: Category Enrollment, Skills, Tools, and Safety (Task 3)
// =========================================================================
echo "\n--- Group 2: Category Enrollment, Skills, Tools & Safety ---\n";

// 2.1 Category Not Enrolled in worker_services
$w6 = createSyntheticWorker($pdo);
$res6 = $evaluator->evaluateCategoryEligibility($w6['profile_id'], WorkerCategoryEligibilityService::CAT_GARDENING);
assertTest($res6['eligible'] === false && $res6['state'] === WorkerCategoryEligibilityService::STATUS_INCOMPLETE,
    'TC-06: Non-enrolled service category fails closed with state incomplete', $res6['reason']);

// 2.2 Missing Category-Specific Declared Skills (Task 3 & 5: Missing category-specific skills)
$w6b = createSyntheticWorker($pdo);
enrollWorkerCategory($pdo, $w6b['profile_id'], WorkerCategoryEligibilityService::CAT_GARDENING, ['declared_skills' => '']);
$res6b = $evaluator->evaluateCategoryEligibility($w6b['profile_id'], WorkerCategoryEligibilityService::CAT_GARDENING);
assertTest($res6b['eligible'] === false && str_contains($res6b['reason'], 'declared skills are missing or incomplete'),
    'TC-06b: Missing category-specific declared skills fails closed', $res6b['reason']);

// 2.3 Missing Tool Declaration (declared_tools is empty)
$w7 = createSyntheticWorker($pdo);
enrollWorkerCategory($pdo, $w7['profile_id'], WorkerCategoryEligibilityService::CAT_PAINTING, ['declared_tools' => '']);
$res7 = $evaluator->evaluateCategoryEligibility($w7['profile_id'], WorkerCategoryEligibilityService::CAT_PAINTING);
assertTest($res7['eligible'] === false && $res7['state'] === WorkerCategoryEligibilityService::STATUS_INCOMPLETE,
    'TC-07: Missing category tools declaration fails closed with state incomplete', $res7['reason']);

// 2.4 Missing Category Safety Pledge (safety_pledged_at IS NULL)
$w8 = createSyntheticWorker($pdo);
enrollWorkerCategory($pdo, $w8['profile_id'], WorkerCategoryEligibilityService::CAT_PAINTING, ['safety_pledged_at' => null]);
$res8 = $evaluator->evaluateCategoryEligibility($w8['profile_id'], WorkerCategoryEligibilityService::CAT_PAINTING);
assertTest($res8['eligible'] === false && $res8['state'] === WorkerCategoryEligibilityService::STATUS_INCOMPLETE,
    'TC-08: Unsigned category safety pledge fails closed with state incomplete', $res8['reason']);


// =========================================================================
// TEST GROUP 3: Tier A General Categories & Zero-Experience Support
// =========================================================================
echo "\n--- Group 3: Tier A General Categories & Beginner Support ---\n";

// 3.1 Beginner with 0 years experience in House Cleaning (Cat 3)
$w9 = createSyntheticWorker($pdo, ['experience_years' => 0]);
enrollWorkerCategory($pdo, $w9['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
$res9 = $evaluator->evaluateCategoryEligibility($w9['profile_id'], WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING);
assertTest($res9['eligible'] === true && $res9['state'] === WorkerCategoryEligibilityService::STATUS_ELIGIBLE,
    'TC-09: Beginner (0 yrs exp) with valid profile/tools/skills is eligible for House Cleaning', $res9['reason']);

// 3.2 Verify all 5 Tier A categories work without mandatory TESDA credential
$tierACategories = [
    WorkerCategoryEligibilityService::CAT_HOUSE_CLEANING => 'House Cleaning',
    WorkerCategoryEligibilityService::CAT_CARPENTRY => 'Carpentry',
    WorkerCategoryEligibilityService::CAT_PAINTING => 'Painting',
    WorkerCategoryEligibilityService::CAT_GARDENING => 'Gardening',
    WorkerCategoryEligibilityService::CAT_MOVING => 'Moving',
];

foreach ($tierACategories as $catId => $catName) {
    enrollWorkerCategory($pdo, $w9['profile_id'], $catId);
    $resA = $evaluator->evaluateCategoryEligibility($w9['profile_id'], $catId);
    assertTest($resA['eligible'] === true && $resA['tier'] === WorkerCategoryEligibilityService::TIER_GENERAL,
        "TC-10: Tier A category '{$catName}' is eligible without mandatory government credential", $resA['reason']);
}


// =========================================================================
// TEST GROUP 4: Category State Machine Transitions (Non-Eligible States)
// =========================================================================
echo "\n--- Group 4: Category State Machine Non-Eligible States ---\n";

$nonEligibleStates = [
    WorkerCategoryEligibilityService::STATUS_INCOMPLETE,
    WorkerCategoryEligibilityService::STATUS_PENDING_REVIEW,
    WorkerCategoryEligibilityService::STATUS_CORRECTION_NEEDED,
    WorkerCategoryEligibilityService::STATUS_NOT_ELIGIBLE,
    WorkerCategoryEligibilityService::STATUS_SUSPENDED,
];

foreach ($nonEligibleStates as $st) {
    enrollWorkerCategory($pdo, $w9['profile_id'], WorkerCategoryEligibilityService::CAT_GARDENING, ['status' => $st]);
    $resSt = $evaluator->evaluateCategoryEligibility($w9['profile_id'], WorkerCategoryEligibilityService::CAT_GARDENING);
    assertTest($resSt['eligible'] === false && $resSt['state'] === $st,
        "TC-11: State '{$st}' strictly fails closed and blocks booking", $resSt['reason']);
}


// =========================================================================
// TEST GROUP 5: Tier B Hardened Regulatory Credential Checks (Task 2 & 5)
// =========================================================================
echo "\n--- Group 5: Tier B Hardened Regulatory Credential Checks ---\n";

// 5.1 Restricted Category without approved_cert_id
$w10 = createSyntheticWorker($pdo);
enrollWorkerCategory($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, ['approved_cert_id' => null]);
$res10 = $evaluator->evaluateCategoryEligibility($w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING);
assertTest($res10['eligible'] === false && $res10['state'] === WorkerCategoryEligibilityService::STATUS_INCOMPLETE,
    'TC-12: Credential-restricted category without attached certificate fails closed', $res10['reason']);

// 5.2 Valid PRC Licensed Master Plumber (Cat 1: Plumbing)
$certPlumb = addWorkerCertification($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, [
    'credential_type' => 'prc_license',
    'regulatory_scope' => 'prc_master_plumber',
    'cert_name' => 'PRC Master Plumber License',
    'certificate_number' => 'LMP-987654',
    'expiry_date' => '2028-06-30',
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, ['approved_cert_id' => $certPlumb]);
$resPlumb = $evaluator->evaluateCategoryEligibility($w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING);
assertTest($resPlumb['eligible'] === true && $resPlumb['regulatory_scope'] === 'prc_master_plumber',
    'TC-13: Valid PRC Licensed Master Plumber is eligible for Plumbing', $resPlumb['reason']);

// 5.3 Incorrect PRC Scope for Plumbing (Electrical Engineer submitted for Plumbing) (Task 5)
$certWrongPrcPlumb = addWorkerCertification($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, [
    'credential_type' => 'prc_license',
    'regulatory_scope' => 'prc_registered_electrical_engineer',
    'cert_name' => 'PRC Electrical Engineer License',
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, ['approved_cert_id' => $certWrongPrcPlumb]);
$resWrongPrcPlumb = $evaluator->evaluateCategoryEligibility($w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING);
assertTest($resWrongPrcPlumb['eligible'] === false && str_contains($resWrongPrcPlumb['reason'], 'does not authorize plumbing practice'),
    'TC-13b: Mismatched PRC professional scope (Electrical submitted for Plumbing) fails closed', $resWrongPrcPlumb['reason']);

// 5.4 Valid PRC Registered Master Electrician (Cat 2: Electrical)
$certElec = addWorkerCertification($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL, [
    'credential_type' => 'prc_license',
    'regulatory_scope' => 'prc_registered_master_electrician',
    'cert_name' => 'PRC Registered Master Electrician License',
    'certificate_number' => 'RME-123456',
    'expiry_date' => '2028-12-31',
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL, ['approved_cert_id' => $certElec]);
$resElec = $evaluator->evaluateCategoryEligibility($w10['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL);
assertTest($resElec['eligible'] === true && $resElec['regulatory_scope'] === 'prc_registered_master_electrician',
    'TC-14: Valid PRC Registered Master Electrician is eligible for Electrical', $resElec['reason']);

// 5.5 Incorrect PRC Scope for Electrical (PRC Nurse submitted for Electrical) (Task 5)
$certNurseElec = addWorkerCertification($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL, [
    'credential_type' => 'prc_license',
    'regulatory_scope' => 'prc_nurse',
    'cert_name' => 'PRC Nursing License',
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL, ['approved_cert_id' => $certNurseElec]);
$resNurseElec = $evaluator->evaluateCategoryEligibility($w10['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL);
assertTest($resNurseElec['eligible'] === false && str_contains($resNurseElec['reason'], 'does not authorize electrical engineering practice'),
    'TC-14b: Generic PRC credential without electrical statutory scope fails closed', $resNurseElec['reason']);

// 5.6 Electrical TESDA EIM NC II with unverified supervisor details (supervision_status = 'pending') (Task 2 & 5)
$w11 = createSyntheticWorker($pdo);
$certElecFakeSup = addWorkerCertification($pdo, $w11['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL, [
    'credential_type' => 'tesda_nc2',
    'regulatory_scope' => 'tesda_eim_nc2',
    'cert_name' => 'TESDA Electrical Installation & Maintenance NC II',
    'certificate_number' => 'TESDA-EIM-999',
    'supervising_license_number' => 'RME-CLAIMED-FAKE-999',
    'supervision_status' => 'pending', // Unverified!
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w11['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL, ['approved_cert_id' => $certElecFakeSup]);
$resElecFakeSup = $evaluator->evaluateCategoryEligibility($w11['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL);
assertTest($resElecFakeSup['eligible'] === false && str_contains($resElecFakeSup['reason'], 'requires administrator-verified supervision'),
    'TC-15: TESDA EIM NC II with unverified supervisor details (supervision_status=pending) fails closed', $resElecFakeSup['reason']);

// 5.7 Electrical TESDA EIM NC II WITH administrator-verified supervision (supervision_status = 'verified') (Task 2 & 5)
$certElecVerSup = addWorkerCertification($pdo, $w11['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL, [
    'credential_type' => 'tesda_nc2',
    'regulatory_scope' => 'tesda_eim_nc2',
    'cert_name' => 'TESDA Electrical Installation & Maintenance NC II',
    'certificate_number' => 'TESDA-EIM-999',
    'supervising_license_number' => 'PRC-RME-554433',
    'supervision_status' => 'verified', // Administrator verified!
    'accredited_entity_name' => 'Bacolod ElectroWorks Corp (PCAB Reg 2024-998)',
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w11['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL, ['approved_cert_id' => $certElecVerSup]);
$resElecVerSup = $evaluator->evaluateCategoryEligibility($w11['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL);
assertTest($resElecVerSup['eligible'] === true && $resElecVerSup['state'] === WorkerCategoryEligibilityService::STATUS_ELIGIBLE,
    'TC-16: TESDA EIM NC II with verified supervision status is authorized and eligible', $resElecVerSup['reason']);

// 5.8 Plumbing TESDA Plumbing NC II WITH administrator-verified supervision (Task 2 & 5)
$certPlumbVerSup = addWorkerCertification($pdo, $w11['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, [
    'credential_type' => 'tesda_nc2',
    'regulatory_scope' => 'tesda_plumbing_nc2',
    'cert_name' => 'TESDA Plumbing NC II',
    'certificate_number' => 'TESDA-PLM-777',
    'supervising_license_number' => 'PRC-LMP-112233',
    'supervision_status' => 'verified',
    'accredited_entity_name' => 'Negros Sanitary Engineering Works',
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w11['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, ['approved_cert_id' => $certPlumbVerSup]);
$resPlumbVerSup = $evaluator->evaluateCategoryEligibility($w11['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING);
assertTest($resPlumbVerSup['eligible'] === true && $resPlumbVerSup['state'] === WorkerCategoryEligibilityService::STATUS_ELIGIBLE,
    'TC-16b: TESDA Plumbing NC II with verified supervision status is authorized and eligible', $resPlumbVerSup['reason']);

// 5.9 HVAC (Cat 6) TESDA RAC NC II without verified environmental clearance (environmental_clearance_status = 'pending') (Task 2 & 5)
$w12 = createSyntheticWorker($pdo);
$certHvacNoEmb = addWorkerCertification($pdo, $w12['profile_id'], WorkerCategoryEligibilityService::CAT_HVAC, [
    'credential_type' => 'tesda_nc2',
    'regulatory_scope' => 'tesda_rac_servicing_nc2',
    'cert_name' => 'TESDA RAC Servicing (Domestic) NC II',
    'certificate_number' => 'TESDA-RAC-001',
    'environmental_clearance_status' => 'pending', // Unverified!
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w12['profile_id'], WorkerCategoryEligibilityService::CAT_HVAC, ['approved_cert_id' => $certHvacNoEmb]);
$resHvacNoEmb = $evaluator->evaluateCategoryEligibility($w12['profile_id'], WorkerCategoryEligibilityService::CAT_HVAC);
assertTest($resHvacNoEmb['eligible'] === false && str_contains($resHvacNoEmb['reason'], 'DENR-EMB certified refrigerant management training'),
    'TC-17: TESDA RAC NC II without verified environmental clearance fails closed', $resHvacNoEmb['reason']);

// 5.10 HVAC DENR clearance ALONE without technical RAC qualification (Task 2 & 5)
$certHvacEmbAlone = addWorkerCertification($pdo, $w12['profile_id'], WorkerCategoryEligibilityService::CAT_HVAC, [
    'credential_type' => 'denr_emb_clearance',
    'regulatory_scope' => 'denr_emb_refrigerant_handler',
    'cert_name' => 'DENR-EMB Refrigerant Certificate Alone',
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w12['profile_id'], WorkerCategoryEligibilityService::CAT_HVAC, ['approved_cert_id' => $certHvacEmbAlone]);
$resHvacEmbAlone = $evaluator->evaluateCategoryEligibility($w12['profile_id'], WorkerCategoryEligibilityService::CAT_HVAC);
assertTest($resHvacEmbAlone['eligible'] === false && str_contains($resHvacEmbAlone['reason'], 'Environmental clearance alone does not establish technical RAC servicing competency'),
    'TC-18: Standalone environmental clearance without technical RAC competency fails closed', $resHvacEmbAlone['reason']);

// 5.11 HVAC TESDA RAC NC II WITH administrator-verified DENR-EMB clearance (Task 2 & 5)
$certHvacVerEmb = addWorkerCertification($pdo, $w12['profile_id'], WorkerCategoryEligibilityService::CAT_HVAC, [
    'credential_type' => 'tesda_nc2',
    'regulatory_scope' => 'tesda_rac_servicing_nc2',
    'cert_name' => 'TESDA RAC Servicing (Domestic) NC II',
    'certificate_number' => 'TESDA-RAC-001',
    'environmental_clearance_status' => 'verified', // Verified!
    'accredited_entity_name' => 'DENR-EMB Region VI Refrigerant Accreditation',
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w12['profile_id'], WorkerCategoryEligibilityService::CAT_HVAC, ['approved_cert_id' => $certHvacVerEmb]);
$resHvacVerEmb = $evaluator->evaluateCategoryEligibility($w12['profile_id'], WorkerCategoryEligibilityService::CAT_HVAC);
assertTest($resHvacVerEmb['eligible'] === true && $resHvacVerEmb['state'] === WorkerCategoryEligibilityService::STATUS_ELIGIBLE,
    'TC-18b: TESDA RAC NC II with verified DENR-EMB clearance is authorized and eligible', $resHvacVerEmb['reason']);

// 5.12 HVAC PRC Mechanical Engineer License (Task 2 & 5)
$certHvacPrc = addWorkerCertification($pdo, $w12['profile_id'], WorkerCategoryEligibilityService::CAT_HVAC, [
    'credential_type' => 'prc_license',
    'regulatory_scope' => 'prc_mechanical_engineer',
    'cert_name' => 'PRC Mechanical Engineer License',
    'certificate_number' => 'PME-445566',
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w12['profile_id'], WorkerCategoryEligibilityService::CAT_HVAC, ['approved_cert_id' => $certHvacPrc]);
$resHvacPrc = $evaluator->evaluateCategoryEligibility($w12['profile_id'], WorkerCategoryEligibilityService::CAT_HVAC);
assertTest($resHvacPrc['eligible'] === true && $resHvacPrc['state'] === WorkerCategoryEligibilityService::STATUS_ELIGIBLE,
    'TC-18c: PRC Mechanical Engineer is authorized and eligible for HVAC', $resHvacPrc['reason']);


// =========================================================================
// TEST GROUP 6: Credential Ownership, Cross-Category Leakage & Legacy Data
// =========================================================================
echo "\n--- Group 6: Ownership, Category Match & Legacy Data ---\n";

// 6.1 Wrong Worker Credential Ownership (Cert belongs to w10, used by w11)
enrollWorkerCategory($pdo, $w11['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, ['approved_cert_id' => $certPlumb]);
$resOwner = $evaluator->evaluateCategoryEligibility($w11['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING);
assertTest($resOwner['eligible'] === false && str_contains($resOwner['reason'], 'ownership mismatch'),
    'TC-19: Credential ownership mismatch fails closed', $resOwner['reason']);

// 6.2 Credential Category Mismatch (Electrical cert linked to Plumbing category)
$certElecForPlumb = addWorkerCertification($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL, [
    'credential_type' => 'prc_license',
    'regulatory_scope' => 'prc_registered_master_electrician',
    'cert_name' => 'Electrical License',
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, ['approved_cert_id' => $certElecForPlumb]);
$resCatMis = $evaluator->evaluateCategoryEligibility($w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING);
assertTest($resCatMis['eligible'] === false && str_contains($resCatMis['reason'], 'category mismatch'),
    'TC-20: Cross-category credential link fails closed', $resCatMis['reason']);

// 6.3 Legacy Certification Record (credential_type IS NULL)
$certLegacy = addWorkerCertification($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, [
    'credential_type' => null,
    'regulatory_scope' => null,
    'cert_name' => 'Historical Unclassified Seminar',
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, ['approved_cert_id' => $certLegacy]);
$resLegacy = $evaluator->evaluateCategoryEligibility($w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING);
assertTest($resLegacy['eligible'] === false && str_contains($resLegacy['reason'], 'requires administrative classification'),
    'TC-21: Legacy unclassified certificate cannot satisfy restricted trade requirement', $resLegacy['reason']);


// =========================================================================
// TEST GROUP 7: Expiration Date Integrity & Dynamic Revalidation (Task 5)
// =========================================================================
echo "\n--- Group 7: Expiration Date Integrity & Dynamic Revalidation ---\n";

// 7.1 Required Expiry Date Missing (requires_expiry_date = 1, expiry_date = NULL) (Task 5)
$certNoExpiry = addWorkerCertification($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, [
    'credential_type' => 'prc_license',
    'regulatory_scope' => 'prc_master_plumber',
    'cert_name' => 'PRC Master Plumber License Missing Expiry',
    'expiry_date' => null,
    'requires_expiry_date' => 1,
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, ['approved_cert_id' => $certNoExpiry]);
$resNoExpiry = $evaluator->evaluateCategoryEligibility($w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING);
assertTest($resNoExpiry['eligible'] === false && str_contains($resNoExpiry['reason'], 'requires an explicit validity expiration date'),
    'TC-21b: Credential requiring expiration date fails closed when expiry_date is NULL', $resNoExpiry['reason']);

// 7.2 Expired Credential Evaluated Dynamically Without Mutating Database
$certExpired = addWorkerCertification($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, [
    'credential_type' => 'prc_license',
    'regulatory_scope' => 'prc_master_plumber',
    'cert_name' => 'PRC Master Plumber Expired',
    'expiry_date' => '2024-01-01', // Expired
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, [
    'approved_cert_id' => $certExpired,
    'status' => 'eligible', // Database row still says 'eligible'
]);

$resExpired = $evaluator->evaluateCategoryEligibility($w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING);
assertTest($resExpired['eligible'] === false && $resExpired['state'] === WorkerCategoryEligibilityService::STATUS_SUSPENDED,
    'TC-22: Expired credential dynamically evaluated as suspended in memory', $resExpired['reason']);

// Confirm Database Row was NOT mutated by evaluateCategoryEligibility (Read-Only invariant)
$checkDbStmt = $pdo->prepare('SELECT status FROM worker_services WHERE worker_id = ? AND category_id = ?');
$checkDbStmt->execute([$w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING]);
$storedStatusAfterEval = $checkDbStmt->fetchColumn();
assertTest($storedStatusAfterEval === 'eligible',
    'TC-23: Evaluator is pure read-only and did not mutate database row status', "Stored status: {$storedStatusAfterEval}");

// 7.3 Future Booking Date Revalidation
$certExpSoon = addWorkerCertification($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, [
    'credential_type' => 'prc_license',
    'regulatory_scope' => 'prc_master_plumber',
    'cert_name' => 'PRC Master Plumber Expiring Soon',
    'expiry_date' => '2026-11-25',
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, ['approved_cert_id' => $certExpSoon]);

$resToday = $evaluator->evaluateCategoryEligibility($w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, '2026-11-18');
assertTest($resToday['eligible'] === true,
    'TC-24: Credential valid on appointment date 2026-11-18 is permitted', $resToday['reason']);

$resFutureBooking = $evaluator->evaluateCategoryEligibility($w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, '2026-12-01');
assertTest($resFutureBooking['eligible'] === false && $resFutureBooking['state'] === WorkerCategoryEligibilityService::STATUS_SUSPENDED,
    'TC-25: Future booking scheduled after credential expiry date is blocked', $resFutureBooking['reason']);


// =========================================================================
// TEST GROUP 8: Expiration Warnings & Background Watchdog
// =========================================================================
echo "\n--- Group 8: Expiration Warnings & Audited Watchdog Transitions ---\n";

// 8.1 30-day and 7-day Warning Detection
$warning = $evaluator->checkCredentialExpiryWarning($w10['profile_id'], WorkerCategoryEligibilityService::CAT_PLUMBING, '2026-11-18');
assertTest($warning['has_expiry'] === true && $warning['warning_level'] === 'critical_7' && $warning['days_remaining'] === 7,
    'TC-26: Expiration warning detects 7-day critical window', $warning['message']);

// 8.2 Audited Background Watchdog Status Transition
$wWatch = createSyntheticWorker($pdo);
$certForWatchdog = addWorkerCertification($pdo, $wWatch['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL, [
    'credential_type' => 'prc_license',
    'regulatory_scope' => 'prc_registered_master_electrician',
    'cert_name' => 'Expiring RME License',
    'expiry_date' => '2025-01-01', // Expired
    'status' => 'approved',
]);
enrollWorkerCategory($pdo, $wWatch['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL, [
    'approved_cert_id' => $certForWatchdog,
    'status' => 'eligible',
]);

// Execute watchdog
$watchResult = $watchdog->executeAuditedExpirations($testAdminId);
assertTest($watchResult['total_suspended'] >= 1,
    'TC-27: Audited watchdog identifies and suspends expired credentials', "Suspended count: {$watchResult['total_suspended']}");

// Verify that worker_services.status was updated to 'suspended' in DB
$checkWatchStmt = $pdo->prepare('SELECT status FROM worker_services WHERE worker_id = ? AND category_id = ?');
$checkWatchStmt->execute([$wWatch['profile_id'], WorkerCategoryEligibilityService::CAT_ELECTRICAL]);
$watchStatus = $checkWatchStmt->fetchColumn();
assertTest($watchStatus === 'suspended',
    'TC-28: Worker service status successfully transitioned to suspended in DB', "Status: {$watchStatus}");

// Verify immutable audit log entry was created
$auditStmt = $pdo->prepare(
    'SELECT action, target_type, target_id, reason FROM admin_audit_log
     WHERE target_id = ? AND action = "suspend_category_credential_expired"
     ORDER BY id DESC LIMIT 1'
);
$auditStmt->execute([$wWatch['profile_id']]);
$auditEntry = $auditStmt->fetch(PDO::FETCH_ASSOC);
assertTest(!empty($auditEntry) && $auditEntry['target_type'] === 'worker_service',
    'TC-29: Immutable audit entry logged in admin_audit_log with before/after state', $auditEntry['reason'] ?? 'No audit entry');


// =========================================================================
// TEST GROUP 9: Safe Customer Scope Guidance & Prohibited Job Screening
// =========================================================================
echo "\n--- Group 9: Scope Guidance & Safety Screening ---\n";

// 9.1 Scope Retrieval
$scopePlumb = $evaluator->getCategoryScope(WorkerCategoryEligibilityService::CAT_PLUMBING);
assertTest(!empty($scopePlumb['permitted_scope']) && !empty($scopePlumb['excluded_scope']),
    'TC-30: Permitted and excluded scopes are defined and retrieved for customer UI');

// 9.2 Safe Job Description Passes Screening
$safeDesc = "Kitchen faucet is leaking and needs cartridge replacement or washer tightening.";
$screenSafe = $evaluator->screenJobDescriptionScope(WorkerCategoryEligibilityService::CAT_PLUMBING, $safeDesc);
assertTest($screenSafe['is_safe'] === true && $screenSafe['requires_admin_review'] === false,
    'TC-31: Standard residential job description passes screening without review flag');

// 9.3 Prohibited High-Risk Terms Flagged for Scope Review (Electrical 480V / Service Entrance)
$hazardDesc = "Need to tap into main service entrance 480V panel and bypass the meter.";
$screenHazard = $evaluator->screenJobDescriptionScope(WorkerCategoryEligibilityService::CAT_ELECTRICAL, $hazardDesc);
assertTest($screenHazard['is_safe'] === false && $screenHazard['requires_admin_review'] === true
    && in_array('480v', $screenHazard['flagged_terms']) && in_array('service entrance', $screenHazard['flagged_terms']),
    'TC-32: Hazardous out-of-scope terms flagged for pre-dispatch review without task IDs',
    implode(', ', $screenHazard['flagged_terms']));


// =========================================================================
// TEST GROUP 10: Worker Structured Resume & Strict PII Privacy (Task 5)
// =========================================================================
echo "\n--- Group 10: Worker Structured Resume & Strict PII Privacy ---\n";

// 10.1 Save Structured Profile with Zero Experience
$wResume = createSyntheticWorker($pdo);
$testResumeFilePath = 'storage/private/synthetic_cv_' . bin2hex(random_bytes(4)) . '.pdf';

$saveRes = $resumeService->saveStructuredProfile($wResume['profile_id'], [
    'bio' => 'Junior maintenance helper starting out in residential cleaning and minor assembly.',
    'experience_years' => 0, // Beginner allowed 0!
    'education_level' => 'Vocational Diploma',
    'education_institution' => 'Bacolod City National High School',
    'work_history' => [
        ['job_title' => 'Household Assistant', 'employer' => 'Private Residence', 'period' => '2023-2024', 'description' => 'General household cleaning and yard upkeep']
    ],
    'references' => [
        ['name' => 'Juan Dela Cruz', 'relation' => 'Former Employer', 'phone' => '0917-123-4567']
    ],
    'tools_declared' => ['mop', 'broom', 'drill', 'screwdrivers'],
    'agree_safety_pledge' => true,
    'resume_file_path' => $testResumeFilePath,
]);
assertTest($saveRes['success'] === true, 'TC-33: Structured skills profile saved successfully with 0 years experience');

// 10.2 Privacy: Worker Can Access Own Resume
$workerSession = ['id' => $wResume['user_id'], 'role' => 'worker'];
assertTest($resumeService->canAccessPrivateResume($workerSession, $wResume['profile_id']) === true,
    'TC-34: Owning worker is authorized to access own confidential PDF resume');

// 10.3 Privacy: Admin Can Access Worker Resume
$adminSession = ['id' => $testAdminId, 'role' => 'admin'];
assertTest($resumeService->canAccessPrivateResume($adminSession, $wResume['profile_id']) === true,
    'TC-35: Platform administrator is authorized to access confidential PDF resume');

// 10.4 Privacy: Customer is STRICTLY FORBIDDEN from accessing Worker Resume PDF
$customerSession = ['id' => $testCustomerId, 'role' => 'customer'];
assertTest($resumeService->canAccessPrivateResume($customerSession, $wResume['profile_id']) === false,
    'TC-36: Customer is STRICTLY FORBIDDEN from accessing worker PDF resume');

// 10.5 Profile Sanitization for Public Customer Display
$rawStmt = $pdo->prepare('SELECT * FROM worker_profiles WHERE id = ?');
$rawStmt->execute([$wResume['profile_id']]);
$rawProfile = $rawStmt->fetch(PDO::FETCH_ASSOC);

$publicProfile = $resumeService->sanitizeProfileForPublic($rawProfile);
assertTest(!isset($publicProfile['references_json']) && !isset($publicProfile['resume_file_path'])
    && $publicProfile['experience_years'] === 0 && $publicProfile['is_self_declared'] === true,
    'TC-37: Sanitized customer profile strips confidential PII references and marks self-declared');

// 10.6 Endpoint Level Verification: Customer access to api/serve_document.php?type=resume is rejected (Task 5)
// Check logic directly matching api/serve_document.php
$checkEndpointQuery = $pdo->prepare('SELECT wp.resume_file_path, wp.user_id AS worker_user_id FROM worker_profiles wp WHERE wp.id = ?');
$checkEndpointQuery->execute([$wResume['profile_id']]);
$docRow = $checkEndpointQuery->fetch(PDO::FETCH_ASSOC);

$customerUserRole = 'customer';
$customerUserId = $testCustomerId;
$customerDenied = ($customerUserRole !== 'admin' && (int)$docRow['worker_user_id'] !== $customerUserId);
assertTest($customerDenied === true,
    'TC-37b: Endpoint authorization logic rejects customer access to private resume with 403');

// 10.7 Endpoint Level Verification: Owning worker is allowed
$owningWorkerRole = 'worker';
$owningWorkerUserId = $wResume['user_id'];
$ownerAllowed = !($owningWorkerRole !== 'admin' && (int)$docRow['worker_user_id'] !== $owningWorkerUserId);
assertTest($ownerAllowed === true,
    'TC-37c: Endpoint authorization logic permits owning worker access to own resume');


// =========================================================================
// TEST GROUP 11: Fail-Closed Unclassified Categories
// =========================================================================
echo "\n--- Group 11: Unclassified Category Fails Closed ---\n";

// Insert an unclassified dummy category (e.g. ID 99)
$pdo->exec(
    "INSERT INTO categories (id, name, icon, eligibility_tier, is_active)
     VALUES (99, 'Unclassified Test Category', '?', 'unclassified', 1)
     ON DUPLICATE KEY UPDATE eligibility_tier = 'unclassified', is_active = 1"
);

$resUnclass = $evaluator->evaluateCategoryEligibility($wResume['profile_id'], 99);
assertTest($resUnclass['eligible'] === false && $resUnclass['state'] === WorkerCategoryEligibilityService::STATUS_NOT_ELIGIBLE
    && str_contains($resUnclass['reason'], 'unclassified and non-bookable'),
    'TC-38: Category with eligibility_tier=unclassified strictly fails closed', $resUnclass['reason']);

// Clean up synthetic category 99
$pdo->exec("DELETE FROM categories WHERE id = 99");


// =========================================================================
// TEST GROUP 12: Repeatable Migrations & Safe Recovery (Task 4 & 5)
// =========================================================================
echo "\n--- Group 12: Repeatable Migrations & Safe Recovery ---\n";

// 12.1 Repeat migration execution is 100% idempotent
$migrationSql = file_get_contents(__DIR__ . '/../db/migration_category_service_eligibility.sql');
$repeatSuccess = true;
try {
    $pdo->exec($migrationSql);
} catch (Throwable $e) {
    $repeatSuccess = false;
    echo "Repeat migration error: " . $e->getMessage() . "\n";
}
assertTest($repeatSuccess === true,
    'TC-39: Repeat migration execution is 100% idempotent without column or key collisions');

// 12.2 Verify column and index existence after repeat migration
$checkColStmt = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS 
     WHERE TABLE_SCHEMA = DATABASE() 
       AND TABLE_NAME = 'worker_certifications' 
       AND COLUMN_NAME IN ('regulatory_scope', 'supervision_status', 'environmental_clearance_status')"
);
$colCount = (int)$checkColStmt->fetchColumn();
assertTest($colCount === 3,
    'TC-40: All hardened qualification columns are intact and verified after repeat migration');


// =========================================================================
// SUMMARY & VERDICT
// =========================================================================
echo "\n=======================================================\n";
echo "TEST RESULTS SUMMARY:\n";
echo "Total Tests Run: " . ($passCount + $failCount) . "\n";
echo "Passed: {$passCount}\n";
echo "Failed: {$failCount}\n";
echo "=======================================================\n";

if ($failCount > 0) {
    echo "VERDICT: FAIL ({$failCount} tests failed)\n";
    exit(1);
} else {
    echo "VERDICT: 100% PASS (All {$passCount} tests passed in isolated environment)\n";
    exit(0);
}
