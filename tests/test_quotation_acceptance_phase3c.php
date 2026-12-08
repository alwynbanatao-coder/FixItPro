<?php
declare(strict_types=1);

putenv('FIXITPRO_PHASE3B_TEST=1');
$_ENV['FIXITPRO_PHASE3B_TEST'] = '1';

require_once __DIR__ . '/test_guard.php';
session_set_save_handler(fn() => true, fn() => true, fn() => '', fn() => true, fn() => true, fn() => 0);
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT'] = static function () {
    throw new RuntimeException('Unexpected email');
};
require_once __DIR__ . '/../includes/classes/QuotationRequestService.php';

function c3check(bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException('ASSERTION FAILED: ' . $msg);
    }
    echo "[PASS] {$msg}\n";
}

function c3reject(callable $fn, string $msg, ?string $expectedSubstr = null): void {
    try {
        $fn();
    } catch (Throwable $e) {
        if ($expectedSubstr !== null && stripos($e->getMessage(), $expectedSubstr) === false) {
            throw new RuntimeException("ASSERTION FAILED ({$msg}): expected '{$expectedSubstr}', got: " . $e->getMessage());
        }
        echo "[PASS] {$msg}\n";
        return;
    }
    throw new RuntimeException('ASSERTION FAILED (expected rejection): ' . $msg);
}

function c3login(int $uid, string $role): void {
    $_SESSION['user_id'] = $uid;
    $_SESSION['user_role'] = $role;
    $_SESSION['role'] = $role;
    $_SESSION['user_name'] = 'Phase3C ' . $role;
    $_SESSION['csrf_token'] = str_repeat('c', 64);
}

function c3snapshot(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $rows = $pdo->query("SELECT * FROM `{$t}`")->fetchAll(PDO::FETCH_ASSOC);
        $hashes = array_map(fn($r) => hash('sha256', serialize($r)), $rows);
        sort($hashes);
        $out[$t] = ['count' => count($hashes), 'hash' => hash('sha256', serialize($hashes))];
    }
    return $out;
}

