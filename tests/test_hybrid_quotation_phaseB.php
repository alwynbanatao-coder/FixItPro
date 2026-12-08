<?php
declare(strict_types=1);

require_once __DIR__ . '/test_guard.php';
$mode = $argv[1] ?? '';
$argv[1] = 'library';
require_once __DIR__ . '/test_specific_quote_travel_phase4a.php';
$argv[1] = $mode;

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/classes/QuotationRequestService.php';
require_once __DIR__ . '/../includes/classes/WorkerSpecificServiceManagement.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteSettlementService.php';
require_once __DIR__ . '/../includes/classes/PaymentAcknowledgmentService.php';
require_once __DIR__ . '/../includes/customer_profile.php';

function phaseBCheck(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('ASSERTION FAILED: ' . $message);
    }
}

$pdo = getDB();
$identity = $pdo->query('SELECT DATABASE(),@@port')->fetch(PDO::FETCH_NUM);
if ($identity[0] !== 'skilledworker_backupdb_test' || (int)$identity[1] !== 3307) {
    throw new RuntimeException('Phase B test database identity mismatch.');
}

if ($mode === 'quantity_validation') {
    phaseBCheck(QuotationRequestService::quantity('25.500', 'sqm') === '25.500', 'Fractional area quantities are preserved.');
    foreach (['Job', 'Visit', 'Point', 'Fixture', 'Item', 'Unit'] as $unit) {
        $rejected = false;
        try {
            QuotationRequestService::quantity('1.500', $unit);
        } catch (DomainException $e) {
            $rejected = str_contains($e->getMessage(), 'whole number');
        }
        phaseBCheck($rejected, $unit . ' quantities reject fractional values.');
    }
    phaseBCheck(QuotationRequestService::quantity('2.000', 'Visit') === '2.000', 'Whole-number discrete quantities remain valid.');
    echo "PHASE_C_QUANTITY_VALIDATION_PASS\n";
    exit;
}

