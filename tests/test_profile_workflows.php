<?php
ob_start();
require_once __DIR__.'/test_guard.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/worker_profile_workflows.php';
if(!in_array(DB_NAME,['fixitpro_profile42_test','fixitpro_phase4_integration_test','fixitpro_discovery52_test','fixitpro_eligibility53_test','fixitpro_scoring54_test','fixitpro_explanation55_test','fixitpro_phase5_final_run_test'],true)||getDB()->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME)throw new RuntimeException('Exact profile test database required.');
$pdo=getDB();$dir=getenv('AUTH42_PRIVATE_DIR');if(!$dir||!is_dir($dir))throw new RuntimeException('Private synthetic fixture directory required.');
function profile42File(string $path,?int $error=null):array{return ['name'=>basename($path),'tmp_name'=>$path,'size'=>is_file($path)?filesize($path):0,'error'=>$error??UPLOAD_ERR_OK,'type'=>''];}
function profile42State(PDO $pdo,int $id):array{$q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$id]);$user=$q->fetch();$q=$pdo->prepare('SELECT * FROM worker_profiles WHERE user_id=?');$q->execute([$id]);$p=$q->fetch();return [$user,$p];}
function profile42Input(PDO $pdo,int $id):array{[$u,$p]=profile42State($pdo,$id);return ['name'=>$u['name'],'phone'=>'','address'=>'Bacolod City','bio'=>'Synthetic profile','certifications'=>'','hourly_rate'=>'100','experience_years'=>'3','service_radius_km'=>'10','minimum_billable_hours'=>'1.5','primary_skill'=>'1','services'=>['1'],'service_lat'=>'','service_lng'=>'','accepts_advance_booking'=>'1','profile_revision'=>workerProfileRevision($pdo,$u,$p)];}
function profile42User(PDO $pdo,string $role,string $tag,string $key):array{$pdo->prepare('INSERT INTO users(name,email,password,role,email_verified_at) VALUES (?,?,?,?,NOW())')->execute(['Synthetic Profile Tester',"profile42-$tag-$key@example.test",password_hash('Synthetic Profile Test!',PASSWORD_DEFAULT),$role]);$id=(int)$pdo->lastInsertId();$profile=0;if($role==='worker'){$pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$id]);$profile=(int)$pdo->lastInsertId();}return [$id,$profile];}
if(($argv[1]??'')==='race') {
    $in=json_decode(stream_get_contents(STDIN),true);
    if($in['kind']==='moderate'){$_SESSION['user_id']=$in['admin'];$_SESSION['user_role']='admin';}
    try {
        if($in['kind']==='save')saveWorkerProfile($pdo,$in['worker'],$in['input']);
        elseif($in['kind']==='upload')submitWorkerDocument($pdo,$in['worker'],'verification',['document_type'=>'Concurrent Synthetic'],profile42File($in['file']));
        else moderateWorkerSubmission($pdo,$in['admin'],'verification',$in['id'],'approve','Synthetic review');
        echo 'saved';
    }catch(DomainException $e){echo 'rejected';}exit;
}
$checks=0;
$check=function(bool $ok,string $label)use(&$checks){if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;echo 'PASS: '.$label."\n";};
$reject=function(callable $fn):bool{try{$fn();return false;}catch(Throwable $e){return true;}};
$count=function(string $table,int $profile)use($pdo):int{$q=$pdo->prepare("SELECT COUNT(*) FROM $table WHERE worker_id=?");$q->execute([$profile]);return (int)$q->fetchColumn();};
$tag=bin2hex(random_bytes(5));[$worker,$profile]=profile42User($pdo,'worker',$tag,'worker');[$peer,$peerProfile]=profile42User($pdo,'worker',$tag,'peer');[$customer]=profile42User($pdo,'customer',$tag,'customer');[$admin]=profile42User($pdo,'admin',$tag,'admin');
$file=profile42File($dir.'/synthetic.png');
$input=profile42Input($pdo,$worker);saveWorkerProfile($pdo,$worker,$input);[$u,$p]=profile42State($pdo,$worker);
$check($u['address']==='Bacolod City'&&(float)$p['minimum_billable_hours']===1.5,'user/profile fields commit together with selected minimum billing');
$check($count('worker_services',$profile)===1,'service selection commits once');
$check((int)$p['is_available']===0&&(int)$p['accepts_advance_booking']===1,'advance preference preserves online availability');
$input=profile42Input($pdo,$worker);$input['name']='Changed Synthetic Name';$input['new_password']='Changed Synthetic Test!';$input['confirm_password']=$input['new_password'];$input['current_password']='incorrect';
$before=profile42State($pdo,$worker);$check($reject(fn()=>saveWorkerProfile($pdo,$worker,$input)),'incorrect current password rejects whole save');
$check(profile42State($pdo,$worker)===$before&&$count('worker_services',$profile)===1,'password failure leaves user/profile/services unchanged');
foreach(['name'=>[], 'phone'=>str_repeat('x',21), 'services'=>['999999'], 'services-array'=>'bad', 'service_lat'=>'10.6evil', 'hourly_rate'=>'-1', 'experience_years'=>'1.2','minimum_billable_hours'=>'0.5']as$key=>$bad){$in=profile42Input($pdo,$worker);$field=$key==='services-array'?'services':$key;$in[$field]=$bad;$check($reject(fn()=>saveWorkerProfile($pdo,$worker,$in)),'invalid '.$key.' rejected');$check(profile42State($pdo,$worker)===$before,'invalid '.$key.' has no partial save');}
$batch=['portfolio_images'=>['name'=>[$file['name'],'invalid.txt'],'tmp_name'=>[$file['tmp_name'],$dir.'/invalid.txt'],'size'=>[$file['size'],10],'error'=>[0,UPLOAD_ERR_PARTIAL],'type'=>['','']]];
$in=profile42Input($pdo,$worker);$in['bio']='Must not save';$check($reject(fn()=>saveWorkerProfile($pdo,$worker,$in,$batch)),'partial second upload rejects the whole batch');
$check(profile42State($pdo,$worker)===$before&&$count('portfolio_images',$profile)===0,'batch validation failure leaves no profile changes or references');
class Profile42FaultPDO extends PDO {public string $fail='';public int $failOn=1;public int $matches=0; public function prepare(string $query,array $options=[]):PDOStatement|false{if($this->fail!==''&&str_contains($query,$this->fail)&&++$this->matches >= $this->failOn)throw new PDOException('Synthetic dependent write failure');return parent::prepare($query,$options);}}
$fault=new Profile42FaultPDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$check($fault->query('SELECT DATABASE()')->fetchColumn()===DB_NAME,'failure injection connection uses exact test database');
$fault->fail='UPDATE worker_profiles';$in=profile42Input($pdo,$worker);$in['name']='Failed Synthetic Update';$check($reject(fn()=>saveWorkerProfile($fault,$worker,$in)),'dependent profile write fails safely');$check(profile42State($pdo,$worker)===$before&&!$fault->inTransaction(),'dependent failure rolls user changes back');
$fault->fail='INSERT INTO worker_services';$in=profile42Input($pdo,$worker);$in['services']=['2'];$in['primary_skill']='2';$check($reject(fn()=>saveWorkerProfile($fault,$worker,$in)),'service write failure rejects whole transaction');$check($count('worker_services',$profile)===1&&profile42State($pdo,$worker)===$before,'service failure restores previous membership and profile');
$fault->fail='INSERT INTO portfolio_images';$batch['portfolio_images']=['name'=>[$file['name']],'tmp_name'=>[$file['tmp_name']],'size'=>[$file['size']],'error'=>[0],'type'=>['']];
$journals=glob(__DIR__.'/../storage/private/upload_recovery/*.jsonl')?:[];$in=profile42Input($pdo,$worker);$in['bio']='Failed file-linked save';
$check($reject(fn()=>saveWorkerProfile($fault,$worker,$in,$batch)),'portfolio insert failure rolls back');$check(profile42State($pdo,$worker)===$before&&$count('portfolio_images',$profile)===0,'file-linked failure creates no broken database reference');
$new=array_values(array_diff(glob(__DIR__.'/../storage/private/upload_recovery/*.jsonl')?:[],$journals));$events=$new?array_map(fn($line)=>json_decode($line,true),file($new[0],FILE_IGNORE_NEW_LINES)):[];
$retained=null;foreach($events as$event)if(($event['event']??'')==='prepared')$retained=$event['file_path'];
$check($retained!==null&&is_file(profileUploadFile($retained))&&end($events)['event']==='rolled_back_retained','failed upload remains protected and durably inventoried for manual review');
$fault->fail='INSERT INTO worker_certifications';$check($reject(fn()=>submitWorkerDocument($fault,$worker,'certification',['cert_name'=>'Synthetic failure','category_id'=>'1'],$file)),'certification insert failure rolls back');$check($count('worker_certifications',$profile)===0,'failed certification leaves no row');
$fault->fail='';$id=submitWorkerDocument($pdo,$worker,'verification',['document_type'=>'Synthetic ID'],$file);$same=submitWorkerDocument($pdo,$worker,'verification',['document_type'=>'Synthetic ID'],$file);
$check($id===$same&&$count('worker_verifications',$profile)===1,'duplicate verification upload reuses pending submission');
$cert=submitWorkerDocument($pdo,$worker,'certification',['cert_name'=>'Synthetic Certificate','issuing_body'=>'Synthetic Issuer','category_id'=>'1'],$file);
$check(submitWorkerDocument($pdo,$worker,'certification',['cert_name'=>'Synthetic Certificate','issuing_body'=>'Synthetic Issuer','category_id'=>'1'],$file)===$cert,'duplicate certification preserves record');
$check($reject(fn()=>submitWorkerDocument($pdo,$worker,'certification',['cert_name'=>'Bad category','category_id'=>'999999'],$file)),'nonexistent certification category rejected before move');
$check($reject(fn()=>submitWorkerDocument($pdo,$customer,'verification',['document_type'=>'Synthetic ID'],$file)),'customer cannot update a worker profile');
$check($reject(fn()=>saveWorkerProfile($pdo,$customer,profile42Input($pdo,$worker))),'customer cannot save another role profile');
saveWorkerProfile($pdo,$worker,profile42Input($pdo,$worker),$batch);$check($count('portfolio_images',$profile)===1,'valid portfolio commits as pending');
saveWorkerProfile($pdo,$worker,profile42Input($pdo,$worker),$batch);$check($count('portfolio_images',$profile)===1,'repeated portfolio bytes do not duplicate pending row');
$portfolio=(int)$pdo->query('SELECT id FROM portfolio_images WHERE worker_id='.(int)$profile)->fetchColumn();
$check($reject(fn()=>archiveWorkerPortfolio($pdo,$peer,$portfolio)),'forged portfolio ownership is rejected');
$_SESSION['user_id']=$admin;$_SESSION['user_role']='admin';
$fault->fail='INSERT INTO notifications';$check($reject(fn()=>moderateWorkerSubmission($fault,$admin,'verification',$id,'approve','Synthetic approval')),'notification failure rejects moderation');
$q=$pdo->prepare('SELECT status FROM worker_verifications WHERE id=?');$q->execute([$id]);[$u]=profile42State($pdo,$worker);
$check($q->fetchColumn()==='pending'&&(int)$u['is_verified']===0,'review and account approval roll back with notification');
$q=$pdo->prepare("SELECT COUNT(*) FROM admin_audit_log WHERE target_type='verification' AND target_id=?");$q->execute([$id]);$check((int)$q->fetchColumn()===0,'failed moderation audit rolls back');
$fault->fail='INSERT INTO admin_audit_log';$check($reject(fn()=>moderateWorkerSubmission($fault,$admin,'verification',$id,'approve','Synthetic approval')),'audit failure rolls back review');
moderateWorkerSubmission($pdo,$admin,'verification',$id,'approve','Synthetic approval');$check((int)profile42State($pdo,$worker)[0]['is_verified']===1,'successful ID review verifies worker');
$q=$pdo->prepare('SELECT file_path FROM worker_verifications WHERE id=?');$q->execute([$id]);$check(profile42State($pdo,$worker)[1]['id_document']===$q->fetchColumn(),'profile identity pointer follows approved document atomically');
$check($reject(fn()=>moderateWorkerSubmission($pdo,$admin,'verification',$id,'approve','Again')),'duplicate review cannot approve twice');
$second=submitWorkerDocument($pdo,$worker,'verification',['document_type'=>'Another Synthetic ID'],$file);moderateWorkerSubmission($pdo,$admin,'verification',$second,'reject','Synthetic rejection');
$check((int)profile42State($pdo,$worker)[0]['is_verified']===1,'rejecting a separate ID preserves existing approved identity');
moderateWorkerSubmission($pdo,$admin,'certification',$cert,'approve','Synthetic skill');
$q=$pdo->prepare('SELECT title,message FROM notifications WHERE user_id=? ORDER BY id DESC LIMIT 1');$q->execute([$worker]);$notice=$q->fetch();$check(str_contains($notice['title'],'Certification')&&!str_contains($notice['message'],'account has been verified'),'certification notification describes certification only');
moderateWorkerSubmission($pdo,$admin,'portfolio',$portfolio,'approve','Synthetic sample');archiveWorkerPortfolio($pdo,$worker,$portfolio);
$q=$pdo->prepare('SELECT status,file_path,reviewed_by FROM portfolio_images WHERE id=?');$q->execute([$portfolio]);$row=$q->fetch();$check($row['status']==='archived'&&(int)$row['reviewed_by']===$admin&&is_file(profileUploadFile($row['file_path'])),'archive preserves file and prior review metadata');
$missing='assets/uploads/verifications/'.bin2hex(random_bytes(16)).'.png';$pdo->prepare("INSERT INTO worker_verifications(worker_id,document_type,file_path) VALUES (?,'Synthetic missing file',?)")->execute([$profile,$missing]);$missingId=(int)$pdo->lastInsertId();
$check($reject(fn()=>moderateWorkerSubmission($pdo,$admin,'verification',$missingId,'approve','Synthetic missing file')),'approval rejects a missing backing file');
$data=['role'=>'worker','name'=>'Synthetic Missing Registration','email'=>"profile42-$tag-missing@example.test",'password'=>password_hash('Synthetic Test!',PASSWORD_DEFAULT),'phone'=>'','id_document_path'=>$missing];
$check($reject(fn()=>registerVerifiedAccount($pdo,$data)),'registration rechecks pending document before account creation');
$q=$pdo->prepare('SELECT COUNT(*) FROM users WHERE email=?');$q->execute([$data['email']]);$check((int)$q->fetchColumn()===0,'missing registration file leaves no account/profile');
$moved=null;$check($reject(function()use($file,&$moved){handleSecureUpload($file,'portfolio',['image/png'],function($path)use(&$moved){$moved=$path;throw new RuntimeException('Synthetic journal failure');});}),'journal persistence failure prevents move');
$check($moved!==null&&!is_file(__DIR__.'/../'.$moved),'failed recovery intent leaves no untracked destination file');
$pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$peer]);$check($reject(fn()=>submitWorkerDocument($pdo,$peer,'verification',['document_type'=>'Synthetic ID'],$file)),'suspended worker upload rejected');
$pdo->prepare('UPDATE users SET is_active=1 WHERE id=?')->execute([$peer]);
$race=function(array $payload)use($check):array{$jobs=[];for($i=0;$i<2;$i++){$out=tmpfile();$p=proc_open([PHP_BINARY,__FILE__,'race'],[0=>['pipe','r'],1=>$out,2=>$out],$pipes);fwrite($pipes[0],json_encode($payload));fclose($pipes[0]);$jobs[]=[$p,$out];}$result=[];foreach($jobs as[$p,$out]){$exit=proc_close($p);rewind($out);$text=trim(stream_get_contents($out));fclose($out);$check($exit===0,'concurrent operation exits successfully');$result[]=$text;}sort($result);return $result;};
$in=profile42Input($pdo,$peer);$in['bio']='Concurrent synthetic profile';$check($race(['kind'=>'save','worker'=>$peer,'input'=>$in])===['rejected','saved'],'concurrent stale edits cannot overwrite the winning profile');
$check($race(['kind'=>'upload','worker'=>$peer,'file'=>$file['tmp_name']])===['saved','saved'],'concurrent identical upload retries complete safely');
$check($count('worker_verifications',$peerProfile)===1,'concurrent uploads create one submission');
$pending=(int)$pdo->query('SELECT id FROM worker_verifications WHERE worker_id='.(int)$peerProfile)->fetchColumn();
$check($race(['kind'=>'moderate','admin'=>$admin,'id'=>$pending])===['rejected','saved'],'concurrent reviewers produce one review transition');
$q=$pdo->prepare("SELECT COUNT(*) FROM admin_audit_log WHERE target_type='verification' AND target_id=?");$q->execute([$pending]);$check((int)$q->fetchColumn()===1,'concurrent approval creates one audit entry');
$other=$dir.'/synthetic-'.$tag.'.png';file_put_contents($other,file_get_contents($file['tmp_name']).$tag);$secondFile=profile42File($other);
$batch['portfolio_images']=['name'=>[$file['name'],$secondFile['name']],'tmp_name'=>[$file['tmp_name'],$other],'size'=>[$file['size'],$secondFile['size']],'error'=>[0,0],'type'=>['','']];
$before=profile42State($pdo,$worker);$priorCount=$count('portfolio_images',$profile);$fault->fail='INSERT INTO portfolio_images';$fault->failOn=2;$fault->matches=0;$in=profile42Input($pdo,$worker);$in['bio']='Partial batch must roll back';
$check($reject(fn()=>saveWorkerProfile($fault,$worker,$in,$batch)),'second portfolio insert failure rejects entire batch');
$check($count('portfolio_images',$profile)===$priorCount&&profile42State($pdo,$worker)===$before,'first portfolio insert rolls back when second insert fails');
$in=profile42Input($pdo,$worker);$in['current_password']='Synthetic Profile Test!';$in['new_password']='Synthetic Updated Profile!';$in['confirm_password']=$in['new_password'];$result=saveWorkerProfile($pdo,$worker,$in);[$updated]=profile42State($pdo,$worker);
$check($result['password_changed']&&password_verify($in['new_password'],$updated['password']),'valid password/profile save commits together');
$check(hash_equals(hash('sha256',$updated['password']),$result['credential_stamp']),'initiating session can keep its updated credential stamp');
$partial=profile42File($file['tmp_name'],UPLOAD_ERR_PARTIAL);$check($reject(fn()=>submitWorkerDocument($pdo,$worker,'verification',['document_type'=>'Partial upload'],$partial)),'partial document upload cannot create a record');
$invalid=$file;$invalid['name']='executable.php';$check($reject(fn()=>submitWorkerDocument($pdo,$worker,'verification',['document_type'=>'Invalid extension'],$invalid)),'mismatched executable extension rejected');
$check($reject(fn()=>profileUploadFile('assets/uploads/verifications/../../includes/config.local.php')),'upload recovery paths cannot traverse to private configuration');
$check($reject(fn()=>submitWorkerDocument($pdo,$worker,'certification',['cert_name'=>str_repeat('x',151)],$file)),'overlong required certification data rejected');
echo "All $checks profile workflow checks passed on ".DB_NAME.". Synthetic fixtures/files retained.\n";