function c3fixture(PDO $p): array {
    $users = [];
    foreach (['customer', 'worker', 'worker', 'customer', 'admin'] as $role) {
        $p->prepare('INSERT INTO users(name,email,password,role,phone,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,?,1,1,NOW())')
            ->execute(['Synthetic Phase3C', bin2hex(random_bytes(10)) . '@example.test', 'disabled', $role, '09123456789']);
        $users[] = (int)$p->lastInsertId();
    }
    [$customer, $worker, $otherWorker, $otherCustomer, $admin] = $users;
    saveCustomerDeclarations($p, $customer, ['adult_declared' => true, 'terms_accepted' => true, 'safety_accepted' => true]);
    saveCustomerDeclarations($p, $otherCustomer, ['adult_declared' => true, 'terms_accepted' => true, 'safety_accepted' => true]);

    $p->prepare("INSERT INTO worker_profiles(user_id,service_lat,service_lng,is_available,accepts_advance_booking,bio,hourly_rate,resume_completed_at,safety_pledge_agreed_at) VALUES (?,10.6765,122.9509,0,1,'Synthetic phase3c worker profile bio.',450.00,NOW(),NOW())")
        ->execute([$worker]);
    $profile = (int)$p->lastInsertId();
    for ($day = 0; $day < 7; $day++) {
        $p->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00:00','18:00:00')")
            ->execute([$profile, $day]);
    }
    $catId = (int)$p->query("SELECT id FROM categories WHERE name = 'House Cleaning' LIMIT 1")->fetchColumn();
    $p->prepare("INSERT INTO worker_services(worker_id,category_id,status,declared_skills,declared_tools,safety_pledged_at,hourly_rate) VALUES (?,?,'eligible','General repair','Hand tools',NOW(),450.00)")->execute([$profile, $catId]);

    $services = array_map('intval', $p->query("SELECT id FROM service_catalog WHERE service_code IN ('general_house_cleaning','furniture_assembly') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    $certs = [];
    foreach ($services as $sid) {
        $class = $p->query('SELECT qualification_class FROM service_catalog WHERE id=' . $sid)->fetchColumn();
        $p->prepare("INSERT INTO worker_certifications(worker_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date) VALUES (?,'Synthetic Phase3C evidence','synthetic:no-file','other_unclassified','approved',?,NOW(),CURRENT_DATE - INTERVAL 1 DAY,CURRENT_DATE + INTERVAL 1 YEAR)")
            ->execute([$profile, $admin]);
        $cid = (int)$p->lastInsertId();
        $certs[] = $cid;
        $p->prepare("INSERT INTO worker_specific_services(worker_id,service_id,starting_price,starting_price_unit,approval_status,evidence_summary,reviewed_by,reviewed_at,is_active) VALUES (?,?,500,'Job','approved','Synthetic independent review',?,NOW(),1)")
            ->execute([$profile, $sid, $admin]);
        $cert = $p->query('SELECT * FROM worker_certifications WHERE id=' . $cid)->fetch();
        $p->prepare("INSERT INTO worker_specific_service_credentials(worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,reviewed_at,review_notes,credential_fingerprint) VALUES (?,?,?,?,'verified',?,NOW(),'Synthetic relevance',?)")
            ->execute([$profile, $sid, $cid, $class, $admin, WorkerSpecificServiceManagement::fingerprint($cert)]);
    }

    if ($certs) {
        $p->prepare("INSERT INTO worker_certifications(worker_id,category_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date) VALUES (?,?,'TESDA Plumbing NC II','synthetic:no-file','tesda_nc','approved',?,NOW(),CURRENT_DATE - INTERVAL 1 DAY,CURRENT_DATE + INTERVAL 1 YEAR)")
            ->execute([$profile, $catId, $admin]);
        $legacyCertId = (int)$p->lastInsertId();
        $p->prepare('UPDATE worker_services SET approved_cert_id = ? WHERE worker_id = ? AND category_id = ?')->execute([$legacyCertId, $profile, $catId]);
    }
    return compact('customer', 'worker', 'otherWorker', 'otherCustomer', 'admin', 'profile', 'services', 'certs', 'catId');
}

function c3request(QuotationRequestService $svc, array $fx, string $slotTime = '10:00', int $daysAhead = 4): int {
    c3login($fx['customer'], 'customer');
    $date = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify("+{$daysAhead} days")->format('Y-m-d');
    return $svc->create([
        'services' => implode(',', $fx['services']),
        'worker_id' => (string)$fx['worker'],
        'preferred_at' => $date . ' ' . $slotTime . ':00',
        'description' => 'Clean household surfaces and assemble one table',
        'barangay' => 'Barangay 1',
        'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic public landmark',
        'lat' => '10.6765',
        'lng' => '122.9509',
        'pin_confirmed' => '1',
        'request_key' => bin2hex(random_bytes(16)),
    ]);
}

function c3offer(QuotationRequestService $svc, array $fx, int $bid, int $durationMinutes = 90, string $validModifier = '+2 days', ?string $preferredAt = null): int {
    c3login($fx['worker'], 'worker');
    if ($preferredAt === null) {
        $pdo = getDB();
        $preferredAt = (string)$pdo->query("SELECT scheduled_at FROM bookings WHERE id = {$bid}")->fetchColumn();
    }
    $validUntil = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify($validModifier)->format('Y-m-d H:i:s');
    return $svc->offer($bid, [
        'proposed_at' => $preferredAt,
        'duration_minutes' => (string)$durationMinutes,
        'valid_until' => $validUntil,
        'labor' => [
            $fx['services'][0] => '500.00',
            $fx['services'][1] => '350.00',
        ],
        'materials' => [
            [
                'service_id' => (string)$fx['services'][0],
                'description' => 'Copper Fitting',
                'quantity' => '2.000',
                'unit' => 'Piece',
                'unit_amount' => '125.00',
                'supplied_by' => 'worker',
            ],
            [
                'service_id' => (string)$fx['services'][1],
                'description' => 'Customer screws',
                'quantity' => '3',
                'unit' => 'Piece',
                'unit_amount' => '0',
                'supplied_by' => 'customer',
            ],
        ],
        'total_amount' => '1100.00',
    ]);
}

function c3sub(string $mode, int $uid, string $role, int $bid, int $qid = 0): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' handler ' . escapeshellarg($mode) . ' ' . $uid . ' ' . escapeshellarg($role) . ' ' . $bid . ' ' . $qid;
    $out = [];
    $code = 0;
    exec($cmd . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
}

function c3concurrent(array $job1, array $job2): array {
    $barrier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p3c_barrier_' . bin2hex(random_bytes(4));
    $p1 = proc_open(
        array_merge([PHP_BINARY, __FILE__, 'concurrent'], $job1, [$barrier, '1']),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes1
    );
    $p2 = proc_open(
        array_merge([PHP_BINARY, __FILE__, 'concurrent'], $job2, [$barrier, '2']),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes2
    );
    fclose($pipes1[0]);
    fclose($pipes2[0]);
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        if (file_exists($barrier . '.1') && file_exists($barrier . '.2')) {
            break;
        }
        usleep(10000);
    }
    file_put_contents($barrier . '.go', '1');
    $out1 = stream_get_contents($pipes1[1]) . stream_get_contents($pipes1[2]);
    $out2 = stream_get_contents($pipes2[1]) . stream_get_contents($pipes2[2]);
    fclose($pipes1[1]); fclose($pipes1[2]);
    fclose($pipes2[1]); fclose($pipes2[2]);
    $c1 = proc_close($p1);
    $c2 = proc_close($p2);
    @unlink($barrier . '.1'); @unlink($barrier . '.2'); @unlink($barrier . '.go');
    return [['code' => $c1, 'out' => trim($out1)], ['code' => $c2, 'out' => trim($out2)]];
}

// Subprocess modes
if (($argv[1] ?? '') === 'handler') {
    $mode = (string)$argv[2];
    $uid = (int)$argv[3];
    $role = (string)$argv[4];
    $bid = (int)$argv[5];
    $qid = (int)($argv[6] ?? 0);
    if (session_status() === PHP_SESSION_NONE) session_start();
    c3login($uid, $role);
    $_GET = ['id' => (string)$bid];
    $_SERVER['REQUEST_URI'] = '/quotation_requests.php?id=' . $bid;
    $_SERVER['SCRIPT_NAME'] = '/quotation_requests.php';
    if ($mode === 'accept') {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'accept', 'quotation_id' => (string)$qid, 'csrf_token' => $_SESSION['csrf_token']];
    } elseif ($mode === 'bad_csrf') {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'accept', 'quotation_id' => (string)$qid, 'csrf_token' => 'bad'];
    } else {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
    }
    chdir(dirname(__DIR__));
    require dirname(__DIR__) . '/quotation_requests.php';
    exit(0);
}

