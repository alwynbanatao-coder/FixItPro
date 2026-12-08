<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../tests/test_guard.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../db/migration_20261204_01_approved_service_catalog.php';

$pdo = getDB();
$identity = $pdo->query('SELECT DATABASE() db,@@port port')->fetch(PDO::FETCH_ASSOC);
if (($identity['db'] ?? null) !== 'skilledworker_backupdb_test' || (int)($identity['port'] ?? 0) !== 3307) {
    throw new RuntimeException('Refusing to run the approved catalog migration outside the authorized test database.');
}

try {
    echo applyPhaseAApprovedServiceCatalog($pdo) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
