<?php
/**
 * Isolated Preview Server for Phase 5 Customer Discovery & Booking Playwright Testing.
 * Connects ONLY to the isolated test database fixitpro_phase3_test on port 3307.
 */
if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)) {
    http_response_code(403);
    exit;
}

$root = dirname(__DIR__);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$relPath = preg_replace('~^/Skilledworkers2~', '', $path);

// Serve static assets
if (preg_match('~^/assets/(?:css/[a-z0-9_-]+\.css|js/[a-z0-9_-]+\.js|data/[a-z0-9_.-]+|uploads/.+|images/.+)$~D', $relPath)) {
    $file = $root . $relPath;
    if (!is_file($file)) {
        http_response_code(404);
        exit;
    }
    $mime = match(pathinfo($file, PATHINFO_EXTENSION)) {
        'css' => 'text/css',
        'js' => 'application/javascript',
        'png' => 'image/png',
        'jpg', 'jpeg' => 'image/jpeg',
        'svg' => 'image/svg+xml',
        'json', 'geojson' => 'application/json',
        default => 'application/octet-stream'
    };
    header("Content-Type: $mime");
    readfile($file);
    exit;
}

// Session setup
session_start();
define('DB_NAME', 'fixitpro_phase3_test');
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3307);

putenv('DB_NAME=fixitpro_phase3_test');
putenv('DB_PORT=3307');

require_once $root . '/includes/config.php';
require_once $root . '/includes/auth.php';

$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=fixitpro_phase3_test;charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

// Verify database identity
$dbCheck = $pdo->query('SELECT DATABASE() db, @@port port')->fetch(PDO::FETCH_ASSOC);
if ($dbCheck['db'] !== 'fixitpro_phase3_test' || (int)$dbCheck['port'] !== 3307) {
    http_response_code(500);
    echo "Safety violation: database is not fixitpro_phase3_test on port 3307";
    exit;
}

// Ensure customer exists and is logged in for customer routes
$customer = $pdo->query("SELECT id, name, email, role FROM users WHERE role = 'customer' AND is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$customer) {
    $pdo->prepare('INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at, phone, address, default_barangay, default_landmark, default_lat, default_lng, created_at) VALUES ("Corina Customer", "customer.phase5@example.test", "hash", "customer", 1, 0, NOW(), "09193334444", "123 Lacson Street", "Mandalagan", "Near Robinson Place", 10.6840, 122.9560, NOW())')->execute();
    $customer = $pdo->query("SELECT id, name, email, role FROM users WHERE email = 'customer.phase5@example.test'")->fetch(PDO::FETCH_ASSOC);
}

$_SESSION['user_id'] = (int)$customer['id'];
$_SESSION['user_role'] = 'customer';
$_SESSION['role'] = 'customer';
$_SESSION['name'] = $customer['name'];
$_SESSION['email'] = $customer['email'];

if (str_starts_with($relPath, '/api/dss.php')) {
    include $root . '/api/dss.php';
    exit;
}

if (str_starts_with($relPath, '/api/worker_slots.php')) {
    include $root . '/api/worker_slots.php';
    exit;
}

if (str_starts_with($relPath, '/api/serve_document.php')) {
    include $root . '/api/serve_document.php';
    exit;
}

if ($relPath === '/customer/book.php') {
    include $root . '/customer/book.php';
    exit;
}

if ($relPath === '/customer/worker_profile.php') {
    include $root . '/customer/worker_profile.php';
    exit;
}

http_response_code(404);
echo "404 Not Found: $path";

