<?php
ob_start();
require_once __DIR__.'/test_guard.php';
require_once __DIR__.'/legacy_test_isolation.php';
legacyTestSessions('isolation35');
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/classes/BookingService.php';
$pdo=getDB();
if ($pdo->query('SELECT DATABASE()')->fetchColumn()!==getenv('DB_NAME') || !str_ends_with(DB_NAME,'_test')) throw new RuntimeException('Wrong database');

function trackingRow(PDO $pdo,int $id): array { $q=$pdo->prepare('SELECT * FROM bookings WHERE id=?');$q->execute([$id]);return $q->fetch(); }
if (($argv[1]??'')==='control') {
    $f=json_decode(stream_get_contents(STDIN),true);
    $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND email LIKE 'isolation35-%-browser@example.test'");$q->execute([$f['worker']]);
    if (!$q->fetchColumn()) throw new RuntimeException('Synthetic worker required');
    if ($f['action']==='stale') $pdo->prepare('UPDATE worker_locations SET updated_at=DATE_SUB(NOW(),INTERVAL 61 SECOND) WHERE worker_id=? AND booking_id=?')->execute([$f['worker'],$f['a']]);
    if ($f['action']==='end_a') (new BookingService($pdo,(int)$f['admin'],'admin'))->cancel(trackingRow($pdo,(int)$f['a']),'Synthetic browser termination');
    if ($f['action']==='start_b') (new BookingService($pdo,(int)$f['worker'],'worker'))->startTravel((int)$f['b']);
    echo json_encode(['a_status'=>trackingRow($pdo,(int)$f['a'])['status'],'b_status'=>trackingRow($pdo,(int)$f['b'])['status']]);exit;
}
$checks=0;
function tcheck(bool $ok,string $label): void { global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;echo "PASS: $label\n"; }
function treject(callable $fn): bool { try{$fn();return false;}catch(DomainException $e){return true;} }
$baselineRows=legacyTestSnapshot($pdo);$baselineTriggers=legacyTestTriggers($pdo);$cleaned=false;
$tag=bin2hex(random_bytes(5));$ids=[];
register_shutdown_function(static function()use($pdo,$tag,$baselineRows,$baselineTriggers,&$cleaned){if(!$cleaned)legacyTestCleanup($pdo,'isolation35',$tag,$baselineRows,$baselineTriggers);});
foreach (['worker'=>'worker','other_worker'=>'worker','a'=>'customer','b'=>'customer','stranger'=>'customer','admin'=>'admin'] as $key=>$role) {
    $pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')->execute(['Isolation Synthetic '.ucfirst($key),"isolation35-$tag-$key@example.test",password_hash('SyntheticPass123!',PASSWORD_DEFAULT),$role]);$ids[$key]=(int)$pdo->lastInsertId();
    if ($role==='worker') $pdo->prepare('INSERT INTO worker_profiles(user_id,is_available,hourly_rate) VALUES (?,1,500)')->execute([$ids[$key]]);
}
$cat=(int)$pdo->query('SELECT id FROM categories WHERE is_active=1 LIMIT 1')->fetchColumn();
$make=function(int $customer,int $worker,string $scheduled,string $status='accepted')use($pdo,$cat):int {
    $pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,status,address,lat,lng,destination_confirmed,hourly_rate_snapshot,minimum_billable_hours_snapshot,estimated_duration_hours,estimated_labor_cost,pricing_method) VALUES (?,?,?,?,?,'Synthetic service destination',10.6765,122.9509,1,500,2,2,1000,'hourly')")->execute([$customer,$worker,$cat,$scheduled,$status]);return(int)$pdo->lastInsertId();
};
$today=date('Y-m-d');$a=$make($ids['a'],$ids['worker'],$today.' 08:00:00');$b=$make($ids['b'],$ids['worker'],$today.' 15:00:00');
$future=[];for($i=1;$i<=3;$i++)$future[]=$make($ids['b'],$ids['worker'],date('Y-m-d 10:00:00',strtotime("+$i days")));
$other=$make($ids['b'],$ids['other_worker'],$today.' 10:00:00');
$worker=new BookingService($pdo,$ids['worker'],'worker');$admin=new BookingService($pdo,$ids['admin'],'admin');
$sessions=[];$tokens=[];
session_write_close();
foreach (['w1'=>'worker','w2'=>'worker','a'=>'a','b'=>'b','stranger'=>'stranger','other'=>'other_worker','admin'=>'admin']as$key=>$who) {
    session_id(bin2hex(random_bytes(16)));session_start();$tokens[$key]=bin2hex(random_bytes(32));
    $_SESSION=['user_id'=>$ids[$who],'user_role'=>in_array($who,['worker','other_worker'],true)?'worker':($who==='admin'?'admin':'customer'),'csrf_token'=>$tokens[$key]];
    $sessions[$key]=session_id();session_write_close();
}
function newPort(): int {$socket=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);return $port;}
function handle35(string $base,string $path,?string $sid=null,?array $payload=null,bool $json=false) {
    $c=curl_init($base.$path);$headers=['Accept: application/json'];if($json)$headers[]='Content-Type: application/json';
    curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>$headers]);
    if($sid)curl_setopt($c,CURLOPT_COOKIE,session_name().'='.$sid);
    if($payload!==null)curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$json?json_encode($payload):http_build_query($payload)]);
    return $c;
}
function request35($c): array {$body=curl_exec($c);if($body===false)throw new RuntimeException('Synthetic HTTP request failed');$status=(int)curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);return[$status,json_decode($body,true),$body];}
$servers=[];$bases=[];$logs=[];
try {
    for($i=0;$i<2;$i++) {
        $port=newPort();$log=tmpfile();$logs[]=$log;
        $server=proc_open([PHP_BINARY,'-d','auto_prepend_file='.__DIR__.'/test_http_guard.php','-S','127.0.0.1:'.$port,'-t',dirname(__DIR__)],[0=>['pipe','r'],1=>$log,2=>$log],$pipes,dirname(__DIR__));fclose($pipes[0]);$servers[]=$server;$bases[]='http://127.0.0.1:'.$port;
        $ready=false;for($n=0;$n<50;$n++){$s=@fsockopen('127.0.0.1',$port,$errno,$error,.1);if($s){fclose($s);$ready=true;break;}usleep(50000);}tcheck($ready,'isolated HTTP server ready');
    }
    $post=function(int $booking,string $session='w1')use($sessions,$tokens):array{return['action'=>'start_travel','id'=>$booking,'csrf_token'=>$tokens[$session]];};
    // Hold the profile barrier until BOTH independent HTTP requests are waiting for it.
    $pdo->beginTransaction();$pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE')->execute([$ids['worker']]);
    $multi=curl_multi_init();$handles=[];
    foreach ([[$a,'w1'],[$b,'w2']]as$i=>[$bid,$sid]){$c=handle35($bases[$i],'/api/booking.php',$sessions[$sid],$post($bid,$sid));curl_multi_add_handle($multi,$c);$handles[]=$c;}
    $bothWaiting=false;$running=0;
    for($i=0;$i<150;$i++){
        curl_multi_exec($multi,$running);
        $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB=? AND INFO LIKE 'SELECT id FROM worker_profiles WHERE user_id=%FOR UPDATE%'");$q->execute([DB_NAME]);
        if((int)$q->fetchColumn()>=2){$bothWaiting=true;break;}usleep(20000);
    }
    $pdo->commit();tcheck($bothWaiting,'two different HTTP requests simultaneously reached the profile-lock barrier');
    do {curl_multi_exec($multi,$running);if($running)curl_multi_select($multi,.1);}while($running);
    foreach($handles as$c){tcheck((int)curl_getinfo($c,CURLINFO_HTTP_CODE)===302,'concurrent controller returns safe redirect');curl_multi_remove_handle($multi,$c);curl_close($c);}curl_multi_close($multi);
    $ar=trackingRow($pdo,$a);$br=trackingRow($pdo,$b);$winner=!empty($ar['travel_started_at_ms'])?$a:$b;$loser=$winner===$a?$b:$a;
    tcheck(count(ActiveJobPolicy::sessions($pdo,$ids['worker']))===1,'concurrent starts produce one active session');
    tcheck($ar['status']==='accepted'&&$br['status']==='accepted','both bookings remain accepted; no cancellation/reassignment');
    tcheck(empty(trackingRow($pdo,$loser)['travel_started_at_ms']),'losing request cannot start travel');
    tcheck((int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id IN ($a,$b)")->fetchColumn()===1,'one travel history event for concurrent starts');
    $q=$pdo->prepare("SELECT COUNT(*) FROM notifications WHERE dedupe_key IN (?,?)");$q->execute(['booking:'.$a.':travel_started:'.$ids['a'],'booking:'.$b.':travel_started:'.$ids['b']]);tcheck((int)$q->fetchColumn()===1,'one en-route notification');
    tcheck(treject(fn()=>$worker->startTravel($loser)),'second booking travel rejected');tcheck(treject(fn()=>$worker->startTravel($winner)),'duplicate travel rejected');
    foreach($future as$id)tcheck(trackingRow($pdo,$id)['status']==='accepted'&&empty(trackingRow($pdo,$id)['travel_started_at']),'future accepted booking preserved');
    // End the winning session through the actual lifecycle, then authorize A explicitly.
    $admin->cancel(trackingRow($pdo,$winner),'Synthetic concurrency case finished');
    tcheck($worker->startTravel($loser)==='en_route','ending active booking frees the next eligible booking');
    $admin->cancel(trackingRow($pdo,$loser),'Synthetic sequential case finished');
    $a=$make($ids['a'],$ids['worker'],$today.' 10:00:00');$b=$make($ids['b'],$ids['worker'],$today.' 16:00:00');$worker->startTravel($a);
    $row=trackingRow($pdo,$a);$sessionMs=(int)$row['travel_started_at_ms'];
    $gps=function(int $bid,?int $stamp=null)use($tokens,$sessionMs):array{return['booking_id'=>$bid,'travel_started_at_ms'=>$stamp??$sessionMs,'lat'=>10.6765,'lng'=>122.9509,'accuracy'=>10,'timestamp'=>(int)floor(microtime(true)*1000),'csrf_token'=>$tokens['w1']];};
    $geo=function(array $body,string $sid='w1')use($bases,$sessions):array{return request35(handle35($bases[0],'/api/geofence.php',$sessions[$sid],$body,true));};
    $get=function(int $bid,?string $sid='a')use($bases,$sessions):array{return request35(handle35($bases[0],'/api/geofence.php?booking_id='.$bid,$sid===null?null:$sessions[$sid]));};
    tcheck($geo($gps($a))[1]['success']??false,'authorized Booking A GPS upload accepted');
    $loc=$pdo->prepare('SELECT * FROM worker_locations WHERE worker_id=?');$loc->execute([$ids['worker']]);$before=$loc->fetch();
    tcheck((int)$before['booking_id']===$a&&(float)$before['accuracy_m']===10.0&&(int)$before['fix_timestamp_ms']>= $sessionMs,'coordinates, accuracy, timestamp and booking provenance stored together');
    foreach([[$b,$sessionMs],[$other,$sessionMs],[$a,$sessionMs-1]]as[$bid,$stamp]){[$status,$reply]=$geo($gps($bid,$stamp));tcheck($status===409&&!empty($reply['stop_tracking']),'forged or stale-tab booking/session upload rejected');$loc->execute([$ids['worker']]);tcheck($loc->fetch()===$before,'rejected write leaves the complete latest fix unchanged');}
    $presence=$gps($a);unset($presence['booking_id'],$presence['travel_started_at_ms']);tcheck($geo($presence)[0]===422,'unbound presence cannot replace an active booking fix');
    $missing=$gps($a);unset($missing['travel_started_at_ms']);tcheck($geo($missing)[0]===422,'legacy uploader without expected travel session rejected');
    [$status,$reply]=$get($a);tcheck($status===200&&$reply['state']==='live'&&isset($reply['lat'],$reply['lng']),'Customer A reads fresh authorized A coordinates');
    tcheck($get($a,'b')[0]===403,'Customer B cannot request A tracking');tcheck($get($a,'stranger')[0]===403,'unrelated customer cannot request A tracking');tcheck($get($a,null)[0]===401,'anonymous tracking rejected');tcheck($get($a,'admin')[0]===403,'noncustomer cannot use customer tracking endpoint');
    $reply=$get($b,'b')[1];tcheck(!isset($reply['lat'],$reply['lng'])&&$reply['state']==='tracking_ended','Customer B own accepted booking never reveals A GPS');
    $pdo->prepare('UPDATE worker_locations SET booking_id=NULL WHERE worker_id=?')->execute([$ids['worker']]);$reply=$get($a)[1];tcheck($reply['state']==='waiting_for_location'&&!isset($reply['lat'],$reply['lng']),'legacy NULL provenance cannot masquerade as A');
    $pdo->prepare('UPDATE worker_locations SET booking_id=? WHERE worker_id=?')->execute([$b,$ids['worker']]);tcheck(!isset($get($a)[1]['lat']),'different booking fix cannot be used for A');
    $pdo->prepare('UPDATE worker_locations SET booking_id=?,updated_at=DATE_SUB(NOW(),INTERVAL 61 SECOND) WHERE worker_id=?')->execute([$a,$ids['worker']]);$reply=$get($a)[1];tcheck(in_array($reply['state'],['stale','waiting_for_location'],true)&&!isset($reply['lat'],$reply['lng']),'stale receipt returns no coordinates');
    $pdo->prepare('UPDATE worker_locations SET updated_at=NOW(),fix_timestamp_ms=?,accuracy_m=51 WHERE worker_id=?')->execute([(int)floor(microtime(true)*1000),$ids['worker']]);$reply=$get($a)[1];tcheck($reply['state']==='stale'&&!isset($reply['lat'],$reply['lng']),'poor-accuracy stored GPS returns no coordinates');
    $pdo->prepare('UPDATE worker_locations SET accuracy_m=10,fix_timestamp_ms=? WHERE worker_id=?')->execute([$sessionMs-1,$ids['worker']]);tcheck(!isset($get($a)[1]['lat']),'old-session fix timestamp cannot disclose coordinates');
    $pdo->prepare('UPDATE worker_locations SET fix_timestamp_ms=? WHERE worker_id=?')->execute([(int)floor(microtime(true)*1000),$ids['worker']]);
    $pdo->prepare('UPDATE bookings SET proposed_time=DATE_ADD(NOW(),INTERVAL 1 DAY) WHERE id=?')->execute([$a]);tcheck(!isset($get($a)[1]['lat']),'unresolved proposal disables location sharing');$pdo->prepare('UPDATE bookings SET proposed_time=NULL WHERE id=?')->execute([$a]);
    foreach(['arrived','in_progress']as$state){$pdo->prepare('UPDATE bookings SET status=? WHERE id=?')->execute([$state,$a]);tcheck(treject(fn()=>$worker->startTravel($b)),$state.' occupies worker');tcheck(!isset($get($a)[1]['lat']),$state.' ends customer travel GPS');$pdo->prepare("UPDATE bookings SET status='accepted' WHERE id=?")->execute([$a]);}
    // A legacy conflicting active record must fail closed without being auto-repaired.
    $pdo->prepare('UPDATE bookings SET travel_started_at=NOW(),travel_started_at_ms=? WHERE id=?')->execute([(int)floor(microtime(true)*1000),$b]);tcheck(!isset($get($a)[1]['lat']),'legacy conflicting active records disable GPS disclosure');tcheck($geo($gps($a))[0]===409,'legacy conflicting sessions cannot upload GPS');
    $admin->cancel(trackingRow($pdo,$b),'Synthetic legacy conflict resolved');
    $pdo->prepare('UPDATE worker_locations SET booking_id=? WHERE worker_id=?')->execute([$a,$ids['worker']]);tcheck(BookingService::hasRecentLocationNearBooking($pdo,trackingRow($pdo,$a)),'same-session GPS remains valid no-show evidence');
    $pdo->prepare('UPDATE worker_locations SET booking_id=? WHERE worker_id=?')->execute([$b,$ids['worker']]);tcheck(!BookingService::hasRecentLocationNearBooking($pdo,trackingRow($pdo,$a)),'another booking location cannot become A no-show evidence');
    $admin->cancel(trackingRow($pdo,$a),'Synthetic A ended');tcheck($geo($gps($a))[0]===409,'terminated stale tab upload rejected');tcheck(!isset($get($a)[1]['lat']),'terminated booking never exposes retained GPS');
    $loc->execute([$ids['worker']]);$retained=$loc->fetch();$presence['timestamp']=(int)floor(microtime(true)*1000);tcheck($geo($presence)[0]===422,'online availability alone cannot upload GPS without travel');$loc->execute([$ids['worker']]);tcheck($loc->fetch()===$retained,'denied idle presence leaves retained GPS unchanged');
    foreach(['pending','cancelled','completed','declined','overdue']as$state){$id=$make($ids['a'],$ids['worker'],$today.' 10:00:00',$state);tcheck(treject(fn()=>$worker->startTravel($id)),'ineligible '.$state.' cannot start tracking');tcheck($geo($gps($id))[0]===409,'ineligible '.$state.' GPS upload rejected');}
    $c=$make($ids['a'],$ids['worker'],$today.' 12:00:00');$worker->startTravel($c);
    require_once __DIR__.'/arrival_fixture.php';confirmSyntheticArrival($pdo,$worker,$c);$worker->start(trackingRow($pdo,$c));
    $proof=tempnam(sys_get_temp_dir(),'isolation35-proof-');file_put_contents($proof,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII='));
    tcheck($worker->complete(trackingRow($pdo,$c),['name'=>'synthetic.png','tmp_name'=>$proof,'size'=>filesize($proof),'error'=>UPLOAD_ERR_OK])==='completed','actual verified-arrival/work/completion lifecycle succeeds');
    $d=$make($ids['b'],$ids['worker'],$today.' 16:00:00');tcheck($worker->startTravel($d)==='en_route','completed job releases worker for explicit next travel');
    $next=$gps($d,(int)trackingRow($pdo,$d)['travel_started_at_ms']);$next['lat']=10.677;$next['lng']=122.951;$next['accuracy']=20;
    tcheck($geo($next)[1]['success']??false,'new booking receives its own GPS update');$loc->execute([$ids['worker']]);$replacement=$loc->fetch();
    tcheck((int)$replacement['booking_id']===$d&&(float)$replacement['lat']===10.677&&(float)$replacement['lng']===122.951&&(float)$replacement['accuracy_m']===20.0&&(int)$replacement['fix_timestamp_ms']===$next['timestamp'],'new booking atomically replaces all previous location fields and provenance');
    tcheck(!isset($get($a)[1]['lat'])&&isset($get($d,'b')[1]['lat']),'next booking GPS belongs only to its current customer');
    $pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$ids['worker']]);tcheck($geo($gps($d,(int)trackingRow($pdo,$d)['travel_started_at_ms']))[0]===401&&!isset($get($d,'b')[1]['lat']),'suspended worker cannot upload or expose retained GPS');$pdo->prepare('UPDATE users SET is_active=1 WHERE id=?')->execute([$ids['worker']]);
    $locationHeader='';$cancelHandle=handle35($bases[0],'/api/booking.php',$sessions['w2'],['action'=>'cancel','id'=>$d,'reason'=>'Synthetic explicit cancellation','csrf_token'=>$tokens['w2']]);
    curl_setopt($cancelHandle,CURLOPT_HEADERFUNCTION,static function($handle,string $line)use(&$locationHeader):int{if(stripos($line,'Location:')===0)$locationHeader=trim(substr($line,9));return strlen($line);});
    tcheck(request35($cancelHandle)[0]===302&&str_contains($locationHeader,'booking_id='.$d)&&trackingRow($pdo,$d)['status']==='cancelled','worker action redirects retain the ended booking instead of selecting another GPS session');
    $pdo->prepare('UPDATE bookings SET travel_started_at_ms=12345 WHERE id=?')->execute([$other]);$otherWorker=new BookingService($pdo,$ids['other_worker'],'worker');
    tcheck(treject(fn()=>$otherWorker->startTravel($other))&&(int)trackingRow($pdo,$other)['travel_started_at_ms']===12345,'incomplete legacy travel occupies worker and cannot be silently restarted');
    // Private browser fixtures use their own worker and fresh accounts already synthetic above.
    if(getenv('TRACKING35_FIXTURE_FILE')) {
        $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,'worker',1,1,NOW())")->execute(['Isolation Browser Worker',"isolation35-$tag-browser@example.test",password_hash('SyntheticPass123!',PASSWORD_DEFAULT)]);$wid=(int)$pdo->lastInsertId();$pdo->prepare('INSERT INTO worker_profiles(user_id,is_available) VALUES (?,1)')->execute([$wid]);
        $ba=$make($ids['a'],$wid,$today.' 10:00:00');$bb=$make($ids['b'],$wid,$today.' 16:00:00');$bf=$make($ids['b'],$wid,date('Y-m-d 10:00:00',strtotime('+1 day')));(new BookingService($pdo,$wid,'worker'))->startTravel($ba);
        session_id(bin2hex(random_bytes(16)));session_start();$_SESSION=['user_id'=>$wid,'user_role'=>'worker','csrf_token'=>bin2hex(random_bytes(32))];$sid=session_id();session_write_close();
        file_put_contents(getenv('TRACKING35_FIXTURE_FILE'),json_encode(['worker'=>$wid,'a'=>$ba,'b'=>$bb,'future'=>$bf,'admin'=>$ids['admin'],'worker_sid'=>$sid,'customer_a_sid'=>$sessions['a'],'customer_b_sid'=>$sessions['b']]));
    }
    echo "All $checks tracking isolation checks passed on ".DB_NAME.".\n";
} finally {
    if($pdo->inTransaction())$pdo->rollBack();foreach($servers as$server)proc_terminate($server);foreach($logs as$log)fclose($log);
}
$cleaned=true;legacyTestCleanup($pdo,'isolation35',$tag,$baselineRows,$baselineTriggers);
