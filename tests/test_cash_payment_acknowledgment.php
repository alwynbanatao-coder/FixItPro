<?php
/**
 * FixItPro — Cash-on-Completion Payment Acknowledgment Regression Suite
 *
 * Synthetic fixtures on an isolated *_test MariaDB database only.
 * Never alters legacy worker_profiles.total_earnings or live data.
 */
if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/legacy_test_isolation.php';
legacyTestSessions('cashack');
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';
require_once __DIR__ . '/../includes/classes/PaymentAcknowledgmentService.php';
require_once __DIR__ . '/../includes/customer_profile.php';
require_once __DIR__ . '/../includes/phase5d_maintenance.php';

$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT'] = static fn(): bool => true;

$pdo = getDB();
$dbIdentity = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if ($dbIdentity === '' || $dbIdentity !== DB_NAME || !preg_match('/_test$/D', $dbIdentity)) {
    throw new RuntimeException('Refusing to run on unverified database: ' . $dbIdentity);
}

function cashAckSessionStart(int $userId, string $role, string $csrfToken): void
{
    $sessionDir = session_save_path();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    ini_set('session.save_path', $sessionDir);
    session_id(bin2hex(random_bytes(16)));
    session_start(['save_path' => $sessionDir, 'use_cookies' => false, 'cache_limiter' => '']);
    $_SESSION = [
        'user_id' => $userId,
        'user_role' => $role,
        'csrf_token' => $csrfToken,
    ];
}

