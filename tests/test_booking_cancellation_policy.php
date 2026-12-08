<?php
ob_start();
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/cancellation_maintenance.php';

function verifiedCancellationTestConnection(PDO $pdo): void
{
    $row = $pdo->query('SELECT DATABASE() AS db,@@port AS port,@@datadir AS datadir,@@bind_address AS bind_addr')->fetch();
    $path = static fn($dir) => strtolower(str_replace('\\','/',rtrim($dir,'/\\')));
    if (!in_array($row['db'], ['fixitpro_cancel_remed_fresh_test','fixitpro_cancel_remed_upgrade_test','fixitpro_cancel_remed_partial_test','fixitpro_multiple_offers_test','fixitpro_offers_disabled_test'], true)
        || $row['db'] !== getenv('DB_NAME') || (int)$row['port'] !== (int)getenv('FIXITPRO_TEST_PORT')
        || (int)$row['port'] === 3306 || $row['bind_addr'] !== '127.0.0.1'
        || !getenv('FIXITPRO_TEST_DATADIR') || $path($row['datadir']) !== $path(getenv('FIXITPRO_TEST_DATADIR'))) {
        throw new RuntimeException('Refusing to run on an unverified database instance.');
    }
}

class CancellationClockService extends BookingService
{
    public ?DateTimeImmutable $clock = null;
    protected function cancellationNow(): DateTimeImmutable { return $this->clock ?? parent::cancellationNow(); }
}

function keyForCancellation(array $extra = []): array { return $extra + ['case_request_key'=>bin2hex(random_bytes(16))]; }
function checkCancellation(bool $ok,string $what): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $what);
    echo 'PASS: ' . $what . PHP_EOL;
}
function rejectsCancellation(callable $action, string $expected): bool {
    try { $action(); } catch (DomainException $e) { return $e->getMessage() === $expected; }
    return false;
}
function runRemediationCancellationStages(PDO $pdo): array {
    $result = runBookingCliStages($pdo,['escalation'=>'escalateBookingCancellationCases','outbox'=>'deliverBookingNotificationOutbox']);
    return ['failures'=>($result['stages']['escalation']['failures']??0)+($result['stages']['outbox']['failures']??0)];
}
function writeCancellationBrowserFixtures(PDO $pdo, array $ids, int $category, string $suffix, callable $make,
    callable $lookup, string $v1, string $v2, int $due, array $dueCase): void {
    $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,'worker',1,1,NOW())")
        ->execute(['Synthetic Browser Worker',"browser-worker-$suffix@example.test",password_hash(bin2hex(random_bytes(18)),PASSWORD_DEFAULT)]);
    $browserWorker=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_profiles(user_id,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,service_lat,service_lng) VALUES (?,350,2,1,1,10.6765,122.9509)')->execute([$browserWorker]);
    $browserProfile=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_services(worker_id,category_id) VALUES (?,?)')->execute([$browserProfile,$category]);
    for($d=0;$d<7;$d++) $pdo->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00','20:00')")->execute([$browserProfile,$d]);
    $browserTravel=$make('accepted',$v1,date('Y-m-d H:i:s'),true,false,$browserWorker);
    $browserEarly=$make('in_progress',$v1,date('Y-m-d H:i:s'),true,true);
    $browserAccept=$make('pending',$v2,date('Y-m-d 10:00:00',strtotime('+6 days')),false,false,$browserWorker);
    $ids['case_worker']=$ids['worker'];
    $ids['worker']=$browserWorker;
    $activeSessionData=[];
    foreach ($ids as $label=>$id) {
        session_id(bin2hex(random_bytes(16))); session_start();
        $_SESSION=['user_id'=>$id,'user_role'=>match($label) {'outsider'=>'customer','case_worker'=>'worker',default=>$label},'csrf_token'=>bin2hex(random_bytes(32))];
        $activeSessionData[$label]=session_id(); session_write_close();
    }
    $state = ['sessions'=>$activeSessionData,'travel'=>$browserTravel,'early'=>$browserEarly,'accept'=>$browserAccept,
        'travelSession'=>(int)$lookup($browserTravel)['travel_started_at_ms'],'policy'=>$v2,'case'=>$dueCase['id'],'dueBooking'=>$due,'category'=>$category,'worker'=>$ids['worker']];
    $target=getenv('FIXITPRO_TEST_BROWSER_FIXTURES');
    if (!$target) throw new RuntimeException('Private fixture file path required.');
    file_put_contents($target,json_encode($state,JSON_THROW_ON_ERROR));
}

$pdo = getDB();
verifiedCancellationTestConnection($pdo);

