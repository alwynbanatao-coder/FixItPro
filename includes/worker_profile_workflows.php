<?php
require_once __DIR__ . '/profile_uploads.php';
require_once __DIR__ . '/numeric_validation.php';
require_once __DIR__ . '/classes/BookingPricing.php';
require_once __DIR__ . '/audit.php';

function profileText(array $input, string $key, int $limit, bool $required = false): string {
    $value = $input[$key] ?? '';
    if (!is_string($value)) throw new DomainException('Invalid ' . str_replace('_', ' ', $key) . '.');
    $value = trim($value);
    if (($required && $value === '') || mb_strlen($value) > $limit) throw new DomainException('Check the ' . str_replace('_', ' ', $key) . ' field.');
    return $value;
}

/** All related writes use user -> profile -> submission ordering. */
function lockProfileOwner(PDO $pdo, int $userId): array {
    $q=$pdo->prepare("SELECT * FROM users WHERE id=? AND role='worker' AND is_active=1 FOR UPDATE"); $q->execute([$userId]); $user=$q->fetch();
    if (!$user) throw new DomainException('An active worker account is required.');
    $q=$pdo->prepare('SELECT * FROM worker_profiles WHERE user_id=? FOR UPDATE'); $q->execute([$userId]); $profile=$q->fetch();
    if (!$profile) throw new DomainException('Your worker profile is unavailable. Please contact support.');
    return [$user,$profile];
}

function workerProfileRevision(PDO $pdo, array $user, array $profile): string {
    $q=$pdo->prepare('SELECT category_id FROM worker_services WHERE worker_id=? ORDER BY category_id'); $q->execute([$profile['id']]);
    $services=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    $q=$pdo->prepare("SELECT id,status FROM portfolio_images WHERE worker_id=? ORDER BY id"); $q->execute([$profile['id']]);
    $fields=[];
    foreach (['id','name','phone','address','password','is_verified'] as $key) $fields['user_'.$key]=$user[$key]??null;
    foreach (['id','bio','hourly_rate','minimum_billable_hours','service_radius_km','experience_years','certifications','service_lat','service_lng','accepts_advance_booking'] as $key) $fields[$key]=$profile[$key]??null;
    return hash('sha256',json_encode([$fields,$services,$q->fetchAll()],JSON_THROW_ON_ERROR));
}

function profilePortfolioFiles(array $uploads): array {
    $files=$uploads['portfolio_images']??null;
    if ($files===null) return [];
    if (!is_array($files) || !is_array($files['error']??null)) throw new DomainException('Invalid portfolio upload.');
    $result=[];
    foreach ($files['error'] as $i=>$error) {
        if ($error===UPLOAD_ERR_NO_FILE) continue;
        $one=[]; foreach (['name','tmp_name','error','size','type'] as $key) $one[$key]=$files[$key][$i]??null;
        inspectSecureUpload($one,['image/jpeg','image/png','image/webp']); $result[]=$one;
    }
    return $result;
}

/** Exact content+metadata retries preserve pending/approved submissions and history. */
function matchingProfileUpload(PDO $pdo, string $table, int $workerId, string $hash, array $metadata=[]): ?int {
    if (!in_array($table,['portfolio_images','worker_verifications','worker_certifications'],true)) throw new LogicException('Invalid submission table.');
    $q=$pdo->prepare("SELECT * FROM $table WHERE worker_id=? AND status IN ('pending','approved') ORDER BY id"); $q->execute([$workerId]);
    foreach ($q->fetchAll() as $row) {
        foreach ($metadata as $key=>$value) if ((string)($row[$key]??'')!==(string)($value??'')) continue 2;
        try {$path=profileUploadFile($row['file_path']);} catch (DomainException $e) {continue;}
        if (hash_equals($hash,hash_file('sha256',$path))) return (int)$row['id'];
    }
    return null;
}

