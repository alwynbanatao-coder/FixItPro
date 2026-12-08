<?php
declare(strict_types=1);
define('CAPSTONE_DEMO_TESDA_ELIGIBILITY_ENABLED', true);
require __DIR__ . '/test_guard.php';
if (session_status() === PHP_SESSION_NONE) {
    session_set_save_handler(fn() => true, fn() => true, fn() => '', fn() => true, fn() => true, fn() => 0);
}
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT'] = static function () {
    throw new RuntimeException('Unexpected mail');
};
require_once __DIR__ . '/../includes/classes/WorkerSpecificServiceManagement.php';
require_once __DIR__ . '/../includes/classes/SpecificServiceDiscovery.php';
require_once __DIR__ . '/../includes/classes/QuotationRequestService.php';
require_once __DIR__ . '/../includes/customer_profile.php';

$p = getDB();
if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
    throw new RuntimeException('Isolation breach');
}
$p->exec("SET time_zone='+08:00'");

if (($argv[1] ?? '') === 'render_dash') {
    $_SESSION = ['user_id' => (int)$argv[2], 'user_role' => 'customer'];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/customer/dashboard.php';
    $_SERVER['REQUEST_URI'] = '/customer/dashboard.php';
    $p->exec('SET TRANSACTION READ ONLY');
    $p->beginTransaction();
    require __DIR__ . '/../customer/dashboard.php';
    $p->rollBack();
    exit;
}

$count = 0;
function ok(bool $cond, string $label): void {
    global $count;
    if (!$cond) throw new RuntimeException('FAIL: ' . $label);
    ++$count;
    echo 'PASS: ' . $label . "\n";
}
function failDomain(callable $fn, string $label): void {
    try {
        $fn();
    } catch (DomainException $e) {
        ok(true, $label);
        return;
    }
    throw new RuntimeException('FAIL (expected DomainException): ' . $label);
}
function snapRows(PDO $p): array {
    $out = [];
    foreach ($p->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $rows = $p->query("SELECT * FROM `$t`")->fetchAll();
        $h = array_map(fn($r) => hash('sha256', serialize($r)), $rows);
        sort($h);
        $out[$t] = hash('sha256', serialize($h));
    }
    ksort($out);
    return $out;
}

$before = snapRows($p);
$dev = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=skilledworker_backupdb', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$dev->exec('SET TRANSACTION READ ONLY');
$dev->beginTransaction();
$devBefore = snapRows($dev);
$dev->rollBack();

$m = new WorkerSpecificServiceManagement($p);
$ids = [];
$workers = [];
$bookingIds = [];

