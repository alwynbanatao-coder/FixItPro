<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/cancellation_schema.php';

$mode = $argv[1] ?? '';
$expectedDb = getenv('FIXITPRO_SCHEMA_EXPECT_DB');
$expectedHost = getenv('FIXITPRO_SCHEMA_EXPECT_HOST');
$expectedPort = getenv('FIXITPRO_SCHEMA_EXPECT_PORT');
$expectedData = getenv('FIXITPRO_SCHEMA_EXPECT_DATADIR');
if (!in_array($mode,['pre','post'],true) || !$expectedDb || !$expectedHost
    || !$expectedPort || !ctype_digit($expectedPort) || !$expectedData) {
    fwrite(STDERR, "Usage: php tools/verify_booking_cancellation_schema.php pre|post with explicit expected DB, host, port and data directory.\n");
    exit(2);
}

require_once __DIR__ . '/../includes/db.php';
if (DB_NAME !== $expectedDb || DB_HOST !== $expectedHost || DB_PORT !== (int)$expectedPort) {
    fwrite(STDERR, "Configured database does not match the explicitly selected target.\n");
    exit(2);
}

try {
    $pdo = getDB();
    $row = $pdo->query('SELECT DATABASE() AS db,@@port AS port,@@datadir AS data_dir')->fetch();
    $path = static fn(string $value): string => rtrim(str_replace('\\','/',$value),'/');
    if (!$row || $row['db'] !== $expectedDb || (int)$row['port'] !== (int)$expectedPort
        || $path($row['data_dir']) !== $path($expectedData)) {
        fwrite(STDERR, "Connected database identity mismatch.\n");
        exit(2);
    }
    $result = verifyCancellationSchema($pdo,$mode);
    echo json_encode($result,JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($result['issues'] ? 1 : 0);
} catch (Throwable $exception) {
    fwrite(STDERR, "Cancellation schema verification could not complete. Check installer availability and metadata permissions.\n");
    exit(2);
}
