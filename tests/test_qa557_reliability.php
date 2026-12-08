<?php
// Run only from the disposable QA copy; bootstrap refuses the working project.
require_once __DIR__.'/qa557_bootstrap.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/mailer.php';
require_once __DIR__.'/../includes/booking_maintenance.php';
$pdo=getDB();$private=dirname(__DIR__,2).'-private';
function qa557Connection(): PDO {
    $p=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    if($p->query('SELECT DATABASE()')->fetchColumn()!=='fixitpro_phase557_final_test')throw new RuntimeException('Wrong QA database.');return $p;
}
if(($argv[1]??'')==='child'){
    $data=json_decode(stream_get_contents(STDIN),true);
    if($data['mode']==='session'){
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        session_id($data['sid']);$start=hrtime(true);session_start();$wait=(hrtime(true)-$start)/1e6;
        if($data['hold']){file_put_contents($data['barrier'],'ready');usleep(600000);}session_write_close();echo json_encode(['wait_ms'=>$wait]);exit;
    }
    if($data['mode']==='smtp'){
        $GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT']=static function()use($pdo,$data){file_put_contents($data['barrier'],json_encode(['transaction'=>$pdo->inTransaction(),'session'=>session_status()===PHP_SESSION_ACTIVE]));usleep(600000);return false;};
        try{sendAccountToken($pdo,$data['user'],'reset');echo 'unexpected';}catch(DomainException $e){echo 'delivery-failed';}exit;
    }
    try{$result=runLazyBookingMaintenance($pdo,$data['mode']==='interrupt'?static function()use($data){file_put_contents($data['barrier'],'ready');usleep(15000000);return [];}:null);echo $result['status'];}catch(Throwable $e){echo 'failed';}exit;
}
$checks=0;$measurements=[];
$check=function(bool $ok,string $label)use(&$checks){if(!$ok)throw new RuntimeException($label);$checks++;echo 'PASS: '.$label.PHP_EOL;};
$reject=static function(callable $f):bool{try{$f();return false;}catch(Throwable $e){return true;}};
$spawn=static function(array $data):array{$p=proc_open([PHP_BINARY,__FILE__,'child'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fwrite($pipes[0],json_encode($data));fclose($pipes[0]);return [$p,$pipes];};
$finish=static function(array $job):array{[$p,$pipes]=$job;$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);return [proc_close($p),trim($out),$err];};
$await=static function(string $barrier):void{for($i=0;$i<100;$i++){if(is_file($barrier))return;usleep(30000);}throw new RuntimeException('Fixture barrier timed out.');};
$tag=bin2hex(random_bytes(5));$users=[];
foreach(['worker','customer']as$role){$pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?, ?,1,1,NOW())')->execute(['Synthetic Reliability','qa557-'.$tag.'-'.$role.'@example.test',password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT),$role]);$users[$role]=(int)$pdo->lastInsertId();}
$pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$users['worker']]);
$pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,status,address,pending_expires_at) VALUES (?,?,1,DATE_ADD(NOW(),INTERVAL 1 DAY),'pending','Synthetic reliability fixture',DATE_SUB(NOW(),INTERVAL 1 SECOND))")->execute([$users['customer'],$users['worker']]);$booking=(int)$pdo->lastInsertId();
$pdo->prepare('INSERT IGNORE INTO system_jobs(job_key) VALUES (?)')->execute([BOOKING_MAINTENANCE_JOB_KEY]);
$reset=static fn()=>$pdo->prepare("UPDATE system_jobs SET last_run_at='2000-01-01 00:00:00' WHERE job_key=?")->execute([BOOKING_MAINTENANCE_JOB_KEY]);
$stamp=static fn()=>$pdo->query("SELECT last_run_at FROM system_jobs WHERE job_key='booking_maintenance'")->fetchColumn();
$reset();
$check($reject(fn()=>runLazyBookingMaintenance($pdo,null,fn()=>throw new RuntimeException('Synthetic watchdog interruption'))),'partial actual expiry fails without completing maintenance');
$check($stamp()==='2000-01-01 00:00:00','partial failure retains old successful timestamp');
$check($pdo->query('SELECT status FROM bookings WHERE id='.$booking)->fetchColumn()==='cancelled','actual expiry transition committed before later failure');
$history=(int)$pdo->query('SELECT COUNT(*) FROM booking_status_history WHERE booking_id='.$booking)->fetchColumn();
$notices=(int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE dedupe_key LIKE 'booking-sla:$booking:%'")->fetchColumn();
$check(runLazyBookingMaintenance($pdo)['status']==='ran','actual retry completes');
$check((int)$pdo->query('SELECT COUNT(*) FROM booking_status_history WHERE booking_id='.$booking)->fetchColumn()===$history&&$history===1,'retry does not duplicate actual expiry history');
$check((int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE dedupe_key LIKE 'booking-sla:$booking:%'")->fetchColumn()===$notices&&$notices===2,'retry does not duplicate actual expiry notifications');
$check(runLazyBookingMaintenance($pdo)['status']==='interval','successful completion throttles subsequent run');
$second=qa557Connection();$q=$second->prepare('SELECT GET_LOCK(?,0)');$q->execute([BOOKING_MAINTENANCE_LOCK_NAME]);
$check((int)$q->fetchColumn()===1&&runLazyBookingMaintenance($pdo)['status']==='locked','second real connection cannot enter held advisory lock');
$second->prepare('SELECT RELEASE_LOCK(?)')->execute([BOOKING_MAINTENANCE_LOCK_NAME]);
$reset();$jobs=[$spawn(['mode'=>'maintenance']),$spawn(['mode'=>'maintenance'])];$out=[];
foreach($jobs as$job){[$exit,$value,$error]=$finish($job);$check($exit===0&&$error==='','concurrent maintenance child exits cleanly');$out[]=$value;}
$check(count(array_filter($out,fn($v)=>$v==='ran'))===1&&count(array_diff($out,['ran','locked','interval']))===0,'concurrent real processes complete once');
$reset();$barrier=$private.'/interrupted-'.$tag;$job=$spawn(['mode'=>'interrupt','barrier'=>$barrier]);$await($barrier);proc_terminate($job[0]);$finish($job);
$check($stamp()==='2000-01-01 00:00:00','terminated process did not stamp successful completion');
$check(runLazyBookingMaintenance($pdo)['status']==='ran','connection loss releases advisory lock and permits retry');
$barrier=$private.'/smtp-'.$tag;$job=$spawn(['mode'=>'smtp','barrier'=>$barrier,'user'=>$users['customer']]);$await($barrier);$held=json_decode(file_get_contents($barrier),true);
$check($held['transaction']&&$held['session'],'slow synthetic mail delivery holds actual transaction and session');
$start=hrtime(true);$second->beginTransaction();$second->query('SELECT id FROM users WHERE id='.$users['customer'].' FOR UPDATE')->fetch();$elapsed=(hrtime(true)-$start)/1e6;$second->commit();
[$exit,$value,$error]=$finish($job);$check($exit===0&&$value==='delivery-failed'&&$error==='','failed synthetic delivery rolls back cleanly');
$check((int)$pdo->query('SELECT COUNT(*) FROM password_resets WHERE user_id='.$users['customer'])->fetchColumn()===0,'failed delivery leaves no reset token record');
$measurements['row_lock_wait_ms_with_600ms_mail_stub']=$elapsed;
$sid=bin2hex(random_bytes(16));$barrier=$private.'/session-'.$tag;$holder=$spawn(['mode'=>'session','sid'=>$sid,'hold'=>true,'barrier'=>$barrier]);$await($barrier);
$waiter=$spawn(['mode'=>'session','sid'=>$sid,'hold'=>false]);$other=$spawn(['mode'=>'session','sid'=>bin2hex(random_bytes(16)),'hold'=>false]);
[$exit,$same,$error]=$finish($waiter);$check($exit===0&&$error==='','same-session probe completes');[$exit,$different,$error]=$finish($other);$check($exit===0&&$error==='','independent-session probe completes');$finish($holder);
$measurements['same_session_wait_ms']=json_decode($same,true)['wait_ms'];$measurements['different_session_wait_ms']=json_decode($different,true)['wait_ms'];
echo 'All '.$checks.' real database/process reliability checks passed.'.PHP_EOL;
echo json_encode($measurements,JSON_PRETTY_PRINT).PHP_EOL;
