<?php
// Loopback, read-only widget preview. No auth/config/database bootstrap.
if(PHP_SAPI!=='cli-server'||!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)){http_response_code(403);exit;}
$root=dirname(__DIR__);$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
if(preg_match('~^/assets/css/[a-z-]+\.css$~D',$path)){header('Content-Type: text/css');readfile($root.$path);exit;}
if($path!=='/worker/dashboard.php'){http_response_code(404);exit;}
require_once __DIR__.'/readiness555_doubles.php';require_once $root.'/includes/worker_onboarding.php';
define('BASE_URL','');function e(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$state=$_GET['state']??'missing';if(!in_array($state,['missing','outside','ready','pending','offline_off'],true)){http_response_code(400);exit;}
$pdo=new Task555ReadinessPDO();$user=['is_active'=>1,'is_verified'=>$state==='pending'?0:1,'email_verified_at'=>'synthetic'];
$wp=['id'=>1,'service_lat'=>$state==='missing'?null:($state==='outside'?10.8:10.6765),'service_lng'=>$state==='missing'?null:122.9509,'is_available'=>0,'accepts_advance_booking'=>$state==='offline_off'?0:1];
$onboarding=workerOnboardingSummary($pdo,$user,$wp);
echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/css/main.css"><link rel="stylesheet" href="/assets/css/enhancements.css"><link rel="stylesheet" href="/assets/css/workflow.css"></head><body><main style="padding:16px;max-width:1100px;margin:auto">';
include $root.'/includes/worker_setup_panel.php';
echo '</main></body></html>';
