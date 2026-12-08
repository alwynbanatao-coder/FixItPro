<?php
declare(strict_types=1);
if (getenv('DB_NAME') !== 'skilledworker_backupdb_test' || getenv('DB_PORT') !== '3307') {
    throw new RuntimeException('Phase 5B tests require the isolated test database on port 3307.');
}
$argv[1] = 'library';
require __DIR__ . '/test_specific_quote_travel_phase4a.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteSettlementService.php';
require_once __DIR__ . '/../includes/classes/PaymentAcknowledgmentService.php';

function p5bFixedLabor(string $amount): array {
    return ['method' => 'fixed', 'amount' => $amount, 'scope_note' => 'Complete all agreed synthetic service tasks'];
}

$p = getDB();
$p->exec("SET time_zone='+08:00'");
if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
    throw new RuntimeException('Phase 5B connected database isolation failed.');
}
if (session_status() === PHP_SESSION_NONE) session_start();
$before = p4asnapshot($p);
$triggers = p4atriggers($p);

// 1. Transactional unit checks: decimal parsing, on-site variation, full/partial settlement, payment mismatch & mutual ack
$p->beginTransaction();
try {
    $fx = p4afixture($p);
    $todayManila = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    $futureDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+3 days')->format('Y-m-d');
    $qSvc = new QuotationRequestService($p);
    $tSvc = new SpecificQuoteTravelService($p);
    $sSvc = new SpecificQuoteSettlementService($p);
    $paySvc = new PaymentAcknowledgmentService($p);

    // Exact decimal parser checks
    p4acheck(SpecificQuoteSettlementService::parseCents('1234.50', 'Amt') === 123450, 'parseCents converts exact decimal to integer cents');
    p4areject(fn() => SpecificQuoteSettlementService::parseCents('12.345', 'Amt'), 'parseCents rejects 3 decimal places', 'at most 2 decimal');
    p4areject(fn() => SpecificQuoteSettlementService::parseCents('-5.00', 'Amt'), 'parseCents rejects negative amounts', 'non-negative');

    // Create, accept, depart, arrive, safety, start work on Job A (1 service initially)
    p4alogin($fx['customer'], 'customer');
    $bid = $qSvc->create([
        'services' => (string)$fx['services'][0],
        'worker_id' => (string)$fx['worker'],
        'preferred_at' => $futureDate . ' 10:00:00',
        'description' => 'Phase 5B settlement and variation test booking',
        'barangay' => 'Barangay 1',
        'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark',
        'lat' => '10.6765',
        'lng' => '122.9509',
        'pin_confirmed' => '1',
        'request_key' => bin2hex(random_bytes(16)),
    ]);
    p4alogin($fx['worker'], 'worker');
    $qid1 = $qSvc->offer($bid, [
        'proposed_at' => $futureDate . ' 10:00:00',
        'duration_minutes' => '60',
        'labor' => [$fx['services'][0] => p5bFixedLabor('500.00')],
    ]);
    p4alogin($fx['customer'], 'customer');
    $qSvc->accept($bid, $qid1);
    $p->prepare('UPDATE bookings SET scheduled_at=? WHERE id=?')->execute([$todayManila . ' 10:00:00', $bid]);

    p4alogin($fx['worker'], 'worker');
    $auth = $tSvc->requestReadiness($bid, 20, bin2hex(random_bytes(16)));
    p4alogin($fx['customer'], 'customer');
    $tSvc->confirmReadiness($bid, (int)$auth['id'], false);
    p4alogin($fx['worker'], 'worker');
    $tSvc->depart($bid);
    $nowMs = (int)round(microtime(true) * 1000);
    $p->prepare('INSERT INTO worker_locations(worker_id,booking_id,lat,lng,accuracy_m,fix_timestamp_ms,updated_at) VALUES (?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE booking_id=VALUES(booking_id),lat=VALUES(lat),lng=VALUES(lng),accuracy_m=VALUES(accuracy_m),fix_timestamp_ms=VALUES(fix_timestamp_ms),updated_at=NOW()')
        ->execute([$fx['worker'], $bid, '10.67650000', '122.95090000', '10.00', $nowMs]);
    $tSvc->confirmWorkerArrival($bid, 'gps');
    p4alogin($fx['customer'], 'customer');
    $tSvc->confirmCustomerArrival($bid, false);
    $tSvc->acknowledgeCustomerSafety($bid, false);
    p4alogin($fx['worker'], 'worker');
    $tSvc->acknowledgeWorkerSafety($bid);
    $tSvc->startWork($bid);

    // 1a. On-site additional-service variation during in_progress
    p4areject(fn() => $qSvc->reviseOffer($bid, [
        'on_site_variation' => '1',
        'change_address' => '1',
        'revision_note' => 'Attempted destination change.',
        'services' => (string)$fx['services'][0],
        'duration_minutes' => '60',
        'labor' => [$fx['services'][0] => p5bFixedLabor('500.00')],
    ]), 'On-site variation rejects destination change', 'destination cannot be changed');

    $variationInput = [
        'on_site_variation' => '1',
        'revision_note' => 'Adding second service discovered on-site.',
        'services' => $fx['services'][0] . ',' . $fx['services'][1],
        'duration_minutes' => '90',
        'labor' => [$fx['services'][0] => p5bFixedLabor('500.00'), $fx['services'][1] => p5bFixedLabor('300.00')],
    ];
    $qidVar = $qSvc->reviseOffer($bid, $variationInput);
    // Unapproved variation must not alter agreed services
    $bBeforeVar = $p->query("SELECT accepted_quotation_id, status, travel_started_at FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
    p4acheck((int)$bBeforeVar['accepted_quotation_id'] === $qid1, 'Unapproved variation does not change accepted_quotation_id');

    $qSvc->respond($bid, $qidVar, 'withdraw', 'Worker withdrew the first on-site variation for correction.');
    p4acheck($p->query("SELECT status FROM booking_quotations WHERE id={$qidVar}")->fetchColumn() === 'withdrawn'
        && (int)$p->query("SELECT accepted_quotation_id FROM bookings WHERE id={$bid}")->fetchColumn() === $qid1,
        'Worker can withdraw an offered on-site variation without changing the agreement');
    $qidVar = $qSvc->reviseOffer($bid, $variationInput);
    p4alogin($fx['customer'], 'customer');
    $qSvc->respond($bid, $qidVar, 'reject', 'Please correct the on-site variation details.');
    p4acheck($p->query("SELECT status FROM booking_quotations WHERE id={$qidVar}")->fetchColumn() === 'rejected'
        && (int)$p->query("SELECT accepted_quotation_id FROM bookings WHERE id={$bid}")->fetchColumn() === $qid1,
        'Customer can reject an offered on-site variation without changing the agreement');
    p4alogin($fx['worker'], 'worker');
    $qidVar = $qSvc->reviseOffer($bid, $variationInput);

    // Customer approves variation -> accepted_quotation_id updates to 800.00, status stays in_progress, evidence preserved
    p4alogin($fx['customer'], 'customer');
    $qSvc->accept($bid, $qidVar);
    $bAfterVar = $p->query("SELECT accepted_quotation_id, status, travel_started_at, arrival_verified_at FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
    $agreedVar = SpecificQuoteTravelService::agreedServices($p, $bid, $qidVar);
    p4acheck((int)$bAfterVar['accepted_quotation_id'] === $qidVar && $bAfterVar['status'] === 'in_progress'
        && $bAfterVar['travel_started_at'] === $bBeforeVar['travel_started_at']
        && count($agreedVar) === 2, 'Approved on-site variation updates scope and preserves execution evidence');

    // Payment before approved settlement is blocked
    p4alogin($fx['worker'], 'worker');
    p4areject(fn() => $paySvc->recordCash($bid, $fx['worker'], '800.00', 'Early cash'), 'Payment blocked before approved settlement', 'until a cash settlement is mutually approved');

    // Stale pending variation proposed before completion submission must be rejected after completion submission
    p4alogin($fx['worker'], 'worker');
    $qidStale = $qSvc->reviseOffer($bid, [
        'on_site_variation' => '1',
        'services' => $fx['services'][0] . ',' . $fx['services'][1],
        'quantities' => [$fx['services'][0] => '1', $fx['services'][1] => '1'],
        'duration_minutes' => 90,
        'labor' => [$fx['services'][0] => p5bFixedLabor('550.00'), $fx['services'][1] => p5bFixedLabor('300.00')],
        'revision_note' => 'Pending extra scope before completion.',
    ]);

    // 1b. Partial completion rejects 'full' settlement; 'partial' itemized settlement works
    $tSvc->submitCompletionReport($bid, [
        $fx['services'][0] => ['status' => 'completed', 'reason' => 'Done.'],
        $fx['services'][1] => ['status' => 'not_completed', 'reason' => 'Customer deferred second service.'],
    ], 'Partial completion.');
    p4alogin($fx['customer'], 'customer');
    p4areject(fn() => $qSvc->accept($bid, $qidStale), 'Stale pending variation rejected after completion submission', 'completion is submitted or disputed');
    p4alogin($fx['worker'], 'worker');
    p4areject(fn() => $qSvc->reviseOffer($bid, [
        'on_site_variation' => '1',
        'services' => $fx['services'][0] . ',' . $fx['services'][1],
        'quantities' => [$fx['services'][0] => '1', $fx['services'][1] => '1'],
        'duration_minutes' => 90,
        'labor' => [$fx['services'][0] => p5bFixedLabor('550.00'), $fx['services'][1] => p5bFixedLabor('300.00')],
        'revision_note' => 'Late variation after completion submission.',
    ]), 'Variation proposal rejected after completion submission', 'completion is submitted or disputed');
    p4acheck((int)$p->query("SELECT accepted_quotation_id FROM bookings WHERE id={$bid}")->fetchColumn() === $qidVar, 'Rejected late/stale variation preserves accepted_quotation_id');
    p4alogin($fx['customer'], 'customer');
    $tSvc->confirmCompletion($bid, false);

    p4alogin($fx['worker'], 'worker');
    p4areject(fn() => $sSvc->proposeSettlement($bid, '800.00', 'full', 'Trying full charge on partial work.'), 'Full settlement rejected when any agreed service is incomplete', 'all agreed services to be completed');
    p4areject(fn() => $sSvc->proposeSettlement($bid, '500.00', 'partial', 'Bad sum.', [['service_id' => $fx['services'][0], 'settled_amount' => '400.00']]), 'Itemized sum mismatch rejected', 'sum exactly');

    $set1 = $sSvc->proposeSettlement($bid, '500.00', 'partial', 'Completed service #1 only.', [
        ['service_id' => $fx['services'][0], 'settled_amount' => '500.00', 'note' => 'Completed'],
        ['service_id' => $fx['services'][1], 'settled_amount' => '0.00', 'note' => 'Not performed'],
    ]);
    p4acheck($set1['status'] === 'proposed' && (string)$set1['agreed_quote_total'] === '800.00' && (string)$set1['proposed_settlement_amount'] === '500.00', 'Partial settlement proposed with exact decimal snapshot');
    p4areject(fn() => $sSvc->approveSettlement((int)$set1['id']), 'Proposer cannot self-approve settlement', 'counterparty');

    // Customer disputes -> admin resolves to 450.00
    p4alogin($fx['customer'], 'customer');
    $dispSet = $sSvc->rejectOrDisputeSettlement((int)$set1['id'], 'disputed', 'Minor scratch requires PHP 50.00 deduction.');
    p4acheck($dispSet['status'] === 'disputed' && (int)$p->query("SELECT requires_admin_review FROM bookings WHERE id={$bid}")->fetchColumn() === 1, 'Disputed settlement flags admin review');

    p4alogin($fx['admin'], 'admin');
    $resSet = $sSvc->adminResolveSettlement((int)$set1['id'], '450.00', 'Agreed PHP 50.00 deduction.');
    p4acheck($resSet['status'] === 'admin_resolved' && (string)$resSet['approved_settlement_amount'] === '450.00', 'Admin resolves disputed settlement');

    // 1c. Independent customer-paid & worker-received payment acknowledgment + mismatch detection
    p4alogin($fx['customer'], 'customer');
    $pCust = $paySvc->customerRecordPaid($bid, $fx['customer'], '450.00', 'Paid PHP 450 cash.');
    p4acheck((string)$pCust['customer_reported_amount'] === '450.00' && $pCust['status'] === 'not_received', 'Customer-paid recorded independently without auto-verification');

    p4alogin($fx['worker'], 'worker');
    $pWork = $paySvc->recordCash($bid, $fx['worker'], '400.00', 'Only counted 400.');
    p4acheck($pWork['status'] === 'pending_customer' && (string)$pWork['reported_amount'] === '400.00', 'Worker records mismatched cash amount');

    // Customer reports discrepancy OR confirms updated amount
    p4alogin($fx['customer'], 'customer');
    $pPaid2 = $paySvc->customerRecordPaid($bid, $fx['customer'], '450.00', 'Rechecked 450.');
    p4acheck($pPaid2['status'] === 'disputed', 'Mismatched customer-paid vs worker-received marks payment disputed');
    p4areject(fn() => $paySvc->customerRecordPaid($bid, $fx['customer'], '400.00', 'Overwrite attempt'), 'Customer cannot overwrite payment while disputed', 'discrepancy review');
    p4alogin($fx['worker'], 'worker');
    p4areject(fn() => $paySvc->recordCash($bid, $fx['worker'], '450.00', 'Overwrite attempt'), 'Worker cannot overwrite payment while disputed', 'discrepancy review');
    $preservedPay = $p->query("SELECT customer_reported_amount, reported_amount FROM booking_payment_acknowledgments WHERE booking_id={$bid}")->fetch(PDO::FETCH_ASSOC);
    p4acheck((string)$preservedPay['customer_reported_amount'] === '450.00' && (string)$preservedPay['reported_amount'] === '400.00', 'Disputed payment preserves both parties original declarations');

    // 1d. Disputed completion also blocks on-site variation; zero-amount settlement requires no cash acknowledgment
    p4alogin($fx['customer'], 'customer');
    $bid0 = $qSvc->create([
        'worker_id' => (string)$fx['worker'],
        'services' => (string)$fx['services'][0],
        'preferred_at' => $futureDate . ' 13:00:00',
        'description' => 'Phase 5B disputed and zero settlement check',
        'barangay' => 'Barangay 1',
        'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark',
        'lat' => '10.6765',
        'lng' => '122.9509',
        'pin_confirmed' => '1',
        'request_key' => bin2hex(random_bytes(16)),
    ]);
    p4alogin($fx['worker'], 'worker');
    $qid0 = $qSvc->offer($bid0, ['proposed_at' => $futureDate . ' 13:00:00', 'duration_minutes' => '60', 'labor' => [$fx['services'][0] => p5bFixedLabor('500.00')]]);
    p4alogin($fx['customer'], 'customer');
    $qSvc->accept($bid0, $qid0);
    $p->prepare("UPDATE bookings SET scheduled_at=? WHERE id=?")->execute([$todayManila . ' 13:00:00', $bid0]);
    p4alogin($fx['worker'], 'worker');
    $auth0 = $tSvc->requestReadiness($bid0, 20, bin2hex(random_bytes(16)));
    p4alogin($fx['customer'], 'customer');
    $tSvc->confirmReadiness($bid0, (int)$auth0['id'], false);
    p4alogin($fx['worker'], 'worker');
    $tSvc->depart($bid0);
    $tSvc->confirmWorkerArrival($bid0, 'manual', 'Arrived at customer gate.', 'GPS unavailable.');
    p4alogin($fx['customer'], 'customer');
    $tSvc->confirmCustomerArrival($bid0, false);
    $tSvc->acknowledgeCustomerSafety($bid0, false);
    p4alogin($fx['worker'], 'worker');
    $tSvc->acknowledgeWorkerSafety($bid0);
    $tSvc->startWork($bid0);
    $tSvc->submitCompletionReport($bid0, [$fx['services'][0] => ['status' => 'completed', 'reason' => 'Done']], 'Done.');
    p4alogin($fx['customer'], 'customer');
    $tSvc->disputeCompletion($bid0, 'Work incomplete and needs correction.', false);
    p4alogin($fx['worker'], 'worker');
    p4areject(fn() => $qSvc->reviseOffer($bid0, [
        'on_site_variation' => '1',
        'services' => (string)$fx['services'][0],
        'quantities' => [$fx['services'][0] => '1'],
        'duration_minutes' => 60,
        'labor' => [$fx['services'][0] => p5bFixedLabor('550.00')],
        'revision_note' => 'Variation after completion dispute.',
    ]), 'Variation rejected after completion dispute', 'completion is submitted or disputed');
    $tSvc->emergencyWithdraw($bid0, 'Withdrawing after disputed work to settle at zero.');
    $zeroSet = $sSvc->proposeSettlement($bid0, '0.00', 'withdrawal_adjustment', 'No charge due to incomplete work.');
    p4alogin($fx['customer'], 'customer');
    $zeroApp = $sSvc->approveSettlement((int)$zeroSet['id']);
    p4acheck($zeroApp['status'] === 'approved' && (string)$zeroApp['approved_settlement_amount'] === '0.00', 'Zero-amount settlement approved cleanly');
    p4areject(fn() => $paySvc->customerRecordPaid($bid0, $fx['customer'], '1.00', 'No cash'), 'Zero-amount settlement blocks customer cash recording', 'until a cash settlement is mutually approved');
    p4alogin($fx['worker'], 'worker');
    p4areject(fn() => $paySvc->recordCash($bid0, $fx['worker'], '1.00', 'No cash'), 'Zero-amount settlement blocks worker cash recording', 'until a cash settlement is mutually approved');

    // 1e. Conditional full settlement: original quotation, latest revision, and idempotent duplicate prevention
    $fullFlow = function (bool $useRevision) use ($p, $fx, $qSvc, $tSvc, $sSvc, $todayManila, $futureDate): int {
        p4alogin((int)$fx['customer'], 'customer');
        $bidFull = $qSvc->create([
            'worker_id' => (string)$fx['worker'],
            'services' => (string)$fx['services'][0],
            'preferred_at' => $futureDate . ' 13:00:00',
            'description' => 'Synthetic conditional full settlement workflow',
            'barangay' => 'Barangay 1',
            'street' => 'Synthetic Lacson Street',
            'house_or_landmark' => 'Near synthetic landmark',
            'lat' => '10.6765',
            'lng' => '122.9509',
            'pin_confirmed' => '1',
            'request_key' => bin2hex(random_bytes(16)),
        ]);
        p4alogin((int)$fx['worker'], 'worker');
        $qidFull = $qSvc->offer($bidFull, [
            'proposed_at' => $futureDate . ' 13:00:00',
            'duration_minutes' => '60',
            'labor' => [$fx['services'][0] => p5bFixedLabor('500.00')],
        ]);
        p4alogin((int)$fx['customer'], 'customer');
        $qSvc->accept($bidFull, $qidFull);

        if ($useRevision) {
            p4alogin((int)$fx['worker'], 'worker');
            $revision = $qSvc->reviseOffer($bidFull, [
                'revision_note' => 'Approved synthetic revised quotation amount.',
                'services' => (string)$fx['services'][0],
                'duration_minutes' => '60',
                'proposed_at' => $futureDate . ' 13:00:00',
                'labor' => [$fx['services'][0] => p5bFixedLabor('550.00')],
            ]);
            p4alogin((int)$fx['customer'], 'customer');
            $qSvc->accept($bidFull, $revision);
        }

        $p->prepare("UPDATE bookings SET scheduled_at=? WHERE id=?")
            ->execute([$todayManila . ' 13:00:00', $bidFull]);
        p4alogin((int)$fx['worker'], 'worker');
        $authFull = $tSvc->requestReadiness($bidFull, 20, bin2hex(random_bytes(16)));
        p4alogin((int)$fx['customer'], 'customer');
        $tSvc->confirmReadiness($bidFull, (int)$authFull['id'], false);
        p4alogin((int)$fx['worker'], 'worker');
        $tSvc->depart($bidFull);
        $tSvc->confirmWorkerArrival($bidFull, 'manual', 'Synthetic full-completion arrival.', 'GPS unavailable.');
        p4alogin((int)$fx['customer'], 'customer');
        $tSvc->confirmCustomerArrival($bidFull, false);
        $tSvc->acknowledgeCustomerSafety($bidFull, false);
        p4alogin((int)$fx['worker'], 'worker');
        $tSvc->acknowledgeWorkerSafety($bidFull);
        $tSvc->startWork($bidFull);
        $tSvc->submitCompletionReport($bidFull, [
            $fx['services'][0] => ['status' => 'completed', 'reason' => 'All agreed service work completed.'],
        ], 'All agreed work completed.');
        p4alogin((int)$fx['customer'], 'customer');
        $tSvc->confirmCompletion($bidFull, false);
        return $bidFull;
    };

    $bidFullOriginal = $fullFlow(false);
    $fullOriginal = SpecificQuoteSettlementService::latestForBooking($p, $bidFullOriginal);
    p4acheck($fullOriginal !== null
        && $fullOriginal['status'] === 'approved'
        && $fullOriginal['settlement_type'] === 'full'
        && (string)$fullOriginal['approved_settlement_amount'] === '500.00',
        'Full completion automatically establishes the original approved quotation amount');
    p4acheck((int)$p->query("SELECT COUNT(*) FROM booking_settlements WHERE booking_id={$bidFullOriginal}")->fetchColumn() === 1,
        'Original full completion settlement is duplicate-safe');

    $bidFullRevision = $fullFlow(true);
    $fullRevision = SpecificQuoteSettlementService::latestForBooking($p, $bidFullRevision);
    p4acheck($fullRevision !== null
        && $fullRevision['status'] === 'approved'
        && (string)$fullRevision['approved_settlement_amount'] === '550.00',
        'Full completion automatically establishes the latest accepted revised quotation amount');
    $p4SettlementCount = (int)$p->query("SELECT COUNT(*) FROM booking_settlements WHERE booking_id={$bidFullRevision}")->fetchColumn();
    (new SpecificQuoteSettlementService($p))->ensureFullCompletionSettlement($bidFullRevision);
    p4acheck((int)$p->query("SELECT COUNT(*) FROM booking_settlements WHERE booking_id={$bidFullRevision}")->fetchColumn() === $p4SettlementCount,
        'Revised full completion settlement remains idempotent');

    $p->rollBack();
} catch (Throwable $e) {
    if ($p->inTransaction()) $p->rollBack();
    throw $e;
}

// 2. HTTP & Admin UI check + cleanup restoration
$proc = proc_open([PHP_BINARY, __DIR__ . '/test_specific_quote_travel_phase4a.php', 'browser_setup'], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
fwrite($pipes[0], ''); fclose($pipes[0]);
$fxJson = json_decode(stream_get_contents($pipes[1]), true, 512, JSON_THROW_ON_ERROR);
fclose($pipes[1]); fclose($pipes[2]); proc_close($proc);
try {
    $bid = (int)$fxJson['bid']; $fx = $fxJson['fx'];
    $tSvc = new SpecificQuoteTravelService($p);
    p4alogin((int)$fx['worker'], 'worker');
    $auth = $tSvc->requestReadiness($bid, 20, bin2hex(random_bytes(16)));
    p4alogin((int)$fx['customer'], 'customer');
    $tSvc->confirmReadiness($bid, (int)$auth['id'], false);
    p4alogin((int)$fx['worker'], 'worker');
    $tSvc->depart($bid);
    $tSvc->confirmWorkerArrival($bid, 'manual', 'At customer gate.', 'GPS unavailable.');
    p4alogin((int)$fx['customer'], 'customer');
    $tSvc->confirmCustomerArrival($bid, false);
    $tSvc->acknowledgeCustomerSafety($bid, false);
    p4alogin((int)$fx['worker'], 'worker');
    $tSvc->acknowledgeWorkerSafety($bid);
    $tSvc->startWork($bid);

    // Emergency withdrawal during work -> withdrawal_adjustment settlement -> mutual approval -> cash payment
    $tSvc->emergencyWithdraw($bid, 'Emergency pipe burst forced withdrawal after partial work.');
    [$cProp, $outProp] = p4asub('api/booking.php', (int)$fx['worker'], 'worker', 'POST', [
        'action' => 'propose_settlement',
        'id' => (string)$bid,
        'settlement_type' => 'withdrawal_adjustment',
        'settlement_amount' => '250.00',
        'reason' => 'Partial work before emergency withdrawal.',
    ]);
    $setRow = SpecificQuoteSettlementService::latestForBooking($p, $bid);
    p4acheck($cProp === 0 && $setRow && $setRow['status'] === 'proposed', 'HTTP POST propose_settlement creates withdrawal_adjustment proposal');

    [$cApp, $outApp] = p4asub('api/booking.php', (int)$fx['customer'], 'customer', 'POST', [
        'action' => 'approve_settlement',
        'id' => (string)$bid,
        'settlement_id' => (string)$setRow['id'],
    ]);
    $setApp = SpecificQuoteSettlementService::approvedForBooking($p, $bid);
    p4acheck($cApp === 0 && $setApp && (string)$setApp['approved_settlement_amount'] === '250.00', 'HTTP POST approve_settlement approves settlement');

    [$cRec, $outRec] = p4asub('api/payment_acknowledgment.php', (int)$fx['worker'], 'worker', 'POST', [
        'action' => 'record_cash',
        'booking_id' => (string)$bid,
        'reported_amount' => '250.00',
        'ajax' => '1',
    ]);
    $payRec = json_decode(trim(explode("\nHTTP_CODE:", $outRec)[0]), true);
    p4acheck($cRec === 0 && ($payRec['success'] ?? false) === true, 'HTTP POST record_cash succeeds for settled specific_quote');

    [$cConf, $outConf] = p4asub('api/payment_acknowledgment.php', (int)$fx['customer'], 'customer', 'POST', [
        'action' => 'confirm_payment',
        'booking_id' => (string)$bid,
        'expected_version' => (string)$payRec['payment']['version'],
        'expected_amount' => '250.00',
        'ajax' => '1',
    ]);
    $payConf = json_decode(trim(explode("\nHTTP_CODE:", $outConf)[0]), true);
    p4acheck($cConf === 0 && ($payConf['payment']['status'] ?? '') === 'confirmed', 'HTTP POST confirm_payment mutually confirms cash payment');

    [$cAdm, $admHtml] = p4asub('admin/complaints.php', (int)$fx['admin'], 'admin', 'GET', [], ['tab' => 'accountability']);
    p4acheck($cAdm === 0 && str_contains($admHtml, 'Specific-Quote Cash Settlements') && str_contains($admHtml, '250.00'), 'admin/complaints.php renders cash settlements panel');
} finally {
    $proc2 = proc_open([PHP_BINARY, __DIR__ . '/test_specific_quote_travel_phase4a.php', 'browser_cleanup'], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes2);
    fwrite($pipes2[0], json_encode($fxJson, JSON_THROW_ON_ERROR)); fclose($pipes2[0]);
    $out2 = stream_get_contents($pipes2[1]); fclose($pipes2[1]); fclose($pipes2[2]);
    if (proc_close($proc2) !== 0) throw new RuntimeException('Cleanup failed: ' . $out2);
}

p4acheck($before === p4asnapshot($p) && $triggers === p4atriggers($p), 'Phase 5B fixtures restore exact test rows and trigger fingerprints');
echo "ALL PHASE 5B SETTLEMENT & PAYMENT CHECKS PASSED\n";
