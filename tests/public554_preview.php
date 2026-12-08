<?php
// Loopback synthetic session fixture, NOT a production authentication server.
// Actual public template bodies, intent functions, guest handoff and dashboard
// redirect function; account/password decisions and booking destination are stubs.
if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true)) {http_response_code(403);exit;}
$root=dirname(__DIR__);$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if (preg_match('~^/assets/(?:css/[a-z-]+\.css|uploads/FixitProLogo-removebg-preview\.png)$~D',$path)) {
    header('Content-Type: '.(str_ends_with($path,'.css')?'text/css':'image/png'));readfile($root.$path);exit;
}
if (!in_array($path,['/','/index.php','/login.php','/register.php','/customer/book.php','/fixture-reset','/fixture-stale'],true)){http_response_code(404);exit;}
$sessions=sys_get_temp_dir().'/fixitpro-public554-synthetic-sessions';
if(!is_dir($sessions))mkdir($sessions,0700,true);
session_save_path($sessions);session_name('fixitpro554fixture');session_start();
define('BASE_URL','');define('ROLE_CUSTOMER','customer');define('ROLE_WORKER','worker');define('ROLE_ADMIN','admin');
require_once $root.'/includes/booking_intent.php';require_once $root.'/includes/auth_workflows.php';require_once $root.'/includes/svg_icons.php';
function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function csrf():string{return 'synthetic-preview-only';}
function verifyCsrf():void{if(($_POST['csrf_token']??'')!==csrf()){http_response_code(403);exit;}}
function flash(string $k,string $v):void{$_SESSION['flash'][$k]=$v;}
function getFlash(string $k):?string{$v=$_SESSION['flash'][$k]??null;unset($_SESSION['flash'][$k]);return $v;}
function redirect(string $path):void{header('Location: '.$path);exit;}
function isLoggedIn():bool{return isset($_SESSION['user_role']);}
$auth=file_get_contents($root.'/includes/auth.php');$start=strpos($auth,'function redirectToDashboard(): void');$end=strpos($auth,'function redirectIfLoggedIn()',$start);eval(substr($auth,$start,$end-$start));
if($path==='/fixture-reset'){$_SESSION=[];redirect('/');}
if($path==='/fixture-stale'){rememberBookingIntent($_SESSION,['category'=>'3'],time()-1800);$_SESSION['redirect_after_login']='/customer/book.php?category=3';redirect('/login.php');}
if($path==='/customer/book.php'){
    if(!isLoggedIn()){
        $source=file_get_contents($root.'/customer/includes/book_helpers.php');$start=strpos($source,'if (!isLoggedIn()) {');$end=strpos($source,'requireLogin(ROLE_CUSTOMER);',$start);eval(substr($source,$start,$end-$start));
    }
    if($_SESSION['user_role']!=='customer'){http_response_code(403);exit;}
    currentBookingIntent($_SESSION);
    echo '<h1>Synthetic booking destination</h1><p>No bookings can be created in this fixture.</p><p>Service category: '.(int)($_GET['category']??0).'; worker: '.(int)($_GET['worker_id']??0).'</p>';exit;
}
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    verifyCsrf();
    if(($_POST['action']??'')==='abandon_booking_intent'){clearBookingIntent($_SESSION);redirect('/');}
    // Explicit fixture-only accounts: no real password checking/DB access.
    $roles=['customer@example.invalid'=>'customer','worker@example.invalid'=>'worker','admin@example.invalid'=>'admin'];
    $role=$roles[$_POST['email']??'']??null;
    if($path==='/login.php'&&$role&&($_POST['password']??'')==='synthetic-fixture-pass'){
        $_SESSION['user_role']=$role;redirectToDashboard();
    }
    $error='Invalid email or password.';
}
$hadBookingIntent=isset($_SESSION['pending_booking']);$bookingIntent=currentBookingIntent($_SESSION);$bookingIntentExpired=$hadBookingIntent&&$bookingIntent===null;
$categories=[['id'=>3,'name'=>'Synthetic Plumbing','icon'=>'wrench','description'=>'Synthetic service fixture'],['id'=>5,'name'=>'Synthetic Electrical','icon'=>'zap','description'=>'Synthetic service fixture']];
$stats=['workers'=>0,'available_workers'=>0,'jobs'=>0,'rating'=>0,'review_count'=>0];$featuredWorkers=[];
$selectedRole=($_GET['role']??'')==='worker'?'worker':'customer';
$file=$path==='/'?'index.php':ltrim($path,'/');$source=file_get_contents($root.'/'.$file);
$start=strpos($source,'$pageTitle');$view=substr($source,$start);
$view=str_replace(["include __DIR__ . '/includes/header.php';","include __DIR__ . '/includes/footer.php';"],'',$view);
$view=str_replace("__DIR__ . '/includes/booking_intent_notice.php'",var_export($root.'/includes/booking_intent_notice.php',true),$view);
echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/css/main.css"><link rel="stylesheet" href="/assets/css/enhancements.css"><style>[data-animate],.animate-up{opacity:1!important;transform:none!important}</style></head><body>';
eval($view);echo '</body></html>';
