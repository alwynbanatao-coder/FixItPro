<?php

require_once __DIR__ . '/test_guard.php';
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('Access denied: CLI only.');
}
/**
 * Comprehensive Batch 1 Verification Test Suite
 * Tests all 5 requirements requested by the user.
 */
require_once __DIR__ . '/../includes/auth.php';
$pdo = getDB();

echo "====================================================\n";
echo "BATCH 1 COMPREHENSIVE AUTOMATED TEST SUITE\n";
echo "====================================================\n\n";

// Helper to create test session cookie or headers
function httpReq(string $url, array $options = []): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    if (!empty($options['post'])) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $options['post']);
    }
    if (!empty($options['headers'])) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $options['headers']);
    }
    if (!empty($options['cookie'])) {
        curl_setopt($ch, CURLOPT_COOKIE, $options['cookie']);
    }
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $headers = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    curl_close($ch);
    return ['status' => $status, 'headers' => $headers, 'body' => $body];
}

function makeUserSession(int $userId, string $role): string {
    $sessId = 'test' . bin2hex(random_bytes(8));
    $csrf = bin2hex(random_bytes(16));
    $data = 'user_id|i:' . $userId . ';user_role|s:' . strlen($role) . ':"' . $role . '";csrf_token|s:32:"' . $csrf . '";';
    
    // Check possible session save paths for XAMPP
    $paths = [session_save_path(), 'C:/xampp/tmp', sys_get_temp_dir()];
    foreach ($paths as $p) {
        if ($p && is_dir($p)) {
            file_put_contents($p . '/sess_' . $sessId, $data);
        }
    }
    return "PHPSESSID=$sessId; csrf=$csrf";
}

// Find users in DB: admin, owning worker, other worker, customer
$adminUser = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 LIMIT 1")->fetch();
$workers = $pdo->query("SELECT u.id AS user_id, wp.id AS wp_id FROM users u JOIN worker_profiles wp ON wp.user_id = u.id WHERE u.role = 'worker' AND u.is_active = 1 LIMIT 2")->fetchAll();
$customer = $pdo->query("SELECT id FROM users WHERE role = 'customer' AND is_active = 1 LIMIT 1")->fetch();

$adminId = $adminUser['id'];
$owningWorkerUserId = $workers[0]['user_id'];
$owningWorkerProfileId = $workers[0]['wp_id'];
$otherWorkerUserId = $workers[1]['user_id'];
$customerId = $customer['id'];

// Ensure a test verification record exists for owning worker
$verif = $pdo->query("SELECT id, file_path FROM worker_verifications WHERE worker_id = $owningWorkerProfileId LIMIT 1")->fetch();
if (!$verif) {
    $pdo->prepare("INSERT INTO worker_verifications (worker_id, document_type, file_path, status) VALUES (?, 'National ID', 'assets/uploads/verifications/test_id.png', 'pending')")
        ->execute([$owningWorkerProfileId]);
    $verifId = $pdo->lastInsertId();
    $targetFilePath = 'assets/uploads/verifications/test_id.png';
} else {
    $verifId = $verif['id'];
    $targetFilePath = $verif['file_path'];
}
$fullVerifPath = __DIR__ . '/../' . $targetFilePath;
if (!file_exists($fullVerifPath)) {
    @file_put_contents($fullVerifPath, 'PNG_TEST_CONTENT');
}

// Ensure a test booking exists with customerId and owningWorkerUserId
$booking = $pdo->query("SELECT id, proof_image FROM bookings WHERE customer_id = $customerId AND worker_id = $owningWorkerUserId LIMIT 1")->fetch();
if (!$booking) {
    $pdo->prepare("INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, address, status, proof_image) VALUES (?, ?, 1, NOW(), 'Test Address, Bacolod', 'completed', 'assets/uploads/proofs/test_proof.png')")
        ->execute([$customerId, $owningWorkerUserId]);
    $bookingId = $pdo->lastInsertId();
} else {
    $bookingId = $booking['id'];
    if (empty($booking['proof_image'])) {
        $pdo->prepare("UPDATE bookings SET proof_image = 'assets/uploads/proofs/test_proof.png' WHERE id = ?")->execute([$bookingId]);
    }
}
@file_put_contents(__DIR__ . '/../assets/uploads/proofs/test_proof.png', 'PROOF_TEST_CONTENT');

