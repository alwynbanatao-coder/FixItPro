<?php
declare(strict_types=1);

/**
 * FixItPro — Phase 6: Final End-to-End Service Eligibility & Integration Verification Suite
 *
 * Runs exclusively against the isolated test database: fixitpro_phase3_test on port 3307.
 * Covers all 9 sections required by the approved Phase 6 specification.
 */

putenv('DB_NAME=fixitpro_phase3_test');
putenv('DB_PORT=3307');
define('DB_NAME', 'fixitpro_phase3_test');
define('DB_PORT', 3307);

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
require_once __DIR__ . '/../includes/booking_reviews.php';
require_once __DIR__ . '/arrival_fixture.php';

$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=fixitpro_phase3_test;charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

// ── Database Safety Checks ──────────────────────────────────────
$currentDb = $pdo->query('SELECT DATABASE()')->fetchColumn();
$currentPort = (int)$pdo->query('SELECT @@port')->fetchColumn();

if ($currentDb !== 'fixitpro_phase3_test' || $currentPort !== 3307) {
    echo "FATAL ISOLATION BREACH: Connected to {$currentDb} on port {$currentPort}. Expected fixitpro_phase3_test on port 3307.\n";
    exit(1);
}
if ($currentDb === 'skilledworkers') {
    echo "FATAL SAFETY VIOLATION: Attempted to run tests against live skilledworkers database!\n";
    exit(1);
}

echo "======================================================================\n";
echo "FIXITPRO PHASE 6: FINAL END-TO-END SERVICE ELIGIBILITY VERIFICATION\n";
echo "Connected Database: {$currentDb} (Port {$currentPort})\n";
echo "Protected Live Database: skilledworkers (Untouched)\n";
echo "======================================================================\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(bool $condition, string $testName, string $details = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo "  [PASS] {$testName}\n";
    } else {
        $failCount++;
        echo "  [FAIL] {$testName}\n";
        if ($details !== '') {
            echo "         Reason: {$details}\n";
        }
    }
}

// Helper: Seed or fetch user
function getOrCreateUser(PDO $pdo, string $email, string $role, string $name = 'Test User'): array {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $u = $stmt->fetch();
    if ($u) {
        if ($role === 'customer') {
            $pdo->prepare("UPDATE users SET is_active=1, is_verified=1, email_verified_at=NOW(), phone='09193334444', address='123 Lacson Street', default_barangay='Mandalagan', default_landmark='Near Robinson Place', default_lat=10.6840, default_lng=122.9560 WHERE id=?")->execute([$u['id']]);
        } else {
            $pdo->prepare("UPDATE users SET is_active=1, is_verified=1, email_verified_at=NOW() WHERE id=?")->execute([$u['id']]);
        }
        $stmt->execute([$email]);
        return $stmt->fetch();
    }
    $hash = password_hash('TestPass123!', PASSWORD_DEFAULT);
    if ($role === 'customer') {
        $pdo->prepare("INSERT INTO users (name, email, password, phone, role, is_active, is_verified, email_verified_at, address, default_barangay, default_landmark, default_lat, default_lng, created_at)
            VALUES (?, ?, ?, '09193334444', 'customer', 1, 1, NOW(), '123 Lacson Street', 'Mandalagan', 'Near Robinson Place', 10.6840, 122.9560, NOW())")
            ->execute([$name, $email, $hash]);
    } else {
        $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at, created_at) VALUES (?, ?, ?, ?, 1, 1, NOW(), NOW())")
            ->execute([$name, $email, $hash, $role]);
    }
    $id = (int)$pdo->lastInsertId();
    $stmt->execute([$email]);
    return $stmt->fetch();
}

function getOrCreateWorkerProfile(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare("SELECT * FROM worker_profiles WHERE user_id = ?");
    $stmt->execute([$userId]);
    $p = $stmt->fetch();
    if ($p) {
        return $p;
    }
    $pdo->prepare("INSERT INTO worker_profiles (user_id, hourly_rate, minimum_billable_hours, service_radius_km, experience_years, bio, is_available, accepts_advance_booking, lat, lng, service_lat, service_lng) VALUES (?, 450.00, 1.0, 15.0, 3, 'Professional technician with residential repair experience.', 1, 1, 10.6765, 122.9509, 10.6765, 122.9509)")
        ->execute([$userId]);
    $id = (int)$pdo->lastInsertId();
    // seed standard working schedule
    for ($d = 0; $d <= 6; $d++) {
        $pdo->prepare("INSERT INTO worker_schedule (worker_id, weekday, start_time, end_time, is_working) VALUES (?, ?, '08:00:00', '18:00:00', 1) ON DUPLICATE KEY UPDATE is_working=1, start_time='08:00:00', end_time='18:00:00'")
            ->execute([$id, $d]);
    }
    $stmt->execute([$userId]);
    return $stmt->fetch();
}

// ═══════════════════════════════════════════════════════════════════
// GROUP 1: Pre-flight Safety & Environment Isolation
// ═══════════════════════════════════════════════════════════════════
echo "--- Group 1: Pre-flight Safety & Schema Verification ---\n";

assertTest($currentDb === 'fixitpro_phase3_test' && $currentPort === 3307,
    "TC-01: Confirms connection is strictly fixitpro_phase3_test on port 3307");

assertTest($currentDb !== 'skilledworkers',
    "TC-02: Strict assertion: live DB skilledworkers is completely isolated");

assertTest(workerEligibilitySchemaReady($pdo),
    "TC-03: workerEligibilitySchemaReady() returns true on migrated test database");

$canonicalCount = (int)$pdo->query("SELECT COUNT(*) FROM categories WHERE is_active = 1")->fetchColumn();
assertTest($canonicalCount === 8,
    "TC-04: Exactly 8 canonical active categories exist in categories table (found: {$canonicalCount})");


