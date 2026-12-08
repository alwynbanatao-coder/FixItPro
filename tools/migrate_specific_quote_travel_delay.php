<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/../tests/test_guard.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../db/migration_20261129_02_specific_quote_travel_integrity.php';
require __DIR__ . '/../db/migration_20261129_03_specific_quote_travel_delay.php';
$p = getDB();
$q = $p->prepare('SELECT state FROM schema_migrations WHERE version=?');
$q->execute(['20261130_01_specific_quote_mutual_arrival']);
if ($q->fetchColumn() === 'applied') {
    throw new RuntimeException('Phase 4B is applied; verify its migration instead of rerunning Phase 4A DDL.');
}
migrateSpecificQuoteTravelDelay($p);
echo "MIGRATION_4A_DELAY_APPLIED_TO_TEST_DB\n";
