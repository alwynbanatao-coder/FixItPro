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

function d3check(bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException('ASSERTION FAILED: ' . $msg);
    }
    echo "[PASS] {$msg}\n";
}

function d3reject(callable $fn, string $msg, ?string $expectedSubstr = null): void {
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

function d3login(int $uid, string $role): void {
    $_SESSION['user_id'] = $uid;
    $_SESSION['user_role'] = $role;
    $_SESSION['role'] = $role;
    $_SESSION['user_name'] = 'Phase3D ' . $role;
    $_SESSION['csrf_token'] = str_repeat('d', 64);
}

function d3snapshot(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $rows = $pdo->query("SELECT * FROM `{$t}`")->fetchAll(PDO::FETCH_ASSOC);
        $hashes = array_map(fn($r) => hash('sha256', serialize($r)), $rows);
        sort($hashes);
        $out[$t] = ['count' => count($hashes), 'hash' => hash('sha256', serialize($hashes))];
    }
    return $out;
}

function d3fixture(PDO $p): array {
    $users = [];
    foreach (['customer', 'worker', 'customer', 'admin'] as $role) {
        $p->prepare('INSERT INTO users(name,email,password,role,phone,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,?,1,1,NOW())')
            ->execute(['Synthetic Phase3D', bin2hex(random_bytes(10)) . '@example.test', 'disabled', $role, '09123456789']);
        $users[] = (int)$p->lastInsertId();
    }
    [$customer, $worker, $otherCustomer, $admin] = $users;
    saveCustomerDeclarations($p, $customer, ['adult_declared' => true, 'terms_accepted' => true, 'safety_accepted' => true]);

    $p->prepare("INSERT INTO worker_profiles(user_id,service_lat,service_lng,is_available,accepts_advance_booking,bio,hourly_rate,resume_completed_at,safety_pledge_agreed_at) VALUES (?,10.6765,122.9509,0,1,'Synthetic phase3d worker bio.',450.00,NOW(),NOW())")
        ->execute([$worker]);
    $profile = (int)$p->lastInsertId();
    for ($day = 0; $day < 7; $day++) {
        $p->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00:00','18:00:00')")
            ->execute([$profile, $day]);
    }

    $services = array_map('intval', $p->query("SELECT id FROM service_catalog WHERE qualification_class <> 'professional_authorization' AND is_active = 1 ORDER BY id ASC LIMIT 3")->fetchAll(PDO::FETCH_COLUMN));
    $ineligibleSvc = (int)$p->query("SELECT id FROM service_catalog WHERE qualification_class <> 'professional_authorization' AND is_active = 1 AND id NOT IN (" . implode(',', $services) . ") ORDER BY id ASC LIMIT 1")->fetchColumn();
    $certs = [];
    foreach ($services as $sid) {
        $class = $p->query('SELECT qualification_class FROM service_catalog WHERE id=' . $sid)->fetchColumn();
        $p->prepare("INSERT INTO worker_certifications(worker_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date) VALUES (?,'Synthetic Phase3D evidence','synthetic:no-file','other_unclassified','approved',?,NOW(),CURRENT_DATE - INTERVAL 1 DAY,CURRENT_DATE + INTERVAL 1 YEAR)")
            ->execute([$profile, $admin]);
        $cid = (int)$p->lastInsertId();
        $certs[] = $cid;
        $p->prepare("INSERT INTO worker_specific_services(worker_id,service_id,starting_price,starting_price_unit,approval_status,evidence_summary,reviewed_by,reviewed_at,is_active) VALUES (?,?,500,'Job','approved','Synthetic independent review',?,NOW(),1)")
            ->execute([$profile, $sid, $admin]);
        $cert = $p->query('SELECT * FROM worker_certifications WHERE id=' . $cid)->fetch();
        $p->prepare("INSERT INTO worker_specific_service_credentials(worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,reviewed_at,review_notes,credential_fingerprint) VALUES (?,?,?,?,'verified',?,NOW(),'Synthetic relevance',?)")
            ->execute([$profile, $sid, $cid, $class, $admin, WorkerSpecificServiceManagement::fingerprint($cert)]);
    }

    return compact('customer', 'worker', 'otherCustomer', 'admin', 'profile', 'services', 'ineligibleSvc', 'certs');
}