function saveWorkerProfile(PDO $pdo, int $userId, array $input, array $uploads=[]): array {
    $recovery=null; $pdo->beginTransaction();
    try {
        [$user,$profile]=lockProfileOwner($pdo,$userId);
        $revision=profileText($input,'profile_revision',64,true);
        if (!hash_equals(workerProfileRevision($pdo,$user,$profile),$revision)) throw new DomainException('Your profile changed in another request. Reload this page before saving again.');
        $name=profileText($input,'name',100,true);
        if (!preg_match('/^[A-Za-zÀ-ÖØ-öø-ÿ\'’.-]+(?:\s+[A-Za-zÀ-ÖØ-öø-ÿ\'’.-]+)+$/u',$name)) throw new DomainException('Please enter your full name (first and last name).');
        $phone=profileText($input,'phone',20); $address=profileText($input,'address',65535);
        $bio=profileText($input,'bio',65535); $certifications=profileText($input,'certifications',65535);
        // TEXT limits are bytes, not characters.
        foreach ([$address,$bio,$certifications] as $text) if(strlen($text)>65535) throw new DomainException('Profile text is too long.');
        $numeric=validateWorkerNumericFields($input);
        $minimum=BookingPricing::minimumDuration($input['minimum_billable_hours']??$profile['minimum_billable_hours']);
        $lat=profileText($input,'service_lat',30); $lng=profileText($input,'service_lng',30);
        if (($lat==='')!==($lng==='')) throw new DomainException('Enter both saved service-location coordinates, or leave both blank.');
        foreach ([$lat,$lng] as $coordinate) if ($coordinate!=='' && !preg_match('/^-?\d+(?:\.\d+)?$/D',$coordinate)) throw new DomainException('Invalid saved service-location coordinates.');
        $lat=$lat===''?null:(float)$lat; $lng=$lng===''?null:(float)$lng;
        if ($lat!==null && (!is_finite($lat)||!is_finite($lng)||$lat < -90||$lat > 90||$lng < -180||$lng > 180||!isWithinBacolodBoundary($lat,$lng))) throw new DomainException('Your saved service location must be within Bacolod City.');
        $selected=$input['services']??[];
        if (!is_array($selected)) throw new DomainException('Invalid service selection.');
        $selected=array_values(array_unique(array_map(fn($id)=>validatedInteger($id,'Service',1,PHP_INT_MAX),$selected)));
        $primary=profileText($input,'primary_skill',20);
        if ($primary!=='') { $primary=validatedInteger($primary,'Primary skill',1,PHP_INT_MAX); if(!in_array($primary,$selected,true))$selected[]=$primary; }
        $categories=$pdo->query('SELECT * FROM categories WHERE is_active=1 ORDER BY id FOR UPDATE')->fetchAll();
        $allowed=array_map('intval',array_column($categories,'id'));
        if (array_diff($selected,$allowed)) throw new DomainException('One of the selected services is unavailable. Please reload and select an active service.');
        $rate=$numeric['hourly_rate'];
        if (!(int)$user['is_verified']) {
            $limits=array_values(array_filter($categories,fn($c)=>in_array((int)$c['id'],$selected,true)&&((float)$c['suggested_min_rate']>0||(float)$c['suggested_max_rate']>0)));
            if ($limits && max(array_column($limits,'suggested_max_rate'))>0) $rate=max(min(array_column($limits,'suggested_min_rate')),min($rate,max(array_column($limits,'suggested_max_rate'))));
            $rate=min($rate,NONVERIFIED_MAX_HOURLY_RATE);
        }
        $current=profileText($input,'current_password',4096); $password=profileText($input,'new_password',4096); $confirm=profileText($input,'confirm_password',4096);
        // Password bytes are significant; do not trim them.
        $current=$input['current_password']??''; $password=$input['new_password']??''; $confirm=$input['confirm_password']??'';
        if ($password!=='') {
            if ($password!==$confirm || strlen($password)<8) throw new DomainException('New passwords must match and contain at least 8 characters.');
            if (!password_verify($current,$user['password'])) throw new DomainException('Current password is incorrect.');
        }
        $portfolio=profilePortfolioFiles($uploads); // Validate the whole batch before any move/write.
        $pdo->prepare('UPDATE users SET name=?,phone=?,address=? WHERE id=?')->execute([$name,$phone,$address,$userId]);
        $pdo->prepare('UPDATE worker_profiles SET bio=?,hourly_rate=?,minimum_billable_hours=?,service_radius_km=?,experience_years=?,certifications=?,service_lat=?,service_lng=?,accepts_advance_booking=? WHERE id=?')->execute([$bio,$rate,$minimum,$numeric['service_radius_km'],$numeric['experience_years'],$certifications,$lat,$lng,isset($input['accepts_advance_booking'])?1:0,$profile['id']]);
        if ($password!=='') {
            $user['password']=password_hash($password,PASSWORD_DEFAULT);
            $pdo->prepare('UPDATE users SET password=? WHERE id=?')->execute([$user['password'],$userId]);
            $pdo->prepare('UPDATE trusted_devices SET expires_at=LEAST(expires_at,NOW()) WHERE user_id=?')->execute([$userId]);
        }
        // Only current membership links are removed; documents/history are never deleted.
        $q=$pdo->prepare('SELECT category_id FROM worker_services WHERE worker_id=?'); $q->execute([$profile['id']]); $existing=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        foreach (array_diff($existing,$selected) as $id) $pdo->prepare('DELETE FROM worker_services WHERE worker_id=? AND category_id=?')->execute([$profile['id'],$id]);
        foreach (array_diff($selected,$existing) as $id) $pdo->prepare('INSERT INTO worker_services(worker_id,category_id) VALUES (?,?)')->execute([$profile['id'],$id]);
        foreach ($portfolio as $file) {
            $hash=hash_file('sha256',$file['tmp_name']);
            if (matchingProfileUpload($pdo,'portfolio_images',(int)$profile['id'],$hash)!==null) continue;
            $recovery=$recovery??new ProfileUploadRecovery('portfolio',$userId);
            $path=$recovery->save($file,'portfolio',['image/jpeg','image/png','image/webp']); profileUploadFile($path,'portfolio');
            $pdo->prepare("INSERT INTO portfolio_images(worker_id,file_path,status) VALUES (?,?,'pending')")->execute([$profile['id'],$path]);
        }
        $pdo->commit(); if($recovery)$recovery->finish('committed');
        return ['password_changed'=>$password!=='','credential_stamp'=>hash('sha256',$user['password'])];
    } catch(Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();if($recovery)$recovery->finish('rolled_back_retained');throw $e;}
}

