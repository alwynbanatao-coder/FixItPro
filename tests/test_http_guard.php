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

// Legacy isolation tests share only their own writable session directory with loopback HTTP.
$isolatedSessions = getenv('FIXITPRO_TEST_SESSION_DIR');
if (PHP_SAPI === 'cli-server' && is_string($isolatedSessions) && $isolatedSessions !== '') {
    $root = realpath(sys_get_temp_dir());
    $actual = realpath($isolatedSessions);
    if (!$root || !$actual || !str_starts_with($actual, $root . DIRECTORY_SEPARATOR)
        || !preg_match('/\Afixitpro-(?:travel33|isolation35|realtime36)-[a-f0-9]{16}\z/', basename($actual))) {
        http_response_code(503);
        exit('Unsafe test session directory.');
    }
    session_name('FIXITPRO_BACKUP_SESSID');
    session_save_path($actual);
    session_start();
}

// Optional per-request instrumentation for a dedicated local performance run.
// Report timings and counts only; never send SQL or bound values to the client.
if (PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1'
    && preg_match('/\Afixitpro_p1_[a-f0-9]{12}_test\z/', $testDatabase)
    && getenv('FIXITPRO_PROFILE_HTTP') === '1') {
    require_once __DIR__ . '/../includes/db.php';
    $profileDb = getDB();
    if ($profileDb->query('SELECT DATABASE()')->fetchColumn() !== $testDatabase) {
        http_response_code(503);
        exit('Unexpected profiling database.');
    }
    $profileDb->exec('SET SESSION profiling_history_size=100, SESSION profiling=1');
    $countSql = "SHOW SESSION STATUS WHERE Variable_name IN ('Questions','Com_stmt_execute')";
    $profileStart = $profileDb->query($countSql)->fetchAll(PDO::FETCH_KEY_PAIR);
    ob_start();
    register_shutdown_function(static function () use ($profileDb, $profileStart, $countSql): void {
        $end = $profileDb->query($countSql)->fetchAll(PDO::FETCH_KEY_PAIR);
        $profiles = $profileDb->query('SHOW PROFILES')->fetchAll();
        array_pop($profiles); // exclude the closing SHOW SESSION STATUS
        $durations = array_map(static fn(array $row): float => (float)$row['Duration'] * 1000, $profiles);
        header('X-Test-Db-Questions: ' . max(0, (int)$end['Questions'] - (int)$profileStart['Questions'] - 1));
        header('X-Test-Db-Executes: ' . ((int)$end['Com_stmt_execute'] - (int)$profileStart['Com_stmt_execute']));
        header('X-Test-Db-Max-Ms: ' . round(max([0, ...$durations]), 3));
    });
}