if (($argv[1] ?? '') === 'maintenance') {
    echo json_encode(runRemediationCancellationStages($pdo),JSON_THROW_ON_ERROR);
    exit;
}

if (($argv[1] ?? '') === 'booking-race') {
    $query=$pdo->prepare('SELECT * FROM bookings WHERE id=?');
    $query->execute([(int)$argv[2]]);
    $booking=$query->fetch();
    $service=new BookingService($pdo,(int)$argv[3],$argv[4]);
    try {
        echo $argv[4]==='worker' ? $service->accept($booking)
            : $service->changeCancellation((int)$argv[2],'cancel_now',keyForCancellation(['reason'=>'Synthetic concurrent cancellation']));
    } catch (DomainException $exception) { echo 'conflict'; }
    exit;
}

if (($argv[1] ?? '') === 'race') {
    $service = new BookingService($pdo, (int)$argv[3], $argv[4]);
    try {
        echo $service->changeCancellation((int)$argv[2], 'request_cancellation', keyForCancellation(['reason'=>'Synthetic concurrent request']));
    } catch (DomainException $e) { echo $e->getMessage(); }
    exit;
}

$suffix=bin2hex(random_bytes(6));
$ids=[];
foreach (['customer'=>'customer','worker'=>'worker','admin'=>'admin','outsider'=>'customer'] as $name=>$role) {
    $pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')
        ->execute(['Synthetic ' . ucfirst($name),"$name-$suffix@example.test",password_hash(bin2hex(random_bytes(18)),PASSWORD_DEFAULT),$role]);
    $ids[$name]=(int)$pdo->lastInsertId();
}
$category=(int)$pdo->query('SELECT MIN(id) FROM categories WHERE is_active=1')->fetchColumn();
$pdo->prepare('INSERT INTO worker_profiles(user_id,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,service_lat,service_lng) VALUES (?,350,2,1,1,10.6765,122.9509)')->execute([$ids['worker']]);
$profile=(int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO worker_services(worker_id,category_id) VALUES (?,?)')->execute([$profile,$category]);
for($d=0;$d<7;$d++) $pdo->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00','20:00')")->execute([$profile,$d]);
$v1='test-a-'.$suffix; $v2='test-b-'.$suffix;
foreach ([$v1,$v2] as $version) {
    $policyText='Synthetic cancellation policy text ' . $version;
    $pdo->prepare('INSERT INTO booking_cancellation_policies VALUES (?,?,?,?,UTC_TIMESTAMP(3))')
        ->execute([$version,'Synthetic terms for booking workflow verification.', $policyText,hash('sha256',$policyText)]);
}
$customer = new CancellationClockService($pdo,$ids['customer'],'customer');
$worker = new CancellationClockService($pdo,$ids['worker'],'worker');
$admin = new CancellationClockService($pdo,$ids['admin'],'admin');
$outsider = new CancellationClockService($pdo,$ids['outsider'],'customer');
$bookingAt = date('Y-m-d 10:00:00', strtotime('+3 days'));
$defaultAgreement = ['cancellation_policy_version'=>$v1,'cancellation_policy_agreed'=>'1'];
$lookup = function (int $id) use ($pdo): array {
    $q=$pdo->prepare('SELECT * FROM bookings WHERE id=?'); $q->execute([$id]); return $q->fetch();
};
$caseRow = function (int $id) use ($pdo): ?array {
    $q=$pdo->prepare('SELECT * FROM booking_cancellation_cases WHERE booking_id=? ORDER BY id DESC LIMIT 1');
    $q->execute([$id]); return $q->fetch() ?: null;
};
$make = function (string $status, ?string $version, string $when, bool $travel = false, bool $working = false, ?int $assigned = null) use ($pdo,$ids,$category): int {
    $pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,address,lat,lng,status,
        cancellation_policy_version,travel_started_at,travel_started_at_ms,started_at,pending_expires_at,hourly_rate_snapshot,
        minimum_billable_hours_snapshot,estimated_duration_hours,estimated_labor_cost,pricing_method)
        VALUES (?,?,?,?,'Synthetic Bacolod destination',10.6765,122.9509,?,?,?,?,?,DATE_ADD(NOW(),INTERVAL 2 HOUR),350,2,2,700,'hourly')")
        ->execute([$ids['customer'],$assigned ?? $ids['worker'],$category,$when,$status,$version,$travel ? date('Y-m-d H:i:s',time()-120) : null,
            $travel ? (time()-120)*1000 : null,$working ? date('Y-m-d H:i:s',time()-60) : null]);
    return (int)$pdo->lastInsertId();
};
if (in_array('--partial-fixture',$argv,true)) {
    if (DB_NAME!=='fixitpro_cancel_remed_partial_test') throw new RuntimeException('Partial fixture requires the isolated partial schema.');
    $booking=$make('accepted',$v1,date('Y-m-d H:i:s'),true);
    $pdo->prepare('INSERT INTO worker_locations(worker_id,booking_id,lat,lng,accuracy_m,fix_timestamp_ms) VALUES (?,?,10.6765,122.9509,10,?)')
        ->execute([$ids['worker'],$booking,(int)(microtime(true)*1000)-250]);
    session_id(bin2hex(random_bytes(16))); session_start();
    $_SESSION=['user_id'=>$ids['customer'],'user_role'=>'customer','csrf_token'=>bin2hex(random_bytes(32))];
    $session=session_id(); session_write_close();
    $file=getenv('FIXITPRO_TEST_BROWSER_FIXTURES');
    if (!$file) throw new RuntimeException('Private fixture path required.');
    file_put_contents($file,json_encode(['booking'=>$booking,'session'=>$session],JSON_THROW_ON_ERROR));
    exit;
}
if (DB_NAME==='fixitpro_cancel_remed_partial_test') throw new RuntimeException('Partial schema requires fixture-only mode.');

