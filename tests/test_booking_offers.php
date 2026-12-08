<?php
// Synthetic MariaDB fixtures only. Refuse any server except the dedicated test instance.
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/test_guard.php';
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/classes/BookingService.php';
$pdo = getDB();
$identity = $pdo->query('SELECT DATABASE() AS db,@@port AS port,@@datadir AS dir,@@bind_address AS bind_addr')->fetch();
$canonical = static fn($s) => strtolower(str_replace('\\', '/', rtrim($s, '/\\')));
$expected = getenv('FIXITPRO_OFFER_TEST_DATADIR');
if (!$expected || DB_NAME !== 'fixitpro_multiple_offers_test' || $identity['db'] !== DB_NAME
    || (int)$identity['port'] !== 13316 || $identity['bind_addr'] !== '127.0.0.1'
    || $canonical($identity['dir']) !== $canonical($expected)) throw new RuntimeException('Test database identity mismatch.');
putenv('FIXITPRO_MULTIPLE_BOOKING_OFFERS=1');

if (($argv[1] ?? '') === 'browser-fixture') {
    $path=getenv('FIXITPRO_OFFER_BROWSER_FIXTURE');
    if (!$path || dirname($canonical($path)) !== dirname($canonical($expected))) throw new RuntimeException('Invalid private fixture path.');
    $latest=static function(string $name) use ($pdo): int { $s=$pdo->prepare('SELECT id FROM users WHERE name=? AND email LIKE ? ORDER BY id DESC LIMIT 1'); $s->execute([$name,'%@example.test']); return (int)$s->fetchColumn(); };
    $worker=$latest('Synthetic w1'); $customer=$latest('Synthetic c2'); $other=$latest('Synthetic c3');
    if (!$worker || !$customer || !$other) throw new RuntimeException('Run synthetic offer fixtures first.');
    $category=(int)$pdo->query('SELECT id FROM categories WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
    $create=static function(int $customer) use ($pdo,$worker,$category): int {
        $result=(new BookingService($pdo,$customer,ROLE_CUSTOMER))->createBooking($customer,$worker,$category,date('Y-m-d 08:00:00',strtotime('+12 days')),'Synthetic browser booking offer','Synthetic Bacolod address',10.6765,122.9509,null,false,2,true);
        return (int)$result['booking_id'];
    };
    $first=$create($customer); $second=$create($other);
    $sessions=[];
    foreach (['worker'=>$worker,'customer'=>$other] as $role=>$user) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        session_id(bin2hex(random_bytes(24))); session_start();
        $_SESSION=['user_id'=>$user,'user_role'=>$role,'csrf_token'=>bin2hex(random_bytes(32))];
        $sessions[$role]=session_id(); session_write_close();
    }
    file_put_contents($path,json_encode(['worker_session'=>$sessions['worker'],'customer_session'=>$sessions['customer'],'first'=>$first,'second'=>$second],JSON_THROW_ON_ERROR));
    echo "Synthetic browser fixture prepared.\n"; exit;
}

if (($argv[1] ?? '') === 'accept') {
    try {
        $worker = (int)$argv[2]; $id = (int)$argv[3];
        $stmt = $pdo->prepare('SELECT * FROM bookings WHERE id=?'); $stmt->execute([$id]);
        (new BookingService($pdo, $worker, ROLE_WORKER))->accept($stmt->fetch());
        echo 'accepted';
    } catch (Throwable $exception) { echo 'rejected'; }
    exit;
}
if (($argv[1] ?? '') === 'create-race') {
    try {
        $customer=(int)$argv[2]; $worker=(int)$argv[3]; $category=(int)$argv[4];
        $result=(new BookingService($pdo,$customer,ROLE_CUSTOMER))->createBooking($customer,$worker,$category,$argv[5],'Synthetic concurrent offer','Synthetic Bacolod address',10.6765,122.9509,null,false,2,true);
        echo 'created:'.(int)$result['booking_id'];
    } catch (Throwable $exception) { echo 'rejected'; }
    exit;
}

