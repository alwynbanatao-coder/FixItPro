<?php
require_once __DIR__ . '/profile_uploads.php';
// Shared authentication workflow policies; no schema changes or implicit writes.
function clearAuthChallenge(): void {
    foreach (['pending_user','pending_register','otp_mode','login_otp','otp_time','otp_attempts','otp_resend_count','remember_device'] as $key) unset($_SESSION[$key]);
}

function safeAuthRedirect(mixed $target, ?string $role = null): ?string {
    if (!is_string($target) || $target === '' || preg_match('/[\\\\\x00-\x20]/', $target) || !str_starts_with($target, '/') || str_starts_with($target, '//')) return null;
    $path=parse_url($target,PHP_URL_PATH);
    if (!is_string($path) || str_contains(rawurldecode($path),'..') || str_contains(rawurldecode($path),'\\') || str_contains(rawurldecode($path),'//')) return null;
    $base=rtrim((string)(parse_url(BASE_URL,PHP_URL_PATH)??''),'/');
    $local=$base!==''&&str_starts_with($path,$base.'/')?substr($path,strlen($base)):$path;
    if ($role!==null && !str_starts_with($local,'/'.$role.'/') && $local!=='/chat.php') return null;
    return $target;
}

/** Delivery succeeds before a new challenge replaces the previous code. */
function deliverAuthOtp(?int $now = null, bool $resend = false): void {
    $now=$now??time();$mode=$_SESSION['otp_mode']??'';
    $subject=$mode==='register'?($_SESSION['pending_register']??null):($_SESSION['pending_user']??null);
    if (!in_array($mode,['register','login','email_verify'],true) || !is_array($subject) || !is_string($subject['email']??null)) throw new DomainException('Please restart registration or sign-in.');
    if ($resend && $now-(int)($_SESSION['otp_time']??0)<60) throw new DomainException('Please wait before requesting a new code.');
    if ($resend && (int)($_SESSION['otp_resend_count']??0)>=5) throw new DomainException('Too many resend attempts. Please wait 15 minutes before restarting registration or sign-in.');
    // A new session/challenge must not bypass the email delivery limit.
    // Purpose-hashed identifiers keep OTP events separate from password failures.
    $pdo=getDB();$key='otp:'.hash('sha256',$mode.':'.strtolower($subject['email']));$lock='auth-otp:'.substr(hash('sha256',DB_NAME.':'.$key),0,40);
    $q=$pdo->prepare('SELECT GET_LOCK(?,5)');$q->execute([$lock]);
    if((int)$q->fetchColumn()!==1)throw new DomainException('Please wait before requesting another code.');
    try {
    $q=$pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE email=? AND attempted_at>DATE_SUB(NOW(),INTERVAL 15 MINUTE)');$q->execute([$key]);
    if((int)$q->fetchColumn()>=6)throw new DomainException('Too many code requests. Please wait 15 minutes and try again.');
    $pdo->prepare('INSERT INTO login_attempts(email,ip_address,success) VALUES (?,NULL,1)')->execute([$key]);
    do { $code=str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT); } while($code===($_SESSION['login_otp']??null));
    $html='<p>Your FixItPro verification code is <strong>'.e($code).'</strong>.</p><p>This code expires in 5 minutes.</p>';
    if (!sendAppEmail($subject['email'],'Your FixItPro verification code',$html,false)) throw new DomainException('We could not deliver your code. Please try again later.');
    $_SESSION['login_otp']=$code;$_SESSION['otp_time']=$now;$_SESSION['otp_attempts']=0;
    if($resend)$_SESSION['otp_resend_count']=(int)($_SESSION['otp_resend_count']??0)+1;
    } finally {$pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
}

function beginAuthOtp(array $subject,string $mode): void {
    clearAuthChallenge();
    $_SESSION[$mode==='register'?'pending_register':'pending_user']=$subject;
    $_SESSION['otp_mode']=$mode;$_SESSION['otp_resend_count']=0;
    try { deliverAuthOtp(); } catch(Throwable $e) {clearAuthChallenge();throw $e;}
}

