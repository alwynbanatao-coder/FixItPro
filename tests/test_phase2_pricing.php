<?php
ob_start();
putenv('FIXITPRO_PHASE3B_TEST=0');
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';
require_once __DIR__ . '/../includes/customer_declarations.php';
require_once __DIR__ . '/../includes/overtime_approval.php';

$pdo = getDB();
if (($argv[1] ?? '') === 'browser') {
    $fixture=[];
    foreach (['worker','customer'] as $role) {
        $q=$pdo->prepare("SELECT id FROM users WHERE role=? AND email LIKE 'pricing-%' AND is_active=1 ORDER BY id DESC LIMIT 1");
        $q->execute([$role]); $id=(int)$q->fetchColumn();
        if (!$id) throw new RuntimeException('Run the pricing suite before browser checks.');
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        $sid=bin2hex(random_bytes(16)); session_id($sid); session_start();
        $_SESSION=['user_id'=>$id,'user_role'=>$role,'csrf_token'=>bin2hex(random_bytes(32))];
        session_write_close(); $fixture[$role]=['id'=>$id,'sid'=>$sid];
    }
    $fixture['category']=(int)$pdo->query('SELECT id FROM categories WHERE is_active=1 LIMIT 1')->fetchColumn();
    echo json_encode($fixture); exit;
}
if (($argv[1] ?? '') === 'race') {
    try {
        (new BookingService($pdo,(int)$argv[2],ROLE_CUSTOMER))->createBooking((int)$argv[2],(int)$argv[3],(int)$argv[4],$argv[5],
            'Synthetic concurrent booking for an isolated slot test', 'Synthetic address',10.6765,122.9509,null,false,3,true);
        echo 'created';
    } catch (Exception $e) { echo 'rejected'; }
    exit;
}
$checks=0;
function phase2Check(bool $ok,string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL: '.$message);
    ++$checks; echo 'PASS: '.$message.PHP_EOL;
}
function phase2Reject(callable $operation): bool {
    try { $operation(); } catch (Exception $e) { return true; }
    return false;
}
$catalogPdo=new PDO('sqlite::memory:');
$catalogPdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$catalogPdo->exec('CREATE TABLE service_catalog (category_id INTEGER, is_active INTEGER, reference_price_lower REAL, reference_price_upper REAL, reference_price_unit TEXT)');
$catalogPdo->exec("INSERT INTO service_catalog VALUES (31,1,100,500,'Hour')");
BookingPricing::assertLegacyPriceWithinCatalog($catalogPdo,31,100,100);
BookingPricing::assertLegacyPriceWithinCatalog($catalogPdo,31,500,500);
phase2Check(phase2Reject(fn()=>BookingPricing::assertLegacyPriceWithinCatalog($catalogPdo,31,99,99)),'legacy hourly rate below the configured service floor is rejected');
phase2Check(phase2Reject(fn()=>BookingPricing::assertLegacyPriceWithinCatalog($catalogPdo,31,501,501)),'legacy hourly rate above the configured service ceiling is rejected');
$suffix=bin2hex(random_bytes(6));
$ids=[];
foreach (['customer','worker','worker2','worker3','admin'] as $label) {
    $role=str_starts_with($label,'worker')?'worker':$label;
    $pdo->prepare('INSERT INTO users (name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?, ?,1,1,NOW())')
        ->execute(['Pricing '.ucfirst($label),"pricing-$suffix-$label@example.test",password_hash('SyntheticPass123!',PASSWORD_DEFAULT),$role]);
    $ids[$label]=(int)$pdo->lastInsertId();
}
$pdo->prepare("UPDATE users SET phone='09123456789',address='Near a synthetic public landmark',default_barangay='Villamonte',default_landmark='Synthetic landmark',default_lat=10.6680,default_lng=122.9980 WHERE id=?")
    ->execute([$ids['customer']]);
