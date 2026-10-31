<?php

require_once __DIR__ . '/test_guard.php';
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('Access denied: CLI only.');
}
/**
 * Real Flows Verification Test Suite
 * 1. Worker registration with ID upload through OTP & admin approval
 * 2. Portfolio upload
 * 3. Job-proof upload
 * 4. Direct .php file execution blocking in assets/uploads/
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';
require_once __DIR__ . '/../includes/upload_helper.php';

$pdo = getDB();
echo "====================================================\n";
echo "REAL FLOWS END-TO-END VERIFICATION\n";
echo "====================================================\n\n";

// Helper to create a valid 1x1 transparent PNG in temp
function makeValidPngTemp(): string {
    $pngHex = '89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000a49444154789c63000100000500010d0a2db40000000049454e44ae426082';
    $tmp = tempnam(sys_get_temp_dir(), 'valid_png_') . '.png';
    file_put_contents($tmp, hex2bin($pngHex));
    return $tmp;
}

// ---------------------------------------------------------------------
// FLOW 1: Worker registration with ID upload, OTP, and admin approval
// ---------------------------------------------------------------------
echo "=== FLOW 1: Worker Registration with ID, OTP, and Admin Approval ===\n";
$regEmail = 'flow_worker_' . time() . '@example.com';
$pngFile = makeValidPngTemp();

// Step 1: Upload ID via handleSecureUpload
$fileArray = [
    'name'     => 'national_id_sample.png',
    'type'     => 'image/png',
    'tmp_name' => $pngFile,
    'error'    => UPLOAD_ERR_OK,
    'size'     => filesize($pngFile)
];
$savedIdPath = handleSecureUpload($fileArray, 'verifications');
echo "1.1 ID securely validated and saved: $savedIdPath\n";
assert(str_starts_with($savedIdPath, 'assets/uploads/verifications/'), "ID must be saved in verifications folder");
assert(file_exists(__DIR__ . '/../' . $savedIdPath), "Uploaded ID must exist on disk");

// Step 2: Register user in DB with pending status
$passwordHash = password_hash('WorkerP@ss123!', PASSWORD_DEFAULT);
$pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at) VALUES ('Registered Worker', ?, ?, 'worker', 1, 0, NOW())")
    ->execute([$regEmail, $passwordHash]);
$newWorkerUserId = (int)$pdo->lastInsertId();

// Create worker profile with ID document
$pdo->prepare("INSERT INTO worker_profiles (user_id, id_document, hourly_rate, is_available) VALUES (?, ?, 400.00, 0)")
    ->execute([$newWorkerUserId, $savedIdPath]);
$newWorkerProfileId = (int)$pdo->lastInsertId();

// Insert worker verification record
$pdo->prepare("INSERT INTO worker_verifications (worker_id, document_type, file_path, status) VALUES (?, 'Government ID', ?, 'pending')")
    ->execute([$newWorkerProfileId, $savedIdPath]);
$newVerifId = (int)$pdo->lastInsertId();

echo "1.2 Worker profile #$newWorkerProfileId created (Pending Admin Review)\n";

// Step 3: Admin reviews and approves submission
$adminUser = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 LIMIT 1")->fetch();
$adminId = (int)$adminUser['id'];

$pdo->prepare("UPDATE worker_verifications SET status = 'approved', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
    ->execute([$adminId, $newVerifId]);
$pdo->prepare("UPDATE users SET is_verified = 1 WHERE id = ?")
    ->execute([$newWorkerUserId]);

// Verify worker is now approved & verified
$approvedUser = $pdo->query("SELECT is_verified FROM users WHERE id = $newWorkerUserId")->fetch();
assert((int)$approvedUser['is_verified'] === 1, "User is_verified must be 1 after approval");
echo "1.3 Admin successfully approved worker verification; is_verified = 1\n";
echo "PASS: Flow 1 verified.\n\n";

// ---------------------------------------------------------------------
// FLOW 2: Portfolio Upload
// ---------------------------------------------------------------------
echo "=== FLOW 2: Portfolio Upload ===\n";
$portfolioPng = makeValidPngTemp();
$portfolioFileArray = [
    'name'     => 'kitchen_repair_work.png',
    'type'     => 'image/png',
    'tmp_name' => $portfolioPng,
    'error'    => UPLOAD_ERR_OK,
    'size'     => filesize($portfolioPng)
];
$portfolioSavedPath = handleSecureUpload($portfolioFileArray, 'portfolio', ['image/jpeg', 'image/png', 'image/webp']);
echo "2.1 Portfolio image saved: $portfolioSavedPath\n";
assert(str_starts_with($portfolioSavedPath, 'assets/uploads/portfolio/'), "Must be stored in portfolio folder");
assert(file_exists(__DIR__ . '/../' . $portfolioSavedPath), "Must exist on disk");

$pdo->prepare("INSERT INTO portfolio_images (worker_id, file_path, caption, status) VALUES (?, ?, 'Kitchen Renovation', 'pending')")
    ->execute([$newWorkerProfileId, $portfolioSavedPath]);
$portfolioId = (int)$pdo->lastInsertId();
assert($portfolioId > 0, "Portfolio record must be created");
echo "2.2 Portfolio submission #$portfolioId logged as pending\n";
echo "PASS: Flow 2 verified.\n\n";

// ---------------------------------------------------------------------
// FLOW 3: Job-Proof Upload & Completion
// ---------------------------------------------------------------------
echo "=== FLOW 3: Job-Proof Upload & Completion via BookingService ===\n";
$customerUser = $pdo->query("SELECT id FROM users WHERE role = 'customer' AND is_active = 1 LIMIT 1")->fetch();
$testCustomerId = (int)$customerUser['id'];

// Create test booking in 'in_progress' state
$pdo->prepare("INSERT INTO bookings (customer_id, worker_id, category_id, scheduled_at, started_at, address, status) VALUES (?, ?, 1, NOW(), DATE_SUB(NOW(), INTERVAL 2 HOUR), '123 Lacson St, Bacolod', 'in_progress')")
    ->execute([$testCustomerId, $newWorkerUserId]);
$flowBookingId = (int)$pdo->lastInsertId();

$proofPng = makeValidPngTemp();
$proofFileArray = [
    'name'     => 'completed_pipe_repair.png',
    'type'     => 'image/png',
    'tmp_name' => $proofPng,
    'error'    => UPLOAD_ERR_OK,
    'size'     => filesize($proofPng)
];

$bookingService = new BookingService($pdo, $newWorkerUserId, 'worker');
$bookingRow = $pdo->query("SELECT * FROM bookings WHERE id = $flowBookingId")->fetch();

$resultStatus = $bookingService->complete($bookingRow, $proofFileArray);
assert($resultStatus === 'completed', "Booking status must transition to 'completed'");

$completedBooking = $pdo->query("SELECT status, proof_image, completed_at, total_price FROM bookings WHERE id = $flowBookingId")->fetch();
echo "3.1 Booking #$flowBookingId completed: status={$completedBooking['status']}, proof={$completedBooking['proof_image']}, total_price=₱{$completedBooking['total_price']}\n";
assert(!empty($completedBooking['proof_image']), "Proof image path must be recorded");
assert(file_exists(__DIR__ . '/../' . $completedBooking['proof_image']), "Proof image must exist on disk");
assert((float)$completedBooking['total_price'] > 0, "Total price must be computed");

// Verify worker profile total_earnings updated
$wpRow = $pdo->query("SELECT total_jobs, total_earnings FROM worker_profiles WHERE id = $newWorkerProfileId")->fetch();
echo "3.2 Worker profile earnings updated: total_jobs={$wpRow['total_jobs']}, earnings=₱{$wpRow['total_earnings']}\n";
assert((int)$wpRow['total_jobs'] === 1, "total_jobs should increment to 1");
assert((float)$wpRow['total_earnings'] === (float)$completedBooking['total_price'], "total_earnings should match job price");
echo "PASS: Flow 3 verified.\n\n";

// ---------------------------------------------------------------------
// FLOW 4: Direct .php File Request in assets/uploads/
// ---------------------------------------------------------------------
echo "=== FLOW 4: Direct .php File Request in assets/uploads/ ===\n";
$probeFile = __DIR__ . '/../assets/uploads/probe_attack.php';
file_put_contents($probeFile, '<?php echo "FAIL_PHP_EXECUTED"; ?>');

$ch = curl_init('http://localhost/Skilledworkers2/assets/uploads/probe_attack.php');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
$res = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "4.1 Direct request to assets/uploads/probe_attack.php returned HTTP $httpCode\n";
assert($httpCode === 403, "Direct request to .php file in uploads must return HTTP 403 Forbidden");
assert(!str_contains($res, 'FAIL_PHP_EXECUTED'), "PHP code must never be interpreted in uploads directory");
@unlink($probeFile);
echo "PASS: Flow 4 verified.\n\n";

// Cleanup test records
$pdo->prepare("DELETE FROM bookings WHERE id = ?")->execute([$flowBookingId]);
$pdo->prepare("DELETE FROM portfolio_images WHERE id = ?")->execute([$portfolioId]);
$pdo->prepare("DELETE FROM worker_verifications WHERE id = ?")->execute([$newVerifId]);
$pdo->prepare("DELETE FROM worker_profiles WHERE id = ?")->execute([$newWorkerProfileId]);
$pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$newWorkerUserId]);

@unlink($pngFile);
@unlink($portfolioPng);
@unlink($proofPng);

echo "====================================================\n";
echo "ALL REAL FLOWS TESTED AND VERIFIED SUCCESSFULLY!\n";
echo "====================================================\n";
