<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../db/migration_20261130_04_specific_quote_accountability.php';
if (PHP_SAPI !== 'cli' || DB_NAME !== 'skilledworker_backupdb_test' || (int)DB_PORT !== 3307) {
    throw new RuntimeException('Only the isolated test database on port 3307 is permitted.');
}
migrateSpecificQuoteAccountability(getDB());
echo "Phase 5A accountability migration verified on isolated test database.\n";