function submitWorkerDocument(PDO $pdo, int $userId, string $type, array $input, array $file): int {
    if (!in_array($type,['verification','certification'],true)) throw new DomainException('Invalid upload request.');
    $recovery=null; $pdo->beginTransaction();
    try {
        [$user,$profile]=lockProfileOwner($pdo,$userId); $metadata=[];
        if ($type==='verification') $metadata['document_type']=profileText($input,'document_type',50,true);
        else {
            $metadata=['cert_name'=>profileText($input,'cert_name',150,true),'issuing_body'=>profileText($input,'issuing_body',150)?:null];
            $category=profileText($input,'category_id',20); $category=$category===''?null:validatedInteger($category,'Related skill',1,PHP_INT_MAX);
            if ($category!==null) {$q=$pdo->prepare('SELECT id FROM categories WHERE id=? AND is_active=1 FOR UPDATE');$q->execute([$category]);if(!$q->fetchColumn())throw new DomainException('Select an active related skill.');}
            $metadata['category_id']=$category;
        }
        $checked=inspectSecureUpload($file,['image/jpeg','image/png','application/pdf']);
        $table=$type==='verification'?'worker_verifications':'worker_certifications';
        $existing=matchingProfileUpload($pdo,$table,(int)$profile['id'],$checked['hash'],$metadata);
        if($existing!==null){$pdo->commit();return $existing;}
        $recovery=new ProfileUploadRecovery($type,$userId); $directory=$type==='verification'?'verifications':'certifications';
        $path=$recovery->save($file,$directory,['image/jpeg','image/png','application/pdf']);profileUploadFile($path,$directory);
        if($type==='verification')$pdo->prepare("INSERT INTO worker_verifications(worker_id,document_type,file_path,status) VALUES (?,?,?,'pending')")->execute([$profile['id'],$metadata['document_type'],$path]);
        else $pdo->prepare("INSERT INTO worker_certifications(worker_id,category_id,cert_name,issuing_body,file_path,status) VALUES (?,?,?,?,?,'pending')")->execute([$profile['id'],$metadata['category_id'],$metadata['cert_name'],$metadata['issuing_body'],$path]);
        $id=(int)$pdo->lastInsertId();$pdo->commit();$recovery->finish('committed');return $id;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();if($recovery)$recovery->finish('rolled_back_retained');throw $e;}
}

