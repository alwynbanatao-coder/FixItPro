<?php
ob_start();
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';
require_once __DIR__ . '/../includes/worker_pending_requests.php';
$pdo=getDB();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== getenv('DB_NAME') || !str_ends_with(DB_NAME,'_test')) throw new RuntimeException('Wrong test connection');
if (($argv[1] ?? '') === 'control') {
    $input=json_decode(stream_get_contents(STDIN),true);$workerId=(int)$input['worker'];
    $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND email LIKE 'dispatch31-%' AND role='worker'");$q->execute([$workerId]);
    if(!$q->fetchColumn())throw new RuntimeException('Synthetic worker required');
    if($input['action']==='create'){
        $q=$pdo->prepare("INSERT INTO bookings (worker_id,customer_id,category_id,scheduled_at,address,lat,lng,created_at,pending_expires_at,estimated_duration_hours,estimated_labor_cost,hourly_rate_snapshot,minimum_billable_hours_snapshot,pricing_method,notes) VALUES (?,?,?,?,?,10.6765,122.9509,DATE_SUB(NOW(),INTERVAL 2 HOUR),?,2,700,350,2,'hourly','Synthetic browser dispatch request')");
        $q->execute([$workerId,(int)$input['customer'],(int)$input['category'],date('Y-m-d 08:00:00',strtotime('+'.(int)$input['day'].' days')),'Synthetic Bacolod address',date('Y-m-d H:i:s',time()+(int)$input['seconds'])]);
        echo json_encode(['id'=>(int)$pdo->lastInsertId()]);
    }else{
        if($input['action']==='deadline')$pdo->prepare('UPDATE bookings SET pending_expires_at=? WHERE id=? AND worker_id=?')->execute([date('Y-m-d H:i:s',time()+(int)$input['seconds']),(int)$input['id'],$workerId]);
        $q=$pdo->prepare('SELECT id,status,pending_expires_at FROM bookings WHERE id=? AND worker_id=?');$q->execute([(int)$input['id'],$workerId]);echo json_encode($q->fetch());
    }
    exit;
}
if (($argv[1] ?? '') === 'endpoint') {
    $input=json_decode(stream_get_contents(STDIN),true);
    $_SESSION=$input['session']; $_POST=$input['post'] ?? [];
    $_SERVER['REQUEST_METHOD']=$input['method'] ?? 'GET'; $_SERVER['REQUEST_URI']=$input['path'];
    register_shutdown_function(static function():void {
        $body=ob_get_clean(); echo json_encode(['status'=>http_response_code() ?: 200, 'data'=>json_decode($body,true), 'html'=>$body]);
    });
    require dirname(__DIR__).$input['path']; exit;
}
function dispatchEndpoint(string $path,array $session,array $post=[],string $method='GET'):array {
    $process=proc_open([PHP_BINARY,__FILE__,'endpoint'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Endpoint subprocess failed to start');
    fwrite($pipes[0],json_encode(['path'=>$path,'session'=>$session,'post'=>$post,'method'=>$method]));fclose($pipes[0]);
    $result=json_decode(stream_get_contents($pipes[1]),true);$errors=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);
    if($exit!==0 || $errors!=='' || !$result) throw new RuntimeException('Endpoint subprocess failed (response redacted)');
    return $result;
}
$checks=0;
function dispatchCheck(bool $ok,string $message):void {global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$message);++$checks;echo 'PASS: '.$message.PHP_EOL;}
function dispatchReject(callable $fn):bool {try{$fn();}catch(Exception $e){return true;}return false;}
$suffix=bin2hex(random_bytes(6));$ids=[];
foreach(['customer','worker','other','inactive','unverified'] as $label){
    $role=$label==='customer'?'customer':'worker';
    $pdo->prepare('INSERT INTO users (name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,?,?,NOW())')
        ->execute(['Dispatch '.ucfirst($label),"dispatch31-$suffix-$label@example.test",password_hash('SyntheticPass123!',PASSWORD_DEFAULT),$role,$label==='inactive'?0:1,$label==='unverified'?0:1]);
    $ids[$label]=(int)$pdo->lastInsertId();
    if($role==='worker'){
        $pdo->prepare('INSERT INTO worker_profiles (user_id,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,service_lat,service_lng) VALUES (?,350,2,1,1,10.6765,122.9509)')->execute([$ids[$label]]);
        $profile=(int)$pdo->lastInsertId();$ids[$label.'_profile']=$profile;
        for($day=0;$day<7;$day++)$pdo->prepare("INSERT INTO worker_schedule (worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00','20:00')")->execute([$profile,$day]);
    }
}
$category=(int)$pdo->query('SELECT id FROM categories WHERE is_active=1 LIMIT 1')->fetchColumn();
foreach(['worker','other','inactive','unverified']as $label)$pdo->prepare('INSERT INTO worker_services (worker_id,category_id) VALUES (?,?)')->execute([$ids[$label.'_profile'],$category]);
$token=bin2hex(random_bytes(32));$session=['user_id'=>$ids['worker'],'user_role'=>'worker','csrf_token'=>$token];
$insert=function(int $day,?int $seconds=3600,string $status='pending',int $age=600,?int $workerId=null)use($pdo,$ids,$category):int{
    $q=$pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,lat,lng,status,created_at,pending_expires_at,hourly_rate_snapshot,minimum_billable_hours_snapshot,estimated_duration_hours,estimated_labor_cost,pricing_method,notes) VALUES (?,?,?,?,?,10.6765,122.9509,?,?,?,350,2,2,700,'hourly','Synthetic dispatch request')");
    $q->execute([$ids['customer'],$workerId??$ids['worker'],$category,date('Y-m-d 08:00:00',strtotime("+$day days")),'Synthetic Bacolod address',$status,date('Y-m-d H:i:s',time()-$age),$seconds===null?null:date('Y-m-d H:i:s',time()+$seconds)]);
    return(int)$pdo->lastInsertId();
};
$poll=fn()=>dispatchEndpoint('/api/worker_dispatch.php',$session)['data'];
$row=fn(int $id)=>$pdo->query('SELECT * FROM bookings WHERE id='.$id)->fetch();
$act=fn(int $id,string $action,array $s=[])=>dispatchEndpoint('/api/job_action.php',$s?:$session,['booking_id'=>$id,'action'=>$action,'reason'=>'Synthetic worker decline','csrf_token'=>$token],'POST');
$empty=$poll();dispatchCheck($empty['success'] && !$empty['has_pending'],'empty queue');
$old=$insert(2,-30,'pending',172800);
$first=$insert(3,1800,'pending',7200);
$one=$poll();dispatchCheck($one['booking']['id']===$first,'old expired row cannot starve eligible request');
$second=$insert(4,900);$third=$insert(5,900);
$data=$poll();$queue=array_column($data['requests'],'id');
$expected=[$second,$third,$first];
// Persist the same exact deadline for a deterministic ID tiebreak.
$pdo->prepare('UPDATE bookings SET pending_expires_at=(SELECT deadline FROM (SELECT pending_expires_at AS deadline FROM bookings WHERE id=?) t) WHERE id=?')->execute([$second,$third]);
$data=$poll();dispatchCheck(array_column($data['requests'],'id')===$expected,'all eligible requests ordered by deadline and stable ID');
$accepted=$insert(6,3600,'accepted');$declined=$insert(7,3600,'declined');$cancelled=$insert(8,3600,'cancelled');
$other=$insert(9,100,'pending',10,$ids['other']);
$data=$poll();dispatchCheck(array_column($data['requests'],'id')===$expected,'nonpending and other-worker bookings excluded');
$legacy=$insert(10,null,'pending',600);
$data=$poll();dispatchCheck(in_array($legacy,array_column($data['requests'],'id'),true),'legacy request older than five minutes remains eligible');
$legacyExpired=$insert(11,null,'pending',172800);
$data=$poll();dispatchCheck(!in_array($legacyExpired,array_column($data['requests'],'id'),true),'legacy expired deadline excluded');
$deadline=AppointmentValidator::pendingRequestDeadline($row($second));
$payload=$data['requests'][0];
 dispatchCheck(str_ends_with($payload['expires_at'],'+08:00') && $data['timezone']==='Asia/Manila','unambiguous deadline and server timezone');
 dispatchCheck(abs(strtotime($payload['expires_at'])-$deadline)===0 && abs($payload['remaining_seconds']-($deadline-time()))<=2,'countdown derived from stored deadline');
