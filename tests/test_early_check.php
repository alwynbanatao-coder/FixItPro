<?php

require_once __DIR__ . '/test_guard.php';
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('Access denied: CLI only.');
}

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';

$pdo = getDB();

echo "====================================================\n";
echo "BOOKING ARRIVAL, SERVICE, AND COMPLETION TESTS\n";
echo "====================================================\n\n";

$pdo->beginTransaction();

try {
    $suffix = bin2hex(random_bytes(6));
    $userInsert = $pdo->prepare("
        INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at)
        VALUES (?, ?, 'test-hash', ?, 1, 1, NOW())
    ");
    $userInsert->execute(['Arrival Timing Test Worker', 'arrival-worker-' . $suffix . '@example.test', 'worker']);
    $workerId = (int)$pdo->lastInsertId();
    $userInsert->execute(['Arrival Timing Test Customer', 'arrival-customer-' . $suffix . '@example.test', 'customer']);
    $customerId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_profiles (user_id, hourly_rate, is_available, accepts_advance_booking) VALUES (?, 500, 1, 1)')
        ->execute([$workerId]);

    $workerBs = new BookingService($pdo, $workerId, 'worker');

    // 1. Create a booking scheduled next week (+7 days)
    $nextWeekTs = strtotime('+7 days 10:00:00');
    $scheduledAt = date('Y-m-d H:i:s', $nextWeekTs);
    $pdo->prepare("
        INSERT INTO bookings (
            customer_id, worker_id, category_id, scheduled_at, address, lat, lng, status,
            travel_started_at, travel_started_at_ms
        ) VALUES (?, ?, 1, ?, '123 Lacson St, Bacolod City', 10.6765, 122.9509, 'accepted', NOW(), ?)
    ")->execute([$customerId, $workerId, $scheduledAt, (int)floor(microtime(true) * 1000)]);
    $bookingId = (int)$pdo->lastInsertId();

    $booking = $pdo->query("SELECT * FROM bookings WHERE id = $bookingId")->fetch(PDO::FETCH_ASSOC);
    echo "Created test booking #{$bookingId} scheduled for {$scheduledAt} (current status: {$booking['status']}).\n\n";

    // Mock proof image for any completion attempt
    $testProof = [
        'name'     => 'test_proof.png',
        'type'     => 'image/png',
        'tmp_name' => __DIR__ . '/test_dummy.png',
        'error'    => UPLOAD_ERR_OK,
        'size'     => 100
    ];
    file_put_contents(__DIR__ . '/test_dummy.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

    // --- TEST A: Arrival is allowed before the scheduled appointment ---
    echo "1. Marking arrival on a booking scheduled next week...\n";
    $arrivalStatus = $workerBs->arrived($booking);
    assert($arrivalStatus === 'arrived', "An otherwise eligible arrival must not be blocked by appointment time");
    $arrivedRow = $pdo->query("SELECT status, arrival_method, arrival_verified_at FROM bookings WHERE id = $bookingId")->fetch(PDO::FETCH_ASSOC);
    assert($arrivedRow['status'] === 'arrived' && $arrivedRow['arrival_method'] === 'manual', "Arrival must be recorded as worker-reported");
    assert(!empty($arrivedRow['arrival_verified_at']), "Arrival must record the server-side arrival time");
    $actualArrivalStmt = $pdo->prepare('SELECT ABS(TIMESTAMPDIFF(SECOND, arrival_verified_at, NOW())) <= 5 FROM bookings WHERE id=?');
    $actualArrivalStmt->execute([$bookingId]);
    assert((bool)$actualArrivalStmt->fetchColumn(), "Arrival timestamp must be the actual server time, not scheduled time");
    echo "   PASS: Early arrival recorded with actual server timestamp.\n\n";

    $arrivalHistoryCount = (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id = $bookingId AND to_status = 'arrived'")->fetchColumn();
    $duplicateArrivalRefused = false;
    try {
        $workerBs->arrived($booking);
    } catch (Exception $e) {
        $duplicateArrivalRefused = true;
    }
    $arrivalHistoryCountAfterDuplicate = (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id = $bookingId AND to_status = 'arrived'")->fetchColumn();
    assert($duplicateArrivalRefused && $arrivalHistoryCountAfterDuplicate === $arrivalHistoryCount, "Duplicate arrival must not create another transition or history entry");
    echo "   PASS: Duplicate arrival is rejected without duplicate history.\n\n";

    // --- TEST B: Start work on a booking scheduled next week ---
    echo "2. Starting work on a booking scheduled next week...\n";
    $startStatus = $workerBs->start($booking);
    assert($startStatus === 'in_progress', "A confirmed arrival may start work regardless of appointment date");
    $startedRow = $pdo->query("SELECT status, started_at FROM bookings WHERE id = $bookingId")->fetch(PDO::FETCH_ASSOC);
    assert($startedRow['status'] === 'in_progress', "Starting work must transition arrived to in_progress");
    assert(!empty($startedRow['started_at']), "Starting work must record started_at");
    $actualStartStmt = $pdo->prepare('SELECT ABS(TIMESTAMPDIFF(SECOND, started_at, NOW())) <= 5 FROM bookings WHERE id=?');
    $actualStartStmt->execute([$bookingId]);
    assert((bool)$actualStartStmt->fetchColumn(), "started_at must be the actual server time, not scheduled time");
    echo "   PASS: Service started on a different date from the scheduled appointment and recorded actual server time.\n\n";

    $startHistoryCount = (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id = $bookingId AND to_status = 'in_progress'")->fetchColumn();
    $startedAtBeforeDuplicate = $startedRow['started_at'];
    $duplicateStartRefused = false;
    try {
        $workerBs->start($booking);
    } catch (Exception $e) {
        $duplicateStartRefused = true;
    }
    $startedRowAfterDuplicate = $pdo->query("SELECT started_at FROM bookings WHERE id = $bookingId")->fetch(PDO::FETCH_ASSOC);
    $startHistoryCountAfterDuplicate = (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id = $bookingId AND to_status = 'in_progress'")->fetchColumn();
    assert(
        $duplicateStartRefused
        && $startedRowAfterDuplicate['started_at'] === $startedAtBeforeDuplicate
        && $startHistoryCountAfterDuplicate === $startHistoryCount,
        "Duplicate start must not reset started_at or add another transition"
    );
    echo "   PASS: Duplicate start is rejected without resetting started_at or adding history.\n\n";

    $startFixtureInsert = $pdo->prepare("
        INSERT INTO bookings (
            customer_id, worker_id, category_id, scheduled_at, address, status,
            arrival_method, arrival_verified_at
        ) VALUES (?, ?, 1, ?, '123 Lacson St, Bacolod City', 'arrived', 'manual', NOW())
    ");
    foreach ([
        ['time' => date('Y-m-d H:i:s'), 'label' => 'on-time'],
        ['time' => date('Y-m-d H:i:s', strtotime('-1 day')), 'label' => 'late'],
    ] as $startCase) {
        $startFixtureInsert->execute([$customerId, $workerId, $startCase['time']]);
        $startFixtureId = (int)$pdo->lastInsertId();
        $startFixture = $pdo->query("SELECT * FROM bookings WHERE id = $startFixtureId")->fetch(PDO::FETCH_ASSOC);
        $fixtureStatus = $workerBs->start($startFixture);
        if ($fixtureStatus !== 'in_progress') {
            throw new RuntimeException('An arrived ' . $startCase['label'] . ' booking could not start service.');
        }
        echo '   PASS: Arrived ' . $startCase['label'] . " booking can start service.\n";
    }

    $preArrivalInsert = $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status)
        VALUES (?, ?, 1, ?, '123 Lacson St, Bacolod City', 'accepted')
    ");
    $preArrivalInsert->execute([$customerId, $workerId, date('Y-m-d H:i:s')]);
    $preArrivalBookingId = (int)$pdo->lastInsertId();
    $preArrivalBooking = $pdo->query("SELECT * FROM bookings WHERE id = $preArrivalBookingId")->fetch(PDO::FETCH_ASSOC);
    $startBeforeArrivalRefused = false;
    try {
        $workerBs->start($preArrivalBooking);
    } catch (Exception $e) {
        $startBeforeArrivalRefused = true;
    }
    if (!$startBeforeArrivalRefused) {
        throw new RuntimeException('Service start was allowed before arrival confirmation.');
    }
    echo "   PASS: Starting before arrival confirmation remains blocked.\n\n";

    $currentInProgress = $pdo->query("SELECT * FROM bookings WHERE id = $bookingId")->fetch(PDO::FETCH_ASSOC);
    $missingProofBlocked = false;
    try {
        $workerBs->complete($currentInProgress, null);
    } catch (Exception $e) {
        $missingProofBlocked = true;
    }
    if (!$missingProofBlocked) {
        throw new RuntimeException('Completion without required proof was accepted.');
    }

    $invalidProof = $testProof;
    $invalidProof['name'] = 'invalid_proof.txt';
    $invalidProofBlocked = false;
    try {
        $workerBs->complete($currentInProgress, $invalidProof);
    } catch (Exception $e) {
        $invalidProofBlocked = true;
    }
    if (!$invalidProofBlocked) {
        throw new RuntimeException('Completion with a mismatched proof extension was accepted.');
    }
    $statusAfterInvalidProof = $pdo->query("SELECT status FROM bookings WHERE id = $bookingId")->fetchColumn();
    if ($statusAfterInvalidProof !== 'in_progress') {
        throw new RuntimeException('A failed proof validation changed booking state.');
    }
    echo "PASS: Missing and invalid proof are blocked without changing in-progress state.\n";

    $arrivedInsert = $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status, arrival_method, arrival_verified_at)
        VALUES (?, ?, 1, DATE_ADD(NOW(), INTERVAL 1 DAY), '123 Lacson St, Bacolod City', 'arrived', 'manual', NOW())
    ");
    $arrivedInsert->execute([$customerId, $workerId]);
    $arrivedBookingId = (int)$pdo->lastInsertId();
    $arrivedBooking = $pdo->query("SELECT * FROM bookings WHERE id = $arrivedBookingId")->fetch(PDO::FETCH_ASSOC);
    $arrivedCompletionBlocked = false;
    try {
        $workerBs->complete($arrivedBooking, $testProof);
    } catch (Exception $e) {
        $arrivedCompletionBlocked = true;
    }
    if (!$arrivedCompletionBlocked) {
        throw new RuntimeException('An arrived booking without a service start was completed.');
    }
    echo "PASS: Completion before the in-progress state remains blocked.\n";

    $invalidStartInsert = $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, started_at, address, status)
        VALUES (?, ?, 1, DATE_ADD(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 1 HOUR), '123 Lacson St, Bacolod City', 'in_progress')
    ");
    $invalidStartInsert->execute([$customerId, $workerId]);
    $invalidStartId = (int)$pdo->lastInsertId();
    $invalidStartBooking = $pdo->query("SELECT * FROM bookings WHERE id = $invalidStartId")->fetch(PDO::FETCH_ASSOC);
    $futureStartBlocked = false;
    try {
        $workerBs->complete($invalidStartBooking, $testProof);
    } catch (Exception $e) {
        $futureStartBlocked = true;
    }
    if (!$futureStartBlocked || $pdo->query("SELECT status FROM bookings WHERE id = $invalidStartId")->fetchColumn() !== 'in_progress') {
        throw new RuntimeException('A future actual-start timestamp was not rejected safely.');
    }
    echo "PASS: A future actual started_at timestamp is rejected.\n";

    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status)
        VALUES (?, ?, 1, DATE_SUB(NOW(), INTERVAL 1 DAY), '123 Lacson St, Bacolod City', 'in_progress')
    ")->execute([$customerId, $workerId]);
    $missingStartId = (int)$pdo->lastInsertId();
    $missingStartBooking = $pdo->query("SELECT * FROM bookings WHERE id = $missingStartId")->fetch(PDO::FETCH_ASSOC);
    $missingStartBlocked = false;
    try {
        $workerBs->complete($missingStartBooking, $testProof);
    } catch (Exception $e) {
        $missingStartBlocked = true;
    }
    if (!$missingStartBlocked || $pdo->query("SELECT status FROM bookings WHERE id = $missingStartId")->fetchColumn() !== 'in_progress') {
        throw new RuntimeException('Completion without an actual started_at timestamp was not rejected.');
    }
    echo "PASS: Completion without an actual started_at timestamp is blocked.\n";

    $pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$workerId]);
    $inactiveWorkerBlocked = false;
    try {
        $workerBs->complete($currentInProgress, $testProof);
    } catch (Exception $e) {
        $inactiveWorkerBlocked = true;
    } finally {
        $pdo->prepare('UPDATE users SET is_active=1 WHERE id=?')->execute([$workerId]);
    }
    if (!$inactiveWorkerBlocked || $pdo->query("SELECT status FROM bookings WHERE id = $bookingId")->fetchColumn() !== 'in_progress') {
        throw new RuntimeException('An inactive worker was allowed to complete service.');
    }
    echo "PASS: An inactive worker cannot complete a booking.\n";

    $otherWorkerEmail = 'completion-other-worker-' . $suffix . '@example.test';
    $userInsert->execute(['Completion Other Worker', $otherWorkerEmail, 'worker']);
    $otherWorkerId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_profiles (user_id, hourly_rate, is_available, accepts_advance_booking) VALUES (?, 500, 1, 1)')
        ->execute([$otherWorkerId]);
    $otherWorkerService = new BookingService($pdo, $otherWorkerId, 'worker');
    $unauthorizedCompletionBlocked = false;
    try {
        $otherWorkerService->complete($currentInProgress, $testProof);
    } catch (Exception $e) {
        $unauthorizedCompletionBlocked = true;
    }
    if (!$unauthorizedCompletionBlocked || $pdo->query("SELECT status FROM bookings WHERE id = $bookingId")->fetchColumn() !== 'in_progress') {
        throw new RuntimeException('An unassigned worker completed another worker’s booking.');
    }
    echo "PASS: An unassigned worker cannot complete the booking.\n";

    $profileTotalsBefore = $pdo->query("SELECT total_jobs, total_earnings FROM worker_profiles WHERE user_id = $workerId")->fetch(PDO::FETCH_ASSOC);
    $completedEarlyStatus = $workerBs->complete($currentInProgress, $testProof);
    $completedEarly = $pdo->query("SELECT status, started_at, completed_at, proof_image, duration_hours, total_price FROM bookings WHERE id = $bookingId")->fetch(PDO::FETCH_ASSOC);
    $completionStampCheck = $pdo->prepare('SELECT ABS(TIMESTAMPDIFF(SECOND, completed_at, NOW())) <= 5, TIMESTAMPDIFF(SECOND, started_at, completed_at) FROM bookings WHERE id=?');
    $completionStampCheck->execute([$bookingId]);
    $stampValues = $completionStampCheck->fetch(PDO::FETCH_NUM);
    if ($completedEarlyStatus !== 'completed'
        || $completedEarly['status'] !== 'completed'
        || empty($completedEarly['proof_image'])
        || !(bool)$stampValues[0]
        || (int)$stampValues[1] < 0) {
        throw new RuntimeException('An in-progress job scheduled next week did not complete with actual server timestamps.');
    }
    $profileTotalsAfter = $pdo->query("SELECT total_jobs, total_earnings FROM worker_profiles WHERE user_id = $workerId")->fetch(PDO::FETCH_ASSOC);
    if ((int)$profileTotalsAfter['total_jobs'] !== (int)$profileTotalsBefore['total_jobs'] + 1
        || (float)$profileTotalsAfter['total_earnings'] !== (float)$profileTotalsBefore['total_earnings'] + (float)$completedEarly['total_price']) {
        throw new RuntimeException('Successful completion did not apply exactly one worker billing/accounting update.');
    }
    $completionHistoryCount = (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id = $bookingId AND to_status = 'completed'")->fetchColumn();
    $completedPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $completedEarly['proof_image']);
    if (is_file($completedPath)) {
        unlink($completedPath);
    }
    echo "PASS: A job scheduled on a later date completes early using actual completion time.\n";

    $duplicateCompletionBlocked = false;
    try {
        $workerBs->complete($currentInProgress, $testProof);
    } catch (Exception $e) {
        $duplicateCompletionBlocked = true;
    }
    $profileTotalsAfterDuplicate = $pdo->query("SELECT total_jobs, total_earnings FROM worker_profiles WHERE user_id = $workerId")->fetch(PDO::FETCH_ASSOC);
    if (!$duplicateCompletionBlocked
        || (int)$profileTotalsAfterDuplicate['total_jobs'] !== (int)$profileTotalsAfter['total_jobs']
        || (float)$profileTotalsAfterDuplicate['total_earnings'] !== (float)$profileTotalsAfter['total_earnings']
        || (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id = $bookingId AND to_status = 'completed'")->fetchColumn() !== $completionHistoryCount) {
        throw new RuntimeException('A repeated completion duplicated billing or completion history.');
    }
    echo "PASS: Duplicate completion is rejected without repeating billing or history.\n";

    foreach ([
        ['scheduled' => 'DATE_SUB(NOW(), INTERVAL 1 DAY)', 'started' => 'DATE_SUB(NOW(), INTERVAL 1 HOUR) - INTERVAL 10 MINUTE', 'label' => 'late', 'hours' => 1.5],
        ['scheduled' => 'NOW()', 'started' => 'NOW()', 'label' => 'on-time', 'hours' => 1.0],
    ] as $completionCase) {
        $pdo->prepare("
            INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, started_at, address, status)
            VALUES (?, ?, 1, {$completionCase['scheduled']}, {$completionCase['started']}, '123 Lacson St, Bacolod City', 'in_progress')
        ")->execute([$customerId, $workerId]);
        $fixtureId = (int)$pdo->lastInsertId();
        $fixture = $pdo->query("SELECT * FROM bookings WHERE id = $fixtureId")->fetch(PDO::FETCH_ASSOC);
        $workerBs->complete($fixture, $testProof);
        $fixtureRow = $pdo->query("SELECT status, duration_hours, proof_image FROM bookings WHERE id = $fixtureId")->fetch(PDO::FETCH_ASSOC);
        if ($fixtureRow['status'] !== 'completed' || (float)$fixtureRow['duration_hours'] !== $completionCase['hours']) {
            throw new RuntimeException('An ' . $completionCase['label'] . ' completion or actual-start billing duration failed.');
        }
        $fixtureProofPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $fixtureRow['proof_image']);
        if (is_file($fixtureProofPath)) {
            unlink($fixtureProofPath);
        }
        echo 'PASS: An in-progress ' . $completionCase['label'] . " booking can complete; billing uses actual started_at.\n";
    }
    echo "\n";

    if (file_exists(__DIR__ . '/test_dummy.png')) {
        unlink(__DIR__ . '/test_dummy.png');
    }

    echo "Arrival, service-start, completion eligibility, timestamps, proof, duplicate protection, and billing safeguards verified successfully.\n";

} finally {
    $pdo->rollBack();
    echo "====================================================\n";
    echo "TRANSACTION ROLLED BACK 100% — NO DB MUTATIONS\n";
    echo "====================================================\n";
}
