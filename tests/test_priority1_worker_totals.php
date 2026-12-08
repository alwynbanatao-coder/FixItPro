<?php
require_once __DIR__.'/priority1_bootstrap.php';
$pdo = priority1Connection();
$mode = $argv[1] ?? '';
if ($mode === 'approve') {
    priority1Session((int)$argv[2]);
    require_once __DIR__.'/../includes/overtime_approval.php';
    requireLogin(ROLE_ADMIN);
    echo $pdo->query('SELECT CONNECTION_ID()')->fetchColumn()."\n";
    fflush(STDOUT);
    try {
        approveOvertimeBilling($pdo,(int)$argv[2],[
            'booking_id'=>$argv[3], 'confirmed_price'=>$argv[4], 'confirmed_hours'=>'7.5', 'admin_notes'=>'Synthetic review evidence',
        ]);
        echo 'approved';
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'Booking not found or its billing review is no longer pending.') throw $e;
        echo 'already resolved';
    }
    session_abort();
    exit;
}

// Completion uses the real upload helper. Require a staged app outside the
// webroot so every generated proof stays in the isolated synthetic directory.
$stage = realpath(__DIR__.'/..');
$temp = realpath(sys_get_temp_dir());
if ($temp === false || !str_starts_with(strtolower($stage),strtolower($temp.DIRECTORY_SEPARATOR))
    || basename($stage) !== DB_NAME) {
    throw new RuntimeException('Run this suite from the dedicated temporary app copy.');
}
$admin = priority1User($pdo,'admin');
priority1Session($admin);
require_once __DIR__.'/../includes/overtime_approval.php';
require_once __DIR__.'/../includes/classes/BookingService.php';
requireLogin(ROLE_ADMIN);
$customer = priority1User($pdo,'customer');
$worker = priority1User($pdo,'worker');
$category = (int)$pdo->query('SELECT MIN(id) FROM categories')->fetchColumn();
$pdo->prepare('INSERT INTO worker_profiles (user_id,total_jobs,total_earnings) VALUES (?,NULL,NULL)')->execute([$worker]);
$pdo->exec("SET timestamp=UNIX_TIMESTAMP('2030-03-01 12:00:00')");
$booking = $pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,started_at,
    pricing_method,hourly_rate_snapshot,minimum_billable_hours_snapshot,estimated_duration_hours)
    VALUES (?,?,?,NOW(),'Synthetic address','in_progress',DATE_SUB(NOW(),INTERVAL ? SECOND),'hourly',500,1,2)");
$proofFile = $stage.DIRECTORY_SEPARATOR.'synthetic-proof.png';
file_put_contents($proofFile,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII='));
$proof = ['name'=>'synthetic.png','tmp_name'=>$proofFile,'size'=>filesize($proofFile),'error'=>UPLOAD_ERR_OK];
$service = new BookingService($pdo,$worker,'worker');
$complete = function (int $seconds) use ($pdo,$booking,$customer,$worker,$category,$service,$proof): int {
    $booking->execute([$customer,$worker,$category,$seconds]);
    $id = (int)$pdo->lastInsertId();
    if ($service->complete(['id'=>$id],$proof) !== 'completed') throw new RuntimeException('Expected completion.');
    return $id;
};
$stats = function () use ($pdo,$worker): array {
    $row = $pdo->query('SELECT total_jobs,total_earnings FROM worker_profiles WHERE user_id='.$worker)->fetch();
    return [(int)$row['total_jobs'],(float)$row['total_earnings']];
};
$read = fn(int $id): array => $pdo->query('SELECT status,total_price,requires_admin_review FROM bookings WHERE id='.$id)->fetch();
$normal = $complete(28800);
priority1Check($stats() === [1,4000.0] && (float)$read($normal)['total_price'] === 4000.0, 'Exactly eight hours completes normally and initializes nullable statistics');
try {
    $service->complete(['id'=>$normal],$proof);
    throw new LogicException('Duplicate completion succeeded.');
} catch (Exception $e) {
    if (!str_contains($e->getMessage(),'must be in progress')) throw $e;
}
priority1Check($stats() === [1,4000.0], 'Completion retry leaves statistics unchanged');
$review = $complete(28801);
priority1Check($stats() === [1,4000.0] && (int)$read($review)['requires_admin_review'] === 1
    && $read($review)['total_price'] === null, 'Eight hours and one second completes with billing pending and totals unchanged');
$input = fn(int $id): array => [
    'booking_id'=>(string)$id, 'confirmed_price'=>'3250.25', 'confirmed_hours'=>'7.5','admin_notes'=>'Synthetic approval evidence',
];
approveOvertimeBilling($pdo,$admin,$input($review));
priority1Check($stats() === [2,7250.25] && (float)$read($review)['total_price'] === 3250.25, 'Approval records approved price and adds one job');
try {
    approveOvertimeBilling($pdo,$admin,$input($review));
    throw new LogicException('Duplicate approval succeeded.');
} catch (RuntimeException $e) {
    if (!str_contains($e->getMessage(),'no longer pending')) throw $e;
}
priority1Check($stats() === [2,7250.25], 'Approval retry leaves statistics unchanged');

final class Priority1FailingInsertPDO extends PDO {
    public string $failedTable = 'admin_audit_log';
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if (str_contains($query,'INSERT INTO ' . $this->failedTable)) throw new PDOException('Synthetic insert failure: ' . $this->failedTable);
        return parent::prepare($query,$options);
    }
}
$rollback = $complete(36000);
$failure = new Priority1FailingInsertPDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',
    DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if ($failure->query('SELECT DATABASE()')->fetchColumn() !== DB_NAME) throw new RuntimeException('Wrong rollback database.');