// ── Child HTTP/Controller Subprocess Modes ───────────────────
$mode = $argv[1] ?? '';
if ($mode === 'http-api' || $mode === 'http-complaint') {
    $userId = (int)($argv[2] ?? 0);
    $role = (string)($argv[3] ?? '');
    $sessionCsrf = (string)($argv[4] ?? '');
    $payload = json_decode((string)base64_decode((string)($argv[5] ?? ''), true), true);
    if (!is_array($payload)) {
        fwrite(STDERR, 'Invalid subprocess payload');
        exit(3);
    }

    cashAckSessionStart($userId, $role, $sessionCsrf);
    $scriptRel = $mode === 'http-api' ? '/api/payment_acknowledgment.php' : '/api/complaints.php';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['SCRIPT_NAME'] = BASE_URL . $scriptRel;
    $_SERVER['REQUEST_URI'] = BASE_URL . $scriptRel;
    $_SERVER['HTTP_ACCEPT'] = 'application/json';
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    $_POST = $payload;

    ob_start();
    register_shutdown_function(static function (): void {
        $raw = ob_get_clean();
        $code = http_response_code();
        if (!is_int($code) || $code < 100) {
            $code = 200;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        echo json_encode([
            'status' => $code,
            'raw' => $raw,
            'body' => json_decode((string)$raw, true),
        ]);
    });

    require __DIR__ . '/..' . $scriptRel;
    exit(0);
}

if ($mode === 'admin-complaint') {
    $adminId = (int)($argv[2] ?? 0);
    $sessionCsrf = (string)($argv[3] ?? '');
    $payload = json_decode((string)base64_decode((string)($argv[4] ?? ''), true), true);
    if (!is_array($payload)) {
        fwrite(STDERR, 'Invalid admin complaint payload');
        exit(3);
    }

    cashAckSessionStart($adminId, ROLE_ADMIN, $sessionCsrf);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['SCRIPT_NAME'] = BASE_URL . '/admin/complaints.php';
    $_SERVER['REQUEST_URI'] = BASE_URL . '/admin/complaints.php';
    $_POST = $payload;

    ob_start();
    register_shutdown_function(static function (): void {
        $raw = ob_get_clean();
        $code = http_response_code();
        if (!is_int($code) || $code < 100) {
            $code = 200;
        }
        $flash = $_SESSION['flash'] ?? null;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        echo json_encode([
            'status' => $code,
            'flash' => $flash,
            'length' => strlen((string)$raw),
        ]);
    });

    require __DIR__ . '/../admin/complaints.php';
    exit(0);
}

if ($mode === 'render') {
    $userId = (int)($argv[2] ?? 0);
    $role = (string)($argv[3] ?? '');
    $scriptRel = (string)($argv[4] ?? '');
    $getParams = json_decode((string)base64_decode((string)($argv[5] ?? ''), true), true);
    if (!is_array($getParams)) {
        $getParams = [];
    }

    $allowedRender = [
        '/worker/dashboard.php',
        '/worker/reports.php',
        '/customer/history.php',
        '/customer/tracking.php',
        '/admin/bookings.php',
        '/admin/complaints.php',
    ];
    if (!in_array($scriptRel, $allowedRender, true)) {
        fwrite(STDERR, 'Disallowed render script');
        exit(3);
    }

    cashAckSessionStart($userId, $role, bin2hex(random_bytes(32)));
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = BASE_URL . $scriptRel;
    $_SERVER['REQUEST_URI'] = BASE_URL . $scriptRel;
    $_GET = $getParams;

    ob_start();
    register_shutdown_function(static function (): void {
        $html = (string)ob_get_clean();
        $code = http_response_code();
        if (!is_int($code) || $code < 100) {
            $code = 200;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        echo json_encode([
            'status' => $code,
            'html' => $html,
        ]);
    });

    require __DIR__ . '/..' . $scriptRel;
    exit(0);
}

// ── Helper Assertions ────────────────────────────────────────
$passCount = 0;
$check = static function (bool $ok, string $label) use (&$passCount): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    ++$passCount;
    echo 'PASS: ' . $label . PHP_EOL;
};

$expectException = static function (callable $fn, int $expectedHttpStatus, string $label) use ($check): void {
    $caughtStatus = null;
    $caughtMsg = '';
    try {
        $fn();
    } catch (PaymentAcknowledgmentException $e) {
        $caughtStatus = $e->getHttpStatus();
        $caughtMsg = $e->getMessage();
    } catch (InvalidArgumentException | RuntimeException $e) {
        $caughtStatus = 422;
        $caughtMsg = $e->getMessage();
    }
    $check(
        $caughtStatus === $expectedHttpStatus,
        $label . ($caughtStatus !== null ? " [got {$caughtStatus}: {$caughtMsg}]" : ' [no exception]')
    );
};

$spawnJson = static function (string $subMode, array $args): array {
    $cmd = array_merge([PHP_BINARY, __FILE__, $subMode], $args);
    $proc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to spawn test child process.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    $decoded = json_decode((string)$stdout, true);
    if (!is_array($decoded)) {
        throw new RuntimeException("Child process {$subMode} failed (exit {$exitCode}): stderr={$stderr} stdout={$stdout}");
    }
    return $decoded;
};

// ── 1. Schema & Migration Integrity Checks ───────────────────
$check(PaymentAcknowledgmentService::installed($pdo), 'Payment acknowledgment schema tables & columns are installed');

$schemaCols = $pdo->query("
    SELECT COLUMN_NAME, COLUMN_TYPE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'complaints'
      AND COLUMN_NAME IN ('complaint_type', 'dispute_scope', 'payment_acknowledgment_id')
")->fetchAll(PDO::FETCH_KEY_PAIR);
$check(isset($schemaCols['complaint_type']) && str_contains((string)$schemaCols['complaint_type'], 'cash_discrepancy'), 'complaints.complaint_type includes cash_discrepancy');
$check(isset($schemaCols['dispute_scope']) && str_contains((string)$schemaCols['dispute_scope'], 'cash_discrepancy'), 'complaints.dispute_scope generated column includes general and cash_discrepancy');
$check(isset($schemaCols['payment_acknowledgment_id']), 'complaints.payment_acknowledgment_id column exists');

$uqCols = $pdo->query("
    SELECT COLUMN_NAME
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'complaints' AND INDEX_NAME = 'uq_complaint_booking_complainant'
    ORDER BY SEQ_IN_INDEX
")->fetchAll(PDO::FETCH_COLUMN);
$check($uqCols === ['booking_id', 'complainant_id', 'dispute_scope'], 'complaints unique index scoped by (booking_id, complainant_id, dispute_scope)');

// ── 2. Seed Synthetic Users, Legacy Earnings, & Bookings ─────
$before = legacyTestSnapshot($pdo);
$triggers = legacyTestTriggers($pdo);
$suffix = bin2hex(random_bytes(5));
try {
$users = [];
foreach (['customer', 'customer2', 'worker', 'worker2', 'outsider', 'admin'] as $label) {
    $role = match (true) {
        str_starts_with($label, 'worker') => 'worker',
        $label === 'admin' => 'admin',
        default => 'customer',
    };
    $pdo->prepare("
        INSERT INTO users (name, email, phone, password, role, is_active, is_verified, email_verified_at, address, default_barangay, default_landmark, default_lat, default_lng)
        VALUES (?, ?, '09171234567', ?, ?, 1, 1, NOW(), '123 Lacson Street, Villamonte, Bacolod City', 'Villamonte', 'Near Supermarket', 10.6765, 122.9509)
    ")->execute([
        'CashAck ' . ucfirst($label) . ' ' . $suffix,
        "cash-ack-$suffix-$label@example.test",
        password_hash('SyntheticPass!123', PASSWORD_DEFAULT),
        $role,
    ]);
    $users[$label] = (int)$pdo->lastInsertId();
}
foreach (['customer', 'customer2'] as $label) {
    saveCustomerDeclarations($pdo, $users[$label], [
        'adult_declared' => true, 'terms_accepted' => true, 'safety_accepted' => true,
    ]);
}

$categoryId = (int)$pdo->query("SELECT id FROM categories WHERE is_active = 1 AND eligibility_tier = 'general' ORDER BY id LIMIT 1")->fetchColumn();
if ($categoryId <= 0) {
    $categoryId = (int)$pdo->query('SELECT id FROM categories WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn();
}
if ($categoryId <= 0) {
    $pdo->exec("INSERT INTO categories (name, icon, description, is_active, eligibility_tier) VALUES ('Synthetic Repair', 'wrench', 'Test category', 1, 'general')");
    $categoryId = (int)$pdo->lastInsertId();
}

$legacyWorkerEarnings = '4321.50';
foreach (['worker' => [$legacyWorkerEarnings, 350.00], 'worker2' => ['120.00', 400.00]] as $wLabel => [$legacyTotal, $rate]) {
    $pdo->prepare("
        INSERT INTO worker_profiles
            (user_id, hourly_rate, minimum_billable_hours, total_earnings, is_available, accepts_advance_booking, service_lat, service_lng, bio, experience_years, safety_pledge_agreed_at, resume_completed_at)
        VALUES (?, ?, 2.00, ?, 1, 1, 10.6765, 122.9509, 'Synthetic skilled worker with extensive trade experience and background.', 5, NOW(), NOW())
    ")->execute([$users[$wLabel], $rate, $legacyTotal]);
    $profileId = (int)$pdo->lastInsertId();
    $users[$wLabel . '_profile'] = $profileId;
    $pdo->prepare("INSERT INTO worker_services (worker_id, category_id, status, hourly_rate, declared_skills, declared_tools, safety_pledged_at) VALUES (?, ?, 'eligible', ?, 'General repair and maintenance declared skills.', 'Full set of hand tools and diagnostic equipment.', NOW())")
        ->execute([$profileId, $categoryId, $rate]);
    for ($d = 0; $d < 7; $d++) {
        $pdo->prepare("INSERT INTO worker_schedule (worker_id, weekday, is_working, start_time, end_time) VALUES (?, ?, 1, '08:00:00', '20:00:00')")
            ->execute([$profileId, $d]);
    }
}

$insertBooking = $pdo->prepare("
    INSERT INTO bookings
        (customer_id, worker_id, category_id, title, notes, address, lat, lng, scheduled_at,
         estimated_duration_hours, hourly_rate_snapshot, minimum_billable_hours_snapshot, estimated_labor_cost,
         pricing_method, status, completed_at, total_price)
    VALUES (?, ?, ?, ?, 'Synthetic service task', 'Villamonte, Bacolod City', 10.6765, 122.9509, ?,
            2.00, 350.00, 2.00, 700.00, 'estimate_only', ?, ?, ?)
");

$insertBooking->execute([$users['customer'], $users['worker'], $categoryId, 'Legacy Historical Job ' . $suffix, date('Y-m-d H:i:s', strtotime('-40 days')), 'completed', date('Y-m-d H:i:s', strtotime('-39 days')), 999.00]);
$legacyBookingId = (int)$pdo->lastInsertId();

// Create real booking lifecycle b1 via BookingService FIRST (before seeding another in_progress booking)
$customerSvc = new BookingService($pdo, $users['customer'], ROLE_CUSTOMER);
$workerSvc = new BookingService($pdo, $users['worker'], ROLE_WORKER);

$created1 = $customerSvc->createBooking(
    $users['customer'],
    $users['worker'],
    $categoryId,
    date('Y-m-d 15:00:00', strtotime('+2 days')),
    'Please inspect and repair the kitchen water pipe leak thoroughly before the weekend starts here in Bacolod.',
    '123 Lacson Street, Villamonte, Bacolod City',
    10.6765,
    122.9509,
    null,
    false,
    2,
    true
);
$b1 = (int)$created1['booking_id'];
$fetchBooking = $pdo->prepare('SELECT * FROM bookings WHERE id = ?');
$fetchBooking->execute([$b1]);
$workerSvc->accept($fetchBooking->fetch());
$pdo->prepare("
    UPDATE bookings
    SET status = 'arrived',
        destination_confirmed = 1,
        travel_started_at = DATE_SUB(NOW(), INTERVAL 40 MINUTE),
        travel_started_at_ms = (UNIX_TIMESTAMP() - 2400) * 1000,
        arrival_method = 'gps',
        arrival_verified_at = DATE_SUB(NOW(), INTERVAL 35 MINUTE),
        arrival_lat = 10.67650000,
        arrival_lng = 122.95090000,
        arrival_accuracy_m = 10.00,
        arrival_distance_m = 0.00
    WHERE id = ?
")->execute([$b1]);
$fetchBooking->execute([$b1]);
$workerSvc->start($fetchBooking->fetch());
$pdo->prepare("UPDATE bookings SET started_at = DATE_SUB(NOW(), INTERVAL 30 MINUTE) WHERE id = ?")->execute([$b1]);

$tmpProof = tempnam(sys_get_temp_dir(), 'cash_ack_proof_');
$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
file_put_contents($tmpProof, $pngBytes);
try {
    $fetchBooking->execute([$b1]);
    $workerSvc->complete($fetchBooking->fetch(), [
        'name' => 'proof.png',
        'type' => 'image/png',
        'tmp_name' => $tmpProof,
        'error' => UPLOAD_ERR_OK,
        'size' => strlen($pngBytes),
    ]);
} finally {
    if (is_file($tmpProof)) {
        @unlink($tmpProof);
    }
}

$fetchBooking->execute([$b1]);
$b1Row = $fetchBooking->fetch();
if (!empty($b1Row['proof_image'])) {
    $savedProof = realpath(__DIR__ . '/../' . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)$b1Row['proof_image']));
    $uploadsRoot = realpath(__DIR__ . '/../assets/uploads');
    if ($savedProof && $uploadsRoot && str_starts_with($savedProof, $uploadsRoot) && is_file($savedProof)) {
        @unlink($savedProof);
    }
}
$check($b1Row['status'] === 'completed', 'BookingService::complete transitions cleanly without requiring payment acknowledgment');
$check($b1Row['total_price'] === null, 'BookingService::complete leaves total_price NULL without overtime calculation');

$makeNonCompleted = static function (string $status, string $scheduledOffset) use ($insertBooking, $users, $categoryId, $suffix): int {
    $insertBooking->execute([
        $users['customer'],
        $users['worker'],
        $categoryId,
        "Status {$status} {$suffix}",
        date('Y-m-d H:i:s', strtotime($scheduledOffset)),
        $status,
        null,
        null,
    ]);
    return (int)$GLOBALS['pdo']->lastInsertId();
};

$bPending = $makeNonCompleted('pending', '+6 days 09:00');
$bAccepted = $makeNonCompleted('accepted', '+7 days 09:00');
$bInProgress = $makeNonCompleted('in_progress', '-1 hour');
$bCancelled = $makeNonCompleted('cancelled', '-2 days');

$makeCompleted = static function (string $title, int $hoursAgo = 3) use ($insertBooking, $users, $categoryId, $suffix): int {
    $insertBooking->execute([
        $users['customer'],
        $users['worker'],
        $categoryId,
        $title . ' ' . $suffix,
        date('Y-m-d H:i:s', strtotime("-{$hoursAgo} hours")),
        'completed',
        date('Y-m-d H:i:s', strtotime("-" . max(1, $hoursAgo - 1) . " hours")),
        null,
    ]);
    return (int)$GLOBALS['pdo']->lastInsertId();
};

$b2 = $makeCompleted('Ack Update Flow B2', 5);
$b3 = $makeCompleted('Pending No-Response B3', 4);
$b4 = $makeCompleted('Discrepancy Flow B4', 6);
$b5 = $makeCompleted('HTTP API Flow B5', 2);

$paySvc = new PaymentAcknowledgmentService($pdo);

// ── 3. Unperformed / Non-Completed & Validation Guards ────────
foreach (['pending' => $bPending, 'accepted' => $bAccepted, 'in_progress' => $bInProgress, 'cancelled' => $bCancelled] as $st => $id) {
    $expectException(fn() => $paySvc->recordCash($id, $users['worker'], '500.00'), 422, "Reject recordCash for {$st} booking #{$id}");
    $expectException(fn() => $paySvc->markNotReceived($id, $users['worker']), 422, "Reject markNotReceived for {$st} booking #{$id}");
}

$expectException(fn() => $paySvc->recordCash($b1, $users['worker'], '0'), 422, 'Reject zero amount');
$expectException(fn() => $paySvc->recordCash($b1, $users['worker'], '-15.50'), 422, 'Reject negative amount');
$expectException(fn() => $paySvc->recordCash($b1, $users['worker'], '10.123'), 422, 'Reject >2 decimal precision');
$expectException(fn() => $paySvc->recordCash($b1, $users['worker'], 'not-a-number'), 422, 'Reject non-numeric amount');
$expectException(fn() => $paySvc->recordCash($b1, $users['worker'], '100000000.00'), 422, 'Reject exceeding ceiling amount');

// Authorization checks
$expectException(fn() => $paySvc->recordCash($b1, $users['customer'], '500.00'), 403, 'Customer cannot call recordCash');
$expectException(fn() => $paySvc->recordCash($b1, $users['worker2'], '500.00'), 403, 'Unassigned worker cannot call recordCash');
$expectException(fn() => $paySvc->markNotReceived($b1, $users['worker2']), 403, 'Unassigned worker cannot call markNotReceived');

// ── 4. Unpaid -> Not Received -> Recorded -> Confirmed (B1) ─
$check(PaymentAcknowledgmentService::getForBooking($pdo, $b1) === null, 'B1 starts without payment acknowledgment record');

$ackB1 = $paySvc->markNotReceived($b1, $users['worker'], 'Customer will settle tomorrow');
$check($ackB1['status'] === 'not_received' && (int)$ackB1['version'] === 1 && $ackB1['reported_amount'] === null, 'B1 markNotReceived stores status=not_received v1');

$expectException(fn() => $paySvc->confirmPayment($b1, $users['customer'], 1, '100.00'), 409, 'Cannot confirm a not_received record');

$ackB1 = $paySvc->recordCash($b1, $users['worker'], '650.00', 'Received PHP 650 cash');
$check($ackB1['status'] === 'pending_customer' && (int)$ackB1['version'] === 2 && (float)$ackB1['reported_amount'] === 650.00, 'B1 transitions cleanly from not_received to pending_customer v2');

$notifCheck = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND dedupe_key LIKE ?");
$notifCheck->execute([$users['customer'], "booking:{$b1}:payment_reported:%"]);
$check((int)$notifCheck->fetchColumn() === 1, 'Customer notified when worker records cash payment on B1');
$priorRollout = getenv('FIXITPRO_PHASE3B_TEST');
putenv('FIXITPRO_PHASE3B_TEST=1');
try {
    $reminderAt = gmdate('Y-m-d H:i:s', strtotime($ackB1['worker_submitted_at'] . ' UTC') + 3600);
    $phase5d = runPhase5DAutomation($pdo, $reminderAt);
    $notifCheck->execute([$users['customer'], "booking:{$b1}:5d:cash:%"]);
    $check($phase5d['status'] === 'ok' && (int)$notifCheck->fetchColumn() === 1,
        'Phase 5D sends a deduplicated reminder for positive legacy cash acknowledgment');
    $pendingLegacy = phase5dPendingActions($pdo, $users['customer'], 'customer');
    $check((bool)array_filter($pendingLegacy, fn($a) => $a['booking_id'] === $b1 && $a['kind'] === 'cash'),
        'Historical pending-action indicator includes legacy cash acknowledgment');
    $after24 = gmdate('Y-m-d H:i:s', strtotime($ackB1['worker_submitted_at'] . ' UTC') + 86400);
    phase5dEscalate($pdo, $b1, $users['worker'], 'worker', 'cash', $after24);
    phase5dEscalate($pdo, $b1, $users['customer'], 'customer', 'cash', $after24);
    $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn();
    $escalations = $pdo->prepare('SELECT COUNT(*) FROM booking_notification_outbox WHERE dedupe_key LIKE ?');
    $escalations->execute(["booking:{$b1}:5d-escalation:cash:%"]);
    $check((int)$escalations->fetchColumn() === $adminCount,
        'Legacy cash escalation is participant-initiated and deduplicated per administrator');
} finally {
    putenv($priorRollout === false ? 'FIXITPRO_PHASE3B_TEST' : 'FIXITPRO_PHASE3B_TEST=' . $priorRollout);
}

// Outsider & wrong customer denied
$expectException(fn() => $paySvc->confirmPayment($b1, $users['outsider'], 2, '650.00'), 403, 'Outsider cannot confirm B1 payment');
$expectException(fn() => $paySvc->confirmPayment($b1, $users['worker'], 2, '650.00'), 403, 'Worker cannot self-confirm B1 payment');

$ackB1 = $paySvc->confirmPayment($b1, $users['customer'], 2, '650.00');
$check($ackB1['status'] === 'confirmed' && (int)$ackB1['version'] === 2 && (float)$ackB1['confirmed_amount'] === 650.00 && !empty($ackB1['customer_responded_at']), 'B1 confirmed sets confirmed_amount=650.00, status=confirmed, timestamp & preserves report v2');

$notifCheck->execute([$users['worker'], "booking:{$b1}:payment_confirmed:%"]);
$check((int)$notifCheck->fetchColumn() === 1, 'Worker notified when customer confirms cash payment on B1');

// ── 5. Stale Version/Amount Guard, Update Audit & Lockout (B2) ─
$ackB2v1 = $paySvc->recordCash($b2, $users['worker'], '500.00', 'Initial cash count');
$check((int)$ackB2v1['version'] === 1 && (float)$ackB2v1['reported_amount'] === 500.00, 'B2 initial submission v1 recorded at 500.00');

// Duplicate identical submission rejected cleanly without extra version bump
$expectException(fn() => $paySvc->recordCash($b2, $users['worker'], '500.00', 'Initial cash count'), 409, 'Identical duplicate pending submission rejected');

// Worker updates pending cash amount -> increments version to v2 + logs updated_cash audit event
$ackB2v2 = $paySvc->recordCash($b2, $users['worker'], '650.00', 'Added agreed transport cash paid on site');
$check((int)$ackB2v2['version'] === 2 && (float)$ackB2v2['reported_amount'] === 650.00, 'B2 update increments version to 2 and amount to 650.00');

$b2Events = PaymentAcknowledgmentService::getEventsForBooking($pdo, $b2);
$check(
    count($b2Events) === 2
    && $b2Events[0]['event_type'] === 'updated_cash'
    && $b2Events[1]['event_type'] === 'recorded_cash'
    && (float)$b2Events[0]['previous_amount'] === 500.00
    && (float)$b2Events[0]['new_amount'] === 650.00,
    'B2 audit trail captures prior 500.00 and updated 650.00 amount'
);

// Stale confirmations/disputes REJECTED (HTTP 409)
$expectException(fn() => $paySvc->confirmPayment($b2, $users['customer'], 1, '500.00'), 409, 'Reject stale customer confirmation using outdated version v1');
$expectException(fn() => $paySvc->confirmPayment($b2, $users['customer'], 2, '500.00'), 409, 'Reject stale customer confirmation using outdated amount 500.00');
$expectException(fn() => $paySvc->reportDiscrepancy($b2, $users['customer'], 1, 'Wrong sum', 'Still looks like v1'), 409, 'Reject stale discrepancy submission using outdated version v1');

// Exact latest version & amount SUCCEEDS
$ackB2v3 = $paySvc->confirmPayment($b2, $users['customer'], 2, '650');
$check($ackB2v3['status'] === 'confirmed' && (int)$ackB2v3['version'] === 2 && (float)$ackB2v3['confirmed_amount'] === 650.00, 'B2 confirms with latest expected_version=2 and expected_amount=650');

// Locked after confirm: no double-confirm, no silent worker edit, no post-confirm discrepancy
$expectException(fn() => $paySvc->confirmPayment($b2, $users['customer'], 2, '650.00'), 409, 'Reject duplicate confirmation on confirmed booking');
$expectException(fn() => $paySvc->recordCash($b2, $users['worker'], '900.00'), 409, 'Reject worker silent edit after customer confirmation');
$expectException(fn() => $paySvc->markNotReceived($b2, $users['worker']), 409, 'Reject worker markNotReceived after customer confirmation');
$expectException(fn() => $paySvc->reportDiscrepancy($b2, $users['customer'], 2, 'Late dispute', 'Trying after confirm'), 409, 'Reject customer discrepancy after confirmation');

// ── 6. Pending (No Customer Response) B3 & Historical Earnings Preservation ─
$paySvc->recordCash($b3, $users['worker'], '400.00', 'Left invoice');
$summary = PaymentAcknowledgmentService::getWorkerEarningsSummary($pdo, $users['worker']);
$check(
    abs($summary['confirmed_total'] - 1300.00) < 0.001
    && $summary['confirmed_count'] === 2
    && abs($summary['pending_amount'] - 400.00) < 0.001
    && $summary['pending_count'] === 1,
    'Worker earnings summary computes confirmed=1300.00 (2), pending=400.00 (1) while excluding unresponded/unpaid jobs'
);

$earningsHist = PaymentAcknowledgmentService::getWorkerEarningsHistory($pdo, $users['worker'], 10, 0, 'confirmed');
$check($earningsHist['total'] === 2 && count($earningsHist['rows']) === 2, 'Worker cash earnings history returns exactly the 2 confirmed bookings');

// Verify legacy worker_profiles.total_earnings and legacy bookings.total_price remain completely untouched!
$currentLegacyEarnings = $pdo->prepare('SELECT total_earnings FROM worker_profiles WHERE user_id = ?');
$currentLegacyEarnings->execute([$users['worker']]);
$check((string)$currentLegacyEarnings->fetchColumn() === $legacyWorkerEarnings, 'Legacy worker_profiles.total_earnings (4321.50) preserved untouched');

$legacyJobPrice = $pdo->prepare('SELECT total_price FROM bookings WHERE id = ?');
$legacyJobPrice->execute([$legacyBookingId]);
$check((string)$legacyJobPrice->fetchColumn() === '999.00', 'Legacy bookings.total_price (999.00) preserved untouched');

// ── 7. Discrepancy Reporting, General Complaint Coexistence & NO Auto-Penalty ─
// Seed 2 existing upheld general complaints against customer (one more general upheld = 3 -> restricts),
// PLUS a general complaint already filed by customer on booking b4!
$uDummy1 = $makeCompleted('Prior General Complaint 1', 12);
$uDummy2 = $makeCompleted('Prior General Complaint 2', 11);
$seedComplaint = $pdo->prepare("
    INSERT INTO complaints (booking_id, complainant_id, against_id, subject, description, complaint_type, status)
    VALUES (?, ?, ?, ?, ?, ?, ?)
");
$seedComplaint->execute([$uDummy1, $users['worker2'], $users['customer'], 'Prior general 1', 'Details 1', 'no_show', 'upheld']);
$seedComplaint->execute([$uDummy2, $users['worker2'], $users['customer'], 'Prior general 2', 'Details 2', 'other', 'upheld']);
$seedComplaint->execute([$b4, $users['customer'], $users['worker'], 'General service complaint', 'General complaint already existed on b4', 'other', 'open']);

$paySvc->recordCash($b4, $users['worker'], '800.00', 'Reported PHP 800 cash');
$b4Dispute = $paySvc->reportDiscrepancy($b4, $users['customer'], 1, 'Cash discrepancy on B4', 'Only PHP 600 was paid to the worker in cash.');
$check(
    $b4Dispute['status'] === 'disputed'
    && (int)$b4Dispute['complaint_id'] > 0
    && (int)$b4Dispute['version'] === 1,
    'Customer discrepancy moves B4 to disputed without mandatory evidence and coexists with general complaint on same booking'
);

$b4ComplaintRow = $pdo->prepare('SELECT complaint_type, dispute_scope, payment_acknowledgment_id FROM complaints WHERE id = ?');
$b4ComplaintRow->execute([(int)$b4Dispute['complaint_id']]);
$b4CR = $b4ComplaintRow->fetch();
$check(
    $b4CR && $b4CR['complaint_type'] === 'cash_discrepancy' && $b4CR['dispute_scope'] === 'cash_discrepancy' && (int)$b4CR['payment_acknowledgment_id'] === (int)$b4Dispute['id'],
    'Linked cash_discrepancy complaint carries dispute_scope=cash_discrepancy and payment_acknowledgment_id'
);

// Disputed booking locked against silent edit or confirmation & excluded from totals
$expectException(fn() => $paySvc->recordCash($b4, $users['worker'], '600.00'), 409, 'Disputed payment cannot be silently modified by worker');
$expectException(fn() => $paySvc->confirmPayment($b4, $users['customer'], 2, '800.00'), 409, 'Disputed payment cannot be confirmed directly');

$summaryAfterDispute = PaymentAcknowledgmentService::getWorkerEarningsSummary($pdo, $users['worker']);
$check(
    abs($summaryAfterDispute['confirmed_total'] - 1300.00) < 0.001
    && $summaryAfterDispute['disputed_count'] === 1,
    'Disputed booking does not inflate confirmed_total and increments disputed_count'
);

$notifCheck->execute([$users['worker'], "booking:{$b4}:payment_disputed:%"]);
$check((int)$notifCheck->fetchColumn() === 1, 'Worker notified when customer reports cash discrepancy');

// Also test an upheld cash_discrepancy targeting customer (against_id = customer): must NOT trigger 3-strike restriction!
$bDisputeAgainstCust = $makeCompleted('Discrepancy Against Customer Test', 9);
$pdo->prepare("
    INSERT INTO complaints (booking_id, complainant_id, against_id, subject, description, complaint_type, status)
    VALUES (?, ?, ?, 'Cash discrepancy review against customer', 'Synthetic discrepancy check', 'cash_discrepancy', 'open')
")->execute([$bDisputeAgainstCust, $users['worker'], $users['customer']]);
$custDiscrepancyId = (int)$pdo->lastInsertId();

$adminCsrf = bin2hex(random_bytes(32));
$adminUpdateResp = $spawnJson('admin-complaint', [
    (string)$users['admin'],
    $adminCsrf,
    base64_encode(json_encode([
        'action' => 'update_status',
        'complaint_id' => $custDiscrepancyId,
        'status' => 'upheld',
        'admin_notes' => 'Cash discrepancy verified during admin review.',
        'csrf_token' => $adminCsrf,
    ])),
]);
$custComplaintStatus = $pdo->prepare('SELECT status FROM complaints WHERE id = ?');
$custComplaintStatus->execute([$custDiscrepancyId]);
$check(!empty($adminUpdateResp['flash']['success']) && $custComplaintStatus->fetchColumn() === 'upheld', 'Admin can uphold cash_discrepancy complaint with resolution rationale');

$custRestrictionRow = $pdo->prepare('SELECT is_active, booking_restricted_until FROM users WHERE id = ?');
$custRestrictionRow->execute([$users['customer']]);
$custState = $custRestrictionRow->fetch();
$check((int)$custState['is_active'] === 1 && $custState['booking_restricted_until'] === null, 'Upholding cash_discrepancy with 2 prior upheld general complaints does NOT auto-suspend or restrict customer');

// Customer can still place a booking after upheld cash_discrepancy
$postDiscrepancyBooking = $customerSvc->createBooking(
    $users['customer'],
    $users['worker'],
    $categoryId,
    date('Y-m-d 15:00:00', strtotime('+9 days')),
    'Detailed post discrepancy booking request requiring immediate comprehensive plumbing and pipe repairs at the residence in Bacolod.',
    '123 Lacson Street, Villamonte, Bacolod City',
    10.6765,
    122.9509,
    null,
    false,
    2,
    true
);
$check((int)$postDiscrepancyBooking['booking_id'] > 0, 'Customer remains allowed to create bookings after cash discrepancy review');

// ── 8. HTTP API Boundary Tests (api/payment_acknowledgment.php & api/complaints.php) ─
$workerCsrf = bin2hex(random_bytes(32));
$customerCsrf = bin2hex(random_bytes(32));

// Bad CSRF rejected
$badCsrfResp = $spawnJson('http-api', [
    (string)$users['worker'],
    ROLE_WORKER,
    $workerCsrf,
    base64_encode(json_encode([
        'action' => 'record_cash',
        'booking_id' => $b5,
        'reported_amount' => '750.00',
        'csrf_token' => 'invalid-csrf-token',
    ])),
]);
$check($badCsrfResp['status'] === 403 && !($badCsrfResp['body']['success'] ?? true), 'HTTP API rejects missing/invalid CSRF with 403');

// Worker HTTP record_cash succeeds
$apiRecordResp = $spawnJson('http-api', [
    (string)$users['worker'],
    ROLE_WORKER,
    $workerCsrf,
    base64_encode(json_encode([
        'action' => 'record_cash',
        'booking_id' => $b5,
        'reported_amount' => '750.00',
        'worker_note' => 'API boundary cash note',
        'csrf_token' => $workerCsrf,
    ])),
]);
$check($apiRecordResp['status'] === 200 && ($apiRecordResp['body']['success'] ?? false) && ($apiRecordResp['body']['payment']['status'] ?? '') === 'pending_customer', 'HTTP API worker record_cash returns 200 and pending_customer payload');

// Customer HTTP stale confirm rejected (409)
$apiStaleConfirm = $spawnJson('http-api', [
    (string)$users['customer'],
    ROLE_CUSTOMER,
    $customerCsrf,
    base64_encode(json_encode([
        'action' => 'confirm_payment',
        'booking_id' => $b5,
        'expected_version' => 1,
        'expected_amount' => '700.00',
        'csrf_token' => $customerCsrf,
    ])),
]);
$check($apiStaleConfirm['status'] === 409 && !($apiStaleConfirm['body']['success'] ?? true), 'HTTP API customer confirm with mismatched expected_amount returns 409');

// Customer HTTP exact confirm succeeds (200)
$apiConfirm = $spawnJson('http-api', [
    (string)$users['customer'],
    ROLE_CUSTOMER,
    $customerCsrf,
    base64_encode(json_encode([
        'action' => 'confirm_payment',
        'booking_id' => $b5,
        'expected_version' => 1,
        'expected_amount' => '750.00',
        'csrf_token' => $customerCsrf,
    ])),
]);
$check($apiConfirm['status'] === 200 && ($apiConfirm['body']['payment']['status'] ?? '') === 'confirmed', 'HTTP API customer confirm_payment returns 200 and confirmed payload');

// api/complaints.php rejects direct cash_discrepancy submission (directs to Booking History workflow)
$apiGeneralDiscrepancy = $spawnJson('http-complaint', [
    (string)$users['customer'],
    ROLE_CUSTOMER,
    $customerCsrf,
    base64_encode(json_encode([
        'action' => 'file',
        'booking_id' => $b5,
        'complaint_type' => 'cash_discrepancy',
        'subject' => 'Bypass test',
        'description' => 'Should be routed through payment discrepancy flow',
        'csrf_token' => $customerCsrf,
    ])),
]);
$check($apiGeneralDiscrepancy['status'] === 422, 'api/complaints.php directs cash_discrepancy submissions to dedicated Booking History action');

// ── 9. Server-Side Page Render & Terminology Checks ──────────
$workerDash = $spawnJson('render', [(string)$users['worker'], ROLE_WORKER, '/worker/dashboard.php', base64_encode(json_encode(['booking_id' => $b1]))]);
$check($workerDash['status'] === 200 && str_contains($workerDash['html'], 'Total Mutually Acknowledged Cash Earnings') && str_contains($workerDash['html'], 'Pending Cash Acknowledgments') && str_contains($workerDash['html'], 'Recent Cash Earnings History'), 'worker/dashboard.php renders mutually acknowledged KPIs, pending acknowledgments, and recent earnings');

$workerReports = $spawnJson('render', [(string)$users['worker'], ROLE_WORKER, '/worker/reports.php', base64_encode(json_encode([]))]);
$check($workerReports['status'] === 200 && str_contains($workerReports['html'], 'Cash Earnings History') && str_contains($workerReports['html'], 'Record Cash Payment'), 'worker/reports.php renders Cash Earnings History and Record Cash Payment action');

$customerHistory = $spawnJson('render', [(string)$users['customer'], ROLE_CUSTOMER, '/customer/history.php', base64_encode(json_encode([]))]);
$check($customerHistory['status'] === 200 && str_contains($customerHistory['html'], 'Awaiting Customer Confirmation') && str_contains($customerHistory['html'], 'Confirm Payment') && str_contains($customerHistory['html'], 'Report Discrepancy'), 'customer/history.php renders customer confirmation and discrepancy actions on pending payment booking');

$customerTrack = $spawnJson('render', [(string)$users['customer'], ROLE_CUSTOMER, '/customer/tracking.php', base64_encode(json_encode(['id' => $b3]))]);
$check($customerTrack['status'] === 200 && str_contains($customerTrack['html'], 'Confirm Payment') && str_contains($customerTrack['html'], 'Work complete'), 'customer/tracking.php renders cash acknowledgment controls cleanly on completed booking');

$adminBookings = $spawnJson('render', [(string)$users['admin'], ROLE_ADMIN, '/admin/bookings.php', base64_encode(json_encode([]))]);
$check(
    $adminBookings['status'] === 200
    && str_contains($adminBookings['html'], 'Mutually Acknowledged Cash')
    && str_contains($adminBookings['html'], 'Disputed Cash Records')
    && str_contains($adminBookings['html'], 'Cash Payment')
    && stripos($adminBookings['html'], 'platform revenue') === false,
    'admin/bookings.php displays payment oversight metrics without labeling totals as platform revenue'
);

$adminComplaints = $spawnJson('render', [(string)$users['admin'], ROLE_ADMIN, '/admin/complaints.php', base64_encode(json_encode(['tab' => 'complaints', 'edit' => (int)$b4Dispute['complaint_id']]))]);
$check(
    $adminComplaints['status'] === 200
    && str_contains($adminComplaints['html'], 'Cash Payment Discrepancy Review (No Automatic Suspension)')
    && str_contains($adminComplaints['html'], 'Worker reported cash:'),
    'admin/complaints.php edit panel displays linked cash payment record and non-suspension notice'
);

// ── 10. Regression Check: Multiple Booking Offers & Auto-Decline ─
$bookingStatusType = (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'status'")->fetchColumn();
if (str_contains($bookingStatusType, "'unavailable_conflict'")) {
    putenv('FIXITPRO_MULTIPLE_BOOKING_OFFERS=1');
    $offerSlot = date('Y-m-d 10:00:00', strtotime('+14 days'));
    $offer1 = $customerSvc->createBooking($users['customer'], $users['worker2'], $categoryId, $offerSlot, 'Detailed job offer number one for complete household cleaning service repair and inspection here in Bacolod City.', '123 Lacson Street, Villamonte, Bacolod City', 10.6765, 122.9509, null, false, 2, true);
    $cust2Svc = new BookingService($pdo, $users['customer2'], ROLE_CUSTOMER);
    $offer2 = $cust2Svc->createBooking($users['customer2'], $users['worker2'], $categoryId, $offerSlot, 'Detailed job offer number two for complete household cleaning service repair and inspection here in Bacolod City.', '123 Lacson Street, Villamonte, Bacolod City', 10.6765, 122.9509, null, false, 2, true);
    $check((int)$offer1['booking_id'] > 0 && (int)$offer2['booking_id'] > 0, 'Multiple overlapping pending booking offers created for customer and customer2');

    $fetchBooking->execute([(int)$offer1['booking_id']]);
    (new BookingService($pdo, $users['worker2'], ROLE_WORKER))->accept($fetchBooking->fetch());
    $fetchBooking->execute([(int)$offer2['booking_id']]);
    $offer2After = $fetchBooking->fetch();
    $check($offer2After['status'] === 'unavailable_conflict', 'Accepting one multiple booking offer still transitions overlapping offer to unavailable_conflict cleanly');
    $expectException(fn() => $paySvc->recordCash((int)$offer2['booking_id'], $users['worker2'], '300.00'), 422, 'Unavailable-conflict booking offer rejects cash payment creation');
} else {
    echo "SKIP: Multiple booking offers regression skipped on pre-offers schema clone.\n";
}

} finally {
    legacyTestCleanup($pdo, 'cash-ack', $suffix, $before, $triggers);
}
echo PHP_EOL . "ALL CASH PAYMENT ACKNOWLEDGMENT CHECKS PASSED ({$passCount} assertions)." . PHP_EOL;