function validateAuthOtp(mixed $code,?int $now=null): void {
    $now=$now??time();$issued=$_SESSION['otp_time']??null;$expected=$_SESSION['login_otp']??null;
    if(!is_int($issued)||$issued>$now||$now-$issued>=300||!is_string($expected)||!preg_match('/^\d{6}$/D',$expected)) throw new DomainException('Your code has expired. Please request a new one below.');
    $used=(int)($_SESSION['otp_attempts']??0);
    if($used>=3)throw new DomainException('Too many failed attempts. Please request a new code.');
    if(!is_string($code)||!preg_match('/^\d{6}$/D',$code)||!hash_equals($expected,$code)) {
        $_SESSION['otp_attempts']=$used+1;$left=max(0,2-$used);
        throw new DomainException($left?'Incorrect code — '.$left.' attempt(s) remaining.':'Too many failed attempts. Please request a new code.');
    }
}

function registerVerifiedAccount(PDO $pdo,array $data): array {
    if(!in_array($data['role']??null,['customer','worker'],true))throw new DomainException('Invalid registration role.');
    $pdo->beginTransaction();
    try {
        if ($data['role']==='worker' && !empty($data['id_document_path'])) profileUploadFile($data['id_document_path'],'verifications');
        $q=$pdo->prepare('SELECT id FROM users WHERE email=?');$q->execute([$data['email']]);
        if($q->fetchColumn())throw new DomainException('An account with this email already exists. Please sign in.');
        $pdo->prepare('INSERT INTO users(name,email,password,role,phone,email_verified_at) VALUES (?,?,?,?,?,NOW())')->execute([$data['name'],$data['email'],$data['password'],$data['role'],$data['phone']]);
        $id=(int)$pdo->lastInsertId();
        if($data['role']==='worker') {
            $document=$data['id_document_path']??null;
            $pdo->prepare('INSERT INTO worker_profiles(user_id,id_document) VALUES (?,?)')->execute([$id,$document]);$profile=(int)$pdo->lastInsertId();
            if($document)$pdo->prepare("INSERT INTO worker_verifications(worker_id,document_type,file_path,status) VALUES (?,'Government ID',?,'pending')")->execute([$profile,$document]);
        }
        $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$id]);$user=$q->fetch();
        if(!$user)throw new RuntimeException('Registration did not return an account.');
        $pdo->commit();ProfileUploadRecovery::finishRegistration($data['upload_recovery']??null,'committed');return $user;
    } catch(Throwable $e) {
        if($pdo->inTransaction())$pdo->rollBack();
        ProfileUploadRecovery::finishRegistration($data['upload_recovery']??null,'rolled_back_retained');
        if($e instanceof PDOException && $e->getCode()==='23000')throw new DomainException('An account with this email already exists. Please sign in.');
        throw $e;
    }
}

/** Recheck a password/OAuth-backed identity before issuing an authenticated session. */
function currentAuthAccount(PDO $pdo,array $expected,bool $verifyEmail=false): array {
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT * FROM users WHERE id=? FOR UPDATE');$q->execute([(int)($expected['id']??0)]);$user=$q->fetch();
        if(!$user||!(bool)$user['is_active']||$user['role']!==($expected['role']??null)||$user['email']!==($expected['email']??null)||!hash_equals((string)$user['password'],(string)($expected['password']??'')))throw new DomainException('This sign-in is no longer valid. Please sign in again.');
        if($verifyEmail) {
            $pdo->prepare('UPDATE users SET email_verified_at=COALESCE(email_verified_at,NOW()) WHERE id=?')->execute([$user['id']]);
            $pdo->prepare('UPDATE email_verifications SET used=1 WHERE user_id=? AND used=0')->execute([$user['id']]);
            $q->execute([$user['id']]);$user=$q->fetch();
        }
        $pdo->commit();return $user;
    } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