saveCustomerDeclarations($pdo,$ids['customer'],['adult_declared'=>true,'terms_accepted'=>true,'safety_accepted'=>true]);
$category=(int)$pdo->query('SELECT id FROM categories WHERE id=8 AND is_active=1')->fetchColumn();
if (!$category) throw new RuntimeException('The isolated price fixture requires the general Moving category.');
foreach (['worker'=>[350,2],'worker2'=>[450,1],'worker3'=>[400,1.5]] as $label=>[$rate,$min]) {
    $pdo->prepare("INSERT INTO worker_profiles (user_id,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,service_lat,service_lng,bio,experience_years,resume_completed_at,safety_pledge_agreed_at) VALUES (?,?,?,1,1,10.6765,122.9509,'Synthetic moving service profile.',2,NOW(),NOW())")->execute([$ids[$label],$rate,$min]);
    $profile=(int)$pdo->lastInsertId(); $ids[$label.'_profile']=$profile;
    $pdo->prepare("INSERT INTO worker_services (worker_id,category_id,status,hourly_rate,declared_skills,declared_tools,safety_pledged_at) VALUES (?,?,'eligible',?,'Synthetic moving and packing skills','Moving blankets and hand tools',NOW())")->execute([$profile,$category,$rate]);
    for ($day=0;$day<7;$day++) $pdo->prepare("INSERT INTO worker_schedule (worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00','20:00')")->execute([$profile,$day]);
}
$customer=new BookingService($pdo,$ids['customer'],ROLE_CUSTOMER);
$worker=new BookingService($pdo,$ids['worker'],ROLE_WORKER);
$date=fn(int $days,string $time='08:00:00')=>date('Y-m-d '.$time,strtotime("+$days days"));
$row=fn(int $id)=>$pdo->query('SELECT * FROM bookings WHERE id='.$id)->fetch();
$prohibitedLegacyRejected=phase2Reject(fn()=>$customer->createBooking($ids['customer'],$ids['worker'],$category,$date(24),
    'Please remove explosives from this moving job','Synthetic Bacolod address',10.6765,122.9509,null,false,1,true));
phase2Check($prohibitedLegacyRejected,'legacy prohibited-scope request is rejected');
$ambiguousLegacy=$customer->createBooking($ids['customer'],$ids['worker'],$category,$date(25,'10:00:00'),
    'I am not sure about these moving items; please assess everything','Synthetic Bacolod address',10.6765,122.9509,null,false,1,true);
