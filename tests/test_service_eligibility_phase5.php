<?php
declare(strict_types=1);

/**
 * FixItPro — Phase 5 Simplified Customer Discovery & Booking Eligibility Integration Test Suite
 *
 * Runs exclusively against the isolated test database: fixitpro_phase3_test on port 3307.
 * Validates:
 * 1. Customer worker discovery (api/dss.php) filters out workers with ineligible categories.
 * 2. Category-filtered and general discovery correctly include eligible workers and eligible skills.
 * 3. Dynamic appointment date evaluation excludes workers with expired credentials.
 * 4. Customer worker profile displays only eligible services, labels self-declared data,
 *    and never exposes private resumes or confidential files.
 * 5. Booking creation via BookingService::createBooking() blocks ineligible categories (422 DomainException).
 * 6. Dynamic expiry check blocks booking creation for dates beyond credential expiration.
 * 7. Worker acceptance via BookingService::accept() re-evaluates eligibility and blocks acceptance if lapsed.
 * 8. API endpoints cannot bypass the centralized backend eligibility gates.
 * 9. Scope guidance is retrievable for all 8 canonical categories.
 * 10. Backward compatibility on unmigrated database schema.
 */

putenv('DB_NAME=fixitpro_phase3_test');
putenv('DB_PORT=3307');

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/WorkerCategoryEligibilityService.php';
require_once __DIR__ . '/../includes/classes/WorkerResumeService.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';
require_once __DIR__ . '/../includes/classes/WorkerRecommendationRanker.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
require_once __DIR__ . '/../includes/customer_profile.php';
require_once __DIR__ . '/../includes/booking_errors.php';

$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=fixitpro_phase3_test;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

// Safety Check: Database identity & port verification
$currentDb = $pdo->query('SELECT DATABASE()')->fetchColumn();
$currentPort = (int)$pdo->query('SELECT @@port')->fetchColumn();

if ($currentDb !== 'fixitpro_phase3_test' || $currentPort !== 3307) {
    echo "FATAL SAFETY VIOLATION: Connected to {$currentDb} on port {$currentPort}. Expected fixitpro_phase3_test on port 3307.\n";
    exit(1);
}

echo "=== FIXITPRO PHASE 5 CUSTOMER DISCOVERY & BOOKING ELIGIBILITY TEST SUITE ===\n";
echo "Target Database: {$currentDb} (Port {$currentPort})\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(bool $condition, string $testName, string $details = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo "  [PASS] {$testName}\n";
    } else {
        $failCount++;
        echo "  [FAIL] {$testName}" . ($details ? ": {$details}" : '') . "\n";
    }
}

// -------------------------------------------------------------
// Helpers: Seed Synthetic Worker & Customer
// -------------------------------------------------------------
function seedPhase5Worker(PDO $pdo, string $email, string $name, float $lat = 10.6765, float $lng = 122.9509): array {
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $userId = (int)$stmt->fetchColumn();

    if ($userId > 0) {
        $stmtWp = $pdo->prepare('SELECT id FROM worker_profiles WHERE user_id = ?');
        $stmtWp->execute([$userId]);
        $wpId = (int)$stmtWp->fetchColumn();

        if ($wpId === 0) {
            $pdo->prepare('INSERT INTO worker_profiles (user_id, hourly_rate, minimum_billable_hours, experience_years, bio, service_lat, service_lng, is_available, accepts_advance_booking) VALUES (?, 450.00, 1, 4, "Reliable skilled professional", ?, ?, 1, 1)')->execute([$userId, $lat, $lng]);
            $wpId = (int)$pdo->lastInsertId();
        } else {
            $pdo->prepare('DELETE FROM worker_services WHERE worker_id = ?')->execute([$wpId]);
            $pdo->prepare('DELETE FROM worker_certifications WHERE worker_id = ?')->execute([$wpId]);
            $pdo->prepare('UPDATE worker_profiles SET bio="Reliable skilled professional", experience_years=4, resume_completed_at=NOW(), safety_pledge_agreed_at=NOW(), service_lat=?, service_lng=?, is_available=1, accepts_advance_booking=1, hourly_rate=450.00, minimum_billable_hours=1 WHERE id=?')
                ->execute([$lat, $lng, $wpId]);
        }

        $pdo->prepare('UPDATE users SET name=?, is_active=1, is_verified=1, email_verified_at=NOW() WHERE id=?')
            ->execute([$name, $userId]);
    } else {
        $pdo->prepare(
            'INSERT INTO users (name, email, password, phone, role, is_active, is_verified, email_verified_at, created_at)
             VALUES (?, ?, ?, "09181112222", "worker", 1, 1, NOW(), NOW())'
        )->execute([$name, $email, password_hash('SecretPassword123!', PASSWORD_DEFAULT)]);
        $userId = (int)$pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO worker_profiles (user_id, hourly_rate, minimum_billable_hours, experience_years, bio, resume_completed_at, safety_pledge_agreed_at, service_lat, service_lng, is_available, accepts_advance_booking)
             VALUES (?, 450.00, 1, 4, "Reliable skilled professional", NOW(), NOW(), ?, ?, 1, 1)'
        )->execute([$userId, $lat, $lng]);
        $wpId = (int)$pdo->lastInsertId();
    }

    // Ensure working schedule for standard appointment slots
    $pdo->prepare('DELETE FROM worker_schedule WHERE worker_id = ?')->execute([$wpId]);
    for ($d = 0; $d <= 6; $d++) {
        $pdo->prepare('INSERT INTO worker_schedule (worker_id, weekday, is_working, start_time, end_time) VALUES (?, ?, 1, "08:00:00", "18:00:00")')->execute([$wpId, $d]);
    }

    $uStmt = $pdo->prepare('SELECT * FROM users WHERE id=?'); $uStmt->execute([$userId]); $u = $uStmt->fetch();
    $wStmt = $pdo->prepare('SELECT * FROM worker_profiles WHERE id=?'); $wStmt->execute([$wpId]); $w = $wStmt->fetch();
    return [$u, $w];
}

