<?php
// Loopback-only test controls. This router is never part of the normal application.
require_once __DIR__.'/auth41_bootstrap.php';
if(PHP_SAPI!=='cli-server'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'){http_response_code(403);exit;}
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(str_starts_with($path,'/Skilledworkers2/tests/')){http_response_code(403);exit;}
if(!str_starts_with($path,'/__task41/'))return false;
require_once __DIR__.'/../includes/auth.php';
$pdo=getDB();if($pdo->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME){http_response_code(503);exit;}
$dir=getenv('AUTH41_PRIVATE_DIR');$fixture=json_decode(file_get_contents($dir.'/fixture.json'),true);
header('Content-Type: application/json');header('Cache-Control: no-store');
if($path==='/__task41/fixture'){echo json_encode($fixture);exit;}
$role=$_POST['role']??$_GET['role']??'customer';$r=$fixture['roles'][$role]??null;if(!$r){http_response_code(400);exit;}
if($path==='/__task41/mail') {
    $file=$dir.'/mail-'.hash('sha256',$r['email']).'.json';$mail=is_file($file)?json_decode(file_get_contents($file),true):[];$html=$mail['html']??'';
    preg_match('/<strong>(\d{6})<\/strong>/',$html,$otp);preg_match('/href="([^"]+)"/',$html,$url);
    echo json_encode(['otp'=>$otp[1]??null,'url'=>isset($url[1])?html_entity_decode($url[1],ENT_QUOTES):null,'count'=>(int)($mail['count']??0)]);exit;
}
if($path==='/__task41/control'&&$_SERVER['REQUEST_METHOD']==='POST') {
    $action=$_POST['action']??'';
    if($action==='expire_otp')$_SESSION['otp_time']=time()-300;
    elseif($action==='cooldown')$_SESSION['otp_time']=time()-61;
    elseif($action==='inactive')$pdo->prepare('UPDATE users SET is_active=0 WHERE email=?')->execute([$r['email']]);
    elseif($action==='expire_reset')$pdo->prepare('UPDATE password_resets SET expires_at=DATE_SUB(NOW(),INTERVAL 1 SECOND) WHERE user_id IN (SELECT id FROM users WHERE email=?)')->execute([$r['email']]);
    else {http_response_code(400);exit;}
    echo json_encode(['success'=>true]);exit;
}
if($path==='/__task41/state') {
    $q=$pdo->prepare('SELECT id,is_active,is_verified,email_verified_at FROM users WHERE email=?');$q->execute([$r['email']]);$user=$q->fetch();
    $profiles=0;$tokens=0;if($user){$q=$pdo->prepare('SELECT COUNT(*) FROM worker_profiles WHERE user_id=?');$q->execute([$user['id']]);$profiles=(int)$q->fetchColumn();$q=$pdo->prepare('SELECT COUNT(*) FROM email_verifications WHERE user_id=?');$q->execute([$user['id']]);$tokens=(int)$q->fetchColumn();}
    $available=false;if($user){$q=$pdo->prepare('SELECT is_available FROM worker_profiles WHERE user_id=?');$q->execute([$user['id']]);$available=(bool)$q->fetchColumn();}
    echo json_encode(['exists'=>(bool)$user,'active'=>(bool)($user['is_active']??false),'approved'=>(bool)($user['is_verified']??false),'email_verified'=>!empty($user['email_verified_at']),'available'=>$available,'profiles'=>$profiles,'email_tokens'=>$tokens,'authenticated'=>isset($_SESSION['user_id']),'mode'=>$_SESSION['otp_mode']??null,'attempts'=>(int)($_SESSION['otp_attempts']??0),'resends'=>(int)($_SESSION['otp_resend_count']??0)]);exit;
}
http_response_code(404);
