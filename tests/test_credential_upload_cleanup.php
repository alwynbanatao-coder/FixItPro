<?php
require __DIR__.'/test_guard.php';require __DIR__.'/../includes/db.php';
$p=getDB();if($p->query('SELECT DATABASE()')->fetchColumn()!=='skilledworker_backupdb_test'||(int)$p->query('SELECT @@port')->fetchColumn()!==3307)throw new RuntimeException('Isolation');
// Load the unchanged upload helpers from a private temporary tree, so their
// relative upload and recovery paths cannot touch application files.
$root=sys_get_temp_dir().'/fixitpro_credential_cleanup_'.bin2hex(random_bytes(8));
mkdir($root.'/includes',0700,true);mkdir($root.'/assets/uploads/certifications',0700,true);mkdir($root.'/storage/private/upload_recovery',0700,true);
foreach(['profile_uploads.php','upload_helper.php'] as $file)copy(__DIR__.'/../includes/'.$file,$root.'/includes/'.$file);
require $root.'/includes/profile_uploads.php';
$source=$root.'/synthetic.pdf';file_put_contents($source,"%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
$file=['tmp_name'=>$source,'name'=>'synthetic.pdf','error'=>UPLOAD_ERR_OK,'size'=>filesize($source)];
$count=0;$check=static function(bool $ok,string $label)use(&$count){if(!$ok)throw new RuntimeException($label);$count++;echo "PASS: $label\n";};
$recovery=new ProfileUploadRecovery('certification');$path=$recovery->save($file,'certifications',['application/pdf']);
$p->beginTransaction();try{$p->exec("INSERT INTO worker_certifications(worker_id,cert_name,file_path) VALUES (-1,'Synthetic failure','unused')");throw new RuntimeException('Expected FK failure');}catch(PDOException $e){$p->rollBack();$recovery->cleanupRolledBackCredentialFiles($p);}
$check(!file_exists($root.'/'.$path),'Database failure cleanup removes only the newly created credential file');
$recovery=new ProfileUploadRecovery('certification');$existing=$recovery->save($file,'certifications',['application/pdf']);
$p->beginTransaction();try{
    $p->prepare("INSERT INTO users(name,email,password,role) VALUES ('Synthetic cleanup',?,'disabled','worker')")->execute([bin2hex(random_bytes(8)).'@example.test']);$uid=(int)$p->lastInsertId();$p->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$uid]);$wid=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO worker_certifications(worker_id,cert_name,file_path) VALUES (?,'Referenced document',?)")->execute([$wid,$existing]);
    $recovery->cleanupRolledBackCredentialFiles($p);$check(is_file($root.'/'.$existing),'Referenced credential document is retained during cleanup');
    $recovery=new ProfileUploadRecovery('certification');$fresh=$recovery->save($file,'certifications',['application/pdf']);$recovery->cleanupRolledBackCredentialFiles($p);
    $check(!is_file($root.'/'.$fresh)&&is_file($root.'/'.$existing),'Cleanup cannot remove another request document');
}finally{$p->rollBack();}
echo "$count isolated filesystem checks passed. Temporary evidence retained at $root\n";
