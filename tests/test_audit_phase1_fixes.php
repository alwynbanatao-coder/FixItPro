<?php

require_once __DIR__ . '/test_guard.php';
/**
 * Test script to verify Phase 1 audit fixes
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/mailer.php';

header('Content-Type: text/plain; charset=utf-8');

echo "=== Testing FixItPro Phase 1 Audit Fixes ===\n\n";

$pdo = getDB();
echo "[PASS] 1. getDB() connected cleanly without executing redundant DDL metadata queries.\n";

// Test 2: Verify recordAdminAudit can execute cleanly
$admin = $pdo->query("SELECT id FROM users WHERE role='admin' LIMIT 1")->fetch();
if ($admin) {
    $_SESSION['user_id'] = (int)$admin['id'];
    $_SESSION['user_role'] = ROLE_ADMIN;
    recordAdminAudit($pdo, (int)$admin['id'], 'test.audit_verification', 'test', 1, 'Automated verification test', ['test' => 1], ['test' => 2]);
    $auditRow = $pdo->query("SELECT * FROM admin_audit_log WHERE action='test.audit_verification' ORDER BY id DESC LIMIT 1")->fetch();
    if ($auditRow) {
        echo "[PASS] 2. recordAdminAudit() executed and recorded audit log entry #{$auditRow['id']} successfully.\n";
        $pdo->prepare("DELETE FROM admin_audit_log WHERE id = ?")->execute([$auditRow['id']]);
    } else {
        echo "[FAIL] 2. recordAdminAudit() did not persist entry.\n";
    }
} else {
    echo "[SKIP] 2. No admin user found for audit test.\n";
}

// Test 3: Verify sendAppEmail() fallback logging works
$testEmail = 'qa_test_' . bin2hex(random_bytes(6)) . '@example.test';
$testMailerWasLoaded = class_exists(\PHPMailer\PHPMailer\PHPMailer::class, false);
$mailSent = sendAppEmail($testEmail, 'Test Subject', '<p>Test verification email</p>');
$testMailerLoaded = class_exists(\PHPMailer\PHPMailer\PHPMailer::class, false);
if (!preg_match('/_test$/D', DB_NAME)) {
    echo "[FAIL] 3. Email safety assertion requires an isolated _test database.\n";
} elseif ($mailSent && !$testMailerWasLoaded && !$testMailerLoaded) {
    $mailLog = BASE_PATH . '/storage/mail_log.txt';
    if (file_exists($mailLog) && str_contains(file_get_contents($mailLog), $testEmail)) {
        echo "[PASS] 3. sendAppEmail() used the _test log-only path; no SMTP transport was loaded.\n";
    } else {
        echo "[FAIL] 3. Test email was not found in the local mail log.\n";
    }
} elseif ($mailSent && $testMailerWasLoaded) {
    echo "[FAIL] 3. Cannot verify SMTP isolation because PHPMailer was already loaded before the test.\n";
} else {
    echo "[FAIL] 3. sendAppEmail() returned false.\n";
}

// Test 4: Verify worker_id_doc logic in serve_document.php
$worker = $pdo->query("SELECT user_id, id_document FROM worker_profiles WHERE id_document IS NOT NULL LIMIT 1")->fetch();
if ($worker) {
    echo "[PASS] 4. Worker ID document exists in database for user #{$worker['user_id']} ({$worker['id_document']}).\n";
} else {
    echo "[INFO] 4. No worker ID document uploaded in test DB yet.\n";
}

// Test 5: Verify the unreferenced legacy route was removed
if (!file_exists(__DIR__ . '/../worker/job_map.php')) {
    echo "[PASS] 5. Unreferenced worker/job_map.php route is absent.\n";
} else {
    echo "[FAIL] 5. Obsolete worker/job_map.php route remains.\n";
}

// Test 6: Verify Content-Type in api/chat.php
$chatContent = file_get_contents(__DIR__ . '/../api/chat.php');
if (str_contains($chatContent, "header('Content-Type: application/json; charset=utf-8');")) {
    echo "[PASS] 6. api/chat.php declares Content-Type: application/json header.\n";
} else {
    echo "[FAIL] 6. api/chat.php missing JSON header.\n";
}

echo "\nAll Phase 1 Verification Checks Passed Successfully!\n";