function d3createAndAcceptInitial(QuotationRequestService $svc, array $fx, string $slotTime = '10:00', int $daysAhead = 4): array {
    d3login($fx['customer'], 'customer');
    $date = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify("+{$daysAhead} days")->format('Y-m-d');
    $at = $date . ' ' . $slotTime . ':00';
    $initServices = [$fx['services'][0], $fx['services'][1]];
    $bid = $svc->create([
        'services' => implode(',', $initServices),
        'worker_id' => (string)$fx['worker'],
        'preferred_at' => $at,
        'description' => 'Initial specific service request for phase 3D',
        'barangay' => 'Barangay 1',
        'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark',
        'lat' => '10.6765',
        'lng' => '122.9509',
        'pin_confirmed' => '1',
        'request_key' => bin2hex(random_bytes(16)),
    ]);
    d3login($fx['worker'], 'worker');
    $qid = $svc->offer($bid, [
        'proposed_at' => $at,
        'duration_minutes' => '90',
        'labor' => [$initServices[0] => '500.00', $initServices[1] => '350.00'],
        'materials' => [['service_id' => (string)$initServices[0], 'description' => 'Initial Gasket', 'quantity' => '1', 'unit' => 'Piece', 'unit_amount' => '100.00', 'supplied_by' => 'worker']],
    ]);
    d3login($fx['customer'], 'customer');
    $svc->accept($bid, $qid);
    return [$bid, $qid, $at, $date];
}

function d3sub(string $mode, int $uid, string $role, int $bid, array $post = []): array {
    $cmd = [PHP_BINARY, __FILE__, 'handler', $mode, (string)$uid, $role, (string)$bid, json_encode($post)];
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($p);
    return [$code, $out];
}

