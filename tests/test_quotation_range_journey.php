<?php
ini_set('session.save_path', sys_get_temp_dir());
$argv[1] = 'library';
require __DIR__ . '/test_specific_quote_travel_phase4a.php';

$pdo = getDB();
$actual = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if (!str_ends_with($actual, '_test') || (int)$pdo->query('SELECT @@port')->fetchColumn() !== 3307)
    throw new RuntimeException('Quotation journey requires the isolated _test database on port 3307.');
$pdo->beginTransaction();
try {
    $fx = p4afixture($pdo);
    $prices = [];
    $priceStmt = $pdo->prepare('SELECT reference_price_lower FROM service_catalog WHERE id=?');
    foreach ($fx['services'] as $sid) {
        $priceStmt->execute([$sid]);
        $prices[$sid] = (string)$priceStmt->fetchColumn();
    }
    $at = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+4 days')->format('Y-m-d') . ' 10:00:00';
    p4alogin($fx['customer'], 'customer');
    $quotes = new QuotationRequestService($pdo);
    $bid = $quotes->create([
        'services' => implode(',', array_slice($fx['services'], 0, 2)),
        'worker_id' => (string)$fx['worker'], 'preferred_at' => $at,
        'description' => 'Synthetic rate limit journey with two requested services',
        'barangay' => 'Barangay 1', 'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark', 'lat' => '10.6765', 'lng' => '122.9509',
        'pin_confirmed' => '1', 'request_key' => bin2hex(random_bytes(16)),
    ]);
    p4alogin($fx['worker'], 'worker');
    $labor = [];
    foreach (array_slice($fx['services'], 0, 2) as $sid) $labor[$sid] = p4afixedLabor($prices[$sid]);
    $correctedSid=$fx['services'][0];
    $labor[$correctedSid]['amount']=number_format((float)$prices[$correctedSid]*2,2,'.','');
    $labor[$correctedSid]['quantity_reason']='Customer estimate covered only half the measured work';
    $qid = $quotes->offer($bid, ['proposed_at'=>$at,'duration_minutes'=>'60','labor'=>$labor,'quantities'=>[$correctedSid=>'2']]);
    $reasonStmt=$pdo->prepare('SELECT scope_note FROM booking_quotation_services WHERE quotation_id=? AND service_id=?');$reasonStmt->execute([$qid,$correctedSid]);
    if(!str_contains((string)$reasonStmt->fetchColumn(),'Quantity correction:'))throw new RuntimeException('Quantity correction was not stored for customer review.');
    p4alogin($fx['customer'], 'customer');
    $quotes->accept($bid, $qid);
    if ((int)$pdo->query('SELECT accepted_quotation_id FROM bookings WHERE id=' . (int)$bid)->fetchColumn() !== $qid)
        throw new RuntimeException('Customer approval did not accept the bounded quotation.');
    p4alogin($fx['worker'], 'worker');
    foreach ($fx['services'] as $sid) $labor[$sid] = p4afixedLabor($prices[$sid]);
    $labor[$correctedSid]['amount']=number_format((float)$prices[$correctedSid]*2,2,'.','');
    $revisedAt = (new DateTimeImmutable($at, new DateTimeZone('Asia/Manila')))->modify('+1 day')->format('Y-m-d H:i:s');
    $revised = $quotes->reviseOffer($bid, [
        'revision_note'=>'Synthetic additional service with validated labor range',
        'services'=>implode(',', $fx['services']), 'proposed_at'=>$revisedAt,
        'duration_minutes'=>'120', 'labor'=>$labor,'quantities'=>[$correctedSid=>'2'],
    ]);
    p4alogin($fx['customer'], 'customer');
    $quotes->accept($bid, $revised);
    if ((int)$pdo->query('SELECT accepted_quotation_id FROM bookings WHERE id=' . (int)$bid)->fetchColumn() !== $revised)
        throw new RuntimeException('Customer approval did not accept the bounded revision.');
    echo "PASS: two-service quotation and additional-service revision stayed within range through customer approval.\n";
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
