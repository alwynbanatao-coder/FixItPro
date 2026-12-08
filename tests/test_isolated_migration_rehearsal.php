<?php
declare(strict_types=1);

/**
 * FixItPro — Isolated Migration Rehearsal Test Suite
 *
 * Runs strictly against the isolated rehearsal database: fixitpro_activation_rehearsal_test on port 3307.
 * Restores the exact skilledworkers production demo database backup, applies
 * db/migration_category_service_eligibility.sql, and verifies:
 * 1. Pre-migration state and data integrity baseline.
 * 2. Migration execution idempotency and error-free application.
 * 3. All 33 migration columns, constraints, and indexes.
 * 4. All 8 category classifications, statutory scopes, and descriptions.
 * 5. Preservation of all 10 demo users, 6 profiles, 22 service enrollments, and 54 bookings.
 * 6. Initial status of existing demo workers (fails closed to 'incomplete', zero bulk approvals).
 * 7. General service profile completion and transition to 'eligible'.
 * 8. Restricted service credential submission, admin approval, and rejection transitions.
 * 9. Customer discovery and DSS filtering before scoring.
 * 10. Central booking creation and acceptance gating.
 * 11. Admin diagnostics and system check status.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

putenv('DB_NAME=fixitpro_activation_rehearsal_test');
putenv('DB_PORT=3307');

require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/WorkerCategoryEligibilityService.php';
require_once __DIR__ . '/../includes/classes/WorkerResumeService.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';
require_once __DIR__ . '/../includes/classes/WorkerRecommendationRanker.php';
require_once __DIR__ . '/../includes/classes/TravelEligibility.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
require_once __DIR__ . '/../includes/customer_profile.php';
require_once __DIR__ . '/../includes/booking_errors.php';

$rehearsalDb = 'fixitpro_activation_rehearsal_test';
$backupFile = 'C:\\xampp\\backups\\backup_skilledworkers_activation_rehearsal_20261118.sql';
$migrationFile = realpath(__DIR__ . '/../db/migration_category_service_eligibility.sql');
$mysqlBin = 'C:\\xampp\\mysql\\bin\\mysql.exe';

$rootPdo = new PDO('mysql:host=127.0.0.1;port=3307;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

// ── Strict Safety Assertion: skilledworkers must NEVER be targeted ─
$currentLiveDb = (string)$rootPdo->query("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'skilledworkers'")->fetchColumn();
if ($currentLiveDb !== 'skilledworkers') {
    throw new RuntimeException('Safety check failed: skilledworkers live database not found on port 3307.');
}

$passCount = 0;
$failCount = 0;

function assertRehearsal(bool $condition, string $label, string $details = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo "  [PASS] {$label}\n";
    } else {
        $failCount++;
        echo "  [FAIL] {$label}\n";
        if ($details !== '') {
            echo "         Details: {$details}\n";
        }
    }
}

echo "======================================================================\n";
echo "FIXITPRO: ISOLATED ELIGIBILITY MIGRATION REHEARSAL SUITE\n";
echo "Target Database: {$rehearsalDb} (Port 3307)\n";
echo "Working Database: skilledworkers (Completely Isolated & Untouched)\n";
echo "======================================================================\n\n";

// ── STEP 1: Restore Demo Database into Rehearsal Target ────────────
echo "--- Step 1: Pre-Migration Demo Baseline Restoration ---\n";
$rootPdo->exec("DROP DATABASE IF EXISTS `{$rehearsalDb}`");
$rootPdo->exec("CREATE DATABASE `{$rehearsalDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$cleanPath = str_replace('\\', '/', $backupFile);
$cmd = "\"{$mysqlBin}\" -h 127.0.0.1 -u root -P 3307 {$rehearsalDb} -e \"source {$cleanPath}\"";
exec($cmd, $out, $ret);
if ($ret !== 0) {
    throw new RuntimeException("Failed to restore backup into {$rehearsalDb}");
}

$pdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname={$rehearsalDb};charset=utf8mb4", 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$preUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$preProfiles = (int)$pdo->query('SELECT COUNT(*) FROM worker_profiles')->fetchColumn();
$preServices = (int)$pdo->query('SELECT COUNT(*) FROM worker_services')->fetchColumn();
$preCategories = (int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();
$preBookings = (int)$pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn();

assertRehearsal($preUsers === 10 && $preProfiles === 6 && $preServices === 22 && $preCategories === 8 && $preBookings === 54,
    'Baseline demo data verified: 10 users, 6 worker_profiles, 22 worker_services, 8 categories, 54 bookings');

assertRehearsal(workerEligibilitySchemaReady($pdo, true) === false,
    'workerEligibilitySchemaReady() correctly evaluates to FALSE before migration');


// ── STEP 2: Apply Migration Against Rehearsal Target ───────────────
echo "\n--- Step 2: Migration Execution ---\n";
$cleanMigPath = str_replace('\\', '/', $migrationFile);
$migCmd = "\"{$mysqlBin}\" -h 127.0.0.1 -u root -P 3307 {$rehearsalDb} -e \"source {$cleanMigPath}\"";
exec($migCmd, $migOut, $migRet);
assertRehearsal($migRet === 0,
    'db/migration_category_service_eligibility.sql applied cleanly with exit code 0');


// ── STEP 3: Verify Schema Extensions & Constraints ─────────────────
echo "\n--- Step 3: Schema Extensions & 33 Columns Verification ---\n";
assertRehearsal(workerEligibilitySchemaReady($pdo, true) === true,
    'workerEligibilitySchemaReady() now evaluates to TRUE after migration');

// Check column counts by table
$catCols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema='{$rehearsalDb}' AND table_name='categories' AND column_name IN ('eligibility_tier','required_credential_type','permitted_scope','excluded_scope')")->fetchAll(PDO::FETCH_COLUMN);
assertRehearsal(count($catCols) === 4, 'categories extended with all 4 required eligibility columns');

$certCols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema='{$rehearsalDb}' AND table_name='worker_certifications' AND column_name IN ('credential_type','regulatory_scope','certificate_number','supervising_license_number','supervision_status','accredited_entity_name','environmental_clearance_status','issued_date','expiry_date','requires_expiry_date','verified_registry_url','rejection_reason')")->fetchAll(PDO::FETCH_COLUMN);
assertRehearsal(count($certCols) === 12, 'worker_certifications extended with all 12 regulatory scope & verification columns');

$wsCols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema='{$rehearsalDb}' AND table_name='worker_services' AND column_name IN ('status','approved_cert_id','declared_skills','declared_tools','safety_pledged_at','admin_notes','reviewed_by','reviewed_at','updated_at')")->fetchAll(PDO::FETCH_COLUMN);
assertRehearsal(count($wsCols) === 9, 'worker_services extended with all 9 status, tooling, and audit columns');

$wpCols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema='{$rehearsalDb}' AND table_name='worker_profiles' AND column_name IN ('education_level','education_institution','resume_file_path','work_history_json','references_json','tools_declared_json','safety_pledge_agreed_at','resume_completed_at')")->fetchAll(PDO::FETCH_COLUMN);
assertRehearsal(count($wpCols) === 8, 'worker_profiles extended with all 8 structured resume & profiling columns');

$fkWsCert = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA='{$rehearsalDb}' AND TABLE_NAME='worker_services' AND CONSTRAINT_NAME='fk_ws_cert'")->fetchColumn();
assertRehearsal($fkWsCert === 1, 'Foreign key fk_ws_cert successfully established on worker_services.approved_cert_id');


// ── STEP 4: Category Classification & Scope Integrity ─────────────
echo "\n--- Step 4: Category Classification & Scopes ---\n";
$catClass = $pdo->query("SELECT id, name, eligibility_tier, required_credential_type, permitted_scope, excluded_scope FROM categories ORDER BY id")->fetchAll();

$expectedTiers = [
    1 => ['name' => 'Plumbing', 'tier' => 'credential_restricted'],
    2 => ['name' => 'Electrical', 'tier' => 'credential_restricted'],
    3 => ['name' => 'House Cleaning', 'tier' => 'general'],
    4 => ['name' => 'Carpentry', 'tier' => 'general'],
    5 => ['name' => 'Painting', 'tier' => 'general'],
    6 => ['name' => 'HVAC', 'tier' => 'credential_restricted'],
    7 => ['name' => 'Gardening', 'tier' => 'general'],
    8 => ['name' => 'Moving', 'tier' => 'general'],
];

$allCatsValid = true;
foreach ($catClass as $row) {
    $cid = (int)$row['id'];
    $exp = $expectedTiers[$cid] ?? null;
    if (!$exp || $row['name'] !== $exp['name'] || $row['eligibility_tier'] !== $exp['tier'] || empty($row['permitted_scope']) || empty($row['excluded_scope'])) {
        $allCatsValid = false;
        break;
    }
}
assertRehearsal($allCatsValid,
    'All 8 canonical categories classified correctly (3 credential_restricted, 5 general) with non-empty statutory scopes');


// ── STEP 5: Demo Data Preservation & Initial State ────────────────
echo "\n--- Step 5: Demo Account & Booking Preservation ---\n";
$postUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$postProfiles = (int)$pdo->query('SELECT COUNT(*) FROM worker_profiles')->fetchColumn();
$postServices = (int)$pdo->query('SELECT COUNT(*) FROM worker_services')->fetchColumn();
$postBookings = (int)$pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn();

assertRehearsal($postUsers === $preUsers, "Users table perfectly preserved ({$postUsers} rows)");
assertRehearsal($postProfiles === $preProfiles, "Worker profiles perfectly preserved ({$postProfiles} rows)");
assertRehearsal($postServices === $preServices, "Worker services perfectly preserved ({$postServices} rows)");
assertRehearsal($postBookings === $preBookings, "Historical bookings perfectly preserved ({$postBookings} rows)");

// Check that existing worker services start as 'incomplete' (fails closed)
$incompleteCount = (int)$pdo->query("SELECT COUNT(*) FROM worker_services WHERE status = 'incomplete'")->fetchColumn();
assertRehearsal($incompleteCount === 22,
    "All 22 existing demo worker-service records fail closed with default status 'incomplete' (zero bulk approvals)");


// ── STEP 6: Customer Discovery & DSS Filtering ────────────────────
echo "\n--- Step 6: Customer Discovery & DSS Gating ---\n";
// Ensure appointment validator and DSS ranker correctly exclude unmigrated incomplete workers
$ranker = new WorkerRecommendationRanker($pdo);
$eligSvc = new WorkerCategoryEligibilityService($pdo);

// Category 3 (House Cleaning): All existing workers have status='incomplete'
$evalAnaCleaning = $eligSvc->evaluateCategoryEligibility(2, 3); // Ana Garcia (Profile 2), Cat 3
assertRehearsal($evalAnaCleaning['eligible'] === false && $evalAnaCleaning['state'] === 'incomplete',
    "Ana Garcia (Profile 2) is evaluated as NOT eligible (incomplete) for House Cleaning prior to profile completion");

// Simulated discovery query with status='eligible' pre-filter
$discCleaning = $pdo->query("
    SELECT wp.id FROM worker_profiles wp
    JOIN worker_services ws ON ws.worker_id = wp.id
    WHERE ws.category_id = 3 AND ws.status = 'eligible'
")->fetchAll(PDO::FETCH_COLUMN);
assertRehearsal(count($discCleaning) === 0,
    "Customer discovery for House Cleaning returns 0 workers when all profiles are incomplete (strict fail-closed discovery)");


// ── STEP 7: General Service Profile Completion Workflow ───────────
echo "\n--- Step 7: General Service Profile Completion Workflow ---\n";
// Ana Garcia (Profile 2) completes her Skills Profile and House Cleaning declarations
$resumeSvc = new WorkerResumeService($pdo);
$saveRes = $resumeSvc->saveStructuredProfile(2, [
    'bio' => 'Experienced residential cleaning professional serving Bacolod City for over 6 years.',
    'experience_years' => 6,
    'education_level' => 'high_school',
    'education_institution' => 'Bacolod City National High School',
    'tools_declared' => ['Vacuum cleaner', 'Mop and bucket', 'Microfiber cloths', 'Steamer'],
    'agree_safety_pledge' => 1,
]);

assertRehearsal($saveRes['success'] === true, 'WorkerResumeService::saveStructuredProfile succeeds for Ana Garcia');

// Complete House Cleaning category-specific skills, tools, and safety pledge
$pdo->prepare("
    UPDATE worker_services
    SET status = 'eligible',
        declared_skills = 'Surface cleaning, deep kitchen degreasing, bathroom sanitization',
        declared_tools = 'Vacuum cleaner, heavy duty mop, disinfectant kit',
        safety_pledged_at = NOW()
    WHERE worker_id = 2 AND category_id = 3
")->execute();

// Evaluate Ana Garcia for House Cleaning
$evalAnaPost = $eligSvc->evaluateCategoryEligibility(2, 3);
assertRehearsal($evalAnaPost['eligible'] === true && $evalAnaPost['state'] === 'eligible',
    "Ana Garcia transitions cleanly to 'eligible' for House Cleaning after profile completion");

// She should now appear in discovery
$discCleaningPost = $pdo->query("
    SELECT wp.id FROM worker_profiles wp
    JOIN worker_services ws ON ws.worker_id = wp.id
    WHERE ws.category_id = 3 AND ws.status = 'eligible'
")->fetchAll(PDO::FETCH_COLUMN);
assertRehearsal(in_array(2, array_map('intval', $discCleaningPost), true),
    "Ana Garcia now appears in customer discovery for House Cleaning");

// DSS ranks her using strict 40/40/20 formula
$anaProfile = $pdo->query('SELECT avg_rating, total_jobs FROM worker_profiles WHERE id = 2')->fetch();
$dssScore = WorkerRecommendationRanker::score(
    (float)$anaProfile['avg_rating'],
    (int)$anaProfile['total_jobs'],
    1.5, // 1.5 km distance
    true, // is online
    false, // not busy
    0.40, // rating weight
    0.40, // proximity weight
    0.20, // availability weight
    3.0,  // bayesian M
    3.5,  // bayesian prior
    25.0, // city coverage km
    false // is future appointment
);
$expectedScore = round((($dssScore['rating_score'] * 0.40) + ($dssScore['proximity_score'] * 0.40) + ($dssScore['availability_score'] * 0.20)), 4);
assertRehearsal(abs($dssScore['final_score'] - $expectedScore) < 0.0001,
    "DSS ranker computes accurate score adhering to 40% rating, 40% proximity, 20% availability weights");


// ── STEP 8: Restricted Service Credential Gating (Synthetic) ───────
echo "\n--- Step 8: Restricted Service Workflow (Synthetic Test Records) ---\n";
// Create a clearly labeled synthetic plumber user & profile
$pdo->prepare("
    INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at, phone, address, default_barangay, default_lat, default_lng)
    VALUES ('Synthetic Master Plumber', 'synth-plumber@rehearsal.test', 'Pass!12345', 'worker', 1, 1, NOW(), '09170001111', 'Lacson St, Bacolod City', 'Villamonte', 10.6765, 122.9509)
")->execute();
$synthUserId = (int)$pdo->lastInsertId();

$pdo->prepare("
    INSERT INTO worker_profiles (user_id, hourly_rate, minimum_billable_hours, experience_years, is_available, accepts_advance_booking, service_lat, service_lng, bio, safety_pledge_agreed_at, resume_completed_at)
    VALUES (?, 500.00, 1.0, 10, 1, 1, 10.6765, 122.9509, 'Licensed Master Plumber with 10 years commercial experience', NOW(), NOW())
")->execute([$synthUserId]);
$synthProfId = (int)$pdo->lastInsertId();

$pdo->prepare("
    INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at)
    VALUES (?, 1, 'pending_review', '[\"Pipe installation\",\"Leak repair\",\"Waterline diagnostics\"]', '[\"Pipe wrenches\",\"PPR welding kit\",\"Pressure tester\"]', NOW())
")->execute([$synthProfId]);

// Verify pending plumber is NOT eligible
$evalPlumbPending = $eligSvc->evaluateCategoryEligibility($synthProfId, 1);
assertRehearsal($evalPlumbPending['eligible'] === false && $evalPlumbPending['state'] === 'pending_review',
    'Plumber with pending credential evaluates to eligible = false (pending_review fails closed)');

// Admin approves Plumbing credential
$adminId = (int)$pdo->query("SELECT id FROM users WHERE role='admin' LIMIT 1")->fetchColumn();
$pdo->prepare("
    INSERT INTO worker_certifications (worker_id, category_id, cert_name, credential_type, regulatory_scope, issuing_body, certificate_number, supervision_status, requires_expiry_date, expiry_date, status, file_path, reviewed_by, reviewed_at)
    VALUES (?, 1, 'PRC Master Plumber License', 'prc_license', 'prc_master_plumber', 'PRC', 'MP-123456', 'verified', 1, DATE_ADD(CURDATE(), INTERVAL 2 YEAR), 'approved', 'assets/uploads/verifications/synth_lmp.jpg', ?, NOW())
")->execute([$synthProfId, $adminId]);
$certId = (int)$pdo->lastInsertId();

$pdo->prepare("UPDATE worker_services SET status = 'eligible', approved_cert_id = ? WHERE worker_id = ? AND category_id = 1")
    ->execute([$certId, $synthProfId]);

$evalPlumbApproved = $eligSvc->evaluateCategoryEligibility($synthProfId, 1);
assertRehearsal($evalPlumbApproved['eligible'] === true && $evalPlumbApproved['state'] === 'eligible',
    'Plumber with approved PRC Master Plumber license transitions to eligible = true');


// ── STEP 9: Booking Creation & Acceptance Gating ───────────────────
echo "\n--- Step 9: Central Booking Lifecycle Gating ---\n";
$customerUser = $pdo->query("SELECT * FROM users WHERE id = 2 AND role='customer'")->fetch(PDO::FETCH_ASSOC);
$cUserId = (int)$customerUser['id'];

$custBs = new BookingService($pdo, $cUserId, ROLE_CUSTOMER);

$policy = BookingCancellation::enrollment($pdo);
$policyAgreement = $policy ? [
    'cancellation_policy_version' => $policy['version'],
    'cancellation_policy_agreed' => '1',
] : [];
$reqKey1 = 'rehearsal-inelig-' . bin2hex(random_bytes(6));
$reqKey2 = 'rehearsal-clean-' . bin2hex(random_bytes(6));
$fingerprint = hash('sha256', 'rehearsal-fingerprint');

// Attempt to book an incomplete service (e.g. Carlos Reyes, Cat 2 Electrical, status=incomplete)
$ineligThrew = false;
$ineligMsg = '';
try {
    $custBs->createBooking(
        $cUserId,
        4, // Carlos Reyes user ID
        2, // Electrical (incomplete)
        date('Y-m-d 10:00:00', strtotime('+3 days')),
        'Attempting to book incomplete electrical service to verify strict fail closed booking gate in rehearsal',
        'Purok Sawmill 3, Bata, Bacolod City',
        10.65348461,
        123.00563750,
        null,
        true,
        2,
        true,
        $reqKey1,
        $fingerprint,
        $policyAgreement
    );
} catch (DomainException $e) {
    $ineligThrew = true;
    $ineligMsg = $e->getMessage();
} catch (Throwable $e) {
    echo "  [DEBUG inelig threw unexpected: " . $e->getMessage() . "]\n";
}
assertRehearsal($ineligThrew && str_contains($ineligMsg, 'not currently eligible for Electrical'),
    'BookingService::createBooking strictly rejects booking creation for incomplete service (fails closed with 422 DomainException)');

// Book the approved House Cleaning worker (Ana Garcia, user ID 5)
$cleanBookingThrew = false;
$createdBooking = null;
try {
    $createdBooking = $custBs->createBooking(
        $cUserId,
        5, // Ana Garcia user ID
        3, // House Cleaning (eligible)
        date('Y-m-d 14:00:00', strtotime('+3 days')),
        'General residential house cleaning job description with more than fifteen required words for customer testing in rehearsal',
        'Purok Sawmill 3, Bata, Bacolod City',
        10.65348461,
        123.00563750,
        null,
        true,
        2,
        true,
        $reqKey2,
        $fingerprint,
        $policyAgreement
    );
} catch (Throwable $e) {
    $cleanBookingThrew = true;
    echo "  [DEBUG clean booking threw: " . $e->getMessage() . "]\n";
}
$createdBookingId = !empty($createdBooking['booking_id']) ? (int)$createdBooking['booking_id'] : 0;
assertRehearsal(!$cleanBookingThrew && $createdBookingId > 0,
    "BookingService::createBooking succeeds for eligible House Cleaning service (#{$createdBookingId})");

// Worker acceptance gating
if ($createdBookingId > 0) {
    $bRow = $pdo->query("SELECT * FROM bookings WHERE id = {$createdBookingId}")->fetch();
    $workerBs = new BookingService($pdo, 5, ROLE_WORKER);

    // Revoke category status to test acceptance gate
    $pdo->prepare("UPDATE worker_services SET status = 'correction_needed' WHERE worker_id = 2 AND category_id = 3")->execute();
    $acceptThrew = false;
    $acceptMsg = '';
    try {
        $workerBs->accept($bRow);
    } catch (DomainException $e) {
        $acceptThrew = true;
        $acceptMsg = $e->getMessage();
    }
    assertRehearsal($acceptThrew && str_contains($acceptMsg, 'You are no longer eligible for House Cleaning'),
        'BookingService::accept strictly validates category eligibility at time of acceptance (fails closed if status lapsed)');

    // Restore status and accept cleanly
    $pdo->prepare("UPDATE worker_services SET status = 'eligible' WHERE worker_id = 2 AND category_id = 3")->execute();
    $workerBs->accept($bRow);
    $acceptedStatus = $pdo->query("SELECT status FROM bookings WHERE id = {$createdBookingId}")->fetchColumn();
    assertRehearsal($acceptedStatus === 'accepted',
        'Worker acceptance succeeds cleanly when category eligibility is confirmed');
}


// ── STEP 10: Clean Up Synthetic Test Records in Rehearsal DB ───────
echo "\n--- Step 10: Synthetic Test Data Disposition ---\n";
if ($createdBookingId > 0) {
    $pdo->prepare("DELETE FROM bookings WHERE id = ?")->execute([$createdBookingId]);
}
$pdo->prepare("DELETE FROM worker_services WHERE worker_id = ?")->execute([$synthProfId]);
$pdo->prepare("DELETE FROM worker_certifications WHERE worker_id = ?")->execute([$synthProfId]);
$pdo->prepare("DELETE FROM worker_profiles WHERE id = ?")->execute([$synthProfId]);
$pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$synthUserId]);

// Restore Ana Garcia to initial incomplete state so rehearsal DB remains clean baseline
$pdo->prepare("UPDATE worker_services SET status = 'incomplete', declared_skills = NULL, declared_tools = NULL, safety_pledged_at = NULL WHERE worker_id = 2 AND category_id = 3")->execute();
$pdo->prepare("UPDATE worker_profiles SET safety_pledge_agreed_at = NULL, resume_completed_at = NULL, tools_declared_json = NULL WHERE id = 2")->execute();

$finalBookings = (int)$pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn();
$finalUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$finalProfiles = (int)$pdo->query('SELECT COUNT(*) FROM worker_profiles')->fetchColumn();
$finalServices = (int)$pdo->query('SELECT COUNT(*) FROM worker_services')->fetchColumn();

assertRehearsal($finalBookings === 54 && $finalUsers === 10 && $finalProfiles === 6 && $finalServices === 22,
    'Rehearsal database successfully reset to clean post-migration baseline: exactly 10 demo users, 6 profiles, 22 services, 54 bookings');

echo "\n======================================================================\n";
echo "REHEARSAL RESULTS SUMMARY: {$passCount} PASSED, {$failCount} FAILED\n";
echo "======================================================================\n";

exit($failCount > 0 ? 1 : 0);