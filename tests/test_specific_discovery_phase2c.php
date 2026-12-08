<?php
require_once __DIR__.'/test_guard.php';
session_set_save_handler(fn()=>true,fn()=>true,fn()=>'',fn()=>true,fn()=>true,fn()=>0);
// Reuse isolated Phase 2B fixtures and their complete row restoration.
require_once __DIR__.'/../includes/classes/SpecificServiceDiscovery.php';
require_once __DIR__.'/../includes/customer_declarations.php';
function phase2cChecks(PDO $p,WorkerSpecificServiceManagement $m,int $uid,int $wid,int $sid,int $tech,int $cert,int $customer):void {
    foreach(['','0','1,1','-1','x','999999'] as $raw)reject2b(fn()=>SpecificServiceDiscovery::search($p,['services'=>$raw],BACOLOD_LAT,BACOLOD_LNG),'Invalid or duplicate specific selections: '.$raw);
    $legacy=(int)$p->query('SELECT COUNT(*) FROM customer_declarations')->fetchColumn();
    $cutoverOn = BookingPricing::specificQuoteEnabled($p);
    $html=render2b($customer,'customer','discover');check2b(substr_count($html,'name="services"')===25&&str_contains($html,$cutoverOn?'Book a service':'Specific-service booking is awaiting'),'Customer discovery renders the 25 active catalog services aligned with cutover state');
    foreach(['adult_declared','terms_accepted','safety_accepted'] as $missing){$d=['adult_declared'=>'1','terms_accepted'=>'1','safety_accepted'=>'1'];unset($d[$missing]);reject2b(fn()=>validateCustomerDeclarations($d),'Missing declaration rejected: '.$missing);}
    reject2b(fn()=>assertCustomerDeclarations($p,$customer),'Legacy acceptance is not fabricated');
    saveCustomerDeclarations($p,$customer,['adult_declared'=>'1','terms_accepted'=>'1','safety_accepted'=>'1']);assertCustomerDeclarations($p,$customer);check2b((int)$p->query('SELECT COUNT(*) FROM customer_declarations')->fetchColumn()===$legacy+1,'Explicit customer completion recorded');
    $p->prepare('DELETE FROM customer_declarations WHERE user_id=?')->execute([$customer]);
    $registration=['role'=>'customer','name'=>'Synthetic New Customer','email'=>bin2hex(random_bytes(8)).'@example.test','phone'=>'09123456789','password'=>'disabled','adult_declared'=>true,'terms_accepted'=>true,'safety_accepted'=>true];
    $new=registerVerifiedAccount($p,$registration);$newId=(int)$new['id'];
    try{$q=$p->prepare('SELECT email_verified_at,is_verified FROM users WHERE id=?');$q->execute([$newId]);$newRow=$q->fetch();assertCustomerDeclarations($p,$newId);check2b($newRow['email_verified_at']!==null&&(int)$newRow['is_verified']===0,'Email-OTP account creation records declarations without granting identity verification');}
    finally{$p->prepare('DELETE FROM customer_declarations WHERE user_id=?')->execute([$newId]);$p->prepare('DELETE FROM users WHERE id=?')->execute([$newId]);}
    $p->prepare('UPDATE worker_profiles SET service_lat=?,service_lng=?,is_available=0,accepts_advance_booking=1 WHERE id=?')->execute([BACOLOD_LAT,BACOLOD_LNG,$wid]);
    for($day=0;$day<7;$day++)$p->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00:00','18:00:00')")->execute([$wid,$day]);
    $p->prepare("UPDATE worker_specific_services SET approval_status='approved',is_active=1 WHERE worker_id=? AND service_id IN (?,?)")->execute([$wid,$sid,$tech]);
    $search=['services'=>"$sid,$tech",'date'=>date('Y-m-d',strtotime('+2 days')),'slot'=>'10:00'];
    $result=SpecificServiceDiscovery::search($p,$search,BACOLOD_LAT,BACOLOD_LNG);check2b(in_array($uid,array_column($result['workers'],'id'),true),'ALL approved and activated services discoverable for offline future worker');
    $worker=array_values(array_filter($result['workers'],fn($r)=>$r['id']===$uid))[0];check2b(!isset($worker['phone'],$worker['address'],$worker['hourly_rate'])&&$worker['avg_rating']===null&&count($worker['starting_prices'])===2,'Response uses specific starting prices and no private address, phone or prior rating');
    $cleaningPrice=array_values(array_filter($worker['starting_prices'],fn($price)=>(int)$price['service_id']===$sid))[0]??null;
    check2b($cleaningPrice&&(float)$cleaningPrice['starting_price']===99999.99&&$cleaningPrice['starting_price_unit']==='Visit','Customer discovery returns the confirmed General Cleaning Starting Price using the current Visit unit');
    $expectedBookingAvail = defined('SPECIFIC_QUOTE_CUTOVER_ENABLED') && SPECIFIC_QUOTE_CUTOVER_ENABLED === true && BookingPricing::specificQuoteEnabled($p);
    check2b($result['booking_available']===$expectedBookingAvail,'Discovery booking_available reflects active cutover state without legacy fallback');
    foreach(["is_active=0","approval_status='pending_review'"] as $change){$p->exec("UPDATE worker_specific_services SET $change WHERE worker_id=$wid AND service_id=$tech");check2b(!in_array($uid,array_column(SpecificServiceDiscovery::search($p,$search,BACOLOD_LAT,BACOLOD_LNG)['workers'],'id'),true),'ALL-service intersection excludes missing approval/activation: '.$change);$p->exec("UPDATE worker_specific_services SET is_active=1,approval_status='approved' WHERE worker_id=$wid AND service_id=$tech");}
    foreach(['is_active=0','is_verified=0'] as $change){$p->exec("UPDATE users SET $change WHERE id=$uid");check2b(!in_array($uid,array_column(SpecificServiceDiscovery::search($p,$search,BACOLOD_LAT,BACOLOD_LNG)['workers'],'id'),true),'Restricted or unverified account excluded: '.$change);$p->exec("UPDATE users SET is_active=1,is_verified=1 WHERE id=$uid");}
    $techUpdated=$p->query("SELECT updated_at FROM service_catalog WHERE id=$tech")->fetchColumn();$p->exec("UPDATE service_catalog SET is_active=0 WHERE id=$tech");try{reject2b(fn()=>SpecificServiceDiscovery::search($p,$search,BACOLOD_LAT,BACOLOD_LNG),'Inactive specific service rejected');}finally{$p->prepare("UPDATE service_catalog SET is_active=1,updated_at=? WHERE id=?")->execute([$techUpdated,$tech]);}
    $p->exec("UPDATE worker_certifications SET expiry_date=CURRENT_DATE + INTERVAL 1 DAY WHERE id=$cert");check2b(!in_array($uid,array_column(SpecificServiceDiscovery::search($p,$search,BACOLOD_LAT,BACOLOD_LNG)['workers'],'id'),true),'Credential expiring before appointment excludes worker');$p->exec("UPDATE worker_certifications SET expiry_date=CURRENT_DATE + INTERVAL 1 YEAR WHERE id=$cert");
    $p->exec("UPDATE worker_schedule SET is_working=0 WHERE worker_id=$wid");check2b(!in_array($uid,array_column(SpecificServiceDiscovery::search($p,$search,BACOLOD_LAT,BACOLOD_LNG)['workers'],'id'),true),'Unavailable appointment excluded');
    foreach($p->query("SELECT id FROM service_catalog WHERE qualification_class='professional_authorization'")->fetchAll(PDO::FETCH_COLUMN) as $id)reject2b(fn()=>SpecificServiceDiscovery::search($p,['services'=>(string)$id],BACOLOD_LAT,BACOLOD_LNG),'Pending regulated discovery rejected: '.$id);
    check2b(DSS_WEIGHT_RATING===0.4&&DSS_WEIGHT_PROXIMITY===0.4&&DSS_WEIGHT_AVAILABILITY===0.2&&DSS_BAYESIAN_M==3&&DSS_BAYESIAN_PRIOR===3.5,'40/40/20 and Bayesian 3/3.5 preserved');
    $score=WorkerRecommendationRanker::score(0,0,0,true,false,.4,.4,.2,3,3.5,25);check2b(abs($score['final_score']-.88)<.0000001,'Existing Bayesian normalization and proximity formula preserved');
    $tie=[['id'=>2,'score'=>.8],['id'=>1,'score'=>.8]];WorkerRecommendationRanker::sort($tie,'recommended');check2b($tie[0]['id']===1,'Deterministic score tie breaking');
    // Dates are checked before even inspecting an upload, with no filesystem writes.
    require_once __DIR__.'/../includes/worker_profile_workflows.php';
    foreach([['issued_date'=>'2026-02-30'],['expiry_date'=>'bad'],['issued_date'=>'2027-01-01','expiry_date'=>'2026-01-01']] as $dates)reject2b(fn()=>submitWorkerDocument($p,$uid,'certification',array_merge(['cert_name'=>'Synthetic','category_id'=>'3'],$dates),[]),'Invalid credential dates rejected before upload');
    $p->prepare('DELETE FROM worker_schedule WHERE worker_id=?')->execute([$wid]);
}
if(PHP_SAPI==='cli'&&realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){require __DIR__.'/test_service_management_phase2b.php';
    check2b((int)$p->query("SELECT COUNT(*) FROM service_catalog WHERE available_for_new_bookings=1 AND is_active=1")->fetchColumn()===25
        &&(int)$p->query("SELECT COUNT(*) FROM service_catalog WHERE available_for_new_bookings=0 AND reference_status='preliminary_unvalidated'")->fetchColumn()===19
        &&(int)$p->query("SELECT COUNT(*) FROM service_catalog WHERE available_for_new_bookings=0 AND reference_status='pending_reference'")->fetchColumn()===9,
        'Current 25-service catalog and retained legacy reference benchmarks remain distinct');
}
