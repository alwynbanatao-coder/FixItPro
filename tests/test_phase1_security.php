<?php
ob_start();
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/numeric_validation.php';
require_once __DIR__ . '/../includes/overtime_approval.php';

$checks = 0;
function checkPhase1(bool $condition, string $description): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $description);
    $checks++;
    echo 'PASS: ' . $description . PHP_EOL;
}
function rejectsPhase1(callable $operation): bool {
    try { $operation(); } catch (InvalidArgumentException | RuntimeException | DomainException $exception) { return true; }
    return false;
}
function requestPhase1(string $base, string $path, ?string $sid = null, ?array $form = null): array {
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_FOLLOWLOCATION => false]);
    if ($sid) curl_setopt($curl, CURLOPT_COOKIE, session_name() . '=' . $sid);
    if ($form !== null) curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form)]);
    $body = curl_exec($curl);
    if ($body === false) throw new RuntimeException(curl_error($curl));
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    return [$status, $body];
}

$pdo = getDB();
checkPhase1(DB_NAME === getenv('DB_NAME') && str_ends_with(DB_NAME, '_test'), 'isolated database guard');
foreach ([null, '', [], ['x'], 0, false, 'wrong'] as $bad) {
    $_SESSION['csrf_token'] = 'expected';
    checkPhase1(!isValidCsrfToken($bad), 'reject malformed/missing/mismatched CSRF ' . gettype($bad));
}
foreach ([null, '', [], 0] as $badSession) {
    $_SESSION['csrf_token'] = $badSession;
    checkPhase1(!isValidCsrfToken('expected') && !isValidCsrfToken(''), 'reject malformed session CSRF ' . gettype($badSession));
}
$_SESSION['csrf_token'] = 'expected';
checkPhase1(isValidCsrfToken('expected'), 'valid CSRF accepted');
$valid = ['experience_years' => '50', 'service_radius_km' => '50'];
$validatedWorker = validateWorkerNumericFields($valid);
checkPhase1($validatedWorker['experience_years'] === 50 && $validatedWorker['service_radius_km'] === 50, 'valid worker numeric profile bounds accepted');
checkPhase1(validatedDecimal('0.00', 'Starting price', 0, 99999999.99) === 0.0, 'zero decimal bound accepted');
foreach (['-1','NaN','INF','1e9','100000000','1.001',[],null] as $badDecimal) {
    checkPhase1(rejectsPhase1(fn() => validatedDecimal($badDecimal, 'Starting price', 0, 99999999.99)), 'reject invalid decimal ' . gettype($badDecimal));
}
foreach (['experience_years' => ['-1','51','1.5',[]], 'service_radius_km' => ['0','51','1.5',[]]] as $field => $values) {
    foreach ($values as $value) {
        $input = $valid; $input[$field] = $value;
        checkPhase1(rejectsPhase1(fn() => validateWorkerNumericFields($input)), 'reject invalid ' . $field . ' ' . gettype($value));
    }
}

$suffix = bin2hex(random_bytes(6));
$ids = [];
foreach (['admin', 'worker', 'customer'] as $role) {
    $pdo->prepare("INSERT INTO users (name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,? ,?,1,1,NOW())")
        ->execute(['Phaseone ' . ucfirst($role), "phaseone-$suffix-$role@example.test", password_hash('SyntheticPass123!', PASSWORD_DEFAULT), $role]);
    $ids[$role] = (int)$pdo->lastInsertId();
}
$pdo->prepare('INSERT INTO worker_profiles (user_id,hourly_rate,experience_years,service_radius_km) VALUES (?,400,5,10)')->execute([$ids['worker']]);
$profileId = (int)$pdo->lastInsertId();
$category = (int)$pdo->query('SELECT id FROM categories LIMIT 1')->fetchColumn();
$newBooking = function (string $status = 'completed', int $review = 1) use ($pdo, $ids, $category): int {
    $pdo->prepare('INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,requires_admin_review) VALUES (?,?,?,NOW(),?,?,?)')
        ->execute([$ids['customer'], $ids['worker'], $category, 'Synthetic phase one address', $status, $review]);
    return (int)$pdo->lastInsertId();
};
$bookingId = $newBooking();
$_SESSION['user_id'] = $ids['admin']; $_SESSION['user_role'] = ROLE_ADMIN;
$before = $pdo->query("SELECT total_price,duration_hours,requires_admin_review FROM bookings WHERE id=$bookingId")->fetch();
checkPhase1(rejectsPhase1(fn() => approveOvertimeBilling($pdo, $ids['admin'], ['booking_id'=>(string)$bookingId,'confirmed_price'=>'1234.50','confirmed_hours'=>'8.5','admin_notes'=>'Synthetic test'])), 'retired overtime approval is rejected');
$after = $pdo->query("SELECT total_price,duration_hours,requires_admin_review FROM bookings WHERE id=$bookingId")->fetch();
checkPhase1($after===$before, 'retired approval preserves historical booking amounts and review flags');

