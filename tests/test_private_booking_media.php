<?php
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';

$pdo = getDB();
$suffix = bin2hex(random_bytes(6));
$customerId = 0;
$workerId = 0;
$otherCustomerId = 0;
$bookingId = 0;
$server = null;
$sessionId = bin2hex(random_bytes(16));
$files = [
    __DIR__ . '/../assets/uploads/proofs/private-test-' . $suffix . '.png',
    __DIR__ . '/../assets/uploads/jobs/private-test-' . $suffix . '.png',
];
$serverLogPath = tempnam(sys_get_temp_dir(), 'fixitpro-media-test-');
$serverLog = fopen($serverLogPath, 'w+');

function mediaTestRequest(string $url, string $sessionId, string $method = 'GET', ?string $body = null): array {
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIE => 'PHPSESSID=' . $sessionId,
        CURLOPT_HTTPHEADER => ['Accept: image/png', 'Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_TIMEOUT => 10,
    ]);
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($response === false) {
        throw new RuntimeException('Media HTTP request failed: ' . $error);
    }
    return ['status' => $status, 'body' => $response];
}

try {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII=', true);
    if ($png === false) {
        throw new RuntimeException('Could not decode synthetic PNG fixture.');
    }
    foreach ($files as $file) {
        if (file_put_contents($file, $png) === false) {
            throw new RuntimeException('Could not write synthetic private-media fixture.');
        }
    }
    foreach (['proofs', 'jobs'] as $directory) {
        $directUrl = 'http://localhost' . BASE_URL . '/assets/uploads/' . $directory . '/private-test-' . $suffix . '.png';
        $curl = curl_init($directUrl);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 10,
        ]);
        $directResponse = curl_exec($curl);
        $directStatus = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $directError = curl_error($curl);
        curl_close($curl);
        if ($directResponse === false || $directStatus !== 403) {
            throw new RuntimeException('Direct ' . $directory . ' URL was not denied (HTTP ' . $directStatus . '): ' . $directError);
        }
    }

    $insertUser = $pdo->prepare("
        INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at)
        VALUES (?, ?, ?, ?, 1, 1, NOW())
    ");
    foreach ([
        ['Private Media Customer', 'customer'],
        ['Private Media Worker', 'worker'],
        ['Other Private Media Customer', 'customer'],
    ] as [$name, $role]) {
        $insertUser->execute([$name, 'private-media-' . $suffix . '-' . $role . '-' . random_int(1, 99999) . '@example.test', password_hash('SyntheticPass123!', PASSWORD_DEFAULT), $role]);
        $id = (int)$pdo->lastInsertId();
        if ($role === 'worker') {
            $workerId = $id;
        } elseif ($customerId === 0) {
            $customerId = $id;
        } else {
            $otherCustomerId = $id;
        }
    }
    $categoryId = (int)$pdo->query('SELECT id FROM categories WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
    $proofPath = 'assets/uploads/proofs/' . basename($files[0]);
    $jobPath = 'assets/uploads/jobs/' . basename($files[1]);
    $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status, proof_image, job_photo)
        VALUES (?, ?, ?, NOW(), 'Synthetic private media address', 'completed', ?, ?)
    ")->execute([$customerId, $workerId, $categoryId, $proofPath, $jobPath]);
    $bookingId = (int)$pdo->lastInsertId();

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $customerId;
    $_SESSION['user_role'] = 'customer';
    session_write_close();

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
    if ($socket === false) {
        throw new RuntimeException('Could not reserve a local media-test server port.');
    }
    $socketName = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int)substr(strrchr((string)$socketName, ':'), 1);
    $root = dirname(__DIR__);
    $server = proc_open(
        [PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . DIRECTORY_SEPARATOR . 'test_http_guard.php', '-S', '127.0.0.1:' . $port, '-t', $root],
        [0 => ['pipe', 'r'], 1 => $serverLog, 2 => $serverLog],
        $pipes,
        $root
    );
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start the media-test HTTP server.');
    }
    fclose($pipes[0]);
    $ready = false;
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $probe = @fsockopen('127.0.0.1', $port, $probeErrno, $probeError, 0.1);
        if ($probe) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        throw new RuntimeException('Media-test HTTP server did not start.');
    }

    $base = 'http://127.0.0.1:' . $port;
    foreach (['proof', 'job'] as $type) {
        $response = mediaTestRequest($base . '/api/serve_document.php?type=' . $type . '&id=' . $bookingId, $sessionId);
        if ($response['status'] !== 200 || $response['body'] !== $png) {
            throw new RuntimeException('Authorized booking participant could not retrieve the ' . $type . ' image.');
        }
    }

    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $otherCustomerId;
    $_SESSION['user_role'] = 'customer';
    session_write_close();
    $denied = mediaTestRequest($base . '/api/serve_document.php?type=proof&id=' . $bookingId, $sessionId);
    if ($denied['status'] !== 403) {
        throw new RuntimeException('Unrelated customer accessed private booking proof.');
    }
    echo "PASS: Direct proof/job URLs return 403; authorized customer retrieves both through serve_document.php; another customer is denied.\n";
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_resource($serverLog)) {
        fclose($serverLog);
    }
    if ($bookingId > 0) {
        $pdo->prepare('DELETE FROM bookings WHERE id=?')->execute([$bookingId]);
    }
    foreach ([$customerId, $workerId, $otherCustomerId] as $userId) {
        if ($userId > 0) {
            $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$userId]);
        }
    }
    foreach ($files as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    if (is_file($serverLogPath)) {
        unlink($serverLogPath);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        session_destroy();
    }
}
