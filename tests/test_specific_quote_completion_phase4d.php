<?php
declare(strict_types=1);
if (getenv('DB_NAME') !== 'skilledworker_backupdb_test' || getenv('DB_PORT') !== '3307') {
    throw new RuntimeException('Phase 4D tests require the isolated test database on port 3307.');
}
$argv[1] = 'library';
require __DIR__ . '/test_specific_quote_travel_phase4a.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';

function p4dfixtureCommand(string $mode, ?array $data = null): string {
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

function p4dstart(PDO $p, array $fixture): array {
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
    $service->acknowledgeCustomerSafety($bid, !empty($fixture['recipient']));
    p4alogin((int)$fx['worker'], 'worker');
    $service->acknowledgeWorkerSafety($bid);
    $service->startWork($bid);
    return SpecificQuoteTravelService::latestForBooking($p, $bid);
}

function p4dSubmitWithPhoto(SpecificQuoteTravelService $service, int $bookingId, array $outcomes, string $notes = ''): array {
    $temporary = tempnam(sys_get_temp_dir(), 'phase4d-proof-');
    if ($temporary === false) throw new RuntimeException('Could not create synthetic proof image.');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII=', true);
    if ($png === false || file_put_contents($temporary, $png) === false) {
        @unlink($temporary);
        throw new RuntimeException('Could not write synthetic proof image.');
    }
    try {
        return $service->submitCompletionReport($bookingId, $outcomes, $notes, [
            'name' => 'synthetic-proof.png',
            'tmp_name' => $temporary,
            'size' => filesize($temporary),
            'error' => UPLOAD_ERR_OK,
        ]);
    } finally {
        @unlink($temporary);
    }
}

function p4dRemoveProof(PDO $p, int $bookingId): void {
    $query = $p->prepare('SELECT proof_image FROM bookings WHERE id=?');
    $query->execute([$bookingId]);
    $relative = $query->fetchColumn();
    if (!is_string($relative) || !str_starts_with($relative, 'assets/uploads/proofs/')) return;
    $proofRoot = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'proofs');
    $realFile = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative));
    if ($proofRoot && $realFile && str_starts_with($realFile, $proofRoot . DIRECTORY_SEPARATOR) && is_file($realFile)) {
        unlink($realFile);
    }
}

$p = getDB();
$p->exec("SET time_zone='+08:00'");
if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
    throw new RuntimeException('Phase 4D connected database isolation failed.');
}
if (session_status() === PHP_SESSION_NONE) session_start();
$before = p4asnapshot($p);
$triggers = p4atriggers($p);

