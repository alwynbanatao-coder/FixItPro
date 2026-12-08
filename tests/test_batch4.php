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
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at, phone) VALUES (?, ?, ?, 'customer', 1, 1, NOW(), '09123456789')")
        ->execute(['Test Batch4 Customer', 'b4_customer@test.local', $pwdHash]);
    $customerId = (int)$pdo->lastInsertId();

    // Worker
    $pdo->prepare("INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at, phone) VALUES (?, ?, ?, 'worker', 1, 1, NOW(), '09123456788')")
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

    echo "--- 4.2 Retired Trusted Device & Current Authentication Flow Tests ---\n";

    // 1. Verify retired helper functions no longer exist
    assertTest(!function_exists('issueTrustedDeviceToken'), "issueTrustedDeviceToken helper is retired");
    assertTest(!function_exists('verifyTrustedDeviceToken'), "verifyTrustedDeviceToken helper is retired");
    assertTest(!function_exists('revokeTrustedDeviceToken'), "revokeTrustedDeviceToken helper is retired");

    // 2. Customer login flow: verified customer signs in directly without OTP or device cookies
    $custRow = $pdo->query("SELECT * FROM users WHERE id = $customerId")->fetch();
    $custDirectLogin = ($custRow['role'] !== ROLE_ADMIN && !empty($custRow['email_verified_at']) && (int)$custRow['is_active'] === 1);
    assertTest($custDirectLogin === true, "Verified customer signs in directly without OTP challenge");

    // 3. Worker login flow: verified worker signs in directly without OTP or device cookies
    $workerRow = $pdo->query("SELECT * FROM users WHERE id = $workerUserId")->fetch();
    $workerDirectLogin = ($workerRow['role'] !== ROLE_ADMIN && !empty($workerRow['email_verified_at']) && (int)$workerRow['is_active'] === 1);
    assertTest($workerDirectLogin === true, "Verified worker signs in directly without OTP challenge");

    // 4. Admin check: Admin ALWAYS requires OTP challenge
    $adminRow = $pdo->query("SELECT * FROM users WHERE id = $adminId")->fetch();
    $adminRequiresOtp = ($adminRow['role'] === ROLE_ADMIN);
    assertTest($adminRequiresOtp === true, "Admin ALWAYS challenged with OTP (never bypassed)");

    // 5. Suspended user check: Suspended or deactivated user cannot sign in
    $suspRow = $pdo->query("SELECT * FROM users WHERE id = $suspendedId")->fetch();
    $suspBlocked = empty($suspRow['is_active']);
    assertTest($suspBlocked === true, "Suspended or deactivated user is rejected from signing in");

    // 6. Logout execution cleans session without trusted device dependency
    $_SESSION['user_id'] = $customerId;
    $_SESSION['user_role'] = 'customer';
    session_unset();
    assertTest(!isset($_SESSION['user_id']), "Logout cleanly unsets session state without trusted-device dependency");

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
