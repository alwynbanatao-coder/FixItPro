<?php
ob_start();
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/booking_maintenance.php';

$pdo = getDB();
$secondPdo = new PDO(
    'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);
$suffix = bin2hex(random_bytes(6));
$customerId = 0;
$workerId = 0;
$activeTrackWorkerId = 0;
$adminId = 0;
$acceptedBookingId = 0;
$inProgressBookingId = 0;
$approvedArrivalBookingId = 0;
$arrivedBookingId = 0;
$activeTrackingBookingId = 0;
$lockHeld = false;
$jobStateStmt = $pdo->prepare("
    SELECT last_run_at, lock_token, locked_until
    FROM system_jobs WHERE job_key=?
");
$jobStateStmt->execute([BOOKING_MAINTENANCE_JOB_KEY]);
$previousJobState = $jobStateStmt->fetch(PDO::FETCH_ASSOC) ?: null;
$jobExisted = $previousJobState !== null;
if ($jobExisted) {
    $pdo->prepare("
        UPDATE system_jobs
        SET last_run_at=NULL, lock_token=NULL, locked_until=NULL
        WHERE job_key=?
    ")->execute([BOOKING_MAINTENANCE_JOB_KEY]);
}

try {
    $userInsert = $pdo->prepare("
        INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at)
        VALUES (?, ?, ?, ?, 1, 1, NOW())
    ");
    $userInsert->execute(['Watchdog Test Customer', "watchdog-customer-$suffix@example.test", password_hash('SyntheticPass123!', PASSWORD_DEFAULT), 'customer']);
    $customerId = (int)$pdo->lastInsertId();
    $userInsert->execute(['Watchdog Test Worker', "watchdog-worker-$suffix@example.test", password_hash('SyntheticPass123!', PASSWORD_DEFAULT), 'worker']);
    $workerId = (int)$pdo->lastInsertId();
    $userInsert->execute(['Active Tracking Test Worker', "watchdog-active-worker-$suffix@example.test", password_hash('SyntheticPass123!', PASSWORD_DEFAULT), 'worker']);
    $activeTrackWorkerId = (int)$pdo->lastInsertId();
    $userInsert->execute(['Watchdog Test Admin', "watchdog-admin-$suffix@example.test", password_hash('SyntheticPass123!', PASSWORD_DEFAULT), 'admin']);
    $adminId = (int)$pdo->lastInsertId();
    $categoryId = (int)$pdo->query('SELECT id FROM categories WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
    if ($customerId <= 0 || $workerId <= 0 || $adminId <= 0 || $categoryId <= 0) {
        throw new RuntimeException('Could not create synthetic watchdog participants.');
    }

    $bookingInsert = $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status, started_at)
        VALUES (?, ?, ?, DATE_SUB(NOW(), INTERVAL 3 HOUR), 'Synthetic watchdog address', ?, ?)
    ");
    $bookingInsert->execute([$customerId, $workerId, $categoryId, 'accepted', null]);
    $acceptedBookingId = (int)$pdo->lastInsertId();
    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status, started_at)
        VALUES (?, ?, ?, DATE_SUB(NOW(), INTERVAL 10 HOUR), 'Synthetic watchdog address', 'in_progress', DATE_SUB(NOW(), INTERVAL 9 HOUR))
    ")->execute([$customerId, $workerId, $categoryId]);
    $inProgressBookingId = (int)$pdo->lastInsertId();
    $bookingInsert->execute([$customerId, $workerId, $categoryId, 'accepted', null]);
    $approvedArrivalBookingId = (int)$pdo->lastInsertId();
    $pdo->prepare("
        INSERT INTO booking_arrival_requests (
            booking_id, worker_id, reason, gps_failure_details, status,
            resolved_by, resolved_actor_role, resolution_reason, resolved_at
        ) VALUES (?, ?, 'Synthetic manual arrival', 'Synthetic GPS unavailable', 'approved', ?, 'customer', 'Synthetic customer approval', NOW())
    ")->execute([$approvedArrivalBookingId, $workerId, $customerId]);

    $pdo->prepare("
        INSERT INTO bookings (
            customer_id, worker_id, category_id, scheduled_at, address, status,
            travel_started_at, arrival_method, arrival_verified_at, arrival_lat,
            arrival_lng, arrival_accuracy_m, arrival_distance_m
        ) VALUES (
            ?, ?, ?, DATE_SUB(NOW(), INTERVAL 26 HOUR), 'Synthetic arrived address',
            'arrived', DATE_SUB(NOW(), INTERVAL 26 HOUR), 'gps',
            DATE_SUB(NOW(), INTERVAL 25 HOUR), 10.67650000, 122.95090000, 8.00, 42.00
        )
    ")->execute([$customerId, $workerId, $categoryId]);
    $arrivedBookingId = (int)$pdo->lastInsertId();
    $pdo->prepare("
        INSERT INTO booking_status_history (booking_id, from_status, to_status, changed_by, actor_role, reason, created_at)
        VALUES (?, 'accepted', 'arrived', ?, 'worker', 'Synthetic GPS arrival', DATE_SUB(NOW(), INTERVAL 25 HOUR))
    ")->execute([$arrivedBookingId, $workerId]);
    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status, travel_started_at)
        VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), 'Synthetic active travel address', 'accepted', NOW())
    ")->execute([$customerId, $activeTrackWorkerId, $categoryId]);
    $activeTrackingBookingId = (int)$pdo->lastInsertId();
    $locationInsert = $pdo->prepare("
        INSERT INTO worker_locations (worker_id, lat, lng, accuracy_m, fix_timestamp_ms, updated_at)
        VALUES (?, 10.67650000, 122.95090000, 8.00, 1700000000000, DATE_SUB(NOW(), INTERVAL 26 HOUR))
    ");
    $locationInsert->execute([$workerId]);
    $locationInsert->execute([$activeTrackWorkerId]);

    $lockStmt = $secondPdo->prepare('SELECT GET_LOCK(?, 0)');
    $lockStmt->execute([BOOKING_MAINTENANCE_LOCK_NAME]);
    $lockHeld = (int)$lockStmt->fetchColumn() === 1;
    if (!$lockHeld) {
        throw new RuntimeException('Second DB connection could not acquire the maintenance test lock.');
    }

    $contended = runLazyBookingMaintenance($pdo);
    if (($contended['status'] ?? '') !== 'locked') {
        throw new RuntimeException('Maintenance did not skip while a second DB connection held the lock.');
    }
    $releaseStmt = $secondPdo->prepare('SELECT RELEASE_LOCK(?)');
    $releaseStmt->execute([BOOKING_MAINTENANCE_LOCK_NAME]);
    $lockHeld = false;
    echo "PASS: Two independent MariaDB connections prove the maintenance advisory lock excludes concurrent runs.\n";

    $maintenanceFailed = runNotificationPollMaintenance($pdo, static function (PDO $pdo): void {
        throw new RuntimeException('Synthetic forced maintenance failure for notification-poll test.');
    });
    if ($maintenanceFailed !== false || (int)$pdo->query('SELECT 1')->fetchColumn() !== 1) {
        throw new RuntimeException('A maintenance exception escaped the notification-poll isolation boundary.');
    }
    echo "PASS: Forced maintenance exception is caught and notification polling can continue.\n";

    $result = runLazyBookingMaintenance($pdo);
    if (($result['status'] ?? '') !== 'ran') {
        throw new RuntimeException('Maintenance did not run after the competing lock was released.');
    }
    if ((int)($result['watchdog']['deleted_stale_worker_locations'] ?? 0) < 1) {
        throw new RuntimeException('Watchdog did not delete the stale location row after its tracking retention window.');
    }
    $locationStmt = $pdo->prepare('SELECT COUNT(*) FROM worker_locations WHERE worker_id=?');
    $locationStmt->execute([$workerId]);
    if ((int)$locationStmt->fetchColumn() !== 0) {
        throw new RuntimeException('A location row older than 24 hours after tracking ended was not deleted.');
    }
    $locationStmt->execute([$activeTrackWorkerId]);
    if ((int)$locationStmt->fetchColumn() !== 1) {
        throw new RuntimeException('Cleanup deleted location data for a currently authorized travel booking.');
    }
    $arrivalEvidence = $pdo->prepare('SELECT arrival_method, arrival_verified_at, arrival_lat, arrival_lng FROM bookings WHERE id=?');
    $arrivalEvidence->execute([$arrivedBookingId]);
    $arrival = $arrivalEvidence->fetch(PDO::FETCH_ASSOC);
    if (!$arrival || $arrival['arrival_method'] !== 'gps'
        || $arrival['arrival_verified_at'] === null
        || abs((float)$arrival['arrival_lat'] - 10.6765) > 0.00000001
        || abs((float)$arrival['arrival_lng'] - 122.9509) > 0.00000001) {
        throw new RuntimeException('Location cleanup removed or changed persisted booking arrival evidence.');
    }
    echo "PASS: Watchdog deletes location rows beyond 24-hour post-tracking retention, preserves active tracking, and retains booking arrival evidence.\n";

    $notificationStmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND dedupe_key=?');
    $acceptedKey = 'watchdog:booking:' . $acceptedBookingId . ':accepted-no-arrival-2h:admin:' . $adminId;
    $notificationStmt->execute([$adminId, $acceptedKey]);
    if ((int)$notificationStmt->fetchColumn() !== 1) {
        throw new RuntimeException('Accepted overdue booking did not produce its deduplicated admin notification.');
    }
    $progressKey = 'watchdog:booking:' . $inProgressBookingId . ':in-progress-over-8h:admin:' . $adminId;
    $notificationStmt->execute([$adminId, $progressKey]);
    if ((int)$notificationStmt->fetchColumn() !== 1) {
        throw new RuntimeException('Long-running in-progress booking did not produce its deduplicated admin notification.');
    }
    $approvedKey = 'watchdog:booking:' . $approvedArrivalBookingId . ':accepted-no-arrival-2h:admin:' . $adminId;
    $notificationStmt->execute([$adminId, $approvedKey]);
    if ((int)$notificationStmt->fetchColumn() !== 0) {
        throw new RuntimeException('Approved arrival request was incorrectly treated as no arrival.');
    }

    $statusStmt = $pdo->prepare('SELECT status FROM bookings WHERE id=?');
    $statusStmt->execute([$acceptedBookingId]);
    $acceptedStatus = $statusStmt->fetchColumn();
    $statusStmt->execute([$inProgressBookingId]);
    $progressStatus = $statusStmt->fetchColumn();
    if ($acceptedStatus !== 'accepted' || $progressStatus !== 'in_progress') {
        throw new RuntimeException('Watchdog changed a booking status.');
    }
    echo "PASS: Watchdog flags accepted-no-arrival and >8h in-progress bookings without changing statuses; approved arrival is excluded.\n";

    $again = runLazyBookingMaintenance($pdo);
    if (($again['status'] ?? '') !== 'interval') {
        throw new RuntimeException('Maintenance did not enforce its five-minute run interval.');
    }
    $notificationStmt->execute([$adminId, $acceptedKey]);
    if ((int)$notificationStmt->fetchColumn() !== 1) {
        throw new RuntimeException('Repeat poll created a duplicate watchdog notification.');
    }
    echo "PASS: Immediate repeated poll is skipped by system_jobs and produces no duplicate notification.\n";

    if (session_status() === PHP_SESSION_NONE) {
        session_id(bin2hex(random_bytes(16)));
        session_start();
    }
    $_SESSION['user_id'] = $adminId;
    $_SESSION['user_role'] = 'admin';
    $_SERVER['SCRIPT_NAME'] = '/admin/dashboard.php';
    $_SERVER['REQUEST_URI'] = '/admin/dashboard.php';
    ob_start();
    include __DIR__ . '/../admin/dashboard.php';
    $dashboard = ob_get_clean();
    if (!str_contains($dashboard, 'Needs attention')
        || !str_contains($dashboard, '#' . $acceptedBookingId)
        || !str_contains($dashboard, '#' . $inProgressBookingId)
        || !str_contains($dashboard, 'name="action" value="cancel"')
        || !str_contains($dashboard, 'name="action" value="complete"')
        || !str_contains($dashboard, 'name="proof_image"')
        || !str_contains($dashboard, 'action="/Skilledworkers2/api/booking.php"')) {
        throw new RuntimeException('Admin dashboard did not render both watchdog attention bookings.');
    }
    echo "PASS: Needs attention rows render accepted-booking cancel and in-progress completion actions through the existing API; completion requires proof.\n";
} finally {
    if ($lockHeld) {
        $secondPdo->prepare('SELECT RELEASE_LOCK(?)')->execute([BOOKING_MAINTENANCE_LOCK_NAME]);
    }
    if ($adminId > 0) {
        $pdo->prepare('DELETE FROM notifications WHERE user_id=?')->execute([$adminId]);
        $pdo->prepare('DELETE FROM admin_audit_log WHERE admin_id=?')->execute([$adminId]);
    }
    $bookingIds = array_values(array_filter([$acceptedBookingId, $inProgressBookingId, $approvedArrivalBookingId, $arrivedBookingId, $activeTrackingBookingId]));
    if ($bookingIds) {
        $placeholders = implode(',', array_fill(0, count($bookingIds), '?'));
        $pdo->prepare("DELETE FROM booking_arrival_requests WHERE booking_id IN ($placeholders)")->execute($bookingIds);
        $pdo->prepare("DELETE FROM booking_status_history WHERE booking_id IN ($placeholders)")->execute($bookingIds);
        $pdo->prepare("DELETE FROM bookings WHERE id IN ($placeholders)")->execute($bookingIds);
    }
    foreach ([$customerId, $workerId, $activeTrackWorkerId, $adminId] as $userId) {
        if ($userId > 0) {
            $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$userId]);
        }
    }
    if (!$jobExisted) {
        $pdo->prepare('DELETE FROM system_jobs WHERE job_key=?')->execute([BOOKING_MAINTENANCE_JOB_KEY]);
    } else {
        $pdo->prepare("
            UPDATE system_jobs
            SET last_run_at=?, lock_token=?, locked_until=?
            WHERE job_key=?
        ")->execute([
            $previousJobState['last_run_at'],
            $previousJobState['lock_token'],
            $previousJobState['locked_until'],
            BOOKING_MAINTENANCE_JOB_KEY,
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        session_destroy();
    }
}
ob_end_flush();
