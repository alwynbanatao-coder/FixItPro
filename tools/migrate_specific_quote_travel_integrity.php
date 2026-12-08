<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/../tests/test_guard.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../db/migration_20261129_02_specific_quote_travel_integrity.php';
$p = getDB();
$next = $p->prepare('SELECT state FROM schema_migrations WHERE version=?');
$next->execute(['20261129_03_specific_quote_travel_delay']);
if ($next->fetchColumn() === 'applied') {
    throw new RuntimeException('The applied Phase 4A integrity migration is immutable; use the separate delay migration for later schema changes.');
}
migrateSpecificQuoteTravelIntegrity($p);
echo "MIGRATION_4A_INTEGRITY_APPLIED_TO_TEST_DB\n";
