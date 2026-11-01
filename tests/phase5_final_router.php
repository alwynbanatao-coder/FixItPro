<?php
require_once __DIR__.'/phase5_final_bootstrap.php';
if(PHP_SAPI!=='cli-server'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'){http_response_code(403);exit;}
$path=rawurldecode(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH));
if($path==='/Skilledworkers2/api/dss.php'&&($_SERVER['HTTP_X_PHASE5_DSS_CLOCK']??'')==='controlled-same-day'){
    require __DIR__.'/phase5_controlled_dss.php';exit;
}
if(in_array($path,['/__phase5_final/state','/__phase5_final/eligibility'],true)){
    require_once __DIR__.'/../includes/auth.php';
    $f=json_decode(file_get_contents(getenv('PHASE5_FINAL_PRIVATE_DIR').'/fixture.json'),true);$worker=(int)$f['roles']['worker']['id'];
    if($path==='/__phase5_final/eligibility'){
        if($_SERVER['REQUEST_METHOD']!=='POST'||!in_array($_POST['approved']??'', ['0','1'],true)){http_response_code(400);exit;}
        getDB()->prepare('UPDATE users SET is_verified=? WHERE id=?')->execute([(int)$_POST['approved'],$worker]);
        header('Content-Type: application/json');echo json_encode(['success'=>true]);exit;
    }
    $q=getDB()->prepare('SELECT id,status,scheduled_at,estimated_duration_hours,hourly_rate_snapshot,minimum_billable_hours_snapshot,estimated_labor_cost,pricing_method,destination_confirmed,lat,lng,travel_started_at FROM bookings WHERE customer_id=? AND worker_id=? ORDER BY id');
    $q->execute([$f['roles']['customer']['id'],$worker]);header('Content-Type: application/json');header('Cache-Control: no-store');echo json_encode(['database'=>DB_NAME,'bookings'=>$q->fetchAll()]);exit;
}
if($path==='/__phase5_final/fixture'){
    header('Content-Type: application/json');header('Cache-Control: no-store');
    echo file_get_contents(getenv('PHASE5_FINAL_PRIVATE_DIR').'/fixture.json');exit;
}
if($path==='/Skilledworkers2/assets/uploads/FixitProLogo-removebg-preview.png')return false;
if(preg_match('~/(?:tests|storage|db|docs|\.git)(?:/|$)|/assets/uploads/|/includes/config~',$path)){http_response_code(403);exit;}
return false;