$ambiguousLegacyRow=$row((int)$ambiguousLegacy['booking_id']);
phase2Check((int)$ambiguousLegacyRow['requires_admin_review']===1
    && (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=".(int)$ambiguousLegacyRow['id']." AND reason LIKE 'Scope review required:%'")->fetchColumn()===1,
    'legacy ambiguous-scope request receives a review flag and audit event');
$create=function(string $label,int $day,mixed $duration,string $time='08:00:00') use($customer,$ids,$category,$date,$row):array {
    $created=$customer->createBooking($ids['customer'],$ids[$label],$category,$date($day,$time), 'Synthetic pricing regression work for a home service','Synthetic Bacolod address',10.6765,122.9509,null,false,$duration,true);
    return $row($created['booking_id']);
};
$bookings=[];
foreach ([1=>700,2=>700,3=>1050] as $hours=>$expected) {
    $b=$create('worker',2+$hours,$hours); $bookings[$hours]=$b;
    phase2Check((float)$b['estimated_labor_cost']===$expected*1.0 && (int)$b['estimated_duration_hours']===$hours,'350/hour with 2-hour minimum; estimate for '.$hours.' hours');
    phase2Check($b['total_price']===null && $b['duration_hours']===null,'final billing initially unset');
}
$b2=$create('worker2',6,3); $b3=$create('worker3',6,1);
phase2Check((float)$b2['estimated_labor_cost']===1350.0,'different hourly rate remains inside the configured service range');
phase2Check((float)$b3['estimated_labor_cost']===600.0,'different fractional worker minimum remains inside the configured service range');
phase2Check(BookingPricing::minimumDuration('1.5')===1.5,'half-hour worker minimum accepted');
foreach (['0','-1','1.5','1.0','9','NaN','1e2',[],null] as $bad) {
    phase2Check(phase2Reject(fn()=>$create('worker',7,$bad)),'reject manipulated duration '.gettype($bad));
}
foreach (['0','-1','8.5','1.25',[],null] as $bad) {
    phase2Check(phase2Reject(fn()=>BookingPricing::minimumDuration($bad)),'reject invalid worker minimum '.gettype($bad));
}
$long=$create('worker',8,3);
$worker->accept($long);
phase2Check(phase2Reject(fn()=>$create('worker',8,1,'10:00:00')),'existing 3-hour reservation blocks 10:00');
$short=$create('worker',9,1);
$adjacent=$create('worker',9,1,'10:00:00');
phase2Check((int)$adjacent['id']>0,'one-hour reservation does not impose two-hour minimum scheduling');
$slots=$customer->getAvailableSlots($ids['worker'],substr($date(8),0,10),1);
phase2Check(!$slots['slots'][1]['available'],'slot listing respects existing reservation duration');
$slotsShort=$customer->getAvailableSlots($ids['worker'],substr($date(20),0,10),1);
$slotsLong=$customer->getAvailableSlots($ids['worker'],substr($date(20),0,10),4);
$atSevenPm=static function(array $slots): ?array { foreach($slots['slots'] as $slot) if(($slot['time']??'')==='19:00') return $slot; return null; };
$shortAtSeven=$atSevenPm($slotsShort); $longAtSeven=$atSevenPm($slotsLong);
phase2Check($shortAtSeven!==null&&!empty($shortAtSeven['available'])&&$longAtSeven!==null&&empty($longAtSeven['available']),'requested duration changes end-of-shift availability at 7 PM');
phase2Check(phase2Reject(fn()=>$create('worker',21,4,'17:00:00')),'entire selected interval must fit shift');
phase2Check(phase2Reject(fn()=>$create('worker',21,8,'17:00:00')),'eight-hour request exceeding the configured job-price ceiling is rejected');

// Capture trusted DB prices even if callers supply forged browser price fields.
$_POST=['hourly_rate'=>'0.01','estimated_labor_cost'=>'0.01','total_price'=>'0.01'];
$trusted=$create('worker',22,3);
phase2Check((float)$trusted['estimated_labor_cost']===1050.0 && (float)$trusted['hourly_rate_snapshot']===350.0,'client supplied prices ignored');
$pdo->prepare('UPDATE worker_profiles SET hourly_rate=300,minimum_billable_hours=4 WHERE user_id=?')->execute([$ids['worker']]);
$pdo->prepare('UPDATE worker_services SET hourly_rate=300 WHERE worker_id=? AND category_id=?')->execute([$ids['worker_profile'],$category]);
$first=$row((int)$bookings[1]['id']);
phase2Check((float)$first['hourly_rate_snapshot']===350.0 && (float)$first['minimum_billable_hours_snapshot']===2.0,'worker changes cannot rewrite pricing snapshot');
$later=$create('worker',23,1);
phase2Check((float)$later['estimated_labor_cost']===1200.0,'new bookings use updated rate and minimum within the service-price ceiling');

// Full customer request -> acceptance -> travel -> arrival -> start -> completion.
$worker->accept($first); $first=$row((int)$first['id']);
$pdo->prepare('UPDATE bookings SET scheduled_at=NOW() WHERE id=?')->execute([$first['id']]); // Travel now requires the scheduled Manila day.
$worker->startTravel((int)$first['id']); $first=$row((int)$first['id']);
require_once __DIR__ . '/arrival_fixture.php';
confirmSyntheticArrival($pdo, $worker, (int)$first['id']); $first=$row((int)$first['id']);
$worker->start($first);
$pdo->prepare('UPDATE bookings SET started_at=DATE_SUB(NOW(),INTERVAL 30 MINUTE) WHERE id=?')->execute([$first['id']]);
$proofFile=tempnam(sys_get_temp_dir(),'phase2-proof-');
file_put_contents($proofFile,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII='));
$proof=['name'=>'synthetic.png','tmp_name'=>$proofFile,'size'=>filesize($proofFile),'error'=>UPLOAD_ERR_OK];
$totalsStmt=$pdo->prepare('SELECT total_jobs,total_earnings FROM worker_profiles WHERE user_id=?');
$totalsStmt->execute([$ids['worker']]); $totalsBefore=$totalsStmt->fetch();
$worker->complete($row((int)$first['id']),$proof); $done=$row((int)$first['id']);
$totalsStmt->execute([$ids['worker']]); $totalsAfter=$totalsStmt->fetch();
phase2Check((int)$totalsAfter['total_jobs']===(int)$totalsBefore['total_jobs']+1 && $totalsAfter['total_earnings']===$totalsBefore['total_earnings'],'completion counts the job without inventing earned income');
phase2Check(phase2Reject(fn()=>$worker->complete($done,$proof)),'repeated completion is rejected');
$totalsStmt->execute([$ids['worker']]); $duplicateTotals=$totalsStmt->fetch();
phase2Check($duplicateTotals===$totalsAfter,'repeated completion does not change job or earnings totals');
phase2Check($done['status']==='completed' && $done['total_price']===null && $done['duration_hours']===null,'completion does not calculate or record a final payment');
phase2Check((float)$done['estimated_labor_cost']===700.0 && (int)$done['estimated_duration_hours']===1 && abs((float)$done['actual_duration_hours']-0.5)<0.01,'original estimate and actual work duration remain separate');
phase2Check((float)$done['hourly_rate_snapshot']===350.0 && (float)$done['minimum_billable_hours_snapshot']===2.0,'completion preserves booking price snapshots');
phase2Check(BookingPricing::laborCost('0.01',1,1.5)===0.02,'estimated pricing retains integer-cent half-up rounding');
$longJob=$create('worker',24,3);
$pdo->prepare("UPDATE bookings SET status='in_progress',started_at=DATE_SUB(NOW(),INTERVAL 13 HOUR) WHERE id=?")->execute([$longJob['id']]);
$worker->complete($row((int)$longJob['id']),$proof); $longJob=$row((int)$longJob['id']);
phase2Check($longJob['status']==='completed' && (int)$longJob['requires_admin_review']===0 && $longJob['total_price']===null && (float)$longJob['actual_duration_hours']>=13,'long job completes without overtime charge or billing review');
phase2Check(phase2Reject(fn()=>approveOvertimeBilling($pdo,$ids['admin'],[])),'retired overtime approval rejects requests');
$pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,started_at,total_price,duration_hours) VALUES (?,?,?,NOW(),'Synthetic historical job','in_progress',DATE_SUB(NOW(),INTERVAL 30 MINUTE),350,1)")->execute([$ids['customer'],$ids['worker'],$category]);
$legacyId=(int)$pdo->lastInsertId(); $legacy=$row($legacyId);
phase2Check(BookingPricing::reservationHours($legacy)===2.0 && !BookingPricing::hasSnapshot($legacy),'legacy reservation fallback without fabricated snapshots');
$worker->complete($legacy,$proof); $legacy=$row($legacyId);
phase2Check($legacy['status']==='completed' && $legacy['hourly_rate_snapshot']===null && $legacy['estimated_labor_cost']===null && (float)$legacy['total_price']===350.0 && (float)$legacy['duration_hours']===1.0,'legacy completion preserves historical financial fields without requiring billing review');

// Reschedules retain both the working interval and pricing agreement.
$proposal=$bookings[3]; $worker->accept($proposal); $worker->reschedule($row((int)$proposal['id']),$date(25,'17:00:00'));
$customer->acceptReschedule($row((int)$proposal['id']));
$rescheduled=$row((int)$proposal['id']);
phase2Check((int)$rescheduled['estimated_duration_hours']===3 && (float)$rescheduled['hourly_rate_snapshot']===350.0 && $rescheduled['status']==='accepted','reschedule preserves duration and original pricing');

// Independent processes compete for overlapping intervals on the same worker.
session_write_close(); $children=[];
foreach (['08:00:00','10:00:00'] as $time) {
    $p=proc_open([PHP_BINARY,__FILE__,'race',(string)$ids['customer'],(string)$ids['worker'],(string)$category,$date(26,$time)],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($p)) throw new RuntimeException('Cannot start concurrency worker');
    fclose($pipes[0]); $children[]=[$p,$pipes];
}
$outcomes=[];
foreach ($children as [$p,$pipes]) {
    $outcomes[]=trim(stream_get_contents($pipes[1])); $errors=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    phase2Check(proc_close($p)===0 && $errors==='','concurrent booking process completes');
}
sort($outcomes);
phase2Check($outcomes===['created','rejected'],'concurrent overlapping requests cannot both reserve worker');
echo "All $checks Phase 2 pricing checks passed. Synthetic fixtures retained in ".DB_NAME." only.\n";
