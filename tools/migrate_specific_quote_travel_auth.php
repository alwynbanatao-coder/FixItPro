<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../tests/test_guard.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../db/migration_20261129_01_specific_quote_travel_auth.php';
$p = getDB();
$existing = $p->prepare('SELECT state FROM schema_migrations WHERE version=?');
$existing->execute(['20261129_01_specific_quote_travel_auth']);
if ($existing->fetchColumn() === 'applied') {
    throw new RuntimeException('The applied Phase 4A migration is immutable; use the separate corrective migration for schema changes.');
}
migrateSpecificQuoteTravelAuth($p, 'skilledworker_backupdb_test');
echo "MIGRATION_4A_APPLIED_TO_TEST_DB\n";
