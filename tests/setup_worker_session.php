<?php
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';

$pdo = getDB();
// Get or create verified worker in skilledworkers_test
$worker = $pdo->query("SELECT u.id, u.name, u.email FROM users u JOIN worker_profiles wp ON wp.user_id = u.id WHERE u.role = 'worker' AND u.is_verified = 1 LIMIT 1")->fetch();

if (!$worker) {
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Carlos Worker', 'carlos.worker@example.test', 'Pass123!', 'worker', 1, 1, NOW())")->execute();
    $workerId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO worker_profiles (user_id, hourly_rate, is_available, service_lat, service_lng) VALUES (?, 400.00, 1, 10.6765, 122.9509)")->execute([$workerId]);
} else {
    $workerId = (int)$worker['id'];
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
$workerSid = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
session_id($workerSid);
session_start();
$_SESSION['user_id'] = $workerId;
$_SESSION['user_role'] = 'worker';
$_SESSION['name'] = 'Carlos Worker';
$_SESSION['csrf_token'] = bin2hex(random_bytes(16));
session_write_close();

echo json_encode([
    'worker_id' => $workerId,
    'session_id' => $workerSid,
    'session_file' => session_save_path() . '/sess_' . $workerSid
]);