function archiveWorkerPortfolio(PDO $pdo,int $userId,int $id): void {
    $pdo->beginTransaction();
    try {[$user,$profile]=lockProfileOwner($pdo,$userId);
        $q=$pdo->prepare('SELECT status FROM portfolio_images WHERE id=? AND worker_id=? FOR UPDATE');$q->execute([$id,$profile['id']]);
        if(!$q->fetchColumn())throw new DomainException('This portfolio image is unavailable.');
        $pdo->prepare("UPDATE portfolio_images SET status='archived' WHERE id=? AND worker_id=?")->execute([$id,$profile['id']]);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function moderateWorkerSubmission(PDO $pdo,int $adminId,string $type,int $id,string $action,string $notes): void {
    $tables=['verification'=>'worker_verifications','certification'=>'worker_certifications','portfolio'=>'portfolio_images'];
    if(!isset($tables[$type])||!in_array($action,['approve','reject'],true)||$id<1||($action==='reject'&&trim($notes)==='')||strlen($notes)>65535)throw new DomainException('Invalid moderation request. Rejection notes are required.');
    $table=$tables[$type];
    $q=$pdo->prepare("SELECT wp.user_id FROM $table x JOIN worker_profiles wp ON wp.id=x.worker_id WHERE x.id=?");$q->execute([$id]);$owner=(int)$q->fetchColumn();
    if(!$owner)throw new DomainException('This submission is unavailable.');
    $pdo->beginTransaction();
    try {
        // Recheck the active reviewer without changing audit authorization conventions.
        $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND is_active=1");$q->execute([$adminId]);
        if(!$q->fetchColumn()||!hasRole(ROLE_ADMIN)||(int)($_SESSION['user_id']??0)!==$adminId)throw new DomainException('Administrator access is required.');
        [$user,$profile]=lockProfileOwner($pdo,$owner);
        $q=$pdo->prepare("SELECT * FROM $table WHERE id=? AND worker_id=? FOR UPDATE");$q->execute([$id,$profile['id']]);$target=$q->fetch();
        if(!$target||$target['status']!=='pending')throw new DomainException('This submission is no longer pending and cannot be changed.');
        if($action==='approve')profileUploadFile($target['file_path'],$type==='verification'?'verifications':($type==='certification'?'certifications':'portfolio'));
        $status=$action==='approve'?'approved':'rejected';$notes=trim($notes);$verified=(int)$user['is_verified'];
        $update=$pdo->prepare("UPDATE $table SET status=?,admin_notes=?,reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status='pending'");$update->execute([$status,$notes!==''?$notes:null,$adminId,$id]);
        if($update->rowCount()!==1)throw new DomainException('This submission is no longer pending and cannot be changed.');
        if($type==='verification') {
            $q=$pdo->prepare("SELECT file_path FROM worker_verifications WHERE worker_id=? AND status='approved' ORDER BY reviewed_at DESC,id DESC LIMIT 1");$q->execute([$profile['id']]);$approvedPath=$q->fetchColumn();$verified=(int)($approvedPath!==false);
            $pdo->prepare('UPDATE users SET is_verified=? WHERE id=?')->execute([$verified,$owner]);
            if($approvedPath!==false)$pdo->prepare('UPDATE worker_profiles SET id_document=? WHERE id=?')->execute([$approvedPath,$profile['id']]);
        }
        recordAdminAudit($pdo,$adminId,$type.'.'.$status,$type==='portfolio'?'portfolio_image':$type,$id,$notes!==''?$notes:null,['status'=>$target['status'],'is_verified'=>(int)$user['is_verified'],'admin_notes'=>$target['admin_notes']],['status'=>$status,'is_verified'=>$verified,'admin_notes'=>$notes!==''?$notes:null]);
        $title=ucfirst($type).' '.($status==='approved'?'Approved':'Not Approved');
        $message=$status==='approved'?($type==='verification'?'Your identity document was approved. Your worker account is verified.':($type==='certification'?'Your certification was approved.':'Your portfolio image was approved and is now visible to customers.')):'Your '.$type.' submission was not approved. Reason: '.$notes;
        $pdo->prepare('INSERT INTO notifications(user_id,title,message,type) VALUES (?,?,?,?)')->execute([$owner,$title,$message,$type==='portfolio'?'portfolio':'info']);
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
