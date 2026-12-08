<?php
declare(strict_types=1);

/**
 * FixItPro — Phase 4B Simplified Administrator Service Credential Verification Test Suite
 *
 * Runs exclusively against the isolated test database: fixitpro_phase3_test on port 3307.
 * Validates:
 * 1. Admin queue retrieval of pending credentials for Plumbing, Electrical, and HVAC.
 * 2. Admin approval of trade credential with complete profile -> category transitions to "eligible".
 * 3. Admin approval with incomplete profile -> fails closed to "incomplete" (never blindly eligible).
 * 4. Admin rejection with clear reason -> category transitions to "not_eligible".
 * 5. Admin correction request (resubmission) -> category transitions to "correction_needed".
 * 6. Verification of supervisory arrangement (Plumbing/Electrical) and environmental clearance (HVAC).
 * 7. Customer booking denial for unapproved restricted services.
 * 8. Strict admin authentication, role checks, and tenant document protection.
 */

putenv('DB_NAME=fixitpro_phase3_test');
putenv('DB_PORT=3307');

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/WorkerCategoryEligibilityService.php';
require_once __DIR__ . '/../includes/classes/WorkerResumeService.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
require_once __DIR__ . '/../includes/numeric_validation.php';
require_once __DIR__ . '/../includes/profile_uploads.php';
require_once __DIR__ . '/../includes/audit.php';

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

echo "=== FIXITPRO PHASE 4B ADMINISTRATOR SERVICE CREDENTIAL VERIFICATION TEST SUITE ===\n";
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

// -------------------------------------------------------------
// Helper: Seed or reset a synthetic test worker
// -------------------------------------------------------------
function seedWorker(PDO $pdo, string $email, string $name, bool $isVerified = true): array {
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $userId = (int)$stmt->fetchColumn();

    if ($userId > 0) {
        $stmtWp = $pdo->prepare('SELECT id FROM worker_profiles WHERE user_id = ?');
        $stmtWp->execute([$userId]);
        $wpId = (int)$stmtWp->fetchColumn();

        if ($wpId === 0) {
            $pdo->prepare('INSERT INTO worker_profiles (user_id, hourly_rate, minimum_billable_hours, experience_years, bio) VALUES (?, 400.00, 1, 3, "Experienced skilled technician")')->execute([$userId]);
            $wpId = (int)$pdo->lastInsertId();
        } else {
            $pdo->prepare('DELETE FROM worker_services WHERE worker_id = ?')->execute([$wpId]);
            $pdo->prepare('DELETE FROM worker_certifications WHERE worker_id = ?')->execute([$wpId]);
            $pdo->prepare('UPDATE worker_profiles SET bio="Experienced skilled technician", experience_years=3, resume_completed_at=NOW(), safety_pledge_agreed_at=NOW(), resume_file_path=NULL, work_history_json=NULL, tools_declared_json=NULL WHERE id=?')
                ->execute([$wpId]);
        }

        $pdo->prepare('UPDATE users SET is_active=1, is_verified=?, email_verified_at=NOW() WHERE id=?')
            ->execute([$isVerified ? 1 : 0, $userId]);
    } else {
        $pdo->prepare(
            'INSERT INTO users (name, email, password, phone, role, is_active, is_verified, email_verified_at, created_at)
             VALUES (?, ?, ?, "09180002222", "worker", 1, ?, NOW(), NOW())'
        )->execute([$name, $email, password_hash('SecretPassword123!', PASSWORD_DEFAULT), $isVerified ? 1 : 0]);
        $userId = (int)$pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO worker_profiles (user_id, hourly_rate, minimum_billable_hours, experience_years, bio, resume_completed_at, safety_pledge_agreed_at)
             VALUES (?, 400.00, 1, 3, "Experienced skilled technician", NOW(), NOW())'
        )->execute([$userId]);
        $wpId = (int)$pdo->lastInsertId();
    }

    $uStmt = $pdo->prepare('SELECT * FROM users WHERE id=?'); $uStmt->execute([$userId]); $u = $uStmt->fetch();
    $wStmt = $pdo->prepare('SELECT * FROM worker_profiles WHERE id=?'); $wStmt->execute([$wpId]); $w = $wStmt->fetch();
    return [$u, $w];
}

