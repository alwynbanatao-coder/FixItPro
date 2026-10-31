<?php
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';

$pdo = getDB();
echo "==> Running Worker Dispatch Automated Backend Test on " . $pdo->query('SELECT DATABASE()')->fetchColumn() . "\n";

$suffix = bin2hex(random_bytes(6));
$workerId = 0;
$customerId = 0;
$workerProfileId = 0;
$categoryId = 0;
$booking1Id = 0;
$booking2Id = 0;

function runEndpoint(string $endpoint, array $sessionData, array $postData = [], string $method = 'GET'): array {
    $guardPath = addslashes(__DIR__ . '/test_guard.php');
    $epPath = addslashes(dirname(__DIR__)) . $endpoint;
    $sessExport = var_export($sessionData, true);
    $postExport = var_export($postData, true);

    $code = <<<PHP
<?php
putenv("DB_NAME=skilledworkers_test");
require_once "{$guardPath}";
session_start();
\$_SESSION = {$sessExport};
\$_SERVER["REQUEST_METHOD"] = "{$method}";
\$_SERVER["REQUEST_URI"] = "{$endpoint}";
\$_POST = {$postExport};
ob_start();
require "{$epPath}";
\$raw = ob_get_clean();
echo \$raw;
PHP;

    $tmp = tempnam(sys_get_temp_dir(), 'disp_test_') . '.php';
    try {
        file_put_contents($tmp, $code);
        $cmd = 'C:\\xampp\\php\\php.exe "' . $tmp . '"';
        exec($cmd, $outputLines, $ret);
    } finally {
        @unlink($tmp);
    }
    $out = implode("\n", $outputLines);
    $json = json_decode($out, true);
    if (!$json) {
        throw new RuntimeException("Subprocess failed or output was not JSON (exit {$ret}): " . $out);
    }
    return $json;
}

