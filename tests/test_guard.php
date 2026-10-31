<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$testDatabase = getenv('DB_NAME');
if (!is_string($testDatabase) || !preg_match('/_test$/D', $testDatabase)) {
    fwrite(STDERR, "Refusing to run tests: set DB_NAME to an isolated database ending in _test.\n");
    exit(2);
}

if (defined('DB_NAME') && DB_NAME !== $testDatabase) {
    fwrite(STDERR, "Refusing to run tests: configured database does not match DB_NAME.\n");
    exit(2);
}

if (!defined('DB_NAME')) {
    define('DB_NAME', $testDatabase);
}
