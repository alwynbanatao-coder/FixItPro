<?php

require_once __DIR__ . '/test_guard.php';
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('CLI access only.');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
$pdo = getDB();

echo "=== WORKER #4 COMPLETED BOOKINGS ===\n";
$stmt = $pdo->query("
    SELECT id, customer_id, worker_id, scheduled_at, started_at, completed_at, duration_hours, total_price, notes, address
    FROM bookings
    WHERE worker_id = 4 AND status = 'completed'
    ORDER BY total_price DESC
");
while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
    echo sprintf(
        "Booking #%d: ₱%s | Scheduled: %s | Started: %s | Completed: %s | Duration: %s hrs | Notes: %s\n",
        $r['id'],
        number_format((float)$r['total_price'], 2),
        $r['scheduled_at'] ?? 'NULL',
        $r['started_at'] ?? 'NULL',
        $r['completed_at'] ?? 'NULL',
        $r['duration_hours'] ?? 'NULL',
        $r['notes'] ?? 'None'
    );
}

echo "\n=== ALL BOOKINGS > ₱5,000 (ANY WORKER) ===\n";
$stmt = $pdo->query("
    SELECT id, customer_id, worker_id, status, scheduled_at, started_at, completed_at, duration_hours, total_price, notes, address
    FROM bookings
    WHERE total_price > 5000
    ORDER BY total_price DESC
");
while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
    echo sprintf(
        "Booking #%d (Worker #%d): ₱%s | Status: %s | Scheduled: %s | Started: %s | Completed: %s | Duration: %s hrs | Notes: %s\n",
        $r['id'],
        $r['worker_id'],
        number_format((float)$r['total_price'], 2),
        $r['status'],
        $r['scheduled_at'] ?? 'NULL',
        $r['started_at'] ?? 'NULL',
        $r['completed_at'] ?? 'NULL',
        $r['duration_hours'] ?? 'NULL',
        $r['notes'] ?? 'None'
    );
}
