<?php
ob_start();
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/numeric_validation.php';
require_once __DIR__ . '/../includes/overtime_approval.php';

// Concurrent approval subprocess; the parent creates all fixtures in the isolated DB.
if (($argv[1] ?? '') === 'approve') {
    $_SESSION['user_id'] = (int)$argv[3];
    $_SESSION['user_role'] = ROLE_ADMIN;
    try {
        approveOvertimeBilling(getDB(), (int)$argv[3], [
            'booking_id' => $argv[2], 'confirmed_price' => '1234.50',
            'confirmed_hours' => '8.5', 'admin_notes' => 'Concurrent approval regression',
        ]);
        echo 'approved';
    } catch (RuntimeException $exception) {
        echo 'rejected';
    }
    exit;
}

$checks = 0;
function checkPhase1(bool $condition, string $description): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $description);
    $checks++;
    echo 'PASS: ' . $description . PHP_EOL;
}
function rejectsPhase1(callable $operation): bool {
    try { $operation(); } catch (InvalidArgumentException | RuntimeException $exception) { return true; }
    return false;
}
function requestPhase1(string $base, string $path, ?string $sid = null, ?array $form = null): array {
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_FOLLOWLOCATION => false]);
    if ($sid) curl_setopt($curl, CURLOPT_COOKIE, 'PHPSESSID=' . $sid);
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
$valid = ['hourly_rate' => '0.00', 'experience_years' => '50', 'service_radius_km' => '50'];
checkPhase1(validateWorkerNumericFields($valid)['hourly_rate'] === 0.0, 'zero rate and existing upper profile bounds accepted');
foreach (['hourly_rate' => ['-1','NaN','INF','1e9','100000000','1.001',[],null],
    'experience_years' => ['-1','51','1.5',[]], 'service_radius_km' => ['0','51','1.5',[]]] as $field => $values) {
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
$approval = ['booking_id' => (string)$bookingId, 'confirmed_price' => '1234.50', 'confirmed_hours' => '8.5', 'admin_notes' => 'Verified regression review'];
foreach (['confirmed_price' => ['-1','1e9','NaN',[], '100000000'], 'confirmed_hours' => ['0','24.5','8.25',[]], 'admin_notes' => ['',[]]] as $field => $values) {
    foreach ($values as $value) {
        $input = $approval; $input[$field] = $value;
        checkPhase1(rejectsPhase1(fn() => approveOvertimeBilling($pdo, $ids['admin'], $input)), 'invalid approval rejected: ' . $field);
    }
}
checkPhase1((int)$pdo->query("SELECT requires_admin_review FROM bookings WHERE id=$bookingId")->fetchColumn() === 1, 'invalid approvals leave review untouched');
foreach ([['in_progress',1],['completed',0]] as [$status,$review]) {
    $input = $approval; $input['booking_id'] = $newBooking($status,$review);
    checkPhase1(rejectsPhase1(fn() => approveOvertimeBilling($pdo, $ids['admin'], $input)), 'eligibility revalidated: ' . $status . '/' . $review);
}

// A failed audit write must roll back billing, history, and notifications together.
class Phase1FailingAuditPDO extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if (str_contains($query, 'INSERT INTO admin_audit_log')) {
            throw new RuntimeException('Synthetic audit storage failure');
        }
        return parent::prepare($query, $options);
    }
}
$failingPdo = new Phase1FailingAuditPDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$rollbackId = $newBooking(); $rollbackInput = $approval; $rollbackInput['booking_id'] = $rollbackId;
$notificationCount = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
checkPhase1(rejectsPhase1(fn() => approveOvertimeBilling($failingPdo,$ids['admin'],$rollbackInput)), 'audit storage failure rejected');
checkPhase1((int)$pdo->query("SELECT requires_admin_review FROM bookings WHERE id=$rollbackId")->fetchColumn()===1
    && (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=$rollbackId")->fetchColumn()===0
    && (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn()===$notificationCount, 'billing/history/notifications roll back atomically');

// Two independent connections race for one review. Exactly one may commit.
session_write_close();
$children = [];
for ($i=0; $i<2; $i++) {
    $process = proc_open([PHP_BINARY, __FILE__, 'approve', (string)$bookingId, (string)$ids['admin']],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not start approval subprocess');
    fclose($pipes[0]); $children[] = [$process,$pipes];
}
$outcomes = [];
foreach ($children as [$process,$pipes]) {
    $outcomes[] = trim(stream_get_contents($pipes[1]));
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    checkPhase1(proc_close($process) === 0 && $errors === '', 'approval subprocess completes cleanly');
}
sort($outcomes);
checkPhase1($outcomes === ['approved','rejected'], 'concurrent approvals commit exactly once');
checkPhase1((int)$pdo->query("SELECT COUNT(*) FROM admin_audit_log WHERE target_id=$bookingId AND action='booking.overtime_confirmed'")->fetchColumn() === 1, 'one audit event');
checkPhase1((int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=$bookingId")->fetchColumn() === 1, 'one billing history event');
checkPhase1((int)$pdo->query('SELECT COUNT(*) FROM notifications WHERE user_id IN (' . $ids['worker'] . ',' . $ids['customer'] . ')')->fetchColumn() === 2, 'one notification per participant');

// Endpoint requests use synthetic sessions and a PHP server restricted to the test DB.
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
    foreach (['hourly_rate'=>'-1','experience_years'=>'51','service_radius_km'=>'0'] as $field=>$value) {
        $form = array_merge($valid,['name'=>'Phaseone Worker','csrf_token'=>'expected']); $form[$field]=$value;
        requestPhase1($base,'/worker/profile.php',$sessions['worker'],$form);
        $row = $pdo->query('SELECT hourly_rate,experience_years,service_radius_km FROM worker_profiles WHERE id=' . $profileId)->fetch();
        checkPhase1((float)$row['hourly_rate']===400.0 && (int)$row['experience_years']===5 && (int)$row['service_radius_km']===10,'invalid profile POST leaves database unchanged: ' . $field);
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
