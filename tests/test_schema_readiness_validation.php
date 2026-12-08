<?php
declare(strict_types=1);

/**
 * FixItPro — Schema Readiness Validation Unit Tests
 *
 * Tests workerEligibilitySchemaReady() under:
 * 1. Complete schema (all 33 migration columns + fk_ws_cert constraint).
 * 2. Absent schema (0 migration columns, e.g. unmigrated demo clone).
 * 3. Partially applied schema (32/33 columns, 1 column missing).
 * 4. Legacy single-column check spoof (only declared_skills present).
 * 5. Missing foreign key constraint (33 columns present, fk_ws_cert missing).
 * 6. Database exception handling (fails closed).
 *
 * Safe: Runs strictly on isolated *_test MariaDB databases on port 3307.
 * Never alters live database skilledworkers.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

putenv('DB_NAME=fixitpro_phase3_test');
putenv('DB_PORT=3307');

require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';

$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=fixitpro_phase3_test;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$passCount = 0;
$failCount = 0;

function assertCheck(bool $condition, string $label, string $details = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo "  [PASS] {$label}\n";
    } else {
        $failCount++;
        echo "  [FAIL] {$label}\n";
        if ($details !== '') {
            echo "         Details: {$details}\n";
        }
    }
}

echo "======================================================================\n";
echo "FIXITPRO: WORKER ELIGIBILITY SCHEMA READINESS VALIDATION TESTS\n";
echo "======================================================================\n\n";

// ── Test 1: Complete Schema ───────────────────────────────────────
echo "--- Scenario 1: Complete Schema Verification ---\n";
$readyComplete = workerEligibilitySchemaReady($pdo, true);
assertCheck($readyComplete === true,
    'Complete schema returns TRUE on fully migrated database (fixitpro_phase3_test)');

// ── Test 2: Absent Schema ─────────────────────────────────────────
echo "\n--- Scenario 2: Absent Schema Verification ---\n";
// Create unmigrated clone using db/install.sql rolled back to legacy schema
$unmigratedDb = 'fixitpro_schema_absent_disposable_test';
$pdo->exec("DROP DATABASE IF EXISTS `{$unmigratedDb}`");
$pdo->exec("CREATE DATABASE `{$unmigratedDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$unmigratedPdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname={$unmigratedDb};charset=utf8mb4", 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
]);
$installSql = file_get_contents(__DIR__ . '/../db/install.sql');
$unmigratedPdo->exec($installSql);
$rollbackSql = file_get_contents(__DIR__ . '/../db/rollback_category_service_eligibility.sql');
$unmigratedPdo->exec($rollbackSql);

$readyAbsent = workerEligibilitySchemaReady($unmigratedPdo, true);
assertCheck($readyAbsent === false,
    'Absent schema returns FALSE on unmigrated base installation');

// ── Test 3: Legacy Single-Column Trap ──────────────────────────────
echo "\n--- Scenario 3: Legacy Single-Column Trap ---\n";
// Add ONLY declared_skills to worker_services on the unmigrated DB
$unmigratedPdo->exec("ALTER TABLE `worker_services` ADD COLUMN `declared_skills` TEXT DEFAULT NULL");
$readyLegacyTrap = workerEligibilitySchemaReady($unmigratedPdo, true);
assertCheck($readyLegacyTrap === false,
    'Partial schema with ONLY declared_skills returns FALSE (prevents false positive from legacy check)');

// ── Test 4: Partially Applied Schema (32/33 Columns) ──────────────
echo "\n--- Scenario 4: Partially Applied Schema (1 Missing Column) ---\n";
$partialDb = 'fixitpro_schema_partial_disposable_test';
$pdo->exec("DROP DATABASE IF EXISTS `{$partialDb}`");
$pdo->exec("CREATE DATABASE `{$partialDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$partialPdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname={$partialDb};charset=utf8mb4", 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
]);
$partialPdo->exec($installSql);
$migrationSql = file_get_contents(__DIR__ . '/../db/migration_category_service_eligibility.sql');
$partialPdo->exec($migrationSql);

// Verify it's ready first
$readyBeforeDrop = workerEligibilitySchemaReady($partialPdo, true);
assertCheck($readyBeforeDrop === true,
    'Rehearsal database is initially ready after full migration');

// Drop 1 column from worker_profiles: resume_completed_at
$partialPdo->exec("ALTER TABLE `worker_profiles` DROP COLUMN `resume_completed_at`");
$readyAfterDropCol = workerEligibilitySchemaReady($partialPdo, true);
assertCheck($readyAfterDropCol === false,
    'Partially applied schema (missing resume_completed_at) returns FALSE (fails closed)');

// Restore resume_completed_at and drop 1 column from categories: eligibility_tier
$partialPdo->exec("ALTER TABLE `worker_profiles` ADD COLUMN `resume_completed_at` DATETIME DEFAULT NULL");
$partialPdo->exec("ALTER TABLE `categories` DROP COLUMN `eligibility_tier`");
$readyAfterDropCat = workerEligibilitySchemaReady($partialPdo, true);
assertCheck($readyAfterDropCat === false,
    'Partially applied schema (missing categories.eligibility_tier) returns FALSE (fails closed)');

// ── Test 5: Missing Foreign Key Constraint ─────────────────────────
echo "\n--- Scenario 5: Missing Foreign Key Constraint ---\n";
// Re-add categories.eligibility_tier so all 33 columns exist, but drop fk_ws_cert
$partialPdo->exec("ALTER TABLE `categories` ADD COLUMN `eligibility_tier` ENUM('general','credential_restricted','unclassified') NOT NULL DEFAULT 'unclassified'");
$partialPdo->exec("ALTER TABLE `worker_services` DROP FOREIGN KEY `fk_ws_cert`");

$readyMissingFk = workerEligibilitySchemaReady($partialPdo, true);
assertCheck($readyMissingFk === false,
    'Missing foreign key constraint fk_ws_cert returns FALSE (fails closed even with 33 columns)');

// Re-add fk_ws_cert and verify it transitions back to TRUE
$partialPdo->exec("ALTER TABLE `worker_services` ADD CONSTRAINT `fk_ws_cert` FOREIGN KEY (`approved_cert_id`) REFERENCES `worker_certifications` (`id`) ON DELETE SET NULL");
$readyRestoredFk = workerEligibilitySchemaReady($partialPdo, true);
assertCheck($readyRestoredFk === true,
    'Restoring fk_ws_cert constraint transitions schema readiness back to TRUE');

// ── Test 6: Database Exception Handling ────────────────────────────
echo "\n--- Scenario 6: Database Exception / Disconnection Handling ---\n";
// Create a PDO mock/broken connection or test with invalid database
$brokenPdo = new PDO('mysql:host=127.0.0.1;port=3307;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
// Query without a selected database
$readyBroken = workerEligibilitySchemaReady($brokenPdo, true);
assertCheck($readyBroken === false,
    'Database without selected database fails closed and returns FALSE');

// ── Clean Up Disposable Databases ─────────────────────────────────
$unmigratedPdo = null;
$partialPdo = null;
$brokenPdo = null;

$pdo->exec("DROP DATABASE IF EXISTS `{$unmigratedDb}`");
$pdo->exec("DROP DATABASE IF EXISTS `{$partialDb}`");
assertCheck(true, 'Disposable test databases dropped cleanly');

echo "\n======================================================================\n";
echo "SCHEMA READINESS TEST RESULTS: {$passCount} PASSED, {$failCount} FAILED\n";
echo "======================================================================\n";

exit($failCount > 0 ? 1 : 0);
