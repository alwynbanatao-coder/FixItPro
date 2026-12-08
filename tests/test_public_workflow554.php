<?php
// No config/bootstrap, database, SMTP, or private filesystem access.
define('BASE_URL','/Skilledworkers2-backup-20261122');
define('ROLE_CUSTOMER','customer'); define('ROLE_WORKER','worker'); define('ROLE_ADMIN','admin');
require_once dirname(__DIR__).'/includes/booking_intent.php';
require_once dirname(__DIR__).'/includes/auth_workflows.php';
$checks=0;
function publicCheck(bool $value,string $label): void {global $checks;$checks++;if(!$value)throw new RuntimeException('FAIL: '.$label);}
foreach(['1','2147483647'] as $id)publicCheck(bookingIntentId($id)===(int)$id,'valid ID');
foreach([null,[],1,'0','-1','1e2','1/2','2147483648','<script>',''] as $id)publicCheck(bookingIntentId($id)===null,'invalid ID refused');
$session=[];$intent=rememberBookingIntent($session,['category'=>'3','worker_id'=>'7','location'=>'<script>SYNTHETIC_ADDRESS</script>'],100);
publicCheck(!str_contains(json_encode($session),'SYNTHETIC_ADDRESS'),'location text never retained');
publicCheck(bookingIntentTarget($intent,BASE_URL)==='/Skilledworkers2-backup-20261122/customer/book.php?worker_id=7&category=3','IDs-only target');
publicCheck(currentBookingIntent($session,1899)!==null,'before expiration');
$session['redirect_after_login']=bookingIntentTarget($intent,BASE_URL);
publicCheck(currentBookingIntent($session,1900)===null && !isset($session['redirect_after_login']),'expiry clears matching destination');
foreach([['created_at'=>101],['created_at'=>'100'],['created_at'=>100,'category_id'=>[],'worker_id'=>7],['worker_id'=>7,'category_id'=>3]] as $invalid){$session=['pending_booking'=>$invalid];publicCheck(currentBookingIntent($session,100)===null,'invalid/stale intent rejected');}
$a=[];$b=[];rememberBookingIntent($a,['category'=>'3'],100);publicCheck(currentBookingIntent($b,100)===null,'independent sessions do not inherit context');
$a['redirect_after_login']='/Skilledworkers2-backup-20261122/worker/calendar.php';clearBookingIntent($a);publicCheck($a['redirect_after_login']==='/Skilledworkers2-backup-20261122/worker/calendar.php','unrelated redirect preserved');
$session=[];rememberBookingIntent($session,[],100);publicCheck(currentBookingIntent($session,100)!==null,'all-services intent retained');
rememberBookingIntent($session,['category'=>'5'],101);publicCheck($session['pending_booking']['worker_id']===null,'new search replaces old worker');
// Exercise the real redirect function without bootstrapping authentication/DB.
$source=file_get_contents(dirname(__DIR__).'/includes/auth.php');
$start=strpos($source,'function redirectToDashboard(): void');
$end=strpos($source,'function redirectIfLoggedIn()', $start);
eval(substr($source,$start,$end-$start));
final class IntentRedirect extends RuntimeException {}
function redirect(string $target): void {throw new IntentRedirect($target);}
foreach(['customer','worker','admin'] as $role){
    $_SESSION=['user_role'=>$role];$intent=rememberBookingIntent($_SESSION,['category'=>'3','worker_id'=>'7']);
    $_SESSION['redirect_after_login']=bookingIntentTarget($intent,BASE_URL);
    try{redirectToDashboard();throw new LogicException('redirect missing');}catch(IntentRedirect $e){
        publicCheck($e->getMessage()===($role==='customer'?'/Skilledworkers2-backup-20261122/customer/book.php?worker_id=7&category=3':"/$role/dashboard.php"),'role-safe target');
        publicCheck($role==='customer'?isset($_SESSION['pending_booking']):!isset($_SESSION['pending_booking'],$_SESSION['redirect_after_login']),'role-safe context retention');
    }
}
$_SESSION=['user_role'=>'customer','pending_booking'=>['worker_id'=>7,'category_id'=>3,'created_at'=>time()-1800], 'redirect_after_login'=>'/Skilledworkers2/customer/book.php?category=3'];
try{redirectToDashboard();}catch(IntentRedirect $e){publicCheck($e->getMessage()==='/customer/dashboard.php','expired intent cannot force stale redirect');}
foreach(['customer','worker','admin'] as $role){
    $session=[];$intent=rememberBookingIntent($session,['category'=>'3'],time()-1800);$session['redirect_after_login']=bookingIntentTarget($intent,BASE_URL);
    prepareBookingIntentForRole($session,$role);publicCheck(!isset($session['pending_booking'],$session['redirect_after_login']),'successful sign-in discards expired targets for every role');
}
publicCheck(str_contains($source,"prepareBookingIntentForRole(\$_SESSION, (string)\$user['role']);"),'loginUser prepares context before direct OAuth redirect');
// Authentication challenge cleanup leaves booking context alone.
$_SESSION=[];rememberBookingIntent($_SESSION,['category'=>'3']);$_SESSION['otp_mode']='register';clearAuthChallenge();publicCheck(isset($_SESSION['pending_booking'])&&!isset($_SESSION['otp_mode']),'OTP cleanup retains intent');
$home=file_get_contents(dirname(__DIR__).'/index.php');
publicCheck(str_starts_with($home,'<?php'),'homepage starts PHP before sending output');
publicCheck(!str_contains($home,'name="location"')&&!str_contains($home,'form.location'),'no anonymous address field or JS reference');
publicCheck(str_contains($home,'name="category"'),'service selector retained');
foreach(['Our AI ranks','background-checked','automatic arrival detection','under 2 minutes','direct encrypted chat','kept encrypted','Join hundreds'] as $claim){
    publicCheck(!str_contains($home.file_get_contents(dirname(__DIR__).'/register.php'),$claim),'unsupported copy removed');
}
echo "PASS: {$checks} database-free public workflow/redirect checks.\n";
