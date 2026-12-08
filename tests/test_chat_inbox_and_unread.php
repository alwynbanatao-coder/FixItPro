<?php
declare(strict_types=1);
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/messaging.php';
require_once __DIR__ . '/../includes/notification_workflows.php';

$pdo = getDB();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test') {
    throw new RuntimeException('Expected skilledworker_backupdb_test.');
}
if (!chatReadSchemaReady($pdo, true)) {
    throw new RuntimeException('messages.read_at migration is not applied on test DB.');
}

$assert = static function (bool $cond, string $msg): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
};

$suffix = bin2hex(random_bytes(5));
$sessDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'chat-test-' . $suffix;
mkdir($sessDir, 0700, true);
$logPath = tempnam(sys_get_temp_dir(), 'chat-srv-');
$logFp = fopen($logPath, 'w+');
$server = null;

$custId = $workerId = $outsiderId = $adminId = $bookingId = $otherBookingId = 0;

try {
    $preMsgCount = (int)$pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn();
    $preNotifCount = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();

    $insUser = $pdo->prepare('INSERT INTO users (name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())');
    $pass = password_hash('SyntheticChat123!', PASSWORD_DEFAULT);
    $insUser->execute(['Chat Customer', "cc-$suffix@example.test", $pass, 'customer']); $custId = (int)$pdo->lastInsertId();
    $insUser->execute(['Chat Worker', "cw-$suffix@example.test", $pass, 'worker']); $workerId = (int)$pdo->lastInsertId();
    $insUser->execute(['Chat Outsider', "co-$suffix@example.test", $pass, 'customer']); $outsiderId = (int)$pdo->lastInsertId();
    $insUser->execute(['Chat Admin', "ca-$suffix@example.test", $pass, 'admin']); $adminId = (int)$pdo->lastInsertId();

    $pdo->prepare('INSERT INTO worker_profiles (user_id, service_lat, service_lng) VALUES (?, 10.6765, 122.9509)')->execute([$workerId]);

    $insBk = $pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,status,address) VALUES (?,?,1,DATE_ADD(NOW(), INTERVAL 1 DAY),'accepted','Lacson St, Bacolod')");
    $insBk->execute([$custId, $workerId]); $bookingId = (int)$pdo->lastInsertId();
    $insBk->execute([$outsiderId, $workerId]); $otherBookingId = (int)$pdo->lastInsertId();

    $sock = stream_socket_server('tcp://127.0.0.1:0', $e1, $e2);
    $port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);

    $cmd = [
        PHP_BINARY,
        '-d', 'session.save_path=' . $sessDir,
        '-d', 'auto_prepend_file=' . __DIR__ . DIRECTORY_SEPARATOR . 'test_http_guard.php',
        '-S', "127.0.0.1:$port",
        '-t', dirname(__DIR__),
    ];
    $env = null;
    putenv('FIXITPRO_PHASE3B_TEST=1');
    $server = proc_open($cmd, [0 => ['pipe', 'r'], 1 => $logFp, 2 => $logFp], $pipes, dirname(__DIR__));
    fclose($pipes[0]);
    for ($i = 0; $i < 40; $i++) {
        $probe = @fsockopen('127.0.0.1', $port, $pe, $ps, 0.1);
        if ($probe) { fclose($probe); break; }
        usleep(100000);
    }

    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    session_save_path($sessDir);
    $mkSess = static function (int $uid) use ($pdo): array {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        session_id(bin2hex(random_bytes(16)));
        @session_start();
        $_SESSION = [];
        $u = $pdo->query("SELECT * FROM users WHERE id=$uid")->fetch(PDO::FETCH_ASSOC);
        loginUser($u);
        $sid = session_id();
        $csrf = csrf();
        session_write_close();
        return [$sid, $csrf];
    };

    [$custSid, $custCsrf] = $mkSess($custId);
    [$workerSid, $workerCsrf] = $mkSess($workerId);
    [$outsiderSid, $outsiderCsrf] = $mkSess($outsiderId);
    [$adminSid, $adminCsrf] = $mkSess($adminId);

    $http = static function (string $path, string $sid, string $method = 'GET', ?string $jsonBody = null, ?string $csrfHeader = null) use ($port): array {
        $ch = curl_init("http://127.0.0.1:$port$path");
        $hdrs = [];
        if ($jsonBody !== null) $hdrs[] = 'Content-Type: application/json';
        if ($csrfHeader !== null) $hdrs[] = 'X-CSRF-Token: ' . $csrfHeader;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_COOKIE => session_name() . '=' . $sid,
            CURLOPT_HTTPHEADER => $hdrs,
        ]);
        if ($jsonBody !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
        $raw = curl_exec($ch);
        if (!is_string($raw)) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("HTTP call failed for $path: $err");
        }
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hdrLen = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        return [$code, substr($raw, 0, $hdrLen), substr($raw, $hdrLen)];
    };

    // 1. Customer -> Worker send + idempotency
    $req1 = bin2hex(random_bytes(16));
    [$c1, , $b1] = $http("/api/chat.php?action=send&booking_id=$bookingId", $custSid, 'POST', json_encode(['message' => 'Hello worker', 'request_id' => $req1]), $custCsrf);
    $d1 = json_decode($b1, true);
    $assert($c1 === 200 && !empty($d1['success']) && $d1['message']['message'] === 'Hello worker', 'Customer sends message to worker');

    [$c1dup, , $b1dup] = $http("/api/chat.php?action=send&booking_id=$bookingId", $custSid, 'POST', json_encode(['message' => 'Hello worker', 'request_id' => $req1]), $custCsrf);
    $d1dup = json_decode($b1dup, true);
    $assert($c1dup === 200 && $d1dup['message']['id'] === $d1['message']['id'], 'Duplicate request_id with same payload is idempotent');

    [$c1diff, , ] = $http("/api/chat.php?action=send&booking_id=$bookingId", $custSid, 'POST', json_encode(['message' => 'Different text', 'request_id' => $req1]), $custCsrf);
    $assert($c1diff === 409, 'Duplicate request_id with changed payload rejected with 409');

    // 2. Notification & unread count before fetch/read
    $assert(getUnreadChatMessageCount($pdo, $workerId) === 1, 'Worker has 1 unread chat message');
    $assert(getUnreadChatMessageCount($pdo, $custId) === 0, 'Customer has 0 unread chat messages');

    // Dismissing notifications in the bell must NOT clear chat unread state
    acknowledgeNotifications($pdo, $workerId, []);
    $assert(getUnreadChatMessageCount($pdo, $workerId) === 1, 'Dismissing notification bell does not clear chat unread state');

    // 3. Repeated GET fetch must NOT mark messages read
    [$cf, , $bf] = $http("/api/chat.php?action=fetch&booking_id=$bookingId&last_id=0", $workerSid, 'GET');
    $df = json_decode($bf, true);
    $assert($cf === 200 && count($df['messages']) === 1, 'Worker fetches message via GET');
    $assert(getUnreadChatMessageCount($pdo, $workerId) === 1, 'GET fetch/polling does NOT mark message as read');

    // 4. Inbox & navigation checks
    [$ciW, , $biW] = $http('/chat.php', $workerSid, 'GET');
    $assert($ciW === 200 && str_contains($biW, 'Chat Customer') && str_contains($biW, 'data-chat-unread-badge'), 'Worker /chat.php inbox renders conversation and sidebar unread badge');
    $assert(str_contains($biW, 'mobile-bottom-badge'), 'Worker mobile bottom nav renders Chat unread badge');

    [$ciC, , $biC] = $http('/chat.php', $custSid, 'GET');
    $assert($ciC === 200 && str_contains($biC, 'Chat Worker') && !str_contains($biC, 'Chat Outsider'), 'Customer /chat.php inbox shows only own conversations');

    // 5. Access denial checks (outsider + admin)
    [$co1, , ] = $http("/api/chat.php?action=fetch&booking_id=$bookingId&last_id=0", $outsiderSid, 'GET');
    $assert($co1 === 403, 'Outsider cannot fetch private booking chat (403)');
    [$co2, , ] = $http("/api/chat.php?action=mark_read&booking_id=$bookingId", $outsiderSid, 'POST', json_encode(['last_id' => $d1['message']['id']]), $outsiderCsrf);
    $assert($co2 === 403, 'Outsider cannot mark_read on another booking (403)');
    [$ca1, , ] = $http("/chat.php?booking_id=$bookingId", $adminSid, 'GET');
    $assert($ca1 === 302, 'Admin is denied direct access to private booking chat (302)');
    [$ca2, , ] = $http("/api/chat.php?action=fetch&booking_id=$bookingId&last_id=0", $adminSid, 'GET');
    $assert($ca2 === 403, 'Admin cannot fetch private booking messages via API (403)');

    // 6. mark_read CSRF + success
    [$cmBad, , ] = $http("/api/chat.php?action=mark_read&booking_id=$bookingId", $workerSid, 'POST', json_encode(['last_id' => $d1['message']['id']]), 'bad-csrf');
    $assert($cmBad === 403, 'mark_read rejects invalid CSRF token (403)');

    [$cmOk, , $bmOk] = $http("/api/chat.php?action=mark_read&booking_id=$bookingId", $workerSid, 'POST', json_encode(['last_id' => $d1['message']['id']]), $workerCsrf);
    $dmOk = json_decode($bmOk, true);
    $assert($cmOk === 200 && !empty($dmOk['success']) && (int)$dmOk['marked'] === 1 && (int)$dmOk['unread_total'] === 0, 'Worker mark_read updates read_at and returns unread_total=0');

    // 7. Worker -> Customer reply + unread + mark_read
    $req2 = bin2hex(random_bytes(16));
    [$c2, , $b2] = $http("/api/chat.php?action=send&booking_id=$bookingId", $workerSid, 'POST', json_encode(['message' => 'On my way', 'request_id' => $req2]), $workerCsrf);
    $d2 = json_decode($b2, true);
    $assert($c2 === 200 && $d2['message']['message'] === 'On my way', 'Worker replies to customer');
    $assert(getUnreadChatMessageCount($pdo, $custId) === 1, 'Customer now has 1 unread message');

    [$cmCust, , $bmCust] = $http("/api/chat.php?action=mark_read&booking_id=$bookingId", $custSid, 'POST', json_encode(['last_id' => $d2['message']['id']]), $custCsrf);
    $dmCust = json_decode($bmCust, true);
    $assert($cmCust === 200 && (int)$dmCust['unread_total'] === 0, 'Customer mark_read clears unread count');

    echo "ALL CHAT INBOX & UNREAD TESTS PASSED\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    @fclose($logFp); @unlink($logPath);
    foreach (glob($sessDir . '/*') ?: [] as $sf) @unlink($sf);
    @rmdir($sessDir);
    if ($bookingId) {
        $pdo->prepare('DELETE FROM messages WHERE booking_id=?')->execute([$bookingId]);
        $pdo->prepare('DELETE FROM bookings WHERE id=?')->execute([$bookingId]);
    }
    if ($otherBookingId) {
        $pdo->prepare('DELETE FROM messages WHERE booking_id=?')->execute([$otherBookingId]);
        $pdo->prepare('DELETE FROM bookings WHERE id=?')->execute([$otherBookingId]);
    }
    foreach ([$custId, $workerId, $outsiderId, $adminId] as $uid) {
        if ($uid) {
            $pdo->prepare('DELETE FROM notifications WHERE user_id=?')->execute([$uid]);
            $pdo->prepare('DELETE FROM worker_profiles WHERE user_id=?')->execute([$uid]);
            $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$uid]);
        }
    }
    $postMsgCount = (int)$pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn();
    $postNotifCount = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    if ($postMsgCount !== $preMsgCount || $postNotifCount !== $preNotifCount) {
        fwrite(STDERR, "Cleanup mismatch: messages $preMsgCount->$postMsgCount notifications $preNotifCount->$postNotifCount\n");
        exit(1);
    }
    echo "PASS: Isolated test data cleaned up (messages=$postMsgCount, notifications=$postNotifCount)\n";
}