if (in_array('--browser-fixtures-only',$argv,true)) {
    $due=$make('accepted',$v1,date('Y-m-d H:i:s'),true);
    $customer->clock=BookingCancellation::now()->modify('-2 days');
    $customer->changeCancellation($due,'request_cancellation',keyForCancellation(['reason'=>'Synthetic browser queue case']));
    escalateBookingCancellationCases($pdo);
    writeCancellationBrowserFixtures($pdo,$ids,$category,$suffix,$make,$lookup,$v1,$v2,$due,$caseRow($due));
    exit;
}
putenv('FIXITPRO_CANCELLATION_POLICY_VERSION='.$v1);
$key=bin2hex(random_bytes(16));
$fingerprint=hash('sha256','synthetic request ' . $suffix);
$create=fn(array $ack)=>$customer->createBooking($ids['customer'],$ids['worker'],$category,$bookingAt,
    'Synthetic booking for cancellation verification','Synthetic Bacolod destination',10.6765,122.9509,null,false,2,true,$key,$fingerprint,$ack);
checkCancellation(rejectsCancellation(fn()=>$create(['cancellation_policy_version'=>$v1]),BookingCancellation::AGREEMENT_REQUIRED),'server rejects missing customer agreement');
checkCancellation(rejectsCancellation(fn()=>$create(['cancellation_policy_version'=>$v2,'cancellation_policy_agreed'=>'1']),BookingCancellation::POLICY_CHANGED),'server rejects stale policy version');
$created = $customer->createBookingOnce($ids['customer'],$key,$fingerprint,fn()=>$create($defaultAgreement));
$first=(int)$created['booking_id'];
checkCancellation($lookup($first)['cancellation_policy_version'] === $v1, 'booking pins policy version');
checkCancellation((int)$pdo->query("SELECT COUNT(*) FROM booking_policy_acknowledgments WHERE booking_id=$first AND actor_role='customer'")->fetchColumn()===1, 'one customer receipt persisted');
putenv('FIXITPRO_CANCELLATION_POLICY_VERSION='.$v2);
$replay=$customer->createBookingOnce($ids['customer'],$key,$fingerprint,fn()=>$create($defaultAgreement));
checkCancellation($replay['replayed'] && (int)$replay['booking_id']===$first,'exact booking retry after version rotation');
checkCancellation(rejectsCancellation(fn()=>$worker->accept($lookup($first)),BookingCancellation::POLICY_CHANGED),'direct worker service cannot bypass acknowledgment');
checkCancellation($worker->accept($lookup($first),$defaultAgreement)==='accepted','worker can accept under pinned historical version');
checkCancellation((int)$pdo->query("SELECT COUNT(*) FROM booking_policy_acknowledgments WHERE booking_id=$first AND actor_role='worker'")->fetchColumn()===1,'one worker receipt persisted');
$legacy = $make('pending',null,date('Y-m-d 10:00:00',strtotime('+4 days')));
checkCancellation($worker->accept($lookup($legacy))==='accepted','legacy booking acceptance needs no policy');
$latePolicy = $make('accepted',$v1,$bookingAt);
$threshold = BookingCancellation::localTime($bookingAt)->modify('-2 hours')->setTimezone(new DateTimeZone('UTC'));
$customer->clock = $threshold;
$cancel = keyForCancellation(['reason'=>'Synthetic standard cancellation']);
checkCancellation($customer->changeCancellation($latePolicy,'cancel_now',$cancel)==='cancelled' && !$caseRow($latePolicy)['is_late'],'exact two-hour boundary is standard');
checkCancellation($customer->changeCancellation($latePolicy,'cancel_now',$cancel)==='cancelled','exact cancellation replay returns original result');
checkCancellation(rejectsCancellation(fn()=>$customer->changeCancellation($latePolicy,'cancel_now',array_replace($cancel,['reason'=>'Changed reason'])),BookingCancellation::REPLAY_CONFLICT),'changed cancellation retry is rejected');
$latePolicy = $make('accepted',$v1,$bookingAt);
$customer->clock = $threshold->modify('+1 millisecond');
$customer->changeCancellation($latePolicy,'cancel_now',keyForCancellation(['reason'=>'Synthetic late cancellation']));
checkCancellation((bool)$caseRow($latePolicy)['is_late'],'millisecond inside threshold records late cancellation');
$customer->clock=null;

