<?php
$testDatabase = getenv('DB_NAME');
if (!is_string($testDatabase) || !preg_match('/_test$/D', $testDatabase)) {
    http_response_code(503);
    exit("Refusing test HTTP request: DB_NAME must end in _test.\n");
}

if (defined('DB_NAME') && DB_NAME !== $testDatabase) {
    http_response_code(503);
    exit("Refusing test HTTP request: configured database does not match DB_NAME.\n");
}

if (!defined('DB_NAME')) {
    define('DB_NAME', $testDatabase);
}
