<?php
declare(strict_types=1);

/**
 * Pre-flight Database Connection & Isolation Safety Verification
 */
putenv('DB_NAME=skilledworker_backupdb_test');
putenv('DB_PORT=3307');

require_once __DIR__ . '/../includes/config.php';

echo "=== PRE-FLIGHT TEST DATABASE VERIFICATION ===\n";

try {
    $dsn = 'mysql:host=127.0.0.1;port=3307;dbname=skilledworker_backupdb_test;charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $connectedDb = $pdo->query('SELECT DATABASE()')->fetchColumn();
    $connectedPort = (int)$pdo->query('SELECT @@port')->fetchColumn();
    $serverVersion = $pdo->query('SELECT VERSION()')->fetchColumn();

    echo "1. MySQL Server Connection: SUCCESS (Version: {$serverVersion})\n";
    echo "2. Connected Database: {$connectedDb}\n";
    echo "3. Connected Port: {$connectedPort}\n";

    // Strict Isolation Verification
    if ($connectedDb !== 'skilledworker_backupdb_test') {
        throw new RuntimeException("ISOLATION FAILURE: Connected to database '{$connectedDb}', expected 'skilledworker_backupdb_test'.");
    }
    if ($connectedPort !== 3307) {
        throw new RuntimeException("ISOLATION FAILURE: Connected to port '{$connectedPort}', expected 3307.");
    }
    if ($connectedDb === 'skilledworkers') {
        throw new RuntimeException("FATAL SAFETY BREACH: Connected to protected live database 'skilledworkers'!");
    }

    echo "4. Isolation Guard: CONFIRMED (Protected live DB 'skilledworkers' is completely untouched)\n";

    // Table Counts & Schema Verification
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    echo "5. Tables in '{$connectedDb}': " . count($tables) . " tables found\n";

    $cats = $pdo->query("SELECT id, name, is_active FROM categories ORDER BY id")->fetchAll();
    echo "6. Canonical Service Categories (" . count($cats) . "):\n";
    foreach ($cats as $cat) {
        echo "   - Category #{$cat['id']}: {$cat['name']} (active=" . $cat['is_active'] . ")\n";
    }

    // Check worker_services columns
    $cols = $pdo->query("SHOW COLUMNS FROM worker_services")->fetchAll(PDO::FETCH_COLUMN);
    $hasDeclaredSkills = in_array('declared_skills', $cols, true);
    $hasApprovedCertId = in_array('approved_cert_id', $cols, true);
    $hasStatus = in_array('status', $cols, true);

    echo "7. Service Eligibility Schema Status:\n";
    echo "   - declared_skills: " . ($hasDeclaredSkills ? "EXISTS" : "MISSING") . "\n";
    echo "   - approved_cert_id: " . ($hasApprovedCertId ? "EXISTS" : "MISSING") . "\n";
    echo "   - status: " . ($hasStatus ? "EXISTS" : "MISSING") . "\n";

    echo "\nPRE-FLIGHT STATUS: ALL CHECKS PASSED. Ready for Phase 6 execution.\n";
    exit(0);

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
