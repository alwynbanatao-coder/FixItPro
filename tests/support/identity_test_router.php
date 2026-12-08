<?php
// FixItPro — Phase 5 Identity Test Router

require_once __DIR__ . '/identity_test_bootstrap.php';

if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(403);
    exit('Forbidden: Localhost test access only.');
}

$rawPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = rawurldecode($rawPath);

// Strip /Skilledworkers2 prefix if present
$prefix = '/Skilledworkers2';
$relPath = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
if ($relPath === '' || $relPath === '/') {
    $relPath = '/index.php';
}

$rootDir = dirname(__DIR__, 2);

// 1. Direct access protection for sensitive paths
if (preg_match('~/(?:tests|storage|db|docs|\.git)(?:/|$)|/includes/config~i', $relPath)) {
    http_response_code(403);
    exit('Forbidden');
}

// 2. Direct static access to private verifications uploads MUST be blocked (must use api/serve_document.php)
if (preg_match('~^/assets/uploads/verifications/~i', $relPath)) {
    http_response_code(403);
    exit('Forbidden: Private verification evidence is access-controlled.');
}

// 3. Test infrastructure endpoints
if (str_starts_with($relPath, '/__identity_test/')) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    if ($relPath === '/__identity_test/readiness') {
        $db = getDB();
        $dbName = $db->query('SELECT DATABASE()')->fetchColumn();
        echo json_encode([
            'status' => 'ok',
            'db' => $dbName,
            'time' => date('Y-m-d H:i:s'),
        ]);
        exit;
    }

    if ($relPath === '/__identity_test/get_otp') {
        $email = trim($_GET['email'] ?? '');
        $mailDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fixitpro_identity_test' . DIRECTORY_SEPARATOR . 'mail';
        $mailFile = $mailDir . DIRECTORY_SEPARATOR . 'mail_' . hash('sha256', $email) . '.json';
        if (file_exists($mailFile)) {
            $data = json_decode(file_get_contents($mailFile), true);
            $otp = null;
            if (preg_match('/<strong>(\d{6})<\/strong>/', $data['html'] ?? '', $m)) {
                $otp = $m[1];
            }
            echo json_encode(['found' => true, 'otp' => $otp, 'email' => $email]);
        } else {
            echo json_encode(['found' => false, 'otp' => null, 'email' => $email]);
        }
        exit;
    }

    if ($relPath === '/__identity_test/verification_status') {
        $email = trim((string)($_GET['email'] ?? ''));
        if (!str_ends_with($email, '@example.test')) {
            http_response_code(400);
            echo json_encode(['error'=>'Synthetic test email required']);
            exit;
        }
        $pdo = getDB();
        $query = $pdo->prepare("SELECT u.is_verified, v.status, v.evidence_kind
            FROM users u LEFT JOIN worker_profiles p ON p.user_id=u.id
            LEFT JOIN worker_verifications v ON v.worker_id=p.id
            WHERE u.email=? ORDER BY v.id");
        $query->execute([$email]);
        echo json_encode(['rows'=>$query->fetchAll(PDO::FETCH_ASSOC)]);
        exit;
    }

    if ($relPath === '/__identity_test/seed_test_users') {
        $pdo = getDB();
        $testPassword = password_hash('FixItProTest2026!', PASSWORD_DEFAULT);

        // Ensure Admin
        $adminStmt = $pdo->prepare("SELECT id FROM users WHERE email = 'phase5_admin@example.test'");
        $adminStmt->execute();
        $adminId = $adminStmt->fetchColumn();
        if (!$adminId) {
            $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Phase 5 Admin', 'phase5_admin@example.test', ?, 'admin', 1, 1, NOW())")
                ->execute([$testPassword]);
            $adminId = (int)$pdo->lastInsertId();
        } else {
            $pdo->prepare("UPDATE users SET password = ?, is_active = 1 WHERE id = ?")
                ->execute([$testPassword, $adminId]);
        }

        // Ensure Worker
        $workerStmt = $pdo->prepare("SELECT id FROM users WHERE email = 'phase5_worker@example.test'");
        $workerStmt->execute();
        $workerUserId = $workerStmt->fetchColumn();
        if (!$workerUserId) {
            $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at, phone) VALUES ('Phase 5 Test Worker', 'phase5_worker@example.test', ?, 'worker', 1, 0, NOW(), '09171234567')")
                ->execute([$testPassword]);
            $workerUserId = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO worker_profiles (user_id, bio, hourly_rate, minimum_billable_hours, is_available) VALUES (?, 'Phase 5 Synthetic Bio', 250.00, 1, 1)")
                ->execute([$workerUserId]);
        } else {
            $pdo->prepare("UPDATE users SET password = ?, is_active = 1 WHERE id = ?")
                ->execute([$testPassword, $workerUserId]);
        }

        // Ensure Customer
        $custStmt = $pdo->prepare("SELECT id FROM users WHERE email = 'phase5_customer@example.test'");
        $custStmt->execute();
        $custId = $custStmt->fetchColumn();
        if (!$custId) {
            $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Phase 5 Customer', 'phase5_customer@example.test', ?, 'customer', 1, 1, NOW())")
                ->execute([$testPassword]);
            $custId = (int)$pdo->lastInsertId();
        } else {
            $pdo->prepare("UPDATE users SET password = ?, is_active = 1 WHERE id = ?")
                ->execute([$testPassword, $custId]);
        }

        echo json_encode([
            'status' => 'seeded',
            'admin' => ['id' => (int)$adminId, 'email' => 'phase5_admin@example.test', 'password' => 'FixItProTest2026!'],
            'worker' => ['id' => (int)$workerUserId, 'email' => 'phase5_worker@example.test', 'password' => 'FixItProTest2026!'],
            'customer' => ['id' => (int)$custId, 'email' => 'phase5_customer@example.test', 'password' => 'FixItProTest2026!']
        ]);
        exit;
    }

    http_response_code(404);
    echo json_encode(['error' => 'Unknown test endpoint']);
    exit;
}

// 4. File dispatch
$targetFile = $rootDir . str_replace('/', DIRECTORY_SEPARATOR, $relPath);

if (is_file($targetFile)) {
    $ext = strtolower(pathinfo($targetFile, PATHINFO_EXTENSION));
    $mimes = [
        'css'  => 'text/css',
        'js'   => 'application/javascript',
        'json' => 'application/json',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'svg'  => 'image/svg+xml',
        'ico'  => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2'=> 'font/woff2',
        'ttf'  => 'font/ttf',
    ];

    if (isset($mimes[$ext])) {
        header('Content-Type: ' . $mimes[$ext]);
        readfile($targetFile);
        exit;
    }

    if ($ext === 'php') {
        chdir(dirname($targetFile));
        require $targetFile;
        exit;
    }
}

// Check if directory has index.php
if (is_dir($targetFile) && is_file($targetFile . DIRECTORY_SEPARATOR . 'index.php')) {
    chdir($targetFile);
    require $targetFile . DIRECTORY_SEPARATOR . 'index.php';
    exit;
}

http_response_code(404);
echo "404 Not Found: " . htmlspecialchars($relPath);

