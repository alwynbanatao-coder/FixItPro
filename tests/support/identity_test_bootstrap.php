<?php
// FixItPro — Phase 5 Identity Test Bootstrap
// Strictly guards the test server to connect only to fixitpro_identity_phase1_test on port 3307.

if (defined('IDENTITY_PHASE5_BOOTSTRAPPED')) return;
define('IDENTITY_PHASE5_BOOTSTRAPPED', true);

// 1. Guard DB_NAME environment and constants
putenv('DB_NAME=fixitpro_identity_phase1_test');
putenv('DB_PORT=3307');
putenv('DB_HOST=127.0.0.1');

if (!defined('DB_NAME')) define('DB_NAME', 'fixitpro_identity_phase1_test');
if (DB_NAME !== 'fixitpro_identity_phase1_test') {
    http_response_code(503);
    exit("FATAL: Refusing connection. Expected DB fixitpro_identity_phase1_test, got " . DB_NAME);
}

if (!defined('DB_PORT')) define('DB_PORT', 3307);
if (!defined('DB_HOST')) define('DB_HOST', '127.0.0.1');
if (!defined('APP_ENV')) define('APP_ENV', 'development');
if (!defined('BASE_URL')) define('BASE_URL', '/Skilledworkers2');

// Mock SMTP secrets so config.php doesn't halt
if (!defined('SMTP_USERNAME')) define('SMTP_USERNAME', 'synthetic-test@example.invalid');
if (!defined('SMTP_APP_PASSWORD')) define('SMTP_APP_PASSWORD', 'synthetic-pass');

// 2. Isolate sessions and error logs in temp directory outside webroot
$testTempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fixitpro_identity_test';
$sessionDir = $testTempDir . DIRECTORY_SEPARATOR . 'sessions';
$mailDir = $testTempDir . DIRECTORY_SEPARATOR . 'mail';

if (!is_dir($sessionDir)) @mkdir($sessionDir, 0777, true);
if (!is_dir($mailDir)) @mkdir($mailDir, 0777, true);

ini_set('session.save_path', $sessionDir);
ini_set('error_log', $testTempDir . DIRECTORY_SEPARATOR . 'php_error.log');
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// 3. Synthetic mail transport hook to trap all outgoing OTP / notifications
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT'] = static function (string $to, string $subject, string $html) use ($mailDir): bool {
    $cleanTo = preg_replace('/[^a-zA-Z0-9_\-\.@]/', '_', $to);
    $mailFile = $mailDir . DIRECTORY_SEPARATOR . 'mail_' . hash('sha256', $to) . '.json';
    $entry = [
        'to' => $to,
        'subject' => $subject,
        'html' => $html,
        'timestamp' => date('Y-m-d H:i:s'),
    ];
    file_put_contents($mailFile, json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    return true;
};

// 4. Verify actual PDO connection identity before allowing any request
require_once dirname(__DIR__, 2) . '/includes/db.php';
try {
    $db = getDB();
    $actualDb = $db->query('SELECT DATABASE()')->fetchColumn();
    if ($actualDb !== 'fixitpro_identity_phase1_test') {
        http_response_code(503);
        exit("FATAL: Live database protection triggered! Connected to: {$actualDb}");
    }
} catch (Throwable $e) {
    http_response_code(503);
    exit("FATAL: Database connection check failed: " . $e->getMessage());
}