if (($argv[1] ?? '') === 'concurrent') {
    $mode = (string)$argv[2];
    $uid = (int)$argv[3];
    $bid = (int)$argv[4];
    $qid = (int)$argv[5];
    $barrier = (string)$argv[6];
    $slot = (string)$argv[7];
    if (session_status() === PHP_SESSION_NONE) session_start();
    $pdo = getDB();
    $pdo->exec("SET time_zone='+08:00'");
    file_put_contents($barrier . '.' . $slot, 'ready');
    $deadline = microtime(true) + 5.0;
    while (!file_exists($barrier . '.go') && microtime(true) < $deadline) {
        usleep(5000);
    }
    try {
        if ($mode === 'legacy_accept') {
            c3login($uid, 'worker');
            $row = $pdo->query("SELECT * FROM bookings WHERE id = {$bid}")->fetch(PDO::FETCH_ASSOC);
            (new BookingService($pdo, $uid, 'worker'))->accept($row);
        } else {
            c3login($uid, 'customer');
            (new QuotationRequestService($pdo))->accept($bid, $qid);
        }
        echo "OK\n";
        exit(0);
    } catch (Throwable $e) {
        echo "ERR: " . $e->getMessage() . "\n";
        exit(2);
    }
}

$pdo = getDB();
$pdo->exec("SET time_zone='+08:00'");
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if ($dbName !== 'skilledworker_backupdb_test' || (int)$pdo->query('SELECT @@port')->fetchColumn() !== 3307) {
    throw new RuntimeException('Isolation check failed');
}
c3check(str_ends_with($dbName, '_test'), "Connected to isolated test database ({$dbName})");

$devPdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=skilledworker_backupdb;charset=utf8mb4', DB_USER, DB_PASS);
$devBefore = c3snapshot($devPdo);
$testBefore = c3snapshot($pdo);

if (session_status() === PHP_SESSION_NONE) session_start();
$svc = new QuotationRequestService($pdo);

