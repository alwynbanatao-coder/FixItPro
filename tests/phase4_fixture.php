<?php
require_once __DIR__.'/test_guard.php';
if(DB_NAME!=='fixitpro_phase4_integration_test')throw new RuntimeException('Exact isolated profile database required.');
require_once __DIR__.'/../includes/config.php';
if(($argv[1]??'')==='init') {
    $server=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $q=$server->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?');$q->execute([DB_NAME]);
    if($q->fetchColumn())throw new RuntimeException('Refusing to overwrite an existing test database.');
    $server->exec('CREATE DATABASE `fixitpro_phase4_integration_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if($db->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME)throw new RuntimeException('Wrong database.');
    $sql=file_get_contents(__DIR__.'/../db/install.sql');
    if(preg_match('/(?:^|;)\s*(?:DROP|TRUNCATE|DELETE|USE|ALTER)\b/i',$sql))throw new RuntimeException('Unexpected installer statement.');
    $db->exec($sql);echo 'Fresh '.DB_NAME.' initialized from canonical installer; MariaDB '.$db->query('SELECT VERSION()')->fetchColumn().".\n";exit;
}
require_once __DIR__.'/phase4_bootstrap.php';
require_once __DIR__.'/../includes/auth.php';
$pdo=getDB();if($pdo->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME)throw new RuntimeException('Wrong database.');
$dir=getenv('PHASE4_PRIVATE_DIR');
if(($argv[1]??'')==='verify') {
 $f=json_decode(file_get_contents($dir.'/fixture.json'),true);$checks=0;
 $check=function(bool $ok,string $label)use(&$checks){if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;echo 'PASS: '.$label."\n";};
 $q=$pdo->prepare('SELECT * FROM users WHERE email=?');$q->execute([$f['roles']['worker']['email']]);$workers=$q->fetchAll();$check(count($workers)===1,'one worker account persisted');$user=$workers[0];$check(!empty($user['email_verified_at'])&&(int)$user['is_verified']===1,'email and administrator verification both persisted');
 $q=$pdo->prepare('SELECT * FROM worker_profiles WHERE user_id=?');$q->execute([$user['id']]);$profiles=$q->fetchAll();$check(count($profiles)===1,'one linked worker profile');$profile=$profiles[0];$check((int)$profile['is_available']===0&&(int)$profile['accepts_advance_booking']===1,'offline advance policy retained');
 foreach(['worker_verifications','worker_certifications','portfolio_images']as$table){$q=$pdo->prepare("SELECT * FROM $table WHERE worker_id=?");$q->execute([$profile['id']]);$rows=$q->fetchAll();$check(count($rows)===1,'one '.$table.' submission');$check($rows[0]['status']==='approved'&&(int)$rows[0]['reviewed_by']===(int)$f['roles']['admin']['id'],'approval metadata retained for '.$table);$check(is_file(__DIR__.'/../'.$rows[0]['file_path']),'backing file retained for '.$table);if($table==='worker_verifications')$check($profile['id_document']===$rows[0]['file_path'],'profile identity pointer remains correct');}
 $q=$pdo->prepare('SELECT * FROM bookings WHERE worker_id=? ORDER BY id');$q->execute([$user['id']]);$bookings=$q->fetchAll();$check(count($bookings)===2,'exactly two browser workflow bookings');$main=$bookings[0];$alternate=$bookings[1];$check($main['status']==='accepted'&&$alternate['status']==='cancelled','accepted and cancelled states persisted');
 $check($main['scheduled_at']===$f['proposal_date'].' 13:00:00'&&$main['proposed_time']===null,'accepted proposal became authoritative schedule');$check((float)$main['hourly_rate_snapshot']===350.0&&(float)$main['minimum_billable_hours_snapshot']===1.5&&(int)$main['estimated_duration_hours']===1&&(float)$main['estimated_labor_cost']===525.0,'booking pricing snapshots remain unchanged');
 $check($main['travel_started_at']===null&&$main['travel_started_at_ms']===null,'future acceptance did not start travel');$q=$pdo->prepare('SELECT COUNT(*) FROM worker_locations WHERE worker_id=?');$q->execute([$user['id']]);$check((int)$q->fetchColumn()===0,'onboarding/acceptance/chat created no GPS records');
 $q=$pdo->prepare('SELECT message FROM messages WHERE booking_id=? ORDER BY id');$q->execute([$main['id']]);$messages=$q->fetchAll(PDO::FETCH_COLUMN);$check($messages===['Synthetic customer draft after network failure','Synthetic ambiguous delivery','Synthetic worker reply'],'three intended messages persisted exactly once');
 $q=$pdo->prepare("SELECT COUNT(*) FROM notifications WHERE dedupe_key LIKE ?");$q->execute(['chat:'.$main['id'].':%']);$check((int)$q->fetchColumn()===3,'one durable message notification per delivery');$q=$pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND title='Reschedule Requested' AND dedupe_key LIKE ?");$q->execute([$f['roles']['customer']['id'],'booking:'.$main['id'].':%']);$check((int)$q->fetchColumn()===2,'both distinct proposal notifications retained');
 $q=$pdo->prepare('SELECT to_status FROM booking_status_history WHERE booking_id=? ORDER BY id');$q->execute([$main['id']]);$check($q->fetchAll(PDO::FETCH_COLUMN)===['pending','reschedule_requested','pending','reschedule_requested','accepted'],'status history matches exact integrated workflow');
 $q=$pdo->prepare("SELECT is_read FROM notifications WHERE user_id=? AND title='Synthetic snapshot event'");$q->execute([$f['roles']['customer']['id']]);$check((int)$q->fetchColumn()===0,'later snapshot event remained unread after failed acknowledgement');
 $q=$pdo->prepare('SELECT COUNT(*) FROM admin_audit_log WHERE admin_id=?');$q->execute([$f['roles']['admin']['id']]);$check((int)$q->fetchColumn()===3,'three approval audits persisted');
 echo "All $checks read-only Phase 4 browser/database checks passed.\n";exit;
}
$tag=bin2hex(random_bytes(5));$f=['tag'=>$tag,'roles'=>[],'date'=>date('Y-m-d',strtotime('+7 days')),'proposal_date'=>date('Y-m-d',strtotime('+8 days')),'category'=>1];
foreach(['worker','customer','admin','stranger']as$key){$role=$key==='stranger'?'customer':$key;$r=['name'=>'Synthetic '.ucfirst($key),'email'=>"phase4-$tag-$key@example.test",'password'=>bin2hex(random_bytes(12)).'A!','role'=>$role];if($key!=='worker'){$pdo->prepare('INSERT INTO users(name,email,password,role,email_verified_at) VALUES (?,?,?,?,NOW())')->execute([$r['name'],$r['email'],password_hash($r['password'],PASSWORD_DEFAULT),$role]);$r['id']=(int)$pdo->lastInsertId();}$f['roles'][$key]=$r;}
file_put_contents($dir.'/fixture.json',json_encode($f),LOCK_EX);
file_put_contents($dir.'/synthetic.png',base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII='));
file_put_contents($dir.'/invalid.txt','Synthetic invalid upload.');
file_put_contents($dir.'/synthetic.pdf',"%PDF-1.4\n% Synthetic training fixture\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n");
echo "Fresh synthetic Phase 4 fixtures prepared privately.\n";
