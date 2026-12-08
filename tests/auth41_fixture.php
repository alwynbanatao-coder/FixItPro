<?php
require_once __DIR__.'/test_guard.php';
require_once __DIR__.'/auth41_bootstrap.php';
require_once __DIR__.'/../includes/auth.php';
$pdo=getDB();if($pdo->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME)throw new RuntimeException('Wrong database.');
$dir=getenv('AUTH41_PRIVATE_DIR');
if(($argv[1]??'')==='verify') {
    $fixture=json_decode(file_get_contents($dir.'/fixture.json'),true);$checks=0;
    $check=function(bool $ok,string $label)use(&$checks){if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;echo 'PASS: '.$label.PHP_EOL;};
    foreach($fixture['roles']as$key=>$r){
        $q=$pdo->prepare('SELECT * FROM users WHERE email=?');$q->execute([$r['email']]);$rows=$q->fetchAll();$check(count($rows)===1,'exactly one '.$key.' account persisted');$u=$rows[0];
        $check($u['role']===$r['role'],'correct persisted '.$key.' role');
        $check(!empty($u['email_verified_at']),'email verification persisted for '.$key);
        if($key==='customer'){$check(password_verify($r['newPassword'],$u['password'])&&!password_verify($r['password'],$u['password']),'recovery changed only the intended credential');$check(!(bool)$u['is_active'],'suspension persisted without deleting account');$q=$pdo->prepare('SELECT COUNT(*) FROM email_verifications WHERE user_id=?');$q->execute([$u['id']]);$check((int)$q->fetchColumn()===0,'registration did not create a redundant verification link');}
        if($key==='worker'){$q=$pdo->prepare('SELECT id,is_available,id_document FROM worker_profiles WHERE user_id=?');$q->execute([$u['id']]);$profiles=$q->fetchAll();$check(count($profiles)===1&&!empty($profiles[0]['id_document']),'one worker profile retains synthetic document');$check(!(bool)$profiles[0]['is_available']&&!(bool)$u['is_verified'],'worker approval and online restrictions preserved');$q=$pdo->prepare("SELECT COUNT(*) FROM worker_verifications WHERE worker_id=? AND status='pending'");$q->execute([$profiles[0]['id']]);$check((int)$q->fetchColumn()===1,'worker document remains pending independent review');}
        if($key==='inactive')$check(!(bool)$u['is_active'],'inactive fixture was not reactivated');
    }
    echo "All $checks read-only authentication browser/database checks passed.\n";exit;
}
$tag=bin2hex(random_bytes(5));$f=['tag'=>$tag,'roles'=>[]];
foreach(['customer','worker','unverified','inactive','admin']as$label) {
    $role=in_array($label,['unverified','inactive'],true)?'customer':$label;
    $f['roles'][$label]=['name'=>'Synthetic '.ucfirst($label),'email'=>'auth41-'.$tag.'-'.$label.'@example.test','password'=>bin2hex(random_bytes(12)).'A!','newPassword'=>bin2hex(random_bytes(12)).'B!','role'=>$role];
    if(in_array($label,['customer','worker'],true))continue;
    $r=$f['roles'][$label];$pdo->prepare('INSERT INTO users(name,email,password,role,is_active,email_verified_at) VALUES (?,?,?,?,?,?)')->execute([$r['name'],$r['email'],password_hash($r['password'],PASSWORD_DEFAULT),$role,$label==='inactive'?0:1,$label==='unverified'?null:date('Y-m-d H:i:s')]);
}
file_put_contents($dir.'/fixture.json',json_encode($f));echo "Synthetic authentication fixture prepared privately.\n";