putenv('FIXITPRO_CANCELLATION_POLICY_VERSION');
$travel = $make('accepted',$v1,date('Y-m-d H:i:s'),true);
checkCancellation(rejectsCancellation(fn()=>$outsider->changeCancellation($travel,'request_cancellation',keyForCancellation(['reason'=>'Unauthorized'])),BookingCancellation::NO_ACCESS),'nonparticipant cannot open a case');
checkCancellation(rejectsCancellation(fn()=>$customer->changeCancellation($travel,'cancel_now',keyForCancellation(['reason'=>'Bypass'])),BookingCancellation::CASE_REQUIRED),'travelling booking requires a case');
$open=keyForCancellation(['reason'=>'Synthetic request during travel']);
$customer->changeCancellation($travel,'request_cancellation',$open);
$hold=$caseRow($travel);
checkCancellation($hold['state']==='pending_counterparty' && $lookup($travel)['status']==='accepted', 'existing policy case preserves booking and reservation with enrollment disabled');
checkCancellation(rejectsCancellation(fn()=>$worker->arrived($lookup($travel)),BookingCancellation::HOLD),'GPS arrival blocked during hold');
checkCancellation(rejectsCancellation(fn()=>$worker->changeCancellation($travel,'request_cancellation',keyForCancellation(['reason'=>'Duplicate case'])),BookingCancellation::HOLD),'second active case rejected');
$customer->changeCancellation($travel,'withdraw_cancellation',keyForCancellation(['case_id'=>(string)$hold['id']]));
checkCancellation(!BookingCancellation::activeCase($pdo,$lookup($travel)) && BookingCancellation::releaseEpoch($pdo,$lookup($travel))>0,'withdrawal records a GPS restart boundary');
$customer->changeCancellation($travel,'request_cancellation',keyForCancellation(['reason'=>'Synthetic dispute']));
$case=$caseRow($travel);
$worker->changeCancellation($travel,'dispute_cancellation',keyForCancellation(['case_id'=>(string)$case['id'],'reason'=>'Synthetic disagreement']));
$admin->changeCancellation($travel,'resolve_cancellation',keyForCancellation(['case_id'=>(string)$case['id'],'reason'=>'Synthetic administrative finding','decision'=>'rejected']));
checkCancellation($caseRow($travel)['resolution']==='rejected' && $lookup($travel)['status']==='accepted','administrator rejection releases the booking hold');

$early=$make('in_progress',$v1,date('Y-m-d H:i:s'),true,true);
$worker->changeCancellation($early,'request_early_termination',keyForCancellation(['reason'=>'Synthetic work stop','work_stopped'=>'1','cash_reported'=>'25.00','materials_reported'=>'4.25']));
$earlyCase=$caseRow($early);
checkCancellation($earlyCase['state']==='pending_admin' && (int)$earlyCase['elapsed_seconds']>=60,'work stop records immutable elapsed duration and goes to review');
$customer->changeCancellation($early,'cancellation_statement',keyForCancellation(['case_id'=>(string)$earlyCase['id'],'reason'=>'Synthetic counterparty statement']));
$admin->changeCancellation($early,'resolve_cancellation',keyForCancellation(['case_id'=>(string)$earlyCase['id'],'reason'=>'Synthetic reviewed decision','decision'=>'ended_early']));
$earlyAfter=$lookup($early);
checkCancellation($earlyAfter['status']==='ended_early' && $earlyAfter['started_at']===$earlyCase['work_start_snapshot'] && $earlyAfter['completed_at']===null,'Ended early keeps work start and bypasses ordinary completion');

