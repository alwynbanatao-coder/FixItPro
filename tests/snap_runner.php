<?php

require_once __DIR__ . '/test_guard.php';
if (php_sapi_name() !== 'cli') die();
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
$pdo = getDB();

$pdo->prepare("
    INSERT INTO complaints (booking_id, complainant_id, against_id, subject, complaint_type, description, status)
    VALUES (6, 4, 2, 'Customer Unreachable at Job Site', 'ghosting', 'Arrived within geofence, waited 25 minutes but customer was unreachable.', 'open')
")->execute();
$tempCid = (int)$pdo->lastInsertId();

$out = shell_exec("node tests/snap_ui.js");
echo $out;

$pdo->prepare("DELETE FROM complaints WHERE id = ?")->execute([$tempCid]);
