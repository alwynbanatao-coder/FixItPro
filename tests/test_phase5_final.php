<?php
require_once __DIR__.'/test_guard.php';
if(DB_NAME!=='fixitpro_phase5_final_run_test')throw new RuntimeException('Exact isolated DB required.');
require_once __DIR__.'/../includes/config.php';
if(($argv[1]??'')==='init'){
    $server=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $q=$server->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?');$q->execute([DB_NAME]);
    if($q->fetchColumn())throw new RuntimeException('Refusing existing database.');
    $server->exec('CREATE DATABASE `fixitpro_phase5_final_run_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    require_once __DIR__.'/phase5_final_bootstrap.php';
    $sql=file_get_contents(__DIR__.'/../db/install.sql');
    if(preg_match('/(?:^|;)\s*(DROP|DELETE|TRUNCATE|USE|ALTER)\b/i',$sql))throw new RuntimeException('Unexpected installer operation.');
    getDB()->exec($sql);echo 'Fresh canonical schema initialized in '.DB_NAME." after identity verification.\n";exit;
}
require_once __DIR__.'/phase5_final_bootstrap.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/classes/BookingService.php';
$pdo=getDB();$checks=0;
function check51(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;echo 'PASS: '.$label."\n";}
if(($argv[1]??'')==='changes'){
    $f=json_decode(file_get_contents(getenv('PHASE5_FINAL_PRIVATE_DIR').'/fixture.json'),true);
    $worker=(int)$f['roles']['worker']['id'];$customer=(int)$f['roles']['customer']['id'];
    $q=$pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=?');$q->execute([$worker]);$profile=(int)$q->fetchColumn();
    $pdo->prepare('UPDATE worker_services SET category_id=? WHERE worker_id=? AND category_id=1')->execute([$f['inactive_category'],$profile]);
    try {
        $rejected=false;try{(new BookingService($pdo,$customer,'customer'))->createBooking($customer,$worker,1,$f['date'].' 08:00:00','Synthetic changed offering','Synthetic destination',10.668,123.065,null,false,1);}catch(Exception $e){$rejected=true;}
        check51($rejected,'removed offering rejects stale booking creation');
        $q=$pdo->prepare('SELECT * FROM bookings WHERE id=?');$q->execute([$f['booking']]);$booking=$q->fetch();
        $rejected=false;try{(new BookingService($pdo,$worker,'worker'))->accept($booking);}catch(Exception $e){$rejected=true;}
        check51($rejected,'removed offering rejects pending booking acceptance');
        $q->execute([$f['booking']]);$after=$q->fetch();check51($after['status']==='pending'&&$after['estimated_labor_cost']===$booking['estimated_labor_cost'],'rejection preserves pending status and pricing');
    } finally {
        $pdo->prepare('UPDATE worker_services SET category_id=1 WHERE worker_id=? AND category_id=?')->execute([$profile,$f['inactive_category']]);
    }
    $noPin=(int)$f['variants']['nopin'];
    $options=['category_id'=>1,'lat'=>10.668,'lng'=>123.065,'estimated_duration_hours'=>1];
    check51((new AppointmentValidator($pdo))->validateAppointment($noPin,$f['date'].' 10:00:00',$options)['valid'],'missing public worker pin does not impose a new direct-booking restriction');
    $created=(new BookingService($pdo,$customer,'customer'))->createBooking($customer,$noPin,1,$f['date'].' 10:00:00','Synthetic direct booking without public base','Synthetic street, Alangilan, Bacolod City',10.668,123.065,null,false,1,true);
    $q=$pdo->prepare('SELECT lat,lng,estimated_labor_cost FROM bookings WHERE id=?');$q->execute([$created['booking_id']]);$direct=$q->fetch();
    check51((float)$direct['lat']===10.668&&(float)$direct['lng']===123.065&&(float)$direct['estimated_labor_cost']===525.0,'direct booking without public pin preserves confirmed customer destination and pricing');
    echo "All $checks stale-service checks passed.\n";exit;
}
if(($argv[1]??'')==='verify'){
    $f=json_decode(file_get_contents(getenv('PHASE5_FINAL_PRIVATE_DIR').'/fixture.json'),true);
    $q=$pdo->prepare('SELECT * FROM bookings WHERE customer_id=? AND worker_id='.(int)$f['roles']['worker']['id'].' ORDER BY id');$q->execute([$f['roles']['customer']['id']]);$rows=$q->fetchAll();
    check51(count($rows)===3,'browser created exactly one additional booking; rejected submissions created no rows');
    $last=$rows[2];check51((float)$last['lat']===10.668&&(float)$last['lng']===123.065&&(int)$last['destination_confirmed']===1,'HTTP citywide destination persisted');
    check51((float)$last['estimated_labor_cost']===525.0&&(float)$last['minimum_billable_hours_snapshot']===1.5,'HTTP pricing snapshot unchanged');
    check51($last['travel_started_at']===null&&$last['arrival_verified_at']===null,'booking did not activate travel or arrival');
    check51($last['status']==='accepted'&&$last['scheduled_at']===$f['date'].' 15:00:00'&&(float)$last['estimated_duration_hours']===1.0,'visible form booking accepted with original schedule and duration');
    $q=$pdo->prepare('SELECT to_status FROM booking_status_history WHERE booking_id=? ORDER BY id');$q->execute([$last['id']]);check51($q->fetchAll(PDO::FETCH_COLUMN)===['pending','accepted'],'exactly one creation and acceptance history transition');
    $q=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE dedupe_key=?');$q->execute(['booking:'.$last['id'].':accepted:'.$f['roles']['customer']['id']]);check51((int)$q->fetchColumn()===1,'one deduplicated acceptance notification');
    $q=$pdo->prepare('SELECT COUNT(*) FROM worker_locations WHERE worker_id=?');$q->execute([$f['roles']['worker']['id']]);check51((int)$q->fetchColumn()===0,'map/discovery did not create live GPS');
    echo "All $checks read-only browser/database checks passed.\n";exit;
}
$polygon=getBacolodBoundaryPolygon();check51(count($polygon)===547,'verified OSM ring loaded');
$points=[['centre',10.6765,122.9509,true],['Bata',10.7100,122.9640,true],['Alangilan',10.6680,123.0650,true],['Manila',14.5995,120.9842,false],['north',10.8,122.96,false],['invalid',91,122,false],['nan',NAN,122,false],['infinite',INF,122,false],['array',[],122,false],['missing',null,null,false],['partial',10.6,null,false],['junk','10.6oops',122,false]];
foreach($points as[$name,$lat,$lng,$expected])check51(isWithinBacolodBoundary($lat,$lng)===$expected,'boundary '.$name);
// Source-defined edge, plus points 1e-6 degrees to either side (~0.1m).
$a=$polygon[0];$b=$polygon[1];$mid=[($a[0]+$b[0])/2,($a[1]+$b[1])/2];
$dx=$b[1]-$a[1];$dy=$b[0]-$a[0];$len=hypot($dx,$dy);$left=[$mid[0]+$dx/$len*1e-6,$mid[1]-$dy/$len*1e-6];$right=[$mid[0]-$dx/$len*1e-6,$mid[1]+$dy/$len*1e-6];
check51(isWithinBacolodBoundary(...$a)&&isWithinBacolodBoundary(...$mid),'mapped vertex and edge included');
check51(isWithinBacolodBoundary(...$left)!==isWithinBacolodBoundary(...$right),'near edge opposite sides distinguished');
$tag=bin2hex(random_bytes(5));$fixture=['roles'=>[],'date'=>date('Y-m-d',strtotime('+7 days')),'points'=>compact('a','mid','left','right')];
foreach(['customer','worker']as$role){$password=bin2hex(random_bytes(14)).'A!';$email="geofence-$tag-$role@example.test";$pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')->execute(['Synthetic '.ucfirst($role),$email,password_hash($password,PASSWORD_DEFAULT),$role]);$fixture['roles'][$role]=['id'=>(int)$pdo->lastInsertId(),'email'=>$email,'password'=>$password];}
$worker=$fixture['roles']['worker']['id'];$customer=$fixture['roles']['customer']['id'];
$pdo->prepare('INSERT INTO worker_profiles(user_id,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,service_radius_km,service_lat,service_lng) VALUES (?,350,1.5,1,1,1,10.7100,122.9640)')->execute([$worker]);$profile=(int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO worker_services(worker_id,category_id) VALUES (?,1)')->execute([$profile]);
for($day=0;$day<7;$day++)$pdo->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00:00','19:00:00')")->execute([$profile,$day]);
$v=new AppointmentValidator($pdo);$schedule=$fixture['date'].' 13:00:00';$options=['category_id'=>1,'lat'=>10.6680,'lng'=>123.0650,'estimated_duration_hours'=>1];
check51(AppointmentValidator::haversine(10.7100,122.9640,10.6680,123.0650)>1,'different barangay fixture exceeds legacy 1km radius');
check51($v->validateAppointment($worker,$schedule,$options)['valid'],'citywide appointment beyond radius allowed');
foreach([['lat'=>10.8,'lng'=>122.96],['lat'=>10.6],['lat'=>'bad','lng'=>122],['lat'=>[], 'lng'=>122]]as$bad)check51(!$v->validateAppointment($worker,$schedule,$bad)['valid'],'invalid/outside appointment rejected');
check51(!$v->validateAppointment($worker,$schedule,array_merge($options,['category_id'=>2]))['valid'],'service eligibility retained');
$service=new BookingService($pdo,$customer,'customer');
$created=$service->createBooking($customer,$worker,1,$schedule,'Synthetic cross-city repair','Synthetic street, Alangilan, Bacolod City',10.6680,123.0650,null,false,1,true);
$fixture['booking']=(int)$created['booking_id'];
$q=$pdo->prepare('SELECT * FROM bookings WHERE id=?');$q->execute([$fixture['booking']]);$row=$q->fetch();
check51((float)$row['estimated_labor_cost']===525.0&&(float)$row['hourly_rate_snapshot']===350.0,'citywide booking pricing unchanged');
foreach([[10.8,122.96],[NAN,122.96],[10.6,null],[null,null]]as[$lat,$lng]){
    $rejected=false;try{$service->createBooking($customer,$worker,1,$fixture['date'].' 17:00:00','Synthetic rejected repair','Unconfirmed address',$lat,$lng,null,false,1);}catch(InvalidArgumentException $e){$rejected=true;}
    check51($rejected,'service rejects invalid/outside or undeclared location');
}
$addressOnly=$service->createBooking($customer,$worker,1,$fixture['date'].' 17:00:00','Synthetic address-only repair','Synthetic street, Alangilan, Bacolod City',null,null,null,false,1,true);
$q->execute([$addressOnly['booking_id']]);$row=$q->fetch();check51($row['lat']===null&&$row['lng']===null&&(int)$row['destination_confirmed']===0,'address-only remains uncertain without invented GPS pin');
check51(!$v->validateAppointment($worker,$schedule,$options)['valid'],'duration reservation still blocks overlap');
check51(SHARED_GEOFENCE_RADIUS_METERS===100.0&&MAX_ARRIVAL_ACCURACY_METERS===50.0,'arrival thresholds unchanged');

$fixture['variants']=[];
foreach(['offline','closed','unapproved','inactive','unverified','noservice','nopin','outsidepin','shortshift','other','occupied','inactivecategory','busy','precisionfar','precisionclose','rated'] as $kind){
 $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,'worker',1,1,NOW())")->execute(['Synthetic '.$kind,"discovery-$tag-$kind@example.test",password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
 $id=(int)$pdo->lastInsertId();$fixture['variants'][$kind]=$id;
 $pdo->prepare('INSERT INTO worker_profiles(user_id,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,service_radius_km,service_lat,service_lng) VALUES (?,350,1.5,1,1,1,10.7100,122.9640)')->execute([$id]);$pid=(int)$pdo->lastInsertId();
 if($kind!=='noservice')$pdo->prepare('INSERT INTO worker_services(worker_id,category_id) VALUES (?,?)')->execute([$pid,$kind==='other'?2:1]);
 for($d=0;$d<7;$d++)$pdo->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00:00',?)")->execute([$pid,$d,$kind==='shortshift'?'14:00:00':'19:00:00']);
 if(in_array($kind,['offline','closed']))$pdo->prepare('UPDATE worker_profiles SET is_available=0,accepts_advance_booking=? WHERE id=?')->execute([$kind==='offline'?1:0,$pid]);
 if($kind==='unapproved')$pdo->prepare('UPDATE users SET is_verified=0 WHERE id=?')->execute([$id]);
 if($kind==='inactive')$pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$id]);
 if($kind==='unverified')$pdo->prepare('UPDATE users SET email_verified_at=NULL WHERE id=?')->execute([$id]);
 if($kind==='nopin')$pdo->prepare('UPDATE worker_profiles SET service_lat=NULL,service_lng=NULL WHERE id=?')->execute([$pid]);
 if($kind==='outsidepin')$pdo->prepare('UPDATE worker_profiles SET service_lat=10.8 WHERE id=?')->execute([$pid]);
}

