<?php
/**
 * Isolated Preview Server for Phase 6 Final End-to-End Playwright Testing.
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

// Safety check
$dbCheck = $pdo->query('SELECT DATABASE() db, @@port port')->fetch(PDO::FETCH_ASSOC);
if ($dbCheck['db'] !== 'fixitpro_phase3_test' || (int)$dbCheck['port'] !== 3307) {
    http_response_code(500);
    echo "Safety violation: database is not fixitpro_phase3_test on port 3307";
    exit;
}

// Determine role based on request or URL
$asRole = $_GET['as'] ?? null;
if (!$asRole) {
    if (str_starts_with($relPath, '/customer/')) {
        $asRole = 'customer';
    } elseif (str_starts_with($relPath, '/worker/')) {
        $asRole = 'worker';
    } elseif (str_starts_with($relPath, '/admin/')) {
        $asRole = 'admin';
    } else {
        $asRole = 'customer';
    }
}

if ($asRole === 'admin') {
    $admin = $pdo->query("SELECT id, name, email, role FROM users WHERE role = 'admin' AND is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($admin) {
        $_SESSION['user_id'] = (int)$admin['id'];
        $_SESSION['user_role'] = 'admin';
        $_SESSION['role'] = 'admin';
        $_SESSION['name'] = $admin['name'];
        $_SESSION['email'] = $admin['email'];
    }
} elseif ($asRole === 'worker') {
    $worker = $pdo->query("SELECT u.id, u.name, u.email, u.role FROM users u JOIN worker_profiles wp ON wp.user_id = u.id WHERE u.role = 'worker' AND u.is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($worker) {
        $_SESSION['user_id'] = (int)$worker['id'];
        $_SESSION['user_role'] = 'worker';
        $_SESSION['role'] = 'worker';
        $_SESSION['name'] = $worker['name'];
        $_SESSION['email'] = $worker['email'];
    }
} else {
    $customer = $pdo->query("SELECT id, name, email, role FROM users WHERE role = 'customer' AND is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($customer) {
        $_SESSION['user_id'] = (int)$customer['id'];
        $_SESSION['user_role'] = 'customer';
        $_SESSION['role'] = 'customer';
        $_SESSION['name'] = $customer['name'];
        $_SESSION['email'] = $customer['email'];
    }
}

// API Routes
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
if (str_starts_with($relPath, '/api/job_action.php')) {
    include $root . '/api/job_action.php';
    exit;
}

// Customer Routes
if ($relPath === '/customer/book.php') {
    include $root . '/customer/book.php';
    exit;
}
if ($relPath === '/customer/worker_profile.php') {
    include $root . '/customer/worker_profile.php';
    exit;
}

// Worker Routes
if ($relPath === '/worker/profile.php') {
    include $root . '/worker/profile.php';
    exit;
}
if ($relPath === '/worker/dashboard.php') {
    include $root . '/worker/dashboard.php';
    exit;
}

// Admin Routes
if ($relPath === '/admin/verifications.php') {
    include $root . '/admin/verifications.php';
    exit;
}

http_response_code(404);
echo "404 Not Found: $path";

