<?php
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';

$pdo = getDB();
$suffix = bin2hex(random_bytes(6));
$adminId = 0;
$customerId = 0;
$requestIds = [];
$server = null;
$sessionId = bin2hex(random_bytes(16));
$sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fixitpro-isolation35-' . bin2hex(random_bytes(8));
$sessionDirCreated = false;
$serverLogPath = tempnam(sys_get_temp_dir(), 'fixitpro-deletion-admin-');
$serverLog = fopen($serverLogPath, 'w+');

function deletionAdminRequest(string $url, string $sessionId, string $method, ?string $body = null): array {
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIE => (defined('SESSION_NAME') ? SESSION_NAME : 'FIXITPRO_BACKUP_SESSID') . '=' . $sessionId,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_TIMEOUT => 10,
    ]);
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($response === false) {
        throw new RuntimeException('Account request admin HTTP call failed: ' . $error);
    }
    return ['status' => $status, 'body' => $response];
}

try {
    $insertUser = $pdo->prepare("
        INSERT INTO users (name, email, password, role, is_active, is_verified)
        VALUES (?, ?, ?, ?, 1, 1)
    ");
    $insertUser->execute(['Deletion Review Admin', "deletion-review-admin-$suffix@example.test", password_hash('SyntheticPass123!', PASSWORD_DEFAULT), 'admin']);
    $adminId = (int)$pdo->lastInsertId();
    $insertUser->execute(['Deletion Review Customer', "deletion-review-customer-$suffix@example.test", password_hash('SyntheticPass123!', PASSWORD_DEFAULT), 'customer']);
    $customerId = (int)$pdo->lastInsertId();
    $requestInsert = $pdo->prepare("INSERT INTO account_deletion_requests (user_id,status) VALUES (?, 'pending')");
    $requestInsert->execute([$customerId]);
    $requestIds[] = (int)$pdo->lastInsertId();
    $requestInsert->execute([$customerId]);
    $requestIds[] = (int)$pdo->lastInsertId();

    if (!mkdir($sessionDir, 0700)) {
        throw new RuntimeException('Could not create isolated account-admin session directory.');
    }
    $sessionDirCreated = true;
    putenv('FIXITPRO_TEST_SESSION_DIR=' . $sessionDir);
    session_name(defined('SESSION_NAME') ? SESSION_NAME : 'FIXITPRO_BACKUP_SESSID');
    session_save_path($sessionDir);
    session_id($sessionId);
    session_start();
    $_SESSION['user_id'] = $adminId;
    $_SESSION['user_role'] = 'admin';
    $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
    $csrf = $_SESSION['csrf_token'];
    session_write_close();

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
    if ($socket === false) {
        throw new RuntimeException('Could not reserve account-admin test port.');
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
        throw new RuntimeException('Could not start account-admin test server.');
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
        throw new RuntimeException('Account-admin test server did not start.');
    }

    $base = 'http://127.0.0.1:' . $port . '/admin/account_deletion_requests.php';
    $page = deletionAdminRequest($base . '?status=pending', $sessionId, 'GET');
    if ($page['status'] !== 200 || !str_contains($page['body'], 'Account Deletion Requests')) {
        throw new RuntimeException('Administrator request page did not render.');
    }

    $handledNote = 'Synthetic anonymization completed; booking history retained.';
    $handled = deletionAdminRequest($base, $sessionId, 'POST', http_build_query([
        'csrf_token' => $csrf,
        'request_id' => $requestIds[0],
        'status' => 'handled',
        'resolution_note' => $handledNote,
    ]));
    $declinedNote = 'Synthetic request declined after review.';
    $declined = deletionAdminRequest($base, $sessionId, 'POST', http_build_query([
        'csrf_token' => $csrf,
        'request_id' => $requestIds[1],
        'status' => 'declined',
        'resolution_note' => $declinedNote,
    ]));
    if ($handled['status'] !== 302 || $declined['status'] !== 302) {
        throw new RuntimeException('Administrator could not resolve both request outcomes.');
    }
    $stateStmt = $pdo->prepare('SELECT status,resolution_note,resolved_by FROM account_deletion_requests WHERE id=?');
    $auditStmt = $pdo->prepare("
        SELECT COUNT(*) FROM admin_audit_log
        WHERE admin_id=? AND action=? AND target_type='account_deletion_request' AND target_id=?
    ");
    foreach ([[$requestIds[0], 'handled', $handledNote], [$requestIds[1], 'declined', $declinedNote]] as [$id, $expectedStatus, $expectedNote]) {
        $stateStmt->execute([$id]);
        $state = $stateStmt->fetch(PDO::FETCH_ASSOC);
        if (!$state || $state['status'] !== $expectedStatus || $state['resolution_note'] !== $expectedNote || (int)$state['resolved_by'] !== $adminId) {
            throw new RuntimeException('Request outcome, note, or resolver was not persisted correctly.');
        }
        $auditStmt->execute([$adminId, 'account_deletion.' . $expectedStatus, $id]);
        if ((int)$auditStmt->fetchColumn() !== 1) {
            throw new RuntimeException('Administrator outcome was not recorded in the audit log.');
        }
    }
    $accountState = $pdo->prepare('SELECT COUNT(*) FROM users WHERE id=?');
    $accountState->execute([$customerId]);
    if ((int)$accountState->fetchColumn() !== 1) {
        throw new RuntimeException('Resolving account requests deleted the account unexpectedly.');
    }
    echo "PASS: Admin can mark requests handled or declined with notes; each transition is audited and does not delete the account.\n";
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_resource($serverLog)) {
        fclose($serverLog);
    }
    if ($requestIds) {
        $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
        $pdo->prepare("DELETE FROM admin_audit_log WHERE target_type='account_deletion_request' AND target_id IN ($placeholders)")->execute($requestIds);
        $pdo->prepare("DELETE FROM account_deletion_requests WHERE id IN ($placeholders)")->execute($requestIds);
    }
    if ($adminId > 0) {
        $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$adminId]);
    }
    if ($customerId > 0) {
        $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$customerId]);
    }
    if (is_file($serverLogPath)) {
        unlink($serverLogPath);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        session_destroy();
    }
    if ($sessionDirCreated) {
        $sessionFile = $sessionDir . DIRECTORY_SEPARATOR . 'sess_' . $sessionId;
        if (is_file($sessionFile)) {
            unlink($sessionFile);
        }
        if (is_dir($sessionDir)) {
            rmdir($sessionDir);
        }
    }
    putenv('FIXITPRO_TEST_SESSION_DIR');
}
