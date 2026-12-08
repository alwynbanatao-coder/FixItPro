<?php
declare(strict_types=1);
if (getenv('DB_NAME') !== 'skilledworker_backupdb_test' || getenv('DB_PORT') !== '3307') {
    throw new RuntimeException('Phase 4C tests require the isolated test database on port 3307.');
}
$argv[1] = 'library';
require __DIR__ . '/test_specific_quote_travel_phase4a.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';

function p4cfixtureCommand(string $mode, ?array $data = null): string {
    $process = proc_open([PHP_BINARY, __DIR__ . '/test_specific_quote_travel_phase4a.php', $mode],
        [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Fixture process unavailable.');
    fwrite($pipes[0], $data === null ? '' : json_encode($data, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException($mode . ': ' . $err . $out);
    return $out;
}

function p4carrive(PDO $p, array $fixture): array {
    $bid = (int)$fixture['bid']; $fx = $fixture['fx'];
    $service = new SpecificQuoteTravelService($p);
    p4alogin((int)$fx['worker'], 'worker');
    $auth = $service->requestReadiness($bid, 20, bin2hex(random_bytes(16)));
    p4alogin((int)$fx['customer'], 'customer');
    $service->confirmReadiness($bid, (int)$auth['id'], !empty($fixture['recipient']));
    p4alogin((int)$fx['worker'], 'worker');
    $service->depart($bid);
    $now = (int)round(microtime(true) * 1000);
    $p->prepare('INSERT INTO worker_locations(worker_id,booking_id,lat,lng,accuracy_m,fix_timestamp_ms,updated_at) VALUES (?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE booking_id=VALUES(booking_id),lat=VALUES(lat),lng=VALUES(lng),accuracy_m=VALUES(accuracy_m),fix_timestamp_ms=VALUES(fix_timestamp_ms),updated_at=NOW()')
        ->execute([(int)$fx['worker'], $bid, '10.67650000', '122.95090000', '10.00', $now]);
    $service->confirmWorkerArrival($bid, 'gps');
    p4alogin((int)$fx['customer'], 'customer');
    $service->confirmCustomerArrival($bid, !empty($fixture['recipient']));
    return SpecificQuoteTravelService::latestForBooking($p, $bid);
}

$p = getDB();
$p->exec("SET time_zone='+08:00'");
if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
    throw new RuntimeException('Phase 4C connected database isolation failed.');
}
if (session_status() === PHP_SESSION_NONE) session_start();
$before = p4asnapshot($p);
$triggers = p4atriggers($p);

// Scenario 0: Premature safety before arrival + Order A (customer -> worker) + scope init + idempotency + completion blocked
$fx0 = json_decode(p4cfixtureCommand('browser_setup'), true, 512, JSON_THROW_ON_ERROR);
try {
    $bid = (int)$fx0['bid']; $fx = $fx0['fx'];
    $service = new SpecificQuoteTravelService($p);
    p4alogin((int)$fx['customer'], 'customer');
    p4areject(fn() => $service->acknowledgeCustomerSafety($bid), 'Safety acknowledgment rejected before mutual arrival', 'Verified mutual arrival');
    p4alogin((int)$fx['worker'], 'worker');
    p4areject(fn() => $service->acknowledgeWorkerSafety($bid), 'Worker safety acknowledgment rejected before mutual arrival', 'Verified mutual arrival');
    p4areject(fn() => $service->startWork($bid), 'Start work rejected before mutual arrival', 'Verified mutual arrival');

    $arrived = p4carrive($p, $fx0);
    p4acheck($arrived['arrival_verified_at'] !== null, 'Scenario 0: mutual arrival verified');

    // DB constraint checks
    $p->beginTransaction();
    try {
        p4areject(fn() => $p->prepare('UPDATE booking_travel_authorizations SET safety_verified_at=NOW() WHERE id=?')->execute([(int)$arrived['id']]), 'DB rejects safety_verified_at without both acknowledgments', 'ck_4c_mutual_safety');
        p4areject(fn() => $p->prepare('UPDATE booking_travel_authorizations SET work_started_at=NOW() WHERE id=?')->execute([(int)$arrived['id']]), 'DB rejects work_started_at without safety_verified_at', 'ck_4c_mutual_safety');
    } finally { $p->rollBack(); }

    // Foreign user & premature start
    p4alogin((int)$fx['otherCustomer'], 'customer');
    p4areject(fn() => $service->acknowledgeCustomerSafety($bid), 'Foreign customer cannot acknowledge safety', 'access denied');
    p4alogin((int)$fx['otherWorker'], 'worker');
    p4areject(fn() => $service->acknowledgeWorkerSafety($bid), 'Foreign worker cannot acknowledge safety', 'access denied');
    p4alogin((int)$fx['worker'], 'worker');
    p4areject(fn() => $service->startWork($bid), 'Start work rejected when neither party acknowledged safety', 'acknowledge on-site safety');

    // Order A: Customer first -> premature start rejected -> Worker second -> startWork succeeds
    p4alogin((int)$fx['customer'], 'customer');
    $s1 = $service->acknowledgeCustomerSafety($bid);
    p4acheck(!empty($s1['customer_safety_acknowledged_at']) && $s1['safety_verified_at'] === null, 'Customer acknowledgment alone does not verify mutual safety');
    p4acheck(!empty($service->acknowledgeCustomerSafety($bid)['customer_safety_acknowledged_at']), 'Duplicate customer safety acknowledgment is idempotent');
    p4alogin((int)$fx['worker'], 'worker');
    p4areject(fn() => $service->startWork($bid), 'Start work rejected with only unilateral customer safety acknowledgment', 'acknowledge on-site safety');

    // Insert an unapproved staged service & cancelled service in booking_requested_services to verify scope exclusion
    $stagedSid = (int)$p->query("SELECT id FROM service_catalog WHERE id NOT IN (SELECT service_id FROM booking_requested_services WHERE booking_id={$bid}) ORDER BY id ASC LIMIT 2")->fetchColumn();
    $p->prepare("INSERT INTO booking_requested_services(booking_id,service_id,service_name_snapshot,quantity,quantity_unit,progress_status) VALUES (?,?,'Unapproved Staged Service',1,'Job','staged')")
        ->execute([$bid, $stagedSid]);

    $s2 = $service->acknowledgeWorkerSafety($bid);
    p4acheck(!empty($s2['worker_safety_acknowledged_at']) && !empty($s2['safety_verified_at']), 'Worker second acknowledgment completes mutual safety');
    p4acheck(!empty($service->acknowledgeWorkerSafety($bid)['safety_verified_at']), 'Duplicate worker safety acknowledgment is idempotent');

    // Legacy BookingService::start() still blocked on specific_quote
    $bRow = $p->query("SELECT * FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
    p4areject(fn() => (new BookingService($p, (int)$fx['worker'], 'worker'))->start($bRow), 'Legacy BookingService::start() remains blocked on specific_quote', 'legacy job execution');

    p4acheck($service->startWork($bid) === 'in_progress', 'startWork() transitions arrived -> in_progress after mutual safety');
    p4acheck($service->startWork($bid) === 'in_progress', 'Duplicate startWork() is idempotent');
    $qHist = $p->prepare("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=? AND to_status='in_progress'");
    $qHist->execute([$bid]);
    p4acheck((int)$qHist->fetchColumn() === 1, 'Duplicate startWork() records single in_progress history row');

    // Verify execution scope: agreed service is in_progress, staged service stays staged
    $agreedStatus = $p->query("SELECT progress_status FROM booking_requested_services WHERE booking_id={$bid} AND progress_status='in_progress'")->fetchAll(PDO::FETCH_COLUMN);
    $stagedStatus = $p->query("SELECT progress_status FROM booking_requested_services WHERE booking_id={$bid} AND service_id={$stagedSid}")->fetchColumn();
    p4acheck(count($agreedStatus) >= 1 && $stagedStatus === 'staged', 'Execution scope initializes agreed services and excludes staged additions');

    // Phase 4D/5 completion still blocked
    $bInProg = $p->query("SELECT * FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
    p4areject(fn() => (new BookingService($p, (int)$fx['worker'], 'worker'))->complete($bInProg), 'Completion remains blocked before Phase 4D/5', 'legacy');

    // API & UI checks
    [$codeS, $stOut] = p4asub('api/booking_status.php', (int)$fx['customer'], 'customer', 'GET', [], ['id' => (string)$bid]);
    $st = json_decode($stOut, true);
    p4acheck($codeS === 0 && $st['status'] === 'in_progress' && $st['safety_verified_at'] !== null && $st['work_started_at'] !== null, 'booking_status.php reports safety_verified_at and work_started_at');
} finally {
    p4cfixtureCommand('browser_cleanup', $fx0);
}

// Scenario 1: Order B (worker -> customer) + third-party recipient + expired credential block
$fx1 = json_decode(p4cfixtureCommand('browser_setup'), true, 512, JSON_THROW_ON_ERROR);
try {
    $bid = (int)$fx1['bid']; $fx = $fx1['fx'];
    $p->prepare('UPDATE bookings SET recipient_name=?,recipient_phone=?,recipient_consent_at=NOW() WHERE id=?')
        ->execute(['Synthetic Adult Recipient', '09123456789', $bid]);
    $fx1['recipient'] = true;
    p4carrive($p, $fx1);
    $service = new SpecificQuoteTravelService($p);

    // Order B: Worker first
    p4alogin((int)$fx['worker'], 'worker');
    $w1 = $service->acknowledgeWorkerSafety($bid);
    p4acheck(!empty($w1['worker_safety_acknowledged_at']) && $w1['safety_verified_at'] === null, 'Worker acknowledgment alone does not verify mutual safety');
    p4areject(fn() => $service->startWork($bid), 'Start work rejected with only unilateral worker safety acknowledgment', 'acknowledge on-site safety');

    // Customer requires recipient check on third-party booking
    p4alogin((int)$fx['customer'], 'customer');
    p4areject(fn() => $service->acknowledgeCustomerSafety($bid, false), 'Third-party booking requires recipient safety check', 'authorized recipient');
    $c2 = $service->acknowledgeCustomerSafety($bid, true);
    p4acheck(!empty($c2['safety_verified_at']) && (int)$c2['customer_safety_recipient_checked'] === 1, 'Customer second acknowledgment with recipient check completes mutual safety');

    // Expired credential blocks startWork
    $p->exec("UPDATE worker_certifications SET expiry_date = CURRENT_DATE - INTERVAL 1 DAY WHERE worker_id = {$fx['profile']}");
    p4alogin((int)$fx['worker'], 'worker');
    p4areject(fn() => $service->startWork($bid), 'Expired worker credential blocks startWork()', 'credentials');
} finally {
    p4cfixtureCommand('browser_cleanup', $fx1);
}

// Scenario 2: Unsafe conditions withdrawal without acknowledging safety + concurrent startWork vs emergencyWithdraw
$fx2 = json_decode(p4cfixtureCommand('browser_setup'), true, 512, JSON_THROW_ON_ERROR);
try {
    $bid = (int)$fx2['bid']; $fx = $fx2['fx'];
    p4carrive($p, $fx2);
    $service = new SpecificQuoteTravelService($p);
    // Customer withdraws due to unsafe conditions without acknowledging safety
    p4alogin((int)$fx['customer'], 'customer');
    p4acheck($service->emergencyWithdraw($bid, 'Unsafe electrical hazard observed on-site before work.') === 'cancelled', 'Customer can withdraw for unsafe conditions without acknowledging safety');
    $authW = SpecificQuoteTravelService::latestForBooking($p, $bid);
    p4acheck($authW['status'] === 'withdrawn' && $authW['customer_safety_acknowledged_at'] === null && $authW['arrival_verified_at'] !== null, 'Unsafe withdrawal preserves arrival evidence without safety acknowledgment');
} finally {
    p4cfixtureCommand('browser_cleanup', $fx2);
}

$fx3 = json_decode(p4cfixtureCommand('browser_setup'), true, 512, JSON_THROW_ON_ERROR);
try {
    $bid = (int)$fx3['bid']; $fx = $fx3['fx'];
    p4carrive($p, $fx3);
    $service = new SpecificQuoteTravelService($p);
    p4alogin((int)$fx['customer'], 'customer');
    $service->acknowledgeCustomerSafety($bid);
    p4alogin((int)$fx['worker'], 'worker');
    $service->acknowledgeWorkerSafety($bid);
    [$a, $b] = p4aconcurrent('start_work', (int)$fx['worker'], $bid, 0, null, 'emergency_worker', (int)$fx['worker']);
    $wins = ($a['code'] === 0 ? 1 : 0) + ($b['code'] === 0 ? 1 : 0);
    $bEnd = $p->query("SELECT status,started_at FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
    $aEnd = SpecificQuoteTravelService::latestForBooking($p, $bid);
    p4acheck($wins >= 1 && in_array($bEnd['status'], ['in_progress','cancelled'], true)
        && (($bEnd['status'] === 'in_progress' && $aEnd['work_started_at'] !== null && $aEnd['status'] === 'departed')
            || ($bEnd['status'] === 'cancelled' && $aEnd['status'] === 'withdrawn')),
        'Concurrent startWork vs emergencyWithdraw ends in coherent in_progress or cancelled state');
} finally {
    p4cfixtureCommand('browser_cleanup', $fx3);
}

p4acheck($before === p4asnapshot($p) && $triggers === p4atriggers($p), 'Phase 4C fixtures restore exact test rows and trigger fingerprints');
echo "ALL PHASE 4C SAFETY & WORK-START CHECKS PASSED\n";
