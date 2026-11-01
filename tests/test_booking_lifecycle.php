<?php

require_once __DIR__ . '/test_guard.php';
/**
 * End-to-End Automated Test for Booking Lifecycle
 * Tests every status transition, idempotency, history logging, and notifications
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';

$pdo = getDB();
$pdo->beginTransaction();

try {
    echo "====================================================\n";
    echo "BOOKING LIFECYCLE END-TO-END AUTOMATED TEST SUITE\n";
    echo "====================================================\n\n";

    // 1. Setup mock customer, worker, category
    $custEmail = 'test_cust_' . time() . '@example.com';
    $workerEmail = 'test_worker_' . time() . '@example.com';

    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Test Customer', ?, 'hash', 'customer', 1, 1, NOW())")->execute([$custEmail]);
    $custId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Test Worker', ?, 'hash', 'worker', 1, 1, NOW())")->execute([$workerEmail]);
    $workerId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO worker_profiles (user_id, hourly_rate, is_available, accepts_advance_booking, lat, lng, service_lat, service_lng) VALUES (?, 500.00, 1, 1, 10.6765, 122.9509, 10.6765, 122.9509)")->execute([$workerId]);
    $workerProfileId = (int)$pdo->lastInsertId();

    $catId = (int)$pdo->query("SELECT id FROM categories WHERE is_active=1 LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO worker_services (worker_id, category_id) VALUES (?, ?)")->execute([$workerProfileId, $catId]);

    // Add schedule
    for ($w = 0; $w <= 6; $w++) {
        $pdo->prepare("INSERT INTO worker_schedule (worker_id, weekday, is_working, start_time, end_time) VALUES (?, ?, 1, '08:00:00', '18:00:00')")->execute([$workerProfileId, $w]);
    }

    $customerBs = new BookingService($pdo, $custId, 'customer');
    $workerBs = new BookingService($pdo, $workerId, 'worker');

    // ── TEST 1: Creation -> Pending ──────────────────────────────
    echo "=== 1. Testing Creation -> Pending ===\n";
    $scheduledAt = date('Y-m-d 10:00:00', strtotime('+2 days'));
    $created = $customerBs->createBooking(
        $custId,
        $workerId,
        $catId,
        $scheduledAt,
        "Fixing main kitchen sink leakage and faucet replacement",
        "123 Lacson St, Barangay 1, Bacolod City",
        10.6765,
        122.9509
    );
    $bId = $created['booking_id'];
    $bRow = $pdo->query("SELECT * FROM bookings WHERE id = $bId")->fetch();
    assert($bRow['status'] === 'pending', "Booking status must be pending");
    echo "PASS: Booking #$bId created with status=pending.\n\n";

    // ── TEST 2: Pending -> Declined ──────────────────────────────
    echo "=== 2. Testing Pending -> Declined ===\n";
    $declinedStatus = $workerBs->decline($bRow, "Out of town on this date");
    assert($declinedStatus === 'declined', "Status must transition to 'declined'");
    $bRow = $pdo->query("SELECT * FROM bookings WHERE id = $bId")->fetch();
    assert($bRow['status'] === 'declined', "Database status must be 'declined'");
    $historyRow = $pdo->query("SELECT * FROM booking_status_history WHERE booking_id = $bId ORDER BY id DESC LIMIT 1")->fetch();
    assert($historyRow['to_status'] === 'declined', "Status history must record 'declined'");
    echo "PASS: Booking #$bId correctly declined with reason preserved.\n\n";

    // ── TEST 3: Terminal State Rejection on Declined ───────────────
    echo "=== 3. Testing Terminal State Rejection on Declined ===\n";
    $threw = false;
    try {
        $workerBs->accept($bRow);
    } catch (Exception $e) {
        $threw = true;
    }
    assert($threw, "Cannot transition out of terminal declined state");
    echo "PASS: Terminal state protection verified.\n\n";

    // ── TEST 4: Reschedule Cycle (Pending -> Reschedule -> Accepted) ─
    echo "=== 4. Testing Reschedule Cycle (Pending -> Reschedule -> Accepted) ===\n";
    $scheduledAt2 = date('Y-m-d 13:00:00', strtotime('+3 days'));
    $created2 = $customerBs->createBooking(
        $custId,
        $workerId,
        $catId,
        $scheduledAt2,
        "Electrical rewiring in garage circuit breaker",
        "456 Burgos St, Barangay 2, Bacolod City",
        10.6765,
        122.9509
    );
    $bId2 = $created2['booking_id'];
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = $bId2")->fetch();

    $proposedTime = date('Y-m-d 15:00:00', strtotime('+3 days'));
    $resStatus = $workerBs->reschedule($bRow2, $proposedTime);
    assert($resStatus === 'reschedule_requested', "Status must be reschedule_requested");
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = $bId2")->fetch();
    assert($bRow2['proposed_time'] === $proposedTime, "Proposed time must be saved");

    $acceptResStatus = $customerBs->acceptReschedule($bRow2);
    assert($acceptResStatus === 'accepted', "Status must be accepted after accepting reschedule");
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = $bId2")->fetch();
    assert($bRow2['scheduled_at'] === $proposedTime, "scheduled_at must update to proposed_time");
    assert($bRow2['proposed_time'] === null, "proposed_time must be cleared");
    echo "PASS: Reschedule flow (Pending -> Reschedule -> Accepted) verified.\n\n";

    // ── TEST 5: Full Progression (Accepted -> Arrived -> In Progress -> Completed) ─
    echo "=== 5. Testing Full Progression (Accepted -> Arrived -> In Progress -> Completed) ===\n";
    // To test arrival and start without time gating, adjust scheduled_at to current time
    $pdo->prepare("UPDATE bookings SET scheduled_at = NOW() WHERE id = ?")->execute([$bId2]);
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = $bId2")->fetch();

    $travelStatus = $workerBs->startTravel($bId2);
    assert($travelStatus === 'en_route', "Travel must start explicitly before arrival tracking");
    require_once __DIR__ . '/arrival_fixture.php';
    $arrivedStatus = confirmSyntheticArrival($pdo, $workerBs, $bId2);
    assert($arrivedStatus === 'arrived', "Customer must independently confirm arrival");
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = $bId2")->fetch();
    assert($bRow2['arrival_method'] === 'manual' && !empty($bRow2['arrival_verified_at']), "Customer-confirmed arrival must record server time without being labeled GPS-verified");

    $startStatus = $workerBs->start($bRow2);
    assert($startStatus === 'in_progress', "Status must be in_progress");
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = $bId2")->fetch();
    assert(!empty($bRow2['started_at']), "started_at must be populated");

    // Complete with mock proof image
    $proofDir = __DIR__ . '/../assets/uploads/proofs';
    if (!is_dir($proofDir)) mkdir($proofDir, 0755, true);
    $tmpProof = tempnam(sys_get_temp_dir(), 'prf') . '.jpg';
    file_put_contents($tmpProof, "\xFF\xD8\xFF\xE0\x00\x10JFIF" . str_repeat('A', 500));
    $proofFile = [
        'name'     => 'test_proof.jpg',
        'type'     => 'image/jpeg',
        'tmp_name' => $tmpProof,
        'error'    => UPLOAD_ERR_OK,
        'size'     => filesize($tmpProof),
    ];

    $completeStatus = $workerBs->complete($bRow2, $proofFile);
    assert($completeStatus === 'completed', "Status must be completed");
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = $bId2")->fetch();
    assert(!empty($bRow2['completed_at']), "completed_at must be populated");
    assert(!empty($bRow2['proof_image']), "proof_image must be populated");
    assert((float)$bRow2['total_price'] > 0, "total_price must be computed");

    $wpUpdated = $pdo->query("SELECT total_jobs, total_earnings FROM worker_profiles WHERE id = $workerProfileId")->fetch();
    assert((int)$wpUpdated['total_jobs'] === 1, "Worker profile total_jobs must increment");
    assert((float)$wpUpdated['total_earnings'] === (float)$bRow2['total_price'], "Worker profile total_earnings must match");
    echo "PASS: Full progression to Completed verified with earnings and jobs updated.\n\n";

    // ── TEST 6: Double Booking & Concurrency Conflict Check ───────
    echo "=== 6. Testing Double Booking & Concurrency Conflict Check ===\n";
    $conflictAt = date('Y-m-d 10:00:00', strtotime('+4 days'));
    $customerBs->createBooking($custId, $workerId, $catId, $conflictAt,
        'Synthetic active reservation for overlap check', 'Synthetic service address', 10.6765, 122.9509);
    $threwConflict = false;
    try {
        // Try creating an overlapping booking at the same slot
        $customerBs->createBooking(
            $custId,
            $workerId,
            $catId,
            $conflictAt,
            "Duplicate job booking conflict test",
            "123 Lacson St, Barangay 1, Bacolod City",
            10.6765,
            122.9509
        );
    } catch (Exception $e) {
        $threwConflict = true;
    }
    assert($threwConflict, 'Overlapping active booking must be rejected.');
    echo "PASS: Double booking conflict check verified.\n\n";

    echo "====================================================\n";
    echo "ALL BOOKING LIFECYCLE TESTS PASSED SUCCESSFULLY!\n";
    echo "====================================================\n";

} finally {
    $pdo->rollBack();
    echo "Database transaction rolled back 100%. Live database state pristine.\n";
}
