<?php
putenv("DB_NAME=skilledworker_backupdb_test");
require_once __DIR__ . '/test_guard.php';

session_id('a1b2c3d4e5f60718293a4b5c6d7e8f90');
session_start();
$_SESSION['user_id'] = 79;
$_SESSION['user_role'] = 'worker';
$_SESSION['csrf_token'] = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
$_SESSION['logged_in'] = true;
session_write_close();

require_once __DIR__ . '/../includes/auth.php';

echo "isLoggedIn: " . (isLoggedIn() ? 'yes' : 'no') . "\n";
echo "hasRole worker: " . (hasRole(ROLE_WORKER) ? 'yes' : 'no') . "\n";
$user = getCurrentUser();
echo "user: " . ($user ? $user['name'] . ' (id=' . $user['id'] . ')' : 'NULL') . "\n";
$wp = getCurrentWorkerProfile();
echo "worker_profile: " . ($wp ? 'found (id=' . $wp['id'] . ')' : 'NULL') . "\n";
