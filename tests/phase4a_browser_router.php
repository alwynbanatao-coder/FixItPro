<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || getenv('DB_NAME') !== 'skilledworker_backupdb_test' || getenv('DB_PORT') !== '3307'
    || getenv('FIXITPRO_PHASE3B_TEST') !== '1') {
    http_response_code(403);
    exit;
}
$path = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($path === '/Skilledworkers2-backup-20261122/__phase4a/health') {
    header('Content-Type: text/plain');
    echo 'PHASE4A_BROWSER_TEST';
    exit;
}
if ($path === '/Skilledworkers2-backup-20261122/__phase4a/otp-preview') {
    require_once __DIR__ . '/../includes/auth.php';
    $expected = getenv('PHASE4A_BROWSER_TOKEN');
    $given = $_GET['token'] ?? '';
    if (!is_string($expected) || strlen($expected) < 32 || !is_string($given)
        || !hash_equals($expected, $given) || getDB()->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test') {
        http_response_code(403); exit;
    }
    clearAuthChallenge();
    $_SESSION['otp_mode'] = 'email_verify';
    $_SESSION['pending_user'] = ['id' => 0, 'name' => 'Preview', 'email' => 'preview@example.test', 'role' => 'customer'];
    $_SESSION['login_otp'] = '000000';
    $_SESSION['otp_time'] = time();
    $_SESSION['otp_attempts'] = 0;
    $_SESSION['otp_resend_count'] = 0;
    header('Location: /Skilledworkers2-backup-20261122/verify_otp.php');
    exit;
}
if ($path === '/Skilledworkers2-backup-20261122/__phase4a/diagnostic') {
    require_once __DIR__ . '/../includes/auth.php';
    require_once __DIR__ . '/../includes/classes/SpecificQuoteTravelService.php';
    $expected = getenv('PHASE4A_BROWSER_TOKEN');
    $given = $_GET['token'] ?? '';
    $user = getCurrentUser();
    if (!is_string($expected) || !is_string($given) || !hash_equals($expected, $given)
        || !$user || $user['name'] !== 'Synthetic Phase4A') { http_response_code(403); exit; }
    $pdo = getDB();
    header('Content-Type: application/json');
    echo json_encode(['role' => $user['role'], 'quote_enabled' => BookingPricing::specificQuoteEnabled($pdo),
        'travel_enabled' => SpecificQuoteTravelService::enabled($pdo),
        'session_in_temp' => str_starts_with(strtolower(str_replace('\\', '/', (string)realpath(session_save_path()))),
            strtolower(str_replace('\\', '/', (string)realpath(sys_get_temp_dir()))) . '/')]);
    exit;
}
if ($path === '/Skilledworkers2-backup-20261122/__phase4a/csrf') {
    require_once __DIR__ . '/../includes/auth.php';
    requireLogin();
    $expected = getenv('PHASE4A_BROWSER_TOKEN');
    $given = $_GET['token'] ?? '';
    $user = getCurrentUser();
    if (!is_string($expected) || !is_string($given) || !hash_equals($expected, $given)
        || !$user || $user['name'] !== 'Synthetic Phase4A') { http_response_code(403); exit; }
    header('Content-Type: application/json');
    echo json_encode(['csrf_token' => csrf()]);
    exit;
}
// The browser's notification poll would run unrelated booking maintenance.
if ($path === '/Skilledworkers2-backup-20261122/api/notify.php') {
    $notificationPreview = getenv('PHASE2B_NOTIFICATION_PREVIEW') === '1';
    $liveNotificationAck = getenv('PHASE4A_LIVE_NOTIFICATION_ACK') === '1';
    if ($notificationPreview || $liveNotificationAck) {
        require_once __DIR__ . '/../includes/auth.php';
        require_once __DIR__ . '/../includes/notification_workflows.php';
        requireLogin();
        $pdo = getDB();
        $identity = $pdo->query('SELECT DATABASE(),@@port')->fetch(PDO::FETCH_NUM);
        if ($identity[0] !== 'skilledworker_backupdb_test' || (int)$identity[1] !== 3307) {
            http_response_code(403);
            exit;
        }
        if ($notificationPreview && $_SERVER['REQUEST_METHOD'] === 'GET') {
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
            echo json_encode(notificationFeed($pdo, (int)$_SESSION['user_id'], (string)$_SESSION['user_role']));
            exit;
        }
        if (!$notificationPreview || !$liveNotificationAck || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(403);
            exit;
        }
    } else {
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'notifications' => [], 'unread_count' => 0]);
        exit;
    }
}
if ($path === '/Skilledworkers2-backup-20261122/__phase4a/auth') {
    require_once __DIR__ . '/../includes/auth.php';
    $expected = getenv('PHASE4A_BROWSER_TOKEN');
    $given = $_GET['token'] ?? '';
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if (!is_string($expected) || strlen($expected) < 32 || !is_string($given)
        || !hash_equals($expected, $given) || !$id) { http_response_code(403); exit; }
    $pdo = getDB();
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$pdo->query('SELECT @@port')->fetchColumn() !== 3307) { http_response_code(503); exit; }
    $q = $pdo->prepare("SELECT id,role FROM users WHERE id=? AND name='Synthetic Phase4A' AND is_active=1");
    $q->execute([$id]);
    $user = $q->fetch(PDO::FETCH_ASSOC);
    if (!$user || !in_array($user['role'], ['worker','customer','admin'], true)) { http_response_code(403); exit; }
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    header('Location: /Skilledworkers2-backup-20261122/' . match ($user['role']) {
        'worker' => 'worker/dashboard.php',
        'customer' => 'customer/dashboard.php',
        default => 'admin/bookings.php',
    });
    exit;
}
if (!str_starts_with($path, '/Skilledworkers2-backup-20261122/')) { http_response_code(404); exit; }
$relative = substr($path, strlen('/Skilledworkers2-backup-20261122/'));
if ($relative === '' || preg_match('~(^|/)(?:tests|db|docs|storage|includes|\.git)(/|$)|\.\.~', $relative)) {
    http_response_code(403); exit;
}
$root = realpath(__DIR__ . '/..');
$file = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));
if (!$file || !str_starts_with(strtolower($file), strtolower($root . DIRECTORY_SEPARATOR)) || !is_file($file)) {
    http_response_code(404); exit;
}
if (str_ends_with($file, '.php')) {
    $_SERVER['SCRIPT_NAME'] = '/Skilledworkers2-backup-20261122/' . $relative;
    $_SERVER['PHP_SELF'] = '/Skilledworkers2-backup-20261122/' . $relative;
    require $file;
    exit;
}
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
header('Content-Type: ' . (['css'=>'text/css','js'=>'application/javascript','svg'=>'image/svg+xml','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','woff2'=>'font/woff2'][$ext] ?? 'application/octet-stream'));
readfile($file);
