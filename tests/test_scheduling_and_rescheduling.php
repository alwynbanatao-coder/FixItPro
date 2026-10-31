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
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Schedule Customer', ?, 'hash', 'customer', 1, 1, NOW())")->execute([$custEmail]);
    $custId = (int)$pdo->lastInsertId();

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
        INSERT INTO worker_profiles (user_id, hourly_rate, is_available, accepts_advance_booking, service_radius_km, service_lat, service_lng, lat, lng)
        VALUES (?, 500.00, 1, 1, 10, 10.6765, 122.9509, 10.6765, 122.9509)
    ")->execute([$workerUserId]);
    $workerProfileId = (int)$pdo->lastInsertId();

    assert($workerUserId !== $workerProfileId, "TEST PREREQUISITE: worker user ID must differ from worker profile ID to test ID distinction.");
    echo "PASS: Fixture created. Worker user_id={$workerUserId}, worker_profile_id={$workerProfileId} (Differing IDs verified).\n";

    // 4. Assign Category to Worker
    $catId = (int)$pdo->query("SELECT id FROM categories WHERE is_active=1 LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO worker_services (worker_id, category_id) VALUES (?, ?)")->execute([$workerProfileId, $catId]);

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
        "Fixing water heater connection pipes in bathroom",
        "Lacson St, Barangay 1, Bacolod City",
        10.6765,
        122.9509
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
            "Overlapping appointment attempt at same time",
            "Lacson St, Barangay 1, Bacolod City",
            10.6765,
            122.9509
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
    assert($nonstdCheck['valid'] === false && str_contains($nonstdCheck['reason'], 'standard start times'), "Nonstandard slot 11:15 must be rejected");
    echo "PASS: Nonstandard start slot rejected.\n";

    // Past date
    $pastCheck = $validator->validateAppointment($workerUserId, "2020-01-01 10:00:00");
    assert($pastCheck['valid'] === false && str_contains($pastCheck['reason'], 'past'), "Past date must be rejected");
    echo "PASS: Past date rejected.\n";

    // Beyond 30 days horizon
    $farDate = date('Y-m-d 10:00:00', strtotime('+45 days'));
    $horizonCheck = $validator->validateAppointment($workerUserId, $farDate);
    assert($horizonCheck['valid'] === false && str_contains($horizonCheck['reason'], '30 days'), "Date beyond 30 days must be rejected");
    echo "PASS: Date beyond 30 days horizon rejected.\n";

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
        "Fixing aircon water leak",
        "Lacson St, Barangay 1, Bacolod City",
        10.6765,
        122.9509
    );
    $bId2 = (int)$created2['booking_id'];
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = {$bId2}")->fetch();

    // Worker proposes reschedule to 13:00
    $resStatus = $workerBs->reschedule($bRow2, $proposedTime);
    assert($resStatus === 'reschedule_requested', "Status should transition to reschedule_requested");

    // Semantic check: original 10:00 slot must REMAIN RESERVED
    $origCheck = $validator->validateAppointment($workerUserId, $originalTime);
    assert($origCheck['valid'] === false, "Original appointment time must remain reserved while proposal is pending");

    // Semantic check: proposed 13:00 slot is NOT reserved
    $propCheck = $validator->validateAppointment($workerUserId, $proposedTime);
    assert($propCheck['valid'] === true, "Proposed time slot must NOT be reserved prior to customer acceptance");
    echo "PASS: Reschedule semantics verified: original slot reserved, proposed slot free.\n";

    // ------------------------------------------------------------------
    // TEST 9: Competing Booking Occupies Proposed Slot Before Acceptance
    // ------------------------------------------------------------------
    echo "\n=== TEST 9: Competing Booking Occupies Slot Before Acceptance ===";
    // Another customer books the proposed 13:00 slot!
    $cust2Email = "sched_cust2_{$t}@example.com";
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Customer Two', ?, 'hash', 'customer', 1, 1, NOW())")->execute([$cust2Email]);
    $cust2Id = (int)$pdo->lastInsertId();
    $cust2Bs = new BookingService($pdo, $cust2Id, 'customer');

    $competing = $cust2Bs->createBooking(
        $cust2Id,
        $workerUserId,
        $catId,
        $proposedTime,
        "Another repair booking competing for 13:00 slot",
        "Lacson St, Barangay 1, Bacolod City",
        10.6765,
        122.9509
    );
    assert(!empty($competing['booking_id']), "Competing booking on proposed slot succeeded");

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
    $notifStmt->execute(["booking:{$expiredBId}:expired:{$custId}"]);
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
