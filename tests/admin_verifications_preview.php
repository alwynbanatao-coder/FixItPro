<?php
/**
 * Isolated Preview Server for Admin Verifications Playwright Testing.
 * Connects ONLY to the isolated test database fixitpro_identity_phase1_test.
 */
if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)) {
    http_response_code(403);
    exit;
}

$root = dirname(__DIR__);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$relPath = preg_replace('~^/Skilledworkers2~', '', $path);

// Serve static assets
if (preg_match('~^/assets/(?:css/[a-z0-9_-]+\.css|js/[a-z0-9_-]+\.js|uploads/.+|images/.+)$~D', $relPath)) {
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
        default => 'application/octet-stream'
    };
    header("Content-Type: $mime");
    readfile($file);
    exit;
}

// Ensure session starts with synthetic admin logged in
session_start();
define('DB_NAME', 'fixitpro_identity_phase1_test');
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3307);

require_once $root . '/includes/config.php';
require_once $root . '/includes/auth.php';

$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=fixitpro_identity_phase1_test;charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

// Verify database identity
$dbCheck = $pdo->query('SELECT DATABASE() db, @@port port')->fetch(PDO::FETCH_ASSOC);
if ($dbCheck['db'] !== 'fixitpro_identity_phase1_test' || (int)$dbCheck['port'] !== 3307) {
    http_response_code(500);
    echo "Safety violation: database is not fixitpro_identity_phase1_test on port 3307";
    exit;
}

$admin = $pdo->query("SELECT id, name, email, role FROM users WHERE role='admin' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$admin) {
    // Seed an admin if none in test DB
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Admin Tester', 'admin-preview@example.test', 'secret', 'admin', 1, 1, NOW())")->execute();
    $adminId = (int)$pdo->lastInsertId();
    $admin = ['id' => $adminId, 'name' => 'Admin Tester', 'email' => 'admin-preview@example.test', 'role' => 'admin'];
}

$_SESSION['user_id'] = (int)$admin['id'];
$_SESSION['user_role'] = 'admin';
$_SESSION['name'] = $admin['name'];
$_SESSION['email'] = $admin['email'];

if (str_starts_with($relPath, '/api/serve_document.php')) {
    include $root . '/api/serve_document.php';
    exit;
}

if ($relPath === '/' || $relPath === '/admin/verifications.php') {
    include $root . '/admin/verifications.php';
    exit;
}

http_response_code(404);
echo "404 Not Found: $path";
