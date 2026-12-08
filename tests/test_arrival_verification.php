<?php
ob_start();
require_once __DIR__.'/test_guard.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/classes/BookingService.php';
$pdo=getDB();
if (!preg_match('/_test$/D',(string)$pdo->query('SELECT DATABASE()')->fetchColumn())) exit(2);
class ArrivalTestService extends BookingService {
    public int $nowMs;
    protected function arrivalNowMilliseconds(): int { return $this->nowMs; }
}
if (($argv[1]??'')==='race') {
    $s=new ArrivalTestService($pdo,(int)$argv[3],$argv[4]); $s->nowMs=(int)$argv[6];
    try {
        if($argv[2]==='gps') $s->arrived(['id'=>(int)$argv[5]]);
        elseif($argv[2]==='start') $s->start(['id'=>(int)$argv[5]]);
        elseif($argv[2]==='request') $s->requestManualArrival((int)$argv[5],'Synthetic worker at destination','GPS unavailable');
        else $s->resolveManualArrival((int)$argv[5],(int)$argv[7],true);
        echo 'confirmed';
    } catch(DomainException $e) { echo 'rejected'; }
    exit;
}
if (($argv[1]??'')==='control') {
    $f=json_decode(stream_get_contents(STDIN),true); $id=(int)$f['booking'];
    if($f['action']==='pending') {
        (new BookingService($pdo,(int)$f['worker'],'worker'))->requestManualArrival($id,'Synthetic worker at destination','Synthetic GPS unavailable');
    } elseif($f['action']==='approve') {
        $q=$pdo->prepare("SELECT id FROM booking_arrival_requests WHERE booking_id=? AND status='pending' ORDER BY id DESC LIMIT 1");$q->execute([$id]);
        (new BookingService($pdo,(int)$f['customer'],'customer'))->resolveManualArrival($id,(int)$q->fetchColumn(),true);
    }
    echo '{"success":true}';exit;
}
$count=0;
function acheck(bool $ok,string $label): void {global $count;if(!$ok)throw new RuntimeException('FAIL: '.$label);$count++;echo "PASS: $label\n";}
function rejects(callable $fn): bool {try{$fn();return false;}catch(DomainException $e){return true;}}
$tag=bin2hex(random_bytes(5));$ids=[];
foreach(['worker','customer','admin','other'] as $role){$actual=$role==='other'?'customer':$role;$pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')->execute(['Arrival Synthetic '.ucfirst($role),"arrival34-$tag-$role@example.test",password_hash('SyntheticPass123!',PASSWORD_DEFAULT),$actual]);$ids[$role]=(int)$pdo->lastInsertId();}
$pdo->prepare('INSERT INTO worker_profiles(user_id,is_available,hourly_rate) VALUES (?,1,500)')->execute([$ids['worker']]);
$cat=(int)$pdo->query('SELECT id FROM categories WHERE is_active=1 LIMIT 1')->fetchColumn();
$now=(int)floor(microtime(true)*1000);
$pdo->exec('SET timestamp=' . intdiv($now, 1000)); // Controlled database session clock; never global.
$worker=new ArrivalTestService($pdo,$ids['worker'],'worker');$worker->nowMs=$now;
$customer=new BookingService($pdo,$ids['customer'],'customer');$admin=new BookingService($pdo,$ids['admin'],'admin');
$make=function(array $changes=[])use($pdo,$ids,$cat,$now):int {
    // Earlier independent cases must not occupy this invocation's synthetic worker.
    // Retain every row; only fixtures created under the unique worker above are changed.
    $pdo->prepare("UPDATE bookings SET status='cancelled' WHERE worker_id=? AND status IN ('accepted','arrived','in_progress')")->execute([$ids['worker']]);
    $pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,status,address,lat,lng,destination_confirmed,travel_started_at,travel_started_at_ms,hourly_rate_snapshot,minimum_billable_hours_snapshot,estimated_duration_hours,estimated_labor_cost,pricing_method) VALUES (?,?,?,NOW(),'accepted','Synthetic service destination',10.6765,122.9509,1,DATE_SUB(NOW(),INTERVAL 30 SECOND),?,500,2,3,1500,'hourly')")->execute([$ids['customer'],$ids['worker'],$cat,$now-30000]);
    $id=(int)$pdo->lastInsertId();foreach($changes as $k=>$v){$pdo->prepare("UPDATE bookings SET `$k`=? WHERE id=?")->execute([$v,$id]);}return $id;
};
$row=function(int $id)use($pdo):array{$q=$pdo->prepare('SELECT * FROM bookings WHERE id=?');$q->execute([$id]);return $q->fetch();};
$fix=function(int $id,array $changes=[])use($pdo,$ids,$now):void{
    $pdo->prepare('INSERT INTO worker_locations(worker_id,booking_id,lat,lng,accuracy_m,fix_timestamp_ms) VALUES (?,?,10.6765,122.9509,10,?) ON DUPLICATE KEY UPDATE booking_id=VALUES(booking_id),lat=VALUES(lat),lng=VALUES(lng),accuracy_m=VALUES(accuracy_m),fix_timestamp_ms=VALUES(fix_timestamp_ms),updated_at=NOW()')->execute([$ids['worker'],$id,$now-1000]);
    foreach($changes as $k=>$v)$pdo->prepare("UPDATE worker_locations SET `$k`=? WHERE worker_id=?")->execute([$v,$ids['worker']]);
};
$request=function(int $id)use($pdo,$worker):int{$worker->requestManualArrival($id,'Synthetic arrival requiring confirmation','GPS permission denied');$q=$pdo->prepare("SELECT id FROM booking_arrival_requests WHERE booking_id=? AND status='pending'");$q->execute([$id]);return(int)$q->fetchColumn();};
$id=$make();acheck(rejects(fn()=>$worker->arrived(['id'=>$id])),'unsupported direct worker declaration rejected');
$cases=[['lng'=>122.96],['fix_timestamp_ms'=>$now-60001],['fix_timestamp_ms'=>$now+1],['fix_timestamp_ms'=>$now-31000],['accuracy_m'=>51],['accuracy_m'=>0],['lat'=>91],['booking_id'=>null],['booking_id'=>$id+999],['updated_at'=>date('Y-m-d H:i:s',time()-61)]];
foreach($cases as $i=>$changes){$id=$make();$fix($id,$changes);acheck(rejects(fn()=>$worker->arrived(['id'=>$id])),'invalid GPS evidence case '.($i+1).' rejected');acheck($row($id)['status']==='accepted','failed GPS leaves status unchanged');}
foreach([['destination_confirmed'=>0],['lat'=>null],['travel_started_at'=>null],['travel_started_at_ms'=>null],['proposed_time'=>date('Y-m-d H:i:s',time()+3600)]] as $i=>$changes){$id=$make($changes);$fix($id);acheck(rejects(fn()=>$worker->arrived(['id'=>$id])),'invalid destination/travel case '.($i+1).' rejected');}
// Legacy arrived rows without evidence are tested by the recovery case below.
foreach(['pending','cancelled','declined','completed','overdue','in_progress'] as $status){$id=$make(['status'=>$status]);$fix($id);acheck(rejects(fn()=>$worker->arrived(['id'=>$id])),'GPS rejected for '.$status);acheck(rejects(fn()=>$request($id)),'manual request rejected for '.$status);}
$id=$make();$fix($id);$before=$row($id);acheck($worker->arrived(['id'=>$id])==='arrived','fresh accurate session-bound GPS confirms arrival');$after=$row($id);acheck($after['arrival_method']==='gps'&&(float)$after['arrival_distance_m']===0.0,'GPS evidence retained');acheck(rejects(fn()=>$worker->arrived(['id'=>$id])),'duplicate GPS transition rejected');acheck(rejects(fn()=>$request($id)),'GPS-verified arrival cannot be replaced by a manual request');acheck($worker->start(['id'=>$id])==='in_progress','work starts after verified GPS');acheck(rejects(fn()=>$worker->start(['id'=>$id])),'duplicate start rejected');foreach(['hourly_rate_snapshot','minimum_billable_hours_snapshot','estimated_duration_hours','estimated_labor_cost','pricing_method']as$field)acheck($row($id)[$field]===$before[$field],'arrival/start preserves '.$field);
$id=$make();acheck(rejects(fn()=>$worker->start(['id'=>$id])),'start before arrival rejected');$rid=$request($id);acheck(rejects(fn()=>$request($id)),'duplicate pending request rejected');acheck(rejects(fn()=>$worker->resolveManualArrival($id,$rid,true)),'worker self approval rejected');$stranger=new BookingService($pdo,$ids['other'],'customer');acheck(rejects(fn()=>$stranger->resolveManualArrival($id,$rid,true)),'unrelated customer rejected');$fakeAdmin=new BookingService($pdo,$ids['other'],'admin');acheck(rejects(fn()=>$fakeAdmin->resolveManualArrival($id,$rid,true)),'forged administrator role rejected');acheck($customer->resolveManualArrival($id,$rid,false,'Worker not present')==='manual_arrival_rejected'&&$row($id)['status']==='accepted','customer dispute leaves booking accepted');$rid=$request($id);acheck($customer->resolveManualArrival($id,$rid,true)==='arrived','customer independently confirms arrival');acheck(rejects(fn()=>$customer->resolveManualArrival($id,$rid,true)),'repeated customer approval rejected');acheck($worker->start(['id'=>$id])==='in_progress','start after customer confirmed arrival');
$id=$make();$rid=$request($id);acheck(rejects(fn()=>$admin->resolveManualArrival($id,$rid,true)),'admin cannot approve');acheck(rejects(fn()=>$admin->resolveManualArrival($id,$rid,false)),'admin cannot reject');
$id=$make();$rid=$request($id);$pdo->prepare('UPDATE booking_arrival_requests SET requested_at=DATE_SUB(NOW(),INTERVAL 1 DAY) WHERE id=?')->execute([$rid]);acheck(rejects(fn()=>$customer->resolveManualArrival($id,$rid,true)),'manual request from an earlier travel session rejected');acheck($customer->resolveManualArrival($id,$rid,false,'Earlier travel session')==='manual_arrival_rejected','stale request can be disputed without confirming arrival');
$id=$make(['status'=>'arrived','arrival_method'=>'manual','arrival_verified_at'=>date('Y-m-d H:i:s')]);acheck(rejects(fn()=>$worker->start(['id'=>$id])),'historical unsupported manual arrival cannot start work');
$pdo->prepare('UPDATE bookings SET travel_started_at=NULL,travel_started_at_ms=NULL WHERE id=?')->execute([$id]);
$rid=$request($id);acheck($customer->resolveManualArrival($id,$rid,true)==='arrived','customer recovers an arrived booking without travel evidence');acheck($worker->start(['id'=>$id])==='in_progress','customer recovery enables Start Work');
foreach(['arrived','request','start']as$action){$id=$make();$fix($id);if($action==='start')$worker->arrived(['id'=>$id]);$pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$ids['worker']]);acheck(rejects(fn()=>$action==='arrived'?$worker->arrived(['id'=>$id]):($action==='start'?$worker->start(['id'=>$id]):$request($id))),'inactive worker blocked for '.$action);$pdo->prepare('UPDATE users SET is_active=1 WHERE id=?')->execute([$ids['worker']]);}
$id=$make();$fix($id);$imposter=new BookingService($pdo,$ids['other'],'worker');acheck(rejects(fn()=>$imposter->arrived(['id'=>$id])),'forged GPS ownership rejected');acheck(rejects(fn()=>$imposter->start(['id'=>$id])),'forged Start Work ownership rejected');
// Concurrent GPS/customer confirmation: one terminal transition and one rejection.
session_write_close();
$race=function(int $id,array $actors,int $rid=0)use($pdo,$now):array{$children=[];foreach($actors as[$action,$uid,$role]){$p=proc_open([PHP_BINARY,__FILE__,'race',$action,(string)$uid,$role,(string)$id,(string)$now,(string)$rid],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$children[]=[$p,$pipes];}$out=[];foreach($children as[$p,$pipes]){$out[]=trim(stream_get_contents($pipes[1]));$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);acheck(proc_close($p)===0&&$err==='','race subprocess clean');}sort($out);return$out;};
$id=$make();$rid=$request($id);$fix($id);acheck($race($id,[['gps',$ids['worker'],'worker'],['manual',$ids['customer'],'customer']],$rid)===['confirmed','rejected'],'concurrent GPS/manual confirms once');acheck((int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=$id AND to_status='arrived'")->fetchColumn()===1,'one arrival history event');acheck($worker->start(['id'=>$id])==='in_progress','race winner retains valid evidence');
$notificationCount=$pdo->prepare("SELECT COUNT(*) FROM notifications WHERE dedupe_key LIKE ? AND type='arrival' AND user_id=?");
$notificationCount->execute(['booking:'.$id.':%',$ids['customer']]);acheck((int)$notificationCount->fetchColumn()===1,'GPS/manual race sends one customer arrival notification');
$id=$make();$rid=$request($id);acheck($race($id,[['manual',$ids['admin'],'admin'],['manual',$ids['customer'],'customer']],$rid)===['confirmed','rejected'],'concurrent customer/admin approval resolves once');
$notificationCount->execute(['booking:'.$id.':%',$ids['customer']]);acheck((int)$notificationCount->fetchColumn()===1,'manual approval race sends one customer arrival notification');
$notificationCount->execute(['booking:'.$id.':%',$ids['worker']]);acheck((int)$notificationCount->fetchColumn()===1,'manual approval race sends one worker approval notification');
acheck($race($id,[['start',$ids['worker'],'worker'],['start',$ids['worker'],'worker']])===['confirmed','rejected'],'concurrent Start Work commits once');
$id=$make();acheck($race($id,[['request',$ids['worker'],'worker'],['request',$ids['worker'],'worker']])===['confirmed','rejected'],'concurrent manual requests create one pending request');
acheck((int)$pdo->query("SELECT COUNT(*) FROM booking_arrival_requests WHERE booking_id=$id AND status='pending'")->fetchColumn()===1,'one pending request retained');
$rid=(int)$pdo->query("SELECT id FROM booking_arrival_requests WHERE booking_id=$id")->fetchColumn();
$pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$ids['customer']]);acheck(rejects(fn()=>$customer->resolveManualArrival($id,$rid,true)),'inactive customer cannot approve');$pdo->prepare('UPDATE users SET is_active=1 WHERE id=?')->execute([$ids['customer']]);
$pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$ids['admin']]);acheck(rejects(fn()=>$admin->resolveManualArrival($id,$rid,true)),'inactive admin cannot approve');$pdo->prepare('UPDATE users SET is_active=1 WHERE id=?')->execute([$ids['admin']]);
$pdo->prepare('UPDATE users SET is_verified=0 WHERE id=?')->execute([$ids['worker']]);acheck(rejects(fn()=>$customer->resolveManualArrival($id,$rid,true)),'revoked worker approval blocks manual confirmation');$fix($id);acheck(rejects(fn()=>$worker->arrived(['id'=>$id])),'revoked worker approval blocks GPS arrival');$pdo->prepare('UPDATE users SET is_verified=1 WHERE id=?')->execute([$ids['worker']]);
acheck(rejects(fn()=>$customer->start(['id'=>$id])),'customer cannot execute Start Work');
// Force a dependent write to fail; transaction must restore booking/request state.
class FailArrivalHistoryPDO extends PDO {public function prepare(string $q,array $options=[]):PDOStatement|false{if(str_contains($q,'INSERT INTO booking_status_history'))throw new RuntimeException('Synthetic history failure');return parent::prepare($q,$options);}}
$broken=new FailArrivalHistoryPDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$id=$make();$fix($id);$bs=new ArrivalTestService($broken,$ids['worker'],'worker');$bs->nowMs=$now;try{$bs->arrived(['id'=>$id]);acheck(false,'failure expected');}catch(RuntimeException $e){acheck($row($id)['status']==='accepted'&&$row($id)['arrival_method']===null,'GPS dependent failure rolls back evidence/status');}
$id=$make();$rid=$request($id);try{(new BookingService($broken,$ids['customer'],'customer'))->resolveManualArrival($id,$rid,true);acheck(false,'failure expected');}catch(RuntimeException $e){acheck($row($id)['status']==='accepted'&&$pdo->query("SELECT status FROM booking_arrival_requests WHERE id=$rid")->fetchColumn()==='pending','manual dependent failure rolls back request/status');}
if(getenv('ARRIVAL34_FIXTURE_FILE')){
    // Dedicated browser worker prevents old synthetic bookings from affecting dashboard selection.
    $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,'worker',1,1,NOW())")->execute(['Arrival Browser Worker',"arrival34-$tag-browser@example.test",password_hash('SyntheticPass123!',PASSWORD_DEFAULT)]);$wid=(int)$pdo->lastInsertId();$pdo->prepare('INSERT INTO worker_profiles(user_id,is_available) VALUES (?,1)')->execute([$wid]);
    $bid=$make(['worker_id'=>$wid,'destination_confirmed'=>0]);$fixture=['worker'=>$wid,'customer'=>$ids['customer'],'admin'=>$ids['admin'],'booking'=>$bid];
    foreach(['worker'=>$wid,'customer'=>$ids['customer'],'admin'=>$ids['admin']]as$role=>$uid){session_id(bin2hex(random_bytes(16)));session_start();$_SESSION=['user_id'=>$uid,'user_role'=>$role,'csrf_token'=>bin2hex(random_bytes(32))];$fixture[$role.'_sid']=session_id();session_write_close();}
    file_put_contents(getenv('ARRIVAL34_FIXTURE_FILE'),json_encode($fixture));
}
echo "All $count arrival verification checks passed on ".DB_NAME.".\n";