$count = 0;
$check = static function(bool $ok, string $label) use (&$count): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    ++$count; echo "PASS: $label\n";
};
$suffix = bin2hex(random_bytes(6)); $ids = [];
foreach (['w1'=>'worker','w2'=>'worker','w3'=>'worker','c1'=>'customer','c2'=>'customer','c3'=>'customer'] as $label=>$role) {
    $pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES(?,?,?,?,1,1,NOW())')
        ->execute(['Synthetic '.$label, "$suffix-$label@example.test", password_hash('fixture-password', PASSWORD_DEFAULT), $role]);
    $ids[$label] = (int)$pdo->lastInsertId();
}
$category = (int)$pdo->query('SELECT id FROM categories WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
foreach (['w1','w2','w3'] as $key) {
    $pdo->prepare('INSERT INTO worker_profiles(user_id,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,service_lat,service_lng) VALUES(?,350,1,1,1,10.6765,122.9509)')->execute([$ids[$key]]);
    $profile = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_services(worker_id,category_id) VALUES(?,?)')->execute([$profile,$category]);
    for ($day=0; $day<7; ++$day) $pdo->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES(?,?,1,'08:00','20:00')")->execute([$profile,$day]);
}
$date = static fn(int $days) => date('Y-m-d 08:00:00', strtotime("+$days days"));
$create = static function(string $customer, string $worker, int $days) use ($ids,$pdo,$category,$date): int {
    $result = (new BookingService($pdo,$ids[$customer],ROLE_CUSTOMER))->createBooking($ids[$customer],$ids[$worker],$category,$date($days),'Synthetic plumbing request','Synthetic Bacolod address',10.6765,122.9509,null,false,2,true);
    return (int)$result['booking_id'];
};
$get = static function(int $id) use ($pdo): array { $s=$pdo->prepare('SELECT * FROM bookings WHERE id=?'); $s->execute([$id]); return $s->fetch(); };
$a=$create('c1','w1',5); $b=$create('c2','w1',5); $c=$create('c1','w2',5); $d=$create('c3','w1',6);
$check($get($a)['status']==='pending' && $get($b)['status']==='pending' && $get($c)['status']==='pending','overlapping offers from different customers and workers coexist');
$snapshot=$get($a);
(new BookingService($pdo,$ids['w1'],ROLE_WORKER))->accept($snapshot);
$check($get($a)['status']==='accepted' && $get($b)['status']==='unavailable_conflict' && $get($c)['status']==='pending','acceptance closes only the accepting worker\'s conflicts');
$check($get($d)['status']==='pending','non-conflicting offer remains pending');
$workerBlocked=false; $duplicateBlocked=false;
try { $create('c3','w1',5); } catch (Throwable $exception) { $workerBlocked=true; }
try { $create('c1','w2',5); } catch (Throwable $exception) { $duplicateBlocked=true; }
$check($workerBlocked && $duplicateBlocked,'confirmed worker conflict and duplicate same-worker offer remain blocked');
(new BookingService($pdo,$ids['w2'],ROLE_WORKER))->accept($get($c));
$check($get($a)['status']==='accepted' && $get($c)['status']==='accepted','different workers can accept overlapping bookings for the same customer');
$lateOther=$create('c1','w3',5);
$check($get($lateOther)['status']==='pending','customer can request another worker after an overlapping booking is accepted');
$check($get($a)['estimated_labor_cost']===$snapshot['estimated_labor_cost'] && $get($a)['hourly_rate_snapshot']===$snapshot['hourly_rate_snapshot'] && $get($a)['estimated_duration_hours']===$snapshot['estimated_duration_hours'],'price and duration snapshots remain unchanged');
$stmt=$pdo->prepare("SELECT COUNT(*) FROM notifications WHERE dedupe_key IN (?,?,?,?)");
$stmt->execute(["booking:$b:offer_conflict:customer","booking:$b:offer_conflict:worker","booking:$c:offer_conflict:customer","booking:$c:offer_conflict:worker"]);
$check((int)$stmt->fetchColumn()===2,'only the worker-conflicting offer generates notifications');
(new BookingService($pdo,$ids['c1'],ROLE_CUSTOMER))->cancel($get($a),'Synthetic cancellation');
$check($get($b)['status']==='unavailable_conflict' && $get($c)['status']==='accepted','closed offers remain closed and other workers\' bookings remain accepted after cancellation');
$newRequest=$create('c1','w1',5);
$check($get($newRequest)['status']==='pending','cancelled appointment allows a new request without reopening closed offers');

$race = static function(array $pairs, bool $sameWorker) use ($get,$check): void {
    $children=[];
    foreach ($pairs as [$worker,$id]) {
        $process=proc_open([PHP_BINARY,__FILE__,'accept',(string)$worker,(string)$id],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($process)) throw new RuntimeException('Could not start synthetic race.');
        fclose($pipes[0]); $children[]=[$process,$pipes];
    }
    $out=[];
    foreach ($children as [$process,$pipes]) {
        $out[]=trim(stream_get_contents($pipes[1])); $err=stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process)!==0 || $err!=='') throw new RuntimeException('Synthetic race process failed.');
    }
    sort($out); $check($out===($sameWorker ? ['accepted','rejected'] : ['accepted','accepted']),$sameWorker ? 'only one same-worker simultaneous acceptance succeeds' : 'different workers can simultaneously accept the same customer');
    $states=[$get($pairs[0][1])['status'],$get($pairs[1][1])['status']]; sort($states);
    $check($states===($sameWorker ? ['accepted','unavailable_conflict'] : ['accepted','accepted']),$sameWorker ? 'losing same-worker offer is atomically closed' : 'both different-worker offers remain accepted');
};
$e=$create('c1','w1',7); $f=$create('c1','w2',7);
$race([[$ids['w1'],$e],[$ids['w2'],$f]],false);
$g=$create('c2','w1',8); $h=$create('c3','w1',8);
$race([[$ids['w1'],$g],[$ids['w1'],$h]],true);
$original=$create('c1','w2',15);
$specs=[['accept',(string)$ids['w2'],(string)$original],['create-race',(string)$ids['c3'],(string)$ids['w2'],(string)$category,$date(15)]];
$children=[];
foreach ($specs as $args) {
    $process=proc_open([PHP_BINARY,__FILE__,...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not start create/accept race.');
    fclose($pipes[0]); $children[]=[$process,$pipes];
}
$responses=[];
foreach ($children as [$process,$pipes]) {
    $responses[]=trim(stream_get_contents($pipes[1])); $err=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process)!==0 || $err!=='') throw new RuntimeException('Create/accept race process failed.');
}
$validCreate=$responses[1]==='rejected' || (str_starts_with($responses[1],'created:') && $get((int)substr($responses[1],8))['status']==='unavailable_conflict');
$check($responses[0]==='accepted' && $get($original)['status']==='accepted' && $validCreate,'concurrent request creation cannot leave an actionable offer over a confirmed booking');
$proposal=$create('c1','w1',16); $competing=$create('c2','w1',17);
(new BookingService($pdo,$ids['w1'],ROLE_WORKER))->accept($get($proposal));
(new BookingService($pdo,$ids['w1'],ROLE_WORKER))->reschedule($get($proposal),$date(17));
$blocked=false; try { $create('c3','w1',16); } catch (Throwable $exception) { $blocked=true; }
$check($blocked && $get($competing)['status']==='pending','tentative reschedule retains original reservation without closing pending offers');
(new BookingService($pdo,$ids['c1'],ROLE_CUSTOMER))->acceptReschedule($get($proposal));
$check($get($proposal)['status']==='accepted' && $get($competing)['status']==='unavailable_conflict','accepted reschedule closes conflicts at its confirmed time');
$otherReservation=$create('c1','w2',19); $rescheduled=$create('c1','w1',18);
(new BookingService($pdo,$ids['w2'],ROLE_WORKER))->accept($get($otherReservation));
(new BookingService($pdo,$ids['w1'],ROLE_WORKER))->accept($get($rescheduled));
(new BookingService($pdo,$ids['w1'],ROLE_WORKER))->reschedule($get($rescheduled),$date(19));
(new BookingService($pdo,$ids['c1'],ROLE_CUSTOMER))->acceptReschedule($get($rescheduled));
$check($get($otherReservation)['status']==='accepted' && $get($rescheduled)['status']==='accepted','rescheduling permits overlap with the same customer\'s different worker');
class FailOfferNotificationPDO extends PDO {
    public function prepare(string $query, array $options=[]): PDOStatement|false {
        if (str_contains($query, 'INSERT INTO notifications')) throw new RuntimeException('Synthetic notification failure');
        return parent::prepare($query,$options);
    }
}
$x=$create('c1','w1',10); $y=$create('c2','w1',10);
$failurePdo=new FailOfferNotificationPDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$failed=false;
try { (new BookingService($failurePdo,$ids['w1'],ROLE_WORKER))->accept($get($x)); } catch (RuntimeException $exception) { $failed=true; }
$check($failed && $get($x)['status']==='pending' && $get($y)['status']==='pending','notification failure rolls back acceptance and conflict closure');
$stmt=$pdo->prepare("SELECT COUNT(*) FROM booking_status_history WHERE booking_id IN (?,?) AND to_status IN ('accepted','unavailable_conflict')"); $stmt->execute([$x,$y]);
$check((int)$stmt->fetchColumn()===0,'failed transaction leaves no acceptance or conflict history');
(new BookingService($pdo,$ids['w1'],ROLE_WORKER))->accept($get($x));
$check($get($x)['status']==='accepted' && $get($y)['status']==='unavailable_conflict','retry after rollback completes atomically');
class RetryOnceOfferPDO extends PDO {
    private bool $failed = false;
    public function prepare(string $query, array $options=[]): PDOStatement|false {
        if (!$this->failed && str_contains($query, 'INSERT INTO notifications')) {
            $this->failed = true;
            $failure = new PDOException('Synthetic deadlock');
            $failure->errorInfo = ['40001', 1213, 'Synthetic deadlock'];
            throw $failure;
        }
        return parent::prepare($query,$options);
    }
}
$retryOffer=$create('c2','w2',14);
$retryPdo=new RetryOnceOfferPDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
(new BookingService($retryPdo,$ids['w2'],ROLE_WORKER))->accept($get($retryOffer));
$check($get($retryOffer)['status']==='accepted','service-owned deadlocked acceptance retries its whole transaction');
$policyVersion='synthetic-'.$suffix; $policyText='Synthetic cancellation policy for isolated testing.';
$pdo->prepare('INSERT INTO booking_cancellation_policies(version,summary,policy_text,text_sha256,published_at) VALUES(?,?,?,?,UTC_TIMESTAMP(3))')
    ->execute([$policyVersion,'Synthetic terms',$policyText,hash('sha256',$policyText)]);
