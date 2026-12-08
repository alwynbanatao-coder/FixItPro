<?php
require_once __DIR__ . '/test_guard.php';

$port = 8765;
$root = 'C:\\xampp\\htdocs';
$cmd = 'C:\\xampp\\php\\php.exe -S 127.0.0.1:' . $port . ' -t "' . $root . '"';
$proc = proc_open($cmd, [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes, $root, [
    'DB_NAME' => 'skilledworker_backupdb_test',
    'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows'
]);

sleep(1);
require_once __DIR__ . '/../includes/db.php';
$pdo = getDB();
$wp = $pdo->query("SELECT * FROM worker_profiles WHERE user_id = 79")->fetch();
if (!$wp) {
    $pdo->prepare("INSERT INTO worker_profiles (user_id, hourly_rate, is_available, service_lat, service_lng) VALUES (79, 450.00, 1, 10.6765, 122.9509)")->execute();
}

$sessData = 'user_id|i:79;user_role|s:6:"worker";csrf_token|s:32:"a1b2c3d4e5f60718293a4b5c6d7e8f90";logged_in|b:1;';
file_put_contents('C:/xampp/tmp/sess_a1b2c3d4e5f60718293a4b5c6d7e8f90', $sessData);

$ch = curl_init('http://127.0.0.1:' . $port . '/Skilledworkers2-backup-20261122/worker/dashboard.php');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_COOKIE, 'PHPSESSID=a1b2c3d4e5f60718293a4b5c6d7e8f90');
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
curl_setopt($ch, CURLOPT_HEADER, true);
$res = curl_exec($ch);
curl_close($ch);

proc_terminate($proc);
echo substr($res, 0, 500) . "\n";
