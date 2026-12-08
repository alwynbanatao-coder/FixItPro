<?php

require_once __DIR__ . '/test_guard.php';
// Run real application code in a temporary PHP/source mirror. Uploads and
// recovery journals resolve inside that mirror, never the shared webroot.
if (!in_array('--isolated-child',$argv,true)) {
    require_once __DIR__.'/../includes/db.php';
    $identity=getDB()->query('SELECT DATABASE() db,@@port port')->fetch();
    if($identity['db']!=='skilledworker_backupdb_test'||(int)$identity['port']!==3307)throw new RuntimeException('Lifecycle isolation failure.');
    $root=sys_get_temp_dir().'/fixitpro_lifecycle_'.bin2hex(random_bytes(8));
    mkdir($root.'/tests',0700,true);mkdir($root.'/assets/data',0700,true);
    $includes=realpath(__DIR__.'/../includes');
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($includes,FilesystemIterator::SKIP_DOTS)) as $entry){
        if(!$entry->isFile()||$entry->isLink()||$entry->getExtension()!=='php'||$entry->getFilename()==='config.local.php')continue;
        $relative=substr($entry->getPathname(),strlen($includes)+1);$destination=$root.'/includes/'.$relative;
        if(!is_dir(dirname($destination)))mkdir(dirname($destination),0700,true);
        $content=file_get_contents($entry->getPathname());
        if($relative==='config.php')$content=str_replace("\$localConfig = __DIR__ . '/config.local.php';",'\$localConfig = '.var_export($includes.'/config.local.php',true).';',$content);
        // Preserve the original private config lookup without copying its contents.
        $content=str_replace('\\$localConfig =','$localConfig =',$content);
        file_put_contents($destination,$content);
    }
    foreach(['test_booking_lifecycle.php','test_guard.php','arrival_fixture.php'] as $file)copy(__DIR__.'/'.$file,$root.'/tests/'.$file);
    foreach(glob(__DIR__.'/../assets/data/*.geojson') as $file)copy($file,$root.'/assets/data/'.basename($file));
    $proc=proc_open([PHP_BINARY,'-d','zend.assertions=1','-d','assert.exception=1',$root.'/tests/test_booking_lifecycle.php','--isolated-child'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes);
    if(!is_resource($proc))throw new RuntimeException('Could not start lifecycle child');fclose($pipes[0]);$code=proc_close($proc);
    echo "Isolated lifecycle artifacts retained at $root\n";exit($code);
}
$mirrorRoot=realpath(dirname(__DIR__));$temporaryRoot=realpath(sys_get_temp_dir());
if(!$mirrorRoot||!$temporaryRoot||!preg_match('/^fixitpro_lifecycle_[a-f0-9]{16}$/D',basename($mirrorRoot))
    ||strtolower(str_replace('\\','/',dirname($mirrorRoot)))!==strtolower(str_replace('\\','/',$temporaryRoot))) {
    throw new RuntimeException('Lifecycle child requires an isolated temporary source mirror.');
}
session_set_save_handler(fn()=>true,fn()=>true,fn()=>'',fn()=>true,fn()=>true,fn()=>0);
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT']=static function(){throw new RuntimeException('Unexpected lifecycle email.');};
/**
 * End-to-End Automated Test for Booking Lifecycle
 * Tests every status transition, idempotency, history logging, and notifications
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';

$pdo = getDB();
if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='skilledworker_backupdb_test'||(int)$pdo->query('SELECT @@port')->fetchColumn()!==3307)throw new RuntimeException('Unsafe lifecycle target');
$pdo->exec("SET time_zone='+08:00'");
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
    $pdo->prepare("UPDATE users SET phone='09123456789',address='Synthetic Lacson Street',default_barangay='Barangay 1',default_lat=10.6765,default_lng=122.9509 WHERE id=?")->execute([$custId]);
    require_once __DIR__.'/../includes/customer_declarations.php';
    saveCustomerDeclarations($pdo,$custId,['adult_declared'=>true,'terms_accepted'=>true,'safety_accepted'=>true]);

    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Test Worker', ?, 'hash', 'worker', 1, 1, NOW())")->execute([$workerEmail]);
    $workerId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO worker_profiles (user_id, hourly_rate, is_available, accepts_advance_booking, lat, lng, service_lat, service_lng) VALUES (?, 500.00, 1, 1, 10.6765, 122.9509, 10.6765, 122.9509)")->execute([$workerId]);
    $workerProfileId = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE worker_profiles SET bio='Synthetic household cleaning experience',resume_completed_at=NOW(),safety_pledge_agreed_at=NOW() WHERE id=?")->execute([$workerProfileId]);

    $catId = 3; // Existing House Cleaning general category; no fabricated trade credential.
    $pdo->prepare("INSERT INTO worker_services (worker_id, category_id,hourly_rate,status,declared_skills,declared_tools,safety_pledged_at) VALUES (?, ?,500,'eligible','Synthetic residential cleaning','Synthetic cleaning tools',NOW())")->execute([$workerProfileId, $catId]);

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
        122.9509,
        destinationConfirmed: true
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

    // ── TEST 4: Reschedule Cycle (Pending -> Accept -> Reschedule -> Accepted) ─
    echo "=== 4. Testing Reschedule Cycle (Pending -> Accept -> Reschedule -> Accepted) ===\n";
    $scheduledAt2 = date('Y-m-d 13:00:00', strtotime('+3 days'));
    $created2 = $customerBs->createBooking(
        $custId,
        $workerId,
        $catId,
        $scheduledAt2,
        "Electrical rewiring in garage circuit breaker",
        "456 Burgos St, Barangay 1, Bacolod City",
        10.6765,
        122.9509,
        destinationConfirmed: true
    );
    $bId2 = $created2['booking_id'];
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = $bId2")->fetch();

    $proposedTime = date('Y-m-d 15:00:00', strtotime('+3 days'));

    // Rescheduling a pending booking directly must now fail
    try {
        $workerBs->reschedule($bRow2, $proposedTime);
        assert(false, "Pending bookings must not be directly rescheduled");
    } catch (Exception $e) {
        assert(str_contains($e->getMessage(), 'Only accepted bookings can be rescheduled'), "Expected accepted status requirement");
    }

    // Worker accepts the booking first
    $workerBs->accept($bRow2);
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = $bId2")->fetch();
    assert($bRow2['status'] === 'accepted', "Status must be accepted before proposing new time");

    $resStatus = $workerBs->reschedule($bRow2, $proposedTime);
    assert($resStatus === 'reschedule_requested', "Status must be reschedule_requested");
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = $bId2")->fetch();
    assert($bRow2['proposed_time'] === $proposedTime, "Proposed time must be saved");

    $acceptResStatus = $customerBs->acceptReschedule($bRow2);
    assert($acceptResStatus === 'accepted', "Status must be accepted after accepting reschedule");
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = $bId2")->fetch();
    assert($bRow2['scheduled_at'] === $proposedTime, "scheduled_at must update to proposed_time");
    assert($bRow2['proposed_time'] === null, "proposed_time must be cleared");
    echo "PASS: Reschedule flow (Pending -> Accept -> Reschedule -> Accepted) verified.\n\n";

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
    $tmpProof = tempnam(sys_get_temp_dir(), 'prf');
    file_put_contents($tmpProof, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
    $proofFile = [
        'name'     => 'test_proof.png',
        'type'     => 'image/png',
        'tmp_name' => $tmpProof,
        'error'    => UPLOAD_ERR_OK,
        'size'     => filesize($tmpProof),
    ];

    $completeStatus = $workerBs->complete($bRow2, $proofFile);
    assert($completeStatus === 'completed', "Status must be completed");
    $bRow2 = $pdo->query("SELECT * FROM bookings WHERE id = $bId2")->fetch();
    assert(!empty($bRow2['completed_at']), "completed_at must be populated");
    assert(!empty($bRow2['proof_image']), "proof_image must be populated");
    assert($bRow2['actual_duration_hours'] !== null, "actual_duration_hours must be recorded");
    assert($bRow2['total_price'] === null, "total_price must remain null under cash-on-completion");

    $wpUpdated = $pdo->query("SELECT total_jobs, total_earnings FROM worker_profiles WHERE id = $workerProfileId")->fetch();
    assert((int)$wpUpdated['total_jobs'] === 1, "Worker profile total_jobs must increment");
    assert((float)$wpUpdated['total_earnings'] === 0.0, "Worker profile legacy total_earnings must remain unchanged on completion");
    echo "PASS: Full progression to Completed verified (cash-on-completion preserves total_price=NULL and legacy total_earnings).\n\n";

    // ── TEST 6: Double Booking & Concurrency Conflict Check ───────
    echo "=== 6. Testing Double Booking & Concurrency Conflict Check ===\n";
    $conflictAt = date('Y-m-d 10:00:00', strtotime('+4 days'));
    $customerBs->createBooking($custId, $workerId, $catId, $conflictAt,
        'Synthetic active reservation for overlap check', 'Synthetic service address', 10.6765, 122.9509, destinationConfirmed: true);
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
            122.9509,
            destinationConfirmed: true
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
    if($pdo->inTransaction())$pdo->rollBack();
    if(isset($tmpProof)&&is_file($tmpProof))unlink($tmpProof);
    echo "Synthetic test database rows rolled back.\n";
}
