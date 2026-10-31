<?php

require_once __DIR__ . '/test_guard.php';
if (php_sapi_name() !== 'cli') {
    die("CLI only.\n");
}
require_once __DIR__ . '/../includes/auth.php';

// Ensure session file exists for customer
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
$sessId = '9085e41d43eebfe736f8364c2b61da8f';
session_id($sessId);
session_start();

$_SESSION['user_id'] = 2;
$_SESSION['user_name'] = 'Test Customer';
$_SESSION['user_email'] = 'customer@test.local';
$_SESSION['user_role'] = 'customer';
$_SESSION['logged_in'] = true;

// Also setup pending_user for verify_otp.php screenshot
$_SESSION['pending_user'] = [
    'id' => 2,
    'name' => 'John Customer',
    'email' => 'customer@test.local',
    'role' => 'customer'
];
$_SESSION['otp_mode'] = 'login';
$_SESSION['login_otp'] = '849201';
$_SESSION['otp_time'] = time();
$_SESSION['otp_attempts'] = 0;

session_write_close();
echo "Session configured successfully: $sessId\n";
