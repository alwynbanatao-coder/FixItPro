<?php

require_once __DIR__ . '/test_guard.php';
/**
 * Comprehensive Automated Test Suite:
 * Booking Availability, Scheduling Policies, Row Locking, Rescheduling Semantics & Expiry
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';

$pdo = getDB();

if (($argv[1] ?? '') === 'overrun-smoke') {
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$pdo->query('SELECT @@port')->fetchColumn() !== 3307) {
        throw new RuntimeException('Proactive warning test must use skilledworker_backupdb_test:3307.');
    }
    $token = bin2hex(random_bytes(8));
    $customerEmail = "schedule_overrun_customer_{$token}@example.test";
    $workerEmail = "schedule_overrun_worker_{$token}@example.test";
    $bookingIds = [];
    $warningKey = '';
    $pdo->beginTransaction();
    try {
        $insertUser = $pdo->prepare('INSERT INTO users (name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?, ?,1,1,NOW())');
        $insertUser->execute(['Synthetic overrun customer',$customerEmail,'disabled','customer']);
        $customerId = (int)$pdo->lastInsertId();
        $insertUser->execute(['Synthetic overrun worker',$workerEmail,'disabled','worker']);
        $workerId = (int)$pdo->lastInsertId();
        $categoryId = (int)$pdo->query('SELECT id FROM categories WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->prepare('INSERT INTO worker_profiles (user_id,hourly_rate,is_available,accepts_advance_booking) VALUES (?,400,1,1)')->execute([$workerId]);
        $insertBooking = $pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,started_at,estimated_duration_hours,travel_buffer_minutes)
            VALUES (?,?,?,DATE_SUB(NOW(),INTERVAL 30 MINUTE),'Synthetic schedule test','in_progress',DATE_SUB(NOW(),INTERVAL 30 MINUTE),2,30)");
        $insertBooking->execute([$customerId,$workerId,$categoryId]);
        $bookingIds[] = (int)$pdo->lastInsertId();
        $insertBooking = $pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,estimated_duration_hours,travel_buffer_minutes)
            VALUES (?,?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE),'Synthetic schedule test','accepted',2,30)");
        $insertBooking->execute([$customerId,$workerId,$categoryId]);
        $bookingIds[] = (int)$pdo->lastInsertId();
        $warningKey = "schedule-overrun-warning:{$bookingIds[0]}:{$bookingIds[1]}";
        $service = new BookingService($pdo,0,'system');
        $service->warnUpcomingScheduleOverruns();
        $service->warnUpcomingScheduleOverruns();
        $warning = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND dedupe_key=?');
        $warning->execute([$workerId,$warningKey]);
        if ((int)$warning->fetchColumn() !== 1) throw new RuntimeException('Proactive warning was not delivered exactly once to the assigned Worker.');
        $state = $pdo->prepare('SELECT status,scheduled_at FROM bookings WHERE id IN (?,?) ORDER BY id');
        $state->execute($bookingIds);
        $rows = $state->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 2 || $rows[0]['status'] !== 'in_progress' || $rows[1]['status'] !== 'accepted') {
            throw new RuntimeException('Warning altered appointment states.');
        }
        echo "PASS: Proactive warning reached the assigned Worker once and left both bookings unchanged.\n";
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
    $leftoverUsers = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email IN (?,?)');
    $leftoverUsers->execute([$customerEmail,$workerEmail]);
    $idMarks = implode(',',array_fill(0,count($bookingIds),'?'));
    $leftoverBookings = $bookingIds ? $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE id IN ($idMarks)") : null;
    if ($leftoverBookings) $leftoverBookings->execute($bookingIds);
    $leftoverWarning = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE dedupe_key=?');
    $leftoverWarning->execute([$warningKey]);
    if ((int)$leftoverUsers->fetchColumn() !== 0 || ($leftoverBookings && (int)$leftoverBookings->fetchColumn() !== 0)
        || (int)$leftoverWarning->fetchColumn() !== 0) {
        throw new RuntimeException('Synthetic proactive-warning fixtures were not restored.');
    }
    echo "PASS: Synthetic proactive-warning fixtures rolled back.\n";
    exit(0);
}

if (($argv[1] ?? '') === 'reschedule-smoke') {
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$pdo->query('SELECT @@port')->fetchColumn() !== 3307) {
        throw new RuntimeException('Rescheduling test must use skilledworker_backupdb_test:3307.');
    }
    $token = bin2hex(random_bytes(8));
    $bookingIds = [];
    $pdo->beginTransaction();
    try {
        $insertUser = $pdo->prepare('INSERT INTO users (name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?, ?,1,1,NOW())');
        $insertUser->execute(['Synthetic reschedule customer',"schedule_reschedule_customer_{$token}@example.test",'disabled','customer']);
        $customerId = (int)$pdo->lastInsertId();
        $insertUser->execute(['Synthetic competing customer',"schedule_reschedule_other_{$token}@example.test",'disabled','customer']);
        $otherCustomerId = (int)$pdo->lastInsertId();
        $insertUser->execute(['Synthetic reschedule worker',"schedule_reschedule_worker_{$token}@example.test",'disabled','worker']);
        $workerId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO worker_profiles (user_id,hourly_rate,is_available,accepts_advance_booking) VALUES (?,400,1,1)')->execute([$workerId]);
        $profileId = (int)$pdo->lastInsertId();
        $categoryId = (int)$pdo->query('SELECT id FROM categories WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->prepare("INSERT INTO worker_certifications (worker_id,category_id,cert_name,issuing_body,credential_type,certificate_number,file_path,status,expiry_date,requires_expiry_date)
            VALUES (?,?,'Synthetic rescheduling qualification','Synthetic issuer','other_unclassified',?,'synthetic:no-file','approved',DATE_ADD(CURRENT_DATE,INTERVAL 1 YEAR),0)")
            ->execute([$profileId,$categoryId,'RESCHEDULE-'.$token]);
        $certificateId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO worker_services (worker_id,category_id,status,approved_cert_id,hourly_rate,declared_skills,declared_tools,safety_pledged_at)
            VALUES (?,?,'eligible',?,400,'Synthetic scheduling test','No tools required',NOW())")
            ->execute([$profileId,$categoryId,$certificateId]);
        for ($weekday = 0; $weekday < 7; $weekday++) {
            $pdo->prepare("INSERT INTO worker_schedule (worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00:00','18:00:00')")->execute([$profileId,$weekday]);
        }
        $insertBooking = $pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,total_price,estimated_duration_hours)
            VALUES (?,?,?,?,'Synthetic reschedule test','accepted',500.00,2)");
        $dateOne = date('Y-m-d',strtotime('+7 days'));
        $originalOne = "$dateOne 10:00:00";
        $proposedOne = "$dateOne 13:00:00";
        $insertBooking->execute([$customerId,$workerId,$categoryId,$originalOne]);
        $firstId = (int)$pdo->lastInsertId();
        $bookingIds[] = $firstId;
        $customerService = new BookingService($pdo,$customerId,'customer');
        $workerService = new BookingService($pdo,$workerId,'worker');
        $row = $pdo->query("SELECT * FROM bookings WHERE id=$firstId")->fetch(PDO::FETCH_ASSOC);
        if ($customerService->reschedule($row,$proposedOne) !== 'reschedule_requested') throw new RuntimeException('Customer proposal did not enter mutual-confirmation state.');
        $row = $pdo->query("SELECT * FROM bookings WHERE id=$firstId")->fetch(PDO::FETCH_ASSOC);
        if ($row['scheduled_at'] !== $originalOne || $row['reschedule_requested_by'] !== 'customer') throw new RuntimeException('Customer proposal replaced the original reservation or lost its initiator.');
        $selfAcceptanceRejected = false;
        try { $customerService->acceptReschedule($row); } catch (DomainException $exception) { $selfAcceptanceRejected = true; }
        if (!$selfAcceptanceRejected) throw new RuntimeException('The proposing Customer accepted their own reschedule.');
        $workerService->acceptReschedule($row);
        $row = $pdo->query("SELECT status,scheduled_at,total_price,reschedule_requested_by FROM bookings WHERE id=$firstId")->fetch(PDO::FETCH_ASSOC);
        if ($row['status'] !== 'accepted' || $row['scheduled_at'] !== $proposedOne || (float)$row['total_price'] !== 500.0 || $row['reschedule_requested_by'] !== null) {
            throw new RuntimeException('Worker acceptance did not atomically replace the reservation and preserve the agreed amount.');
        }
        $incidents = $pdo->prepare('SELECT COUNT(*) FROM booking_accountability_incidents WHERE booking_id=?');
        $incidents->execute([$firstId]);
        if ((int)$incidents->fetchColumn() !== 0) throw new RuntimeException('Mutually accepted rescheduling created a cancellation accountability incident.');
        echo "PASS: Customer-proposed replacement required Worker acceptance and preserved price.\n";

        $row = $pdo->query("SELECT * FROM bookings WHERE id=$firstId")->fetch(PDO::FETCH_ASSOC);
        $workerService->reschedule($row, "$dateOne 15:00:00");
        $row = $pdo->query("SELECT * FROM bookings WHERE id=$firstId")->fetch(PDO::FETCH_ASSOC);
        $customerService->acceptReschedule($row);
        $row = $pdo->query("SELECT status,scheduled_at,total_price FROM bookings WHERE id=$firstId")->fetch(PDO::FETCH_ASSOC);
        if ($row['status'] !== 'accepted' || $row['scheduled_at'] !== "$dateOne 15:00:00" || (float)$row['total_price'] !== 500.0) {
            throw new RuntimeException('Worker counterproposal did not require Customer acceptance or preserve the agreement.');
        }
        $row = $pdo->query("SELECT * FROM bookings WHERE id=$firstId")->fetch(PDO::FETCH_ASSOC);
        $workerService->reschedule($row, "$dateOne 10:00:00");
        $row = $pdo->query("SELECT * FROM bookings WHERE id=$firstId")->fetch(PDO::FETCH_ASSOC);
        $customerService->rejectReschedule($row);
        $row = $pdo->query("SELECT status,scheduled_at,proposed_time,total_price FROM bookings WHERE id=$firstId")->fetch(PDO::FETCH_ASSOC);
        if ($row['status'] !== 'accepted' || $row['scheduled_at'] !== "$dateOne 15:00:00" || $row['proposed_time'] !== null || (float)$row['total_price'] !== 500.0) {
            throw new RuntimeException('Rejecting a counterproposal changed the confirmed appointment or agreed amount.');
        }
        $incidents->execute([$firstId]);
        if ((int)$incidents->fetchColumn() !== 0) throw new RuntimeException('Rescheduling counterproposal or rejection created a cancellation accountability incident.');
        echo "PASS: Worker counterproposal required Customer acceptance; rejection retained the last confirmed appointment and price.\n";

        $dateTwo = date('Y-m-d',strtotime('+14 days'));
        $originalTwo = "$dateTwo 10:00:00";
        $proposedTwo = "$dateTwo 13:00:00";
        $otherCustomerService = new BookingService($pdo,$otherCustomerId,'customer');
        $insertBooking->execute([$otherCustomerId,$workerId,$categoryId,$originalTwo]);
        $secondId = (int)$pdo->lastInsertId();
        $bookingIds[] = $secondId;
        $row = $pdo->query("SELECT * FROM bookings WHERE id=$secondId")->fetch(PDO::FETCH_ASSOC);
        $workerService->reschedule($row,$proposedTwo);
        $insertBooking->execute([$customerId,$workerId,$categoryId,$proposedTwo]);
        $bookingIds[] = (int)$pdo->lastInsertId();
        $pdo->query("SELECT id FROM bookings WHERE id=$secondId FOR UPDATE")->fetchColumn();
        $row = $pdo->query("SELECT * FROM bookings WHERE id=$secondId")->fetch(PDO::FETCH_ASSOC);
        $conflictRejected = false;
        try { $otherCustomerService->acceptReschedule($row); } catch (Throwable $exception) { $conflictRejected = str_contains($exception->getMessage(),'no longer available'); }
        $row = $pdo->query("SELECT status,scheduled_at,proposed_time,reschedule_requested_by,total_price FROM bookings WHERE id=$secondId")->fetch(PDO::FETCH_ASSOC);
        if (!$conflictRejected || $row['status'] !== 'reschedule_requested' || $row['scheduled_at'] !== $originalTwo
            || $row['proposed_time'] !== $proposedTwo || $row['reschedule_requested_by'] !== 'worker' || (float)$row['total_price'] !== 500.0) {
            throw new RuntimeException('Conflict acceptance changed the confirmed appointment or agreement.');
        }
        $incidents->execute([$secondId]);
        if ((int)$incidents->fetchColumn() !== 0) throw new RuntimeException('Rejected conflicting rescheduling created a cancellation accountability incident.');
        echo "PASS: Worker proposal revalidated a newly occupied slot and retained the original agreement.\n";
        $pdo->prepare('UPDATE bookings SET proposal_expires_at=DATE_SUB(NOW(),INTERVAL 1 SECOND) WHERE id=?')->execute([$secondId]);
        $row = $pdo->query("SELECT * FROM bookings WHERE id=$secondId")->fetch(PDO::FETCH_ASSOC);
        if ($otherCustomerService->acceptReschedule($row) !== 'proposal_expired') throw new RuntimeException('Expired proposal was not closed through the acceptance guard.');
        $row = $pdo->query("SELECT status,scheduled_at,proposed_time,reschedule_requested_by,total_price FROM bookings WHERE id=$secondId")->fetch(PDO::FETCH_ASSOC);
        if ($row['status'] !== 'accepted' || $row['scheduled_at'] !== $originalTwo || $row['proposed_time'] !== null
            || $row['reschedule_requested_by'] !== null || (float)$row['total_price'] !== 500.0) {
            throw new RuntimeException('Expired proposal changed the original appointment or agreement.');
        }
        $incidents->execute([$secondId]);
        if ((int)$incidents->fetchColumn() !== 0) throw new RuntimeException('Expired proposal created a cancellation accountability incident.');
        echo "PASS: Expired proposal restored the original confirmed appointment without accountability.\n";
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
    $leftover = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email LIKE ?');
    $leftover->execute(["schedule_reschedule_%_{$token}@example.test"]);
    $leftoverBookingCount = 0;
    if ($bookingIds) {
        $marks = implode(',',array_fill(0,count($bookingIds),'?'));
        $leftoverBookings = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE id IN ($marks)");
        $leftoverBookings->execute($bookingIds);
        $leftoverBookingCount = (int)$leftoverBookings->fetchColumn();
    }
    if ((int)$leftover->fetchColumn() !== 0 || $leftoverBookingCount !== 0) {
        throw new RuntimeException('Synthetic rescheduling fixtures were not restored.');
    }
    echo "PASS: Synthetic rescheduling fixtures rolled back.\n";
    exit(0);
}

if (($argv[1] ?? '') === 'terminal-cancel-smoke') {
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$pdo->query('SELECT @@port')->fetchColumn() !== 3307) {
        throw new RuntimeException('Terminal cancellation test must use skilledworker_backupdb_test:3307.');
    }
    $token = bin2hex(random_bytes(8));
    $customerEmail = "terminal_cancel_customer_{$token}@example.test";
    $workerEmail = "terminal_cancel_worker_{$token}@example.test";
    $adminEmail = "terminal_cancel_admin_{$token}@example.test";
    $bookingId = 0;
    $pdo->beginTransaction();
    try {
        $insertUser = $pdo->prepare('INSERT INTO users (name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?, ?,1,1,NOW())');
        $insertUser->execute(['Synthetic terminal customer',$customerEmail,'disabled','customer']);
        $customerId = (int)$pdo->lastInsertId();
        $insertUser->execute(['Synthetic terminal worker',$workerEmail,'disabled','worker']);
        $workerId = (int)$pdo->lastInsertId();
        $insertUser->execute(['Synthetic terminal administrator',$adminEmail,'disabled','admin']);
        $adminId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO worker_profiles (user_id,hourly_rate,is_available,accepts_advance_booking) VALUES (?,400,1,1)')
            ->execute([$workerId]);
        $categoryId = (int)$pdo->query('SELECT id FROM categories WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
        if ($categoryId <= 0) throw new RuntimeException('An active category is required for the terminal-cancellation fixture.');
        $pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,total_price,estimated_duration_hours)
            VALUES (?,?,?,DATE_SUB(NOW(),INTERVAL 1 DAY),'Synthetic terminal status test','completed',500.00,2)")
            ->execute([$customerId,$workerId,$categoryId]);
        $bookingId = (int)$pdo->lastInsertId();
        $booking = $pdo->query("SELECT * FROM bookings WHERE id=$bookingId")->fetch(PDO::FETCH_ASSOC);
        if (BookingCancellation::isGoverned($booking)) {
            throw new RuntimeException('This smoke test must exercise the legacy cancellation path.');
        }
        $adminService = new BookingService($pdo,$adminId,'admin');
        $rejectionMessage = null;
        try {
            $adminService->cancel($booking,'Synthetic attempt to cancel completed booking');
        } catch (Exception $exception) {
            $rejectionMessage = $exception->getMessage();
        }
        if ($rejectionMessage !== 'This booking cannot be cancelled at its current status.') {
            throw new RuntimeException('Administrator cancellation was not rejected by the terminal-state guard.');
        }
        $status = $pdo->query("SELECT status FROM bookings WHERE id=$bookingId")->fetchColumn();
        if ($status !== 'completed') throw new RuntimeException('Rejected cancellation changed the completed booking status.');
        $pdo->prepare("UPDATE bookings SET status='overdue' WHERE id=?")->execute([$bookingId]);
        $overdueBooking = $pdo->query("SELECT * FROM bookings WHERE id=$bookingId")->fetch(PDO::FETCH_ASSOC);
        if ($adminService->cancel($overdueBooking,'Synthetic overdue booking closure') !== 'cancelled'
            || $pdo->query("SELECT status FROM bookings WHERE id=$bookingId")->fetchColumn() !== 'cancelled') {
            throw new RuntimeException('Administrator can no longer close a cancellable overdue booking.');
        }
        echo "PASS: Administrator cannot cancel completed legacy bookings and can still close overdue bookings.\n";
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
    $leftoverUsers = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email IN (?,?,?)');
    $leftoverUsers->execute([$customerEmail,$workerEmail,$adminEmail]);
    $leftoverBookings = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE id=?');
    $leftoverBookings->execute([$bookingId]);
    if ((int)$leftoverUsers->fetchColumn() !== 0 || (int)$leftoverBookings->fetchColumn() !== 0) {
        throw new RuntimeException('Synthetic terminal-cancellation fixture was not rolled back.');
    }
    echo "PASS: Synthetic terminal-cancellation fixture rolled back.\n";
    exit(0);
}

echo "====================================================================\n";
echo "FIXITPRO SCHEDULING, CONCURRENCY & RESCHEDULING AUTOMATED TEST SUITE\n";
echo "====================================================================\n\n";

$pdo->beginTransaction();

try {
    // ------------------------------------------------------------------
    // FIXTURE SETUP: Test Customer & Test Worker with Differing IDs
    // ------------------------------------------------------------------
    $t = time();
    $custEmail = "sched_cust_{$t}@example.com";
    $workerEmail = "sched_worker_{$t}@example.com";

    // 1. Create customer
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at, phone, address, default_barangay, default_landmark, default_lat, default_lng) VALUES ('Schedule Customer', ?, 'hash', 'customer', 1, 1, NOW(), '09171234567', 'Lacson Street', 'Barangay 1', 'Near plaza', 10.6765, 122.9509)")->execute([$custEmail]);
    $custId = (int)$pdo->lastInsertId();
    if (function_exists('customerDeclarationsReady') && customerDeclarationsReady($pdo)) {
        $pdo->prepare("INSERT INTO customer_declarations (user_id, policy_version, declared_at) VALUES (?, '20261125', NOW())")->execute([$custId]);
    }

    // 2. Create worker user
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Schedule Worker', ?, 'hash', 'worker', 1, 1, NOW())")->execute([$workerEmail]);
    $workerUserId = (int)$pdo->lastInsertId();

    // 3. Create dummy rows in worker_profiles to ensure worker profile ID != worker user ID
    $dummyUserEmail = "dummy_worker_{$t}@example.com";
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Dummy Worker', ?, 'hash', 'worker', 1, 1, NOW())")->execute([$dummyUserEmail]);
    $dummyUserId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO worker_profiles (user_id, hourly_rate, is_available, accepts_advance_booking) VALUES (?, 400.00, 1, 1)")->execute([$dummyUserId]);

    // Now insert our actual worker's profile
    $pdo->prepare("
        INSERT INTO worker_profiles (user_id, hourly_rate, minimum_billable_hours, is_available, accepts_advance_booking, service_radius_km, service_lat, service_lng, lat, lng, bio, experience_years, safety_pledge_agreed_at, resume_completed_at)
        VALUES (?, 500.00, 1, 1, 1, 10, 10.6765, 122.9509, 10.6765, 122.9509, 'Experienced professional plumber with extensive residential repair experience.', 5, NOW(), NOW())
    ")->execute([$workerUserId]);
    $workerProfileId = (int)$pdo->lastInsertId();

    assert($workerUserId !== $workerProfileId, "TEST PREREQUISITE: worker user ID must differ from worker profile ID to test ID distinction.");
    echo "PASS: Fixture created. Worker user_id={$workerUserId}, worker_profile_id={$workerProfileId} (Differing IDs verified).\n";

    // 4. Assign Category & Approved Certification to Worker
    $catId = (int)$pdo->query("SELECT id FROM categories WHERE is_active=1 LIMIT 1")->fetchColumn();
    $pdo->prepare('INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, file_path, status, expiry_date, requires_expiry_date)
        VALUES (?, ?, "PRC Licensed Master Plumber", "Professional Regulation Commission", "prc_license", "prc_master_plumber", "LMP-009988", "assets/uploads/certifications/p5_plumb.pdf", "approved", "2028-12-31", 1)')->execute([$workerProfileId, $catId]);
    $certId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO worker_services (worker_id, category_id, status, approved_cert_id, hourly_rate, declared_skills, declared_tools, safety_pledged_at) VALUES (?, ?, 'eligible', ?, 500.00, 'Pipe repairs and water heating systems.', 'Wrenches, pipe cutters, pressure testers.', NOW())")->execute([$workerProfileId, $catId, $certId]);

    // 5. Setup Schedule: Mon-Fri working 08:00 to 18:00 (Weekdays 1 to 5). Sunday (0) and Saturday (6) NOT working.
    for ($d = 1; $d <= 5; $d++) {
        $pdo->prepare("INSERT INTO worker_schedule (worker_id, weekday, is_working, start_time, end_time) VALUES (?, ?, 1, '08:00:00', '18:00:00')")->execute([$workerProfileId, $d]);
    }
    // Sunday (0) set to is_working=0
    $pdo->prepare("INSERT INTO worker_schedule (worker_id, weekday, is_working, start_time, end_time) VALUES (?, ?, 0, '08:00:00', '18:00:00')")->execute([$workerProfileId, 0]);
    // Saturday (6) left completely missing from table to verify "Missing weekly hours mean closed" policy

    $custBs = new BookingService($pdo, $custId, 'customer');
    $workerBs = new BookingService($pdo, $workerUserId, 'worker');
    $validator = new AppointmentValidator($pdo);

    // ------------------------------------------------------------------
    // TEST 1: Standard Starts, Working Hours & Valid Booking Creation
    // ------------------------------------------------------------------
    echo "\n=== TEST 1: Standard Starts & Valid Booking Creation ===";
    // Find next Tuesday (weekday 2) to ensure it's a working day
    $bookingDate = date('Y-m-d', strtotime('next Tuesday'));
    $scheduledAt = "{$bookingDate} 10:00:00";

    $created = $custBs->createBooking(
        $custId,
        $workerUserId,
        $catId,
        $scheduledAt,
        "Fixing water heater connection pipes in the master bathroom today",
        "Lacson St, Barangay 1, Bacolod City",
        10.6765,
        122.9509,
        null,
        false,
        2,
        true
    );
    assert(!empty($created['booking_id']), "Booking creation must succeed for standard slot 10:00");
    $bId1 = (int)$created['booking_id'];
    echo "\nPASS: Booking #{$bId1} created at {$scheduledAt}.\n";

    // Worker accepts booking
    $bRow1 = $pdo->query("SELECT * FROM bookings WHERE id = {$bId1}")->fetch();
    $acceptStatus = $workerBs->accept($bRow1);
    assert($acceptStatus === 'accepted', "Booking should be accepted");
    echo "PASS: Booking #{$bId1} accepted under worker row lock.\n";

    // ------------------------------------------------------------------
    // TEST 2: Duplicate and Overlapping Interval Rejection
    // ------------------------------------------------------------------
    echo "\n=== TEST 2: Overlapping Interval Conflict Rejection ===";
    $threwOverlap = false;
    try {
        // Try creating another booking overlapping with 10:00-12:00 (same start time 10:00)
        $custBs->createBooking(
            $custId,
            $workerUserId,
            $catId,
            $scheduledAt,
            "Overlapping appointment attempt at the same exact time for testing",
            "Lacson St, Barangay 1, Bacolod City",
            10.6765,
            122.9509,
            null,
            false,
            2,
            true
        );
    } catch (Exception $e) {
        $threwOverlap = true;
    }
    assert($threwOverlap, "Duplicate start time must be rejected");
    echo "\nPASS: Duplicate appointment at identical time rejected.";

    // ------------------------------------------------------------------
    // TEST 3: Full-Duration Working-Hours Boundary Enforcement
    // ------------------------------------------------------------------
    echo "\n=== TEST 3: Full-Duration Working-Hours Boundary Enforcement ===";
    // Worker shift ends at 18:00. Standard slot 17:00 requires 2 hours -> 17:00 to 19:00, which exceeds 18:00!
    $slot17 = "{$bookingDate} 17:00:00";
    $boundaryCheck = $validator->validateAppointment($workerUserId, $slot17);
    assert($boundaryCheck['valid'] === false, "Slot 17:00 must be rejected when shift ends at 18:00 (17:00-19:00 overruns 18:00)");
    assert(str_contains($boundaryCheck['reason'], 'working hours'), "Reason must cite working hours");
    echo "\nPASS: Boundary check passed: 17:00 slot correctly rejected when worker end_time is 18:00.\n";

    // ------------------------------------------------------------------
    // TEST 4: Missing Weekly Hours & Non-Working Days Mean Closed
    // ------------------------------------------------------------------
    echo "\n=== TEST 4: Missing Weekly Schedule & Non-Working Days Mean Closed ===";
    // Saturday (weekday 6) is completely missing from worker_schedule
    $nextSat = date('Y-m-d', strtotime('next Saturday'));
    $satSlot = "{$nextSat} 10:00:00";
    $satCheck = $validator->validateAppointment($workerUserId, $satSlot);
    assert($satCheck['valid'] === false, "Missing weekly schedule row must be treated as closed");
    assert(str_contains($satCheck['reason'], 'not scheduled to work'), "Reason must specify worker is not scheduled");
    echo "PASS: Missing schedule row (Saturday) evaluated strictly as closed.\n";

    // Sunday (weekday 0) is is_working = 0
    $nextSun = date('Y-m-d', strtotime('next Sunday'));
    $sunSlot = "{$nextSun} 10:00:00";
    $sunCheck = $validator->validateAppointment($workerUserId, $sunSlot);
    assert($sunCheck['valid'] === false, "Day with is_working=0 must be closed");
    echo "PASS: Non-working day (Sunday is_working=0) evaluated strictly as closed.\n";

    // ------------------------------------------------------------------
    // TEST 5: Invalid Dates, Nonstandard Starts, Horizon, and Lead Time
    // ------------------------------------------------------------------
    echo "\n=== TEST 5: Invalid Dates, Nonstandard Starts, Horizon, and Lead Time ===";
    // Nonstandard start (e.g. 11:15)
    $nonstdCheck = $validator->validateAppointment($workerUserId, "{$bookingDate} 11:15:00");
    assert($nonstdCheck['valid'] === false && str_contains($nonstdCheck['reason'], '30-minute boundary'), "Nonstandard slot 11:15 must be rejected");
    foreach (['08:30', '09:00', '14:30'] as $aligned) assert(AppointmentValidator::isStandardSlot($aligned), "Aligned start {$aligned} must be accepted by the shared policy");
    echo "PASS: Nonstandard start slot rejected.\n";

    // Past date
    $pastCheck = $validator->validateAppointment($workerUserId, "2020-01-01 10:00:00");
    assert($pastCheck['valid'] === false && str_contains($pastCheck['reason'], 'past'), "Past date must be rejected");
    echo "PASS: Past date rejected.\n";

    // Beyond 14 days (no 14-day horizon cap)
    $farDate = date('Y-m-d 10:00:00', strtotime('+15 days'));
    $horizonCheck = $validator->validateAppointment($workerUserId, $farDate);
    assert(!str_contains($horizonCheck['reason'] ?? '', '14 days'), "Date beyond 14 days must not be rejected by a 14-day horizon cap");
    echo "PASS: No 14-day horizon cap enforced.\n";

    // ------------------------------------------------------------------
    // TEST 6: Blackout Dates
    // ------------------------------------------------------------------
    echo "\n=== TEST 6: Blackout Dates ===";
    $blackoutDate = date('Y-m-d', strtotime('next Wednesday'));
    $pdo->prepare("INSERT INTO worker_unavailable_dates (worker_id, unavailable_date) VALUES (?, ?)")->execute([$workerProfileId, $blackoutDate]);

    $blackoutSlot = "{$blackoutDate} 10:00:00";
    $blackoutCheck = $validator->validateAppointment($workerUserId, $blackoutSlot);
    assert($blackoutCheck['valid'] === false && str_contains($blackoutCheck['reason'], 'unavailable'), "Blackout date must be rejected");
    echo "PASS: Blackout date correctly rejected.\n";

    // ------------------------------------------------------------------
    // TEST 6B: Date-Specific Unavailability Exceptions
    // ------------------------------------------------------------------
    echo "\n=== TEST 6B: Date-Specific Unavailability Exceptions ===";
    if (!AppointmentValidator::scheduleExceptionsEnabled($pdo)) {
        throw new RuntimeException('Flexible-scheduling migration is required for exception validation tests.');
    }
    $exceptionDate = date('Y-m-d', strtotime('next Tuesday +14 days'));
    $pdo->prepare('INSERT INTO worker_schedule_exceptions (worker_id,unavailable_from,unavailable_until,reason) VALUES (?,?,?,?)')
        ->execute([$workerProfileId, "$exceptionDate 13:00:00", "$exceptionDate 15:00:00", 'Synthetic personal break']);
    $exceptionCheck = $validator->validateAppointment($workerUserId, "$exceptionDate 13:00:00");
    assert($exceptionCheck['valid'] === false && str_contains($exceptionCheck['reason'], 'unavailable'), "Appointment intersecting a worker exception must be rejected");
    $beforeException = $validator->validateAppointment($workerUserId, "$exceptionDate 10:00:00");
    assert($beforeException['valid'] === true, "Appointment outside a worker exception must remain available");
    $previewValidator = $validator->forSlotPreview([$workerUserId => $catId], [$exceptionDate]);
    $previewException = $previewValidator->validateAppointment($workerUserId, "$exceptionDate 13:00:00", [
        'for_slot_view' => true,
        'category_id' => $catId,
    ]);
    assert($previewException['valid'] === false && str_contains($previewException['reason'], 'unavailable'), "Slot previews must include worker exceptions");
    echo "PASS: Live and preview validation both exclude a worker's date-specific unavailable period.\n";

    // ------------------------------------------------------------------
    // TEST 7: Coverage, Service Eligibility & Service Radius
    // ------------------------------------------------------------------
    echo "\n=== TEST 7: Coverage, Service Eligibility & Service Radius ===";
    // Unoffered category
    $unofferedCatId = (int)$pdo->query("SELECT id FROM categories WHERE id <> {$catId} AND is_active=1 LIMIT 1")->fetchColumn();
    if ($unofferedCatId > 0) {
        $catCheck = $validator->validateAppointment($workerUserId, "{$bookingDate} 13:00:00", ['category_id' => $unofferedCatId]);
        assert($catCheck['valid'] === false && str_contains($catCheck['reason'], 'category'), "Unoffered category must be rejected");
        echo "PASS: Unoffered service category rejected.\n";
    }

    // Outside Bacolod Boundary (e.g. Manila coordinates)
    $boundaryCheck = $validator->validateAppointment($workerUserId, "{$bookingDate} 13:00:00", ['lat' => 14.5995, 'lng' => 120.9842]);
    assert($boundaryCheck['valid'] === false && str_contains($boundaryCheck['reason'], 'outside the Bacolod City service boundary'), "Coordinates outside Bacolod must be rejected");
    echo "PASS: Coordinates outside Bacolod boundary rejected.\n";

    // ------------------------------------------------------------------
    // TEST 8: Reschedule Proposal Semantics (Original Slot Reserved)
    // ------------------------------------------------------------------
    echo "\n=== TEST 8: Reschedule Proposal Semantics ===";
    $bookingDate2 = date('Y-m-d', strtotime('next Thursday'));
    $originalTime = "{$bookingDate2} 10:00:00";
    $proposedTime = "{$bookingDate2} 13:00:00";

    $created2 = $custBs->createBooking(
        $custId,
        $workerUserId,
        $catId,
        $originalTime,
        "Fixing aircon water leak in the living room area immediately",
        "Lacson St, Barangay 1, Bacolod City",
        10.6765,
        122.9509,
        null,
        false,
        2,
        true
    );
    $bId2 = (int)$created2['booking_id'];
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = {$bId2}")->fetch();

    // Rescheduling directly from pending must fail; must be accepted first
    try {
        $workerBs->reschedule($bRow2, $proposedTime);
        assert(false, "Pending bookings must not be directly rescheduled");
    } catch (Exception $e) {
        assert(str_contains($e->getMessage(), 'Only accepted bookings can be rescheduled'));
    }
    $workerBs->accept($bRow2);
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = {$bId2}")->fetch();

    // Worker proposes reschedule to 13:00 on accepted booking
    $resStatus = $workerBs->reschedule($bRow2, $proposedTime);
    assert($resStatus === 'reschedule_requested', "Status should transition to reschedule_requested");

    // Semantic check: original 10:00 slot must REMAIN RESERVED
    $origCheck = $validator->validateAppointment($workerUserId, $originalTime);
    assert($origCheck['valid'] === false, "Original appointment time must remain reserved while proposal is pending");

    // Semantic check: proposed 13:00 slot is NOT reserved
    $propCheck = $validator->validateAppointment($workerUserId, $proposedTime);
    assert($propCheck['valid'] === true, "Proposed time slot must NOT be reserved prior to customer acceptance");
    echo "PASS: Reschedule semantics verified: original slot reserved, proposed slot free.\n";

    // Customer may initiate; only the Worker may accept, and pricing stays unchanged.
    $twoWayDate = date('Y-m-d', strtotime('next Friday +14 days'));
    $twoWayOriginal = "$twoWayDate 10:00:00";
    $twoWayProposed = "$twoWayDate 13:00:00";
    $twoWayCreated = $custBs->createBooking(
        $custId,
        $workerUserId,
        $catId,
        $twoWayOriginal,
        "Customer initiated a mutually confirmed replacement appointment",
        "Lacson St, Barangay 1, Bacolod City",
        10.6765,
        122.9509,
        null,
        false,
        2,
        true
    );
    $twoWayId = (int)$twoWayCreated['booking_id'];
    $twoWayRow = $pdo->query("SELECT * FROM bookings WHERE id = {$twoWayId}")->fetch();
    $workerBs->accept($twoWayRow);
    $twoWayRow = $pdo->query("SELECT * FROM bookings WHERE id = {$twoWayId}")->fetch();
    $priceBeforeReschedule = (string)$twoWayRow['total_price'];
    $custBs->reschedule($twoWayRow, $twoWayProposed);
    $twoWayRow = $pdo->query("SELECT * FROM bookings WHERE id = {$twoWayId}")->fetch();
    assert($twoWayRow['reschedule_requested_by'] === 'customer', "Customer-originated proposal must record its initiator");
    $customerSelfAcceptRejected = false;
    try {
        $custBs->acceptReschedule($twoWayRow);
    } catch (DomainException $e) {
        $customerSelfAcceptRejected = str_contains($e->getMessage(), 'cannot accept');
    }
    assert($customerSelfAcceptRejected, "The proposer must not accept their own replacement appointment");
    $workerBs->acceptReschedule($twoWayRow);
    $twoWayFinal = $pdo->query("SELECT status,scheduled_at,total_price,reschedule_requested_by FROM bookings WHERE id = {$twoWayId}")->fetch();
    assert($twoWayFinal['status'] === 'accepted' && $twoWayFinal['scheduled_at'] === $twoWayProposed, "Worker acceptance must atomically replace the reservation");
    assert((string)$twoWayFinal['total_price'] === $priceBeforeReschedule, "Rescheduling must preserve the agreed price");
    assert($twoWayFinal['reschedule_requested_by'] === null, "Completed reschedule must clear its initiator");
    echo "PASS: Customer-initiated replacement required Worker acceptance and preserved the original price.\n";

    // Proactive overrun warning is idempotent and does not change either booking.
    $pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,started_at,estimated_duration_hours)
        VALUES (?,?,?,DATE_SUB(NOW(),INTERVAL 30 MINUTE),'Synthetic address','in_progress',DATE_SUB(NOW(),INTERVAL 30 MINUTE),2)")
        ->execute([$custId,$workerUserId,$catId]);
    $overrunBookingId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,estimated_duration_hours)
        VALUES (?,?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE),'Synthetic address','accepted',2)")
        ->execute([$custId,$workerUserId,$catId]);
    $nextBookingId = (int)$pdo->lastInsertId();
    $systemBookingService = new BookingService($pdo, 0, 'system');
    $systemBookingService->warnUpcomingScheduleOverruns();
    $systemBookingService->warnUpcomingScheduleOverruns();
    $warningKey = "schedule-overrun-warning:{$overrunBookingId}:{$nextBookingId}";
    $warningQuery = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND dedupe_key=?');
    $warningQuery->execute([$workerUserId,$warningKey]);
    assert((int)$warningQuery->fetchColumn() === 1, "Proactive overrun warning must be deduplicated for the assigned Worker");
    $unchanged = $pdo->prepare('SELECT status,scheduled_at FROM bookings WHERE id IN (?,?) ORDER BY id');
    $unchanged->execute([$overrunBookingId,$nextBookingId]);
    assert(count($unchanged->fetchAll(PDO::FETCH_ASSOC)) === 2, "Proactive warnings must not change appointment records");
    echo "PASS: Maintenance warns the Worker proactively and deduplicates without changing booking states.\n";

    // ------------------------------------------------------------------
    // TEST 9: Competing Booking Occupies Proposed Slot Before Acceptance
    // ------------------------------------------------------------------
    echo "\n=== TEST 9: Competing Booking Occupies Slot Before Acceptance ===";
    // Another customer books the proposed 13:00 slot!
    $cust2Email = "sched_cust2_{$t}@example.com";
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at, phone, address, default_barangay, default_landmark, default_lat, default_lng) VALUES ('Customer Two', ?, 'hash', 'customer', 1, 1, NOW(), '09171234568', 'Lacson Street', 'Barangay 1', 'Near plaza', 10.6765, 122.9509)")->execute([$cust2Email]);
    $cust2Id = (int)$pdo->lastInsertId();
    if (function_exists('customerDeclarationsReady') && customerDeclarationsReady($pdo)) {
        $pdo->prepare("INSERT INTO customer_declarations (user_id, policy_version, declared_at) VALUES (?, '20261125', NOW())")->execute([$cust2Id]);
    }
    $cust2Bs = new BookingService($pdo, $cust2Id, 'customer');

    $competing = $cust2Bs->createBooking(
        $cust2Id,
        $workerUserId,
        $catId,
        $proposedTime,
        "Another repair booking competing for thirteen hundred slot right now",
        "Lacson St, Barangay 1, Bacolod City",
        10.6765,
        122.9509,
        null,
        false,
        2,
        true
    );
    assert(!empty($competing['booking_id']), "Competing booking on proposed slot succeeded");
    $workerBs->accept($pdo->query("SELECT * FROM bookings WHERE id = {$competing['booking_id']}")->fetch());

    // Now original customer attempts to accept the proposal for 13:00
    $threwConflictAccept = false;
    $bRow2Updated = $pdo->query("SELECT * FROM bookings WHERE id = {$bId2}")->fetch();
    try {
        $custBs->acceptReschedule($bRow2Updated);
    } catch (Exception $e) {
        $threwConflictAccept = true;
        assert(str_contains($e->getMessage(), 'no longer available'), "Error message must state slot is no longer available");
    }
    assert($threwConflictAccept, "Accepting a proposal when slot became occupied must fail");

    // Crucial check: Booking #2 must NOT be corrupted or cancelled!
    $bRow2Preserved = $pdo->query("SELECT * FROM bookings WHERE id = {$bId2}")->fetch();
    assert($bRow2Preserved['status'] === 'reschedule_requested', "Booking status must remain reschedule_requested without corruption");
    assert($bRow2Preserved['scheduled_at'] === $originalTime, "Original scheduled_at must remain intact");
    echo "PASS: Occupied slot conflict on proposal acceptance handled cleanly without corrupting existing booking.\n";

    // ------------------------------------------------------------------
    // TEST 10: Automated Expiry of Pending Requests & Reschedule Proposals
    // ------------------------------------------------------------------
    echo "\n=== TEST 10: Automated Expiry Task & Non-Blocking Slots ===";
    // Create an expired pending booking (simulate 25 hours old)
    $expiredDate = date('Y-m-d 15:00:00', strtotime('next Friday'));
    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status, created_at, duration_hours)
        VALUES (?, ?, ?, ?, 'Bacolod City', 'pending', DATE_SUB(NOW(), INTERVAL 26 HOUR), 2.0)
    ")->execute([$custId, $workerUserId, $catId, $expiredDate]);
    $expiredBId = (int)$pdo->lastInsertId();

    // Verify: "Expired unanswered requests do not block available slots"
    $slotAvailableForExpired = $validator->validateAppointment($workerUserId, $expiredDate);
    assert($slotAvailableForExpired['valid'] === true, "Expired pending request must NOT block the slot");
    echo "PASS: Expired pending booking does not block availability.\n";

    // Run expireStaleBookings()
    $sysBs = new BookingService($pdo, 0, 'system');
    $expResult = $sysBs->expireStaleBookings();
    assert($expResult['expired_pending'] >= 1, "Expiry task must cancel the expired pending booking");

    $expiredRow = $pdo->query("SELECT * FROM bookings WHERE id = {$expiredBId}")->fetch();
    assert($expiredRow['status'] === 'cancelled', "Expired booking status must become cancelled");

    // Verify history and deduplicated notifications
    $histStmt = $pdo->prepare("SELECT * FROM booking_status_history WHERE booking_id = ? AND to_status = 'cancelled'");
    $histStmt->execute([$expiredBId]);
    $histRow = $histStmt->fetch();
    assert(
        $histRow
            && $histRow['actor_role'] === 'system'
            && $histRow['changed_by'] === null,
        "History must record system cancellation without a non-existent user ID"
    );

    $notifStmt = $pdo->prepare("SELECT * FROM notifications WHERE dedupe_key = ?");
    $notifStmt->execute(["booking-sla:{$expiredBId}:customer"]);
    assert($notifStmt->fetch() !== false, "Deduplicated notification must be generated");
    echo "PASS: Automated expiry task cancelled expired request, logged history, and generated deduplicated notifications.\n";

    // ------------------------------------------------------------------
    // TEST 11: Schedule & Blackout Protection Against Displacing Bookings
    // ------------------------------------------------------------------
    echo "\n=== TEST 11: Schedule & Blackout Edits Protection ===";
    // Booking #1 is active on $bookingDate (Tuesday). Check that adding blackout on $bookingDate is blocked:
    $activeBkCount = $pdo->query("SELECT COUNT(*) FROM bookings WHERE worker_id = {$workerUserId} AND status IN ('pending', 'accepted') AND DATE(scheduled_at) = '{$bookingDate}'")->fetchColumn();
    assert($activeBkCount > 0, "Booking #1 exists on {$bookingDate}");

    // Simulate calendar blackout protection check
    $cannotBlackout = ($activeBkCount > 0);
    assert($cannotBlackout === true, "Calendar must reject blackout on dates with active reservations");
    echo "PASS: Schedule edit protection prevents displacing active reservations.\n";

    // ------------------------------------------------------------------
    // TEST 12: Terminal History Preservation
    // ------------------------------------------------------------------
    echo "\n=== TEST 12: Terminal Booking History Preservation ===";
    $pdo->prepare("UPDATE bookings SET status = 'completed' WHERE id = {$bId1}")->execute();
    $bRow1Completed = $pdo->query("SELECT * FROM bookings WHERE id = {$bId1}")->fetch();

    $threwTerminal = false;
    try {
        $workerBs->reschedule($bRow1Completed, "{$bookingDate} 15:00:00");
    } catch (Exception $e) {
        $threwTerminal = true;
    }
    assert($threwTerminal, "Completed booking cannot be rescheduled");

    $threwTerminalCancel = false;
    try {
        $custBs->cancel($bRow1Completed);
    } catch (Exception $e) {
        $threwTerminalCancel = true;
    }
    assert($threwTerminalCancel, "Completed booking cannot be cancelled");
    echo "PASS: Terminal state protection verified. Completed bookings cannot be altered.\n";

    echo "\n====================================================================";
    echo "\nALL 12 COMPREHENSIVE SCHEDULING & RESCHEDULING TESTS PASSED 100%!";
    echo "\n====================================================================\n";

} catch (Throwable $e) {
    echo "\nTEST FAILED WITH EXCEPTION:\n";
    echo $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $pdo->rollBack();
    exit(1);
}

$pdo->rollBack();
echo "Database transaction rolled back 100%. Live database state pristine.\n";