// -------------------------------------------------------------
// Helper: Ensure synthetic admin user exists
// -------------------------------------------------------------
function seedAdmin(PDO $pdo): array {
    $stmt = $pdo->prepare('SELECT * FROM users WHERE role="admin" AND is_active=1 LIMIT 1');
    $stmt->execute();
    $admin = $stmt->fetch();
    if (!$admin) {
        $pdo->prepare(
            'INSERT INTO users (name, email, password, phone, role, is_active, is_verified, email_verified_at, created_at)
             VALUES ("Test Administrator", "admin.phase4b@example.test", ?, "09170009999", "admin", 1, 1, NOW(), NOW())'
        )->execute([password_hash('AdminPass123!', PASSWORD_DEFAULT)]);
        $adminId = (int)$pdo->lastInsertId();
        $admin = $pdo->query("SELECT * FROM users WHERE id = {$adminId}")->fetch();
    }
    return $admin;
}

$admin = seedAdmin($pdo);
$adminId = (int)$admin['id'];

// Set active admin session for security-gated workflow functions
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$_SESSION['user_id'] = $adminId;
$_SESSION['user_role'] = ROLE_ADMIN;
$_SESSION['role'] = ROLE_ADMIN;

// Prepare physical test fixtures in assets/uploads/certifications
$fixtureFiles = [
    'test_plumb_cert.pdf',
    'test_elec_cert.pdf',
    'test_hvac_cert.pdf',
    'test_inc_cert.pdf',
    'test_app_cert.pdf',
    'test_rac_cert.pdf'
];
foreach ($fixtureFiles as $fix) {
    $p = __DIR__ . '/../assets/uploads/certifications/' . $fix;
    if (!file_exists($p)) {
        file_put_contents($p, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
    }
}

$eligibilityService = new WorkerCategoryEligibilityService($pdo);

// -----------------------------------------------------------------------------
// Test Group 1: Pending Trade Credentials in Administrator Queue
// -----------------------------------------------------------------------------
echo "--- Test Group 1: Pending Trade Credentials in Administrator Queue ---\n";

// Worker A: Plumbing (Cat 1)
[$userA, $wpA] = seedWorker($pdo, 'plumber.test@example.test', 'Pedro Plumber', true);
$pdo->prepare(
    'INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at)
     VALUES (?, 1, "pending_review", "Pipe fitting, leak repairs", "Pipe wrench, thread sealant, plunger", NOW())'
)->execute([$wpA['id']]);
$pdo->prepare(
    'INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, supervising_license_number, file_path, status, expiry_date, requires_expiry_date, supervision_status)
     VALUES (?, 1, "TESDA Plumbing NC II", "TESDA", "tesda_nc2", "tesda_plumbing_nc2", "PLUMB-2026-001", "MP-10293", "assets/uploads/certifications/test_plumb_cert.pdf", "pending", "2028-12-31", 1, "verified")'
)->execute([$wpA['id']]);
$certPlumbId = (int)$pdo->lastInsertId();

// Worker B: Electrical (Cat 2)
[$userB, $wpB] = seedWorker($pdo, 'electrician.test@example.test', 'Elena Electrician', true);
$pdo->prepare(
    'INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at)
     VALUES (?, 2, "pending_review", "Wiring, breaker panel troubleshooting", "Multimeter, wire strippers, insulated screwdrivers", NOW())'
)->execute([$wpB['id']]);
$pdo->prepare(
    'INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, file_path, status, expiry_date, requires_expiry_date, supervision_status)
     VALUES (?, 2, "PRC Registered Master Electrician", "PRC", "prc_license", "prc_registered_master_electrician", "RME-009988", "assets/uploads/certifications/test_elec_cert.pdf", "pending", "2027-06-30", 1, "not_required")'
)->execute([$wpB['id']]);
$certElecId = (int)$pdo->lastInsertId();

// Worker C: HVAC (Cat 6)
[$userC, $wpC] = seedWorker($pdo, 'hvac.test@example.test', 'Hector HVAC', true);
$pdo->prepare(
    'INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at)
     VALUES (?, 6, "pending_review", "Split-type AC maintenance and cleaning", "Manifold gauge, vacuum pump, cleaning coil spray", NOW())'
)->execute([$wpC['id']]);
$pdo->prepare(
    'INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, file_path, status, expiry_date, requires_expiry_date, environmental_clearance_status)
     VALUES (?, 6, "RAC Servicing NC II", "TESDA", "tesda_nc2", "tesda_rac_servicing_nc2", "HVAC-2026-888", "assets/uploads/certifications/test_hvac_cert.pdf", "pending", "2028-08-31", 1, "verified")'
)->execute([$wpC['id']]);
$certHvacId = (int)$pdo->lastInsertId();

// Run the admin queue query as in admin/verifications.php
$adminQueueStmt = $pdo->prepare("
    SELECT x.id, x.status, x.file_path, x.created_at, x.reviewed_at, x.admin_notes,
           x.cert_name AS submission_name, x.issuing_body,
           x.category_id, c.name AS category_name, ws.status AS category_status,
           x.credential_type, x.regulatory_scope, x.certificate_number,
           x.supervising_license_number, x.supervision_status,
           x.accredited_entity_name, x.environmental_clearance_status,
           x.expiry_date, x.requires_expiry_date,
           u.id AS user_id, wp.id AS worker_profile_id,
           u.name AS worker_name, u.email, 'certification' AS item_type
    FROM worker_certifications x
    JOIN worker_profiles wp ON wp.id = x.worker_id
    JOIN users u ON u.id = wp.user_id
    LEFT JOIN categories c ON c.id = x.category_id
    LEFT JOIN worker_services ws ON ws.worker_id = x.worker_id AND ws.category_id = x.category_id
    WHERE x.status = 'pending' AND x.id IN (?, ?, ?)
    ORDER BY x.id ASC
");
$adminQueueStmt->execute([$certPlumbId, $certElecId, $certHvacId]);
$pendingItems = $adminQueueStmt->fetchAll();

assertTest(count($pendingItems) === 3, 'TC-01: Admin queue retrieves all 3 pending trade credentials');

$itemA = $pendingItems[0] ?? [];
assertTest(
    $itemA['category_name'] === 'Plumbing' && $itemA['certificate_number'] === 'PLUMB-2026-001' && $itemA['category_status'] === 'pending_review',
    'TC-02: Plumbing credential item contains category, cert #, and category_status'
);

$itemB = $pendingItems[1] ?? [];
assertTest(
    $itemB['category_name'] === 'Electrical' && $itemB['credential_type'] === 'prc_license' && $itemB['supervision_status'] === 'not_required',
    'TC-03: Electrical credential item contains PRC license and supervision status'
);

$itemC = $pendingItems[2] ?? [];
assertTest(
    $itemC['category_name'] === 'HVAC' && $itemC['environmental_clearance_status'] === 'verified',
    'TC-04: HVAC credential item contains environmental clearance status'
);

// -----------------------------------------------------------------------------
// Test Group 2: Admin Approval of Trade Credential (Complete Profile)
// -----------------------------------------------------------------------------
echo "\n--- Test Group 2: Admin Approval of Trade Credential (Complete Profile) ---\n";

moderateWorkerSubmission($pdo, $adminId, 'certification', $certPlumbId, 'approve', 'TESDA registry cross-verified');

$certACheck = $pdo->query("SELECT * FROM worker_certifications WHERE id = {$certPlumbId}")->fetch();
assertTest($certACheck['status'] === 'approved', 'TC-05: worker_certifications status updated to "approved"');
assertTest((int)$certACheck['reviewed_by'] === $adminId, 'TC-06: worker_certifications reviewed_by recorded');
assertTest(!empty($certACheck['reviewed_at']), 'TC-07: worker_certifications reviewed_at timestamp recorded');

$svcACheck = $pdo->query("SELECT * FROM worker_services WHERE worker_id = {$wpA['id']} AND category_id = 1")->fetch();
assertTest((int)$svcACheck['approved_cert_id'] === $certPlumbId, 'TC-08: worker_services approved_cert_id linked to approved credential');
assertTest($svcACheck['status'] === 'eligible', 'TC-09: worker_services status transitioned to "eligible"');

$evalA = $eligibilityService->evaluateCategoryEligibility((int)$wpA['id'], 1);
assertTest($evalA['eligible'] === true, 'TC-10: Central evaluator authorizes Plumbing as eligible');
assertTest($evalA['state'] === 'eligible', 'TC-11: Evaluator confirms state is "eligible"');

// -----------------------------------------------------------------------------
// Test Group 3: Admin Approval With Incomplete Profile Fails Closed
// -----------------------------------------------------------------------------
echo "\n--- Test Group 3: Admin Approval With Incomplete Profile Fails Closed ---\n";

// Worker D: Incomplete tools & missing safety pledge
[$userD, $wpD] = seedWorker($pdo, 'incomplete.worker@example.test', 'David Incomplete', true);
$pdo->prepare(
    'INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at)
     VALUES (?, 1, "pending_review", "General plumbing", "", NULL)'
)->execute([$wpD['id']]);
$pdo->prepare(
    'INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, supervising_license_number, file_path, status, expiry_date, requires_expiry_date, supervision_status)
     VALUES (?, 1, "TESDA Plumbing NC II", "TESDA", "tesda_nc2", "tesda_plumbing_nc2", "PLUMB-INC-99", "MP-10293", "assets/uploads/certifications/test_inc_cert.pdf", "pending", "2028-12-31", 1, "verified")'
)->execute([$wpD['id']]);
$certDId = (int)$pdo->lastInsertId();

moderateWorkerSubmission($pdo, $adminId, 'certification', $certDId, 'approve', 'Approved cert but profile requirements incomplete');

$certDCheck = $pdo->query("SELECT * FROM worker_certifications WHERE id = {$certDId}")->fetch();
assertTest($certDCheck['status'] === 'approved', 'TC-12: Credential itself is marked approved');

$svcDCheck = $pdo->query("SELECT * FROM worker_services WHERE worker_id = {$wpD['id']} AND category_id = 1")->fetch();
assertTest($svcDCheck['status'] === 'incomplete', 'TC-13: worker_services remains "incomplete" due to missing tools/pledge (never blindly eligible)');

$evalD = $eligibilityService->evaluateCategoryEligibility((int)$wpD['id'], 1);
assertTest($evalD['eligible'] === false, 'TC-14: Central evaluator blocks booking authorization for incomplete worker');
assertTest($evalD['state'] === 'incomplete', 'TC-15: Central evaluator returns state "incomplete"');

// -----------------------------------------------------------------------------
// Test Group 4: Admin Rejection with Clear Reason Updates Status to Not Eligible
// -----------------------------------------------------------------------------
echo "\n--- Test Group 4: Admin Rejection with Clear Reason Updates Status to Not Eligible ---\n";

$rejectionNote = 'Unaccredited training provider; does not satisfy PRC or TESDA statutory licensing requirements.';
moderateWorkerSubmission($pdo, $adminId, 'certification', $certElecId, 'reject', $rejectionNote);

$certBCheck = $pdo->query("SELECT * FROM worker_certifications WHERE id = {$certElecId}")->fetch();
assertTest($certBCheck['status'] === 'rejected', 'TC-16: worker_certifications status updated to "rejected"');
assertTest($certBCheck['admin_notes'] === $rejectionNote, 'TC-17: worker_certifications admin_notes contains clear rejection reason');

$svcBCheck = $pdo->query("SELECT * FROM worker_services WHERE worker_id = {$wpB['id']} AND category_id = 2")->fetch();
assertTest($svcBCheck['status'] === 'not_eligible', 'TC-18: worker_services status transitioned to "not_eligible"');
assertTest($svcBCheck['approved_cert_id'] === null, 'TC-19: worker_services approved_cert_id unlinked');

$evalB = $eligibilityService->evaluateCategoryEligibility((int)$wpB['id'], 2);
assertTest($evalB['eligible'] === false, 'TC-20: Central evaluator blocks booking with eligible = false');
assertTest($evalB['state'] === 'not_eligible', 'TC-21: Central evaluator confirms state is "not_eligible"');

// -----------------------------------------------------------------------------
// Test Group 5: Admin Requests Correction (Resubmission)
// -----------------------------------------------------------------------------
echo "\n--- Test Group 5: Admin Requests Correction (Resubmission) ---\n";

$correctionNote = 'Certificate scan is truncated. Please re-upload a clear, full-page scan showing the expiry date.';
moderateWorkerSubmission($pdo, $adminId, 'certification', $certHvacId, 'resubmit', $correctionNote);

$svcCCheck = $pdo->query("SELECT * FROM worker_services WHERE worker_id = {$wpC['id']} AND category_id = 6")->fetch();
assertTest($svcCCheck['status'] === 'correction_needed', 'TC-22: worker_services status transitioned to "correction_needed"');
assertTest(str_contains((string)$svcCCheck['admin_notes'], 'Correction Requested'), 'TC-23: worker_services admin_notes includes correction request text');

$evalC = $eligibilityService->evaluateCategoryEligibility((int)$wpC['id'], 6);
assertTest($evalC['eligible'] === false, 'TC-24: Central evaluator blocks booking for correction_needed');
assertTest($evalC['state'] === 'correction_needed', 'TC-25: Central evaluator returns state "correction_needed"');

$notifC = $pdo->query("SELECT * FROM notifications WHERE user_id = {$userC['id']} ORDER BY id DESC LIMIT 1")->fetch();
assertTest($notifC && str_contains($notifC['title'], 'Correction Requested'), 'TC-26: Worker received notification of correction request');
assertTest(str_contains($notifC['message'], 'truncated'), 'TC-27: Worker notification includes admin guidance notes');

// -----------------------------------------------------------------------------
// Test Group 6: Supervisory & Environmental Verification Flags
// -----------------------------------------------------------------------------
echo "\n--- Test Group 6: Supervisory & Environmental Verification Flags ---\n";

// Worker E: Electrical Apprentice requiring supervision
[$userE, $wpE] = seedWorker($pdo, 'apprentice.elec@example.test', 'Eddie Apprentice', true);
$pdo->prepare(
    'INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at)
     VALUES (?, 2, "pending_review", "Wiring under supervision", "Basic hand tools", NOW())'
)->execute([$wpE['id']]);
$pdo->prepare(
    'INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, supervising_license_number, supervision_status, file_path, status, expiry_date, requires_expiry_date)
     VALUES (?, 2, "Electrical Apprenticeship", "TESDA", "tesda_nc2", "tesda_eim_nc2", "APP-2026", "PEE-98765", "pending", "assets/uploads/certifications/test_app_cert.pdf", "pending", "2028-12-31", 1)'
)->execute([$wpE['id']]);
$certEId = (int)$pdo->lastInsertId();

// Approve with verify_supervision = 1
moderateWorkerSubmission($pdo, $adminId, 'certification', $certEId, 'approve', 'Supervising PEE license verified', ['verify_supervision' => 1]);

$certECheck = $pdo->query("SELECT * FROM worker_certifications WHERE id = {$certEId}")->fetch();
assertTest($certECheck['supervision_status'] === 'verified', 'TC-28: Admin flag verified supervision_status in worker_certifications');
$svcECheck = $pdo->query("SELECT * FROM worker_services WHERE worker_id = {$wpE['id']} AND category_id = 2")->fetch();
assertTest($svcECheck['status'] === 'eligible', 'TC-29: Category became eligible upon supervisory verification');

// Worker F: HVAC with pending environmental clearance
[$userF, $wpF] = seedWorker($pdo, 'freon.tech@example.test', 'Frank Freon', true);
$pdo->prepare(
    'INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at)
     VALUES (?, 6, "pending_review", "AC installation and servicing", "Recovery unit, gauges, vacuum pump", NOW())'
)->execute([$wpF['id']]);
$pdo->prepare(
    'INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, environmental_clearance_status, file_path, status, expiry_date, requires_expiry_date)
     VALUES (?, 6, "RAC NC II", "TESDA", "tesda_nc2", "tesda_rac_servicing_nc2", "RAC-2026-99", "pending", "assets/uploads/certifications/test_rac_cert.pdf", "pending", "2028-12-31", 1)'
)->execute([$wpF['id']]);
$certFId = (int)$pdo->lastInsertId();

// Approve with verify_environmental = 1
moderateWorkerSubmission($pdo, $adminId, 'certification', $certFId, 'approve', 'RA 8749 recovery clearance verified', ['verify_environmental' => 1]);

$certFCheck = $pdo->query("SELECT * FROM worker_certifications WHERE id = {$certFId}")->fetch();
assertTest($certFCheck['environmental_clearance_status'] === 'verified', 'TC-30: Admin flag verified environmental_clearance_status');
$svcFCheck = $pdo->query("SELECT * FROM worker_services WHERE worker_id = {$wpF['id']} AND category_id = 6")->fetch();
assertTest($svcFCheck['status'] === 'eligible', 'TC-31: Category became eligible upon environmental clearance verification');

// -----------------------------------------------------------------------------
// Test Group 7: Customer Booking Attempt Blocked for Unapproved Restricted Category
// -----------------------------------------------------------------------------
echo "\n--- Test Group 7: Customer Booking Blocked for Unapproved Restricted Services ---\n";

// Worker B (Rejected Electrical)
$evalBBooking = $eligibilityService->evaluateCategoryEligibility((int)$wpB['id'], 2);
assertTest($evalBBooking['eligible'] === false, 'TC-32: Customer cannot book rejected Electrical service');

// Worker C (Correction Needed HVAC)
$evalCBooking = $eligibilityService->evaluateCategoryEligibility((int)$wpC['id'], 6);
assertTest($evalCBooking['eligible'] === false, 'TC-33: Customer cannot book HVAC service with correction needed');

// Worker A (Approved Plumbing)
$evalABooking = $eligibilityService->evaluateCategoryEligibility((int)$wpA['id'], 1);
assertTest($evalABooking['eligible'] === true, 'TC-34: Customer CAN book approved Plumbing service');

// -----------------------------------------------------------------------------
// Test Group 8: Security & Access Control
// -----------------------------------------------------------------------------
echo "\n--- Test Group 8: Security & Access Control ---\n";

// 1. Worker attempting to moderate a submission
$workerBlocked = false;
try {
    moderateWorkerSubmission($pdo, (int)$userA['id'], 'certification', $certPlumbId, 'approve', 'Hacked');
} catch (DomainException|InvalidArgumentException $e) {
    $workerBlocked = true;
}
assertTest($workerBlocked, 'TC-35: Non-admin worker cannot approve certifications');

// 2. Modifying non-existent certification
$notFoundBlocked = false;
try {
    moderateWorkerSubmission($pdo, $adminId, 'certification', 999999, 'approve', 'Note');
} catch (DomainException $e) {
    $notFoundBlocked = true;
}
assertTest($notFoundBlocked, 'TC-36: Modifying non-existent certification ID throws DomainException');

// 3. Confirm resume upload directory blocks direct HTTP access
$htaccessPath = __DIR__ . '/../assets/uploads/resumes/.htaccess';
assertTest(file_exists($htaccessPath), 'TC-37: assets/uploads/resumes/.htaccess exists');
$htaccessContent = file_get_contents($htaccessPath);
assertTest(str_contains($htaccessContent, 'Require all denied') || str_contains($htaccessContent, 'Deny from all'), 'TC-38: Direct HTTP access to resumes is blocked by .htaccess');

// 4. Confirm audit log recorded admin decisions
$auditA = $pdo->query("SELECT * FROM admin_audit_log WHERE admin_id = {$adminId} AND target_type = 'certification' AND target_id = {$certPlumbId} ORDER BY id DESC LIMIT 1")->fetch();
assertTest($auditA && $auditA['action'] === 'certification.approved', 'TC-39: admin_audit_log recorded certification.approved');

$auditB = $pdo->query("SELECT * FROM admin_audit_log WHERE admin_id = {$adminId} AND target_type = 'certification' AND target_id = {$certElecId} ORDER BY id DESC LIMIT 1")->fetch();
assertTest($auditB && $auditB['action'] === 'certification.rejected', 'TC-40: admin_audit_log recorded certification.rejected');

$auditC = $pdo->query("SELECT * FROM admin_audit_log WHERE admin_id = {$adminId} AND target_type = 'certification' AND target_id = {$certHvacId} ORDER BY id DESC LIMIT 1")->fetch();
assertTest($auditC && $auditC['action'] === 'certification.resubmission_requested', 'TC-41: admin_audit_log recorded certification.resubmission_requested');

// -----------------------------------------------------------------------------
// SUMMARY
// -----------------------------------------------------------------------------
echo "\n=======================================================\n";
echo "PHASE 4B TEST RESULTS SUMMARY:\n";
echo "Total Tests Run: " . ($passCount + $failCount) . "\n";
echo "Passed: {$passCount}\n";
echo "Failed: {$failCount}\n";
echo "=======================================================\n";

if ($failCount === 0) {
    echo "VERDICT: 100% PASS (All Phase 4B requirements verified)\n";
    exit(0);
} else {
    echo "VERDICT: FAIL ({$failCount} tests failed)\n";
    exit(1);
}
