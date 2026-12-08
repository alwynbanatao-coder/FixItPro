<?php
ob_start();
require_once __DIR__.'/test_guard.php';
require_once __DIR__.'/legacy_test_isolation.php';
legacyTestSessions('realtime36');
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/classes/BookingService.php';
$pdo=getDB();
if ($pdo->query('SELECT DATABASE()')->fetchColumn()!==getenv('DB_NAME') || !str_ends_with(DB_NAME,'_test')) throw new RuntimeException('Wrong database');
function realtimeRow(PDO $pdo,int $id): array {$q=$pdo->prepare('SELECT * FROM bookings WHERE id=?');$q->execute([$id]);return $q->fetch();}
function realtimeFixture(PDO $pdo,string $tag): array {
    $f=[];$f['tag']=$tag;
    foreach(['worker','customer','stranger']as$role){$actual=$role==='stranger'?'customer':$role;$pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')->execute(['Realtime Synthetic '.ucfirst($role),"realtime36-$tag-$role@example.test",password_hash('SyntheticPass123!',PASSWORD_DEFAULT),$actual]);$f[$role]=(int)$pdo->lastInsertId();}
    $pdo->prepare("UPDATE users SET phone='09171234567',address='Synthetic Lacson Street',default_barangay='Barangay 1',default_landmark='Near synthetic landmark',default_lat=10.6765,default_lng=122.9509 WHERE id=?")->execute([$f['customer']]);
    require_once __DIR__.'/../includes/customer_declarations.php';
    saveCustomerDeclarations($pdo,$f['customer'],['adult_declared'=>true,'terms_accepted'=>true,'safety_accepted'=>true]);
    $pdo->prepare("INSERT INTO worker_profiles(user_id,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,bio,experience_years,resume_completed_at,safety_pledge_agreed_at) VALUES (?,500,2,1,1,'Synthetic tracking worker introduction.',2,NOW(),NOW())")->execute([$f['worker']]);$profile=(int)$pdo->lastInsertId();$category=(int)$pdo->query("SELECT id FROM categories WHERE is_active=1 AND eligibility_tier='general' ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO worker_services(worker_id,category_id,status,declared_skills,declared_tools,safety_pledged_at,hourly_rate) VALUES (?,?,'eligible','Synthetic cleaning skills','Synthetic cleaning tools',NOW(),500)")->execute([$profile,$category]);
    for($day=0;$day<7;$day++)$pdo->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00:00','19:00:00')")->execute([$profile,$day]);
    $result=(new BookingService($pdo,$f['customer'],'customer'))->createBooking($f['customer'],$f['worker'],$category,date('Y-m-d',strtotime('+1 day')).' 15:00:00','Synthetic real-time tracking workflow test','Synthetic realtime service destination',10.6765,122.9509,null,false,2,true);
    $f['booking']=(int)$result['booking_id'];
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    foreach(['worker','customer','stranger']as$role){session_id(bin2hex(random_bytes(16)));session_start();$f[$role.'_csrf']=bin2hex(random_bytes(32));$_SESSION=['user_id'=>$f[$role],'user_role'=>$role==='stranger'?'customer':$role,'csrf_token'=>$f[$role.'_csrf']];$f[$role.'_sid']=session_id();session_write_close();}
    return $f;
}
function scheduledDayFixture(PDO $pdo,array $f): void {
    // Advance only this new synthetic booking to its scheduled Manila work date.
    // Creation and acceptance already used their real validators. Avoid waiting overnight.
    // This is test setup, not an application rescheduling operation or clock override.
    $pdo->prepare('UPDATE bookings SET scheduled_at=? WHERE id=? AND worker_id=? AND status=\'accepted\' AND travel_started_at IS NULL')->execute([date('Y-m-d').' 15:00:00',$f['booking'],$f['worker']]);
}
if(($argv[1]??'')==='prepare'){
    if(!getenv('REALTIME36_FIXTURE_FILE'))throw new RuntimeException('Private fixture path required');
    $f=realtimeFixture($pdo,bin2hex(random_bytes(5)));file_put_contents(getenv('REALTIME36_FIXTURE_FILE'),json_encode($f));echo 'Synthetic pending browser booking created; private sessions saved outside web root.'.PHP_EOL;exit;
}
if(($argv[1]??'')==='control'){
    $f=json_decode(stream_get_contents(STDIN),true);$q=$pdo->prepare("SELECT b.id FROM bookings b JOIN users u ON u.id=b.worker_id WHERE b.id=? AND b.worker_id=? AND u.email LIKE 'realtime36-%-worker@example.test'");$q->execute([$f['booking'],$f['worker']]);if(!$q->fetchColumn())throw new RuntimeException('Synthetic booking required');
    if($f['action']==='schedule_today')scheduledDayFixture($pdo,$f);
    if($f['action']==='stale'){
        $pdo->beginTransaction();$pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE')->execute([$f['worker']]);$q=$pdo->prepare('SELECT * FROM bookings WHERE id=? FOR UPDATE');$q->execute([$f['booking']]);$b=$q->fetch();$old=(int)floor(microtime(true)*1000)-61000;
        if($old<(int)$b['travel_started_at_ms'])throw new RuntimeException('Wait until the synthetic session is old enough for a valid stale fix.');
        $pdo->prepare('UPDATE worker_locations SET updated_at=DATE_SUB(NOW(),INTERVAL 61 SECOND),fix_timestamp_ms=? WHERE worker_id=? AND booking_id=?')->execute([$old,$f['worker'],$f['booking']]);$pdo->commit();
    }
    $b=realtimeRow($pdo,(int)$f['booking']);echo json_encode(['status'=>$b['status'],'travel_started_at_ms'=>$b['travel_started_at_ms']===null?null:(int)$b['travel_started_at_ms']]);exit;
}
$checks=0;function rtcheck(bool $ok,string $label): void {global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;echo "PASS: $label\n";}
$baselineRows=legacyTestSnapshot($pdo);$baselineTriggers=legacyTestTriggers($pdo);$cleaned=false;
$fixtureTag=bin2hex(random_bytes(5));
register_shutdown_function(static function()use($pdo,$fixtureTag,$baselineRows,$baselineTriggers,&$cleaned){if(!$cleaned)legacyTestCleanup($pdo,'realtime36',$fixtureTag,$baselineRows,$baselineTriggers);});
$f=realtimeFixture($pdo,$fixtureTag);$worker=new BookingService($pdo,$f['worker'],'worker');$customer=new BookingService($pdo,$f['customer'],'customer');
rtcheck(realtimeRow($pdo,$f['booking'])['status']==='pending','real booking creation passes scheduling/pricing validators');
$worker->accept(realtimeRow($pdo,$f['booking']));rtcheck(realtimeRow($pdo,$f['booking'])['status']==='accepted','worker accepts the existing valid booking');scheduledDayFixture($pdo,$f);$worker->startTravel($f['booking']);$session=(int)realtimeRow($pdo,$f['booking'])['travel_started_at_ms'];
$socket=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);$log=tmpfile();
$server=proc_open([PHP_BINARY,'-d','auto_prepend_file='.__DIR__.'/test_http_guard.php','-S','127.0.0.1:'.$port,'-t',dirname(__DIR__)],[0=>['pipe','r'],1=>$log,2=>$log],$pipes,dirname(__DIR__));fclose($pipes[0]);
try{
    $ready=false;for($i=0;$i<50;$i++){$s=@fsockopen('127.0.0.1',$port,$errno,$error,.1);if($s){fclose($s);$ready=true;break;}usleep(50000);}rtcheck($ready,'guarded isolated HTTP server ready');
    $request=function(string $role,?array $body=null)use($f,$port):array{
        $url='http://127.0.0.1:'.$port.'/api/geofence.php'.($body===null?'?booking_id='.$f['booking']:'');$c=curl_init($url);curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_COOKIE=>session_name().'='.$f[$role.'_sid'],CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json']]);if($body!==null)curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($body)]);$text=curl_exec($c);$status=(int)curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);return[$status,json_decode($text,true)];
    };
    $payload=fn()=>['booking_id'=>$f['booking'],'travel_started_at_ms'=>$session,'lat'=>10.6765,'lng'=>122.9509,'accuracy'=>10,'timestamp'=>(int)floor(microtime(true)*1000),'csrf_token'=>$f['worker_csrf']];
    rtcheck($request('worker',$payload())[1]['success']??false,'valid session-bound browser-format GPS upload succeeds');$live=$request('customer')[1];
    rtcheck($live['state']==='live'&&$live['booking_id']===$f['booking']&&$live['travel_started_at_ms']===$session,'fresh response is bound to the exact booking and session');
    rtcheck($live['valid_until_ms']===min($live['received_at_ms'],$live['fix_timestamp_ms'])+60000,'freshness deadline uses the earlier fix/receipt time');
    rtcheck(is_int($live['server_time_ms'])&&$live['server_time_ms']<=$live['valid_until_ms'],'server epoch supports client clock-skew compensation');
    rtcheck((bool)preg_match('/[+-]\d{2}:\d{2}$/D',$live['updated_at']),'last-updated timestamp has an explicit timezone');
    $pdo->prepare('UPDATE worker_profiles SET is_available=0 WHERE user_id=?')->execute([$f['worker']]);rtcheck($request('customer')[1]['state']==='live','new-job availability does not hide fresh authorized travel GPS');rtcheck((int)$pdo->query('SELECT is_available FROM worker_profiles WHERE user_id='.(int)$f['worker'])->fetchColumn()===0,'GPS does not automatically change online/offline availability');
    $pdo->prepare('UPDATE worker_profiles SET is_available=1 WHERE user_id=?')->execute([$f['worker']]);
    rtcheck($request('stranger')[0]===403,'different customer cannot obtain any tracking coordinates');
    foreach([['lat'=>91],['lng'=>181],['accuracy'=>51],['accuracy'=>0],['timestamp'=>1],['travel_started_at_ms'=>$session-1]]as$changes){$bad=array_replace($payload(),$changes);[$status,$reply]=$request('worker',$bad);rtcheck(in_array($status,[409,422],true)&&!($reply['success']??false),'invalid range/accuracy/fix/session rejected');}
    $unbound=$payload();unset($unbound['booking_id']);rtcheck($request('worker',$unbound)[0]===422,'GPS without an eligible booking is rejected even when online');
    // Controlled synthetic timestamps exercise a nearly-expired fix without real-world waiting.
    $reference=(int)floor(microtime(true)*1000);$session=$reference-120000;$stamp=date('Y-m-d H:i:s',intdiv($session,1000)).sprintf('.%03d',$session%1000);
    $pdo->prepare('UPDATE bookings SET travel_started_at=?,travel_started_at_ms=? WHERE id=?')->execute([$stamp,$session,$f['booking']]);
    $pdo->prepare('UPDATE worker_locations SET updated_at=NOW(),fix_timestamp_ms=? WHERE worker_id=?')->execute([$reference-55000,$f['worker']]);$near=$request('customer')[1];rtcheck($near['state']==='live'&&$near['valid_until_ms']-$near['server_time_ms']<=5000,'nearly-expired fix does not receive another full minute of live status');
    $pdo->prepare('UPDATE worker_locations SET fix_timestamp_ms=? WHERE worker_id=?')->execute([$reference-61000,$f['worker']]);$stale=$request('customer')[1];rtcheck($stale['state']==='stale'&&!array_key_exists('lat',$stale)&&!array_key_exists('lng',$stale),'stale fix with fresh receipt exposes no coordinates');
    $pdo->prepare('UPDATE worker_locations SET fix_timestamp_ms=?,accuracy_m=51 WHERE worker_id=?')->execute([(int)floor(microtime(true)*1000),$f['worker']]);$poor=$request('customer')[1];rtcheck($poor['state']==='stale'&&!array_key_exists('lat',$poor),'poor accuracy never appears live');
    $worker->requestManualArrival($f['booking'],'Synthetic GPS unavailable at destination','Synthetic position unavailable');$q=$pdo->prepare("SELECT id FROM booking_arrival_requests WHERE booking_id=? AND status='pending'");$q->execute([$f['booking']]);$customer->resolveManualArrival($f['booking'],(int)$q->fetchColumn(),true);
    rtcheck($request('customer')[1]['state']==='tracking_ended','authorized arrival ends live sharing');rtcheck($request('worker',$payload())[0]===409,'old worker page cannot upload after arrival');
    $worker->start(realtimeRow($pdo,$f['booking']));rtcheck($request('customer')[1]['state']==='tracking_ended','work in progress does not reactivate travel tracking');
    $proof=tempnam(sys_get_temp_dir(),'realtime36-proof-');file_put_contents($proof,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII='));$worker->complete(realtimeRow($pdo,$f['booking']),['name'=>'synthetic.png','tmp_name'=>$proof,'size'=>filesize($proof),'error'=>UPLOAD_ERR_OK]);rtcheck($request('customer')[1]['state']==='tracking_ended','completed booking cannot reactivate retained GPS');
    echo "All $checks real-time tracking integration checks passed on ".DB_NAME.".\n";
}finally{proc_terminate($server);fclose($log);if(isset($proof)&&is_file($proof))unlink($proof);}
$cleaned=true;legacyTestCleanup($pdo,'realtime36',$f['tag'],$baselineRows,$baselineTriggers);