$before=(int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();$poll();$poll();
dispatchCheck((int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn()===$before,'repeated polling has no notification or status side effects');
$page=dispatchEndpoint('/worker/dashboard.php',$session);
foreach([$first,$second,$third,$legacy]as$id)dispatchCheck(str_contains($page['html'],'data-request-id="'.$id.'"'),'dashboard includes eligible request '.$id);
dispatchCheck(!str_contains($page['html'],'data-request-id="'.$old.'"'),'expired row not actionable on dashboard');
foreach(['accept','decline']as$action)dispatchCheck($act($old,$action)['status']===409,'backend rejects expired '.$action);
$service=new BookingService($pdo,$ids['worker'],ROLE_WORKER);
dispatchCheck(dispatchReject(fn()=>$service->decline($row($old),'Synthetic reason')),'service rejects expired decline inside transaction');
$stale=$row($first);$pdo->prepare("UPDATE bookings SET status='accepted' WHERE id=?")->execute([$first]);
dispatchCheck(dispatchReject(fn()=>$service->decline($stale,'Must not write stale notes')) && $row($first)['notes']===$stale['notes'],'stale decline cannot modify accepted request');
$decline=$act($third,'decline');dispatchCheck($decline['status']===200 && $decline['data']['status']==='declined','decline returns actual persisted status');
$accept=$act($second,'accept');dispatchCheck($accept['status']===200 && $row($second)['status']==='accepted','eligible request accepted with existing scheduling validation');
dispatchCheck(!$act($second,'decline')['data']['success'],'accepted request cannot be declined by stale client');
$data=$poll();dispatchCheck(!in_array($second,array_column($data['requests'],'id'),true) && !in_array($third,array_column($data['requests'],'id'),true),'poll synchronizes accepted/declined removals');
$page=dispatchEndpoint('/worker/dashboard.php',$session);
dispatchCheck(!str_contains($page['html'],'data-request-id="'.$second.'"') && !str_contains($page['html'],'data-request-id="'.$third.'"'),'dashboard refresh reflects status changes');
foreach([[],['user_id'=>$ids['inactive'],'user_role'=>'worker'],['user_id'=>$ids['customer'],'user_role'=>'customer']]as$bad){$r=dispatchEndpoint('/api/worker_dispatch.php',$bad);dispatchCheck(in_array($r['status'],[401,403],true),'unauthorized/inactive role denied');}
$wrong=['user_id'=>$ids['other'],'user_role'=>'worker','csrf_token'=>$token];dispatchCheck($act($legacy,'decline',$wrong)['status']===403,'worker ownership enforced');
$bad=$session;$bad['csrf_token']='';dispatchCheck($act($legacy,'decline',$bad)['status']===403,'invalid CSRF rejected');
$unverified=['user_id'=>$ids['unverified'],'user_role'=>'worker','csrf_token'=>$token];$insert(12,100,'pending',10,$ids['unverified']);
dispatchCheck(dispatchEndpoint('/api/worker_dispatch.php',$unverified)['data']['requests']===[],'unverified workers receive no actionable requests');
$expire=$insert(13,3600);$pdo->prepare('UPDATE bookings SET pending_expires_at=DATE_SUB(NOW(),INTERVAL 1 SECOND) WHERE id=?')->execute([$expire]);
$system=new BookingService($pdo,0,'system');$system->expireStaleBookings();
dispatchCheck($row($expire)['status']==='cancelled','maintenance expires using same stored deadline');
$history=(int)$pdo->query('SELECT COUNT(*) FROM booking_status_history WHERE booking_id='.$expire)->fetchColumn();$system->expireStaleBookings();
dispatchCheck((int)$pdo->query('SELECT COUNT(*) FROM booking_status_history WHERE booking_id='.$expire)->fetchColumn()===$history,'maintenance expiry is idempotent');
if(getenv('DISPATCH31_FIXTURE_FILE')){
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();$sid=bin2hex(random_bytes(16));session_id($sid);session_start();$_SESSION=$session;session_write_close();
    file_put_contents(getenv('DISPATCH31_FIXTURE_FILE'),json_encode(['worker'=>$ids['worker'],'customer'=>$ids['customer'],'profile'=>$ids['worker_profile'],'category'=>$category,'sid'=>$sid,'token'=>$token,'legacy'=>$legacy]));
}
echo "All $checks dispatch backend checks passed. Synthetic fixtures retained only in ".DB_NAME.".\n";