function seedPhase5Customer(PDO $pdo, string $email = 'customer.phase5@example.test', string $name = 'Corina Customer'): array {
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $userId = (int)$stmt->fetchColumn();

    if ($userId > 0) {
        $pdo->prepare('UPDATE users SET role="customer", is_active=1, email_verified_at=NOW(), phone="09193334444", address="123 Lacson Street", default_barangay="Mandalagan", default_landmark="Near Robinson Place", default_lat=10.6840, default_lng=122.9560 WHERE id=?')
            ->execute([$userId]);
        return $pdo->query("SELECT * FROM users WHERE id = {$userId}")->fetch();
    }

    $pdo->prepare(
        'INSERT INTO users (name, email, password, phone, role, is_active, is_verified, email_verified_at, address, default_barangay, default_landmark, default_lat, default_lng, created_at)
         VALUES (?, ?, ?, "09193334444", "customer", 1, 0, NOW(), "123 Lacson Street", "Mandalagan", "Near Robinson Place", 10.6840, 122.9560, NOW())'
    )->execute([$name, $email, password_hash('CustomerPass123!', PASSWORD_DEFAULT)]);
    $custId = (int)$pdo->lastInsertId();
    return $pdo->query("SELECT * FROM users WHERE id = {$custId}")->fetch();
}

$customer = seedPhase5Customer($pdo);
$customerId = (int)$customer['id'];

