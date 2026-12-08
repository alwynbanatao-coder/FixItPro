<?php
require_once __DIR__.'/qa557_bootstrap.php';
$pdo=getDB();
if(($argv[1]??'')==='dss'){
    $_GET=['category'=>$argv[2],'date'=>date('Y-m-d',strtotime('+3 days')),'slot'=>'08:00','lat'=>'10.6765','lng'=>'122.9509'];
    $before=(int)$pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch()['Value'];$start=hrtime(true);
    ob_start();require __DIR__.'/../api/dss.php';$body=ob_get_clean();while(ob_get_level())ob_end_clean();
    $result=json_decode($body,true);$after=(int)$pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch()['Value'];
    $valid=is_array($result['workers']??null);$last=0;
    foreach($result['workers']??[]as$w){$valid=$valid&&$w['id']>$last&&abs($w['score']-.88)<.00001&&$w['score_breakdown']['availability']===1&&$w['lat']===10.6765&&$w['phone']===null&&!$w['is_online'];$last=$w['id'];}
    echo json_encode(['workers'=>count($result['workers']??[]),'statements'=>$after-$before-1,'ms'=>(hrtime(true)-$start)/1e6,'json_bytes'=>strlen($body),'php_peak_bytes'=>memory_get_peak_usage(false),'equivalence'=>$valid]);exit;
}
require_once __DIR__.'/auth41_http.php';
$tag=bin2hex(random_bytes(5));$pdo->prepare("INSERT INTO categories(name,icon,is_active) VALUES (?,'wrench',1)")->execute(['Synthetic DSS scale '.$tag]);$category=(int)$pdo->lastInsertId();$created=0;$measurements=[];
$pdo->beginTransaction();
foreach([10,50,100]as$count){
    for(;$created<$count;$created++){
        $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,'synthetic-disabled-credential','worker',1,1,NOW())")->execute(['Synthetic scale worker','qa557-scale-'.$tag.'-'.$created.'@example.test']);$id=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO worker_profiles(user_id,is_available,accepts_advance_booking,service_lat,service_lng,lat,lng) VALUES (?,0,1,10.6765,122.9509,14.5995,120.9842)')->execute([$id]);$profile=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO worker_services(worker_id,category_id) VALUES (?,?)')->execute([$profile,$category]);
        for($day=0;$day<7;$day++)$pdo->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00:00','20:00:00')")->execute([$profile,$day]);
    }
    $pdo->commit();
    for($run=0;$run<3;$run++){
        $p=proc_open([PHP_BINARY,__FILE__,'dss',(string)$category],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);$result=json_decode($out,true);
        if($exit!==0||$err!==''||!is_array($result)||$result['workers']!==$count||!$result['equivalence'])throw new RuntimeException('Native DSS scale equivalence failed.');$measurements[]=['scenario'=>'native_dss','run'=>$run+1]+$result;
    }
    if($count<100)$pdo->beginTransaction();
}
$ids=[];
foreach(['customer','worker']as$role){$pdo->prepare("INSERT INTO users(name,email,password,role,is_active,email_verified_at) VALUES (?,?,'synthetic-disabled-credential',?,1,NOW())")->execute(['Synthetic chat scale','qa557-chat-'.$tag.'-'.$role.'@example.test',$role]);$ids[$role]=(int)$pdo->lastInsertId();}
$pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,status,address) VALUES (?,?,?,NOW(),'accepted','Synthetic chat scale')")->execute([$ids['customer'],$ids['worker'],$category]);$booking=(int)$pdo->lastInsertId();
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();$sid=bin2hex(random_bytes(16));session_id($sid);session_start();$_SESSION=['user_id'=>$ids['customer'],'user_role'=>'customer'];session_write_close();
$server=new Auth41HttpServer();$client=new Auth41HttpClient($server,$sid);$insert=$pdo->prepare('INSERT INTO messages(booking_id,sender_id,receiver_id,message) VALUES (?,?,?,?)');$created=0;
try{
 foreach([10,1000,10000]as$count){
    $pdo->beginTransaction();for(;$created<$count;$created++)$insert->execute([$booking,$ids['worker'],$ids['customer'],str_pad('Synthetic message only',512,'.')]);$pdo->commit();
    $start=hrtime(true);$response=$client->request('/api/chat.php?action=fetch&booking_id='.$booking.'&last_id=0');$elapsed=(hrtime(true)-$start)/1e6;$data=json_decode($response['body'],true);
    if($response['status']!==200||count($data['messages']??[])!==$count)throw new RuntimeException('Initial chat history lost messages.');
    $last=(int)end($data['messages'])['id'];$increment=$client->request('/api/chat.php?action=fetch&booking_id='.$booking.'&last_id='.$last);
    if(count(json_decode($increment['body'],true)['messages']??[])!==0)throw new RuntimeException('Chat cursor repeated history.');
    $measurements[]=['scenario'=>'actual_http_chat','messages'=>$count,'http_ms'=>$elapsed,'json_bytes'=>strlen($response['body']),'incremental_empty_bytes'=>strlen($increment['body'])];
 }
}finally{$server->close();}
echo json_encode(['database'=>DB_NAME,'measurements'=>$measurements],JSON_PRETTY_PRINT).PHP_EOL;