// Endpoint requests use synthetic sessions and a PHP server restricted to the test DB.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
$phase1SessionDir = BASE_PATH . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'sessions';
if (!is_dir($phase1SessionDir)) @mkdir($phase1SessionDir, 0700, true);
session_save_path($phase1SessionDir);
$sessions = [];
foreach ($ids as $role=>$id) {
    $sessions[$role] = bin2hex(random_bytes(16));
    session_id($sessions[$role]); session_start();
    $_SESSION = ['user_id'=>$id,'user_role'=>$role,'csrf_token'=>'expected'];
    session_write_close();
}
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
$port = (int)substr(strrchr(stream_socket_get_name($socket,false), ':'),1); fclose($socket);
$log = tmpfile();
$server = proc_open([PHP_BINARY,'-d','auto_prepend_file=' . __DIR__ . '/test_http_guard.php','-S','127.0.0.1:' . $port,'-t',dirname(__DIR__)],
    [0=>['pipe','r'],1=>$log,2=>$log],$pipes,dirname(__DIR__));
if (!is_resource($server)) throw new RuntimeException('Could not start test HTTP server');
fclose($pipes[0]);
try {
    $ready = false;
    for ($i=0;$i<50;$i++) {
        $probe = @fsockopen('127.0.0.1',$port,$errno,$error,0.1);
        if ($probe) { fclose($probe); $ready=true; break; }
        usleep(100000);
    }
    checkPhase1($ready, 'isolated HTTP server ready');
    $base = 'http://127.0.0.1:' . $port;
    foreach ([[],['csrf_token'=>''],['csrf_token'=>'wrong'],['csrf_token'=>['expected']]] as $form) {
        checkPhase1(requestPhase1($base,'/api/booking.php',$sessions['customer'],$form)[0] === 403,'booking endpoint rejects invalid CSRF');
    }
    foreach ([['/worker/profile.php','worker'],['/admin/bookings.php','admin'],['/api/notify.php','customer'],
        ['/api/chat.php?action=send&booking_id='.$bookingId,'customer'],['/api/job_action.php','worker'],['/api/complaints.php','customer']] as [$path,$role]) {
        checkPhase1(requestPhase1($base,$path,$sessions[$role],['action'=>'confirm_overtime_price'])[0]===403,'missing CSRF rejected: '.$path);
    }
    foreach (['experience_years'=>'51','service_radius_km'=>'0'] as $field=>$value) {
        $form = array_merge($valid,['name'=>'Phaseone Worker','csrf_token'=>'expected']); $form[$field]=$value;
        requestPhase1($base,'/worker/profile.php',$sessions['worker'],$form);
        $row = $pdo->query('SELECT experience_years,service_radius_km FROM worker_profiles WHERE id=' . $profileId)->fetch();
        checkPhase1((int)$row['experience_years']===5 && (int)$row['service_radius_km']===10,'invalid profile POST leaves database unchanged: ' . $field);
    }
    checkPhase1(requestPhase1($base,'/api/chat.php?action=fetch&booking_id=' . $bookingId,$sessions['customer'])[0]===200,'active booking participant can chat');
    foreach (['customer','worker','admin'] as $role) {
        $pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$ids[$role]]);
        foreach (['/api/chat.php?action=fetch&booking_id='.$bookingId,'/api/reverse_geocode.php','/api/notify.php','/api/booking_status.php?id='.$bookingId,'/api/serve_document.php?type=proof&id='.$bookingId,
            '/api/worker_dispatch.php','/api/geofence.php','/api/booking.php','/api/job_action.php','/api/complaints.php'] as $path) {
            $inactiveSid = bin2hex(random_bytes(16)); session_id($inactiveSid); session_start();
            $_SESSION = ['user_id'=>$ids[$role],'user_role'=>$role,'csrf_token'=>'expected']; session_write_close();
            $post = in_array($path,['/api/booking.php','/api/job_action.php','/api/complaints.php'],true) ? ['csrf_token'=>'expected'] : null;
            checkPhase1(requestPhase1($base,$path,$inactiveSid,$post)[0]===401,'inactive existing session denied: ' . $role . ' ' . $path);
        }
    }
    // Public portfolio delivery must check moderation without exposing pending samples.
    $image = 'assets/uploads/FixitProLogo-removebg-preview.png';
    foreach (['pending','approved','rejected'] as $status) {
        $pdo->prepare('INSERT INTO portfolio_images (worker_id,file_path,status) VALUES (?,?,?)')->execute([$profileId,$image,$status]);
        $imageId = (int)$pdo->lastInsertId();
        checkPhase1(requestPhase1($base,'/api/serve_document.php?type=portfolio&id='.$imageId)[0]===($status==='approved'?200:403),'guest portfolio moderation: '.$status);
    }
} finally {
    proc_terminate($server); proc_close($server); fclose($log);
}
echo "All $checks Phase 1 regression checks passed. Synthetic fixtures retained only in " . DB_NAME . ".\n";