$pdo->prepare('INSERT INTO categories(name,is_active) VALUES (?,0)')->execute(['Synthetic inactive category '.$tag]);$inactiveCategory=(int)$pdo->lastInsertId();
$q=$pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=?');$q->execute([$fixture['variants']['inactivecategory']]);$pid=(int)$q->fetchColumn();
$pdo->prepare('UPDATE worker_services SET category_id=? WHERE worker_id=?')->execute([$inactiveCategory,$pid]);
$fixture['inactive_category']=$inactiveCategory;
foreach([['08:00:00',8],['17:00:00',2]] as [$time,$hours])$pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,status,address,estimated_duration_hours) VALUES (?,?,1,?,'accepted','Synthetic occupied address',?)")->execute([$customer,$fixture['variants']['occupied'],$fixture['date'].' '.$time,$hours]);
$pdo->prepare('UPDATE worker_profiles SET lat=10.6765,lng=122.9509,avg_rating=5 WHERE user_id IN (?,?)')->execute([$fixture['variants']['nopin'],$fixture['variants']['unapproved']]);
$pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,status,address,estimated_duration_hours) VALUES (?,?,1,?,'in_progress','Synthetic current job',1)")->execute([$customer,$fixture['variants']['busy'],date('Y-m-d',strtotime('-1 day')).' 08:00:00']);
$pdo->prepare('UPDATE worker_profiles SET service_lat=10.710001 WHERE user_id=?')->execute([$fixture['variants']['precisionfar']]);
for($i=0;$i<5;$i++){
 $pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,status,address,estimated_duration_hours) VALUES (?,?,1,?,'completed','Synthetic reviewed job',1)")->execute([$customer,$fixture['variants']['rated'],date('Y-m-d',strtotime('-10 days')).' 08:00:00']);$bid=(int)$pdo->lastInsertId();
 $pdo->prepare('INSERT INTO reviews(booking_id,customer_id,worker_id,rating,comment) VALUES (?,?,?,5,?)')->execute([$bid,$customer,$fixture['variants']['rated'],'Synthetic eligible customer review']);
}
// Stale approval is revalidated by creation; restore only this synthetic worker afterward.
$pdo->prepare('UPDATE users SET is_verified=0 WHERE id=?')->execute([$worker]);
$rejected=false;try{$service->createBooking($customer,$worker,1,$fixture['date'].' 08:00:00','Synthetic stale booking','Synthetic street',10.668,123.065,null,false,1);}catch(Exception $e){$rejected=true;}
check51($rejected,'stale approval rejected by booking service');
$pdo->prepare('UPDATE users SET is_verified=1 WHERE id=?')->execute([$worker]);
$private=getenv('PHASE5_FINAL_PRIVATE_DIR');if(!$private||!is_dir($private))throw new RuntimeException('External fixture directory required.');
file_put_contents($private.'/fixture.json',json_encode($fixture),LOCK_EX);
echo "All $checks geofence checks passed; fixtures retained only in ".DB_NAME.".\n";
