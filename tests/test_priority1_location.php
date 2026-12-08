<?php
require_once __DIR__.'/priority1_bootstrap.php';
require_once __DIR__.'/../includes/booking_maintenance.php';
$pdo = priority1Connection();
if (($argv[1] ?? '') === 'cleanup') {
    echo $pdo->query('SELECT CONNECTION_ID()')->fetchColumn()."\n";
    fflush(STDOUT);
    echo cleanupExpiredWorkerLocations($pdo);
    exit;
}

$customer = priority1User($pdo,'customer');
$category = (int)$pdo->query('SELECT MIN(id) FROM categories')->fetchColumn();
$profile = $pdo->prepare('INSERT INTO worker_profiles (user_id,lat,lng,service_lat,service_lng) VALUES (?,?,?,10.68,122.96)');
$location = $pdo->prepare('INSERT INTO worker_locations (worker_id,lat,lng,updated_at) VALUES (?,10.67,122.95,DATE_SUB(NOW(),INTERVAL ? HOUR))');
$workerFixture = function (?int $age, float $profileLat = 10.67) use ($pdo,$profile,$location): int {
    $worker = priority1User($pdo,'worker');
    $profile->execute([$worker,$profileLat,122.95]);
    if ($age !== null) $location->execute([$worker,$age]);
    return $worker;
};
$expired = $workerFixture(25);
$fresh = $workerFixture(1);
$active = $workerFixture(25);
$orphan = $workerFixture(null);
$different = $workerFixture(25,10.69);
$pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,travel_started_at,travel_started_at_ms)
    VALUES (?,?,?,NOW(),'Synthetic address','accepted',NOW(),UNIX_TIMESTAMP(NOW())*1000)")->execute([$customer,$active,$category]);
$read = $pdo->prepare('SELECT wp.lat AS legacy_lat,wp.lng AS legacy_lng,wp.service_lat,wp.service_lng,wl.lat AS fix_lat
    FROM worker_profiles wp LEFT JOIN worker_locations wl ON wl.worker_id=wp.user_id WHERE wp.user_id=?');
$row = function (int $id) use ($read): array {
    $read->execute([$id]);
    return $read->fetch();
};
priority1Check(cleanupExpiredWorkerLocations($pdo) === 2, 'Only expired inactive fixes are deleted');
priority1Check($row($expired)['fix_lat'] === null && $row($expired)['legacy_lat'] === null && $row($expired)['legacy_lng'] === null
    && (float)$row($expired)['service_lat'] === 10.68 && (float)$row($expired)['service_lng'] === 122.96, 'Matching legacy mirror is removed and public service pin survives');
priority1Check($row($fresh)['fix_lat'] !== null && $row($active)['fix_lat'] !== null, 'Fresh and active travel fixes survive');
priority1Check($row($orphan)['legacy_lat'] !== null && $row($different)['legacy_lat'] !== null
    && $row($different)['fix_lat'] === null, 'Unmatched profile coordinates are preserved');

$race = $workerFixture(25);
$pdo->beginTransaction();
$pdo->query('SELECT id FROM worker_profiles WHERE user_id='.$race.' FOR UPDATE')->fetch();
$child = priority1Spawn(__FILE__,['cleanup']);
$connectionId = (int)fgets($child[1][1]);
$process = $pdo->prepare('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID=?');
$waiting = false;
try {
    $deadline = microtime(true)+5;
    do {
        $process->execute([$connectionId]);
        $waiting = str_contains((string)$process->fetchColumn(),'SELECT id FROM worker_profiles WHERE user_id=');
        if (!$waiting) usleep(20000);
    } while (!$waiting && microtime(true)<$deadline);
    $pdo->prepare('UPDATE worker_locations SET lat=10.671,lng=122.951,fix_timestamp_ms=UNIX_TIMESTAMP(NOW())*1000,updated_at=NOW() WHERE worker_id=?')
        ->execute([$race]);
    $pdo->commit();
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
$deleted = trim(priority1Collect($child));
priority1Check($waiting && $deleted === '0' && (float)$row($race)['fix_lat'] === 10.671
    && $row($race)['legacy_lat'] !== null, 'Cleanup selected stale candidate, waited on the writer, and preserved the committed fresh fix');
