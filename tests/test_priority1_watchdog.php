<?php
require_once __DIR__.'/priority1_bootstrap.php';
require_once __DIR__.'/../includes/booking_maintenance.php';
require_once __DIR__.'/../includes/notification_workflows.php';
priority1Connection(in_array('--init', $argv, true));
$pdo = getDB();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== DB_NAME) throw new RuntimeException('Wrong dashboard database.');
ob_start();
$pdo->beginTransaction();
try {
    $pdo->exec("SET timestamp=UNIX_TIMESTAMP('2030-03-01 12:00:00')");
    $customer = priority1User($pdo, 'customer');
    $worker = priority1User($pdo, 'worker');
    $admin = priority1User($pdo, 'admin');
    $category = (int)$pdo->query('SELECT MIN(id) FROM categories')->fetchColumn();
    $book = $pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,arrival_verified_at)
        VALUES (?,?,?,NOW(),'Synthetic address',?,?)");
    $request = $pdo->prepare("INSERT INTO booking_arrival_requests (booking_id,worker_id,reason,gps_failure_details,requested_at)
        VALUES (?,?,'Synthetic request','Synthetic location failure',?)");
    $fixture = function (string $status, ?string $arrival, ?string $pending) use ($pdo,$book,$request,$customer,$worker,$category): int {
        $book->execute([$customer,$worker,$category,$status,$arrival]);
        $id = (int)$pdo->lastInsertId();
        if ($pending !== null) $request->execute([$id,$worker,$pending]);
        return $id;
    };
    $old = '2030-03-01 09:59:59';
    $exact = '2030-03-01 10:00:00';
    $pending = $fixture('accepted', null, $old);
    $arrived = $fixture('arrived', $old, null);
    $both = $fixture('arrived', $old, $old);
    $recovery = $fixture('arrived', null, $old);
    $fixture('accepted', null, $exact);
    $fixture('arrived', $exact, $exact);
    $fixture('accepted', null, '2030-03-01 10:00:01');
    $fixture('arrived', '2030-03-01 10:00:01', null);
    $rows = findBookingsNeedingAttention($pdo);
    priority1Check(array_map('intval', array_column($rows,'id')) === [$pending,$arrived,$both,$recovery], 'One dashboard row per affected booking, excluding exactly two hours and newer');
    priority1Check((int)$rows[2]['pending_arrival_requests'] === 1 && (int)$rows[2]['stalled_arrived_bookings'] === 1, 'Overlapping stalls retain both reasons');
    priority1Session($admin);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/admin/dashboard.php';
    ob_start();
    require __DIR__.'/../admin/dashboard.php';
    $dashboard = ob_get_clean();
    priority1Check(substr_count($dashboard, ">#$both</a>") === 1
        && str_contains($dashboard,'Manual arrival request pending')
        && str_contains($dashboard,'Arrival verified · service not started')
        && str_contains($dashboard,"/admin/bookings.php?q=$both"), 'Rendered dashboard lists one row with both reasons and a recovery link');
    $first = runBookingWatchdog($pdo);
    $second = runBookingWatchdog($pdo);
    $alerts = $pdo->prepare('SELECT dedupe_key FROM notifications WHERE user_id=? ORDER BY dedupe_key');
    $alerts->execute([$admin]);
    $keys = $alerts->fetchAll(PDO::FETCH_COLUMN);
    priority1Check($first === $second && $first['pending_arrival_requests'] === 3 && $first['stalled_arrived_bookings'] === 2, 'Both maintenance counts are accurate on repeated runs');
    priority1Check(count($keys) === 5 && in_array("watchdog:booking:$both:pending-arrival-request-2h:admin:$admin", $keys, true)
        && in_array("watchdog:booking:$both:arrived-not-started-2h:admin:$admin", $keys, true), 'Distinct administrator alerts deduplicate on repeated runs');
    priority1Check(notificationDestination(['dedupe_key'=>"watchdog:booking:$both:arrived-not-started-2h:admin:$admin"],'admin')
        === BASE_URL."/admin/bookings.php?q=$both", 'Watchdog notification links directly to the flagged booking');
    $pdo->prepare("UPDATE booking_arrival_requests SET status='rejected' WHERE booking_id IN (?,?)")->execute([$pending,$both]);
    $pdo->prepare("UPDATE bookings SET status='in_progress' WHERE id IN (?,?,?)")->execute([$arrived,$both,$recovery]);
    $resolved = runBookingWatchdog($pdo);
    priority1Check($resolved['pending_arrival_requests'] === 0 && $resolved['stalled_arrived_bookings'] === 0
        && findBookingsNeedingAttention($pdo) === [], 'Resolved requests and advanced bookings leave the attention list');
} finally {
    $pdo->rollBack();
}
