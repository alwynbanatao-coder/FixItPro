<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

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
    require __DIR__ . '/../tests/test_guard.php';
}

require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../db/migration_20261126_04_quotation_revision_immutability.php';

$pdo = getDB();
if ($promoteDev) {
    $alreadyApplied = $pdo->query("SELECT state FROM schema_migrations WHERE version='20261126_04_quotation_revision_immutability'")->fetchColumn() === 'applied';
    migrateQuotationRevisionImmutability($pdo, 'skilledworker_backupdb', true);
    echo ($alreadyApplied ? 'already_applied' : 'applied') . PHP_EOL;
} else {
    migrateQuotationRevisionImmutability($pdo, 'skilledworker_backupdb_test');
    echo "Phase 3D corrective immutability migration verified on skilledworker_backupdb_test.\n";
}