try {
    // 1. Transactional acceptance, idempotency, and validation tests (rolled back cleanly)
    $pdo->beginTransaction();
    $fx = c3fixture($pdo);

    // 1a. Happy-path exact-version customer acceptance + idempotency
    $bid1 = c3request($svc, $fx, '10:00', 5);
    $qid1 = c3offer($svc, $fx, $bid1, 90, '+2 days');

    // Wrong actor rejections
    c3login($fx['worker'], 'worker');
    c3reject(fn() => $svc->accept($bid1, $qid1), 'Worker cannot accept own quotation', 'Unauthorized quotation action');
    c3login($fx['admin'], 'admin');
    c3reject(fn() => $svc->accept($bid1, $qid1), 'Admin cannot accept customer quotation', 'Unauthorized quotation action');
    c3login($fx['otherCustomer'], 'customer');
    c3reject(fn() => $svc->accept($bid1, $qid1), 'Foreign customer cannot accept quotation', 'Request not found or access denied');

    // Mismatched quotation_id
    c3login($fx['customer'], 'customer');
    c3reject(fn() => $svc->accept($bid1, $qid1 + 999999), 'Mismatched quotation_id rejected', 'Quotation not found');

    // Accept as authorized customer
    putenv('FIXITPRO_TRAVEL_BUFFER_MINUTES=0');
    $svc->accept($bid1, $qid1);

    $bRow = $pdo->query("SELECT status, accepted_quotation_id, reservation_confirmed_at, travel_buffer_minutes FROM bookings WHERE id = {$bid1}")->fetch(PDO::FETCH_ASSOC);
    $qRow = $pdo->query("SELECT status, accepted_at, accepted_by FROM booking_quotations WHERE id = {$qid1}")->fetch(PDO::FETCH_ASSOC);
    c3check($bRow['status'] === 'accepted', 'Booking transitioned to accepted');
    c3check((int)$bRow['accepted_quotation_id'] === $qid1, 'Booking records accepted_quotation_id');
    c3check(!empty($bRow['reservation_confirmed_at']), 'Booking records reservation_confirmed_at');
    c3check((int)$bRow['travel_buffer_minutes'] === 0, 'Booking records travel_buffer_minutes=0');
    c3check($qRow['status'] === 'accepted' && !empty($qRow['accepted_at']) && (int)$qRow['accepted_by'] === $fx['customer'], 'Quotation records accepted_at and accepted_by');

    $histCountBefore = (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id = {$bid1}")->fetchColumn();
    $notifCountBefore = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$fx['worker']}")->fetchColumn();

    // Idempotent repeat call
    $svc->accept($bid1, $qid1);
    $histCountAfter = (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id = {$bid1}")->fetchColumn();
    $notifCountAfter = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$fx['worker']}")->fetchColumn();
    c3check($histCountAfter === $histCountBefore && $notifCountAfter === $notifCountBefore, 'Repeated accept() is idempotent without duplicate history or notifications');

    // Invalid travel buffer config and snapshot preservation
    putenv('FIXITPRO_TRAVEL_BUFFER_MINUTES=abc');
    c3check(BookingPricing::travelBufferMinutes() === 0, 'Non-numeric FIXITPRO_TRAVEL_BUFFER_MINUTES falls back safely to 0');
    putenv('FIXITPRO_TRAVEL_BUFFER_MINUTES=-10');
    c3check(BookingPricing::travelBufferMinutes() === 0, 'Negative FIXITPRO_TRAVEL_BUFFER_MINUTES falls back safely to 0');
    putenv('FIXITPRO_TRAVEL_BUFFER_MINUTES=30');
    c3check(BookingPricing::travelBufferMinutes($bRow) === 0, 'Accepted booking preserves stored travel_buffer_minutes=0 after env change');
    putenv('FIXITPRO_TRAVEL_BUFFER_MINUTES=0');

    // 1b. Buffer boundary tests: 180m quote at 10:00 ends at 13:00
    $bidLong = c3request($svc, $fx, '10:00', 6);
    $qidLong = c3offer($svc, $fx, $bidLong, 180, '+2 days');
    c3login($fx['customer'], 'customer');
    putenv('FIXITPRO_TRAVEL_BUFFER_MINUTES=0');
    $svc->accept($bidLong, $qidLong);

    // Adjacent 13:00 slot with 0m buffer succeeds
    $bidAdj = c3request($svc, $fx, '13:00', 6);
    $qidAdj = c3offer($svc, $fx, $bidAdj, 60, '+2 days');
    c3login($fx['customer'], 'customer');
    putenv('FIXITPRO_TRAVEL_BUFFER_MINUTES=0');
    $svc->accept($bidAdj, $qidAdj);
    c3check(true, 'Adjacent 13:00 slot succeeds after 10:00+180m booking when travel buffer is 0m');

    // With 30m buffer, 13:00 conflicts with 10:00+180m on another day
    $bidBuf = c3request($svc, $fx, '10:00', 7);
    $qidBuf = c3offer($svc, $fx, $bidBuf, 180, '+2 days');
    $bidBufConflict = c3request($svc, $fx, '13:00', 7);
    $qidBufConflict = c3offer($svc, $fx, $bidBufConflict, 60, '+2 days');
    $bidBufOk = c3request($svc, $fx, '15:00', 7);
    $qidBufOk = c3offer($svc, $fx, $bidBufOk, 60, '+2 days');

    c3login($fx['customer'], 'customer');
    putenv('FIXITPRO_TRAVEL_BUFFER_MINUTES=30');
    $svc->accept($bidBuf, $qidBuf);

    c3reject(fn() => $svc->accept($bidBufConflict, $qidBufConflict), 'Adjacent 13:00 slot blocked by 30m travel buffer after 10:00+180m booking', 'conflicting appointment');

    // Non-overlapping 15:00 slot succeeds even with 30m buffer
    $svc->accept($bidBufOk, $qidBufOk);
    c3check(true, 'Non-overlapping 15:00 slot succeeds with 30m travel buffer');
    putenv('FIXITPRO_TRAVEL_BUFFER_MINUTES=0');

    // 1c. Expired, rejected, unaccepted declaration, and revoked eligibility rejections
    $bidExp = c3request($svc, $fx, '10:00', 8);
    $qidExpV1 = c3offer($svc, $fx, $bidExp, 60, '+2 days');
    c3login($fx['worker'], 'worker');
    $svc->respond($bidExp, $qidExpV1, 'withdraw', 'Replace with expired test version');
    $pdo->prepare("INSERT INTO booking_quotations (booking_id, customer_id, worker_id, booking_model, version, status, total_amount, estimated_duration_minutes, proposed_scheduled_at, created_at, expires_at) SELECT booking_id, customer_id, worker_id, booking_model, 2, 'draft', total_amount, estimated_duration_minutes, proposed_scheduled_at, DATE_SUB(NOW(), INTERVAL 10 MINUTE), DATE_SUB(NOW(), INTERVAL 1 MINUTE) FROM booking_quotations WHERE id = ?")->execute([$qidExpV1]);
    $qidExp = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO booking_quotation_items (quotation_id, booking_id, service_id, item_type, description, quantity, unit_amount, unit_label, supplied_by) SELECT ?, booking_id, service_id, item_type, description, quantity, unit_amount, unit_label, supplied_by FROM booking_quotation_items WHERE quotation_id = ?")->execute([$qidExp, $qidExpV1]);
    $pdo->prepare("UPDATE booking_quotations SET status = 'offered' WHERE id = ?")->execute([$qidExp]);
    c3login($fx['customer'], 'customer');
    c3reject(fn() => $svc->accept($bidExp, $qidExp), 'Expired quotation rejected', 'expired');

    $bidRej = c3request($svc, $fx, '13:00', 8);
    $qidRej = c3offer($svc, $fx, $bidRej, 60, '+2 days');
    c3login($fx['customer'], 'customer');
    $svc->respond($bidRej, $qidRej, 'reject', 'Too expensive');
    c3reject(fn() => $svc->accept($bidRej, $qidRej), 'Rejected quotation cannot be accepted', 'active offered quotation');

    $bidDecl = c3request($svc, $fx, '15:00', 8);
    $qidDecl = c3offer($svc, $fx, $bidDecl, 60, '+2 days');
    $pdo->prepare("DELETE FROM customer_declarations WHERE user_id = ?")->execute([$fx['customer']]);
    c3login($fx['customer'], 'customer');
    c3reject(fn() => $svc->accept($bidDecl, $qidDecl), 'Missing customer declaration rejected', 'declarations');
    saveCustomerDeclarations($pdo, $fx['customer'], ['adult_declared' => true, 'terms_accepted' => true, 'safety_accepted' => true]);

    $bidElig = c3request($svc, $fx, '10:00', 11);
    $qidElig = c3offer($svc, $fx, $bidElig, 60, '+2 days');
    $pdo->prepare("UPDATE worker_certifications SET status = 'expired' WHERE worker_id = ?")->execute([$fx['profile']]);
    c3login($fx['customer'], 'customer');
    c3reject(fn() => $svc->accept($bidElig, $qidElig), 'Revoked/expired worker certification blocks acceptance', 'eligible');
    $pdo->prepare("UPDATE worker_certifications SET status = 'approved' WHERE worker_id = ?")->execute([$fx['profile']]);

    // 1c2. Tampered total, missing labor coverage, and invalid service association rejected on accept()
    $bidTamper = c3request($svc, $fx, '10:00', 11);
    $day11 = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+11 days')->format('Y-m-d');
    $expTamper = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+12 hours')->format('Y-m-d H:i:s');
    // Missing labor coverage (only 1 of 2 requested services)
    $pdo->prepare("INSERT INTO booking_quotations (booking_id, customer_id, worker_id, booking_model, version, status, total_amount, estimated_duration_minutes, proposed_scheduled_at, expires_at) VALUES (?, ?, ?, 'specific_quote', 1, 'draft', 500.00, 60, ?, ?)")
        ->execute([$bidTamper, $fx['customer'], $fx['worker'], $day11 . ' 10:00:00', $expTamper]);
    $qidMissingLabor = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO booking_quotation_items (quotation_id, booking_id, service_id, item_type, description, quantity, unit_amount, unit_label, supplied_by) VALUES (?, ?, ?, 'labor', 'Only service 1', 1.000, 500.00, 'Job', 'worker')")
        ->execute([$qidMissingLabor, $bidTamper, $fx['services'][0]]);
    $pdo->prepare("UPDATE booking_quotations SET status = 'offered' WHERE id = ?")->execute([$qidMissingLabor]);
    c3login($fx['customer'], 'customer');
    c3reject(fn() => $svc->accept($bidTamper, $qidMissingLabor), 'Quotation missing labor coverage for requested service rejected', 'every requested service');

    // Tampered total_amount (item sum 500 + 350 = 850 != 999.00)
    $pdo->prepare("UPDATE booking_quotations SET status = 'withdrawn' WHERE id = ?")->execute([$qidMissingLabor]);
    $pdo->prepare("INSERT INTO booking_quotations (booking_id, customer_id, worker_id, booking_model, version, status, total_amount, estimated_duration_minutes, proposed_scheduled_at, expires_at) VALUES (?, ?, ?, 'specific_quote', 2, 'draft', 999.00, 60, ?, ?)")
        ->execute([$bidTamper, $fx['customer'], $fx['worker'], $day11 . ' 10:00:00', $expTamper]);
    $qidBadTotal = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO booking_quotation_items (quotation_id, booking_id, service_id, item_type, description, quantity, unit_amount, unit_label, supplied_by) VALUES (?, ?, ?, 'labor', 'Service 1', 1.000, 500.00, 'Job', 'worker'), (?, ?, ?, 'labor', 'Service 2', 1.000, 350.00, 'Job', 'worker')")
        ->execute([$qidBadTotal, $bidTamper, $fx['services'][0], $qidBadTotal, $bidTamper, $fx['services'][1]]);
    $pdo->prepare("UPDATE booking_quotations SET status = 'offered' WHERE id = ?")->execute([$qidBadTotal]);
    c3reject(fn() => $svc->accept($bidTamper, $qidBadTotal), 'Quotation with tampered total_amount rejected', 'does not match itemized amounts');

    // Invalid/unrequested service association
    $otherSvc = (int)$pdo->query("SELECT id FROM service_catalog WHERE id NOT IN (" . implode(',', $fx['services']) . ") ORDER BY id ASC LIMIT 1")->fetchColumn();
    if ($otherSvc > 0) {
        $pdo->prepare("UPDATE booking_quotations SET status = 'withdrawn' WHERE id = ?")->execute([$qidBadTotal]);
        $pdo->prepare("INSERT INTO booking_quotations (booking_id, customer_id, worker_id, booking_model, version, status, total_amount, estimated_duration_minutes, proposed_scheduled_at, expires_at) VALUES (?, ?, ?, 'specific_quote', 3, 'draft', 850.00, 60, ?, ?)")
            ->execute([$bidTamper, $fx['customer'], $fx['worker'], $day11 . ' 10:00:00', $expTamper]);
        $qidBadSvc = (int)$pdo->lastInsertId();
        c3reject(
            fn() => $pdo->prepare("INSERT INTO booking_quotation_items (quotation_id, booking_id, service_id, item_type, description, quantity, unit_amount, unit_label, supplied_by) VALUES (?, ?, ?, 'labor', 'Unrequested', 1.000, 500.00, 'Job', 'worker')")
                ->execute([$qidBadSvc, $bidTamper, $otherSvc]),
            'Database FK rejects unrequested service_id in booking_quotation_items',
            'fk_3a_item_requested'
        );
    }

    // 1d. Mixed legacy + specific-quotation conflicts (First Confirmed, First Reserved)
    $day9 = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+9 days')->format('Y-m-d');
    $stmtLeg = $pdo->prepare("INSERT INTO bookings (customer_id, worker_id, category_id, booking_model, status, scheduled_at, estimated_duration_hours, hourly_rate_snapshot, estimated_labor_cost, address, lat, lng) VALUES (?, ?, ?, 'legacy_hourly', 'pending', ?, 2, 450.00, 900.00, '123 Lacson St', 10.6765, 122.9509)");
    $stmtLeg->execute([$fx['otherCustomer'], $fx['worker'], $fx['catId'], $day9 . ' 10:00:00']);
    $legacyBid = (int)$pdo->lastInsertId();

    $bidPendingQuote = c3request($svc, $fx, '10:00', 9);
    $qidPendingQuote = c3offer($svc, $fx, $bidPendingQuote, 60, '+2 days');

    $bidWinner = c3request($svc, $fx, '10:00', 9);
    $qidWinner = c3offer($svc, $fx, $bidWinner, 90, '+2 days');
    c3login($fx['customer'], 'customer');
    $svc->accept($bidWinner, $qidWinner);

    $legStatus = (string)$pdo->query("SELECT status FROM bookings WHERE id = {$legacyBid}")->fetchColumn();
    $pqStatus = (string)$pdo->query("SELECT status FROM bookings WHERE id = {$bidPendingQuote}")->fetchColumn();
    $pqNotif = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$fx['customer']} AND title LIKE '%conflict%'")->fetchColumn();
    c3check($legStatus === 'unavailable_conflict', 'Confirming specific-quote marks conflicting legacy pending offer as unavailable_conflict');
    c3check($pqStatus === 'quotation_pending', 'Confirming specific-quote keeps conflicting quotation_pending request open');
    c3check($pqNotif >= 1, 'Conflicting quotation_pending participant receives conflict notification');

    // Actual legacy BookingService::accept() triggers conflict notification for specific_quote whose proposed_scheduled_at differs from original scheduled_at
    $day10 = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+10 days')->format('Y-m-d');
    $bidDiffTime = c3request($svc, $fx, '08:00', 10);
    $qidDiffTime = c3offer($svc, $fx, $bidDiffTime, 60, '+2 days', $day10 . ' 13:00:00');
    $stmtLeg2 = $pdo->prepare("INSERT INTO bookings (customer_id, worker_id, category_id, booking_model, status, scheduled_at, estimated_duration_hours, hourly_rate_snapshot, estimated_labor_cost, address, lat, lng) VALUES (?, ?, ?, 'legacy_hourly', 'pending', ?, 2, 450.00, 900.00, '123 Lacson St', 10.6765, 122.9509)");
    $stmtLeg2->execute([$fx['otherCustomer'], $fx['worker'], $fx['catId'], $day10 . ' 13:00:00']);
    $legacyBid2 = (int)$pdo->lastInsertId();
    $legRow2 = $pdo->query("SELECT * FROM bookings WHERE id = {$legacyBid2}")->fetch(PDO::FETCH_ASSOC);
    c3login($fx['worker'], 'worker');
    $bsvc = new BookingService($pdo, $fx['worker'], 'worker');
    $bsvc->accept($legRow2);
    $diffNotif = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$fx['customer']} AND dedupe_key = 'booking:{$bidDiffTime}:quote_conflict:customer:{$legacyBid2}'")->fetchColumn();
    $diffStatus = (string)$pdo->query("SELECT status FROM bookings WHERE id = {$bidDiffTime}")->fetchColumn();
    c3check($diffNotif === 1 && $diffStatus === 'quotation_pending', 'Actual legacy BookingService::accept() notifies specific_quote conflicting at proposed_scheduled_at while keeping it quotation_pending');
    c3login($fx['customer'], 'customer');
    c3reject(fn() => $svc->accept($bidDiffTime, $qidDiffTime), 'Confirmed legacy booking blocks conflicting quotation acceptance', 'conflicting appointment');

    $pdo->rollBack();

    // 2. Committed-fixture tests: Subprocess HTTP handler + Genuine Two-Process Concurrency
    $pdo->beginTransaction();
    $fx = c3fixture($pdo);
    $bidHttp = c3request($svc, $fx, '10:00', 3);
    $qidHttp = c3offer($svc, $fx, $bidHttp, 90, '+2 days');
    $bidConc1 = c3request($svc, $fx, '10:00', 4);
    $qidConc1 = c3offer($svc, $fx, $bidConc1, 90, '+2 days');
    $bidConc2 = c3request($svc, $fx, '10:00', 4);
    $qidConc2 = c3offer($svc, $fx, $bidConc2, 60, '+2 days');
    $bidDup = c3request($svc, $fx, '10:00', 5);
    $qidDup = c3offer($svc, $fx, $bidDup, 60, '+2 days');
    $bidNonOv1 = c3request($svc, $fx, '10:00', 6);
    $qidNonOv1 = c3offer($svc, $fx, $bidNonOv1, 60, '+2 days');
    $bidNonOv2 = c3request($svc, $fx, '15:00', 6);
    $qidNonOv2 = c3offer($svc, $fx, $bidNonOv2, 60, '+2 days');
    $dayMix = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+7 days')->format('Y-m-d');
    $stmtLegMix = $pdo->prepare("INSERT INTO bookings (customer_id, worker_id, category_id, booking_model, status, scheduled_at, estimated_duration_hours, hourly_rate_snapshot, estimated_labor_cost, address, lat, lng) VALUES (?, ?, ?, 'legacy_hourly', 'pending', ?, 2, 450.00, 900.00, '123 Lacson St', 10.6765, 122.9509)");
    $stmtLegMix->execute([$fx['otherCustomer'], $fx['worker'], $fx['catId'], $dayMix . ' 10:00:00']);
    $bidMixLeg = (int)$pdo->lastInsertId();
    $bidMixQuote = c3request($svc, $fx, '10:00', 7);
    $qidMixQuote = c3offer($svc, $fx, $bidMixQuote, 60, '+2 days');
    $createdBids = [$bidHttp, $bidConc1, $bidConc2, $bidDup, $bidNonOv1, $bidNonOv2, $bidMixLeg, $bidMixQuote];
    $pdo->commit();

    try {
        // 2a. HTTP GET before acceptance
        [$c, $html] = c3sub('get', $fx['customer'], 'customer', $bidHttp);
        c3check($c === 0 && str_contains($html, 'Accept quotation and reserve appointment'), 'HTTP GET renders customer acceptance form for offered quotation');

        // 2b. HTTP POST bad CSRF rejected
        [$c, $html] = c3sub('bad_csrf', $fx['customer'], 'customer', $bidHttp, $qidHttp);
        $stillPending = (string)$pdo->query("SELECT status FROM bookings WHERE id = {$bidHttp}")->fetchColumn();
        c3check(!str_contains($html, 'Quotation accepted') && $stillPending === 'quotation_pending', 'HTTP POST rejects invalid CSRF token without accepting quotation');

        // 2c. HTTP POST valid acceptance
        [$c, $html] = c3sub('accept', $fx['customer'], 'customer', $bidHttp, $qidHttp);
        $bAfterHttp = $pdo->query("SELECT status, accepted_quotation_id FROM bookings WHERE id = {$bidHttp}")->fetch(PDO::FETCH_ASSOC);
        [$cGet, $htmlGet] = c3sub('get', $fx['customer'], 'customer', $bidHttp);
        c3check($c === 0 && $bAfterHttp['status'] === 'accepted' && (int)$bAfterHttp['accepted_quotation_id'] === $qidHttp, 'HTTP POST action=accept confirms quotation and reserves appointment');
        c3check($cGet === 0 && str_contains($htmlGet, 'Appointment reserved at') && str_contains($htmlGet, 'Accepted quotation #' . $qidHttp), 'HTTP GET displays reservation banner after acceptance');

        // 2d. Genuine two-process concurrency test on overlapping 10:00 Day+13 quotations
        [$r1, $r2] = c3concurrent(
            ['quote_accept', (string)$fx['customer'], (string)$bidConc1, (string)$qidConc1],
            ['quote_accept', (string)$fx['customer'], (string)$bidConc2, (string)$qidConc2]
        );
        $successes = ($r1['code'] === 0 ? 1 : 0) + ($r2['code'] === 0 ? 1 : 0);
        $failures = ($r1['code'] !== 0 ? 1 : 0) + ($r2['code'] !== 0 ? 1 : 0);
        c3check($successes === 1 && $failures === 1, "Two concurrent accept() processes: exactly 1 succeeded and 1 failed ({$r1['out']} | {$r2['out']})");
        $errOut = $r1['code'] !== 0 ? $r1['out'] : $r2['out'];
        c3check(str_contains($errOut, 'conflicting appointment'), 'Losing concurrent process failed with conflict message');

        $st1 = (string)$pdo->query("SELECT status FROM bookings WHERE id = {$bidConc1}")->fetchColumn();
        $st2 = (string)$pdo->query("SELECT status FROM bookings WHERE id = {$bidConc2}")->fetchColumn();
        $acceptedCount = ($st1 === 'accepted' ? 1 : 0) + ($st2 === 'accepted' ? 1 : 0);
        $pendingCount = ($st1 === 'quotation_pending' ? 1 : 0) + ($st2 === 'quotation_pending' ? 1 : 0);
        c3check($acceptedCount === 1 && $pendingCount === 1, 'Database holds 1 accepted and 1 quotation_pending booking after concurrent race');

        // 2e. Concurrent duplicate approval of the exact same quotation
        [$d1, $d2] = c3concurrent(
            ['quote_accept', (string)$fx['customer'], (string)$bidDup, (string)$qidDup],
            ['quote_accept', (string)$fx['customer'], (string)$bidDup, (string)$qidDup]
        );
        $dupHist = (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id = {$bidDup} AND to_status = 'accepted'")->fetchColumn();
        $dupNotif = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE dedupe_key = 'quotation:{$qidDup}:accepted'")->fetchColumn();
        c3check($d1['code'] === 0 && $d2['code'] === 0 && $dupHist === 1 && $dupNotif === 1, 'Concurrent duplicate approval of same quotation succeeds idempotently with 1 history row and 1 notification');

        // 2f. Concurrent non-overlapping reservations both succeed
        [$n1, $n2] = c3concurrent(
            ['quote_accept', (string)$fx['customer'], (string)$bidNonOv1, (string)$qidNonOv1],
            ['quote_accept', (string)$fx['customer'], (string)$bidNonOv2, (string)$qidNonOv2]
        );
        $n1St = (string)$pdo->query("SELECT status FROM bookings WHERE id = {$bidNonOv1}")->fetchColumn();
        $n2St = (string)$pdo->query("SELECT status FROM bookings WHERE id = {$bidNonOv2}")->fetchColumn();
        c3check($n1['code'] === 0 && $n2['code'] === 0 && $n1St === 'accepted' && $n2St === 'accepted', 'Concurrent non-overlapping reservations both succeed');

        // 2g. Concurrent mixed-model (legacy BookingService::accept vs QuotationRequestService::accept) on overlapping 10:00 Day+16
        [$m1, $m2] = c3concurrent(
            ['legacy_accept', (string)$fx['worker'], (string)$bidMixLeg, '0'],
            ['quote_accept', (string)$fx['customer'], (string)$bidMixQuote, (string)$qidMixQuote]
        );
        $mixSuccesses = ($m1['code'] === 0 ? 1 : 0) + ($m2['code'] === 0 ? 1 : 0);
        $mixFailures = ($m1['code'] !== 0 ? 1 : 0) + ($m2['code'] !== 0 ? 1 : 0);
        c3check($mixSuccesses === 1 && $mixFailures === 1, "Concurrent mixed legacy vs quote acceptance: exactly 1 succeeded and 1 failed ({$m1['out']} | {$m2['out']})");
    } finally {
        if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test') {
            throw new RuntimeException('Refusing cleanup outside skilledworker_backupdb_test');
        }
        $in = implode(',', array_map('intval', $createdBids));
        $qids = $pdo->query("SELECT id FROM booking_quotations WHERE booking_id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN);
        $pdo->exec('DROP TRIGGER IF EXISTS trg_3a_item_delete');
        $pdo->exec('DROP TRIGGER IF EXISTS trg_3a_quote_delete');
        $pdo->exec('DROP TRIGGER IF EXISTS trg_3d_qsvc_delete');
        try {
            $pdo->exec("UPDATE bookings SET status = IF(booking_model='specific_quote','quotation_pending','pending'), accepted_quotation_id = NULL, reservation_confirmed_at = NULL WHERE id IN ({$in})");
            $pdo->exec("DELETE FROM booking_status_history WHERE booking_id IN ({$in})");
            if ($qids) {
                $qin = implode(',', array_map('intval', $qids));
                $pdo->exec("DELETE FROM booking_quotation_services WHERE quotation_id IN ({$qin})");
                $pdo->exec("DELETE FROM booking_quotation_items WHERE quotation_id IN ({$qin})");
            }
            $pdo->exec("DELETE FROM booking_quotations WHERE booking_id IN ({$in})");
            $pdo->exec("DELETE FROM booking_requested_services WHERE booking_id IN ({$in})");
            $pdo->exec("DELETE FROM bookings WHERE id IN ({$in})");
        } finally {
            $pdo->exec("CREATE TRIGGER trg_3a_item_delete BEFORE DELETE ON booking_quotation_items FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20);  SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF; END");
            $pdo->exec("CREATE TRIGGER trg_3a_quote_delete BEFORE DELETE ON booking_quotations FOR EACH ROW\nBEGIN\n IF OLD.status<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation history cannot be deleted.'; END IF;\nEND");
            $pdo->exec("CREATE TRIGGER trg_3d_qsvc_delete BEFORE DELETE ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots cannot be deleted.'; END IF; END");
        }

        $userIds = implode(',', array_map('intval', [$fx['customer'], $fx['worker'], $fx['otherWorker'], $fx['otherCustomer'], $fx['admin']]));
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ({$userIds})");
        $pdo->exec("DELETE FROM worker_specific_service_credentials WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_specific_services WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_certifications WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_schedule WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_services WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_profiles WHERE id = {$fx['profile']}");
        $pdo->exec("DELETE FROM customer_declarations WHERE user_id IN ({$userIds})");
        $pdo->exec("DELETE FROM users WHERE id IN ({$userIds})");
    }
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$devAfter = c3snapshot($devPdo);
$testAfter = c3snapshot($pdo);
c3check($devBefore === $devAfter, 'Development database skilledworker_backupdb remained 100% untouched');
c3check($testBefore === $testAfter, 'Test database skilledworker_backupdb_test restored to exact pre-test row hashes');
echo "ALL PHASE 3C CHECKS PASSED\n";
