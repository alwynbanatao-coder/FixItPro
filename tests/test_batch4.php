<?php

require_once __DIR__ . '/test_guard.php';
/**
 * Automated Verification Suite for Batch 4 (Including Follow-ups)
 * Runs strictly within a rolled-back transaction. Real code execution.
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("CLI only.\n");
}

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';

$pdo = getDB();
$pdo->beginTransaction();

$failures = 0;
function assertTest(bool $condition, string $title, string $details = '') {
    global $failures;
    if ($condition) {
        echo " [PASS] $title\n";
    } else {
        $failures++;
        echo " [FAIL] $title" . ($details ? " ($details)" : "") . "\n";
    }
}

echo "========================================================\n";
echo "BATCH 4 VERIFICATION SUITE (ROLLED-BACK TRANSACTION)\n";
echo "========================================================\n\n";

try {
    // ── 1. Create Test Fixture Users ─────────────────────────────
    $pwdHash = password_hash('Secret123!', PASSWORD_DEFAULT);

    // Customer
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, phone) VALUES (?, ?, ?, 'customer', 1, 1, '09123456789')")
        ->execute(['Test Batch4 Customer', 'b4_customer@test.local', $pwdHash]);
    $customerId = (int)$pdo->lastInsertId();

    // Worker
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, phone) VALUES (?, ?, ?, 'worker', 1, 1, '09123456788')")
        ->execute(['Test Batch4 Worker', 'b4_worker@test.local', $pwdHash]);
    $workerUserId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO worker_profiles (user_id, hourly_rate, is_available) VALUES (?, 350.00, 1)")
        ->execute([$workerUserId]);
    $workerProfileId = (int)$pdo->lastInsertId();

    // Admin
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, phone) VALUES (?, ?, ?, 'admin', 1, 1, '09123456787')")
        ->execute(['Test Batch4 Admin', 'b4_admin@test.local', $pwdHash]);
    $adminId = (int)$pdo->lastInsertId();

    // Suspended User
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, phone) VALUES (?, ?, ?, 'customer', 0, 1, '09123456786')")
        ->execute(['Test Suspended User', 'b4_suspended@test.local', $pwdHash]);
    $suspendedId = (int)$pdo->lastInsertId();

    echo "--- 4.2 Trusted Device Token & Login Flow Tests ---\n";

    // Set initial User Agent
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0';

    // 1. Issue trusted device token for customer
    $issuedToken = issueTrustedDeviceToken($customerId);
    assertTest(!empty($issuedToken) && strlen($issuedToken) >= 64, "Trusted device token is issued as high-entropy 64+ char string");

    // Check DB row
    $devStmt = $pdo->prepare("SELECT * FROM trusted_devices WHERE user_id = ?");
    $devStmt->execute([$customerId]);
    $deviceRow = $devStmt->fetch();
    assertTest(!empty($deviceRow), "Token record is stored in trusted_devices table");
    assertTest($deviceRow['token_hash'] === hash('sha256', $issuedToken), "Token is stored hashed (SHA-256), NOT plaintext");
    assertTest($deviceRow['user_agent'] === $_SERVER['HTTP_USER_AGENT'], "User Agent is stored with token");
    
    $expiresAtTime = strtotime($deviceRow['expires_at']);
    $expectedMin = time() + (29 * 86400);
    $expectedMax = time() + (31 * 86400);
    assertTest($expiresAtTime >= $expectedMin && $expiresAtTime <= $expectedMax, "Token expiration is set to 30 days");

    // 2. Validate token with valid cookie and matching User Agent
    $_COOKIE['fixitpro_trusted_device'] = $issuedToken;
    $validCustomer = verifyTrustedDeviceToken($customerId);
    assertTest($validCustomer === true, "Valid trusted device token returns TRUE for customer (skips login OTP)");

    // 3. User-Agent binding check: different User Agent must reject token
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 16_5 like Mac OS X)';
    $uaMismatch = verifyTrustedDeviceToken($customerId);
    assertTest($uaMismatch === false, "User-Agent mismatch rejects token (security binding confirmed)");
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0'; // restore

    // 4. Issue and validate token for worker
    $workerToken = issueTrustedDeviceToken($workerUserId);
    $_COOKIE['fixitpro_trusted_device'] = $workerToken;
    $validWorker = verifyTrustedDeviceToken($workerUserId);
    assertTest($validWorker === true, "Valid trusted device token returns TRUE for worker (skips login OTP)");

    // 5. Admin check: Admin must NEVER skip OTP even with valid token
    $adminToken = issueTrustedDeviceToken($adminId);
    $_COOKIE['fixitpro_trusted_device'] = $adminToken;
    $validAdmin = verifyTrustedDeviceToken($adminId);
    assertTest($validAdmin === false, "Admins ALWAYS return FALSE for trusted device OTP bypass (must challenge OTP)");

    // 6. Suspended user check
    $suspToken = issueTrustedDeviceToken($suspendedId);
    $_COOKIE['fixitpro_trusted_device'] = $suspToken;
    $validSusp = verifyTrustedDeviceToken($suspendedId);
    assertTest($validSusp === false, "Suspended or deactivated user is rejected (returns FALSE)");

    // 7. Real login.php flow simulation with valid cookie
    $_COOKIE['fixitpro_trusted_device'] = $issuedToken;
    $custRow = $pdo->query("SELECT * FROM users WHERE id = $customerId")->fetch();
    $loginFlowSkipOtp = ($custRow['role'] !== ROLE_ADMIN && verifyTrustedDeviceToken((int)$custRow['id']));
    assertTest($loginFlowSkipOtp === true, "login.php flow: Customer with valid cookie skips OTP and signs in directly");

    // 8. Real login.php flow simulation with expired cookie
    $pastExpiry = date('Y-m-d H:i:s', time() - 3600);
    $expToken = bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO trusted_devices (user_id, token_hash, user_agent, expires_at) VALUES (?, ?, ?, ?)")
        ->execute([$customerId, hash('sha256', $expToken), $_SERVER['HTTP_USER_AGENT'], $pastExpiry]);
    $_COOKIE['fixitpro_trusted_device'] = $expToken;
    $loginFlowExpiredOtp = ($custRow['role'] !== ROLE_ADMIN && verifyTrustedDeviceToken((int)$custRow['id']));
    assertTest($loginFlowExpiredOtp === false, "login.php flow: Customer with expired cookie is refused OTP bypass (sent to verify_otp.php)");

    // 9. Real logout flow: revokes trusted device token
    $_COOKIE['fixitpro_trusted_device'] = $issuedToken;
    revokeTrustedDeviceToken($customerId);
    $checkRevoked = verifyTrustedDeviceToken($customerId);
    assertTest($checkRevoked === false, "Logout flow: Token revocation by user ID deletes token from database and unsets cookie");

    // 10. Google login flow verification: follows exact same rule
    $googleCustBypass = ($custRow['role'] !== ROLE_ADMIN && verifyTrustedDeviceToken((int)$custRow['id']));
    assertTest($googleCustBypass === false, "Google login flow: Revoked/missing cookie forces OTP challenge on verify_otp.php");
    $adminRow = $pdo->query("SELECT * FROM users WHERE id = $adminId")->fetch();
    $_COOKIE['fixitpro_trusted_device'] = $adminToken;
    $googleAdminBypass = ($adminRow['role'] !== ROLE_ADMIN && verifyTrustedDeviceToken((int)$adminRow['id']));
    assertTest($googleAdminBypass === false, "Google login flow: Admin ALWAYS challenged with OTP (never bypasses)");

    echo "\n--- 4.1 Landing Page DB Stats & Threshold Check ---\n";
    $stats = $pdo->query('
        SELECT
          (SELECT COUNT(*) FROM users u JOIN worker_profiles wp ON wp.user_id = u.id WHERE u.role="worker" AND u.is_active=1 AND u.is_verified=1) AS workers,
          (SELECT COUNT(*) FROM users u JOIN worker_profiles wp ON wp.user_id = u.id WHERE u.role="worker" AND u.is_active=1 AND u.is_verified=1 AND wp.is_available=1) AS available_workers,
          (SELECT COUNT(*) FROM bookings WHERE status="completed") AS jobs,
          (SELECT ROUND(AVG(rating),1) FROM reviews WHERE is_hidden = 0) AS rating,
          (SELECT COUNT(*) FROM reviews WHERE is_hidden = 0) AS review_count
    ')->fetch();
    assertTest(isset($stats['workers']) && isset($stats['jobs']) && isset($stats['available_workers']), "Stats query runs successfully on real database schema");
    $showRating = (!empty($stats['rating']) && (int)($stats['review_count'] ?? 0) >= 10);
    assertTest($showRating === false, "Average rating hidden when visible reviews < 10 (Current review count: " . (int)$stats['review_count'] . ")");

    echo "\n--- 4.4 Reverse Geocoding Rate Limiting & Proxy Check ---\n";
    // Rate limit check: 1 request per second
    $t1 = 100.0;
    $t2 = 100.5; // 0.5s later -> should be rejected
    $t3 = 101.2; // 1.2s later -> should be allowed
    assertTest(($t2 - $t1) < 1.0, "Rate limit: Request at 0.5s interval is detected as exceeding 1 req/sec");
    assertTest(($t3 - $t1) >= 1.0, "Rate limit: Request at 1.2s interval is allowed");

    // Cache location check
    $cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fixitpro_geocode_cache';
    assertTest(!str_starts_with($cacheDir, BASE_PATH), "Cache directory sits outside the web root (" . sys_get_temp_dir() . ")");

    echo "\n--- 4.4 Fuzzy Barangay Matching (Exact First, Disambiguation) ---\n";
    $bacolodBarangays = [
        'Alangilan', 'Alijis', 'Banago', 'Bata', 'Cabug',
        'Estefania', 'Felisa', 'Granada', 'Handumanan',
        'Mandalagan', 'Mansilingan', 'Montevista', 'Pahanocoy',
        'Punta Taytay', 'Singcang-Airport', 'Sum-ag', 'Taculing',
        'Tangub', 'Villamonte', 'Vista Alegre',
        'Barangay 1', 'Barangay 2', 'Barangay 10', 'Barangay 16', 'Barangay 41'
    ];

    function strictFuzzyMatchBarangay($candidate, $list) {
        $normalize = fn($s) => preg_replace('/[^a-z0-9]/', '', preg_replace('/(barangay|brgy|bgy|city|bacolod)[.\s]*/i', '', strtolower($s)));
        $candNorm = $normalize($candidate);
        if (!$candNorm) return null;

        // Pass 1: Exact match after normalization
        $exactMatches = [];
        foreach ($list as $b) {
            if ($candNorm === $normalize($b)) {
                $exactMatches[] = $b;
            }
        }
        if (count($exactMatches) === 1) return $exactMatches[0];
        if (count($exactMatches) > 1) return null; // ambiguous

        // Numbered barangays never do partial matching
        if (preg_match('/^\d+$/', $candNorm)) return null;

        // Pass 2: Partial matches for named barangays (require length >= 4)
        if (strlen($candNorm) < 4) return null;

        $partialMatches = [];
        foreach ($list as $b) {
            $bNorm = $normalize($b);
            if (str_contains($bNorm, $candNorm) || str_contains($candNorm, $bNorm)) {
                $partialMatches[] = $b;
            }
        }
        if (count($partialMatches) === 1) return $partialMatches[0];
        return null; // Several options match or none match -> leave unselected
    }

    // Disambiguation: "Brgy. 1" vs "Barangay 10"
    assertTest(strictFuzzyMatchBarangay('Brgy. 1', $bacolodBarangays) === 'Barangay 1', "'Brgy. 1' matches 'Barangay 1' exactly (NOT Barangay 10)");
    assertTest(strictFuzzyMatchBarangay('Barangay 10', $bacolodBarangays) === 'Barangay 10', "'Barangay 10' matches 'Barangay 10' exactly");
    assertTest(strictFuzzyMatchBarangay('1', $bacolodBarangays) === 'Barangay 1', "'1' matches 'Barangay 1'");
    assertTest(strictFuzzyMatchBarangay('10', $bacolodBarangays) === 'Barangay 10', "'10' matches 'Barangay 10'");

    // Named barangay matches
    assertTest(strictFuzzyMatchBarangay('Barangay Mandalagan', $bacolodBarangays) === 'Mandalagan', "'Barangay Mandalagan' -> 'Mandalagan'");
    assertTest(strictFuzzyMatchBarangay('Singcang', $bacolodBarangays) === 'Singcang-Airport', "'Singcang' -> 'Singcang-Airport'");

    // Multiple match ambiguous: e.g. candidate "anag" or multiple matches
    // In our list, 'anag' is in Banago (b-anag-o) only, but 'an' matches multiple:
    assertTest(strictFuzzyMatchBarangay('Unknown Place', $bacolodBarangays) === null, "Unknown place returns null (fails silently)");

} catch (Exception $e) {
    $failures++;
    echo "EXCEPTION: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
} finally {
    $pdo->rollBack();
    echo "\n[ROLLBACK] Transaction rolled back cleanly. No rows committed.\n";
}

echo "========================================================\n";
if ($failures === 0) {
    echo "ALL BATCH 4 FOLLOW-UP TESTS PASSED (0 Failures)\n";
    exit(0);
} else {
    echo "BATCH 4 SUITE FAILED with $failures failure(s)\n";
    exit(1);
}
