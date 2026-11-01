<?php
// Private CLI fixture/control bridge; never accessible through the application server.
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';
$pdo = getDB();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'fixitpro_lifecycle37_test') throw new RuntimeException('Task 3.7 database required.');
$file = getenv('LIFECYCLE37_FIXTURE_FILE');
if (!$file || str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', dirname(__DIR__)))) throw new RuntimeException('Private external fixture file required.');
$action = $argv[1] ?? 'state';
if ($action === 'prepare') {
    $f = ['database'=>DB_NAME, 'roles'=>[]]; $tag = bin2hex(random_bytes(6));
    foreach (['customer','worker','admin','stranger'] as $label) {
        $role = $label === 'stranger' ? 'customer' : $label;
        $pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')->execute(['Lifecycle Synthetic '.ucfirst($label), "lifecycle37-$tag-$label@example.test", password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), $role]);
        $id = (int)$pdo->lastInsertId();
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        session_id(bin2hex(random_bytes(16))); session_start();
        $_SESSION = ['user_id'=>$id, 'user_role'=>$role, 'csrf_token'=>bin2hex(random_bytes(32))];
        $sid = session_id(); session_write_close();
        $stateFile = dirname($file).'/task37-'.$tag.'-'.$label.'-state.json';
        file_put_contents($stateFile, json_encode(['cookies'=>[['name'=>'PHPSESSID','value'=>$sid,'domain'=>'127.0.0.1','path'=>'/','httpOnly'=>true,'secure'=>false,'sameSite'=>'Lax']], 'origins'=>[]]));
        $f['roles'][$label] = ['id'=>$id, 'state'=>$stateFile];
    }
    $pdo->prepare('INSERT INTO worker_profiles(user_id,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,service_lat,service_lng) VALUES (?,350,1.5,1,1,10.6765,122.9509)')->execute([$f['roles']['worker']['id']]);
    $profile = (int)$pdo->lastInsertId();
    $f['category'] = (int)$pdo->query('SELECT id FROM categories WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->prepare('INSERT INTO worker_services(worker_id,category_id) VALUES (?,?)')->execute([$profile,$f['category']]);
    for ($d=0;$d<7;$d++) $pdo->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00','20:00')")->execute([$profile,$d]);
    $f['date'] = date('Y-m-d', strtotime('+1 day')); $f['tag']=$tag;
    file_put_contents($file,json_encode($f)); echo "Synthetic role contexts prepared outside web root.\n"; exit;
}
$f = json_decode(file_get_contents($file),true);
foreach ($f['roles'] as $label=>$role) {
    $q=$pdo->prepare('SELECT id FROM users WHERE id=? AND email=?'); $q->execute([$role['id'],'lifecycle37-'.$f['tag'].'-'.$label.'@example.test']);
    if (!$q->fetchColumn()) throw new RuntimeException('Synthetic identity required.');
}
$q=$pdo->prepare('SELECT * FROM bookings WHERE customer_id=? AND worker_id=? ORDER BY id'); $q->execute([$f['roles']['customer']['id'],$f['roles']['worker']['id']]); $rows=$q->fetchAll();
if ($action === 'today') {
    $id=(int)($argv[2]??0);
    $pdo->prepare("UPDATE bookings SET scheduled_at=? WHERE id=? AND customer_id=? AND worker_id=? AND status='accepted' AND travel_started_at IS NULL")->execute([date('Y-m-d').' 15:00:00',$id,$f['roles']['customer']['id'],$f['roles']['worker']['id']]);
    echo "Controlled scheduled-day fixture applied.\n"; exit;
}
if ($action === 'stale') {
    $id=(int)($argv[2]??0); $b=current(array_filter($rows,fn($r)=>(int)$r['id']===$id));
    if (!$b || (int)$b['travel_started_at_ms'] > (int)floor(microtime(true)*1000)-61000) throw new RuntimeException('Travel session must be at least 61 seconds old.');
    $pdo->prepare('UPDATE worker_locations SET updated_at=DATE_SUB(NOW(),INTERVAL 61 SECOND),fix_timestamp_ms=? WHERE worker_id=? AND booking_id=?')->execute([(int)floor(microtime(true)*1000)-61000,$f['roles']['worker']['id'],$id]); echo "Synthetic fix aged.\n"; exit;
}
if ($action === 'alternates') {
    $bs=new BookingService($pdo,$f['roles']['customer']['id'],'customer'); $ids=[];
    foreach (['decline'=>3,'cancel'=>4,'expire'=>5,'reschedule'=>6,'manual'=>7] as $key=>$days) {
        $r=$bs->createBooking($f['roles']['customer']['id'],$f['roles']['worker']['id'],$f['category'],date('Y-m-d',strtotime("+$days days")).' 10:00:00','Synthetic alternate '.$key,'Synthetic service destination',10.6765,122.9509,null,false,1,true); $ids[$key]=$r['booking_id'];
    }
    $f['alternates']=$ids; file_put_contents($file,json_encode($f)); echo json_encode($ids); exit;
}
if ($action === 'expire') {
    $id=(int)$f['alternates']['expire'];
    $pdo->prepare("UPDATE bookings SET pending_expires_at=DATE_SUB(NOW(),INTERVAL 1 SECOND) WHERE id=? AND customer_id=? AND status='pending'")->execute([$id,$f['roles']['customer']['id']]);
    $r=(new BookingService($pdo,0,'system'))->expireStaleBookings(); echo json_encode(['expired'=>$r['expired_pending']]); exit;
}
$result=[];
foreach($rows as $b) {
    $q=$pdo->prepare('SELECT from_status,to_status,actor_role FROM booking_status_history WHERE booking_id=? ORDER BY id');$q->execute([$b['id']]);$history=$q->fetchAll();
    $q=$pdo->prepare('SELECT COUNT(*) FROM reviews WHERE booking_id=?');$q->execute([$b['id']]);$reviews=(int)$q->fetchColumn();
    $result[]=['id'=>(int)$b['id'],'status'=>$b['status'],'scheduled_at'=>$b['scheduled_at'],'deadline'=>$b['pending_expires_at'],'duration'=>(int)$b['estimated_duration_hours'],'rate'=>(float)$b['hourly_rate_snapshot'],'minimum'=>(float)$b['minimum_billable_hours_snapshot'],'estimate'=>(float)$b['estimated_labor_cost'],'pricing_method'=>$b['pricing_method'],'total'=>$b['total_price']===null?null:(float)$b['total_price'],'billable'=>$b['duration_hours']===null?null:(float)$b['duration_hours'],'arrival'=>$b['arrival_method'],'travel_ms'=>$b['travel_started_at_ms']===null?null:(int)$b['travel_started_at_ms'],'history'=>$history,'reviews'=>$reviews];
}
if ($action === 'verify') {
    $checks=0;$check=function(bool $ok,string $label)use(&$checks){if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;echo 'PASS: '.$label.PHP_EOL;};
    $main=$result[0]??[];
    $check(($main['status']??'')==='completed'&&$main['total']===525.0&&$main['billable']===1.5,'browser completion persisted correct minimum-aware final bill');
    $check($main['reviews']===1,'browser review persisted exactly once');
    $check($main['arrival']==='manual','independent arrival provenance preserved');
    foreach(['accepted','in_progress','completed']as$to){$events=array_filter($main['history'],fn($h)=>$h['to_status']===$to&&$h['from_status']!==$to);$check(count($events)===1,'one lifecycle transition to '.$to);}
    foreach($result as$b)$check($b['duration']===1&&$b['rate']===350.0&&$b['minimum']===1.5&&$b['estimate']===525.0&&$b['pricing_method']==='hourly','persisted browser booking snapshots unchanged');
    $q=$pdo->prepare('SELECT total_jobs,total_earnings,avg_rating FROM worker_profiles WHERE user_id=?');$q->execute([$f['roles']['worker']['id']]);$profile=$q->fetch();
    $check((int)$profile['total_jobs']===1&&(float)$profile['total_earnings']===525.0&&(float)$profile['avg_rating']===5.0,'worker job/earnings/rating aggregates reflect committed browser workflow');
    if(isset($f['alternates'])) {
        $byId=array_column($result,null,'id');
        foreach(['decline'=>'declined','cancel'=>'cancelled','expire'=>'cancelled','reschedule'=>'accepted','manual'=>'arrived']as$key=>$status)$check(($byId[$f['alternates'][$key]]['status']??null)===$status,'alternate '.$key.' persisted expected state');
        $manual=$byId[$f['alternates']['manual']];$events=array_filter($manual['history'],fn($h)=>$h['to_status']==='arrived'&&$h['actor_role']==='admin');$check(count($events)===1,'independent administrator approval recorded once');
    }
    echo "All $checks read-only browser/database consistency checks passed.\n";exit;
}
echo json_encode(['database'=>DB_NAME,'bookings'=>$result]);
