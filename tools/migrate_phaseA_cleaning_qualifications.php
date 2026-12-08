<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../tests/test_guard.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../db/migration_20261204_02_general_cleaning_qualification_mapping.php';

$pdo = getDB();
$identity = $pdo->query('SELECT DATABASE() db,@@port port')->fetch(PDO::FETCH_ASSOC);
if (($identity['db'] ?? null) !== 'skilledworker_backupdb_test' || (int)($identity['port'] ?? 0) !== 3307) {
    throw new RuntimeException('Refusing to run qualification mapping outside skilledworker_backupdb_test on port 3307.');
}

try {
    $result = applyPhaseAGeneralCleaningQualificationMapping($pdo);
    $record = $pdo->query("SELECT completed_steps FROM schema_migrations
        WHERE version='20261204_02_general_cleaning_qualification_mapping'")->fetchColumn();
    echo json_encode([
        'result' => $result,
        'completed_steps' => json_decode((string)$record, true, 512, JSON_THROW_ON_ERROR),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