if ($mode === 'mixed_offer') {
    $before = p4asnapshot($pdo);
    $triggers = p4atriggers($pdo);
    $pdo->beginTransaction();
    try {
        $fx = p4afixture($pdo);
        $serviceRows = $pdo->query("SELECT id,service_code,reference_price_lower,reference_price_unit,qualification_class
            FROM service_catalog
            WHERE service_code IN ('catalog_2026_garden_lawn_maintenance','catalog_2026_interior_painting','catalog_2026_waterproofing','catalog_2026_furniture_assembly')
              AND is_active=1 AND available_for_new_bookings=1
            ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $services = [];
        foreach ($serviceRows as $service) {
            $services[(string)$service['service_code']] = $service;
            $existingService = $pdo->prepare('SELECT 1 FROM worker_specific_services WHERE worker_id=? AND service_id=?');
            $existingService->execute([$fx['profile'], $service['id']]);
            if ($existingService->fetchColumn()) continue;
            $pdo->prepare("INSERT INTO worker_certifications(worker_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date)
                VALUES (?,'Synthetic hybrid quotation evidence','synthetic:no-file','other_unclassified','approved',?,NOW(),CURRENT_DATE - INTERVAL 1 DAY,CURRENT_DATE + INTERVAL 1 YEAR)")
                ->execute([$fx['profile'], $fx['admin']]);
            $certificationId = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO worker_specific_services(worker_id,service_id,starting_price,starting_price_unit,approval_status,evidence_summary,reviewed_by,reviewed_at,is_active)
                VALUES (?,?,?,?,'approved','Synthetic hybrid quotation eligibility',?,NOW(),1)")
                ->execute([$fx['profile'], $service['id'], $service['reference_price_lower'], $service['reference_price_unit'], $fx['admin']]);
            $certification = $pdo->query('SELECT * FROM worker_certifications WHERE id=' . $certificationId)->fetch(PDO::FETCH_ASSOC);
            $pdo->prepare("INSERT INTO worker_specific_service_credentials(worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,reviewed_at,review_notes,credential_fingerprint)
                VALUES (?,?,?,?,'verified',?,NOW(),'Synthetic relevance',?)")
                ->execute([$fx['profile'], $service['id'], $certificationId, $service['qualification_class'], $fx['admin'], WorkerSpecificServiceManagement::fingerprint($certification)]);
        }
        phaseBCheck(count($serviceRows) === 4 && isset($services['catalog_2026_garden_lawn_maintenance'], $services['catalog_2026_interior_painting'], $services['catalog_2026_waterproofing'], $services['catalog_2026_furniture_assembly']), 'Current Job, Fixed sqm, Unit-Based sqm and discrete Item services are available for a mixed quotation.');
        $garden = (int)$services['catalog_2026_garden_lawn_maintenance']['id'];
        $painting = (int)$services['catalog_2026_interior_painting']['id'];
        $waterproofing = (int)$services['catalog_2026_waterproofing']['id'];
        $furniture = (int)$services['catalog_2026_furniture_assembly']['id'];
        $future = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+7 days')->format('Y-m-d') . ' 17:00:00';
        $bookingService = new QuotationRequestService($pdo);
        p4alogin((int)$fx['customer'], 'customer');
        $bid = $bookingService->create([
            'services' => implode(',', [$garden, $painting, $waterproofing, $furniture]),
            'quantities' => [$garden => '1.000', $painting => '25.000', $waterproofing => '3.500', $furniture => '3.000'],
            'worker_id' => (string)$fx['worker'],
            'preferred_at' => $future,
            'description' => 'Paint two areas and maintain the agreed garden',
            'barangay' => 'Barangay 1',
            'street' => 'Synthetic Lacson Street',
            'house_or_landmark' => 'Near synthetic landmark',
            'lat' => '10.6765',
            'lng' => '122.9509',
            'pin_confirmed' => '1',
            'request_key' => bin2hex(random_bytes(16)),
        ]);
        p4alogin((int)$fx['worker'], 'worker');
        $qid = $bookingService->offer($bid, [
            'proposed_at' => $future,
            'duration_minutes' => '120',
            'quantities' => [$garden => '1.000', $painting => '25.500', $waterproofing => '3.750', $furniture => '3.000'],
            'labor' => [
                $garden => ['amount' => '400.00', 'scope_note' => 'Mow, edge, and clear the agreed front garden area.'],
                $painting => ['method' => 'fixed', 'amount' => '5000.00', 'scope_note' => 'Paint 25.500 sqm interior walls with primer and two finish coats.'],
                $waterproofing => ['method' => 'unit_based', 'amount' => '200.00'],
                $furniture => ['method' => 'unit_based', 'amount' => '150.00'],
            ],
            'materials' => [[
                'service_id' => (string)$painting,
                'description' => 'Primer',
                'quantity' => '2.500',
                'unit' => 'gallon',
                'unit_amount' => '300.00',
                'supplied_by' => 'worker',
            ]],
            'total_amount' => '1.00',
        ]);

        $quote = $pdo->prepare('SELECT status,total_amount FROM booking_quotations WHERE id=? AND booking_id=?');
        $quote->execute([$qid, $bid]);
        $quoteRow = $quote->fetch(PDO::FETCH_ASSOC);
        $itemsQuery = $pdo->prepare('SELECT service_id,item_type,quantity,unit_amount,line_amount,pricing_method FROM booking_quotation_items WHERE quotation_id=?');
        $itemsQuery->execute([$qid]);
        $items = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);
        $servicesQuery = $pdo->prepare('SELECT service_id,requested_quantity,quantity,quantity_unit,scope_note FROM booking_quotation_services WHERE quotation_id=?');
        $servicesQuery->execute([$qid]);
        $snapshots = $servicesQuery->fetchAll(PDO::FETCH_ASSOC);
        $byService = [];
        foreach ($items as $item) {
            if ($item['item_type'] === 'labor') $byService[(int)$item['service_id']] = $item;
        }
        $paintingScope = array_values(array_filter($snapshots, static fn(array $row): bool => (int)$row['service_id'] === $painting))[0] ?? null;
        $waterproofingScope = array_values(array_filter($snapshots, static fn(array $row): bool => (int)$row['service_id'] === $waterproofing))[0] ?? null;
        $material = array_values(array_filter($items, static fn(array $row): bool => $row['item_type'] === 'material'))[0] ?? null;
        phaseBCheck($quoteRow && $quoteRow['status'] === 'offered' && (float)$quoteRow['total_amount'] === 7350.0, 'Server recalculates the total despite a manipulated client total.');
        phaseBCheck($byService[$garden]['pricing_method'] === 'fixed' && (float)$byService[$garden]['line_amount'] === 400.0, 'Job uses Fixed Price automatically.');
        phaseBCheck($paintingScope && (float)$paintingScope['requested_quantity'] === 25.0 && (float)$paintingScope['quantity'] === 25.5 && $paintingScope['quantity_unit'] === 'sqm'
            && BookingService::countWords((string)$paintingScope['scope_note']) >= 5 && (float)$byService[$painting]['quantity'] === 1.0 && (float)$byService[$painting]['line_amount'] === 5000.0,
            'Fixed-price measurement and scope are retained while its labor amount is charged once.');
        phaseBCheck($waterproofingScope && (float)$waterproofingScope['requested_quantity'] === 3.5 && (float)$waterproofingScope['quantity'] === 3.75
            && $byService[$waterproofing]['pricing_method'] === 'unit_based' && (float)$byService[$waterproofing]['line_amount'] === 750.0,
            'Requested and Worker-corrected fractional sqm quantities persist and multiply by the unit rate.');
        phaseBCheck($byService[$furniture]['pricing_method'] === 'unit_based' && (float)$byService[$furniture]['quantity'] === 3.0
            && (float)$byService[$furniture]['unit_amount'] === 150.0 && (float)$byService[$furniture]['line_amount'] === 450.0,
            'Discrete Item service uses its accepted unit rate and whole-number quantity.');
        phaseBCheck($material && (float)$material['quantity'] === 2.5 && (float)$material['unit_amount'] === 300.0 && (float)$material['line_amount'] === 750.0,
            'Itemized material subtotal is quantity multiplied by unit cost.');

        p4alogin((int)$fx['customer'], 'customer');
        $bookingService->accept($bid, $qid);
        $accepted = $pdo->prepare('SELECT b.status,b.accepted_quotation_id,b.scheduled_at,q.status quotation_status FROM bookings b JOIN booking_quotations q ON q.id=b.accepted_quotation_id WHERE b.id=?');
        $accepted->execute([$bid]);
        $acceptedRow = $accepted->fetch(PDO::FETCH_ASSOC);
        phaseBCheck($acceptedRow && $acceptedRow['status'] === 'accepted' && (int)$acceptedRow['accepted_quotation_id'] === $qid
            && $acceptedRow['quotation_status'] === 'accepted' && $acceptedRow['scheduled_at'] === $future,
            'Customer explicitly approves the complete mixed-method quotation and proposed appointment.');

        $workAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+20 minutes')->format('Y-m-d H:i:s');
        $pdo->prepare('UPDATE bookings SET scheduled_at=? WHERE id=?')->execute([$workAt, $bid]);
        $travel = new SpecificQuoteTravelService($pdo);
        $settlements = new SpecificQuoteSettlementService($pdo);
        p4alogin((int)$fx['worker'], 'worker');
        $authorization = $travel->requestReadiness($bid, 20, bin2hex(random_bytes(16)));
        p4alogin((int)$fx['customer'], 'customer');
        $travel->confirmReadiness($bid, (int)$authorization['id'], false);
        p4alogin((int)$fx['worker'], 'worker');
        $travel->depart($bid);
        $nowMs = (int)round(microtime(true) * 1000);
        $pdo->prepare('INSERT INTO worker_locations(worker_id,booking_id,lat,lng,accuracy_m,fix_timestamp_ms,updated_at)
            VALUES (?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE booking_id=VALUES(booking_id),lat=VALUES(lat),lng=VALUES(lng),accuracy_m=VALUES(accuracy_m),fix_timestamp_ms=VALUES(fix_timestamp_ms),updated_at=NOW()')
            ->execute([$fx['worker'], $bid, '10.67650000', '122.95090000', '10.00', $nowMs]);
        $travel->confirmWorkerArrival($bid, 'gps');
        p4alogin((int)$fx['customer'], 'customer');
        $travel->confirmCustomerArrival($bid, false);
        $travel->acknowledgeCustomerSafety($bid, false);
        p4alogin((int)$fx['worker'], 'worker');
        $travel->acknowledgeWorkerSafety($bid);
        $travel->startWork($bid);
        $invalidDiscretePartial = false;
        try {
            $travel->submitCompletionReport($bid, [
                $garden => ['status' => 'completed'],
                $painting => ['status' => 'partially_completed', 'completed_scope' => 'Completed this part of the room.', 'incomplete_scope' => 'The rest of the room remains incomplete.', 'fixed_labor_adjustment' => '1800.00'],
                $waterproofing => ['status' => 'partially_completed', 'completed_quantity' => '2.500'],
                $furniture => ['status' => 'partially_completed', 'completed_quantity' => '1.500'],
            ], 'Invalid fractional discrete completion.', null, true);
        } catch (InvalidArgumentException $e) {
            $invalidDiscretePartial = str_contains($e->getMessage(), 'whole number');
        }
        phaseBCheck($invalidDiscretePartial, 'Discrete Item partial completion rejects fractional quantities.');
        $travel->submitCompletionReport($bid, [
            $garden => ['status' => 'completed', 'reason' => 'Agreed garden work completed.'],
            $painting => [
                'status' => 'partially_completed',
                'completed_scope' => 'Painted the east wall with primer and two finish coats.',
                'incomplete_scope' => 'West room walls remain unpainted within the original measured scope.',
                'fixed_labor_adjustment' => '1800.00',
                'reason' => 'Customer requested the west room be deferred.',
            ],
            $waterproofing => ['status' => 'partially_completed', 'completed_quantity' => '2.500', 'reason' => 'The remaining measured area needs drying.'],
            $furniture => ['status' => 'partially_completed', 'completed_quantity' => '2', 'reason' => 'One assembly item remains incomplete.'],
        ], 'Multiple service methods have distinct partial completion details.', null, true);
        p4alogin((int)$fx['customer'], 'customer');
        $travel->confirmCompletion($bid, false);
        $progress = $pdo->prepare('SELECT service_id,progress_status,completion_actual_quantity,completion_completed_scope,completion_incomplete_scope,completion_fixed_labor_adjustment FROM booking_requested_services WHERE booking_id=?');
        $progress->execute([$bid]);
        $progressByService = [];
        foreach ($progress->fetchAll(PDO::FETCH_ASSOC) as $row) $progressByService[(int)$row['service_id']] = $row;
        phaseBCheck($progressByService[$garden]['progress_status'] === 'completed'
            && $progressByService[$painting]['progress_status'] === 'completed'
            && $progressByService[$painting]['completion_completed_scope'] !== null
            && $progressByService[$painting]['completion_incomplete_scope'] !== null
            && $progressByService[$painting]['completion_fixed_labor_adjustment'] === '1800.00'
            && $progressByService[$waterproofing]['completion_actual_quantity'] === '2.500'
            && $progressByService[$furniture]['completion_actual_quantity'] === '2.000',
            'Fractional sqm, discrete Item and Fixed-price scope completion are stored against the accepted service snapshots.');
        p4alogin((int)$fx['worker'], 'worker');
        $quoteItemsBeforeSettlement = $items;
        try {
            $settlements->proposeSettlement($bid, '3750.01', 'partial', 'Settle the actually completed service scope.');
            throw new RuntimeException('Client settlement amount outside the server calculation was accepted.');
        } catch (InvalidArgumentException $e) {
            phaseBCheck(str_contains($e->getMessage(), 'Calculated amount: PHP 3750.00'), 'Settlement amount is checked against server-calculated labor and materials.');
        }
        $fullSettlementRejected = false;
        try {
            $settlements->proposeSettlement($bid, '7350.00', 'full', 'Attempt full settlement despite partial work.');
        } catch (DomainException $e) {
            $fullSettlementRejected = str_contains($e->getMessage(), 'Full settlement requires all agreed services');
        }
        phaseBCheck($fullSettlementRejected, 'Partial service quantities and incomplete fixed scope block full settlement.');
        $settlement = $settlements->proposeSettlement($bid, '3750.00', 'partial', 'Settle the measured completed scope and authorized materials.');
        $breakdown = json_decode((string)$settlement['itemized_breakdown_json'], true, 512, JSON_THROW_ON_ERROR);
        $settledByService = [];
        foreach ($breakdown as $line) $settledByService[(int)$line['service_id']] = $line;
        phaseBCheck($settlement['status'] === 'proposed' && (string)$settlement['agreed_quote_total'] === '7350.00'
            && (string)$settlement['proposed_settlement_amount'] === '3750.00'
            && array_sum(array_map(static fn(array $row): float => (float)$row['settled_amount'], $breakdown)) === 3750.0
            && $settledByService[$painting]['labor_amount'] === '1800.00'
            && $settledByService[$waterproofing]['labor_amount'] === '500.00'
            && $settledByService[$furniture]['labor_amount'] === '300.00'
            && $settledByService[$painting]['material_amount'] === '750.00',
            'Settlement calculates Unit-Based labor, retains the explicit Fixed labor amount, and separately includes approved materials.');
        $quoteAfterSettlement = $pdo->prepare('SELECT total_amount,status FROM booking_quotations WHERE id=?');
        $quoteAfterSettlement->execute([$qid]);
        $quoteAfterSettlement = $quoteAfterSettlement->fetch(PDO::FETCH_ASSOC);
        $itemsQuery->execute([$qid]);
        phaseBCheck((string)$quoteAfterSettlement['total_amount'] === '7350.00' && $quoteAfterSettlement['status'] === 'accepted'
            && $quoteItemsBeforeSettlement === $itemsQuery->fetchAll(PDO::FETCH_ASSOC),
            'Partial settlement leaves the accepted quotation and its itemized pricing snapshot unchanged.');
        p4alogin((int)$fx['customer'], 'customer');
        $approvedSettlement = $settlements->approveSettlement((int)$settlement['id']);
        phaseBCheck($approvedSettlement['status'] === 'approved' && (string)$approvedSettlement['approved_settlement_amount'] === '3750.00',
            'Customer independently approves the mixed-method partial settlement.');
        $payments = new PaymentAcknowledgmentService($pdo);
        p4alogin((int)$fx['worker'], 'worker');
        $cash = $payments->recordCash($bid, (int)$fx['worker'], '3750.00', 'Synthetic cash received.');
        p4alogin((int)$fx['customer'], 'customer');
        $payments->customerRecordPaid($bid, (int)$fx['customer'], '3750.00', 'Synthetic cash paid.');
        $confirmedPayment = $payments->confirmPayment($bid, (int)$fx['customer'], (string)$cash['version'], '3750.00');
        $workerSummary = PaymentAcknowledgmentService::getWorkerEarningsSummary($pdo, (int)$fx['worker']);
        $independentTotals = $pdo->prepare("SELECT COUNT(*) confirmed_count,COALESCE(SUM(pa.confirmed_amount),0) confirmed_total
            FROM bookings b JOIN booking_payment_acknowledgments pa ON pa.booking_id=b.id
            WHERE b.worker_id=? AND b.status='completed' AND pa.status='confirmed'");
        $independentTotals->execute([$fx['worker']]);
        $expectedSummary = $independentTotals->fetch(PDO::FETCH_ASSOC);
        phaseBCheck($confirmedPayment['status'] === 'confirmed' && (float)$workerSummary['confirmed_total'] === (float)$expectedSummary['confirmed_total']
            && (int)$workerSummary['confirmed_count'] === (int)$expectedSummary['confirmed_count'] && (float)$workerSummary['confirmed_total'] === 3750.0
            && (int)$workerSummary['unrecorded_completed_count'] === 0,
            'Worker earnings summary reconciles only mutually confirmed cash against independent database totals.');
        $pdo->rollBack();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    phaseBCheck($before === p4asnapshot($pdo) && $triggers === p4atriggers($pdo), 'Mixed quotation fixture restores exact isolated rows and trigger fingerprints.');
    echo "PHASE_B_MIXED_QUOTATION_PASS\n";
    exit;
}

if ($mode === 'browser_setup') {
    $before = p4asnapshot($pdo);
    $triggers = p4atriggers($pdo);
    $pdo->beginTransaction();
    try {
        $fx = p4afixture($pdo);
        $catalogServices = $pdo->query("SELECT id,reference_price_lower,reference_price_unit,qualification_class FROM service_catalog WHERE service_code IN ('catalog_2026_garden_lawn_maintenance','catalog_2026_interior_painting') AND is_active=1 AND available_for_new_bookings=1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $job = null;
        $sqm = null;
        foreach ($catalogServices as $catalogService) {
            if ($catalogService['reference_price_unit'] === 'Job') $job = $catalogService;
            if ($catalogService['reference_price_unit'] === 'sqm') $sqm = $catalogService;
        }
        if (!$job || !$sqm) throw new RuntimeException('Approved Job and sqm test services are unavailable.');
        $p4aAdmin = $fx['admin'];
        foreach ([$job, $sqm] as $catalogService) {
            $pdo->prepare("INSERT INTO worker_certifications(worker_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date) VALUES (?,'Synthetic Phase B evidence','synthetic:no-file','other_unclassified','approved',?,NOW(),CURRENT_DATE - INTERVAL 1 DAY,CURRENT_DATE + INTERVAL 1 YEAR)")
                ->execute([$fx['profile'], $p4aAdmin]);
            $certificationId = (int)$pdo->lastInsertId();
            $fx['certs'][] = $certificationId;
            $pdo->prepare("INSERT INTO worker_specific_services(worker_id,service_id,starting_price,starting_price_unit,approval_status,evidence_summary,reviewed_by,reviewed_at,is_active) VALUES (?,?,?,?,'approved','Synthetic Phase B review',?,NOW(),1)")
                ->execute([$fx['profile'], $catalogService['id'], $catalogService['reference_price_lower'], $catalogService['reference_price_unit'], $p4aAdmin]);
            $certification = $pdo->query('SELECT * FROM worker_certifications WHERE id=' . $certificationId)->fetch(PDO::FETCH_ASSOC);
            $pdo->prepare("INSERT INTO worker_specific_service_credentials(worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,reviewed_at,review_notes,credential_fingerprint) VALUES (?,?,?,?,'verified',?,NOW(),'Synthetic relevance',?)")
                ->execute([$fx['profile'], $catalogService['id'], $certificationId, $catalogService['qualification_class'], $p4aAdmin, WorkerSpecificServiceManagement::fingerprint($certification)]);
            $fx['services'][] = (int)$catalogService['id'];
        }
        $jobId = (int)$job['id'];
        $sqmId = (int)$sqm['id'];
        $future = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+7 days')->format('Y-m-d') . ' 17:00:00';
        $fx['appointment'] = $future;
        $fx['hybrid'] = ['job' => $jobId, 'sqm' => $sqmId];
        $eligibility = new WorkerSpecificServiceManagement($pdo);
        foreach ([$jobId, $sqmId] as $serviceId) {
            $state = $eligibility->eligibility((int)$fx['profile'], $serviceId, true, substr($future, 0, 10), true);
            if (!$state['eligible']) throw new RuntimeException('Synthetic test service is not eligible: ' . $serviceId . ' — ' . $state['reason']);
        }
        p4alogin((int)$fx['customer'], 'customer');
        $request = [
            'services' => $fx['hybrid']['job'] . ',' . $sqmId,
            'quantities' => [$fx['hybrid']['job'] => '1.000', $sqmId => '25.000'],
            'worker_id' => (string)$fx['worker'],
            'preferred_at' => $future,
            'description' => 'Synthetic Phase B interior painting quotation workflow',
            'barangay' => 'Barangay 1',
            'street' => 'Synthetic Lacson Street',
            'house_or_landmark' => 'Near synthetic landmark',
            'lat' => '10.6765',
            'lng' => '122.9509',
            'pin_confirmed' => '1',
            'request_key' => bin2hex(random_bytes(16)),
        ];
        $invalidDiscreteQuantity = $request;
        $invalidDiscreteQuantity['quantities'][$jobId] = '1.500';
        $discreteRejected = false;
        try {
            (new QuotationRequestService($pdo))->create($invalidDiscreteQuantity);
        } catch (DomainException $e) {
            $discreteRejected = str_contains($e->getMessage(), 'whole number');
        }
        phaseBCheck($discreteRejected, 'New Job-unit booking requests reject fractional quantities.');
        phaseBCheck(QuotationRequestService::quantity('25.500', 'sqm') === '25.500', 'Area-unit quantities retain supported fractions.');
        $bid = (new QuotationRequestService($pdo))->create($request);
        $pdo->commit();
        echo json_encode(['before' => $before, 'triggers' => $triggers, 'fx' => $fx, 'bid' => $bid], JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    exit;
}

if ($mode === 'browser_inspect') {
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $stage = $argv[2] ?? '';
    $bid = (int)$data['bid'];
    $fx = $data['fx'];
    $q = $pdo->prepare('SELECT id,version,status,total_amount,supersedes_quotation_id FROM booking_quotations WHERE booking_id=? ORDER BY version');
    $q->execute([$bid]);
    $quotes = $q->fetchAll(PDO::FETCH_ASSOC);
    $bookingQuery = $pdo->prepare('SELECT id,status,accepted_quotation_id,reservation_confirmed_at,scheduled_at FROM bookings WHERE id=? AND customer_id=? AND worker_id=?');
    $bookingQuery->execute([$bid, $fx['customer'], $fx['worker']]);
    $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
    if (!$booking) throw new RuntimeException('Synthetic Phase B booking disappeared.');
    $itemsQuery = $pdo->prepare('SELECT service_id,item_type,description,quantity,unit_amount,line_amount,unit_label,supplied_by,pricing_method FROM booking_quotation_items WHERE booking_id=? ORDER BY quotation_id,item_type,id');
    $itemsQuery->execute([$bid]);
    $items = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);
    $servicesQuery = $pdo->prepare('SELECT quotation_id,service_id,requested_quantity,quantity,quantity_unit,scope_note FROM booking_quotation_services WHERE booking_id=? ORDER BY quotation_id,service_id');
    $servicesQuery->execute([$bid]);
    $services = $servicesQuery->fetchAll(PDO::FETCH_ASSOC);

    if ($stage === 'initial_offer') {
        phaseBCheck(count($quotes) === 1 && $quotes[0]['status'] === 'offered' && (float)$quotes[0]['total_amount'] === 5700.0, 'Initial fixed-price quote total includes labor and itemized material exactly once.');
        $paint = array_values(array_filter($items, static fn(array $item): bool => (int)$item['service_id'] === (int)$fx['hybrid']['sqm'] && $item['item_type'] === 'labor'))[0] ?? null;
        phaseBCheck($paint && $paint['pricing_method'] === 'fixed' && (float)$paint['quantity'] === 1.0 && (float)$paint['line_amount'] === 5000.0, 'Fixed 25 sqm labor amount is charged once, not multiplied by measurement.');
        $paintScope = array_values(array_filter($services, static fn(array $service): bool => (int)$service['service_id'] === (int)$fx['hybrid']['sqm']))[0] ?? null;
        phaseBCheck($paintScope && (float)$paintScope['requested_quantity'] === 25.0 && (float)$paintScope['quantity'] === 25.0 && BookingService::countWords((string)$paintScope['scope_note']) >= 5, 'Requested and confirmed painting measurement and fixed scope are snapshotted.');
    } elseif ($stage === 'pending_revision') {
        phaseBCheck(count($quotes) === 2 && $quotes[0]['status'] === 'accepted' && $quotes[1]['status'] === 'offered', 'Revision offer retains the original accepted quote.');
        phaseBCheck((int)$booking['accepted_quotation_id'] === (int)$quotes[0]['id'] && $booking['scheduled_at'] === $fx['appointment'] && !empty($booking['reservation_confirmed_at']), 'Original reservation remains confirmed while revision awaits approval.');
        phaseBCheck((float)$quotes[0]['total_amount'] === 5700.0 && (float)$quotes[1]['total_amount'] === 6300.0, 'Revision total reflects unit-based labor and material changes.');
        $paintRevision = array_values(array_filter($items, static fn(array $item): bool => (int)$item['service_id'] === (int)$fx['hybrid']['sqm'] && $item['item_type'] === 'labor' && $item['pricing_method'] === 'unit_based'))[0] ?? null;
        phaseBCheck($paintRevision && (float)$paintRevision['quantity'] === 25.0 && (float)$paintRevision['unit_amount'] === 220.0 && (float)$paintRevision['line_amount'] === 5500.0, 'Unit-based labor uses confirmed quantity times unit rate.');
    } elseif ($stage === 'accepted_revision') {
        phaseBCheck(count($quotes) === 2 && $quotes[0]['status'] === 'superseded' && $quotes[1]['status'] === 'accepted', 'Accepted revision supersedes the original quotation.');
        phaseBCheck((int)$booking['accepted_quotation_id'] === (int)$quotes[1]['id'] && $booking['scheduled_at'] === $fx['appointment'], 'Only explicit acceptance changes the accepted quotation; appointment remains intact.');
    } else {
        throw new RuntimeException('Unknown browser inspection stage.');
    }
    echo json_encode(['stage' => $stage, 'booking' => $booking, 'quotes' => $quotes, 'items' => $items, 'services' => $services], JSON_THROW_ON_ERROR);
    exit;
}

if ($mode === 'negative_validation') {
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $fx = $data['fx'];
    $bid = (int)$data['bid'];
    $before = p4asnapshot($pdo);
    p4alogin((int)$fx['worker'], 'worker');
    $service = new QuotationRequestService($pdo);
    $input = [
        'services' => $fx['hybrid']['sqm'] . ',' . $fx['hybrid']['job'],
        'quantities' => [$fx['hybrid']['sqm'] => '25.000', $fx['hybrid']['job'] => '1.000'],
        'revision_note' => 'Synthetic negative validation attempt for fixed scope',
        'proposed_at' => $fx['appointment'],
        'duration_minutes' => '120',
        'labor' => [
            $fx['hybrid']['sqm'] => ['method' => 'fixed', 'amount' => '1000.00', 'scope_note' => 'Paint the room'],
            $fx['hybrid']['job'] => ['amount' => '400.00', 'scope_note' => 'Mow and edge the agreed front garden area'],
        ],
    ];
    $scopeRejected = false;
    try {
        $service->reviseOffer($bid, $input);
    } catch (DomainException $e) {
        $scopeRejected = str_contains($e->getMessage(), 'five words');
    }
    phaseBCheck($scopeRejected, 'Server rejects fixed-price scopes shorter than five words.');
    $input['labor'][$fx['hybrid']['sqm']]['scope_note'] = 'Paint 25 sqm interior walls with primer';
    $input['labor'][$fx['hybrid']['job']]['method'] = 'unit_based';
    $jobRejected = false;
    try {
        $service->reviseOffer($bid, $input);
    } catch (DomainException $e) {
        $jobRejected = str_contains($e->getMessage(), 'Job services use Fixed Price automatically');
    }
    phaseBCheck($jobRejected, 'Server rejects unit-based pricing for Job services.');
    phaseBCheck(p4asnapshot($pdo) === $before, 'Rejected pricing submissions leave database rows unchanged.');
    echo "PHASE_B_NEGATIVE_VALIDATION_PASS\n";
    exit;
}

throw new RuntimeException('Use mixed_offer, quantity_validation, browser_setup, or browser_inspect.');
