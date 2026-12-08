<?php
require_once __DIR__.'/test_guard.php';
if(DB_NAME!=='fixitpro_profile42_test')throw new RuntimeException('Exact isolated profile database required.');
require_once __DIR__.'/../includes/config.php';
if(($argv[1]??'')==='init') {
    $server=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $q=$server->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?');$q->execute([DB_NAME]);
    if($q->fetchColumn())throw new RuntimeException('Refusing to overwrite an existing test database.');
    $server->exec('CREATE DATABASE `fixitpro_profile42_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if($db->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME)throw new RuntimeException('Wrong database.');
    $sql=file_get_contents(__DIR__.'/../db/install.sql');
    if(preg_match('/(?:^|;)\s*(?:DROP|TRUNCATE|DELETE|USE|ALTER)\b/i',$sql))throw new RuntimeException('Unexpected installer statement.');
    $db->exec($sql);echo 'Fresh '.DB_NAME.' initialized from canonical installer; MariaDB '.$db->query('SELECT VERSION()')->fetchColumn().".\n";exit;
}
require_once __DIR__.'/profile42_bootstrap.php';
require_once __DIR__.'/../includes/auth.php';
$pdo=getDB();if($pdo->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME)throw new RuntimeException('Wrong database.');
$dir=getenv('AUTH42_PRIVATE_DIR');
if(($argv[1]??'')==='verify') {
    $fixture=json_decode(file_get_contents($dir.'/fixture.json'),true);$checks=0;
    $check=function(bool $ok,string $label)use(&$checks){if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;echo 'PASS: '.$label."\n";};
    foreach($fixture['roles']as$key=>$r){$q=$pdo->prepare('SELECT * FROM users WHERE email=?');$q->execute([$r['email']]);$rows=$q->fetchAll();$check(count($rows)===1,'one persisted '.$key.' account');$check(!empty($rows[0]['email_verified_at']),'verified email retained for '.$key);if($key!=='worker')continue;$u=$rows[0];
        $q=$pdo->prepare('SELECT * FROM worker_profiles WHERE user_id=?');$q->execute([$u['id']]);$profiles=$q->fetchAll();$check(count($profiles)===1,'one linked worker profile');$p=$profiles[0];
        $check((int)$u['is_verified']===1&&(int)$p['is_available']===0,'identity approval does not activate online presence');
        $check($p['bio']==='Synthetic saved profile'&&$u['phone']==='09123456789'&&$u['name']===$r['name'],'failed saves did not overwrite valid profile');
        $check((float)$p['hourly_rate']===100.0&&(float)$p['minimum_billable_hours']===1.5,'profile pricing fields preserved');
        $q=$pdo->prepare('SELECT category_id FROM worker_services WHERE worker_id=?');$q->execute([$p['id']]);$check(array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))===[1],'selected service mapping is linked correctly');
        foreach(['worker_verifications'=>2,'worker_certifications'=>1,'portfolio_images'=>1]as$table=>$expected){$q=$pdo->prepare("SELECT * FROM $table WHERE worker_id=? ORDER BY id");$q->execute([$p['id']]);$rows=$q->fetchAll();$check(count($rows)===$expected,'no duplicate '.$table.' submissions');foreach($rows as$row){$check(is_file(__DIR__.'/../'.$row['file_path']),'backing '.$table.' file exists');$check((int)$row['reviewed_by']===(int)$fixture['roles']['admin']['id']&&!empty($row['reviewed_at']),'review metadata persisted for '.$table);}$statuses=array_column($rows,'status');$check($statuses===($table==='worker_verifications'?['approved','rejected']:($table==='worker_certifications'?['approved']:['archived'])),'correct final '.$table.' state');}
        $q=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=?');$q->execute([$u['id']]);$check((int)$q->fetchColumn()===4,'four review notifications persisted once');
        $q=$pdo->prepare('SELECT COUNT(*) FROM admin_audit_log WHERE admin_id=?');$q->execute([$fixture['roles']['admin']['id']]);$check((int)$q->fetchColumn()===4,'four atomic review audit entries persisted once');
    }
    echo "All $checks read-only profile browser/database checks passed.\n";exit;
}
$tag=bin2hex(random_bytes(5));$fixture=['tag'=>$tag,'roles'=>[]];
foreach(['worker','peer','customer','admin']as$key){
    $role=$key==='peer'?'worker':$key;
    $r=['name'=>'Synthetic '.ucfirst($key),'email'=>"profile42-$tag-$key@example.test",'password'=>bin2hex(random_bytes(12)).'A!','role'=>$role];
    if($key!=='worker') {
        $pdo->prepare('INSERT INTO users(name,email,password,role,email_verified_at) VALUES (?,?,?,?,NOW())')->execute([$r['name'],$r['email'],password_hash($r['password'],PASSWORD_DEFAULT),$role]);$r['id']=(int)$pdo->lastInsertId();
        if($role==='worker'){$pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$r['id']]);$r['profile_id']=(int)$pdo->lastInsertId();}
    }
    $fixture['roles'][$key]=$r;
}
file_put_contents($dir.'/fixture.json',json_encode($fixture),LOCK_EX);
file_put_contents($dir.'/synthetic.png',base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII='));
file_put_contents($dir.'/invalid.txt','Synthetic non-document upload.');
file_put_contents($dir.'/synthetic.pdf',"%PDF-1.4\n% Synthetic certification fixture only\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n");
echo "Synthetic profile fixture and files prepared privately.\n";
