<?php
require_once __DIR__.'/profile42_bootstrap.php';
if(PHP_SAPI!=='cli-server'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'){http_response_code(403);exit;}
$path=rawurldecode(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH));
// The existing public brand asset shares the upload root; private uploads stay denied.
if($path==='/Skilledworkers2/assets/uploads/FixitProLogo-removebg-preview.png')return false;
if(preg_match('~/(?:tests|storage|db|docs|\.git)(?:/|$)|/assets/uploads/|/includes/config~',$path)){http_response_code(403);exit;}
if(!str_starts_with($path,'/__task42/'))return false;
require_once __DIR__.'/../includes/auth.php';
$pdo=getDB();if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='fixitpro_profile42_test'){http_response_code(503);exit;}
$dir=getenv('AUTH42_PRIVATE_DIR');$fixture=json_decode(file_get_contents($dir.'/fixture.json'),true);
header('Content-Type: application/json');header('Cache-Control: no-store');
if($path==='/__task42/fixture'){echo json_encode($fixture);exit;}
$role=$_GET['role']??$_POST['role']??'worker';$r=$fixture['roles'][$role]??null;if(!$r){http_response_code(400);exit;}
if($path==='/__task42/mail'){$file=$dir.'/mail-'.hash('sha256',$r['email']).'.json';$mail=is_file($file)?json_decode(file_get_contents($file),true):[];preg_match('/<strong>(\d{6})<\/strong>/',$mail['html']??'',$m);echo json_encode(['otp'=>$m[1]??null,'count'=>$mail['count']??0]);exit;}
if($path==='/__task42/state') {
    $q=$pdo->prepare('SELECT id,name,phone,address,is_verified,email_verified_at FROM users WHERE email=?');$q->execute([$r['email']]);$u=$q->fetch();$p=null;$lists=[];$services=[];
    if($u){$q=$pdo->prepare('SELECT id,bio,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking FROM worker_profiles WHERE user_id=?');$q->execute([$u['id']]);$p=$q->fetch();}
    if($p){foreach(['verification'=>'worker_verifications','certification'=>'worker_certifications','portfolio'=>'portfolio_images']as$type=>$table){$q=$pdo->prepare("SELECT id,status,file_path,reviewed_by,reviewed_at FROM $table WHERE worker_id=? ORDER BY id");$q->execute([$p['id']]);$lists[$type]=$q->fetchAll();foreach($lists[$type]as&$row){$row['file_exists']=is_file(__DIR__.'/../'.$row['file_path']);}unset($row);}$q=$pdo->prepare('SELECT category_id FROM worker_services WHERE worker_id=? ORDER BY category_id');$q->execute([$p['id']]);$services=$q->fetchAll(PDO::FETCH_COLUMN);}
    $audit=0;$notifications=0;if($u){$q=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=?');$q->execute([$u['id']]);$notifications=(int)$q->fetchColumn();}
    echo json_encode(['user'=>$u,'profile'=>$p,'submissions'=>$lists,'services'=>$services,'notifications'=>$notifications,'authenticated'=>isset($_SESSION['user_id'])]);exit;
}
http_response_code(404);
