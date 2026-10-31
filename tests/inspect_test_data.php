<?php

require_once __DIR__ . '/test_guard.php';
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('CLI access only.');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
$pdo = getDB();

echo "====================================================\n";
echo "DEEP SCAN OF ALL TABLES FOR TEST ROWS & INTEGRITY\n";
echo "====================================================\n\n";

// 1. ALL TABLES SCAN FOR TEST ROWS
$testPatterns = ['%test%', '%probe%', '%flow%', '%mock%', '%example.com%'];

// Notifications
echo "--- 1. NOTIFICATIONS ---\n";
$stmt = $pdo->query("SELECT id, user_id, title, message, created_at FROM notifications WHERE title LIKE '%test%' OR message LIKE '%test%' OR title LIKE '%flow%' OR message LIKE '%flow%' ORDER BY id DESC");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Found " . count($rows) . " rows.\n";
foreach ($rows as $r) print_r($r);

// Booking status history
echo "\n--- 2. BOOKING STATUS HISTORY ---\n";
$stmt = $pdo->query("SELECT id, booking_id, from_status, to_status, changed_by, actor_role, reason, created_at FROM booking_status_history WHERE reason LIKE '%test%' OR reason LIKE '%probe%' OR reason LIKE '%flow%' ORDER BY id DESC");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Found " . count($rows) . " rows.\n";
foreach ($rows as $r) print_r($r);

// Admin audit log
echo "\n--- 3. ADMIN AUDIT LOG ---\n";
$stmt = $pdo->query("SELECT id, admin_id, action, target_type, target_id, reason, created_at FROM admin_audit_log WHERE action LIKE '%test%' OR reason LIKE '%test%' OR reason LIKE '%flow%' ORDER BY id DESC");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Found " . count($rows) . " rows.\n";
foreach ($rows as $r) print_r($r);

// Login attempts
echo "\n--- 4. LOGIN ATTEMPTS ---\n";
$stmt = $pdo->query("SELECT id, email, ip_address, attempted_at FROM login_attempts WHERE email LIKE '%test%' OR email LIKE '%probe%' OR email LIKE '%flow%' OR email LIKE '%example.com%' ORDER BY id DESC");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Found " . count($rows) . " rows.\n";
foreach ($rows as $r) print_r($r);

// Email verifications
echo "\n--- 5. EMAIL VERIFICATIONS ---\n";
$stmt = $pdo->query("SELECT ev.id, ev.user_id, u.email, ev.used, ev.created_at FROM email_verifications ev JOIN users u ON u.id = ev.user_id WHERE u.email LIKE '%test%' OR u.email LIKE '%probe%' OR u.email LIKE '%flow%' ORDER BY ev.id DESC");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Found " . count($rows) . " rows.\n";
foreach ($rows as $r) print_r($r);

// Messages
echo "\n--- 6. MESSAGES ---\n";
$stmt = $pdo->query("SELECT id, booking_id, sender_id, message, created_at FROM messages WHERE message LIKE '%CSRF%' OR message LIKE '%test%' OR message LIKE '%probe%' ORDER BY id DESC");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Found " . count($rows) . " rows.\n";
foreach ($rows as $r) print_r($r);

// Users
echo "\n--- 7. USERS ---\n";
$stmt = $pdo->query("SELECT id, name, email, role, is_active, is_verified, created_at FROM users WHERE email LIKE '%test%' OR email LIKE '%probe%' OR email LIKE '%flow%' OR email LIKE '%example.com%' ORDER BY id DESC");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Found " . count($rows) . " rows.\n";
foreach ($rows as $r) {
    // Distinguish seed users from test-created users
    $isSeed = in_array($r['id'], [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16]);
    echo "ID {$r['id']} ({$r['name']} <{$r['email']}>) [Role: {$r['role']}] - " . ($isSeed ? "PRE-EXISTING SEED USER" : "TEST-CREATED USER") . "\n";
}

