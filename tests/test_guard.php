<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$testDatabase = getenv('DB_NAME');
if (!is_string($testDatabase) || $testDatabase !== 'skilledworker_backupdb_test') {
    fwrite(STDERR, "Refusing to run tests: set DB_NAME to the authorized test database 'skilledworker_backupdb_test'.\n");
    exit(2);
}

if (defined('DB_NAME') && DB_NAME !== $testDatabase) {
    fwrite(STDERR, "Refusing to run tests: configured database does not match DB_NAME.\n");
    exit(2);
}

if (!defined('DB_NAME')) {
    define('DB_NAME', $testDatabase);
}