// Scenario 0: Premature completion, staged exclusion, partial completion, third-party confirmation, no auto-settlement
$fx0 = json_decode(p4dfixtureCommand('browser_setup'), true, 512, JSON_THROW_ON_ERROR);
try {
    $bid = (int)$fx0['bid']; $fx = $fx0['fx'];
    $service = new SpecificQuoteTravelService($p);
    p4alogin((int)$fx['worker'], 'worker');
    p4areject(fn() => $service->submitCompletionReport($bid, []), 'Completion report rejected before work starts', 'in progress');
    p4alogin((int)$fx['customer'], 'customer');
    p4areject(fn() => $service->confirmCompletion($bid), 'Customer confirmation rejected before work starts', 'in-progress');

    $p->prepare('UPDATE bookings SET recipient_name=?,recipient_phone=?,recipient_consent_at=NOW() WHERE id=?')
        ->execute(['Synthetic Adult Recipient', '09123456789', $bid]);
    $fx0['recipient'] = true;
    $started = p4dstart($p, $fx0);
    p4acheck($started['work_started_at'] !== null, 'Scenario 0: work started');

    // Add an unapproved staged service (must be excluded)
    $stagedSid = (int)$p->query("SELECT id FROM service_catalog WHERE id NOT IN (SELECT service_id FROM booking_requested_services WHERE booking_id={$bid}) ORDER BY id ASC LIMIT 1")->fetchColumn();
    $p->prepare("INSERT INTO booking_requested_services(booking_id,service_id,service_name_snapshot,quantity,quantity_unit,progress_status) VALUES (?,?,'Unapproved Staged Service',1,'Job','staged')")
        ->execute([$bid, $stagedSid]);

    $bRow = $p->query("SELECT * FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
    $agreed = SpecificQuoteTravelService::agreedServices($p, $bid, (int)$bRow['accepted_quotation_id']);
    p4acheck(count($agreed) >= 1, 'Agreed services loaded from accepted quotation snapshot');

    // DB constraint checks
    $p->beginTransaction();
    try {
        p4areject(fn() => $p->prepare("UPDATE booking_travel_authorizations SET completion_status='confirmed' WHERE id=?")->execute([(int)$started['id']]), 'DB rejects confirmed completion without timestamps', 'ck_4d_mutual_completion');
        p4areject(fn() => $p->prepare("UPDATE booking_travel_authorizations SET completion_status='disputed' WHERE id=?")->execute([(int)$started['id']]), 'DB rejects disputed completion without reason', 'ck_4d_mutual_completion');
    } finally { $p->rollBack(); }

    p4alogin((int)$fx['worker'], 'worker');
    // Staged service rejected in completion report
    $badOutcomes = [$stagedSid => ['status' => 'completed', 'reason' => '']];
    p4areject(fn() => p4dSubmitWithPhoto($service, $bid, $badOutcomes), 'Staged service rejected in completion report', 'agreed quotation services');

    // Incomplete service without reason rejected
    $firstSid = (int)$agreed[0]['service_id'];
    p4areject(fn() => p4dSubmitWithPhoto($service, $bid, [$firstSid => ['status' => 'not_completed', 'reason' => 'no']]), 'Incomplete service without reason rejected', 'reason');

    // Submit partial completion (not_completed with valid reason; or if 2 services, 1 completed + 1 not_completed)
    $outcomes = [];
    foreach ($agreed as $idx => $s) {
        $sid = (int)$s['service_id'];
        $outcomes[$sid] = $idx === 0
            ? ['status' => 'not_completed', 'reason' => 'Missing customer-supplied replacement valve.']
            : ['status' => 'completed', 'reason' => 'Tested and verified.'];
    }
    p4areject(fn() => $service->submitCompletionReport($bid, $outcomes, 'Missing proof photo.'), 'Completion report requires a proof photo', 'proof photo');
    $rep = p4dSubmitWithPhoto($service, $bid, $outcomes, 'Partial work completed cleanly.');
    p4acheck($rep['completion_status'] === 'submitted' && !empty($rep['worker_completion_submitted_at']), 'Itemized completion report submitted');
    p4acheck($service->submitCompletionReport($bid, $outcomes, 'Duplicate')['completion_status'] === 'submitted', 'Duplicate completion report is idempotent');

    // Legacy BookingService::complete() still blocked
    p4areject(fn() => (new BookingService($p, (int)$fx['worker'], 'worker'))->complete($bRow), 'Legacy BookingService::complete() remains blocked', 'legacy');

    // Customer confirmation requires recipient consultation
    p4alogin((int)$fx['customer'], 'customer');
    p4areject(fn() => $service->confirmCompletion($bid, false), 'Third-party completion requires recipient consultation', 'authorized recipient');
    p4acheck($service->confirmCompletion($bid, true) === 'completed', 'Customer completion confirmation finalizes booking');
    p4acheck($service->confirmCompletion($bid, true) === 'completed', 'Duplicate customer completion confirmation is idempotent');

    $bFinal = $p->query("SELECT status,completed_at,total_price,accepted_quotation_id FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
    $aFinal = SpecificQuoteTravelService::latestForBooking($p, $bid);
    $stagedAfter = $p->query("SELECT progress_status FROM booking_requested_services WHERE booking_id={$bid} AND service_id={$stagedSid}")->fetchColumn();
    $firstSvc = $p->query("SELECT progress_status,progress_notes FROM booking_requested_services WHERE booking_id={$bid} AND service_id={$firstSid}")->fetch(PDO::FETCH_ASSOC);
    p4acheck($bFinal['status'] === 'completed' && !empty($bFinal['completed_at']) && $bFinal['total_price'] === null
        && $aFinal['completion_status'] === 'confirmed' && !empty($aFinal['completion_verified_at'])
        && $stagedAfter === 'staged' && $firstSvc['progress_status'] === 'not_completed',
        'Mutual completion preserves itemized outcomes, excludes staged services, and defers settlement');
} finally {
    p4dRemoveProof($p, (int)$fx0['bid']);
    p4dfixtureCommand('browser_cleanup', $fx0);
}

// Scenario 1: Disputed / defective completion preserves records and blocks confirmation
$fx1 = json_decode(p4dfixtureCommand('browser_setup'), true, 512, JSON_THROW_ON_ERROR);
try {
    $bid = (int)$fx1['bid']; $fx = $fx1['fx'];
    p4dstart($p, $fx1);
    $service = new SpecificQuoteTravelService($p);
    $bRow = $p->query("SELECT * FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
    $agreed = SpecificQuoteTravelService::agreedServices($p, $bid, (int)$bRow['accepted_quotation_id']);
    $outcomes = [];
    foreach ($agreed as $s) $outcomes[(int)$s['service_id']] = ['status' => 'completed', 'reason' => 'Done'];
    p4alogin((int)$fx['worker'], 'worker');
    p4dSubmitWithPhoto($service, $bid, $outcomes, 'Completed.');
    p4alogin((int)$fx['customer'], 'customer');
    $disp = $service->disputeCompletion($bid, 'Pipe leak persists after worker left.');
    $bDisp = $p->query("SELECT status,requires_admin_review FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
    p4acheck($disp['completion_status'] === 'disputed' && $bDisp['status'] === 'in_progress' && (int)$bDisp['requires_admin_review'] === 1, 'Disputed completion flags admin review without finalizing completed');
    p4areject(fn() => $service->confirmCompletion($bid), 'Disputed completion cannot be confirmed', 'disputed');
} finally {
    p4dRemoveProof($p, (int)$fx1['bid']);
    p4dfixtureCommand('browser_cleanup', $fx1);
}

// Scenario 2: Emergency withdrawal during in_progress after completion report preserves performed-work evidence
$fx2 = json_decode(p4dfixtureCommand('browser_setup'), true, 512, JSON_THROW_ON_ERROR);
try {
    $bid = (int)$fx2['bid']; $fx = $fx2['fx'];
    p4dstart($p, $fx2);
    $service = new SpecificQuoteTravelService($p);
    $bRow = $p->query("SELECT * FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
    $agreed = SpecificQuoteTravelService::agreedServices($p, $bid, (int)$bRow['accepted_quotation_id']);
    $outcomes = [];
    foreach ($agreed as $s) $outcomes[(int)$s['service_id']] = ['status' => 'completed', 'reason' => 'Done'];
    p4alogin((int)$fx['worker'], 'worker');
    p4dSubmitWithPhoto($service, $bid, $outcomes, 'Performed work.');
    $service->emergencyWithdraw($bid, 'Sudden electrical safety hazard during wrap-up.');
    $aWithdrawn = SpecificQuoteTravelService::latestForBooking($p, $bid);
    p4acheck($aWithdrawn['status'] === 'withdrawn' && !empty($aWithdrawn['work_started_at']) && !empty($aWithdrawn['worker_completion_submitted_at']), 'Emergency withdrawal preserves performed-work and completion report evidence');
} finally {
    p4dRemoveProof($p, (int)$fx2['bid']);
    p4dfixtureCommand('browser_cleanup', $fx2);
}

// Scenario 3: Concurrent confirmCompletion vs disputeCompletion has exactly 1 winner
$fx3 = json_decode(p4dfixtureCommand('browser_setup'), true, 512, JSON_THROW_ON_ERROR);
try {
    $bid = (int)$fx3['bid']; $fx = $fx3['fx'];
    p4dstart($p, $fx3);
    $service = new SpecificQuoteTravelService($p);
    $bRow = $p->query("SELECT * FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
    $agreed = SpecificQuoteTravelService::agreedServices($p, $bid, (int)$bRow['accepted_quotation_id']);
    $outcomes = [];
    foreach ($agreed as $s) $outcomes[(int)$s['service_id']] = ['status' => 'completed', 'reason' => 'Done'];
    p4alogin((int)$fx['worker'], 'worker');
    p4dSubmitWithPhoto($service, $bid, $outcomes, 'Done.');
    [$a, $b] = p4aconcurrent('confirm_completion', (int)$fx['customer'], $bid, 0, null, 'dispute_completion', (int)$fx['customer']);
    $wins = ($a['code'] === 0 ? 1 : 0) + ($b['code'] === 0 ? 1 : 0);
    $aRace = SpecificQuoteTravelService::latestForBooking($p, $bid);
    $bRace = $p->query("SELECT status FROM bookings WHERE id={$bid}")->fetchColumn();
    p4acheck($wins === 1 && (
        ($aRace['completion_status'] === 'confirmed' && $bRace === 'completed')
        || ($aRace['completion_status'] === 'disputed' && $bRace === 'in_progress')
    ), 'Concurrent confirmCompletion vs disputeCompletion has exactly 1 winner and coherent state');
} finally {
    p4dRemoveProof($p, (int)$fx3['bid']);
    p4dfixtureCommand('browser_cleanup', $fx3);
}

// Scenario 4: Submitted or disputed completion does not block unrelated future bookings, while ongoing physical work still blocks
$p->beginTransaction();
try {
    $fx4 = p4afixture($p);
    $todayManila = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    $futureDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+3 days')->format('Y-m-d');
    $qSvc = new QuotationRequestService($p);
    $tSvc = new SpecificQuoteTravelService($p);
    $createAccepted = static function (string $slotFuture, string $slotToday) use ($p, $qSvc, $fx4): int {
        p4alogin($fx4['customer'], 'customer');
        $bid = $qSvc->create([
            'services' => (string)$fx4['services'][0],
            'worker_id' => (string)$fx4['worker'],
            'preferred_at' => $slotFuture,
            'description' => 'Phase 4D active-job slot test',
            'barangay' => 'Barangay 1',
            'street' => 'Synthetic Lacson Street',
            'house_or_landmark' => 'Near synthetic landmark',
            'lat' => '10.6765',
            'lng' => '122.9509',
            'pin_confirmed' => '1',
            'request_key' => bin2hex(random_bytes(16)),
        ]);
        p4alogin($fx4['worker'], 'worker');
        $qid = $qSvc->offer($bid, [
            'proposed_at' => $slotFuture,
            'duration_minutes' => '60',
            'labor' => [$fx4['services'][0] => p4afixedLabor('500.00')],
        ]);
        p4alogin($fx4['customer'], 'customer');
        $qSvc->accept($bid, $qid);
        $p->prepare('UPDATE bookings SET scheduled_at=? WHERE id=?')->execute([$slotToday, $bid]);
        return $bid;
    };

    $bidA = $createAccepted($futureDate . ' 10:00:00', $todayManila . ' 10:00:00');
    $bidB = $createAccepted($futureDate . ' 13:00:00', $todayManila . ' 13:00:00');
    $bidC = $createAccepted($futureDate . ' 17:00:00', $todayManila . ' 17:00:00');

    // Start work on Job A (completion_status='none') -> genuine active-job conflict blocks Job B
    p4dstart($p, ['bid' => $bidA, 'fx' => $fx4]);
    p4alogin($fx4['worker'], 'worker');
    p4areject(fn() => $tSvc->requestReadiness($bidB, 20, bin2hex(random_bytes(16))), 'Ongoing physical work on Job A blocks Job B readiness', 'Another job is already active');

    // Submit completion on Job A -> Job A stays in_progress/submitted, but Job B can now depart and start work
    $bA = $p->query("SELECT * FROM bookings WHERE id={$bidA}")->fetch(PDO::FETCH_ASSOC);
    $agreedA = SpecificQuoteTravelService::agreedServices($p, $bidA, (int)$bA['accepted_quotation_id']);
    $outA = [];
    foreach ($agreedA as $s) $outA[(int)$s['service_id']] = ['status' => 'completed', 'reason' => 'Done'];
    p4dSubmitWithPhoto($tSvc, $bidA, $outA, 'Job A finished.');
    p4acheck(count(ActiveJobPolicy::sessions($p, $fx4['worker'])) === 0, 'Submitted completion releases worker physical active-job slot');

    // Dispute Job A -> still does not block Job B
    p4alogin($fx4['customer'], 'customer');
    $tSvc->disputeCompletion($bidA, 'Customer disputes Job A quality.');
    p4acheck(count(ActiveJobPolicy::sessions($p, $fx4['worker'])) === 0, 'Disputed completion does not occupy worker physical active-job slot');
    p4acheck($p->query("SELECT status FROM bookings WHERE id={$bidA}")->fetchColumn() === 'in_progress', 'Disputed Job A remains unresolved without auto-confirmation');

    // Worker can depart and start work on Job B while Job A is disputed
    p4dstart($p, ['bid' => $bidB, 'fx' => $fx4]);
    p4acheck($p->query("SELECT status FROM bookings WHERE id={$bidB}")->fetchColumn() === 'in_progress', 'Worker started work on unrelated Job B while Job A is disputed');

    // Ongoing Job B still blocks Job C until Job B submits completion
    p4alogin($fx4['worker'], 'worker');
    p4areject(fn() => $tSvc->requestReadiness($bidC, 20, bin2hex(random_bytes(16))), 'Ongoing Job B still blocks Job C', 'Another job is already active');

    p4dRemoveProof($p, $bidA);
    p4dRemoveProof($p, $bidB);
    $p->rollBack();
} catch (Throwable $e) {
    if (isset($bidA)) p4dRemoveProof($p, (int)$bidA);
    if (isset($bidB)) p4dRemoveProof($p, (int)$bidB);
    if ($p->inTransaction()) $p->rollBack();
    throw $e;
}

p4acheck($before === p4asnapshot($p) && $triggers === p4atriggers($p), 'Phase 4D fixtures restore exact test rows and trigger fingerprints');
echo "ALL PHASE 4D MUTUAL COMPLETION CHECKS PASSED\n";