try {
    // 1. Real-world safeguards remain effective on development DB even with constant defined
    ok(!WorkerSpecificServiceManagement::isCapstoneDemoTesdaMode($dev), 'Demo mode is fail-closed on development DB');
    ok(WorkerSpecificServiceManagement::isCapstoneDemoTesdaMode($p), 'Demo mode is active on isolated test DB');
    // 1. Verify approved qualification distribution (11 practical, 17 technical, 0 professional_authorization)
    ok((int)$p->query("SELECT COUNT(*) FROM service_catalog WHERE qualification_class='practical_experience'")->fetchColumn() === 11, '11 practical_experience services');
    ok((int)$p->query("SELECT COUNT(*) FROM service_catalog WHERE qualification_class='technical_competency'")->fetchColumn() === 17, '17 technical_competency services');
    ok((int)$p->query("SELECT COUNT(*) FROM service_catalog WHERE qualification_class='professional_authorization'")->fetchColumn() === 0, '0 professional_authorization services');

    $sevenCodes = [
        'faucet_replacement', 'drain_unclogging', 'toilet_fixture_repair', 'minor_accessible_pipe_repair',
        'light_fixture_replacement', 'electrical_outlet_replacement', 'light_switch_replacement',
    ];
    $sevenServices = [];
    foreach ($sevenCodes as $code) {
        $st = $p->prepare('SELECT * FROM service_catalog WHERE service_code=?');
        $st->execute([$code]);
        $row = $st->fetch();
        ok($row !== false, 'Catalog contains ' . $code);
        ok($row['qualification_class'] === 'professional_authorization' && $row['authorization_validation_status'] === 'pending_external_validation', 'Catalog keeps real-world statutory status for ' . $code);
        ok(WorkerSpecificServiceManagement::isServiceRestrictedForRollout($dev, $row), 'Dev DB keeps ' . $code . ' restricted');
        ok(!WorkerSpecificServiceManagement::isServiceRestrictedForRollout($p, $row), 'Demo mode unlocks ' . $code . ' without mutating catalog');
        ok(WorkerSpecificServiceManagement::effectiveQualificationClass($p, $row) === 'technical_competency', 'Demo mode classifies ' . $code . ' as technical_competency');
        ok($row['qualification_class'] === 'technical_competency' && $row['authorization_validation_status'] === 'not_required', 'Catalog classifies ' . $code . ' as technical_competency without external validation');
        ok(!WorkerSpecificServiceManagement::isServiceRestrictedForRollout($p, $row), $code . ' is not rollout-restricted');
        $sevenServices[$code] = $row;
    }

    // Seed synthetic accounts
    foreach (['admin', 'worker', 'worker', 'customer'] as $role) {
        $p->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at,phone,default_barangay,default_landmark,default_lat,default_lng) VALUES (?,?,?,?,1,1,NOW(),?,?,?,?,?)')
            ->execute(['Demo Test ' . $role, bin2hex(random_bytes(8)) . '@example.test', 'disabled', $role, '09171234567', 'Mandalagan', 'Near Lacson St', 10.6840, 122.9560]);
        $ids[] = (int)$p->lastInsertId();
    }
    [$admin, $uid, $otherUid, $customer] = $ids;
    // Complete customer declarations for quotation booking
    $p->prepare('UPDATE users SET address=? WHERE id=?')
        ->execute(['123 Lacson Street, Mandalagan', $customer]);
    $p->prepare('INSERT INTO customer_declarations(user_id,policy_version,declared_at) VALUES (?,?,NOW())')
        ->execute([$customer, 'v1']);

    foreach ([$uid, $otherUid] as $wUid) {
        $p->prepare('INSERT INTO worker_profiles(user_id,service_lat,service_lng,is_available,accepts_advance_booking) VALUES (?,10.6800,122.9550,1,1)')->execute([$wUid]);
        $workers[] = (int)$p->lastInsertId();
    }
    [$wid, $otherWid] = $workers;
    $dow = (int)date('w', strtotime('+1 day'));
    $p->prepare('INSERT INTO worker_schedule(worker_id,weekday,start_time,end_time,is_working) VALUES (?,?,?,?,1)')
        ->execute([$wid, $dow, '07:00:00', '19:00:00']);

    $insCert = $p->prepare("INSERT INTO worker_certifications(worker_id,category_id,cert_name,issuing_body,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date,requires_expiry_date) VALUES (?,?,?,?,'synthetic:no-file',?,?,?,NOW(),CURRENT_DATE - INTERVAL 1 DAY,?,1)");
    $insCert->execute([$wid, 1, 'Plumbing NC II', 'TESDA', 'tesda_nc2', 'approved', $admin, date('Y-m-d', strtotime('+1 year'))]);
    $plumbNc2 = (int)$p->lastInsertId();
    $insCert->execute([$wid, 2, 'Electrical Installation and Maintenance (EIM) NC III', 'TESDA', 'tesda_nc3', 'approved', $admin, date('Y-m-d', strtotime('+1 year'))]);
    $eimNc3 = (int)$p->lastInsertId();
    $insCert->execute([$wid, 1, 'Plumbing NC I', 'TESDA', 'tesda_nc2', 'approved', $admin, date('Y-m-d', strtotime('+1 year'))]);
    $plumbNc1 = (int)$p->lastInsertId();
    $insCert->execute([$wid, 1, 'Plumbing NC II Pending', 'TESDA', 'tesda_nc2', 'pending', null, date('Y-m-d', strtotime('+1 year'))]);
    $pendingCert = (int)$p->lastInsertId();
    $p->prepare("UPDATE worker_certifications SET reviewed_at=NULL WHERE id=?")->execute([$pendingCert]);
    $insCert->execute([$wid, 1, 'Plumbing NC II Expired', 'TESDA', 'tesda_nc2', 'approved', $admin, date('Y-m-d', strtotime('-2 days'))]);
    $expiredCert = (int)$p->lastInsertId();
    $insCert->execute([$wid, 1, 'Contractor License', 'PCAB', 'contractor_license', 'approved', $admin, date('Y-m-d', strtotime('+1 year'))]);
    $contractorCert = (int)$p->lastInsertId();
    $insCert->execute([$otherWid, 1, 'Plumbing NC II', 'TESDA', 'tesda_nc2', 'approved', $admin, date('Y-m-d', strtotime('+1 year'))]);
    $otherWorkerCert = (int)$p->lastInsertId();
    $insCert->execute([$wid, 1, 'Plumbing NC II Rejected', 'TESDA', 'tesda_nc2', 'rejected', $admin, date('Y-m-d', strtotime('+1 year'))]);
    $rejectedCert = (int)$p->lastInsertId();
    $insCert->execute([$wid, 1, 'Registered Master Plumber', 'PRC', 'prc_license', 'approved', $admin, date('Y-m-d', strtotime('+1 year'))]);
    $prcOnlyCert = (int)$p->lastInsertId();

    // 2. Rejections: unrelated trade, NC I, contractor license, cross-worker, pending, expired
    // 2. Rejections: unrelated trade, NC I, contractor license, PRC-only without TESDA, cross-worker, pending, rejected, expired
    $_SESSION = ['user_id' => $uid, 'user_role' => 'worker'];
    $baseInput = ['starting_price' => '450.00', 'starting_price_unit' => 'Job', 'evidence_summary' => 'Verified TESDA NC II/III trade qualification for minor household repairs.'];
    $faucetId = (int)$sevenServices['faucet_replacement']['id'];
    $lightId = (int)$sevenServices['light_fixture_replacement']['id'];

    failDomain(fn() => $m->submit($uid, $faucetId, $baseInput + ['credentials' => [$eimNc3]]), 'EIM cert rejected for Plumbing service');
    failDomain(fn() => $m->submit($uid, $lightId, $baseInput + ['credentials' => [$plumbNc2]]), 'Plumbing cert rejected for Electrical service');
    failDomain(fn() => $m->submit($uid, $faucetId, $baseInput + ['credentials' => [$plumbNc1]]), 'Plumbing NC I rejected');
    failDomain(fn() => $m->submit($uid, $faucetId, $baseInput + ['credentials' => [$contractorCert]]), 'Contractor license rejected');
    failDomain(fn() => $m->submit($uid, $faucetId, $baseInput + ['credentials' => [$prcOnlyCert]]), 'PRC license alone rejected without TESDA NC II+');
    failDomain(fn() => $m->submit($uid, $faucetId, $baseInput + ['credentials' => [$otherWorkerCert]]), 'Cross-worker certificate rejected');

    // Submit pending and expired certs, verify admin approval rejects them
    // Submit pending, rejected, and expired certs, verify admin approval rejects them
    $m->submit($uid, $faucetId, $baseInput + ['credentials' => [$pendingCert]]);
    $_SESSION = ['user_id' => $admin, 'user_role' => 'admin'];
    failDomain(fn() => $m->review($admin, $wid, $faucetId, 'approved', 'Attempt with pending cert', [$pendingCert => 'Pending']), 'Unapproved credential rejected at admin review');
    $m->review($admin, $wid, $faucetId, 'rejected', 'Replace pending cert', []);

    $_SESSION = ['user_id' => $uid, 'user_role' => 'worker'];
    $m->submit($uid, $faucetId, $baseInput + ['credentials' => [$rejectedCert]]);
    $_SESSION = ['user_id' => $admin, 'user_role' => 'admin'];
    failDomain(fn() => $m->review($admin, $wid, $faucetId, 'approved', 'Attempt with rejected cert', [$rejectedCert => 'Rejected']), 'Rejected credential rejected at admin review');
    $m->review($admin, $wid, $faucetId, 'rejected', 'Replace rejected cert', []);

    $_SESSION = ['user_id' => $uid, 'user_role' => 'worker'];
    $m->submit($uid, $faucetId, $baseInput + ['credentials' => [$expiredCert]]);
    $_SESSION = ['user_id' => $admin, 'user_role' => 'admin'];
    failDomain(fn() => $m->review($admin, $wid, $faucetId, 'approved', 'Attempt with expired cert', [$expiredCert => 'Expired']), 'Expired credential rejected at admin review');
    $m->review($admin, $wid, $faucetId, 'rejected', 'Replace expired cert', []);

    // 3. Full end-to-end flow for ALL 7 services (NO PRC license required)
    $allSevenIds = [];
    foreach ($sevenServices as $code => $s) {
        $sid = (int)$s['id'];
        $allSevenIds[] = $sid;
        $certId = (int)$s['category_id'] === 1 ? $plumbNc2 : $eimNc3;
        $_SESSION = ['user_id' => $uid, 'user_role' => 'worker'];
        $m->submit($uid, $sid, $baseInput + ['credentials' => [$certId]]);
        $_SESSION = ['user_id' => $admin, 'user_role' => 'admin'];
        $m->review($admin, $wid, $sid, 'approved', 'Verified TESDA trade competency for capstone demo.', [$certId => 'Relevant TESDA trade certificate verified.']);
        $_SESSION = ['user_id' => $uid, 'user_role' => 'worker'];
        $m->activate($uid, $sid, true);
        ok($m->eligibility($wid, $sid, true)['eligible'], 'Eligible and active without PRC for ' . $code);
    }

    // 4. Customer discovery & DSS ranking for all 7 services
    foreach ($sevenServices as $code => $s) {
        $res = SpecificServiceDiscovery::search($p, ['services' => (string)$s['id'], 'worker_id' => (string)$uid], 10.6840, 122.9560);
        ok(count($res['workers']) === 1 && (int)$res['workers'][0]['id'] === $uid && $res['workers'][0]['score'] > 0, 'Discovery & DSS ranking returns worker for ' . $code);
    }

    // 5. Simulated booking request for all 7 services
    $_SESSION = ['user_id' => $customer, 'user_role' => 'customer'];
    $qs = new QuotationRequestService($p);
    $tomorrowDate = date('Y-m-d', strtotime('+1 day'));
    $plumbIds = array_map(fn($c) => (int)$sevenServices[$c]['id'], ['faucet_replacement', 'drain_unclogging', 'toilet_fixture_repair', 'minor_accessible_pipe_repair']);
    $elecIds = array_map(fn($c) => (int)$sevenServices[$c]['id'], ['light_fixture_replacement', 'electrical_outlet_replacement', 'light_switch_replacement']);

    $slotIdx = 0;
    foreach (['plumbing_4' => $plumbIds, 'electrical_3' => $elecIds] as $label => $svcGroup) {
        $slotTime = AppointmentValidator::STANDARD_SLOTS[$slotIdx++] ?? '08:00';
        $bid = $qs->create([
            'worker_id' => $uid,
            'services' => implode(',', $svcGroup),
            'preferred_at' => $tomorrowDate . ' ' . $slotTime . ':00',
            'description' => 'Capstone demonstration booking request for ' . $label . ' minor household repair.',
            'pin_confirmed' => '1',
            'barangay' => 'Mandalagan',
            'street' => '123 Lacson Street',
            'house_or_landmark' => 'Near Robinson Place',
            'lat' => '10.6840',
            'lng' => '122.9560',
            'request_key' => bin2hex(random_bytes(16)),
        ]);
        $bookingIds[] = $bid;
        ok($bid > 0, 'Simulated quotation booking created for ' . $label);
    }

    // 6. Dynamic category availability rendering on customer/dashboard.php
    $proc = proc_open([PHP_BINARY, '-d', 'CAPSTONE_DEMO_TESDA_ELIGIBILITY_ENABLED=1', __FILE__, 'render_dash', (string)$customer], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $proc = proc_open([PHP_BINARY, __FILE__, 'render_dash', (string)$customer], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    // Note: pass constant via file itself (already defined at top of __FILE__)
    fclose($pipes[0]);
    $dashHtml = stream_get_contents($pipes[1]);
    $dashErr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    ok($exit === 0 && $dashErr === '', 'Customer dashboard renders cleanly in demo mode');
    ok(str_contains($dashHtml, '1 available'), 'Customer dashboard shows dynamic category availability (1 available)');

    echo "All {$count} Capstone Demo TESDA Policy checks passed!\n";
} finally {
    if ($p->inTransaction()) $p->rollBack();
    $p->beginTransaction();
    foreach ($bookingIds as $bid) {
        $p->prepare('DELETE FROM booking_status_history WHERE booking_id=?')->execute([$bid]);
        $p->prepare('DELETE FROM booking_requested_services WHERE booking_id=?')->execute([$bid]);
        $p->prepare('DELETE FROM bookings WHERE id=?')->execute([$bid]);
    }
    foreach ($workers as $id) {
        $p->prepare('DELETE FROM worker_schedule WHERE worker_id=?')->execute([$id]);
        $p->prepare('DELETE FROM worker_specific_service_credentials WHERE worker_id=?')->execute([$id]);
        $p->prepare('DELETE FROM worker_specific_services WHERE worker_id=?')->execute([$id]);
        $p->prepare('DELETE FROM worker_certifications WHERE worker_id=?')->execute([$id]);
        $p->prepare('DELETE FROM worker_profiles WHERE id=?')->execute([$id]);
    }
    foreach ($ids as $id) {
        $p->prepare('DELETE FROM customer_declarations WHERE user_id=?')->execute([$id]);
        $p->prepare('DELETE FROM notifications WHERE user_id=?')->execute([$id]);
        $p->prepare('DELETE FROM admin_audit_log WHERE admin_id=?')->execute([$id]);
        $p->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
    }
    $p->commit();
}

ok(snapRows($p) === $before, 'Isolated test DB completely restored after test');
$dev->exec('SET TRANSACTION READ ONLY');
$dev->beginTransaction();
ok(snapRows($dev) === $devBefore, 'Development DB completely unchanged');
$dev->rollBack();
