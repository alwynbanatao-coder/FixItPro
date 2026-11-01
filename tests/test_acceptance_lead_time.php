<?php
ob_start();
require_once __DIR__.'/test_guard.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/classes/BookingService.php';
$pdo=getDB();
if($pdo->query('SELECT DATABASE()')->fetchColumn()!==getenv('DB_NAME')||!str_ends_with(DB_NAME,'_test'))throw new RuntimeException('Wrong database');
class AcceptanceTestService extends BookingService {
    public int $now; public array $times=[];
    protected function acceptanceNow(): int {return $this->times ? array_shift($this->times) : $this->now;}
}
if(($argv[1]??'')==='race'){
    $q=$pdo->prepare('SELECT * FROM bookings WHERE id=?');$q->execute([(int)$argv[2]]);$b=$q->fetch();
    $s=new AcceptanceTestService($pdo,(int)$argv[3],ROLE_WORKER);$s->now=(int)$argv[4];
    try{$s->accept($b);echo 'accepted';}catch(DomainException $e){echo 'rejected';}exit;
}
$count=0;
function checkAccept(bool $ok,string $msg):void{global $count;if(!$ok)throw new RuntimeException('FAIL: '.$msg);++$count;echo 'PASS: '.$msg.PHP_EOL;}
function rejectedAccept(callable $fn,string $text=''):bool{try{$fn();}catch(DomainException $e){return $text===''||str_contains(strtolower($e->getMessage()),strtolower($text));}return false;}
$suffix=bin2hex(random_bytes(6));$ids=[];
foreach(['worker','customer','other']as$label){$role=$label==='customer'?'customer':'worker';$pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')->execute(['Acceptance '.ucfirst($label),"accept32-$suffix-$label@example.test",password_hash('SyntheticPass123!',PASSWORD_DEFAULT),$role]);$ids[$label]=(int)$pdo->lastInsertId();}
$category=(int)$pdo->query('SELECT id FROM categories WHERE is_active=1 LIMIT 1')->fetchColumn();
$pdo->prepare('INSERT INTO worker_profiles(user_id,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,service_lat,service_lng) VALUES (?,350,2,1,1,10.6765,122.9509)')->execute([$ids['worker']]);$profile=(int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO worker_services(worker_id,category_id) VALUES (?,?)')->execute([$profile,$category]);
for($d=0;$d<7;$d++)$pdo->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00','20:00')")->execute([$profile,$d]);
$start=strtotime(date('Y-m-d 10:00:00',strtotime('+3 days')));
$service=new AcceptanceTestService($pdo,$ids['worker'],ROLE_WORKER);
$row=fn(int $id)=>$pdo->query('SELECT * FROM bookings WHERE id='.$id)->fetch();
$make=function(?int $deadline=null,string $status='pending')use($pdo,$ids,$category,$start,$row):array{
 $pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,pending_expires_at,created_at,address,lat,lng,status,hourly_rate_snapshot,minimum_billable_hours_snapshot,estimated_duration_hours,estimated_labor_cost,pricing_method) VALUES (?,?,?,?,?,?,'Synthetic Bacolod address',10.6765,122.9509,?,350,2,3,1050,'hourly')")
 ->execute([$ids['customer'],$ids['worker'],$category,date('Y-m-d H:i:s',$start),date('Y-m-d H:i:s',$deadline??$start),date('Y-m-d H:i:s',$start-14400),$status]);return $row((int)$pdo->lastInsertId());
};
// Every case rolls back only its own transaction, preserving all existing records.
$case=function(callable $fn)use($pdo){$pdo->beginTransaction();try{$fn();}finally{if($pdo->inTransaction())$pdo->rollBack();}};
$opts=['category_id'=>$category,'estimated_duration_hours'=>3,'lat'=>10.6765,'lng'=>122.9509];
$v=new AppointmentValidator($pdo,fn()=>$start-7200);
checkAccept($v->validateAppointment($ids['worker'],date('Y-m-d H:i:s',$start),$opts)['valid'],'creation valid with advance lead time');
$v=new AppointmentValidator($pdo,fn()=>$start-1800);
checkAccept(!$v->validateAppointment($ids['worker'],date('Y-m-d H:i:s',$start),$opts)['valid'],'creation still rejects less than one-hour lead time');
foreach([7200,1800,1]as$before)$case(function()use($before,$start,$make,$service,$row){$b=$make();$service->now=$start-$before;$service->accept($b);$after=$row((int)$b['id']);checkAccept($after['status']==='accepted','accept '.$before.' seconds before start');foreach(['hourly_rate_snapshot','minimum_billable_hours_snapshot','estimated_duration_hours','estimated_labor_cost','pricing_method','pending_expires_at']as$key)checkAccept($b[$key]===$after[$key],'unchanged '.$key);});
foreach([0,1]as$after)$case(function()use($after,$start,$make,$service){$b=$make($start+3600);$service->now=$start+$after;checkAccept(rejectedAccept(fn()=>$service->accept($b),'started'),'reject at/after scheduled start '.$after);});
foreach([-1,0,1]as$offset)$case(function()use($offset,$start,$make,$service){$b=$make($start-600);$service->now=$start-600+$offset;checkAccept($offset<0?$service->accept($b)==='accepted':rejectedAccept(fn()=>$service->accept($b),'expired'),'deadline boundary offset '.$offset);});
foreach(['accepted','declined','cancelled']as$status)$case(function()use($status,$start,$make,$service){$b=$make(null,$status);$service->now=$start-1800;checkAccept(rejectedAccept(fn()=>$service->accept($b),$status),'reject already '.$status);});
foreach(['is_active','is_verified']as$field)$case(function()use($field,$pdo,$ids,$start,$make,$service){$b=$make();$pdo->prepare("UPDATE users SET $field=0 WHERE id=?")->execute([$ids['worker']]);$service->now=$start-1800;checkAccept(rejectedAccept(fn()=>$service->accept($b)),'reject revoked '.$field);});
$case(function()use($pdo,$profile,$category,$start,$make,$service){$b=$make();$pdo->prepare('UPDATE worker_services SET category_id=(SELECT id FROM categories WHERE id<>? LIMIT 1) WHERE worker_id=?')->execute([$category,$profile]);$service->now=$start-1800;checkAccept(rejectedAccept(fn()=>$service->accept($b),'offer'),'reject service no longer offered');});
$case(function()use($start,$make,$service){$b=$make();$make(null,'accepted');$service->now=$start-1800;checkAccept(rejectedAccept(fn()=>$service->accept($b),'conflicting'),'reject conflicting duration reservation');});
$case(function()use($pdo,$profile,$start,$make,$service){$b=$make();$pdo->prepare("UPDATE worker_schedule SET end_time='12:00' WHERE worker_id=?")->execute([$profile]);$service->now=$start-1800;checkAccept(rejectedAccept(fn()=>$service->accept($b),'hours'),'reject shift too short for saved three-hour duration');});
$case(function()use($pdo,$ids,$start,$make,$service){$b=$make();$pdo->prepare('UPDATE worker_profiles SET hourly_rate=999,minimum_billable_hours=5,is_available=0 WHERE user_id=?')->execute([$ids['worker']]);$service->now=$start-1800;checkAccept($service->accept($b)==='accepted','offline advance-enabled worker can accept existing same-day request');});
$case(function()use($pdo,$ids,$start,$make,$service){$b=$make();$pdo->prepare('UPDATE worker_profiles SET is_available=0,accepts_advance_booking=0 WHERE user_id=?')->execute([$ids['worker']]);$service->now=$start-1800;checkAccept(rejectedAccept(fn()=>$service->accept($b),'offline'),'current availability opt-out still enforced');});
$case(function()use($pdo,$ids,$start,$make){$b=$make();$wrong=new AcceptanceTestService($pdo,$ids['other'],ROLE_WORKER);$wrong->now=$start-1;checkAccept(rejectedAccept(fn()=>$wrong->accept($b),'authorized'),'reject wrong worker');$b['worker_id']=$ids['other'];checkAccept(rejectedAccept(fn()=>$wrong->accept($b),'authorized'),'reject forged caller ownership after reload');});
$case(function()use($start,$make,$service,$row){$b=$make($start+3600);$service->times=[$start-1,$start-1,$start];checkAccept(rejectedAccept(fn()=>$service->accept($b),'started')&&$row((int)$b['id'])['status']==='pending','start reached during validation is rechecked before update');});
$case(function()use($start,$make,$service,$row){$b=$make($start-600);$service->times=[$start-601,$start-601,$start-600];checkAccept(rejectedAccept(fn()=>$service->accept($b),'expired')&&$row((int)$b['id'])['status']==='pending','deadline reached during validation is rechecked before update');});
class FailAcceptanceHistoryPDO extends PDO{public function prepare(string $query,array $options=[]):PDOStatement|false{if(str_contains($query,'INSERT INTO booking_status_history'))throw new RuntimeException('Synthetic internal failure');return parent::prepare($query,$options);}}
$b=$make();$failing=new FailAcceptanceHistoryPDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$broken=new AcceptanceTestService($failing,$ids['worker'],ROLE_WORKER);$broken->now=$start-1800;
try{$broken->accept($b);checkAccept(false,'failure must throw');}catch(RuntimeException $e){checkAccept($row((int)$b['id'])['status']==='pending','dependent history failure rolls back status');}
// The pending rollback fixture is the target of two independent acceptance connections.
session_write_close();$children=[];for($i=0;$i<2;$i++){$p=proc_open([PHP_BINARY,__FILE__,'race',(string)$b['id'],(string)$ids['worker'],(string)($start-1800)],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$children[]=[$p,$pipes];}
$out=[];foreach($children as[$p,$pipes]){$out[]=trim(stream_get_contents($pipes[1]));$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);checkAccept(proc_close($p)===0&&$err==='','acceptance subprocess clean');}sort($out);
checkAccept($out===['accepted','rejected'],'two concurrent requests accept exactly once');
checkAccept((int)$pdo->query('SELECT COUNT(*) FROM booking_status_history WHERE booking_id='.(int)$b['id'])->fetchColumn()===1,'one acceptance history event');
checkAccept((int)$pdo->query('SELECT COUNT(*) FROM notifications WHERE user_id='.(int)$ids['customer'])->fetchColumn()===1,'one acceptance notification');
echo "All $count acceptance checks passed on ".DB_NAME.".\n";