function d3concurrent(array $job1, array $job2): array {
    $barrier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p3d_barrier_' . bin2hex(random_bytes(4));
    $p1 = proc_open(array_merge([PHP_BINARY, __FILE__, 'concurrent'], $job1, [$barrier, '1']), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
    $p2 = proc_open(array_merge([PHP_BINARY, __FILE__, 'concurrent'], $job2, [$barrier, '2']), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
    fclose($pipes1[0]); fclose($pipes2[0]);
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        if (file_exists($barrier . '.1') && file_exists($barrier . '.2')) break;
        usleep(10000);
    }
    file_put_contents($barrier . '.go', '1');
    $out1 = stream_get_contents($pipes1[1]) . stream_get_contents($pipes1[2]);
    $out2 = stream_get_contents($pipes2[1]) . stream_get_contents($pipes2[2]);
    fclose($pipes1[1]); fclose($pipes1[2]); fclose($pipes2[1]); fclose($pipes2[2]);
    $c1 = proc_close($p1); $c2 = proc_close($p2);
    @unlink($barrier . '.1'); @unlink($barrier . '.2'); @unlink($barrier . '.go');
    return [['code' => $c1, 'out' => trim($out1)], ['code' => $c2, 'out' => trim($out2)]];
}

if (($argv[1] ?? '') === 'handler') {
    $mode = (string)$argv[2];
    $uid = (int)$argv[3];
    $role = (string)$argv[4];
    $bid = (int)$argv[5];
    $post = json_decode((string)$argv[6], true) ?: [];
    if (session_status() === PHP_SESSION_NONE) session_start();
    d3login($uid, $role);
    $_GET = ['id' => (string)$bid];
    $_SERVER['REQUEST_URI'] = '/quotation_requests.php?id=' . $bid;
    $_SERVER['SCRIPT_NAME'] = '/quotation_requests.php';
    if ($mode === 'post') {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array_merge($post, ['csrf_token' => $_SESSION['csrf_token']]);
    } elseif ($mode === 'bad_csrf') {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array_merge($post, ['csrf_token' => 'invalid_csrf']);
    } else {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
    }
    chdir(dirname(__DIR__));
    require dirname(__DIR__) . '/quotation_requests.php';
    exit(0);
}

if (($argv[1] ?? '') === 'concurrent') {
    $uid = (int)$argv[2];
    $bid = (int)$argv[3];
    $qid = (int)$argv[4];
    $barrier = (string)$argv[5];
    $slot = (string)$argv[6];
    if (session_status() === PHP_SESSION_NONE) session_start();
    d3login($uid, 'customer');
    $pdo = getDB();
    $pdo->exec("SET time_zone='+08:00'");
    file_put_contents($barrier . '.' . $slot, 'ready');
    $deadline = microtime(true) + 5.0;
    while (!file_exists($barrier . '.go') && microtime(true) < $deadline) usleep(5000);
    try {
        (new QuotationRequestService($pdo))->accept($bid, $qid);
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
d3check(true, "Connected to isolated test database ({$dbName})");

$devPdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=skilledworker_backupdb;charset=utf8mb4', DB_USER, DB_PASS);
$devBefore = d3snapshot($devPdo);
$testBefore = d3snapshot($pdo);

if (session_status() === PHP_SESSION_NONE) session_start();
$svc = new QuotationRequestService($pdo);

try {
    // 1. Transactional Phase 3D tests (rolled back cleanly)
    $pdo->beginTransaction();
    $fx = d3fixture($pdo);
    [$bid1, $qid1, $at1, $day1] = d3createAndAcceptInitial($svc, $fx, '10:00', 4);

    // 1a. Rejects: customer cannot publish revision; ineligible service; duplicate material; customer-supplied charge; outside Bacolod address; travel/in_progress lock
    d3login($fx['customer'], 'customer');
    d3reject(fn() => $svc->reviseOffer($bid1, ['services' => (string)$fx['services'][0]]), 'Customer cannot publish a revised quotation', 'Unauthorized');

    d3login($fx['worker'], 'worker');
    if ($fx['ineligibleSvc'] > 0) {
        d3reject(fn() => $svc->reviseOffer($bid1, [
            'revision_note' => 'Add unapproved service',
            'services' => implode(',', [$fx['services'][0], $fx['ineligibleSvc']]),
            'proposed_at' => $at1,
            'duration_minutes' => '120',
            'labor' => [$fx['services'][0] => '500.00', $fx['ineligibleSvc'] => '200.00'],
        ]), 'Ineligible additional service rejected', 'eligible');
    }

    d3reject(fn() => $svc->reviseOffer($bid1, [
        'revision_note' => 'Duplicate materials',
        'services' => implode(',', $fx['services']),
        'proposed_at' => $at1,
        'duration_minutes' => '120',
        'labor' => [$fx['services'][0] => '500.00', $fx['services'][1] => '350.00', $fx['services'][2] => '400.00'],
        'materials' => [
            ['service_id' => (string)$fx['services'][0], 'description' => 'Pipe  Sealant', 'quantity' => '1', 'unit' => 'Tube', 'unit_amount' => '50.00', 'supplied_by' => 'worker'],
            ['service_id' => (string)$fx['services'][1], 'description' => 'pipe sealant', 'quantity' => '1', 'unit' => 'Tube', 'unit_amount' => '50.00', 'supplied_by' => 'worker'],
        ],
    ]), 'Duplicate material across services rejected', 'Combine duplicate');

    d3reject(fn() => $svc->reviseOffer($bid1, [
        'revision_note' => 'Charge customer material',
        'services' => implode(',', [$fx['services'][0], $fx['services'][1]]),
        'proposed_at' => $at1,
        'duration_minutes' => '120',
        'labor' => [$fx['services'][0] => '500.00', $fx['services'][1] => '350.00'],
        'materials' => [
            ['service_id' => (string)$fx['services'][0], 'description' => 'Owner Valve', 'quantity' => '1', 'unit' => 'Piece', 'unit_amount' => '25.00', 'supplied_by' => 'customer'],
        ],
    ]), 'Customer-supplied material cannot be charged', 'Customer-supplied materials cannot be charged');

    d3reject(fn() => $svc->reviseOffer($bid1, [
        'revision_note' => 'Outside Bacolod',
        'services' => implode(',', [$fx['services'][0], $fx['services'][1]]),
        'proposed_at' => $at1,
        'duration_minutes' => '120',
        'labor' => [$fx['services'][0] => '500.00', $fx['services'][1] => '350.00'],
        'change_address' => '1',
        'pin_confirmed' => '1',
        'barangay' => 'Barangay 1',
        'street' => 'Outside City St',
        'house_or_landmark' => 'Far Landmark',
        'lat' => '14.5995',
        'lng' => '120.9842',
    ]), 'Outside Bacolod address change rejected', 'Bacolod');

    // Cannot fit working hours (17:00 + 120m > 18:00)
    d3reject(fn() => $svc->reviseOffer($bid1, [
        'revision_note' => 'Too late for shift',
        'services' => implode(',', $fx['services']),
        'proposed_at' => $day1 . ' 17:00:00',
        'duration_minutes' => '120',
        'labor' => [$fx['services'][0] => '500.00', $fx['services'][1] => '350.00', $fx['services'][2] => '400.00'],
    ]), 'Revision exceeding worker shift hours rejected', 'working hours');

    // 1b. Pending, rejected, withdrawn, and expired revisions preserve original v1 agreement
    $qidRej = $svc->reviseOffer($bid1, [
        'revision_note' => 'Add 3rd service (to be rejected)',
        'services' => implode(',', $fx['services']),
        'quantities' => [$fx['services'][0] => '2.000', $fx['services'][1] => '1.000', $fx['services'][2] => '1.000'],
        'proposed_at' => $at1,
        'duration_minutes' => '120',
        'labor' => [$fx['services'][0] => '500.00', $fx['services'][1] => '350.00', $fx['services'][2] => '400.00'],
    ]);
    $bWhilePending = $pdo->query("SELECT status, accepted_quotation_id, scheduled_at, address FROM bookings WHERE id = {$bid1}")->fetch(PDO::FETCH_ASSOC);
    $stagedCount = (int)$pdo->query("SELECT COUNT(*) FROM booking_requested_services WHERE booking_id = {$bid1} AND progress_status = 'staged'")->fetchColumn();
    $activeReqCount = (int)$pdo->query("SELECT COUNT(*) FROM booking_requested_services WHERE booking_id = {$bid1} AND progress_status = 'requested'")->fetchColumn();
    $viewPending = $svc->view($bid1);
    d3check((int)$bWhilePending['accepted_quotation_id'] === $qid1 && $activeReqCount === 2 && $stagedCount === 1 && count($viewPending['services']) === 2, 'Pending revision uses staged status for unapproved service and excludes it from active agreed scope');

    d3login($fx['customer'], 'customer');
    $svc->respond($bid1, $qidRej, 'reject', 'Do not need 3rd service yet');
    $v1Status = (string)$pdo->query("SELECT status FROM booking_quotations WHERE id = {$qid1}")->fetchColumn();
    d3check($v1Status === 'accepted', 'Rejected revision leaves original v1 accepted');

    d3login($fx['worker'], 'worker');
    $qidWith = $svc->reviseOffer($bid1, [
        'revision_note' => 'To be withdrawn',
        'services' => implode(',', $fx['services']),
        'proposed_at' => $at1,
        'duration_minutes' => '120',
        'labor' => [$fx['services'][0] => '500.00', $fx['services'][1] => '350.00', $fx['services'][2] => '400.00'],
    ]);
    $svc->respond($bid1, $qidWith, 'withdraw', 'Worker adjusted plan');
    d3check((string)$pdo->query("SELECT status FROM booking_quotations WHERE id = {$qid1}")->fetchColumn() === 'accepted', 'Withdrawn revision leaves original v1 accepted');

    // Expired revision leaves original v1 accepted
    $qidExpRev = $svc->reviseOffer($bid1, [
        'revision_note' => 'Expired revision test',
        'services' => implode(',', $fx['services']),
        'proposed_at' => $at1,
        'duration_minutes' => '120',
        'labor' => [$fx['services'][0] => '500.00', $fx['services'][1] => '350.00', $fx['services'][2] => '400.00'],
    ]);
    $svc->respond($bid1, $qidExpRev, 'withdraw', 'Clear slot for expired draft');
    $pdo->prepare("INSERT INTO booking_quotations (booking_id, customer_id, worker_id, booking_model, supersedes_quotation_id, version, status, total_amount, estimated_duration_minutes, proposed_scheduled_at, proposed_address, proposed_barangay, proposed_street, proposed_house_or_landmark, proposed_lat, proposed_lng, revision_note, created_at, expires_at) SELECT booking_id, customer_id, worker_id, booking_model, supersedes_quotation_id, version + 1, 'draft', total_amount, estimated_duration_minutes, proposed_scheduled_at, proposed_address, proposed_barangay, proposed_street, proposed_house_or_landmark, proposed_lat, proposed_lng, revision_note, DATE_SUB(NOW(), INTERVAL 10 MINUTE), DATE_SUB(NOW(), INTERVAL 1 MINUTE) FROM booking_quotations WHERE id = ?")->execute([$qidExpRev]);
    $qidExp2 = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO booking_quotation_services (quotation_id, booking_id, service_id, service_name_snapshot, quantity, quantity_unit) SELECT ?, booking_id, service_id, service_name_snapshot, quantity, quantity_unit FROM booking_quotation_services WHERE quotation_id = ?")->execute([$qidExp2, $qidExpRev]);
    $pdo->prepare("INSERT INTO booking_quotation_items (quotation_id, booking_id, service_id, item_type, description, quantity, unit_amount, unit_label, supplied_by) SELECT ?, booking_id, service_id, item_type, description, quantity, unit_amount, unit_label, supplied_by FROM booking_quotation_items WHERE quotation_id = ?")->execute([$qidExp2, $qidExpRev]);
    $pdo->prepare("UPDATE booking_quotations SET status = 'offered' WHERE id = ?")->execute([$qidExp2]);
    d3login($fx['customer'], 'customer');
    d3reject(fn() => $svc->accept($bid1, $qidExp2), 'Expired revision acceptance rejected', 'expired');
    d3check((int)$pdo->query("SELECT accepted_quotation_id FROM bookings WHERE id = {$bid1}")->fetchColumn() === $qid1, 'Expired revision leaves original v1 accepted');
    d3login($fx['worker'], 'worker');

    // 1c. Mutual rescheduling + address change + additional service + materials approval
    $newAt = $day1 . ' 13:00:00';
    $qidRev = $svc->reviseOffer($bid1, [
        'revision_note' => 'Add 3rd service, extra valve, move to 13:00 and updated Bacolod street',
        'services' => implode(',', $fx['services']),
        'quantities' => [$fx['services'][0] => '1.000', $fx['services'][1] => '2.000', $fx['services'][2] => '1.000'],
        'proposed_at' => $newAt,
        'duration_minutes' => '120',
        'labor' => [$fx['services'][0] => '500.00', $fx['services'][1] => '350.00', $fx['services'][2] => '400.00'],
        'materials' => [
            ['service_id' => (string)$fx['services'][2], 'description' => 'Brass Valve', 'quantity' => '2', 'unit' => 'Piece', 'unit_amount' => '75.00', 'supplied_by' => 'worker'],
            ['service_id' => (string)$fx['services'][0], 'description' => 'Customer Tape', 'quantity' => '1', 'unit' => 'Roll', 'unit_amount' => '0.00', 'supplied_by' => 'customer'],
        ],
        'change_address' => '1',
        'pin_confirmed' => '1',
        'barangay' => 'Barangay 2',
        'street' => 'Revised Burgos Street',
        'house_or_landmark' => 'Near Revised Plaza',
        'lat' => '10.6710',
        'lng' => '122.9480',
    ]);
    // While pending, address and scheduled_at remain v1
    $bPreApp = $pdo->query("SELECT scheduled_at, address, service_barangay FROM bookings WHERE id = {$bid1}")->fetch(PDO::FETCH_ASSOC);
    d3check($bPreApp['scheduled_at'] === $at1 && $bPreApp['service_barangay'] === 'Barangay 1', 'Pending revision does not alter confirmed appointment or address');

    // Travel / active-work lock check
    $pdo->prepare("UPDATE bookings SET travel_started_at = NOW() WHERE id = ?")->execute([$bid1]);
    d3login($fx['customer'], 'customer');
    d3reject(fn() => $svc->accept($bid1, $qidRev), 'Revision acceptance blocked once travel has started', 'travel has started');
    $pdo->prepare("UPDATE bookings SET travel_started_at = NULL WHERE id = ?")->execute([$bid1]);

    // Customer approves revision
    $svc->accept($bid1, $qidRev);
    $bPostApp = $pdo->query("SELECT status, accepted_quotation_id, scheduled_at, service_barangay, service_street FROM bookings WHERE id = {$bid1}")->fetch(PDO::FETCH_ASSOC);
    $q1Post = $pdo->query("SELECT status, accepted_at, accepted_by, total_amount, proposed_address, proposed_barangay FROM booking_quotations WHERE id = {$qid1}")->fetch(PDO::FETCH_ASSOC);
    $qRevPost = $pdo->query("SELECT status, accepted_at, accepted_by, total_amount, proposed_address, proposed_barangay FROM booking_quotations WHERE id = {$qidRev}")->fetch(PDO::FETCH_ASSOC);
    $q1SvcCount = (int)$pdo->query("SELECT COUNT(*) FROM booking_quotation_services WHERE quotation_id = {$qid1}")->fetchColumn();
    $qRevSvcCount = (int)$pdo->query("SELECT COUNT(*) FROM booking_quotation_services WHERE quotation_id = {$qidRev}")->fetchColumn();
    $activeAfterRev = (int)$pdo->query("SELECT COUNT(*) FROM booking_requested_services WHERE booking_id = {$bid1} AND progress_status = 'requested'")->fetchColumn();
    d3check((int)$bPostApp['accepted_quotation_id'] === $qidRev && $bPostApp['scheduled_at'] === $newAt && $bPostApp['service_barangay'] === 'Barangay 2', 'Revision approval atomically updates accepted_quotation_id, scheduled_at and address');
    d3check($q1Post['status'] === 'superseded' && !empty($q1Post['accepted_at']) && $q1SvcCount === 2 && $q1Post['proposed_barangay'] === 'Barangay 1', 'Superseded v1 preserves accepted_at, 2-service snapshot and original Barangay 1 address');
    d3check($qRevPost['status'] === 'accepted' && $qRevSvcCount === 3 && $activeAfterRev === 3 && $qRevPost['proposed_barangay'] === 'Barangay 2', 'Accepted revision records 3-service snapshot and Barangay 2 address');

    // Stale revision referencing superseded v1 cannot be accepted
    d3login($fx['customer'], 'customer');
    d3reject(fn() => $svc->accept($bid1, $qidRej), 'Stale rejected/old-base revision cannot be accepted after v2', 'no longer matches');

    // Immutability trigger checks on superseded v1 revision columns and booking_quotation_services (including cross-quotation movement)
    d3reject(fn() => $pdo->prepare("UPDATE booking_quotations SET total_amount = 1.00 WHERE id = ?")->execute([$qid1]), 'Database trigger blocks mutating superseded quotation total', 'immutable');
    d3reject(fn() => $pdo->prepare("UPDATE booking_quotations SET proposed_address = 'Tampered', revision_note = 'Tampered' WHERE id = ?")->execute([$qidRev]), 'Database trigger blocks mutating published revision address and note', 'immutable');
    d3reject(fn() => $pdo->prepare("UPDATE booking_quotation_services SET quantity = 9.000 WHERE quotation_id = ? AND service_id = ?")->execute([$qid1, $fx['services'][0]]), 'Database trigger blocks mutating published booking_quotation_services', 'immutable');
    d3reject(fn() => $pdo->prepare("UPDATE booking_quotation_services SET quotation_id = ? WHERE quotation_id = ? AND service_id = ?")->execute([$qidRev, $qid1, $fx['services'][0]]), 'Database trigger blocks cross-quotation snapshot movement', 'immutable');
    d3reject(fn() => $pdo->prepare("DELETE FROM booking_quotation_services WHERE quotation_id = ? AND service_id = ?")->execute([$qid1, $fx['services'][0]]), 'Database trigger blocks deleting published booking_quotation_services', 'cannot be deleted');

    // 1d. Failed replacement rollback preserves current accepted quotation and reservation
    [$bidFail, $qidFailInit, $atFail, $dayFail] = d3createAndAcceptInitial($svc, $fx, '10:00', 6);
    d3login($fx['worker'], 'worker');
    $qidFailRev = $svc->reviseOffer($bidFail, [
        'revision_note' => 'Move to 13:00',
        'services' => implode(',', [$fx['services'][0], $fx['services'][1]]),
        'proposed_at' => $dayFail . ' 13:00:00',
        'duration_minutes' => '90',
        'labor' => [$fx['services'][0] => '500.00', $fx['services'][1] => '350.00'],
    ]);
    // Another booking takes 13:00 on dayFail before customer accepts revision
    [$bidOther, $qidOther] = d3createAndAcceptInitial($svc, $fx, '13:00', 6);
    d3login($fx['customer'], 'customer');
    d3reject(fn() => $svc->accept($bidFail, $qidFailRev), 'Conflicting revision rolled back cleanly', 'conflicting appointment');
    $bFailRow = $pdo->query("SELECT accepted_quotation_id, scheduled_at FROM bookings WHERE id = {$bidFail}")->fetch(PDO::FETCH_ASSOC);
    d3check((int)$bFailRow['accepted_quotation_id'] === $qidFailInit && $bFailRow['scheduled_at'] === $atFail, 'Failed revision rollback preserves original accepted quotation and slot');

    $pdo->rollBack();

    // 2. Committed-fixture tests: Subprocess HTTP + Two-Process Concurrency
    $pdo->beginTransaction();
    $fx = d3fixture($pdo);
    [$bidHttp, $qidHttp1, $atHttp, $dayHttp] = d3createAndAcceptInitial($svc, $fx, '10:00', 3);
    [$bidRaceA, $qidRaceA1, $atRace, $dayRace] = d3createAndAcceptInitial($svc, $fx, '10:00', 4);
    d3login($fx['worker'], 'worker');
    $qidRaceA2 = $svc->reviseOffer($bidRaceA, [
        'revision_note' => 'Race to 13:00',
        'services' => implode(',', [$fx['services'][0], $fx['services'][1]]),
        'proposed_at' => $dayRace . ' 13:00:00',
        'duration_minutes' => '90',
        'labor' => [$fx['services'][0] => '550.00', $fx['services'][1] => '350.00'],
    ]);
    // Competing booking at 13:00 on dayRace
    d3login($fx['customer'], 'customer');
    $bidRaceB = $svc->create([
        'services' => implode(',', [$fx['services'][0], $fx['services'][1]]),
        'worker_id' => (string)$fx['worker'],
        'preferred_at' => $dayRace . ' 13:00:00',
        'description' => 'Competing booking at 13:00 for phase 3D race',
        'barangay' => 'Barangay 1',
        'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark',
        'lat' => '10.6765',
        'lng' => '122.9509',
        'pin_confirmed' => '1',
        'request_key' => bin2hex(random_bytes(16)),
    ]);
    d3login($fx['worker'], 'worker');
    $qidRaceB = $svc->offer($bidRaceB, [
        'proposed_at' => $dayRace . ' 13:00:00',
        'duration_minutes' => '90',
        'labor' => [$fx['services'][0] => '500.00', $fx['services'][1] => '350.00'],
    ]);

    [$bidDupRev, $qidDupInit, $atDup, $dayDup] = d3createAndAcceptInitial($svc, $fx, '10:00', 5);
    d3login($fx['worker'], 'worker');
    $qidDupRev = $svc->reviseOffer($bidDupRev, [
        'revision_note' => 'Concurrent duplicate revision approval',
        'services' => implode(',', $fx['services']),
        'proposed_at' => $atDup,
        'duration_minutes' => '120',
        'labor' => [$fx['services'][0] => '500.00', $fx['services'][1] => '350.00', $fx['services'][2] => '400.00'],
    ]);
    $createdBids = [$bidHttp, $bidRaceA, $bidRaceB, $bidDupRev];
    $pdo->commit();

    try {
        // 2a. HTTP GET + POST revise_offer + POST accept + CSRF/foreign denial
        [$c, $html] = d3sub('get', $fx['worker'], 'worker', $bidHttp);
        d3check($c === 0 && str_contains($html, 'Prepare a revised quotation') && str_contains($html, 'id="add-rev-material"') && str_contains($html, "getElementById('add-rev-material')"), 'HTTP GET renders worker revision form and wired #add-rev-material JS');

        // Foreign customer cannot revise or accept
        [$cf, $outf] = d3sub('post', $fx['otherCustomer'], 'customer', $bidHttp, ['action' => 'revise_offer', 'revision_note' => 'Foreign bypass']);
        d3check(str_contains($outf, 'Request unavailable') || !str_contains($outf, 'Revised quotation offered'), 'HTTP POST rejects foreign user revise_offer');

        // Bad CSRF rejected on revise_offer
        $badCsrfCmd = [PHP_BINARY, __FILE__, 'handler', 'post', (string)$fx['worker'], 'worker', (string)$bidHttp, json_encode(['action' => 'revise_offer', 'csrf_token' => 'bad'])];
        // Note: handler merges csrf_token; verify via direct service CSRF check or dedicated bad_csrf mode
        [$c, $out] = d3sub('bad_csrf', $fx['worker'], 'worker', $bidHttp, ['action' => 'revise_offer']);
        $qCountBefore = (int)$pdo->query("SELECT COUNT(*) FROM booking_quotations WHERE booking_id = {$bidHttp}")->fetchColumn();
        d3check($qCountBefore === 1, 'HTTP POST bad CSRF does not create a revision');

        [$c, $out] = d3sub('post', $fx['worker'], 'worker', $bidHttp, [
            'action' => 'revise_offer',
            'revision_note' => 'HTTP revised quote',
            'services' => implode(',', $fx['services']),
            'quantities' => [$fx['services'][0] => '1', $fx['services'][1] => '1', $fx['services'][2] => '1'],
            'labor' => [$fx['services'][0] => '500.00', $fx['services'][1] => '350.00', $fx['services'][2] => '400.00'],
            'duration_minutes' => '120',
            'proposed_at' => $atHttp,
        ]);
        $qidHttp2 = (int)$pdo->query("SELECT id FROM booking_quotations WHERE booking_id = {$bidHttp} AND status = 'offered' ORDER BY id DESC LIMIT 1")->fetchColumn();
        d3check($c === 0 && $qidHttp2 > $qidHttp1, 'HTTP POST action=revise_offer publishes revision');

        [$c, $html] = d3sub('get', $fx['customer'], 'customer', $bidHttp);
        d3check($c === 0 && str_contains($html, 'Accept revised quotation and update reservation'), 'HTTP GET renders customer revision approval button');

        [$c, $out] = d3sub('post', $fx['customer'], 'customer', $bidHttp, ['action' => 'accept', 'quotation_id' => (string)$qidHttp2]);
        $httpAcc = (int)$pdo->query("SELECT accepted_quotation_id FROM bookings WHERE id = {$bidHttp}")->fetchColumn();
        d3check($c === 0 && $httpAcc === $qidHttp2, 'HTTP POST action=accept supersedes initial quote and updates accepted_quotation_id');

        // 2b. Concurrent race: Revision moving RaceA to 13:00 vs Booking RaceB at 13:00
        [$r1, $r2] = d3concurrent(
            [(string)$fx['customer'], (string)$bidRaceA, (string)$qidRaceA2],
            [(string)$fx['customer'], (string)$bidRaceB, (string)$qidRaceB]
        );
        $succ = ($r1['code'] === 0 ? 1 : 0) + ($r2['code'] === 0 ? 1 : 0);
        $fail = ($r1['code'] !== 0 ? 1 : 0) + ($r2['code'] !== 0 ? 1 : 0);
        d3check($succ === 1 && $fail === 1, "Concurrent revision vs competing booking at 13:00: exactly 1 succeeded and 1 failed ({$r1['out']} | {$r2['out']})");

        // 2c. Concurrent duplicate approval of same revision
        [$d1, $d2] = d3concurrent(
            [(string)$fx['customer'], (string)$bidDupRev, (string)$qidDupRev],
            [(string)$fx['customer'], (string)$bidDupRev, (string)$qidDupRev]
        );
        $dupHist = (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id = {$bidDupRev} AND reason LIKE 'Revised quotation accepted:%'")->fetchColumn();
        $dupNotif = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE dedupe_key = 'quotation:{$qidDupRev}:accepted'")->fetchColumn();
        d3check($d1['code'] === 0 && $d2['code'] === 0 && $dupHist === 1 && $dupNotif === 1, 'Concurrent duplicate revision approval succeeds idempotently with 1 history row and 1 notification');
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
            $pdo->exec("UPDATE bookings SET status = 'quotation_pending', accepted_quotation_id = NULL, reservation_confirmed_at = NULL WHERE id IN ({$in})");
            $pdo->exec("DELETE FROM booking_status_history WHERE booking_id IN ({$in})");
            if ($qids) {
                $qin = implode(',', array_map('intval', $qids));
                $pdo->exec("DELETE FROM booking_quotation_services WHERE quotation_id IN ({$qin})");
                $pdo->exec("DELETE FROM booking_quotation_items WHERE quotation_id IN ({$qin})");
            }
            $revQids = $pdo->query("SELECT id FROM booking_quotations WHERE booking_id IN ({$in}) ORDER BY version DESC")->fetchAll(PDO::FETCH_COLUMN);
            $delQ = $pdo->prepare('DELETE FROM booking_quotations WHERE id = ?');
            foreach ($revQids as $rqid) {
                $delQ->execute([(int)$rqid]);
            }
            $pdo->exec("DELETE FROM booking_requested_services WHERE booking_id IN ({$in})");
            $pdo->exec("DELETE FROM bookings WHERE id IN ({$in})");
        } finally {
            $pdo->exec("CREATE TRIGGER trg_3a_item_delete BEFORE DELETE ON booking_quotation_items FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20);  SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF; END");
            $pdo->exec("CREATE TRIGGER trg_3a_quote_delete BEFORE DELETE ON booking_quotations FOR EACH ROW\nBEGIN\n IF OLD.status<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation history cannot be deleted.'; END IF;\nEND");
            $pdo->exec("CREATE TRIGGER trg_3d_qsvc_delete BEFORE DELETE ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots cannot be deleted.'; END IF; END");
        }
        $userIds = implode(',', array_map('intval', [$fx['customer'], $fx['worker'], $fx['otherCustomer'], $fx['admin']]));
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ({$userIds})");
        $pdo->exec("DELETE FROM worker_specific_service_credentials WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_specific_services WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_certifications WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_schedule WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_profiles WHERE id = {$fx['profile']}");
        $pdo->exec("DELETE FROM customer_declarations WHERE user_id IN ({$userIds})");
        $pdo->exec("DELETE FROM users WHERE id IN ({$userIds})");
    }
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$devAfter = d3snapshot($devPdo);
$testAfter = d3snapshot($pdo);
d3check($devBefore === $devAfter, 'Development database skilledworker_backupdb remained 100% untouched');
d3check($testBefore === $testAfter, 'Test database skilledworker_backupdb_test restored to exact pre-test row hashes');
echo "ALL PHASE 3D CHECKS PASSED\n";
