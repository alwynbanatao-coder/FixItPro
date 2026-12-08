<?php
declare(strict_types=1);

// CLI-only Phase 2B development promotion runner.
// Keeps db/migration_20261125_02_service_management.php immutable and preserves its SHA-256 checksum.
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

if (!$promoteDev || $targetArg !== 'skilledworker_backupdb') {
    fwrite(STDERR, "Refusing Phase 2B promotion: explicit --promote-dev and --target=skilledworker_backupdb are required.\n");
    exit(2);
}

$envDb = getenv('DB_NAME');
if (is_string($envDb) && $envDb !== '' && $envDb !== 'skilledworker_backupdb') {
    fwrite(STDERR, "Refusing Phase 2B promotion: DB_NAME environment mismatch.\n");
    exit(2);
}

putenv('DB_NAME=skilledworker_backupdb');
define('DB_NAME', 'skilledworker_backupdb');

require_once __DIR__ . '/../includes/db.php';

$migrationFile = __DIR__ . '/../db/migration_20261125_02_service_management.php';
$expectedChecksum = '2f0f3ad421ebe7b69e6790395b640c9451bc640acdc4e8a52f460120c778c50e';
$actualChecksum = hash_file('sha256', $migrationFile);
if ($actualChecksum === false || !hash_equals($expectedChecksum, $actualChecksum)) {
    fwrite(STDERR, "Refusing Phase 2B promotion: immutable migration file checksum mismatch.\n");
    exit(1);
}

$migrationSource = file_get_contents($migrationFile);
if ($migrationSource === false) {
    fwrite(STDERR, "Refusing Phase 2B promotion: unable to read immutable migration file.\n");
    exit(1);
}

$ddlSteps = [
    'worker_specific_services.is_active' => 'ALTER TABLE worker_specific_services ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 0 CHECK (is_active IN (0,1))',
    'worker_specific_service_credentials.credential_fingerprint' => 'ALTER TABLE worker_specific_service_credentials ADD COLUMN credential_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL',
    'service_catalog.reference_researched_at' => 'ALTER TABLE service_catalog ADD COLUMN reference_researched_at DATE DEFAULT NULL',
];

foreach ($ddlSteps as $key => $sql) {
    if (!str_contains($migrationSource, $sql)) {
        fwrite(STDERR, "Refusing Phase 2B promotion: DDL mismatch against immutable migration for $key.\n");
        exit(1);
    }
}

$pdo = getDB();
$identity = $pdo->query('SELECT DATABASE() db, @@port port')->fetch(PDO::FETCH_ASSOC);
if (($identity['db'] ?? '') !== 'skilledworker_backupdb' || (int)($identity['port'] ?? 0) !== 3307 || $pdo->inTransaction()) {
    fwrite(STDERR, "Refusing Phase 2B promotion: unsafe database identity or active transaction.\n");
    exit(1);
}

$phase2aState = $pdo->query("SELECT state FROM schema_migrations WHERE version='20261125_01_service_catalog'")->fetchColumn();
if ($phase2aState !== 'applied') {
    fwrite(STDERR, "Refusing Phase 2B promotion: Phase 2A dependency (20261125_01_service_catalog) is not applied.\n");
    exit(1);
}

if ((int)$pdo->query("SELECT GET_LOCK('phase2b:service_management', 0)")->fetchColumn() !== 1) {
    fwrite(STDERR, "Refusing Phase 2B promotion: migration lock already held.\n");
    exit(1);
}

$version = '20261125_02_service_management';
$tracked = false;

try {
    $q = $pdo->prepare('SELECT * FROM schema_migrations WHERE version=?');
    $q->execute([$version]);
    $row = $q->fetch(PDO::FETCH_ASSOC);

    if ($row && !hash_equals((string)$row['checksum'], $actualChecksum)) {
        throw new RuntimeException('Migration checksum mismatch in schema_migrations.');
    }

    if (!$row) {
        $pdo->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
            ->execute([$version, $actualChecksum]);
    }
    $tracked = true;
    $steps = $row ? json_decode((string)$row['completed_steps'], true, 512, JSON_THROW_ON_ERROR) : [];

    foreach ($ddlSteps as $key => $sql) {
        [$table, $column] = explode('.', $key);
        $colStmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $colStmt->execute([$table, $column]);
        $exists = (int)$colStmt->fetchColumn();

        if (isset($steps[$key])) {
            if ($exists !== 1) {
                throw new RuntimeException('Missing tracked column: ' . $key);
            }
            continue;
        }
        if ($exists !== 0) {
            throw new RuntimeException('Untracked column exists; reconcile interrupted DDL: ' . $key);
        }

        // DDL implicitly commits in MariaDB; persist completion immediately.
        $pdo->exec($sql);
        $steps[$key] = true;
        $pdo->prepare("UPDATE schema_migrations SET state='running', completed_steps=?, last_error=NULL WHERE version=?")
            ->execute([json_encode($steps, JSON_THROW_ON_ERROR), $version]);
    }

    // Verify all 3 expected column definitions before marking applied.
    $expectedDefs = [
        ['worker_specific_services', 'is_active', 'tinyint(1)', 'NO', '0', null],
        ['worker_specific_service_credentials', 'credential_fingerprint', 'char(64)', 'YES', 'NULL', 'ascii_bin'],
        ['service_catalog', 'reference_researched_at', 'date', 'YES', 'NULL', null],
    ];
    foreach ($expectedDefs as [$table, $column, $type, $nullable, $default, $collation]) {
        $defStmt = $pdo->prepare('SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $defStmt->execute([$table, $column]);
        $def = $defStmt->fetch(PDO::FETCH_ASSOC);
        $defaultOk = $def && ($def['COLUMN_DEFAULT'] === $default || ($default === 'NULL' && $def['COLUMN_DEFAULT'] === null));
        if (!$def || $def['COLUMN_TYPE'] !== $type || $def['IS_NULLABLE'] !== $nullable || !$defaultOk || $def['COLLATION_NAME'] !== $collation) {
            throw new RuntimeException("Post-DDL column definition verification failed for {$table}.{$column}");
        }
    }

    if ($row && $row['state'] === 'applied') {
        echo "already_applied\n";
    } else {
        $pdo->prepare("UPDATE schema_migrations SET state='applied', applied_at=COALESCE(applied_at, NOW()), last_error=NULL WHERE version=?")
            ->execute([$version]);
        echo "applied\n";
    }
} catch (Throwable $e) {
    if ($tracked) {
        $pdo->prepare("UPDATE schema_migrations SET state='failed', last_error=? WHERE version=? AND checksum=?")
            ->execute([substr($e->getMessage(), 0, 1000), $version, $actualChecksum]);
    }
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
} finally {
    $pdo->query("SELECT RELEASE_LOCK('phase2b:service_management')");
}
