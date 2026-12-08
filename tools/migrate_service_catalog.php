<?php
declare(strict_types=1);

// Phase 2A migration runner. CLI-only; defaults to test-database rehearsal.
// Development promotion requires explicit --promote-dev and --target=skilledworker_backupdb.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$promoteDev = in_array('--promote-dev', $argv, true);
$targetArg = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--target=')) {
        $targetArg = substr($arg, 9);
    }
}

if ($promoteDev) {
    if ($targetArg !== 'skilledworker_backupdb') {
        fwrite(STDERR, "Refusing development promotion: --target=skilledworker_backupdb is required.\n");
        exit(2);
    }
    $envDb = getenv('DB_NAME');
    if (is_string($envDb) && $envDb !== '' && $envDb !== 'skilledworker_backupdb') {
        fwrite(STDERR, "Refusing development promotion: DB_NAME environment mismatch.\n");
        exit(2);
    }
    putenv('DB_NAME=skilledworker_backupdb');
    define('DB_NAME', 'skilledworker_backupdb');
} else {
    if ($targetArg !== null && $targetArg !== 'skilledworker_backupdb_test') {
        fwrite(STDERR, "Refusing migration: rehearsal only permits skilledworker_backupdb_test.\n");
        exit(2);
    }
    require_once __DIR__ . '/../tests/test_guard.php';
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../db/migration_20261125_01_service_catalog.php';
try {
    echo applyPhase2aServiceCatalog(getDB(), $promoteDev) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
