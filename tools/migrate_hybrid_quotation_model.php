<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('DB_NAME') !== 'skilledworker_backupdb_test') {
    fwrite(STDERR, "Refusing migration: set DB_NAME=skilledworker_backupdb_test and run from CLI.\n");
    exit(2);
}

require __DIR__ . '/../tests/test_guard.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../db/migration_20261204_03_hybrid_quotation_model.php';

$pdo = getDB();
migrateHybridQuotationModel($pdo, 'skilledworker_backupdb_test');
echo "Phase B hybrid quotation schema verified on skilledworker_backupdb_test:3307.\n";