try {
    approveOvertimeBilling($failure,$admin,$input($rollback));
    throw new LogicException('Injected failure was not triggered.');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'Synthetic insert failure: admin_audit_log') throw $e;
}
$notice = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE title=?');
$notice->execute(['Billing Confirmed for Booking #'.$rollback]);
priority1Check($stats() === [2,7250.25] && (int)$read($rollback)['requires_admin_review'] === 1
    && $read($rollback)['total_price'] === null && (int)$notice->fetchColumn() === 0, 'Late failure rolls back booking, worker totals and notifications');

$failure->failedTable = 'notifications';
$pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status)
    VALUES (?,?,?,DATE_ADD(NOW(),INTERVAL 1 DAY),'Synthetic pending notification test','pending')")
    ->execute([$customer,$worker,$category]);
$notifyBooking = (int)$pdo->lastInsertId();
try {
    (new BookingService($failure,$customer,'customer'))->cancel(['id'=>$notifyBooking]);
    throw new LogicException('A booking action ignored a failed notification write.');
} catch (PDOException $e) {
    if ($e->getMessage() !== 'Synthetic insert failure: notifications') throw $e;
}
$events = $pdo->prepare('SELECT COUNT(*) FROM booking_status_history WHERE booking_id=?');
$events->execute([$notifyBooking]);
priority1Check($read($notifyBooking)['status'] === 'pending' && (int)$events->fetchColumn() === 0,
    'Failed booking notification rolls back the action and status history');
(new BookingService($pdo,$customer,'customer'))->cancel(['id'=>$notifyBooking]);
$retryNotice = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE dedupe_key=?');
$retryNotice->execute(["booking:$notifyBooking:cancelled:$worker"]);
priority1Check($read($notifyBooking)['status'] === 'cancelled' && (int)$retryNotice->fetchColumn() === 1,
    'Normal retry commits the booking action and its notice once');

$pdo->beginTransaction();
$pdo->query('SELECT id FROM worker_profiles WHERE user_id='.$worker.' FOR UPDATE')->fetch();
$first = priority1Spawn(__FILE__,['approve',(string)$admin,(string)$rollback,'3000.00']);
$second = priority1Spawn(__FILE__,['approve',(string)$admin,(string)$rollback,'3100.00']);
$ids = [(int)fgets($first[1][1]),(int)fgets($second[1][1])];
$wait = $pdo->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID IN (?,?) AND INFO LIKE 'SELECT id FROM worker_profiles WHERE user_id=%'");
$bothWaiting = false;
try {
    $deadline = microtime(true)+5;
    do {
        $wait->execute($ids);
        $bothWaiting = (int)$wait->fetchColumn() === 2;
        if (!$bothWaiting) usleep(20000);
    } while (!$bothWaiting && microtime(true)<$deadline);
    $pdo->commit();
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
$outcomes = [trim(priority1Collect($first)),trim(priority1Collect($second))];
sort($outcomes);
$approved = (float)$read($rollback)['total_price'];
$notice->execute(['Billing Confirmed for Booking #'.$rollback]);
$audit = $pdo->prepare("SELECT COUNT(*) FROM admin_audit_log WHERE target_type='booking' AND target_id=? AND action='booking.overtime_confirmed'");
$audit->execute([$rollback]);
priority1Check($bothWaiting && $outcomes === ['already resolved','approved'] && in_array($approved,[3000.0,3100.0],true)
    && $stats() === [3,7250.25+$approved] && (int)$notice->fetchColumn() === 2 && (int)$audit->fetchColumn() === 1,
    'Concurrent approvals credit the winning price once and record one audit event');

$noProfile = priority1User($pdo,'worker');
$pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,requires_admin_review)
    VALUES (?,?,?,NOW(),'Synthetic address','completed',1)")->execute([$customer,$noProfile,$category]);
$missing = (int)$pdo->lastInsertId();
try {
    approveOvertimeBilling($pdo,$admin,$input($missing));
    throw new LogicException('Approval succeeded without a worker profile.');
} catch (RuntimeException $e) {
    if (!str_contains($e->getMessage(),'Worker profile is missing')) throw $e;
}
priority1Check((int)$read($missing)['requires_admin_review'] === 1 && $read($missing)['total_price'] === null, 'Missing profile leaves billing pending');
session_abort();