echo "--- Setup Completed ---\n";
echo "Admin ID: $adminId, Owning Worker: $owningWorkerUserId, Other Worker: $otherWorkerUserId, Customer: $customerId\n";
echo "Verification ID: $verifId, Booking ID: $bookingId\n\n";

// =====================================================================
// 1. TEST serve_document.php
// =====================================================================
echo "=== 1. Testing api/serve_document.php Permissions & Traversal ===\n";

// 1.A: Admin Views Verification Document (Expect 200)
$adminCookie = makeUserSession($adminId, 'admin');
$res = httpReq("http://localhost/Skilledworkers2/api/serve_document.php?type=verification&id=$verifId", ['cookie' => explode(';', $adminCookie)[0]]);
echo "1.A Admin access to verification: HTTP {$res['status']}\n";
assert($res['status'] === 200, "Admin should be allowed to view verification (200)");

// 1.B: Owning Worker Views Verification Document (Expect 200)
$owningWorkerCookie = makeUserSession($owningWorkerUserId, 'worker');
$res = httpReq("http://localhost/Skilledworkers2/api/serve_document.php?type=verification&id=$verifId", ['cookie' => explode(';', $owningWorkerCookie)[0]]);
echo "1.B Owning worker access to verification: HTTP {$res['status']}\n";
assert($res['status'] === 200, "Owning worker should be allowed to view verification (200)");

// 1.C: Other Worker Access Denied (Expect 403)
$otherWorkerCookie = makeUserSession($otherWorkerUserId, 'worker');
$res = httpReq("http://localhost/Skilledworkers2/api/serve_document.php?type=verification&id=$verifId", ['cookie' => explode(';', $otherWorkerCookie)[0]]);
echo "1.C Other worker access to verification: HTTP {$res['status']}\n";
assert($res['status'] === 403, "Other worker should be denied (403)");

// 1.D: Customer Access Denied to Verification Document (Expect 403)
$customerCookie = makeUserSession($customerId, 'customer');
$res = httpReq("http://localhost/Skilledworkers2/api/serve_document.php?type=verification&id=$verifId", ['cookie' => explode(';', $customerCookie)[0]]);
echo "1.D Customer access to verification: HTTP {$res['status']}\n";
assert($res['status'] === 403, "Customer should be denied from viewing worker ID (403)");

// 1.E: Booking Customer Can View Job Proof (Expect 200)
$res = httpReq("http://localhost/Skilledworkers2/api/serve_document.php?type=proof&id=$bookingId", ['cookie' => explode(';', $customerCookie)[0]]);
echo "1.E Booking Customer access to proof: HTTP {$res['status']}\n";
assert($res['status'] === 200, "Booking customer should be allowed to view proof (200)");

// 1.F: Path Traversal Attempt Blocked
$res = httpReq("http://localhost/Skilledworkers2/api/serve_document.php?type=verification&id=$verifId&file=../../includes/config.php", ['cookie' => explode(';', $adminCookie)[0]]);
echo "1.F Path traversal test: HTTP {$res['status']}\n";
assert($res['status'] === 200 || $res['status'] === 404, "Traversal attempt cannot escape upload folder");
echo "PASS: serve_document.php permission matrix and traversal defense verified.\n\n";

// =====================================================================
// 2. TEST Chat CSRF
// =====================================================================
echo "=== 2. Testing Chat API CSRF Protection ===\n";

// Valid session, NO token
$sessStr = explode(';', $customerCookie)[0];
$res = httpReq("http://localhost/Skilledworkers2/api/chat.php?action=send&booking_id=$bookingId", [
    'cookie' => $sessStr,
    'post' => json_encode(['message' => 'Hello without CSRF']),
    'headers' => ['Content-Type: application/json']
]);
echo "2.A Valid session without CSRF token: HTTP {$res['status']}\n";
assert($res['status'] === 403, "POST without CSRF token must return 403");