$due=$make('accepted',$v1,date('Y-m-d H:i:s'),true);
$customer->clock=BookingCancellation::now()->modify('-8 days');
$customer->changeCancellation($due,'request_cancellation',keyForCancellation(['reason'=>'Synthetic scheduler catch-up']));
$customer->clock=null;
$result=runRemediationCancellationStages($pdo);
checkCancellation($result['failures']===0 && $caseRow($due)['state']==='pending_admin' && $lookup($due)['status']==='accepted','CLI escalates due case without cancellation');
$dueCase=$caseRow($due);
$alertKey="booking:$due:cancellation:{$dueCase['id']}:age:%";
$alertCount=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE dedupe_key LIKE ? AND user_id=?');
$alertsDelivered=0;
for ($batch=0;$batch<20;$batch++) {
    $alertCount->execute([$alertKey,$ids['admin']]);
    $alertsDelivered=(int)$alertCount->fetchColumn();
    if ($alertsDelivered===3) break;
    $pass=runRemediationCancellationStages($pdo);
    if ($pass['failures']!==0) throw new RuntimeException('Synthetic catch-up batch failed.');
}
checkCancellation($alertsDelivered===3,'five-, six-, and seven-day catch-up alerts delivered');
runRemediationCancellationStages($pdo);
$alertCount->execute([$alertKey,$ids['admin']]);
checkCancellation((int)$alertCount->fetchColumn()===3,'maintenance rerun does not duplicate alerts');

$race=$make('accepted',$v1,date('Y-m-d H:i:s'),true);
$children=[];
foreach (['worker','customer'] as $role) {
    $p=proc_open([PHP_BINARY,'-d','auto_prepend_file='.getenv('FIXITPRO_TEST_BOOTSTRAP'),__FILE__,'race',(string)$race,(string)$ids[$role],$role],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fclose($pipes[0]); $children[]=[$p,$pipes];
}
$results=[];
foreach ($children as [$p,$pipes]) {
    $results[]=trim(stream_get_contents($pipes[1]));
    $err=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($p)!==0 || $err!=='') throw new RuntimeException('Cancellation race subprocess failed.');
}
sort($results);
$expect=['pending_counterparty',BookingCancellation::HOLD]; sort($expect);
checkCancellation($results===$expect,'concurrent requests create exactly one active case');

$boundary = $make('accepted',$v1,date('Y-m-d H:i:s'),true);
$opened = BookingCancellation::now();
$customer->clock = $opened;
$customer->changeCancellation($boundary,'request_cancellation',keyForCancellation(['reason'=>'Synthetic exact deadline']));
$boundaryCase = $caseRow($boundary);
$worker->clock = $opened->modify('+24 hours');
$customer->clock = $worker->clock;
checkCancellation(rejectsCancellation(fn()=>$customer->changeCancellation($boundary,'withdraw_cancellation',
    keyForCancellation(['case_id'=>(string)$boundaryCase['id']])),BookingCancellation::CONFLICT),'withdrawal closes exactly at the 24-hour deadline');
checkCancellation($worker->changeCancellation($boundary,'agree_cancellation',keyForCancellation(['case_id'=>(string)$boundaryCase['id']]))==='pending_admin'
    && $lookup($boundary)['status']==='accepted','reply at deadline escalates and preserves booking');
$worker->clock=$customer->clock=null;

$consent=$make('accepted',$v1,date('Y-m-d H:i:s'),true);
$customer->changeCancellation($consent,'request_cancellation',keyForCancellation(['reason'=>'Synthetic mutual cancellation']));
$consentCase=$caseRow($consent);
checkCancellation($worker->changeCancellation($consent,'agree_cancellation',keyForCancellation(['case_id'=>(string)$consentCase['id']]))==='cancelled'
    && $lookup($consent)['status']==='cancelled','counterparty consent finalizes cancellation and closes the hold');

$overlap=$make('accepted',$v1,date('Y-m-d H:i:s'),true);
$customer->clock=BookingCancellation::now()->modify('-2 days');
$customer->changeCancellation($overlap,'request_cancellation',keyForCancellation(['reason'=>'Synthetic overlapping scheduler runs']));
$customer->clock=null;
$children=[];
for($i=0;$i<2;$i++) {
    $p=proc_open([PHP_BINARY,'-d','auto_prepend_file='.getenv('FIXITPRO_TEST_BOOTSTRAP'),__FILE__,'maintenance'],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fclose($pipes[0]); $children[]=[$p,$pipes];
}
foreach ($children as [$p,$pipes]) {
    $stats=json_decode(stream_get_contents($pipes[1]),true,512,JSON_THROW_ON_ERROR);
    $stderr=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($p)!==0 || $stderr!=='' || $stats['failures']!==0) throw new RuntimeException('Overlapping maintenance run failed.');
}
$events=$pdo->prepare("SELECT COUNT(*) FROM booking_cancellation_events WHERE booking_id=? AND action='escalate_cancellation'");
$events->execute([$overlap]);
checkCancellation((int)$events->fetchColumn()===1 && $caseRow($overlap)['state']==='pending_admin','overlapping CLI runs record one escalation');

