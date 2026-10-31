<?php
/**
 * Test authentication bridge for headless browser snapshots.
 * Strictly forbidden on non-test databases.
 */
$testDatabase = getenv('DB_NAME') ?: '';
if (!preg_match('/_test$/', $testDatabase)) {
    http_response_code(403);
    exit('Denied: test environment only.');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

$pdo = getDB();
$worker = $pdo->query("SELECT u.id, u.name, u.email FROM users u JOIN worker_profiles wp ON wp.user_id = u.id WHERE u.role = 'worker' AND u.is_verified = 1 LIMIT 1")->fetch();

if (!$worker) {
    http_response_code(500);
    exit('Worker not found in test database.');
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$_SESSION['user_id'] = (int)$worker['id'];
$_SESSION['user_name'] = $worker['name'];
$_SESSION['user_email'] = $worker['email'];
$_SESSION['user_role'] = 'worker';
$_SESSION['logged_in'] = true;
$_SESSION['csrf_token'] = bin2hex(random_bytes(16));

$redirectTo = $_GET['redirect'] ?? '/Skilledworkers2/worker/dashboard.php';
header('Location: ' . $redirectTo);
exit;