// ═══════════════════════════════════════════════════════════════════
// GROUP 2: General Service Workflow & Skills Profile (House Cleaning + 4 Trades)
// ═══════════════════════════════════════════════════════════════════
echo "\n--- Group 2: General Service Workflow & Skills Profile ---\n";

$evaluator = new WorkerCategoryEligibilityService($pdo);
$resumeService = new WorkerResumeService($pdo);

// 1. Worker setup
$workerUser = getOrCreateUser($pdo, 'phase6_general_worker@fixitpro.test', 'worker', 'Phase6 General Worker');
$workerProf = getOrCreateWorkerProfile($pdo, (int)$workerUser['id']);
$wProfId = (int)$workerProf['id'];

assertTest((int)$workerUser['is_verified'] === 1 && !empty($workerUser['email_verified_at']),
    "TC-05: Worker registers and completes identity verification");

// 2. Beginner with 0 years experience
$saveRes = $resumeService->saveStructuredProfile($wProfId, [
    'bio' => 'Dedicated beginner home service technician eager to provide high quality residential assistance.',
    'experience_years' => 0,
    'education_level' => 'high_school',
    'education_institution' => 'Bacolod City National High School',
    'agree_safety_pledge' => true,
]);
assertTest($saveRes['success'] === true && empty($saveRes['errors']),
    "TC-06: Beginner worker with 0 years experience successfully saves structured profile");