$noShow=$make('accepted',$v1,date('Y-m-d H:i:s',time()-3600),true);
$customer->changeCancellation($noShow,'request_cancellation',keyForCancellation(['reason'=>'Synthetic unresolved request']));
$complaintId=$customer->fileWorkerNoShowComplaint($noShow,'Synthetic no-show','Synthetic qualifying report');
checkCancellation($lookup($noShow)['status']==='cancelled' && $caseRow($noShow)['resolution']==='superseded'
    && (int)$caseRow($noShow)['complaint_id']===$complaintId,'qualifying no-show cancels and supersedes the open case');

try {
    $pdo->prepare("INSERT INTO booking_cancellation_cases (booking_id,initiator_id,initiator_role,case_type,state,original_status,
        scheduled_snapshot,reason,is_late,opened_at) SELECT booking_id,initiator_id,initiator_role,case_type,state,original_status,
        scheduled_snapshot,reason,is_late,opened_at FROM booking_cancellation_cases WHERE active_booking_id=?")->execute([$race]);
    throw new LogicException('A duplicate active case was inserted.');
} catch (PDOException $e) {
    checkCancellation(($e->errorInfo[1] ?? 0)===1062,'database enforces one active case');
}
try {
    $pdo->prepare("UPDATE booking_cancellation_policies SET summary='Mutation' WHERE version=?")->execute([$v1]);
    throw new LogicException('A policy version was mutated.');
} catch (PDOException $e) {
    checkCancellation($e->getCode()==='45000','policy versions are immutable');
}

$proposed=$make('pending',$v2,date('Y-m-d 10:00:00',strtotime('+9 days')));
$proposedTime=date('Y-m-d 10:00:00',strtotime('+10 days'));
$nextAgreement=['cancellation_policy_version'=>$v2,'cancellation_policy_agreed'=>'1'];
checkCancellation(rejectsCancellation(fn()=>$worker->reschedule($lookup($proposed),$proposedTime),BookingCancellation::POLICY_CHANGED),'worker cannot bypass agreement through a reschedule offer');
$worker->reschedule($lookup($proposed),$proposedTime,$nextAgreement);
checkCancellation(!BookingCancellation::workerAcknowledged($pdo,$ids['worker'],$v2),'reschedule offer alone does not create a successful acceptance receipt');
$customer->acceptReschedule($lookup($proposed));
checkCancellation(BookingCancellation::workerAcknowledged($pdo,$ids['worker'],$v2)
    && $lookup($proposed)['status']==='accepted','accepted proposal persists worker consent with the original proposal timestamp');
$second=$make('pending',$v2,date('Y-m-d 10:00:00',strtotime('+11 days')));
checkCancellation($worker->accept($lookup($second))==='accepted','subsequent acceptance under acknowledged version needs no repeat');
$workerReceipts=$pdo->prepare("SELECT COUNT(*) FROM booking_policy_acknowledgments WHERE worker_user_id=? AND policy_version=?");
$workerReceipts->execute([$ids['worker'],$v2]);
checkCancellation((int)$workerReceipts->fetchColumn()===1,'worker receipt remains unique per version');

class RejectOutboxPDO extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query,'INSERT INTO booking_notification_outbox')) {
            throw new RuntimeException('Synthetic outbox enqueue fault.');
        }
        return parent::prepare($query,$options);
    }
}
$enqueueFailure=$make('accepted',$v1,$bookingAt);
$broken=new RejectOutboxPDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
verifiedCancellationTestConnection($broken);
try {
    (new BookingService($broken,$ids['customer'],'customer'))->changeCancellation($enqueueFailure,'cancel_now',keyForCancellation(['reason'=>'Synthetic enqueue fault']));
    throw new LogicException('Outbox failure should have rolled back.');
} catch (RuntimeException $e) {
    if ($e->getMessage()!=='Synthetic outbox enqueue fault.') throw $e;
}
checkCancellation($lookup($enqueueFailure)['status']==='accepted' && !$caseRow($enqueueFailure),'outbox enqueue failure rolls back booking and case');

