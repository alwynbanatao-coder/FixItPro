<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../db/migration_20261130_02_specific_quote_mutual_safety.php';
if (PHP_SAPI !== 'cli' || DB_NAME !== 'skilledworker_backupdb_test' || (int)DB_PORT !== 3307) {
    throw new RuntimeException('Only the isolated test database on port 3307 is permitted.');
}
migrateSpecificQuoteMutualSafety(getDB());
echo "Phase 4C mutual safety migration verified on isolated test database.\n";