/** Consume legacy email/reset links under the same account -> token lock order. */
function consumeAccountToken(PDO $pdo,mixed $token,string $kind,?string $password=null): array {
    if(!in_array($kind,['verify','reset'],true))throw new LogicException('Invalid token purpose.');
    if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))throw new DomainException('This link is invalid or expired.');
    if($kind==='reset'&&($password===null||strlen($password)<8))throw new InvalidArgumentException('Password must be at least 8 characters.');
    $table=$kind==='verify'?'email_verifications':'password_resets';$hash=hash('sha256',$token);
    $q=$pdo->prepare('SELECT user_id FROM '.$table.' WHERE token_hash=? LIMIT 1');$q->execute([$hash]);$id=(int)$q->fetchColumn();
    if(!$id)throw new DomainException('This link is invalid or expired.');
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1 FOR UPDATE');$q->execute([$id]);$user=$q->fetch();
        if(!$user)throw new DomainException('This link is invalid or expired.');
        $q=$pdo->prepare('SELECT id FROM '.$table.' WHERE user_id=? AND token_hash=? AND used=0 AND expires_at>NOW() FOR UPDATE');$q->execute([$id,$hash]);
        if(!$q->fetchColumn())throw new DomainException('This link is invalid or expired.');
        if($kind==='verify')$pdo->prepare('UPDATE users SET email_verified_at=COALESCE(email_verified_at,NOW()) WHERE id=?')->execute([$id]);
        else {
            $pdo->prepare('UPDATE users SET password=? WHERE id=?')->execute([password_hash($password,PASSWORD_DEFAULT),$id]);
            $pdo->prepare('UPDATE trusted_devices SET expires_at=LEAST(expires_at,NOW()) WHERE user_id=?')->execute([$id]);
        }
        $pdo->prepare('UPDATE '.$table.' SET used=1 WHERE user_id=? AND used=0')->execute([$id]);
        $pdo->commit();return $user;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

/** Lock and rate-limit the existing email-token workflows; failed delivery rolls back. */
function sendAccountToken(PDO $pdo,int $userId,string $kind): bool {
    if(!in_array($kind,['verify','reset'],true))throw new LogicException('Invalid token purpose.');
    $table=$kind==='verify'?'email_verifications':'password_resets';$minutes=$kind==='verify'?1440:30;
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1 FOR UPDATE');$q->execute([$userId]);$user=$q->fetch();
        if(!$user||($kind==='verify'&&!empty($user['email_verified_at']))){$pdo->commit();return false;}
        $q=$pdo->prepare('SELECT COUNT(*) AS recent,MAX(created_at) AS latest FROM '.$table.' WHERE user_id=? AND created_at>DATE_SUB(NOW(),INTERVAL 1 HOUR)');$q->execute([$userId]);$rate=$q->fetch();
        if((int)$rate['recent']>=5||(!empty($rate['latest'])&&time()-strtotime($rate['latest'])<60))throw new DomainException('Please wait before requesting another email.');
        $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);
        $url=buildTrustedAppUrl(defined('APP_URL')?APP_URL:'',BASE_URL,APP_ENV,$kind==='verify'?'verify-email.php':'reset-password.php',['token'=>$token]);
        $pdo->prepare('INSERT INTO '.$table.' (user_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(),INTERVAL '.$minutes.' MINUTE))')->execute([$userId,$hash]);
        $subject=$kind==='verify'?'Verify your FixItPro email address':'Reset your FixItPro password';
        $body='<p>Hi '.e($user['name']).',</p><p><a href="'.e($url).'">'.$subject.'</a></p><p>This link expires in '.$minutes.' minutes.</p>';
        if(!sendAppEmail($user['email'],$subject,$body,false))throw new DomainException('We could not deliver the email. Please try again later.');
        $pdo->prepare('UPDATE '.$table.' SET used=1 WHERE user_id=? AND token_hash<>? AND used=0')->execute([$userId,$hash]);
        $pdo->commit();return true;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