$retryKey='synthetic:retry:' . $suffix;
$pdo->beginTransaction();
BookingCancellation::enqueue($pdo,2147483647,'Synthetic delivery test','Retry after recipient fault','booking',$retryKey);
$pdo->commit();
$retryRead=$pdo->prepare('SELECT * FROM booking_notification_outbox WHERE dedupe_key=?');
$result=deliverBookingNotificationOutbox($pdo);
$retryRead->execute([$retryKey]); $retryRow=$retryRead->fetch();
checkCancellation($result['failures']===1 && (int)$retryRow['attempts']===1 && $retryRow['delivered_at']===null
    && $retryRow['next_attempt_at']>$retryRow['created_at'],'failed delivery retains intent and schedules backoff');
$pdo->prepare('UPDATE booking_notification_outbox SET recipient_id=?,next_attempt_at=UTC_TIMESTAMP(3) WHERE id=?')->execute([$ids['customer'],$retryRow['id']]);
deliverBookingNotificationOutbox($pdo);
deliverBookingNotificationOutbox($pdo);
$notice=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE dedupe_key=?');
$notice->execute([$retryKey]); $retryRead->execute([$retryKey]);
checkCancellation((int)$notice->fetchColumn()===1 && $retryRead->fetch()['delivered_at']!==null,'outbox retry delivers exactly one in-app notification');

class InterruptedDeliveryPDO extends PDO
{
    public bool $interrupt = true;
    public function commit(): bool
    {
        if ($this->interrupt) {
            $this->interrupt = false;
            throw new RuntimeException('Synthetic interruption before commit.');
        }
        return parent::commit();
    }
}
$interruptKey='synthetic:interrupted:' . $suffix;
$pdo->beginTransaction();
BookingCancellation::enqueue($pdo,$ids['customer'],'Synthetic interruption test','Persist after retry','booking',$interruptKey);
$pdo->commit();
$interrupted=new InterruptedDeliveryPDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
verifiedCancellationTestConnection($interrupted);
deliverBookingNotificationOutbox($interrupted);
$notice->execute([$interruptKey]); $retryRead->execute([$interruptKey]);
checkCancellation((int)$notice->fetchColumn()===0 && $retryRead->fetch()['delivered_at']===null,'interrupted delivery rolls back both the notice and delivery mark');
$pdo->prepare('UPDATE booking_notification_outbox SET next_attempt_at=UTC_TIMESTAMP(3) WHERE dedupe_key=?')->execute([$interruptKey]);
deliverBookingNotificationOutbox($pdo);
$notice->execute([$interruptKey]);
checkCancellation((int)$notice->fetchColumn()===1,'interrupted delivery recovers on retry');

