<?php
declare(strict_types=1);
require __DIR__.'/test_guard.php';
session_set_save_handler(fn()=>true,fn()=>true,fn()=>'',fn()=>true,fn()=>true,fn()=>0);
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT']=static function(){throw new RuntimeException('Unexpected email');};
require __DIR__.'/../includes/classes/QuotationRequestService.php';
$p=getDB();if($p->query('SELECT DATABASE()')->fetchColumn()!=='skilledworker_backupdb_test'||(int)$p->query('SELECT @@port')->fetchColumn()!==3307)throw new RuntimeException('Isolation');
if (($argv[1]??'')!=='handler') {
    $statusColumnType=(string)$p->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='status'")->fetchColumn();
    $expectedExpiryStatus=str_contains($statusColumnType,"'expired'")?'expired':'cancelled';
    b3check(BookingStateMachine::expiryStatus($p)===$expectedExpiryStatus,'SLA expiry selects expired only when the installed enum supports it');
}
$originalCancellationPolicyVersion=getenv('FIXITPRO_CANCELLATION_POLICY_VERSION');
putenv('FIXITPRO_CANCELLATION_POLICY_VERSION');
$p->exec("SET time_zone='+08:00'");putenv('FIXITPRO_PHASE3B_TEST=1');$count=0;
function b3check(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException('FAIL: '.$label);$count++;echo "PASS: $label\n";}
function b3reject(callable $fn,string $label):void{try{$fn();}catch(DomainException|InvalidArgumentException $e){b3check(true,$label);return;}throw new RuntimeException('FAIL: accepted '.$label);}
function b3login(int $id,string $role):void{$_SESSION=['user_id'=>$id,'user_role'=>$role,'csrf_token'=>str_repeat('a',64)];}
function b3snapshot(PDO $p):array{$out=[];foreach($p->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN) as $t){$hash=array_map(fn($r)=>hash('sha256',serialize($r)),$p->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_ASSOC));sort($hash);$out[$t]=['count'=>count($hash),'hash'=>hash('sha256',serialize($hash))];}return $out;}
function b3fixture(PDO $p):array{
    $users=[];foreach(['customer','worker','worker','customer','admin'] as $role){$p->prepare('INSERT INTO users(name,email,password,role,phone,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,?,1,1,NOW())')->execute(['Synthetic Phase3B',bin2hex(random_bytes(10)).'@example.test','disabled',$role,'09123456789']);$users[]=(int)$p->lastInsertId();}[$customer,$worker,$otherWorker,$otherCustomer,$admin]=$users;
    $p->prepare("UPDATE users SET address='Near a synthetic public landmark',default_barangay='Villamonte',default_landmark='Synthetic landmark',default_lat=10.6680,default_lng=122.9980 WHERE id=?")->execute([$customer]);
    saveCustomerDeclarations($p,$customer,['adult_declared'=>true,'terms_accepted'=>true,'safety_accepted'=>true]);
    $p->prepare('INSERT INTO worker_profiles(user_id,service_lat,service_lng,is_available,accepts_advance_booking) VALUES (?,10.6765,122.9509,0,1)')->execute([$worker]);$profile=(int)$p->lastInsertId();
    for($day=0;$day<7;$day++)$p->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00:00','18:00:00')")->execute([$profile,$day]);
    $serviceRows=$p->query("SELECT id,reference_price_lower,reference_price_unit,qualification_class FROM service_catalog WHERE service_code IN ('catalog_2026_general_cleaning','catalog_2026_furniture_assembly') AND is_active=1 AND available_for_new_bookings=1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);$services=[];$certs=[];$prices=[];
    foreach($serviceRows as $service){$sid=(int)$service['id'];$services[]=$sid;$prices[$sid]=(string)$service['reference_price_lower'];$class=$service['qualification_class'];
        $p->prepare("INSERT INTO worker_certifications(worker_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date) VALUES (?,'Synthetic competency evidence','synthetic:no-file','other_unclassified','approved',?,NOW(),CURRENT_DATE - INTERVAL 1 DAY,CURRENT_DATE + INTERVAL 1 YEAR)")->execute([$profile,$admin]);$cid=(int)$p->lastInsertId();$certs[]=$cid;
        $p->prepare("INSERT INTO worker_specific_services(worker_id,service_id,starting_price,starting_price_unit,approval_status,evidence_summary,reviewed_by,reviewed_at,is_active) VALUES (?,?,?,?,'approved','Synthetic independent review',?,NOW(),1)")->execute([$profile,$sid,$service['reference_price_lower'],$service['reference_price_unit'],$admin]);
        $cert=$p->query('SELECT * FROM worker_certifications WHERE id='.$cid)->fetch();
        $p->prepare("INSERT INTO worker_specific_service_credentials(worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,reviewed_at,review_notes,credential_fingerprint) VALUES (?,?,?,?,'verified',?,NOW(),'Synthetic relevance',?)")->execute([$profile,$sid,$cid,$class,$admin,WorkerSpecificServiceManagement::fingerprint($cert)]);
    }
    return compact('customer','worker','otherWorker','otherCustomer','admin','profile','services','certs','prices');
}
function b3request(array $f):array{$request=['services'=>implode(',',$f['services']),'worker_id'=>(string)$f['worker'],'preferred_at'=>date('Y-m-d',strtotime('+3 days')).' 10:00:00','description'=>'Clean household surfaces and assemble one table','barangay'=>'Barangay 1','street'=>'Synthetic Lacson Street','house_or_landmark'=>'Near synthetic public landmark','lat'=>'10.6765','lng'=>'122.9509','pin_confirmed'=>'1','request_key'=>bin2hex(random_bytes(16))];$policy=BookingCancellation::enrollment($GLOBALS['p']);if($policy)$request+=['cancellation_policy_version'=>$policy['version'],'cancellation_policy_agreed'=>'1'];return $request;}
function b3offer(array $f):array{$offer=['proposed_at'=>date('Y-m-d',strtotime('+3 days')).' 10:00:00','duration_minutes'=>'90','labor'=>[$f['services'][0]=>['method'=>'fixed','amount'=>$f['prices'][$f['services'][0]],'scope_note'=>'Clean all requested household surfaces thoroughly'], $f['services'][1]=>['method'=>'fixed','amount'=>$f['prices'][$f['services'][1]],'scope_note'=>'Assemble the requested furniture and verify stability']],'materials'=>[['service_id'=>(string)$f['services'][0],'description'=>'Synthetic cleaning supply','quantity'=>'1.500','unit'=>'Bottle','unit_amount'=>'2.00','supplied_by'=>'worker'],['service_id'=>(string)$f['services'][1],'description'=>'Customer supplied screws','quantity'=>'3','unit'=>'Piece','unit_amount'=>'0','supplied_by'=>'customer']],'total_amount'=>'0.01'];$policy=BookingCancellation::enrollment($GLOBALS['p']);if($policy)$offer+=['cancellation_policy_version'=>$policy['version'],'cancellation_policy_agreed'=>'1'];return $offer;}
if(($argv[1]??'')==='quotation_maintenance'){
    $before=b3snapshot($p);$p->beginTransaction();
    try{
        $f=b3fixture($p);$service=new QuotationRequestService($p);$maintenance=new BookingService($p,0,'system');
        b3login($f['customer'],'customer');$bid=$service->create(b3request($f));
        $at=date('Y-m-d',strtotime('+3 days')).' 10:00:00';
        $p->prepare("INSERT INTO booking_quotations(booking_id,customer_id,worker_id,version,total_amount,estimated_duration_minutes,proposed_scheduled_at,created_at,expires_at) VALUES (?,?,?,1,0,60,?,NOW()-INTERVAL 25 HOUR,NOW()-INTERVAL 1 HOUR)")
            ->execute([$bid,$f['customer'],$f['worker'],$at]);
        $aged=(int)$p->lastInsertId();$p->prepare("UPDATE booking_quotations SET status='offered' WHERE id=?")->execute([$aged]);
        b3check($maintenance->expireStaleQuotations()>=1,'Scheduled pass expires the overdue offered quotation');
        $row=$p->query('SELECT status,decided_at FROM booking_quotations WHERE id='.$aged)->fetch();
        $booking=$service->view($bid);
        b3check($row['status']==='expired'&&$row['decided_at']!==null&&$booking['status']==='quotation_pending'&&$booking['accepted_quotation_id']===null,'Expiry keeps request open without accepting or changing a booking');
        b3check($maintenance->expireStaleQuotations()===0,'Quotation expiry is idempotent');
        $p->prepare("INSERT INTO booking_quotations(booking_id,customer_id,worker_id,version,total_amount,estimated_duration_minutes,proposed_scheduled_at,created_at,expires_at) VALUES (?,?,?,2,0,60,?,NOW(),NOW()+INTERVAL 24 HOUR)")
            ->execute([$bid,$f['customer'],$f['worker'],$at]);
        $fresh=(int)$p->lastInsertId();$p->prepare("UPDATE booking_quotations SET status='offered' WHERE id=?")->execute([$fresh]);
        b3check($maintenance->expireStaleQuotations()===0&&$service->view($bid)['quotes'][0]['status']==='offered','Fresh unexpired offer stays active');
    }finally{if($p->inTransaction())$p->rollBack();}
    b3check(b3snapshot($p)===$before,'Quotation maintenance fixture fully rolled back');
    exit(0);
}
if(($argv[1]??'')==='scheduling'){
    $before=b3snapshot($p);$p->beginTransaction();
    try{
        $f=b3fixture($p);$service=new QuotationRequestService($p);b3login($f['customer'],'customer');$request=b3request($f);
        $specificInput=array_replace($request,['scheduling_mode'=>'specific','requested_at'=>$request['preferred_at']]);
        $specificId=$service->create($specificInput);$specificPreference=$service->view($specificId)['scheduling_preference'];
        b3check($specificPreference['scheduling_mode']==='specific'&&$specificPreference['requested_at']===$request['preferred_at']&&$specificPreference['selected_suggestion_at']===$request['preferred_at'],'Specific date/time preference persists with its selected appointment');

        $periodDate=date('Y-m-d',strtotime('+4 days'));$periodAt=$periodDate.' 08:00:00';
        $periodInput=array_replace($request,['scheduling_mode'=>'preferred_period','preferred_date'=>$periodDate,'preferred_period'=>'morning','requested_at'=>'','preferred_at'=>$periodAt,'request_key'=>bin2hex(random_bytes(16))]);
        $periodId=$service->create($periodInput);$periodPreference=$service->view($periodId)['scheduling_preference'];
        b3check($periodPreference['scheduling_mode']==='preferred_period'&&$periodPreference['preferred_date']===$periodDate&&$periodPreference['preferred_period']==='morning'&&$periodPreference['selected_suggestion_at']===$periodAt,'Preferred period and chosen appointment persist separately');

        $nextSlot=(new AppointmentValidator($p))->suggestAppointments($f['worker'],120,'next_available');
        $nextAt=$nextSlot['preferred'][0]['scheduled_at']??'';
        if($nextAt==='')throw new RuntimeException('No next-available synthetic appointment was suggested.');
        $nextInput=array_replace($request,['scheduling_mode'=>'next_available','requested_at'=>'','preferred_at'=>$nextAt,'request_key'=>bin2hex(random_bytes(16))]);
        $nextId=$service->create($nextInput);$nextPreference=$service->view($nextId)['scheduling_preference'];
        b3check($nextPreference['scheduling_mode']==='next_available'&&$nextPreference['preferred_date']===null&&$nextPreference['preferred_period']===null&&$nextPreference['selected_suggestion_at']===$nextAt,'Next-available selection persists without an artificial preferred date');
    }finally{if($p->inTransaction())$p->rollBack();}
    b3check(b3snapshot($p)===$before,'Synthetic scheduling preference fixtures are fully rolled back');
    exit(0);
}
if(($argv[1]??'')==='handler'){
    $p->beginTransaction();$mode=$argv[2];$f=b3fixture($p);
    if(in_array($mode,['policy_discover','policy_worker'],true)){
        $version='phase3b-handler-policy-v1';$text='Synthetic cancellation policy for isolated UI rendering tests.';
        $p->prepare('INSERT INTO booking_cancellation_policies(version,summary,policy_text,text_sha256,published_at) VALUES (?,?,?,?,UTC_TIMESTAMP(3))')
            ->execute([$version,'Synthetic cancellation policy summary.',$text,hash('sha256',$text)]);
        putenv('FIXITPRO_CANCELLATION_POLICY_VERSION='.$version);
    }
    $service=new QuotationRequestService($p);b3login($f['customer'],'customer');$bid=$service->create(b3request($f));
    $_GET=['id'=>(string)$bid];$_POST=[];$_SERVER['REQUEST_URI']='/quotation_requests.php?id='.$bid;$_SERVER['SCRIPT_NAME']='/quotation_requests.php';$_SERVER['REQUEST_METHOD']='GET';
    if(in_array($mode,['worker','policy_worker'],true))b3login($f['worker'],'worker');
    if($mode==='policy_discover'){$_GET=[];$_SERVER['REQUEST_URI']='/customer/discover.php';$_SERVER['SCRIPT_NAME']='/customer/discover.php';}
    if($mode==='foreign')b3login($f['otherCustomer'],'customer');
    if($mode==='csrf'){$_SERVER['REQUEST_METHOD']='POST';$_POST=['action'=>'reject','csrf_token'=>'bad','reason'=>'Synthetic'];}
    if($mode==='accept'){$_SERVER['REQUEST_METHOD']='POST';$_POST=['action'=>'arbitrary_bypass','csrf_token'=>str_repeat('a',64),'reason'=>'Synthetic'];}
    if($mode==='offer'){b3login($f['worker'],'worker');$_SERVER['REQUEST_METHOD']='POST';$_POST=array_merge(b3offer($f),['action'=>'offer','csrf_token'=>str_repeat('a',64)]);}
    if($mode==='prepare'){$_GET=['new'=>'1'];$_SERVER['REQUEST_METHOD']='POST';$_POST=array_merge(b3request($f),['action'=>'prepare','csrf_token'=>str_repeat('a',64)]);}
    if($mode==='malformed'){$_GET=['new'=>'1'];$_SERVER['REQUEST_METHOD']='POST';$_POST=array_merge(b3request($f),['action'=>'create','description'=>['malformed'],'quantities'=>[$f['services'][0]=>['bad']],'csrf_token'=>str_repeat('a',64)]);}
    if($mode==='off'){putenv('FIXITPRO_PHASE3B_TEST=0');$_SERVER['REQUEST_METHOD']='POST';$_POST=['action'=>'reject','quotation_id'=>'999','reason'=>'Off'];}
    register_shutdown_function(static function()use($p){echo '|HANDLER_STATUS='.http_response_code().'|QUOTES='.$p->query('SELECT COUNT(*) FROM booking_quotations')->fetchColumn();if($p->inTransaction())$p->rollBack();});
    require __DIR__.($mode==='policy_discover'?'/../customer/discover.php':'/../quotation_requests.php');exit;
}
$before=b3snapshot($p);$dev=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname=skilledworker_backupdb',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$dev->exec('SET TRANSACTION READ ONLY');$dev->beginTransaction();$devBefore=b3snapshot($dev);$dev->rollBack();
$expectedDevEnabled = defined('SPECIFIC_QUOTE_CUTOVER_ENABLED') && SPECIFIC_QUOTE_CUTOVER_ENABLED === true;
b3check(QuotationRequestService::enabled($dev) === $expectedDevEnabled, $expectedDevEnabled ? 'Authorized local cutover active on skilledworker_backupdb:3307' : 'Development blocked even with test feature flag');
putenv('FIXITPRO_PHASE3B_TEST=0');
b3check(!QuotationRequestService::enabled($p), 'Disabled-mode override (FIXITPRO_PHASE3B_TEST=0) disables cutover cleanly');
putenv('FIXITPRO_PHASE3B_TEST=1');
$p->beginTransaction();try{
    $syntheticPolicyVersion='phase3b-test-policy-v1';$syntheticPolicyText='Synthetic cancellation policy for isolated quotation workflow tests.';
    $p->prepare('INSERT INTO booking_cancellation_policies(version,summary,policy_text,text_sha256,published_at) VALUES (?,?,?,?,UTC_TIMESTAMP(3))')
        ->execute([$syntheticPolicyVersion,'Synthetic cancellation policy summary.',$syntheticPolicyText,hash('sha256',$syntheticPolicyText)]);
    putenv('FIXITPRO_CANCELLATION_POLICY_VERSION='.$syntheticPolicyVersion);
    $f=b3fixture($p);extract($f);$service=new QuotationRequestService($p);$in=b3request($f);b3login($customer,'customer');
    $prohibited=array_replace($in,['request_key'=>bin2hex(random_bytes(16)),'description'=>'Please remove the asbestos in the bedroom.']);
    b3reject(fn()=>$service->create($prohibited),'Prohibited residential scope is rejected in live specific-service request creation');
    $ambiguous=array_replace($in,['request_key'=>bin2hex(random_bytes(16)),'description'=>'I am not sure what is behind the panel; please assess it.']);
    $ambiguousBid=$service->create($ambiguous);
    b3check((int)$p->query('SELECT requires_admin_review FROM bookings WHERE id='.$ambiguousBid)->fetchColumn()===1
        && (int)$p->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=$ambiguousBid AND reason LIKE 'Scope review required:%'")->fetchColumn()===1,
        'Ambiguous live request is flagged for administrator scope review with an audit event');
    $unagreedRequest=$in;unset($unagreedRequest['cancellation_policy_version'],$unagreedRequest['cancellation_policy_agreed']);
    b3reject(fn()=>$service->create($unagreedRequest),'Specific quotation request requires customer cancellation-policy agreement');
    $discOn=SpecificServiceDiscovery::search($p,['services'=>implode(',',$services)],10.6765,122.9509);
    b3check($discOn['booking_available']===$expectedDevEnabled&&count($discOn['workers'])>=1,'Specific-service discovery returns eligible candidates aligned with cutover state');
    b3reject(fn()=>$service->create(array_replace($in,['services'=>$services[0].','.$services[0]])),'Duplicate discovery selections rejected');
    b3reject(fn()=>$service->create(array_replace($in,['services'=>'999999'])),'Nonexistent selection rejected');
    b3reject(fn()=>$service->create(array_replace($in,['quantities'=>[$services[0]=>'0']])),'Zero service quantity rejected');
    b3reject(fn()=>$service->create(array_replace($in,['lat'=>'0','lng'=>'0'])),'Outside Bacolod pin rejected');
    b3reject(fn()=>$service->create(array_replace($in,['recipient_mode'=>'adult','recipient_name'=>'Synthetic adult','recipient_phone'=>'09123456789'])),'Third party without consent rejected');
    $p->prepare('UPDATE worker_specific_services SET is_active=0 WHERE worker_id=? AND service_id=?')->execute([$profile,$services[1]]);b3reject(fn()=>$service->create($in),'Worker lacking one activated service rejected');$p->prepare('UPDATE worker_specific_services SET is_active=1 WHERE worker_id=? AND service_id=?')->execute([$profile,$services[1]]);
    $p->exec("UPDATE worker_certifications SET expiry_date=CURRENT_DATE - INTERVAL 1 DAY WHERE id={$certs[0]}");b3reject(fn()=>$service->create($in),'Expired supporting credential rejected');$p->exec("UPDATE worker_certifications SET expiry_date=CURRENT_DATE + INTERVAL 1 YEAR WHERE id={$certs[0]}");
    b3login($otherCustomer,'customer');b3reject(fn()=>$service->create($in),'Missing customer declarations rejected');b3login($worker,'worker');b3reject(fn()=>$service->create($in),'Worker cannot create customer request');b3login($customer,'customer');
    $in=array_replace($in,['recipient_mode'=>'adult','recipient_name'=>'Synthetic adult','recipient_phone'=>'09123456789','recipient_consent'=>'1']);$bid=$service->create($in);$b=$service->view($bid);
    $customerReceipt=$p->prepare("SELECT policy_version,actor_role FROM booking_policy_acknowledgments WHERE booking_id=? AND user_id=? AND actor_role='customer'");$customerReceipt->execute([$bid,$customer]);
    $customerAck=$customerReceipt->fetch(PDO::FETCH_ASSOC);
    b3check($b['cancellation_policy_version']===$syntheticPolicyVersion&&$customerAck&&$customerAck['policy_version']===$syntheticPolicyVersion,'Customer policy version and per-booking agreement are recorded atomically');
    b3check($b['booking_model']==='specific_quote'&&count($b['services'])===2&&array_map('intval',array_column($b['services'],'service_id'))===$services,'Discovery selections persist as two service snapshots in one booking');
    b3check($b['recipient_name']==='Synthetic adult'&&$b['recipient_consent_at']!==null,'Authorized adult recipient stored without separate account');
    b3check($b['reservation_confirmed_at']===null&&$b['accepted_quotation_id']===null&&$b['category_id']===null&&$b['hourly_rate_snapshot']===null&&$b['status']==='quotation_pending','Request has no legacy placeholder, acceptance or reservation');
    $events=(int)$p->query('SELECT COUNT(*) FROM notifications')->fetchColumn();b3check($service->create($in)===$bid&&(int)$p->query('SELECT COUNT(*) FROM notifications')->fetchColumn()===$events,'Repeated receipt returns same booking without duplicate notification');
    b3reject(fn()=>$service->create(array_replace($in,['description'=>'Changed submitted request content with same receipt'])),'Same receipt with changed content rejected');
    b3login($otherCustomer,'customer');b3reject(fn()=>$service->view($bid),'Foreign customer cannot read recipient/address');b3login($otherWorker,'worker');b3reject(fn()=>$service->view($bid),'Unassigned worker cannot read request');b3reject(fn()=>$service->offer($bid,b3offer($f)),'Unassigned worker cannot quote');
    b3login($worker,'worker');$unagreedOffer=b3offer($f);unset($unagreedOffer['cancellation_policy_version'],$unagreedOffer['cancellation_policy_agreed']);
    b3reject(fn()=>$service->offer($bid,$unagreedOffer),'Worker must acknowledge cancellation policy before first quotation');
    $offer=b3offer($f);
    $prohibitedOffer=$offer;$prohibitedOffer['labor'][$services[0]]['scope_note']='Remove asbestos insulation from the bedroom walls';
    b3reject(fn()=>$service->offer($bid,$prohibitedOffer),'Prohibited scope in a worker quotation is rejected');
    $offer['labor'][$services[0]]['scope_note']='Not sure which household surfaces need cleaning today';
    $belowRange=$offer;$belowRange['labor'][$services[0]]['amount']='1.00';b3reject(fn()=>$service->offer($bid,$belowRange),'Labor below validated range rejected');
    $aboveRange=$offer;$aboveRange['labor'][$services[0]]['amount']='9999999.00';b3reject(fn()=>$service->offer($bid,$aboveRange),'Labor above validated range rejected');
    foreach(['travel fee','inspection fee','service fee','call-out','callout','transportation'] as $feeLike){
        $bad=$offer;$bad['materials'][0]['description']='Synthetic '.$feeLike;
        b3reject(fn()=>$service->offer($bid,$bad),'Fee-like material line rejected: '.$feeLike);
    }
    foreach([['labor'=>[$services[0]=>'10']],['labor'=>[$services[0]=>'10',$services[1]=>'20',999=>'5']],['duration_minutes'=>'0'],['labor'=>[$services[0]=>'-1',$services[1]=>'20']],['labor'=>[$services[0]=>'1.001',$services[1]=>'20']]] as $bad)b3reject(fn()=>$service->offer($bid,array_replace($offer,$bad)),'Invalid coverage/amount/duration rejected');
    $bad=$offer;$bad['materials'][1]['unit_amount']='1';b3reject(fn()=>$service->offer($bid,$bad),'Customer supplied materials cannot be charged');
    $bad=$offer;$bad['materials'][1]['description']='Synthetic  cleaning supply';b3reject(fn()=>$service->offer($bid,$bad),'Whitespace-normalized duplicate material across services rejected');
    $bad=$offer;$bad['materials'][0]['service_id']='999';b3reject(fn()=>$service->offer($bid,$bad),'Material for unrequested service rejected');
    b3check((int)$p->query('SELECT COUNT(*) FROM booking_quotations WHERE booking_id='.$bid)->fetchColumn()===0,'Failed quotation validation leaves no draft/items');
    $qid=$service->offer($bid,$offer);$view=$service->view($bid);$q=$view['quotes'][0];
    b3check((int)$p->query('SELECT requires_admin_review FROM bookings WHERE id='.$bid)->fetchColumn()===1
        && (int)$p->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=$bid AND reason LIKE 'Scope review required:%'")->fetchColumn()===1,
        'Ambiguous worker quote scope receives an administrator flag and audit event');
    $workerReceipt=$p->prepare("SELECT policy_version,actor_role FROM booking_policy_acknowledgments WHERE booking_id=? AND user_id=? AND actor_role='worker'");$workerReceipt->execute([$bid,$worker]);
    $workerAck=$workerReceipt->fetch(PDO::FETCH_ASSOC);
    b3check($workerAck&&$workerAck['policy_version']===$syntheticPolicyVersion,'Worker policy agreement is recorded with the first valid quotation');
    b3check($q['total_amount']===number_format((float)$f['prices'][$services[0]]+(float)$f['prices'][$services[1]]+3,2,'.','')&&count($q['items'])===4,'Exact database decimal total ignores client manipulation and customer-supplied zero-cost materials');
    b3check($q['status']==='offered'&&$q['expires_at']<=$q['proposed_scheduled_at']&&strtotime($q['expires_at'])-strtotime($q['created_at'])<=86400,'Quotation publishes with bounded expiration');
    b3check($view['reservation_confirmed_at']===null&&$view['status']==='quotation_pending','Offer does not accept booking or reserve appointment');
    b3reject(fn()=>$service->offer($bid,$offer),'Double submission cannot publish second active offer');
    foreach(['accepted','offered','draft','superseded'] as $action)b3reject(fn()=>$service->respond($bid,$qid,$action,'Attempted bypass'),'Arbitrary/acceptance transition rejected: '.$action);
    b3login($customer,'customer');$service->respond($bid,$qid,'reject','Please clarify the material requirements.');b3check($service->view($bid)['quotes'][0]['status']==='rejected','Customer rejects exact immutable version');
    b3reject(fn()=>$service->respond($bid,$qid,'reject','Repeated rejection'),'Terminal rejection cannot reopen');
    b3login($worker,'worker');$qid2=$service->offer($bid,$offer);$service->respond($bid,$qid2,'withdraw','Correcting an itemized material.');b3check(count($service->view($bid)['quotes'])===2,'Withdrawal and rejection retain historical versions');
    foreach(['rejected','withdrawn','expired','superseded','accepted'] as $from)foreach(['offered','accepted'] as $to)b3check(!QuotationRequestService::transitionAllowed($from,$to),'Terminal transition policy blocks '.$from.' → '.$to);
    $legacy=new BookingService($p,$worker,'worker');b3reject(fn()=>$legacy->accept($b),'Legacy accept cannot process specific request');b3reject(fn()=>$legacy->startTravel($bid),'Legacy travel cannot process specific request');b3reject(fn()=>$legacy->complete($b),'Legacy completion cannot process specific request');
    b3check((int)$p->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=$bid AND changed_by IS NOT NULL")->fetchColumn()===6,'Actor/version events and scope review recorded for request, offers, rejection and withdrawal');
    $p->prepare("INSERT INTO booking_quotations(booking_id,customer_id,worker_id,version,total_amount,estimated_duration_minutes,proposed_scheduled_at,created_at,expires_at) VALUES (?,?,?,3,0,60,?,NOW()-INTERVAL 25 HOUR,NOW()-INTERVAL 1 HOUR)")->execute([$bid,$customer,$worker,$offer['proposed_at']]);$aged=(int)$p->lastInsertId();$p->exec("UPDATE booking_quotations SET status='offered' WHERE id=$aged");
    b3check($service->view($bid)['quotes'][0]['effective_status']==='expired','Stale offered row is non-actionable without scheduler');
    $fresh=$service->offer($bid,$offer);$versions=$service->view($bid)['quotes'];b3check($versions[0]['version']==4&&$versions[1]['status']==='expired','Fresh version preserves and expires old offer without refreshing its payload');
    b3reject(fn()=>$service->respond($bid,$aged,'withdraw','Attempted stale reopening'),'Expired offer cannot reopen through worker handler');
    b3login($customer,'customer');$large=array_replace($in,['request_key'=>bin2hex(random_bytes(16)),'quantities'=>[$services[0]=>'9999999',$services[1]=>'1']]);$largeBid=$service->create($large);b3login($worker,'worker');$overflow=$offer;$overflow['labor'][$services[0]]['amount']='99999999.99';
    b3reject(fn()=>$service->offer($largeBid,$overflow),'Large fixed labor amount outside validated range rejected');
    b3check((int)$p->query('SELECT COUNT(*) FROM booking_quotations WHERE booking_id='.$largeBid)->fetchColumn()===0&&(int)$p->query('SELECT COUNT(*) FROM booking_quotation_items WHERE booking_id='.$largeBid)->fetchColumn()===0,'Failure after item insertion rolls back draft, all lines and total');
    $service->respond($bid,0,'decline','Unable to take this request.');b3check($service->view($bid)['status']==='declined','Assigned worker can decline with reason');
    $history=$p->query('SELECT from_status,to_status FROM booking_status_history WHERE booking_id='.$bid.' ORDER BY id DESC LIMIT 1')->fetch();b3check($history['from_status']==='quotation_pending'&&$history['to_status']==='declined','Decline audit records the actual booking transition');
}finally{if($p->inTransaction())$p->rollBack();}
putenv('FIXITPRO_CANCELLATION_POLICY_VERSION');
b3check(b3snapshot($p)===$before,'All historical application rows restored after workflow tests');
foreach(['customer','worker','foreign','csrf','accept','offer','prepare','malformed','off','policy_discover','policy_worker'] as $mode){$proc=proc_open([PHP_BINARY,__FILE__,'handler',$mode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$html=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);b3check($exit===0&&$errors==='','Actual handler executes cleanly: '.$mode);
    if(in_array($mode,['foreign','csrf','off'],true))b3check(str_contains($html,'HANDLER_STATUS=403'),'Handler denies unauthorized/staging/CSRF request: '.$mode);
    elseif($mode==='offer'){$quoteMatch=[];$redirected=preg_match('/HANDLER_STATUS=302\|QUOTES=(\d+)/',$html,$quoteMatch)===1;b3check($redirected&&(int)$quoteMatch[1]===$before['booking_quotations']['count']+1,'Actual worker POST publishes one offer and redirects without assuming an empty quotation table');}
    elseif($mode==='accept')b3check(str_contains($html,'Acceptance and arbitrary transitions are unavailable.'),'Customer acceptance handler is unavailable');
    elseif($mode==='prepare')b3check(str_contains($html,'Submit Quotation Request')&&str_contains($html,'10.6765'),'POST handoff retains location and selections without URL coordinates');
    elseif($mode==='malformed')b3check(str_contains($html,'alert-danger')&&str_contains($html,'Submit Quotation Request'),'Malformed array POST safely redisplays controlled validation feedback');
    elseif($mode==='policy_discover')b3check(str_contains($html,'specificCancellationAgreement')&&str_contains($html,'Cancellation, no-show and rescheduling'),'Customer discovery renders the active cancellation agreement and details');
    elseif($mode==='policy_worker')b3check(str_contains($html,'cancellation_policy_agreed')&&str_contains($html,'Cancellation, no-show and rescheduling policy'),'Worker quotation form renders its required policy agreement');
    else b3check(str_contains($html,$mode==='worker'?'Send a quote':'Quotation history'),'Role-specific request HTML rendered: '.$mode);
    if ($mode === 'worker') {
        b3check(
            str_contains($html, 'Set a labor price for each service')
            && str_contains($html, 'Choose a proposed appointment and work time')
            && str_contains($html, 'Add materials (optional)')
            && str_contains($html, 'Send quote to customer'),
            'Worker quotation form explains the steps in plain language'
        );
    }
}
b3check(b3snapshot($p)===$before,'Handler subprocess fixtures roll back completely');$dev->exec('SET TRANSACTION READ ONLY');$dev->beginTransaction();b3check(b3snapshot($dev)===$devBefore,'Development data unchanged');$dev->rollBack();
// Actual two-connection stale-snapshot regression. All briefly committed rows
// belong to this isolated test fixture and are explicitly removed afterward.
$p->beginTransaction();$race=b3fixture($p);$p->commit();
try{
    $p->beginTransaction();$p->query('SELECT status FROM worker_certifications WHERE id='.$race['certs'][0])->fetchColumn();
    $second=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname=skilledworker_backupdb_test',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if($second->query('SELECT DATABASE()')->fetchColumn()!=='skilledworker_backupdb_test')throw new RuntimeException('Second connection identity');
    $second->exec("UPDATE worker_certifications SET status='archived' WHERE id=".$race['certs'][0]);
    $manager=new WorkerSpecificServiceManagement($p);
    b3check($manager->eligibility($race['profile'],$race['services'][0])['eligible'],'Fixture reproduces old repeatable-read snapshot after committed revocation');
    b3check(!$manager->eligibility($race['profile'],$race['services'][0],true,null,true)['eligible'],'Locking authoritative eligibility sees newly committed revocation');
    b3login($race['customer'],'customer');b3reject(fn()=>(new QuotationRequestService($p))->create(b3request($race)),'Request publication cannot rely on stale qualification snapshot');
}finally{
    if($p->inTransaction())$p->rollBack();$p->beginTransaction();
    foreach(['worker_specific_service_credentials','worker_specific_services','worker_certifications','worker_schedule'] as $table)$p->prepare('DELETE FROM '.$table.' WHERE worker_id=?')->execute([$race['profile']]);
    $p->prepare('DELETE FROM worker_profiles WHERE id=?')->execute([$race['profile']]);$p->prepare('DELETE FROM customer_declarations WHERE user_id=?')->execute([$race['customer']]);
    foreach(['customer','worker','otherWorker','otherCustomer','admin'] as $name)$p->prepare('DELETE FROM users WHERE id=?')->execute([$race[$name]]);$p->commit();
}
b3check(b3snapshot($p)===$before,'Two-connection regression fixture fully restored');
if($originalCancellationPolicyVersion!==false)putenv('FIXITPRO_CANCELLATION_POLICY_VERSION='.$originalCancellationPolicyVersion);
echo "$count Phase 3B checks passed. No shared sessions, uploads, email or scheduled jobs used.\n";