try {
    // 1. Create category if none exists
    $catRow = $pdo->query("SELECT id FROM categories WHERE is_active = 1 LIMIT 1")->fetch();
    if ($catRow) {
        $categoryId = (int)$catRow['id'];
    } else {
        $pdo->prepare("INSERT INTO categories (name, icon, is_active) VALUES ('Plumbing', 'wrench', 1)")->execute();
        $categoryId = (int)$pdo->lastInsertId();
    }

    // 2. Create synthetic verified customer
    $userInsert = $pdo->prepare("
        INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at)
        VALUES (?, ?, ?, ?, 1, 1, NOW())
    ");
    $customerEmail = 'dispatch-cust-' . $suffix . '@example.test';
    $userInsert->execute(['Dispatch Test Customer', $customerEmail, password_hash('Pass123!', PASSWORD_DEFAULT), 'customer']);
    $customerId = (int)$pdo->lastInsertId();

    // 3. Create synthetic verified worker
    $workerEmail = 'dispatch-worker-' . $suffix . '@example.test';
    $userInsert->execute(['Dispatch Test Worker', $workerEmail, password_hash('Pass123!', PASSWORD_DEFAULT), 'worker']);
    $workerId = (int)$pdo->lastInsertId();

    // 4. Create worker profile
    $pdo->prepare("
        INSERT INTO worker_profiles (user_id, hourly_rate, is_available, service_lat, service_lng)
        VALUES (?, 450.00, 1, 10.67650000, 122.95090000)
    ")->execute([$workerId]);
    $workerProfileId = (int)$pdo->lastInsertId();

    // Link worker to category
    $pdo->prepare("INSERT IGNORE INTO worker_services (worker_id, category_id) VALUES (?, ?)")->execute([$workerProfileId, $categoryId]);

    // Add working schedule for all days of week (0=Sunday to 6=Saturday)
    for ($d = 0; $d <= 6; $d++) {
        $pdo->prepare("INSERT INTO worker_schedule (worker_id, weekday, is_working, start_time, end_time) VALUES (?, ?, 1, '08:00:00', '19:00:00')")
            ->execute([$workerProfileId, $d]);
    }

    echo "Created synthetic entities: Worker #{$workerId}, Customer #{$customerId}, Category #{$categoryId}\n";

    $csrfToken = bin2hex(random_bytes(32));
    $workerSession = [
        'user_id'    => $workerId,
        'user_role'  => ROLE_WORKER,
        'csrf_token' => $csrfToken
    ];

    // Test 1: Worker dispatch with no pending booking
    echo "\n--- Test 1: Worker dispatch polling with 0 pending bookings ---\n";
    $data1 = runEndpoint('/api/worker_dispatch.php', $workerSession, [], 'GET');
    assert($data1['success'] === true, 'Success should be true');
    assert($data1['has_pending'] === false, 'has_pending should be false');
    echo "PASS: Returned has_pending = false as expected.\n";

    // Test 2: Insert fresh pending booking (15 seconds old)
    echo "\n--- Test 2: Worker dispatch polling with fresh pending booking ---\n";
    $stmt = $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, lat, lng, total_price, status, notes, created_at)
        VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 2 HOUR), 'Magsaysay Ave, Barangay Singcang, Bacolod City', 10.66500000, 122.94500000, 450.00, 'pending', 'Water pipe leak in kitchen', DATE_SUB(NOW(), INTERVAL 15 SECOND))
    ");
    $stmt->execute([$customerId, $workerId, $categoryId]);
    $booking1Id = (int)$pdo->lastInsertId();

    $data2 = runEndpoint('/api/worker_dispatch.php', $workerSession, [], 'GET');
    assert($data2['success'] === true, 'Success should be true');
    assert($data2['has_pending'] === true, 'has_pending should be true');
    assert($data2['booking']['id'] === $booking1Id, 'Booking ID should match');
    assert($data2['booking']['remaining_seconds'] >= 270 && $data2['booking']['remaining_seconds'] <= 295, 'Remaining seconds should be around 285s');
    assert($data2['booking']['estimated_fee'] == 450.0, 'Fee should match 450.00');
    assert(str_contains($data2['booking']['address'], 'Singcang'), 'Address should match');
    echo "PASS: Returned pending booking #{$booking1Id} with remaining_seconds = {$data2['booking']['remaining_seconds']}s.\n";

    // Test 3: Insert expired pending booking (6 minutes old)
    echo "\n--- Test 3: Worker dispatch polling with expired pending booking (360s old) ---\n";
    $pdo->prepare("UPDATE bookings SET created_at = DATE_SUB(NOW(), INTERVAL 360 SECOND) WHERE id = ?")->execute([$booking1Id]);

    $data3 = runEndpoint('/api/worker_dispatch.php', $workerSession, [], 'GET');
    assert($data3['has_pending'] === false, 'Expired booking should return has_pending = false');
    echo "PASS: 5-minute window expired booking was correctly ignored by dispatch.\n";

    // Test 4: Job Action - Reject
    echo "\n--- Test 4: Job Action Reject ---\n";
    $pdo->prepare("UPDATE bookings SET created_at = NOW(), status = 'pending' WHERE id = ?")->execute([$booking1Id]);

    $rejectPost = [
        'action'     => 'reject',
        'booking_id' => $booking1Id,
        'csrf_token' => $csrfToken,
        'reason'     => 'Currently finishing another job'
    ];

    $data4 = runEndpoint('/api/job_action.php', $workerSession, $rejectPost, 'POST');
    assert($data4['success'] === true, 'Reject success should be true');
    assert($data4['action'] === 'reject', 'Action should be reject');
    assert($data4['status'] === 'rejected', 'Status returned should be rejected');

    $checkStatus = $pdo->prepare("SELECT status FROM bookings WHERE id = ?");
    $checkStatus->execute([$booking1Id]);
    $dbStatus = $checkStatus->fetchColumn();
    assert($dbStatus === 'declined', "DB status should be declined (was: {$dbStatus})");
    echo "PASS: Job #{$booking1Id} successfully declined in DB and rejected status returned to API.\n";

    // Test 5: Job Action - Accept
    echo "\n--- Test 5: Job Action Accept ---\n";
    $stmt = $pdo->prepare("
        INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, lat, lng, total_price, status, notes, created_at)
        VALUES (?, ?, ?, DATE_ADD(CURDATE(), INTERVAL 1 DAY) + INTERVAL 8 HOUR, 'Lacson Street, Barangay Mandalagan, Bacolod City', 10.68500000, 122.96000000, 500.00, 'pending', 'Circuit breaker trip', NOW())
    ");
    $stmt->execute([$customerId, $workerId, $categoryId]);
    $booking2Id = (int)$pdo->lastInsertId();

    $acceptPost = [
        'action'     => 'accept',
        'booking_id' => $booking2Id,
        'csrf_token' => $csrfToken
    ];

    $data5 = runEndpoint('/api/job_action.php', $workerSession, $acceptPost, 'POST');
    if (empty($data5['success'])) {
        echo "Accept error details: " . json_encode($data5) . "\n";
    }
    assert($data5['success'] === true, 'Accept success should be true');
    assert($data5['action'] === 'accept', 'Action should be accept');
    assert($data5['status'] === 'accepted', 'Status should be accepted');
    assert(str_contains($data5['directions_url'], 'google.com/maps/dir'), 'Directions URL should be Google Maps intent');

    $checkStatus->execute([$booking2Id]);
    $dbStatus2 = $checkStatus->fetchColumn();
    assert($dbStatus2 === 'accepted', "DB status should be accepted (was: {$dbStatus2})");
    echo "PASS: Job #{$booking2Id} accepted! Directions URL: {$data5['directions_url']}\n";

    echo "\n==> ALL BACKEND TESTS PASSED CLEANLY!\n";
} finally {
    // Cleanup synthetic records
    if ($booking1Id > 0 || $booking2Id > 0) {
        $pdo->prepare("DELETE FROM bookings WHERE id IN (?, ?)")->execute([$booking1Id, $booking2Id]);
    }
    if ($workerProfileId > 0) {
        $pdo->prepare("DELETE FROM worker_schedule WHERE worker_id = ?")->execute([$workerProfileId]);
        $pdo->prepare("DELETE FROM worker_services WHERE worker_id = ?")->execute([$workerProfileId]);
        $pdo->prepare("DELETE FROM worker_profiles WHERE id = ?")->execute([$workerProfileId]);
    }
    if ($workerId > 0) {
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$workerId]);
    }
    if ($customerId > 0) {
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$customerId]);
    }
    echo "Cleaned up synthetic test fixtures.\n";
}