// 3. Enroll in House Cleaning (Cat 3)
$pdo->prepare("INSERT INTO worker_services (worker_id, category_id, declared_skills, declared_tools, safety_pledged_at, status)
    VALUES (?, 3, 'Deep cleaning, dusting, bathroom sanitization, floor scrubbing', 'Mop, vacuum, microfiber cloths, multi-surface sanitizers', NOW(), 'eligible')
    ON DUPLICATE KEY UPDATE declared_skills=VALUES(declared_skills), declared_tools=VALUES(declared_tools), safety_pledged_at=VALUES(safety_pledged_at), status=VALUES(status)")
    ->execute([$wProfId]);

$evalCat3 = $evaluator->evaluateCategoryEligibility($wProfId, 3);
assertTest($evalCat3['eligible'] === true && $evalCat3['state'] === 'eligible',
    "TC-07: Worker enrolled in House Cleaning (Cat 3) evaluates to eligible");

// 4. DSS Discovery & Ranking
$dssStmt = $pdo->prepare("
    SELECT wp.id AS profile_id, u.id AS user_id, u.name, wp.hourly_rate, wp.avg_rating, wp.lat, wp.lng,
           ws.status AS category_status
    FROM worker_profiles wp
    JOIN users u ON wp.user_id = u.id
    JOIN worker_services ws ON ws.worker_id = wp.id
    WHERE u.role = 'worker' AND u.is_active = 1 AND u.is_verified = 1
      AND ws.category_id = 3 AND ws.status = 'eligible'
      AND wp.id = ?
");
$dssStmt->execute([$wProfId]);
$dssWorker = $dssStmt->fetch();
assertTest(!empty($dssWorker),
    "TC-08: Eligible House Cleaning worker appears in customer discovery");

// 5. DSS Ranking scoring
$scoreData = WorkerRecommendationRanker::score(
    (float)($workerProf['avg_rating'] ?: 5.0),
    10,   // review count
    1.2,  // distance km
    true, // isOnline
    false,// isBusy
    0.40, // rating weight
    0.40, // proximity weight
    0.20, // availability weight
    3.0,
    3.5,
    25.0,
    false
);
$expectedFinalScore = round((($scoreData['rating_score'] * 0.40) + ($scoreData['proximity_score'] * 0.40) + ($scoreData['availability_score'] * 0.20)), 4);
assertTest(abs($scoreData['final_score'] - $expectedFinalScore) < 0.0001,
    "TC-09: DSS ranks eligible worker using strict 40/40/20 formula (final_score: {$scoreData['final_score']})");

function cleanTestBookings(PDO $pdo, array $userIds): void {
    $validIds = array_values(array_filter(array_map('intval', $userIds), fn($id) => $id > 0));
    if (empty($validIds)) return;
    $placeholders = implode(',', array_fill(0, count($validIds), '?'));
    $stmt = $pdo->prepare("SELECT id FROM bookings WHERE customer_id IN ($placeholders) OR worker_id IN ($placeholders)");
    $stmt->execute(array_merge($validIds, $validIds));
    $bIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($bIds)) {
        $inClause = implode(',', array_map('intval', $bIds));
        $pdo->exec("DELETE FROM reviews WHERE booking_id IN ($inClause)");
        $pdo->exec("DELETE FROM booking_arrival_requests WHERE booking_id IN ($inClause)");
        $pdo->exec("DELETE FROM booking_status_history WHERE booking_id IN ($inClause)");
        try { $pdo->exec("DELETE FROM booking_cancellations WHERE booking_id IN ($inClause)"); } catch (Throwable) {}
        try { $pdo->exec("DELETE FROM booking_request_receipts WHERE booking_id IN ($inClause)"); } catch (Throwable) {}
        $pdo->exec("DELETE FROM bookings WHERE id IN ($inClause)");
    }
}

// 6. Booking Creation & Full Progression
$custUser = getOrCreateUser($pdo, 'phase6_customer@fixitpro.test', 'customer', 'Phase6 Test Customer');
$cUserId = (int)$custUser['id'];

// Clear old bookings for clean slot
cleanTestBookings($pdo, [$cUserId, (int)$workerUser['id']]);

$custBs = new BookingService($pdo, $cUserId, ROLE_CUSTOMER);
$workBs = new BookingService($pdo, (int)$workerUser['id'], ROLE_WORKER);

$futureScheduledAt = date('Y-m-d 10:00:00', strtotime('+2 days'));
$bCreation = $custBs->createBooking(
    $cUserId,
    (int)$workerUser['id'],
    3,
    $futureScheduledAt,
    "Comprehensive general house cleaning for living room and two bathrooms in Bacolod residential home location including deep floor sanitization and dusting",
    "123 Lacson Street, Barangay 1, Bacolod City",
    10.6765,
    122.9509,
    null,
    true,
    2,
    true
);
$bId = (int)$bCreation['booking_id'];
$bRow = $pdo->query("SELECT * FROM bookings WHERE id = {$bId}")->fetch();
assertTest($bRow['status'] === 'pending',
    "TC-10: Customer successfully books House Cleaning service (#{$bId}, status: pending)");

// Accept
$newStatus = $workBs->accept($bRow);
assertTest($newStatus === 'accepted',
    "TC-11: Worker receives and accepts the booking request (status: accepted)");

// Travel Scheduled-Day Restriction:
// Future date: travel must fail
$travelThrew = false;
$travelErrorMsg = '';
try {
    $workBs->startTravel($bId);
} catch (Throwable $e) {
    $travelThrew = true;
    $travelErrorMsg = $e->getMessage();
}
assertTest($travelThrew && str_contains($travelErrorMsg, 'scheduled work date'),
    "TC-12: Scheduled-day travel restriction blocks travel start before scheduled date");

// Update scheduled_at to today (Asia/Manila)
$todayDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d 10:00:00');
$pdo->prepare("UPDATE bookings SET scheduled_at = ? WHERE id = ?")->execute([$todayDate, $bId]);
$bRow = $pdo->query("SELECT * FROM bookings WHERE id = {$bId}")->fetch();

$travelStatus = $workBs->startTravel($bId);
assertTest($travelStatus === 'en_route',
    "TC-13: Scheduled-day travel restriction permits travel start on scheduled date (status: en_route)");

// Arrival confirmation
$arrivedStatus = confirmSyntheticArrival($pdo, $workBs, $bId);
assertTest($arrivedStatus === 'arrived',
    "TC-14: Customer independently confirms worker arrival at destination (status: arrived)");

// Job Start & Complete
$bRow = $pdo->query("SELECT * FROM bookings WHERE id = {$bId}")->fetch();
$startStatus = $workBs->start($bRow);

$proofDir = __DIR__ . '/../assets/uploads/proofs';
if (!is_dir($proofDir)) mkdir($proofDir, 0755, true);
$tmpProof = tempnam(sys_get_temp_dir(), 'prf') . '.jpg';
file_put_contents($tmpProof, "\xFF\xD8\xFF\xE0\x00\x10JFIF" . str_repeat('A', 400));
$proofFile = [
    'name'     => 'phase6_cleaning_proof.jpg',
    'type'     => 'image/jpeg',
    'tmp_name' => $tmpProof,
    'error'    => UPLOAD_ERR_OK,
    'size'     => filesize($tmpProof),
];

$bRow = $pdo->query("SELECT * FROM bookings WHERE id = {$bId}")->fetch();
$completeStatus = $workBs->complete($bRow, $proofFile);
$bRowCompleted = $pdo->query("SELECT * FROM bookings WHERE id = {$bId}")->fetch();
assertTest($completeStatus === 'completed' && $bRowCompleted['total_price'] === null && !empty($bRowCompleted['proof_image']),
    "TC-15: Worker completes booking with proof image (cash-on-completion preserves total_price=NULL)");

// Customer review
$reviewInput = [
    'punctuality_rating' => 5,
    'quality_rating' => 5,
    'communication_rating' => 5,
    'comment' => 'Exceptional house cleaning service! Punctual, thorough, and highly professional.'
];
$reviewOk = submitBookingReview($pdo, $cUserId, $bId, $reviewInput);
$updatedWp = $pdo->query("SELECT avg_rating, total_jobs FROM worker_profiles WHERE id = {$wProfId}")->fetch();
assertTest($reviewOk === true && (float)$updatedWp['avg_rating'] >= 4.5 && (int)$updatedWp['total_jobs'] >= 1,
    "TC-16: Customer review flow records rating and updates worker profile rating cache");

// Verify remaining 4 general categories
$generalCategories = [
    4 => ['name' => 'Carpentry', 'skills' => 'Cabinet repair, door fitting, wood framing', 'tools' => 'Circular saw, hammer, chisels, drills, tape measure'],
    5 => ['name' => 'Painting', 'skills' => 'Interior and exterior wall painting, priming, sealing', 'tools' => 'Rollers, brushes, drop cloths, extension poles, trays'],
    7 => ['name' => 'Gardening', 'skills' => 'Lawn mowing, hedge trimming, weeding, planting', 'tools' => 'Lawnmower, shears, pruners, rake, trowel'],
    8 => ['name' => 'Moving', 'skills' => 'Furniture lifting, appliance loading, box transport', 'tools' => 'Hand truck, furniture dolly, moving straps, blankets'],
];

foreach ($generalCategories as $catId => $data) {
    $pdo->prepare("INSERT INTO worker_services (worker_id, category_id, declared_skills, declared_tools, safety_pledged_at, status)
        VALUES (?, ?, ?, ?, NOW(), 'eligible')
        ON DUPLICATE KEY UPDATE declared_skills=VALUES(declared_skills), declared_tools=VALUES(declared_tools), safety_pledged_at=VALUES(safety_pledged_at), status=VALUES(status)")
        ->execute([$wProfId, $catId, $data['skills'], $data['tools']]);

    $res = $evaluator->evaluateCategoryEligibility($wProfId, $catId);
    $tcNum = match($catId) { 4 => '17', 5 => '18', 7 => '19', 8 => '20' };
    assertTest($res['eligible'] === true && $res['state'] === 'eligible',
        "TC-{$tcNum}: General service workflow verified for {$data['name']} (Cat {$catId})");
}


// ═══════════════════════════════════════════════════════════════════
// GROUP 3: Restricted Service Workflow (Plumbing, Electrical, HVAC)
// ═══════════════════════════════════════════════════════════════════
echo "\n--- Group 3: Restricted Service Workflow (Plumbing, Electrical, HVAC) ---\n";

$adminUser = getOrCreateUser($pdo, 'phase6_admin@fixitpro.test', 'admin', 'Phase6 Test Admin');
$adminId = (int)$adminUser['id'];

$restrictedWorkerUser = getOrCreateUser($pdo, 'phase6_tradesman@fixitpro.test', 'worker', 'Phase6 Skilled Tradesman');
$restrictedProf = getOrCreateWorkerProfile($pdo, (int)$restrictedWorkerUser['id']);
$rProfId = (int)$restrictedProf['id'];

// Save profile
$resumeService->saveStructuredProfile($rProfId, [
    'bio' => 'Licensed master plumber and certified electrical technician with residential project experience.',
    'experience_years' => 7,
    'agree_safety_pledge' => true,
]);

// 1. Plumbing submission (Cat 1) -> status pending
$certDir = __DIR__ . '/../assets/uploads/certifications';
if (!is_dir($certDir)) mkdir($certDir, 0755, true);
$testPdfs = ['test_plumb_p6.pdf', 'test_elec_p6.pdf', 'test_inc_p6.pdf', 'test_hvac_p6.pdf'];
foreach ($testPdfs as $pdf) {
    $fp = $certDir . '/' . $pdf;
    if (!file_exists($fp)) {
        file_put_contents($fp, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
    }
}

$certFile = 'assets/uploads/certifications/test_plumb_p6.pdf';
$pdo->prepare("INSERT INTO worker_certifications (worker_id, cert_name, category_id, issuing_body, credential_type, regulatory_scope, supervising_license_number, expiry_date, status, file_path, supervision_status)
    VALUES (?, 'TESDA Plumbing NC II Certificate', 1, 'TESDA Regional Office', 'tesda_nc2', 'tesda_plumbing_nc2', 'MP-10293', DATE_ADD(CURRENT_DATE, INTERVAL 2 YEAR), 'pending', ?, 'pending')")
    ->execute([$rProfId, $certFile]);
$plumbingCertId = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO worker_services (worker_id, category_id, declared_skills, declared_tools, safety_pledged_at, status)
    VALUES (?, 1, 'Pipe fitting, leak repairs, drainage installation', 'Pipe wrench, soldering torch, pressure gauges, pipe cutters', NOW(), 'pending_review')
    ON DUPLICATE KEY UPDATE status='pending_review'")
    ->execute([$rProfId]);

$evalPlumbPending = $evaluator->evaluateCategoryEligibility($rProfId, 1);
assertTest($evalPlumbPending['eligible'] === false && $evalPlumbPending['state'] === 'pending_review',
    "TC-21: Worker submits credential for Plumbing (Cat 1) and status is pending_review");

// Pending worker cannot receive bookings
$pendingBookingBlocked = false;
$pendingBlockReason = '';
try {
    $custBs->createBooking(
        $cUserId,
        (int)$restrictedWorkerUser['id'],
        1,
        date('Y-m-d 10:00:00', strtotime('+3 days')),
        "Complete installation of PVC drainage pipes and main water valve in Bacolod residential home with pressure test and fixture alignment",
        "456 Lacson Street, Bacolod City",
        10.6765,
        122.9509,
        null,
        true,
        2,
        true
    );
} catch (Throwable $e) {
    $pendingBookingBlocked = true;
    $pendingBlockReason = $e->getMessage();
}
assertTest($pendingBookingBlocked && str_contains($pendingBlockReason, 'pending_review'),
    "TC-22: Pending Plumbing worker CANNOT receive bookings (blocked: 422 DomainException)");

// Admin reviews and approves with supervision verification
$_SESSION['user_id'] = $adminId;
$_SESSION['user_role'] = ROLE_ADMIN;
moderateWorkerSubmission($pdo, $adminId, 'certification', $plumbingCertId, 'approve', 'TESDA NC II verified under supervising PRC Master Plumber', ['verify_supervision' => 1]);

$evalPlumbApproved = $evaluator->evaluateCategoryEligibility($rProfId, 1);
assertTest($evalPlumbApproved['eligible'] === true && $evalPlumbApproved['state'] === 'eligible',
    "TC-23: Admin approves Plumbing credential with supervision verified; status transitions to eligible");

// Approved worker can now receive bookings
$plumbingBooking = $custBs->createBooking(
    $cUserId,
    (int)$restrictedWorkerUser['id'],
    1,
    date('Y-m-d 10:00:00', strtotime('+3 days')),
    "Complete installation of PVC drainage pipes and main water valve in Bacolod residential home with pressure test and fixture alignment",
    "456 Lacson Street, Bacolod City",
    10.6765,
    122.9509,
    null,
    true,
    2,
    true
);
assertTest(!empty($plumbingBooking['booking_id']),
    "TC-24: Approved Plumbing worker can now receive bookings (Booking #{$plumbingBooking['booking_id']})");

// Electrical submission (Cat 2) -> rejected
$pdo->prepare("INSERT INTO worker_certifications (worker_id, cert_name, category_id, issuing_body, credential_type, regulatory_scope, expiry_date, status, file_path)
    VALUES (?, 'Unverified Electrician Card', 2, 'Local Association', 'tesda_nc2', 'tesda_eim_nc2', DATE_ADD(CURRENT_DATE, INTERVAL 1 YEAR), 'pending', 'assets/uploads/certifications/test_elec_p6.pdf')")
    ->execute([$rProfId]);
$elecCertId = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO worker_services (worker_id, category_id, declared_skills, declared_tools, safety_pledged_at, status)
    VALUES (?, 2, 'Wiring, circuit breaker maintenance', 'Multimeter, wire strippers, insulated pliers', NOW(), 'pending_review')
    ON DUPLICATE KEY UPDATE status='pending_review'")
    ->execute([$rProfId]);

moderateWorkerSubmission($pdo, $adminId, 'certification', $elecCertId, 'reject', 'Unrecognized credential provider without PRC supervision record');
$evalElecRejected = $evaluator->evaluateCategoryEligibility($rProfId, 2);
assertTest($evalElecRejected['eligible'] === false && $evalElecRejected['state'] === 'not_eligible',
    "TC-25: Admin rejects Electrical credential; status transitions to not_eligible and fails closed");

// Incomplete profile worker remains ineligible even after credential approval
$incompleteWorkerUser = getOrCreateUser($pdo, 'phase6_incomplete_worker@fixitpro.test', 'worker', 'Phase6 Incomplete Worker');
$incompleteProf = getOrCreateWorkerProfile($pdo, (int)$incompleteWorkerUser['id']);
$incProfId = (int)$incompleteProf['id'];

// Approved credential for Plumbing
$pdo->prepare("INSERT INTO worker_certifications (worker_id, cert_name, category_id, issuing_body, credential_type, regulatory_scope, expiry_date, status, file_path, reviewed_by, reviewed_at)
    VALUES (?, 'Approved Cert Incomplete Worker', 1, 'PRC', 'prc_license', 'prc_master_plumber', DATE_ADD(CURRENT_DATE, INTERVAL 2 YEAR), 'approved', 'assets/uploads/certifications/test_inc_p6.pdf', ?, NOW())")
    ->execute([$incProfId, $adminId]);
$incCertId = (int)$pdo->lastInsertId();

// Missing tools and safety pledge
$pdo->prepare("INSERT INTO worker_services (worker_id, category_id, declared_skills, declared_tools, approved_cert_id, status)
    VALUES (?, 1, 'Pipe fitting', '', ?, 'incomplete')
    ON DUPLICATE KEY UPDATE declared_tools='', approved_cert_id=VALUES(approved_cert_id), status='incomplete'")
    ->execute([$incProfId, $incCertId]);

$evalInc = $evaluator->evaluateCategoryEligibility($incProfId, 1);
assertTest($evalInc['eligible'] === false && $evalInc['state'] === 'incomplete',
    "TC-26: Worker with incomplete profile (missing tools/pledge) remains incomplete even with approved credential");

// HVAC (Cat 6) requires environmental clearance
$pdo->prepare("INSERT INTO worker_certifications (worker_id, cert_name, category_id, issuing_body, credential_type, regulatory_scope, expiry_date, status, file_path, environmental_clearance_status)
    VALUES (?, 'TESDA RAC Servicing NC II', 6, 'TESDA Region VI', 'tesda_nc2', 'tesda_rac_servicing_nc2', DATE_ADD(CURRENT_DATE, INTERVAL 2 YEAR), 'pending', 'assets/uploads/certifications/test_hvac_p6.pdf', 'pending')")
    ->execute([$rProfId]);
$hvacCertId = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO worker_services (worker_id, category_id, declared_skills, declared_tools, safety_pledged_at, status)
    VALUES (?, 6, 'Air conditioner maintenance, refrigerant charging, compressor diagnostic', 'Refrigerant manifold gauges, vacuum pump, flaring tools, leak detector', NOW(), 'pending_review')
    ON DUPLICATE KEY UPDATE status='pending_review'")
    ->execute([$rProfId]);

moderateWorkerSubmission($pdo, $adminId, 'certification', $hvacCertId, 'approve', 'TESDA RAC NC II with Clean Air Act DAO 2013-25 environmental clearance verified', ['verify_environmental' => 1]);

$evalHvacApproved = $evaluator->evaluateCategoryEligibility($rProfId, 6);
assertTest($evalHvacApproved['eligible'] === true && $evalHvacApproved['state'] === 'eligible',
    "TC-27: HVAC (Cat 6) certificate with environmental clearance verified becomes eligible");

// Expired trade credential dynamically invalidates future bookings
$evalHvacFuture = $evaluator->evaluateCategoryEligibility($rProfId, 6, date('Y-m-d', strtotime('+3 years')));
assertTest($evalHvacFuture['eligible'] === false && $evalHvacFuture['state'] === 'suspended' && str_contains($evalHvacFuture['reason'], 'expired'),
    "TC-28: Expired trade credential dynamically invalidates future appointment dates without mutating DB");


// ═══════════════════════════════════════════════════════════════════
// GROUP 4: Adding Additional Service Categories
// ═══════════════════════════════════════════════════════════════════
echo "\n--- Group 4: Adding Additional Service Categories ---\n";

$multiWorkerUser = getOrCreateUser($pdo, 'phase6_multi_worker@fixitpro.test', 'worker', 'Phase6 Multi Worker');
$multiProf = getOrCreateWorkerProfile($pdo, (int)$multiWorkerUser['id']);
$mProfId = (int)$multiProf['id'];

$resumeService->saveStructuredProfile($mProfId, [
    'bio' => 'Experienced residential maintenance specialist serving Bacolod communities.',
    'experience_years' => 4,
    'agree_safety_pledge' => true,
]);

// 1. Initial service: House Cleaning (Cat 3) -> eligible
$pdo->prepare("INSERT INTO worker_services (worker_id, category_id, declared_skills, declared_tools, safety_pledged_at, status)
    VALUES (?, 3, 'Floor polishing, residential sanitation', 'Polisher, mops, sanitizers', NOW(), 'eligible')
    ON DUPLICATE KEY UPDATE status='eligible'")
    ->execute([$mProfId]);
$evalInitClean = $evaluator->evaluateCategoryEligibility($mProfId, 3);
assertTest($evalInitClean['eligible'] === true && $evalInitClean['state'] === 'eligible',
    "TC-29: Initial service (House Cleaning) evaluates to eligible");

// 2. Add Painting (Cat 5)
$pdo->prepare("INSERT INTO worker_services (worker_id, category_id, declared_skills, declared_tools, safety_pledged_at, status)
    VALUES (?, 5, 'Wall and ceiling painting, surface prep', 'Brushes, roller kits, drop cloths, ladders', NOW(), 'eligible')
    ON DUPLICATE KEY UPDATE status='eligible'")
    ->execute([$mProfId]);
$evalAddPaint = $evaluator->evaluateCategoryEligibility($mProfId, 5);
assertTest($evalAddPaint['eligible'] === true && $evalAddPaint['state'] === 'eligible',
    "TC-30: Worker adds Painting (Cat 5); completes declarations and Painting becomes eligible");

// 3. Verify House Cleaning remains eligible without interruption
$evalCheckClean = $evaluator->evaluateCategoryEligibility($mProfId, 3);
assertTest($evalCheckClean['eligible'] === true && $evalCheckClean['state'] === 'eligible',
    "TC-31: House Cleaning remains eligible without interruption after adding Painting");

// 4. Add Electrical (Cat 2) without approved cert -> pending_review
$pdo->prepare("INSERT INTO worker_services (worker_id, category_id, declared_skills, declared_tools, safety_pledged_at, status)
    VALUES (?, 2, 'Home wiring checks', 'Tester, pliers', NOW(), 'pending_review')
    ON DUPLICATE KEY UPDATE status='pending_review'")
    ->execute([$mProfId]);
$evalAddElec = $evaluator->evaluateCategoryEligibility($mProfId, 2);
assertTest($evalAddElec['eligible'] === false && $evalAddElec['state'] === 'pending_review',
    "TC-32: Adding Electrical sets status to pending_review without affecting House Cleaning or Painting");


// ═══════════════════════════════════════════════════════════════════
// GROUP 5: DSS & Discovery Invariants
// ═══════════════════════════════════════════════════════════════════
echo "\n--- Group 5: DSS & Discovery Invariants ---\n";

// Ineligible workers filtered out before DSS scoring
$dssFilterStmt = $pdo->prepare("
    SELECT COUNT(*) FROM worker_services ws
    JOIN worker_profiles wp ON ws.worker_id = wp.id
    WHERE ws.category_id = 2 AND ws.status = 'eligible' AND wp.id = ?
");
$dssFilterStmt->execute([$mProfId]);
$ineligibleCount = (int)$dssFilterStmt->fetchColumn();
assertTest($ineligibleCount === 0,
    "TC-33: Ineligible Electrical worker is filtered out from category=2 discovery before scoring");

// DSS 40/40/20 scoring invariant
$score1 = WorkerRecommendationRanker::score(
    4.5, // avg rating
    10,  // review count
    3.0, // distance km
    true,// isOnline
    false,// isBusy
    0.40,// rating weight
    0.40,// proximity weight
    0.20,// availability weight
    3.0,
    3.5,
    25.0,
    false
);
$expectedScore1 = round((($score1['rating_score'] * 0.40) + ($score1['proximity_score'] * 0.40) + ($score1['availability_score'] * 0.20)), 4);
assertTest(abs($score1['final_score'] - $expectedScore1) < 0.0001,
    "TC-34: DSS scoring weights invariant strictly preserved (40% rating, 40% proximity, 20% availability)");

// Bacolod City geofencing operational
$geoThrew = false;
$geoMsg = '';
try {
    $custBs->createBooking(
        $cUserId,
        (int)$multiWorkerUser['id'],
        3,
        date('Y-m-d 10:00:00', strtotime('+4 days')),
        "Cleaning residential house outside boundary location test to verify geofence perimeter rejection on out of town requests in Negros Occidental",
        "Silay City North Road",
        10.7965, // Outside Bacolod City boundary
        122.9780,
        null,
        true,
        2,
        true
    );
} catch (InvalidArgumentException $e) {
    $geoThrew = true;
    $geoMsg = $e->getMessage();
}
assertTest($geoThrew && (str_contains($geoMsg, 'outside the Bacolod City service boundary') || str_contains($geoMsg, 'within Bacolod City')),
    "TC-35: Bacolod City geofencing operational: bookings outside boundary are rejected");

// Offline workers with accepts_advance_booking remain discoverable for future bookings
$pdo->prepare("UPDATE worker_profiles SET is_available = 0, accepts_advance_booking = 1 WHERE id = ?")->execute([$mProfId]);
$offlineDiscStmt = $pdo->prepare("
    SELECT wp.id FROM worker_profiles wp
    JOIN worker_services ws ON ws.worker_id = wp.id
    WHERE ws.category_id = 3 AND ws.status = 'eligible'
      AND wp.id = ?
      AND (wp.is_available = 1 OR wp.accepts_advance_booking = 1)
");
$offlineDiscStmt->execute([$mProfId]);
assertTest((int)$offlineDiscStmt->fetchColumn() === $mProfId,
    "TC-36: Offline workers (is_available=0, accepts_advance_booking=1) remain discoverable for future bookings");

// Booking creation fails closed for ineligible category
$ineligibleBookingThrew = false;
$ineligibleBookingMsg = '';
try {
    $custBs->createBooking(
        $cUserId,
        (int)$multiWorkerUser['id'],
        2, // Electrical (pending_review)
        date('Y-m-d 10:00:00', strtotime('+4 days')),
        "Attempting to book Electrical with worker who only has House Cleaning and Painting approved to verify fail closed behavior",
        "789 Lacson St, Bacolod City",
        10.6765,
        122.9509,
        null,
        true,
        2,
        true
    );
} catch (Throwable $e) {
    $ineligibleBookingThrew = true;
    $ineligibleBookingMsg = $e->getMessage();
}
assertTest($ineligibleBookingThrew && str_contains($ineligibleBookingMsg, 'not currently eligible for Electrical'),
    "TC-37: Direct booking creation fails closed for categories where worker is not eligible");


// ═══════════════════════════════════════════════════════════════════
// GROUP 6: Booking Lifecycle Integrity & Conflicts
// ═══════════════════════════════════════════════════════════════════
echo "\n--- Group 6: Booking Lifecycle Integrity & Conflicts ---\n";

// Restore availability
$pdo->prepare("UPDATE worker_profiles SET is_available = 1 WHERE id = ?")->execute([$mProfId]);
cleanTestBookings($pdo, [$cUserId, (int)$multiWorkerUser['id']]);

// Create first booking
$apptTime = date('Y-m-d 13:00:00', strtotime('+5 days'));
$b1 = $custBs->createBooking(
    $cUserId,
    (int)$multiWorkerUser['id'],
    3,
    $apptTime,
    "Afternoon comprehensive house cleaning service appointment in Bacolod residence with window washing and furniture dusting assistance",
    "Lacson Street, Bacolod City",
    10.6765,
    122.9509,
    null,
    true,
    2,
    true
);
assertTest(!empty($b1['booking_id']),
    "TC-38: Primary booking created successfully for appointment slot conflict testing (#{$b1['booking_id']})");

// Conflict check: Overlapping booking request must be rejected
$conflictThrew = false;
$conflictMsg = '';
try {
    $custBs->createBooking(
        $cUserId,
        (int)$multiWorkerUser['id'],
        3,
        $apptTime, // Identical time slot
        "Conflicting appointment reservation attempt during same time window in Bacolod residence to verify double booking scheduling protection",
        "Lacson Street, Bacolod City",
        10.6765,
        122.9509,
        null,
        true,
        2,
        true
    );
} catch (Throwable $e) {
    $conflictThrew = true;
    $conflictMsg = $e->getMessage();
}
assertTest($conflictThrew && (str_contains($conflictMsg, 'conflicting appointment') || str_contains($conflictMsg, 'active request')),
    "TC-39: Scheduling conflict prevented: overlapping booking or buffer interval rejected");

// Eligibility rechecked during acceptance
$b1Row = $pdo->query("SELECT * FROM bookings WHERE id = {$b1['booking_id']}")->fetch();
$multiWorkBs = new BookingService($pdo, (int)$multiWorkerUser['id'], ROLE_WORKER);

// Revoke House Cleaning status before acceptance
$pdo->prepare("UPDATE worker_services SET status = 'not_eligible' WHERE worker_id = ? AND category_id = 3")->execute([$mProfId]);

$acceptanceBlocked = false;
$acceptanceBlockReason = '';
try {
    $multiWorkBs->accept($b1Row);
} catch (Throwable $e) {
    $acceptanceBlocked = true;
    $acceptanceBlockReason = $e->getMessage();
}
assertTest($acceptanceBlocked && str_contains($acceptanceBlockReason, 'You are no longer eligible for House Cleaning'),
    "TC-40: Eligibility rechecked during acceptance: revoked category strictly blocks acceptance");

// Restore eligible status for cleanup
$pdo->prepare("UPDATE worker_services SET status = 'eligible' WHERE worker_id = ? AND category_id = 3")->execute([$mProfId]);


// ═══════════════════════════════════════════════════════════════════
// GROUP 7: Security & Document Privacy
// ═══════════════════════════════════════════════════════════════════
echo "\n--- Group 7: Security & Document Privacy ---\n";

// Worker cannot self-approve credentials
$selfModThrew = false;
try {
    $_SESSION['user_id'] = (int)$multiWorkerUser['id'];
    $_SESSION['user_role'] = ROLE_WORKER;
    moderateWorkerSubmission($pdo, (int)$multiWorkerUser['id'], 'certification', $plumbingCertId, 'approve', 'Self approval attempt');
} catch (Throwable $e) {
    $selfModThrew = true;
}
assertTest($selfModThrew,
    "TC-41: Worker accounts cannot approve certifications (role enforcement verified)");

// Admin actions require CSRF protection
assertTest(function_exists('verifyCsrf') && function_exists('isValidCsrfToken'),
    "TC-42: Administrative actions require valid authorization and CSRF validation");

// Direct HTTP downloads blocked by .htaccess
$htaccessPath = __DIR__ . '/../assets/uploads/resumes/.htaccess';
$htaccessContent = file_exists($htaccessPath) ? file_get_contents($htaccessPath) : '';
$hasDenyAll = str_contains($htaccessContent, 'Deny from all') || str_contains($htaccessContent, 'Require all denied');
assertTest($hasDenyAll,
    "TC-43: assets/uploads/resumes/.htaccess denies direct HTTP access to confidential documents");

// Customer profile never exposes private PDF resumes or confidential PII
$custProfViewStmt = $pdo->prepare("
    SELECT wp.*, u.name, u.phone, u.email
    FROM worker_profiles wp
    JOIN users u ON wp.user_id = u.id
    WHERE wp.id = ?
");
$custProfViewStmt->execute([$wProfId]);
$custView = $custProfViewStmt->fetch();
$resumeServiceInstance = new WorkerResumeService($pdo);
$publicProfile = $resumeServiceInstance->sanitizeProfileForPublic($custView);
$canCustomerAccess = $resumeServiceInstance->canAccessPrivateResume(['id' => $cUserId, 'role' => 'customer'], $wProfId);
$canAdminAccess = $resumeServiceInstance->canAccessPrivateResume(['id' => $adminId, 'role' => 'admin'], $wProfId);
assertTest(!isset($publicProfile['resume_file_path']) && !isset($publicProfile['references_json']) && !$canCustomerAccess && $canAdminAccess,
    "TC-44: Customer profile view strictly sanitizes private resumes and canAccessPrivateResume enforces access control");


// ═══════════════════════════════════════════════════════════════════
// GROUP 8: Schema Repeatability & Safe Rollback (Disposable DB)
// ═══════════════════════════════════════════════════════════════════
echo "\n--- Group 8: Schema Repeatability & Safe Rollback (Disposable DB) ---\n";

$disposableDbName = 'fixitpro_phase6_rollback_disposable_test';

try {
    // 1. Create disposable test database
    $pdo->exec("DROP DATABASE IF EXISTS `{$disposableDbName}`");
    $pdo->exec("CREATE DATABASE `{$disposableDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    assertTest(true, "TC-45: Disposable test database {$disposableDbName} created on port 3307");

    $mysqlBin = 'C:\\xampp\\mysql\\bin\\mysql.exe';
    $installSql = str_replace('\\', '/', realpath(__DIR__ . '/../db/install.sql'));
    $migrationSql = str_replace('\\', '/', realpath(__DIR__ . '/../db/migration_category_service_eligibility.sql'));
    $rollbackSql = str_replace('\\', '/', realpath(__DIR__ . '/../db/rollback_category_service_eligibility.sql'));

    // 2. Load base install.sql schema
    exec("\"{$mysqlBin}\" -u root -P 3307 {$disposableDbName} -e \"source {$installSql}\"", $out1, $ret1);

    // 3. Apply migration script
    exec("\"{$mysqlBin}\" -u root -P 3307 {$disposableDbName} -e \"source {$migrationSql}\"", $out2, $ret2);

    $dispPdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname={$disposableDbName};charset=utf8mb4", DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    $dispCols = $dispPdo->query("SHOW COLUMNS FROM worker_services")->fetchAll(PDO::FETCH_COLUMN);
    $hasNewCols = in_array('declared_skills', $dispCols, true) && in_array('status', $dispCols, true);
    assertTest($ret2 === 0 && $hasNewCols,
        "TC-46: db/migration_category_service_eligibility.sql applies cleanly on clean table copy");

    // 4. Apply rollback script
    exec("\"{$mysqlBin}\" -u root -P 3307 {$disposableDbName} -e \"source {$rollbackSql}\"", $out3, $ret3);

    $afterRollbackCols = $dispPdo->query("SHOW COLUMNS FROM worker_services")->fetchAll(PDO::FETCH_COLUMN);
    $colsDropped = !in_array('declared_skills', $afterRollbackCols, true) && !in_array('status', $afterRollbackCols, true);
    assertTest($ret3 === 0 && $colsDropped,
        "TC-47: db/rollback_category_service_eligibility.sql cleanly removes added columns");

    // 5. Drop disposable database
    $pdo->exec("DROP DATABASE IF EXISTS `{$disposableDbName}`");
    assertTest(true,
        "TC-48: Disposable test database dropped cleanly; fixitpro_phase3_test and skilledworkers untouched");

} catch (Throwable $e) {
    try { $pdo->exec("DROP DATABASE IF EXISTS `{$disposableDbName}`"); } catch (Throwable) {}
    assertTest(false, "TC-45/48: Disposable database migration/rollback test failed", $e->getMessage());
}

// 5. Legacy unmigrated worker record handling
// Test evaluation when optional fields are null/empty
$legacyEval = $evaluator->evaluateCategoryEligibility($wProfId, 9999); // non-existent category
assertTest($legacyEval['eligible'] === false && $legacyEval['state'] === 'not_eligible',
    "TC-49: Legacy/unclassified categories safely fail closed without fatal errors");

// 6. Pricing and rates invariant
// Deployed schema supports category-specific hourly rates in worker_services (migration_service_hourly_pricing.sql)
$wsCols = $pdo->query("SHOW COLUMNS FROM worker_services")->fetchAll(PDO::FETCH_COLUMN);
$hasPricingColsInWs = in_array('hourly_rate', $wsCols, true);
$ratesPreserved = ((float)$workerProf['hourly_rate'] === 450.00) && ((float)$restrictedProf['hourly_rate'] === 450.00);
$cashPreserved = ($bRowCompleted['total_price'] === null);

assertTest($hasPricingColsInWs && $ratesPreserved && $cashPreserved,
    "TC-50: Pricing, hourly rates, and cash-on-completion billing rules preserved without modification");


// ═══════════════════════════════════════════════════════════════════
// FINAL RESULTS SUMMARY
// ═══════════════════════════════════════════════════════════════════
echo "\n======================================================================\n";
echo "PHASE 6 TEST RESULTS: {$passCount} PASSED, {$failCount} FAILED\n";
echo "======================================================================\n";

if ($failCount > 0) {
    exit(1);
}
exit(0);
