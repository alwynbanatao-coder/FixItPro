<?php
// Only the separately staged, authorized synthetic application may use this bootstrap.
if(defined('QA557_BOOTSTRAPPED'))return;
if(!in_array(PHP_SAPI,['cli','cli-server'],true)||getenv('DB_NAME')!=='fixitpro_phase557_final_test')exit(2);
$base=str_replace('\\','/',dirname(__DIR__,2));
if(!preg_match('~/qa557-\d{8}-\d{6}$~D',$base)||!str_contains($base,'/.codex/visualizations/'))exit(2);
$private=$base.'-private';
if(!is_dir($private)||is_file(__DIR__.'/../includes/config.local.php'))exit(2);
define('QA557_BOOTSTRAPPED',true);
if(defined('DB_NAME')&&DB_NAME!=='fixitpro_phase557_final_test')exit(2);
if(!defined('DB_NAME'))define('DB_NAME','fixitpro_phase557_final_test');
if(!defined('APP_ENV'))define('APP_ENV','development');
if(!defined('APP_URL'))define('APP_URL','http://localhost');
// Configuration requires these names; they are deliberately non-deliverable fixtures.
if(!defined('SMTP_USERNAME'))define('SMTP_USERNAME','synthetic@example.invalid');
if(!defined('SMTP_APP_PASSWORD'))define('SMTP_APP_PASSWORD','');
ini_set('session.save_path',$private.'/sessions');
ini_set('error_log',$private.'/diagnostics.log');ini_set('display_errors','0');ini_set('log_errors','1');
foreach(['AUTH41_PRIVATE_DIR','AUTH42_PRIVATE_DIR','PHASE4_PRIVATE_DIR','PHASE5_FINAL_PRIVATE_DIR']as$key)putenv($key.'='.$private);
require_once __DIR__.'/../includes/db.php';
if(getDB()->query('SELECT DATABASE()')->fetchColumn()!=='fixitpro_phase557_final_test')exit(2);
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT']=static function(string $to,string $subject,string $html)use($private):bool{
    if(!str_ends_with($to,'@example.test'))throw new RuntimeException('Synthetic recipient required.');
    if(is_file($private.'/mail-failure'))return false;
    $file=$private.'/mail-'.hash('sha256',$to).'.json';$prior=is_file($file)?json_decode(file_get_contents($file),true):[];
    file_put_contents($file,json_encode(['html'=>$html,'count'=>(int)($prior['count']??0)+1]),LOCK_EX);return true;
};
// Measurements only in the staged loopback server; never record filters or response content.
$qaPath=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
if(PHP_SAPI==='cli-server'&&($_SERVER['HTTP_X_QA557_PUBLIC_TRACE']??'')==='1'){
    register_shutdown_function(static function()use($qaPath,$private){file_put_contents($private.'/public-trace.jsonl',json_encode(['route'=>$qaPath,'has_search'=>isset($_SESSION['pending_booking']),'category'=>$_SESSION['pending_booking']['category_id']??null,'active_session'=>session_status()===PHP_SESSION_ACTIVE,'private_session_path'=>str_replace('\\','/',session_save_path())===str_replace('\\','/',$private.'/sessions'),'has_session_cookie'=>isset($_COOKIE['PHPSESSID']),'request_method'=>$_SERVER['REQUEST_METHOD']??''])."\n",FILE_APPEND|LOCK_EX);});
}
if(PHP_SAPI==='cli-server'&&in_array($qaPath,['/Skilledworkers2/api/dss.php','/Skilledworkers2/api/chat.php'],true)){
    $qaPdo=getDB();$qaQuestions=(int)$qaPdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch()['Value'];$qaStart=hrtime(true);
    register_shutdown_function(static function()use($qaPdo,$qaQuestions,$qaStart,$qaPath,$private){
        try{$after=(int)$qaPdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch()['Value'];file_put_contents($private.'/request-metrics.jsonl',json_encode(['route'=>$qaPath,'sql_statements'=>max(0,$after-$qaQuestions-1),'php_ms'=>(hrtime(true)-$qaStart)/1e6,'php_peak_bytes'=>memory_get_peak_usage(false),'http_status'=>http_response_code()])."\n",FILE_APPEND|LOCK_EX);}catch(Throwable $e){error_log('Synthetic QA measurement unavailable.');}
    });
}
