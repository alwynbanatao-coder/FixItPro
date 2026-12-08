<?php
ob_start();
require_once __DIR__.'/test_guard.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/mailer.php';
$pdo=getDB();if(!in_array($pdo->query('SELECT DATABASE()')->fetchColumn(),['fixitpro_auth41_test','fixitpro_profile42_test','fixitpro_phase4_integration_test','fixitpro_discovery52_test','fixitpro_eligibility53_test','fixitpro_scoring54_test','fixitpro_explanation55_test','fixitpro_phase5_final_run_test'],true))throw new RuntimeException('Auth test database required.');
$checks=0;function authCheck(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;echo "PASS: $label\n";}
function authReject(callable $fn):bool{try{$fn();return false;}catch(DomainException|InvalidArgumentException $e){return true;}}
$tag=bin2hex(random_bytes(5));$password=bin2hex(random_bytes(12));
$data=static function(string $role,string $key) use ($tag,$password): array {
    static $evidence = null;
    if ($role==='worker' && $evidence===null) {
        $tmp=tempnam(sys_get_temp_dir(),'fixit-id-');
        if ($tmp===false) throw new RuntimeException('Synthetic identity fixture unavailable.');
        try {
            file_put_contents($tmp,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII='));
            $path=handleSecureUpload(['error'=>UPLOAD_ERR_OK,'tmp_name'=>$tmp,'name'=>'synthetic.png'],'verifications',['image/png']);
            $evidence=['front'=>$path,'back'=>$path,'selfie'=>$path];
        } finally { @unlink($tmp); }
    }
    return ['name'=>'Synthetic Auth Tester','email'=>"auth41-$tag-$key@example.test",'password'=>password_hash($password,PASSWORD_DEFAULT),'phone'=>'09171234567','role'=>$role,
        'terms_accepted'=>$role==='customer',
        'identity_type'=>$role==='worker'?'Philippine National ID':null,'identity_evidence'=>$role==='worker'?$evidence:null,'capture_method'=>$role==='worker'?'manual_upload':null];
};
if(($argv[1]??'')==='race-register') {try{registerVerifiedAccount($pdo,json_decode(stream_get_contents(STDIN),true));echo 'created';}catch(DomainException $e){echo 'rejected';}exit;}
if(($argv[1]??'')==='race-reset') {try{$a=json_decode(stream_get_contents(STDIN),true);consumeAccountToken($pdo,$a['token'],'reset',$a['password']);echo 'changed';}catch(DomainException $e){echo 'rejected';}exit;}
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT']=static fn()=>true;
clearAuthChallenge();beginAuthOtp($data('customer','challenge'),'register');$now=(int)$_SESSION['otp_time'];$code=$_SESSION['login_otp'];
authCheck($_SESSION['otp_resend_count']===0&&$_SESSION['otp_attempts']===0,'new challenge resets its own counters');
validateAuthOtp($code,$now+299);authCheck(true,'OTP valid immediately before five-minute deadline');
authCheck(authReject(fn()=>validateAuthOtp($code,$now+300)),'OTP rejected exactly at expiration');
foreach([$code.'x',[],null]as$bad)authCheck(authReject(fn()=>validateAuthOtp($bad,$now)),'malformed OTP rejected without stripping characters');
authCheck(authReject(fn()=>validateAuthOtp($code,$now)),'correct OTP rejected after three failed attempts');
authCheck(authReject(fn()=>deliverAuthOtp($now+59,true))&&$_SESSION['otp_resend_count']===0,'blocked early resend does not spend quota');
deliverAuthOtp($now+61,true);authCheck($_SESSION['login_otp']!==$code&&$_SESSION['otp_attempts']===0&&$_SESSION['otp_resend_count']===1,'resend replaces code and resets attempts');
authCheck(authReject(fn()=>validateAuthOtp($code,$now+61)),'superseded code rejected');
$before=$_SESSION['login_otp'];$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT']=static fn()=>false;
authCheck(authReject(fn()=>deliverAuthOtp($now+122,true))&&$_SESSION['login_otp']===$before&&$_SESSION['otp_resend_count']===1,'failed resend preserves old challenge and quota');
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT']=static fn()=>true;
$_SESSION['otp_resend_count']=5;authCheck(authReject(fn()=>deliverAuthOtp($now+180,true)),'five-resend server cap enforced');clearAuthChallenge();
authCheck(authReject(fn()=>validateAuthOtp($code,$now)),'consumed/missing challenge cannot be reused');
$customer=registerVerifiedAccount($pdo,$data('customer','customer'));$worker=registerVerifiedAccount($pdo,$data('worker','worker'));
authCheck(!empty($customer['email_verified_at'])&&!empty($worker['email_verified_at']),'OTP-backed registration sets email verification for both roles');
authCheck((int)$worker['is_verified']===0,'email proof does not grant worker administrator approval');
$q=$pdo->prepare('SELECT COUNT(*) FROM worker_profiles WHERE user_id=?');$q->execute([$worker['id']]);authCheck((int)$q->fetchColumn()===1,'worker profile created exactly once');
authCheck(authReject(fn()=>registerVerifiedAccount($pdo,$data('worker','worker'))),'duplicate email cannot overwrite an account');
class BrokenAuthProfilePDO extends PDO{public function prepare(string $query,array $options=[]):PDOStatement|false{if(str_contains($query,'INSERT INTO worker_profiles'))throw new RuntimeException('Synthetic profile write failure');return parent::prepare($query,$options);}}
$broken=new BrokenAuthProfilePDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
if($broken->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME)throw new RuntimeException('Wrong failure database');
$failed=$data('worker','rollback');$failedWrite=false;try{registerVerifiedAccount($broken,$failed);}catch(RuntimeException $e){$failedWrite=true;}
$q=$pdo->prepare('SELECT COUNT(*) FROM users WHERE email=?');$q->execute([$failed['email']]);authCheck($failedWrite&&(int)$q->fetchColumn()===0&&!$broken->inTransaction(),'dependent profile failure rolls account creation back');
$r=$data('customer','race');$procs=[];
for($i=0;$i<2;$i++){$log=tmpfile();$p=proc_open([PHP_BINARY,__FILE__,'race-register'],[0=>['pipe','r'],1=>$log,2=>$log],$pipes);fwrite($pipes[0],json_encode($r));fclose($pipes[0]);$procs[]=[$p,$log];}
$out=[];foreach($procs as[$p,$log]){$exit=proc_close($p);rewind($log);$out[]=trim(stream_get_contents($log));fclose($log);authCheck($exit===0,'concurrent registration finishes safely');}sort($out);authCheck($out===['created','rejected'],'two sessions create only one account for the same email');
$pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$customer['id']]);authCheck(authReject(fn()=>currentAuthAccount($pdo,$customer,true)),'suspension between password and OTP blocks session');$pdo->prepare('UPDATE users SET is_active=1,password=? WHERE id=?')->execute([password_hash('ChangedSyntheticPassword!',PASSWORD_DEFAULT),$customer['id']]);
authCheck(authReject(fn()=>currentAuthAccount($pdo,$customer,true)),'password change invalidates a pending sign-in challenge');
$token=bin2hex(random_bytes(32));$pdo->prepare('INSERT INTO email_verifications(user_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(),INTERVAL 1 HOUR))')->execute([$worker['id'],hash('sha256',$token)]);
$verifiedBefore=$worker['email_verified_at'];consumeAccountToken($pdo,$token,'verify');authCheck(authReject(fn()=>consumeAccountToken($pdo,$token,'verify')),'legacy verification token is single-use');
$q=$pdo->prepare('SELECT email_verified_at,is_verified FROM users WHERE id=?');$q->execute([$worker['id']]);$row=$q->fetch();authCheck($row['email_verified_at']===$verifiedBefore&&(int)$row['is_verified']===0,'legacy verification preserves verified timestamp and worker approval');
$q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$customer['id']]);$current=$q->fetch();$reset=bin2hex(random_bytes(32));
$pdo->prepare('INSERT INTO password_resets(user_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE))')->execute([$customer['id'],hash('sha256',$reset)]);
authCheck(authReject(fn()=>consumeAccountToken($pdo,$reset,'reset','short')),'recovery cannot weaken registration password minimum');
$procs=[];for($i=0;$i<2;$i++){$log=tmpfile();$p=proc_open([PHP_BINARY,__FILE__,'race-reset'],[0=>['pipe','r'],1=>$log,2=>$log],$pipes);fwrite($pipes[0],json_encode(['token'=>$reset,'password'=>'ConcurrentResetPassword!']));fclose($pipes[0]);$procs[]=[$p,$log];}
$out=[];foreach($procs as[$p,$log]){$exit=proc_close($p);rewind($log);$out[]=trim(stream_get_contents($log));fclose($log);authCheck($exit===0,'concurrent reset finishes safely');}sort($out);authCheck($out===['changed','rejected'],'reset token changes password exactly once under concurrent requests');
$q=$pdo->prepare('SELECT password FROM users WHERE id=?');$q->execute([$customer['id']]);$passRow=$q->fetch();authCheck(password_verify('ConcurrentResetPassword!',$passRow['password']),'reset token updates account password safely');
foreach(['not-token',[],str_repeat('a',64)]as$invalid)authCheck(authReject(fn()=>consumeAccountToken($pdo,$invalid,'reset','SyntheticPassword!')),'invalid reset token rejected');
$expired=bin2hex(random_bytes(32));$pdo->prepare('INSERT INTO password_resets(user_id,token_hash,expires_at) VALUES (?,?,NOW())')->execute([$customer['id'],hash('sha256',$expired)]);authCheck(authReject(fn()=>consumeAccountToken($pdo,$expired,'reset','SyntheticPassword!')),'token rejected at stored expiry boundary');
foreach(['//attacker.invalid','/customer/../admin/dashboard.php','/customer/%2f%2fattacker.invalid','/worker/dashboard.php','https://attacker.invalid']as$target)authCheck(safeAuthRedirect($target,'customer')===null,'unsafe or cross-role customer redirect rejected');
authCheck(safeAuthRedirect('/customer/book.php?category=1','customer')!==null,'valid booking intent preserved');
authCheck(sendAccountToken($pdo,(int)$worker['id'],'verify')===false,'already-verified account receives no second verification email');
class BrokenResetConsumePDO extends PDO{public function prepare(string $query,array $options=[]):PDOStatement|false{if(str_contains($query,'UPDATE password_resets SET used=1'))throw new RuntimeException('Synthetic token storage failure');return parent::prepare($query,$options);}}
$brokenReset=new BrokenResetConsumePDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
if($brokenReset->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME)throw new RuntimeException('Wrong reset failure database');
$faultToken=bin2hex(random_bytes(32));$pdo->prepare('INSERT INTO password_resets(user_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE))')->execute([$worker['id'],hash('sha256',$faultToken)]);
$fault=false;try{consumeAccountToken($brokenReset,$faultToken,'reset','SyntheticResetFailure!');}catch(RuntimeException $e){$fault=true;}
$q=$pdo->prepare('SELECT password FROM users WHERE id=?');$q->execute([$worker['id']]);authCheck($fault&&password_verify($password,(string)$q->fetchColumn())&&!$brokenReset->inTransaction(),'dependent token failure rolls password change back');
consumeAccountToken($pdo,$faultToken,'reset','SyntheticResetRetry!');authCheck(true,'rolled-back reset remains usable for legitimate retry');
$legacy=$data('customer','legacy-token');$pdo->prepare('INSERT INTO users(name,email,password,role) VALUES (?,?,?,?)')->execute([$legacy['name'],$legacy['email'],$legacy['password'],'customer']);$legacyId=(int)$pdo->lastInsertId();
sendAccountToken($pdo,$legacyId,'verify');authCheck(authReject(fn()=>sendAccountToken($pdo,$legacyId,'verify')),'legacy email resend uses stored cooldown');
$q=$pdo->prepare('SELECT COUNT(*) FROM email_verifications WHERE user_id=? AND used=0');$q->execute([$legacyId]);authCheck((int)$q->fetchColumn()===1,'blocked resend preserves the current verification token');
$pdo->prepare('UPDATE email_verifications SET created_at=DATE_SUB(NOW(),INTERVAL 61 SECOND),expires_at=expires_at WHERE user_id=?')->execute([$legacyId]);
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT']=static fn()=>false;
authCheck(authReject(fn()=>sendAccountToken($pdo,$legacyId,'verify')),'email delivery failure is reported safely');
$q->execute([$legacyId]);authCheck((int)$q->fetchColumn()===1,'failed email transaction preserves old token and rolls new token back');
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT']=static fn()=>true;$limited=$data('customer','delivery-cap');
for($i=0;$i<6;$i++)beginAuthOtp($limited,'register');
authCheck(authReject(fn()=>beginAuthOtp($limited,'register')),'restarting registration cannot bypass stored OTP delivery cap');
authCheck(!isset($_SESSION['login_otp']),'rate-limited initial challenge creates no usable OTP');
echo "All $checks authentication workflow checks passed on ".DB_NAME.". Synthetic fixtures retained.\n";
