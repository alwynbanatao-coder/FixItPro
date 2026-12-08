<?php
require_once __DIR__.'/phase4_bootstrap.php';
if(PHP_SAPI!=='cli-server'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'){http_response_code(403);exit;}
$path=rawurldecode(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH));
// The existing public brand asset shares the upload root; private uploads stay denied.
if($path==='/Skilledworkers2/assets/uploads/FixitProLogo-removebg-preview.png')return false;
if(preg_match('~/(?:tests|storage|db|docs|\.git)(?:/|$)|/assets/uploads/|/includes/config~',$path)){http_response_code(403);exit;}
if(!str_starts_with($path,'/__phase4/'))return false;
require_once __DIR__.'/../includes/auth.php';
$pdo=getDB();if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='fixitpro_phase4_integration_test'){http_response_code(503);exit;}
$dir=getenv('PHASE4_PRIVATE_DIR');$fixture=json_decode(file_get_contents($dir.'/fixture.json'),true);
header('Content-Type: application/json');header('Cache-Control: no-store');
if($path==='/__phase4/fixture'){echo json_encode($fixture);exit;}
$role=$_GET['role']??$_POST['role']??'worker';$r=$fixture['roles'][$role]??null;if(!$r){http_response_code(400);exit;}
if($path==='/__phase4/mail'){$file=$dir.'/mail-'.hash('sha256',$r['email']).'.json';$mail=is_file($file)?json_decode(file_get_contents($file),true):[];preg_match('/<strong>(\d{6})<\/strong>/',$mail['html']??'',$m);echo json_encode(['otp'=>$m[1]??null,'count'=>$mail['count']??0]);exit;}
if($path==='/__phase4/state') {
    $q=$pdo->prepare('SELECT id,name,phone,address,role,is_active,is_verified,email_verified_at FROM users WHERE email=?');$q->execute([$r['email']]);$u=$q->fetch();$p=null;$lists=[];$services=[];
    if($u){$q=$pdo->prepare('SELECT id,bio,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,service_lat,service_lng FROM worker_profiles WHERE user_id=?');$q->execute([$u['id']]);$p=$q->fetch();}
    if($p){foreach(['verification'=>'worker_verifications','certification'=>'worker_certifications','portfolio'=>'portfolio_images']as$type=>$table){$q=$pdo->prepare("SELECT id,status,file_path,reviewed_by,reviewed_at FROM $table WHERE worker_id=? ORDER BY id");$q->execute([$p['id']]);$lists[$type]=$q->fetchAll();foreach($lists[$type]as&$row){$row['file_exists']=is_file(__DIR__.'/../'.$row['file_path']);}unset($row);}$q=$pdo->prepare('SELECT category_id FROM worker_services WHERE worker_id=? ORDER BY category_id');$q->execute([$p['id']]);$services=$q->fetchAll(PDO::FETCH_COLUMN);}
    $audit=0;$notifications=0;if($u){$q=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=?');$q->execute([$u['id']]);$notifications=(int)$q->fetchColumn();}
    require_once __DIR__.'/../includes/worker_onboarding.php';
    $bookings=[];if($u){$q=$pdo->prepare('SELECT id,status,scheduled_at,proposed_time,pending_expires_at,proposal_expires_at,hourly_rate_snapshot,minimum_billable_hours_snapshot,estimated_duration_hours,estimated_labor_cost,pricing_method,travel_started_at FROM bookings WHERE customer_id=? OR worker_id=? ORDER BY id');$q->execute([$u['id'],$u['id']]);$bookings=$q->fetchAll();foreach($bookings as&$b){$q=$pdo->prepare('SELECT COUNT(*) FROM messages WHERE booking_id=?');$q->execute([$b['id']]);$b['message_count']=(int)$q->fetchColumn();}unset($b);}
    echo json_encode(['bookings'=>$bookings,'readiness'=>$u&&$p?workerOnboardingSummary($pdo,$u,$p):null,'user'=>$u,'profile'=>$p,'submissions'=>$lists,'services'=>$services,'notifications'=>$notifications,'authenticated'=>isset($_SESSION['user_id'])]);exit;
}
if($path==='/__phase4/control'&&$_SERVER['REQUEST_METHOD']==='POST'){
 if(($_POST['action']??'')==='notification'){$q=$pdo->prepare('SELECT id FROM users WHERE email=?');$q->execute([$r['email']]);$id=(int)$q->fetchColumn();$pdo->prepare("INSERT INTO notifications(user_id,title,message,type) VALUES (?,'Synthetic snapshot event','Arrived after the notification list opened','info')")->execute([$id]);echo json_encode(['success'=>true]);exit;}
 if(($_POST['action']??'')==='alternate'){
  require_once __DIR__.'/../includes/classes/BookingService.php';$q=$pdo->prepare('SELECT id FROM users WHERE email=?');$q->execute([$fixture['roles']['worker']['email']]);$worker=(int)$q->fetchColumn();$customer=(int)$fixture['roles']['customer']['id'];$service=new BookingService($pdo,$customer,'customer');$result=$service->createBooking($customer,$worker,1,date('Y-m-d',strtotime('+9 days')).' 13:00:00','Synthetic cancellation request','Synthetic Bacolod street',10.6765,122.9509,null,true,1,true);echo json_encode($result);exit;
 }
 http_response_code(400);exit;
}
http_response_code(404);