// 2. BOOKING #5 DEEP INSPECTION
echo "\n--- 8. BOOKING #5 EXACT STATE ---\n";
$stmt = $pdo->query("SELECT * FROM bookings WHERE id = 5");
$b5 = $stmt->fetch(PDO::FETCH_ASSOC);
print_r($b5);

// Check if booking_status_history has records for booking #5
$stmt = $pdo->query("SELECT * FROM booking_status_history WHERE booking_id = 5 ORDER BY id ASC");
$b5History = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Booking #5 Status History:\n";
foreach ($b5History as $h) print_r($h);

// 3. CHECK REFERENCES TO THE 8 DUMMY TEST PNGs ACROSS ENTIRE DB
echo "\n--- 9. CHECK REFERENCES TO 8 TEST PNGs ACROSS ALL COLUMNS ---\n";
$dummyPngs = [
    'assets/uploads/verifications/45d9a689a103d2eb46f58641e5635ab3.png',
    'assets/uploads/verifications/b7cb5dcb6406e37039191dbb962fb66b.png',
    'assets/uploads/verifications/test_id.png',
    'assets/uploads/portfolio/52943049e7c8cd9011d713e4e2a176e5.png',
    'assets/uploads/portfolio/7e40ca1f32ca476b795a30ea1df00657.png',
    'assets/uploads/proofs/01f5e1811a152b35ce846fb1e5e70064.png',
    'assets/uploads/proofs/1312d0c61475fa00252b767cd1b0d7cc.png',
    'assets/uploads/proofs/test_proof.png'
];

foreach ($dummyPngs as $png) {
    $base = basename($png);
    echo "Checking '$png' (or '$base'):\n";
    $tablesToCheck = [
        'worker_verifications' => 'file_path',
        'portfolio_images'     => 'file_path',
        'worker_certifications'=> 'file_path',
        'bookings'             => 'proof_image',
        'worker_profiles'      => 'id_document'
    ];
    $foundIn = [];
    foreach ($tablesToCheck as $tbl => $col) {
        $st = $pdo->prepare("SELECT id FROM $tbl WHERE $col LIKE ?");
        $st->execute(["%$base%"]);
        $hits = $st->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($hits)) {
            $foundIn[] = "$tbl.$col (IDs: " . implode(',', $hits) . ")";
        }
    }
    if (empty($foundIn)) {
        echo "  -> UNREFERENCED anywhere in database.\n";
    } else {
        echo "  -> REFERENCED in: " . implode('; ', $foundIn) . "\n";
    }
}

// 4. REAL BOOKINGS vs STORED TOTAL_JOBS / EARNINGS
echo "\n--- 10. REAL BOOKINGS vs STORED COUNTERS PER WORKER ---\n";
$stmt = $pdo->query("
    SELECT 
        u.id AS user_id,
        u.name,
        wp.id AS wp_id,
        wp.total_jobs AS stored_total_jobs,
        wp.total_earnings AS stored_total_earnings,
        (SELECT COUNT(*) FROM bookings b WHERE b.worker_id = u.id AND b.status = 'completed') AS actual_completed_jobs,
        (SELECT COALESCE(SUM(b.total_price), 0.00) FROM bookings b WHERE b.worker_id = u.id AND b.status = 'completed') AS actual_completed_earnings,
        (SELECT COUNT(*) FROM bookings b WHERE b.worker_id = u.id) AS total_all_status_bookings
    FROM users u
    JOIN worker_profiles wp ON wp.user_id = u.id
    ORDER BY u.id ASC
");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    echo "Worker: {$row['name']} (User #{$row['user_id']}, Profile #{$row['wp_id']})\n";
    echo "  Stored total_jobs: {$row['stored_total_jobs']}  | Actual completed bookings: {$row['actual_completed_jobs']} (All statuses: {$row['total_all_status_bookings']})\n";
    echo "  Stored total_earnings: ₱{$row['stored_total_earnings']} | Actual completed earnings: ₱{$row['actual_completed_earnings']}\n\n";
}