putenv('FIXITPRO_CANCELLATION_POLICY_VERSION='.$policyVersion);
$agreement=['cancellation_policy_version'=>$policyVersion,'cancellation_policy_agreed'=>'1'];
$createGoverned=static function(string $customer) use ($ids,$pdo,$category,$date,$agreement): int {
    $created=(new BookingService($pdo,$ids[$customer],ROLE_CUSTOMER))->createBooking($ids[$customer],$ids['w2'],$category,$date(9),'Synthetic governed request','Synthetic Bacolod address',10.6765,122.9509,null,false,2,true,bin2hex(random_bytes(16)),hash('sha256',random_bytes(16)),$agreement);
    return (int)$created['booking_id'];
};
$i=$createGoverned('c2'); $j=$createGoverned('c3');
$governedWorker=new BookingService($pdo,$ids['w2'],ROLE_WORKER); $rejected=false;
try { $governedWorker->accept($get($i)); } catch (DomainException $exception) { $rejected=true; }
$check($rejected && $get($i)['status']==='pending' && $get($j)['status']==='pending','worker policy acknowledgment remains mandatory');
$governedWorker->accept($get($i),$agreement);
$check($get($i)['status']==='accepted' && $get($j)['status']==='unavailable_conflict','governed acceptance closes conflict');
$stmt=$pdo->prepare('SELECT COUNT(*) FROM booking_policy_acknowledgments WHERE booking_id=? AND actor_role IN (\'customer\',\'worker\')'); $stmt->execute([$i]);
$check((int)$stmt->fetchColumn()===2,'customer and worker policy acknowledgments persist');
$stmt=$pdo->prepare('SELECT COUNT(*) FROM booking_notification_outbox WHERE dedupe_key IN (?,?)');
$stmt->execute(["booking:$j:offer_conflict:customer","booking:$j:offer_conflict:worker"]);
$check((int)$stmt->fetchColumn()===2,'governed conflict notifications use transactional outbox');
putenv('FIXITPRO_CANCELLATION_POLICY_VERSION');
echo "All $count booking offer checks passed.\n";