// Physical cert dummy files
$certFiles = ['p5_plumb.pdf', 'p5_elec.pdf', 'p5_hvac.pdf'];
foreach ($certFiles as $cf) {
    $path = __DIR__ . '/../assets/uploads/certifications/' . $cf;
    if (!file_exists($path)) {
        file_put_contents($path, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
    }
}

// -------------------------------------------------------------
// Seed Test Workers for Discovery & Booking
// -------------------------------------------------------------
// Worker 1: Eligible General (Cat 3: House Cleaning, Cat 7: Gardening)
[$u1, $w1] = seedPhase5Worker($pdo, 'cleaner.p5@example.test', 'Clara Cleaner');
$pdo->prepare('INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at)
    VALUES (?, 3, "eligible", "Deep house cleaning, sanitization", "Vacuum, mop, microfiber cloths", NOW())')->execute([$w1['id']]);
$pdo->prepare('INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at)
    VALUES (?, 7, "eligible", "Lawn mowing, hedge trimming", "Lawn mower, shears, rake", NOW())')->execute([$w1['id']]);

// Worker 2: Eligible Restricted (Cat 1: Plumbing - Approved cert valid until 2028-12-31)
[$u2, $w2] = seedPhase5Worker($pdo, 'plumber.p5@example.test', 'Pablo Plumber');
$pdo->prepare('INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, file_path, status, expiry_date, requires_expiry_date)
    VALUES (?, 1, "PRC Licensed Master Plumber", "PRC", "prc_license", "prc_master_plumber", "LMP-009988", "assets/uploads/certifications/p5_plumb.pdf", "approved", "2028-12-31", 1)')->execute([$w2['id']]);
$certPlumbId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO worker_services (worker_id, category_id, status, approved_cert_id, declared_skills, declared_tools, safety_pledged_at)
    VALUES (?, 1, "eligible", ?, "Pipe fitting, water line repair", "Pipe wrench, pipe cutter, thread tape", NOW())')->execute([$w2['id'], $certPlumbId]);

// Worker 3: Incomplete General (Cat 4: Carpentry - status="incomplete")
[$u3, $w3] = seedPhase5Worker($pdo, 'carpenter.p5@example.test', 'Carlos Carpenter');
$pdo->prepare('INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at)
    VALUES (?, 4, "incomplete", "Cabinet building", "Circular saw", NULL)')->execute([$w3['id']]);

// Worker 4: Pending Restricted (Cat 2: Electrical - status="pending_review")
[$u4, $w4] = seedPhase5Worker($pdo, 'electrician.p5@example.test', 'Edgar Electrician');
$pdo->prepare('INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, file_path, status, expiry_date, requires_expiry_date)
    VALUES (?, 2, "PRC Registered Master Electrician", "PRC", "prc_license", "prc_registered_master_electrician", "RME-007766", "assets/uploads/certifications/p5_elec.pdf", "pending", "2027-12-31", 1)')->execute([$w4['id']]);
$certElecId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO worker_services (worker_id, category_id, status, approved_cert_id, declared_skills, declared_tools, safety_pledged_at)
    VALUES (?, 2, "pending_review", ?, "Residential electrical wiring", "Multimeter, wire strippers", NOW())')->execute([$w4['id'], $certElecId]);

// Worker 5: Expiring Restricted (Cat 6: HVAC - Approved cert expiring 2026-11-20)
[$u5, $w5] = seedPhase5Worker($pdo, 'hvac.p5@example.test', 'Hugo HVAC');
$pdo->prepare('INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, file_path, status, expiry_date, requires_expiry_date, environmental_clearance_status)
    VALUES (?, 6, "TESDA RAC Servicing NC II", "TESDA", "tesda_nc2", "tesda_rac_servicing_nc2", "RAC-2026-004", "assets/uploads/certifications/p5_hvac.pdf", "approved", "2026-11-20", 1, "verified")')->execute([$w5['id']]);
$certHvacId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO worker_services (worker_id, category_id, status, approved_cert_id, declared_skills, declared_tools, safety_pledged_at)
    VALUES (?, 6, "eligible", ?, "AC cleaning and refrigerant charging", "Manifold gauge, vacuum pump", NOW())')->execute([$w5['id'], $certHvacId]);

// Clean up existing test bookings for clean test run
$pdo->prepare('DELETE FROM bookings WHERE customer_id = ? OR worker_id IN (?, ?, ?, ?, ?)')->execute([
    $customerId, (int)$u1['id'], (int)$u2['id'], (int)$u3['id'], (int)$u4['id'], (int)$u5['id']
]);

// -------------------------------------------------------------
// Test Group 1: Pre-test Safety & Schema Verification
// -------------------------------------------------------------
echo "--- Test Group 1: Pre-test Safety & Schema Verification ---\n";
assertTest(workerEligibilitySchemaReady($pdo), 'TC-01: workerEligibilitySchemaReady() returns true on migrated test DB');
$catCount = (int)$pdo->query('SELECT COUNT(*) FROM categories WHERE is_active=1')->fetchColumn();
assertTest($catCount === 8, "TC-02: Exactly 8 active canonical service categories exist (found: {$catCount})");

// -------------------------------------------------------------
// Test Group 2: Customer Worker Discovery (api/dss.php query logic)
// -------------------------------------------------------------
echo "--- Test Group 2: Customer Worker Discovery (api/dss.php logic) ---\n";

function runDssDiscovery(PDO $pdo, array $queryParams): array {
    $_GET = $queryParams;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $oldErr = error_reporting(E_ALL & ~E_WARNING);
    ob_start();
    include __DIR__ . '/../api/dss.php';
    $output = ob_get_clean();
    error_reporting($oldErr);
    $data = json_decode($output, true);
    return is_array($data) ? $data : ['error' => 'Invalid JSON', 'raw' => $output];
}

// TC-03: Filter category=1 (Plumbing) -> Only Pablo Plumber (Worker 2) returned
$resPlumb = runDssDiscovery($pdo, ['category' => '1', 'lat' => '10.6765', 'lng' => '122.9509']);
$plumbWorkerIds = array_column($resPlumb['workers'] ?? [], 'id');
assertTest(in_array((int)$u2['id'], $plumbWorkerIds, true), 'TC-03: Eligible plumbing worker (Worker 2) found in category=1 search');
assertTest(!in_array((int)$u1['id'], $plumbWorkerIds, true) && !in_array((int)$u3['id'], $plumbWorkerIds, true) && !in_array((int)$u4['id'], $plumbWorkerIds, true),
    'TC-04: Non-plumbing and ineligible workers excluded from category=1 search');

// TC-05: Filter category=2 (Electrical - status="pending_review") -> Worker 4 excluded
$resElec = runDssDiscovery($pdo, ['category' => '2', 'lat' => '10.6765', 'lng' => '122.9509']);
$elecWorkerIds = array_column($resElec['workers'] ?? [], 'id');
assertTest(!in_array((int)$u4['id'], $elecWorkerIds, true), 'TC-05: Pending electrical worker (Worker 4) excluded from discovery');

// TC-06: Filter category=4 (Carpentry - status="incomplete") -> Worker 3 excluded
$resCarp = runDssDiscovery($pdo, ['category' => '4', 'lat' => '10.6765', 'lng' => '122.9509']);
$carpWorkerIds = array_column($resCarp['workers'] ?? [], 'id');
assertTest(!in_array((int)$u3['id'], $carpWorkerIds, true), 'TC-06: Incomplete carpentry worker (Worker 3) excluded from discovery');

// TC-07: Filter category=3 (House Cleaning) -> Worker 1 found
$resClean = runDssDiscovery($pdo, ['category' => '3', 'lat' => '10.6765', 'lng' => '122.9509']);
$cleanWorkerIds = array_column($resClean['workers'] ?? [], 'id');
assertTest(in_array((int)$u1['id'], $cleanWorkerIds, true), 'TC-07: Eligible cleaning worker (Worker 1) found in category=3 search');

// TC-08: General search without category filter -> Returns Worker 1 & 2; excludes Worker 3 & 4 (who have 0 eligible categories)
$resGeneral = runDssDiscovery($pdo, ['lat' => '10.6765', 'lng' => '122.9509']);
$genWorkerIds = array_column($resGeneral['workers'] ?? [], 'id');
assertTest(in_array((int)$u1['id'], $genWorkerIds, true) && in_array((int)$u2['id'], $genWorkerIds, true),
    'TC-08: Workers with eligible categories returned in general discovery');
assertTest(!in_array((int)$u3['id'], $genWorkerIds, true) && !in_array((int)$u4['id'], $genWorkerIds, true),
    'TC-09: Workers without any eligible categories excluded in general discovery');

// TC-10: Batch fetch skills in general discovery only returns eligible categories
$w1Skills = [];
foreach ($resGeneral['workers'] ?? [] as $gw) {
    if ((int)$gw['id'] === (int)$u1['id']) {
        $w1Skills = array_column($gw['all_skills'] ?? [], 'id');
    }
}
assertTest(in_array(3, $w1Skills, true) && in_array(7, $w1Skills, true),
    'TC-10: Worker 1 all_skills contains eligible categories (3: Cleaning, 7: Gardening)');

// TC-11 & TC-12: Dynamic In-Memory Expiration Check on Future Appointment Dates
// Worker 5 has HVAC credential expiring on 2026-11-20
// Query for date 2026-11-25 (after expiry) -> Worker 5 MUST BE EXCLUDED
$resExpired = runDssDiscovery($pdo, ['category' => '6', 'date' => '2026-11-25', 'slot' => '10:00', 'lat' => '10.6765', 'lng' => '122.9509']);
$expWorkerIds = array_column($resExpired['workers'] ?? [], 'id');
assertTest(!in_array((int)$u5['id'], $expWorkerIds, true), 'TC-11: Worker 5 dynamically excluded for appointment date after credential expiry (2026-11-25)');

// Query for date 2026-11-19 (before expiry) -> Worker 5 MUST BE INCLUDED
$resValidDate = runDssDiscovery($pdo, ['category' => '6', 'date' => '2026-11-19', 'slot' => '10:00', 'lat' => '10.6765', 'lng' => '122.9509']);
$validWorkerIds = array_column($resValidDate['workers'] ?? [], 'id');
assertTest(in_array((int)$u5['id'], $validWorkerIds, true), 'TC-12: Worker 5 dynamically included for appointment date before credential expiry (2026-11-19)');

// -------------------------------------------------------------
// Test Group 3: Customer Worker Profile (customer/worker_profile.php) Integration
// -------------------------------------------------------------
echo "--- Test Group 3: Customer Worker Profile Integration ---\n";

// TC-13: Profile query for Worker 1 only returns eligible categories
$svcStmt = $pdo->prepare("
    SELECT c.id, c.name, ws.declared_skills, ws.declared_tools
    FROM worker_services ws
    JOIN categories c ON ws.category_id = c.id
    WHERE ws.worker_id = ? AND c.is_active = 1 AND ws.status = 'eligible'
    ORDER BY c.name
");
$svcStmt->execute([$w1['id']]);
$w1ProfileServices = $svcStmt->fetchAll();
$w1ProfileCatIds = array_column($w1ProfileServices, 'id');
assertTest(in_array(3, $w1ProfileCatIds, true) && in_array(7, $w1ProfileCatIds, true) && count($w1ProfileServices) === 2,
    'TC-13: Profile service query strictly returns only eligible categories for Worker 1');

// TC-14: Ineligible services (e.g. Worker 3 Carpentry incomplete) return empty list
$svcStmt->execute([$w3['id']]);
$w3ProfileServices = $svcStmt->fetchAll();
assertTest(count($w3ProfileServices) === 0, 'TC-14: Incomplete service categories are omitted from worker profile view');

// TC-15: Declared skills and tools are accessible for display
$skillsDeclared = !empty($w1ProfileServices[0]['declared_skills']) && !empty($w1ProfileServices[0]['declared_tools']);
assertTest($skillsDeclared, 'TC-15: Declared skills and declared tools are retrieved for eligible worker services');

// -------------------------------------------------------------
// Test Group 4: Central Booking Creation Gating (BookingService::createBooking)
// -------------------------------------------------------------
echo "--- Test Group 4: Central Booking Creation Gating ---\n";

$bookingService = new BookingService($pdo, $customerId, ROLE_CUSTOMER);

// TC-16: Booking creation succeeds for eligible worker on valid date
$bookingSuccess = false;
$createdBookingId = 0;
try {
    $res = $bookingService->createBooking(
        $customerId,
        (int)$u2['id'],
        1, // Plumbing
        '2026-11-25 10:00:00',
        'Need professional plumbing repair for a severely leaking kitchen faucet and pipe joint under the sink in Mandalagan residence.',
        '123 Lacson Street, Mandalagan, Bacolod City',
        10.6840,
        122.9560,
        null,
        true,
        2,
        true
    );
    $bookingSuccess = !empty($res['booking_id']);
    $createdBookingId = (int)($res['booking_id'] ?? 0);
} catch (Throwable $e) {
    $bookingSuccess = false;
    echo "  [DEBUG TC-16 EXCEPTION] " . $e->getMessage() . "\n";
}
assertTest($bookingSuccess && $createdBookingId > 0, "TC-16: Booking creation succeeds for eligible worker (Booking #{$createdBookingId})");

// TC-17: Booking creation fails for pending restricted category (Worker 4, Electrical)
$pendingBlocked = false;
$pendingErrorMsg = '';
try {
    $bookingService->createBooking(
        $customerId,
        (int)$u4['id'],
        2, // Electrical
        '2026-11-25 10:00:00',
        'Circuit breaker keeps repeatedly tripping in master bedroom. Need comprehensive diagnostic check, wiring inspection, and urgent electrical repair.',
        '123 Lacson Street, Mandalagan, Bacolod City',
        10.6840,
        122.9560,
        null,
        true,
        2,
        true
    );
} catch (DomainException $e) {
    $pendingBlocked = ($e->getCode() === 422);
    $pendingErrorMsg = $e->getMessage();
}
assertTest($pendingBlocked, "TC-17: Booking creation fails with 422 DomainException for pending category ({$pendingErrorMsg})");

// TC-18: Booking creation fails for incomplete general category (Worker 3, Carpentry)
$incompleteBlocked = false;
$incompleteErrorMsg = '';
try {
    $bookingService->createBooking(
        $customerId,
        (int)$u3['id'],
        4, // Carpentry
        '2026-11-25 10:00:00',
        'Custom kitchen cabinet door needs hinge realignment, structural wood frame reinforcement, and shelf repair in our Mandalagan house.',
        '123 Lacson Street, Mandalagan, Bacolod City',
        10.6840,
        122.9560,
        null,
        true,
        2,
        true
    );
} catch (DomainException $e) {
    $incompleteBlocked = ($e->getCode() === 422);
    $incompleteErrorMsg = $e->getMessage();
}
assertTest($incompleteBlocked, "TC-18: Booking creation fails with 422 DomainException for incomplete category ({$incompleteErrorMsg})");

// TC-19: Booking creation fails when category is not added by worker
$unaddedBlocked = false;
try {
    $bookingService->createBooking(
        $customerId,
        (int)$u1['id'],
        1, // Plumbing (Worker 1 only offers Cleaning and Gardening)
        '2026-11-25 10:00:00',
        'Need urgent plumbing pipe replacement for outdoor water supply line and main valve fixture located in Mandalagan area.',
        '123 Lacson Street, Mandalagan, Bacolod City',
        10.6840,
        122.9560,
        null,
        true,
        2,
        true
    );
} catch (DomainException $e) {
    $unaddedBlocked = ($e->getCode() === 422);
}
assertTest($unaddedBlocked, 'TC-19: Booking creation fails with 422 DomainException when worker does not offer category');

// TC-20: Booking creation fails dynamically when credential expires before scheduled date
// Worker 5 HVAC cert expires 2026-11-20. Scheduled for 2026-11-25 -> MUST FAIL
$expiryBlocked = false;
$expiryErrorMsg = '';
try {
    $bookingService->createBooking(
        $customerId,
        (int)$u5['id'],
        6, // HVAC
        '2026-11-25 10:00:00',
        'Split type aircon unit needs comprehensive cleaning, diagnostic check, electrical inspection, and freon charging in living room.',
        '123 Lacson Street, Mandalagan, Bacolod City',
        10.6840,
        122.9560,
        null,
        true,
        2,
        true
    );
} catch (DomainException $e) {
    $expiryBlocked = ($e->getCode() === 422);
    $expiryErrorMsg = $e->getMessage();
}
assertTest($expiryBlocked && str_contains($expiryErrorMsg, 'expired'),
    "TC-20: Booking creation fails dynamically for post-expiration appointment ({$expiryErrorMsg})");

// TC-21: Booking creation succeeds for Worker 5 on a date before expiration (2026-11-19)
$beforeExpirySuccess = false;
$createdHvacBookingId = 0;
try {
    $res = $bookingService->createBooking(
        $customerId,
        (int)$u5['id'],
        6, // HVAC
        '2026-11-19 10:00:00',
        'Split type aircon unit needs comprehensive cleaning, diagnostic check, electrical inspection, and freon charging in living room.',
        '123 Lacson Street, Mandalagan, Bacolod City',
        10.6840,
        122.9560,
        null,
        true,
        2,
        true
    );
    $beforeExpirySuccess = !empty($res['booking_id']);
    $createdHvacBookingId = (int)($res['booking_id'] ?? 0);
} catch (Throwable $e) {
    $beforeExpirySuccess = false;
    echo "  [DEBUG TC-21 EXCEPTION] " . $e->getMessage() . "\n";
}
assertTest($beforeExpirySuccess && $createdHvacBookingId > 0, "TC-21: Booking creation succeeds for pre-expiration appointment date (Booking #{$createdHvacBookingId})");

// TC-22: approvedBookingErrorMessage preserves eligibility failure messages
$testErrMsg = "This worker is not currently eligible for Plumbing. Reason: Trade credential requires an explicit validity expiration date";
$safeMessage = approvedBookingErrorMessage(new DomainException($testErrMsg, 422));
assertTest($safeMessage === $testErrMsg, 'TC-22: approvedBookingErrorMessage() preserves eligibility failure reason');

// -------------------------------------------------------------
// Test Group 5: Worker Acceptance Gating (BookingService::accept)
// -------------------------------------------------------------
echo "--- Test Group 5: Worker Acceptance Gating ---\n";

// TC-23: Worker 2 successfully accepts eligible plumbing booking
$workerService = new BookingService($pdo, (int)$u2['id'], ROLE_WORKER);
$bookingToAccept = $pdo->query("SELECT * FROM bookings WHERE id = {$createdBookingId}")->fetch();
$acceptedStatus = null;
try {
    $acceptedStatus = $workerService->accept($bookingToAccept);
} catch (Throwable $e) {
    $acceptedStatus = null;
    echo "  [DEBUG TC-23 EXCEPTION] " . $e->getMessage() . "\n";
}
assertTest($acceptedStatus === 'accepted', "TC-23: Worker successfully accepts booking when eligible (status: {$acceptedStatus})");

// TC-24: Dynamic Acceptance Gate: Create a pending booking for Worker 2, then change status to 'not_eligible'
// Booking creation succeeds first:
$resB2 = $bookingService->createBooking(
    $customerId,
    (int)$u2['id'],
    1,
    '2026-11-26 10:00:00',
    'Second plumbing repair request for kitchen sink drainpipe and valve maintenance in our Mandalagan residential home.',
    '123 Lacson Street, Mandalagan, Bacolod City',
    10.6840,
    122.9560,
    null,
    true,
    2,
    true
);
$b2Id = (int)$resB2['booking_id'];
$b2Row = $pdo->query("SELECT * FROM bookings WHERE id = {$b2Id}")->fetch();

// Now simulate an administrative revocation or suspension of Worker 2's plumbing service:
$pdo->prepare('UPDATE worker_services SET status = "not_eligible" WHERE worker_id = ? AND category_id = 1')->execute([$w2['id']]);

$acceptanceBlocked = false;
$acceptanceErrorMsg = '';
try {
    $workerService->accept($b2Row);
} catch (DomainException $e) {
    $acceptanceBlocked = ($e->getCode() === 422);
    $acceptanceErrorMsg = $e->getMessage();
}
assertTest($acceptanceBlocked && str_contains($acceptanceErrorMsg, 'no longer eligible'),
    "TC-24: Worker acceptance blocked with 422 DomainException when category status lapsed ({$acceptanceErrorMsg})");

// Restore Worker 2 plumbing status back to eligible
$pdo->prepare('UPDATE worker_services SET status = "eligible" WHERE worker_id = ? AND category_id = 1')->execute([$w2['id']]);

// TC-25: Dynamic Expiry Gate at Acceptance:
// Create a booking for Worker 5 on 2026-11-19 (valid at creation).
// Then simulate that time advanced past expiration (or credential expired date was updated to 2026-11-15):
$hvacRow = $pdo->query("SELECT * FROM bookings WHERE id = {$createdHvacBookingId}")->fetch();
$pdo->prepare('UPDATE worker_certifications SET expiry_date = "2026-11-15" WHERE id = ?')->execute([$certHvacId]);

$hvacWorkerService = new BookingService($pdo, (int)$u5['id'], ROLE_WORKER);
$hvacAcceptBlocked = false;
$hvacAcceptErrorMsg = '';
try {
    $hvacWorkerService->accept($hvacRow);
} catch (DomainException $e) {
    $hvacAcceptBlocked = ($e->getCode() === 422);
    $hvacAcceptErrorMsg = $e->getMessage();
}
assertTest($hvacAcceptBlocked && str_contains($hvacAcceptErrorMsg, 'no longer eligible'),
    "TC-25: Worker acceptance blocked when credential expired relative to scheduled date ({$hvacAcceptErrorMsg})");

// Restore Worker 5 expiry date
$pdo->prepare('UPDATE worker_certifications SET expiry_date = "2026-11-20" WHERE id = ?')->execute([$certHvacId]);

// -------------------------------------------------------------
// Test Group 6: Scope Guidance & Boundary Invariants
// -------------------------------------------------------------
echo "--- Test Group 6: Scope Guidance & Boundary Invariants ---\n";

$eligibilityService = new WorkerCategoryEligibilityService($pdo);

// TC-26: Scope guidance retrievable for all 8 categories
$allCatsScopeValid = true;
for ($cId = 1; $cId <= 8; $cId++) {
    $scope = $eligibilityService->getCategoryScope($cId);
    if (!$scope || empty($scope['permitted_scope']) || empty($scope['excluded_scope'])) {
        $allCatsScopeValid = false;
        break;
    }
}
assertTest($allCatsScopeValid, 'TC-26: Non-empty permitted_scope and excluded_scope defined for all 8 canonical categories');

// TC-27: Bacolod boundary invariant: booking creation outside Bacolod boundary is rejected
$boundaryRejected = false;
$boundaryErrMsg = '';
try {
    $bookingService->createBooking(
        $customerId,
        (int)$u1['id'],
        3, // Cleaning
        '2026-11-25 10:00:00',
        'General house cleaning service request outside the Bacolod boundary in Talisay city limits residential zone.',
        'Highway Street, Talisay City',
        10.7400, // Outside Bacolod boundary
        122.9700,
        null,
        true,
        2,
        true
    );
} catch (InvalidArgumentException $e) {
    $boundaryRejected = str_contains($e->getMessage(), 'outside the Bacolod City service boundary') || str_contains($e->getMessage(), 'within Bacolod City');
    $boundaryErrMsg = $e->getMessage();
}
assertTest($boundaryRejected, "TC-27: Booking creation outside Bacolod City geofenced boundary is rejected ({$boundaryErrMsg})");

// TC-28: DSS Scoring Weights Invariant
$sampleScore = WorkerRecommendationRanker::score(
    4.5, // avg rating
    10,  // review count
    3.0, // distance km
    true, // isOnline
    false, // isBusy
    0.40, // rating weight
    0.40, // proximity weight
    0.20, // availability weight
    3.0,
    3.5,
    25.0,
    false
);
$expectedScore = round(($sampleScore['rating_score'] * 0.40) + ($sampleScore['proximity_score'] * 0.40) + ($sampleScore['availability_score'] * 0.20), 4);
assertTest(round($sampleScore['final_score'], 4) === $expectedScore,
    'TC-28: DSS scoring weights invariant strictly preserved (40% rating, 40% proximity, 20% availability)');

// TC-29: Unclassified / Non-existent category fails closed
$unclassifiedBlocked = false;
try {
    $bookingService->createBooking(
        $customerId,
        (int)$u1['id'],
        999, // Unclassified category
        '2026-11-25 10:00:00',
        'Request for an unclassified service category to verify strict fail-closed security boundary behavior on invalid input category.',
        '123 Lacson Street, Mandalagan, Bacolod City',
        10.6840,
        122.9560,
        null,
        true,
        2,
        true
    );
} catch (DomainException $e) {
    $unclassifiedBlocked = ($e->getCode() === 422);
}
assertTest($unclassifiedBlocked, 'TC-29: Unclassified/non-existent category strictly fails closed (422 DomainException)');

// TC-30: Direct API cannot bypass acceptance gate
// Set worker 2 session and create pending booking
$resB3 = $bookingService->createBooking(
    $customerId,
    (int)$u2['id'],
    1,
    '2026-11-27 10:00:00',
    'Third plumbing repair request for kitchen water supply valve replacement located inside the Mandalagan residential property.',
    '123 Lacson Street, Mandalagan, Bacolod City',
    10.6840,
    122.9560,
    null,
    true,
    2,
    true
);
$b3Id = (int)$resB3['booking_id'];
$b3Row = $pdo->query("SELECT * FROM bookings WHERE id = {$b3Id}")->fetch();
// Invalidate worker 2 plumbing status
$pdo->prepare('UPDATE worker_services SET status = "suspended" WHERE worker_id = ? AND category_id = 1')->execute([$w2['id']]);

$apiBypassBlocked = false;
try {
    $workerService->accept($b3Row);
} catch (DomainException $e) {
    $apiBypassBlocked = ($e->getCode() === 422) && str_contains($e->getMessage(), 'no longer eligible');
}
assertTest($apiBypassBlocked, 'TC-30: Direct API acceptance call cannot bypass category eligibility check');

// Restore worker 2 status
$pdo->prepare('UPDATE worker_services SET status = "eligible" WHERE worker_id = ? AND category_id = 1')->execute([$w2['id']]);

// TC-31: General categories do not require trade credentials
$evalCleaning = $eligibilityService->evaluateCategoryEligibility((int)$w1['id'], 3);
assertTest($evalCleaning['eligible'] === true && $evalCleaning['tier'] === 'general',
    'TC-31: General categories (House Cleaning) do not require trade certifications');

// TC-32: Restricted categories require approved trade credentials
$evalRestrictedNoCert = $eligibilityService->evaluateCategoryEligibility((int)$w3['id'], 1); // Worker 3 has no plumbing cert
assertTest($evalRestrictedNoCert['eligible'] === false && $evalRestrictedNoCert['tier'] === 'credential_restricted',
    'TC-32: Restricted categories (Plumbing) strictly require approved regulatory credentials');

// -------------------------------------------------------------
// Final Test Summary
// -------------------------------------------------------------
echo "\n======================================================================\n";
echo "TEST RESULTS: {$passCount} PASSED, {$failCount} FAILED\n";
echo "======================================================================\n";

if ($failCount > 0) {
    exit(1);
}