// A failure to save one outbox row's backoff must not prevent a later delivery.
class FailingRetryRecordPDO extends PDO
{
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        if (str_contains($query,"last_error='delivery_failed'")) {
            $query = str_replace('attempts=LEAST(attempts+1,1000000)', 'attempts=NULL', $query);
        }
        return parent::prepare($query,$options);
    }
}
function testCancellationFaultConnection(string $class): PDO {
    $pdo=new $class('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    verifiedCancellationTestConnection($pdo);
    return $pdo;
}
$badKey='synthetic:retry-bookkeeping:' . $suffix;
$goodKey='synthetic:next-after-retry:' . $suffix;
$pdo->beginTransaction();
BookingCancellation::enqueue($pdo,2147483647,'Synthetic failed notice','Test retry write failure','booking',$badKey);
BookingCancellation::enqueue($pdo,$ids['customer'],'Synthetic next notice','Test continuation','booking',$goodKey);
$pdo->commit();
$result=deliverBookingNotificationOutbox(testCancellationFaultConnection(FailingRetryRecordPDO::class));
$notice->execute([$goodKey]);
$retryRead->execute([$badKey]); $failed=$retryRead->fetch();
checkCancellation($result['retry_record_failures']===1 && (int)$notice->fetchColumn()===1
    && $failed['delivered_at']===null,'a failed outbox backoff write leaves its row pending and does not block the next notice');
$pdo->prepare('UPDATE booking_notification_outbox SET recipient_id=?,next_attempt_at=UTC_TIMESTAMP(3) WHERE id=?')
    ->execute([$ids['customer'],$failed['id']]);
deliverBookingNotificationOutbox($pdo);

$manual=$make('arrived',$v1,date('Y-m-d H:i:s'),true);
$customer->changeCancellation($manual,'request_cancellation',keyForCancellation(['reason'=>'Synthetic arrived recovery hold']));
checkCancellation(rejectsCancellation(fn()=>$worker->requestManualArrival($manual,'Synthetic manual recovery request','Synthetic GPS outage'),BookingCancellation::HOLD),
    'manual arrival recovery cannot create a request during a cancellation hold');
$manualRequests=$pdo->prepare('SELECT COUNT(*) FROM booking_arrival_requests WHERE booking_id=?');
$manualRequests->execute([$manual]);
checkCancellation((int)$manualRequests->fetchColumn()===0,'blocked recovery leaves no arrival request');

if (!BookingCancellation::policy($pdo,'0')) {
    $text='Synthetic policy with a numeric version label';
    $pdo->prepare('INSERT INTO booking_cancellation_policies VALUES (?,?,?,?,UTC_TIMESTAMP(3))')
        ->execute(['0','Synthetic numeric version',$text,hash('sha256',$text)]);
}
$zeroPolicyBooking=$make('arrived','0',date('Y-m-d H:i:s'),true);
$customer->changeCancellation($zeroPolicyBooking,'request_cancellation',keyForCancellation(['reason'=>'Synthetic numeric-version hold']));
checkCancellation(rejectsCancellation(fn()=>$worker->requestManualArrival($zeroPolicyBooking,'Synthetic manual recovery request','Synthetic GPS outage'),BookingCancellation::HOLD),
    'the valid string version zero remains governed and enforces the hold');

$concurrent=$make('pending',$v2,date('Y-m-d 10:00:00',strtotime('+13 days')));
$children=[];
foreach (['worker','customer'] as $role) {
    $process=proc_open([PHP_BINARY,'-d','auto_prepend_file='.getenv('FIXITPRO_TEST_BOOTSTRAP'),__FILE__,'booking-race',
        (string)$concurrent,(string)$ids[$role],$role],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fclose($pipes[0]); $children[]=[$process,$pipes];
}
$results=[];
foreach ($children as [$process,$pipes]) {
    $results[]=trim(stream_get_contents($pipes[1]));
    $stderr=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process)!==0 || $stderr!=='') throw new RuntimeException('Booking/cancellation race subprocess failed.');
}
checkCancellation(in_array($results[0],['accepted','conflict'],true) && $results[1]==='cancelled'
    && $lookup($concurrent)['status']==='cancelled' && $caseRow($concurrent)['resolution']==='cancelled',
    'competing acceptance and cancellation serialize to one consistent cancellation');

if (in_array('--bulk',$argv,true)) {
    $backdated=BookingCancellation::now()->modify('-3 days');
    $customer->clock=$backdated;
    $idsDue=[];
    for ($index=0;$index<105;$index++) {
        $id=$make('accepted',$v1,date('Y-m-d H:i:s'),true);
        $customer->changeCancellation($id,'request_cancellation',keyForCancellation(['reason'=>'Synthetic backlog fixture']));
        $idsDue[]=(int)$caseRow($id)['id'];
    }
    $customer->clock=null;
    $fault=testCancellationFaultConnection(RejectOutboxPDO::class);
    $stages=runBookingCliStages($fault,[
        'legacy'=>static function(): array {throw new RuntimeException('Synthetic legacy task failure.');},
        'escalation'=>'escalateBookingCancellationCases',
        'outbox'=>'deliverBookingNotificationOutbox',
    ]);
    checkCancellation($stages['status']==='failed' && $stages['stages']['legacy']['status']==='failed'
        && $stages['stages']['escalation']['failures']===100 && $stages['stages']['outbox']['delivered']>0,
        'legacy and escalation failures leave delivery running and produce an unhealthy stage result');
    $status=escalateBookingCancellationCases($pdo);
    $retryCount=$pdo->query('SELECT COUNT(*) FROM booking_cancellation_cases WHERE escalation_attempts=1
        AND state=\'pending_counterparty\' AND escalation_retry_at>UTC_TIMESTAMP(3) AND id IN ('.implode(',',$idsDue).')')->fetchColumn();
    checkCancellation($status['escalated']===5 && (int)$retryCount===100,'backoff lets five newer due cases through a 100-row failing front batch');
    $pdo->exec('UPDATE booking_cancellation_cases SET escalation_retry_at=UTC_TIMESTAMP(3)
        WHERE state=\'pending_counterparty\' AND id IN ('.implode(',',$idsDue).')');
    $status=escalateBookingCancellationCases($pdo);
    checkCancellation($status['escalated']===100,'a later scheduler run catches up all previously failing cases');
}

if (in_array('--browser-fixtures',$argv,true)) {
    writeCancellationBrowserFixtures($pdo,$ids,$category,$suffix,$make,$lookup,$v1,$v2,$due,$dueCase);
}
echo "Cancellation integration checks finished for " . DB_NAME . PHP_EOL;