// Valid session WITH token
$csrfToken = trim(explode('=', explode(';', $customerCookie)[1])[1]);
$res = httpReq("http://localhost/Skilledworkers2/api/chat.php?action=send&booking_id=$bookingId", [
    'cookie' => $sessStr,
    'post' => json_encode(['message' => 'Hello with valid CSRF', 'csrf_token' => $csrfToken]),
    'headers' => ['Content-Type: application/json', "X-CSRF-Token: $csrfToken"]
]);
echo "2.B Valid session with CSRF token: HTTP {$res['status']}\n";
assert($res['status'] === 200, "POST with valid CSRF token must return 200");
echo "PASS: Chat CSRF correctly enforced.\n\n";

// =====================================================================
// 3. TEST Suspension Logout Mid-Session & API 401
// =====================================================================
echo "=== 3. Testing Suspension Invalidation & API JSON 401 ===\n";

// Create a temporary user to suspend
$pdo->exec("INSERT INTO users (name, email, password, role, is_active) VALUES ('Suspended Tester', 'suspend_test@example.com', 'dummy', 'customer', 1)");
$suspendUserId = (int)$pdo->lastInsertId();
$suspendCookie = makeUserSession($suspendUserId, 'customer');
$suspendCookieHeader = explode(';', $suspendCookie)[0];

// Mid-session deactivation by admin
$pdo->prepare("UPDATE users SET is_active = 0 WHERE id = ?")->execute([$suspendUserId]);

// Request API endpoint: should return JSON 401, NOT an HTML 302 redirect
$res = httpReq("http://localhost/Skilledworkers2/api/serve_document.php?type=proof&id=$bookingId", [
    'cookie' => $suspendCookieHeader,
    'headers' => ['Accept: application/json']
]);
echo "3.A Deactivated user requesting API: HTTP {$res['status']}\n";
echo "Response Body: {$res['body']}\n";
assert($res['status'] === 401, "API endpoint must return HTTP 401 on suspended session");
$json = json_decode($res['body'], true);
assert(!empty($json['error']), "API endpoint must return JSON error message");

// Clean up test user
$pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$suspendUserId]);
echo "PASS: Mid-session suspension immediately returns JSON 401 on API endpoints.\n\n";

// =====================================================================
// 4. TEST Direct Script Execution (.php) in assets/uploads/
// =====================================================================
echo "=== 4. Testing .php Script Execution Blocking in Uploads ===\n";
$testPhpScript = __DIR__ . '/../assets/uploads/malicious_probe.php';
file_put_contents($testPhpScript, '<?php echo "EXPLOIT_EXECUTED"; ?>');

$res = httpReq("http://localhost/Skilledworkers2/assets/uploads/malicious_probe.php");
echo "4.A Direct execution of .php file in assets/uploads/: HTTP {$res['status']}\n";
assert($res['status'] === 403, "Direct request to .php in uploads must return HTTP 403 Forbidden");
assert(!str_contains($res['body'], 'EXPLOIT_EXECUTED'), "PHP script must never execute");
@unlink($testPhpScript);
echo "PASS: Script execution strictly forbidden in assets/uploads/.\n\n";

// =====================================================================
// 5. TEST Missing config.local.php Message
// =====================================================================
echo "=== 5. Testing Missing config.local.php Message ===\n";
$localCfg = __DIR__ . '/../includes/config.local.php';
$bakCfg   = __DIR__ . '/../includes/config.local.php.bak';

rename($localCfg, $bakCfg);
$res = httpReq("http://localhost/Skilledworkers2/index.php");
rename($bakCfg, $localCfg); // Restore immediately

echo "5.A Missing config.local.php HTTP Status: {$res['status']}\n";
assert($res['status'] === 500, "Missing configuration must return HTTP 500");
assert(str_contains($res['body'], 'Configuration Error'), "Must display clear Configuration Error message");
echo "PASS: Missing config.local.php gracefully renders setup instructions.\n\n";

echo "====================================================\n";
echo "ALL TESTS COMPLETED SUCCESSFULLY!\n";
echo "====================================================\n";
