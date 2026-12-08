<?php
// Focused administrator identity review test. Writes only synthetic *_test records.
if (PHP_SAPI!=='cli' || !in_array($argv[1]??'', ['--test','--render'],true)) exit(2);
session_save_path(sys_get_temp_dir());
define('DB_NAME','skilledworker_backupdb_test');
define('DB_HOST','127.0.0.1');
define('DB_PORT',3307);
require_once __DIR__.'/../includes/worker_profile_workflows.php';
require_once __DIR__.'/../includes/worker_identity_precheck.php';
$pdo=new PDO('mysql:host=127.0.0.1;port=3307;dbname=skilledworker_backupdb_test;charset=utf8mb4',DB_USER,DB_PASS,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$identity=$pdo->query('SELECT DATABASE() db,@@port port,@@datadir dir')->fetch(PDO::FETCH_ASSOC);
if ($identity['db']!=='skilledworker_backupdb_test' || (int)$identity['port']!==3307
    || strcasecmp(rtrim(str_replace('/','\\',$identity['dir']),'\\'),'C:\\xampp\\mysql\\data')!==0)
    throw new RuntimeException('Identity admin test database identity check failed.');
function identityAdminCheck(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label."\n";
}
if ($argv[1]==='--render') {
    $appDb=getDB();
    $actual=$appDb->query('SELECT DATABASE() db,@@port port,@@datadir dir')->fetch(PDO::FETCH_ASSOC);
    if ($actual['db']!==$identity['db'] || (int)$actual['port']!==3307
        || strcasecmp(rtrim(str_replace('/','\\',$actual['dir']),'\\'),'C:\\xampp\\mysql\\data')!==0)
        throw new RuntimeException('Rendered application database is not the isolated test schema.');
    $adminId=$pdo->query("SELECT id FROM users WHERE role='admin' AND email LIKE 'identity-admin-%@example.test' ORDER BY id DESC LIMIT 1")->fetchColumn();
    if (!$adminId) throw new RuntimeException('Synthetic administrator is unavailable.');
    $_SESSION['user_id']=(int)$adminId; $_SESSION['user_role']='admin';
    $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['SCRIPT_NAME']='/admin/verifications.php';
    $_SERVER['REQUEST_URI']='/Skilledworkers2-backup-20261122/admin/verifications.php';
    $mode=$argv[2]??'detail';
    if ($mode==='detail') {
        $email=$pdo->query("SELECT email FROM users WHERE email LIKE 'identity-review-approve-%@example.test' ORDER BY id DESC LIMIT 1")->fetchColumn();
        if (!$email) throw new RuntimeException('Synthetic approved submission is unavailable.');
        $_GET=['type'=>'verification','status'=>'all','q'=>$email];
    } elseif ($mode==='warning') {
        $email=$pdo->query("SELECT email FROM users WHERE email LIKE 'identity-review-warning-%@example.test' ORDER BY id DESC LIMIT 1")->fetchColumn();
        if (!$email) throw new RuntimeException('Synthetic warning submission is unavailable.');
        $_GET=['type'=>'verification','status'=>'pending','q'=>$email];
    } else $_GET=['type'=>'verification','status'=>'pending','check'=>$mode];
    ob_start();
    try { include __DIR__.'/../admin/verifications.php'; $html=ob_get_clean(); }
    catch (Throwable $error) { ob_end_clean(); throw $error; }
    identityAdminCheck(str_contains($html,'Pending applications') && str_contains($html,'Prechecks passed'),'real administrator page renders database-backed counts');
    identityAdminCheck(!str_contains($html,'assets/uploads/verifications/'),'private upload paths are absent from rendered HTML');
    if ($mode==='detail') {
        identityAdminCheck(str_contains($html,'View application details'), 'grouped application details render');
        identityAdminCheck(str_contains($html,'Protected ID front preview'), 'protected ID preview renders');
        identityAdminCheck(str_contains($html,'Administrator decision history'), 'administrator decision history renders');
        identityAdminCheck(str_contains($html,'verification approved'), 'child-evidence approval appears in grouped history');
    } elseif ($mode==='warning') {
        identityAdminCheck(str_contains($html,'recent scan limit reached') && str_contains($html,'pixel screening unavailable')
            && str_contains($html,'Authenticity: not checked'),'limited duplicate and unavailable quality checks remain visible');
    } else identityAdminCheck($checkFilter===$mode && str_contains($html,'Filter by automated precheck recommendation'),
        'precheck filter is applied to the rendered queue');
    exit;
}
$baseline=workerIdentityPendingReviewCounts($pdo);
identityAdminCheck(array_sum(array_intersect_key($baseline,array_flip([
    'prechecks_passed','needs_manual_review','resubmission_recommended','processing_failed','not_checked'])))===$baseline['pending'],
    'pending queue counts cover each application once');
$tag=bin2hex(random_bytes(6));
$pdo->prepare("INSERT INTO users(name,email,password,role,is_active,email_verified_at) VALUES (?,?,?,'admin',1,NOW())")
    ->execute(['Synthetic Review Admin','identity-admin-'.$tag.'@example.test',password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
$adminId=(int)$pdo->lastInsertId();
$cases=[];
foreach (['resubmit','reject','approve'] as $case) {
    $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,'worker',1,0,NOW())")
        ->execute(['Synthetic Review '.$case,'identity-review-'.$case.'-'.$tag.'@example.test',password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
    $userId=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$userId]);
    $workerId=(int)$pdo->lastInsertId();
    $group=bin2hex(random_bytes(16)); $firstId=0;
    foreach (['front'=>'phase2synthetic_clear.png','back'=>'phase2synthetic_blank.png','selfie'=>'phase2synthetic_blank.png'] as $kind=>$filename) {
        $path='assets/uploads/verifications/'.$filename;
        if (!is_file(__DIR__.'/../'.$path)) throw new RuntimeException('Synthetic identity evidence is unavailable.');
        $pdo->prepare("INSERT INTO worker_verifications(worker_id,document_type,file_path,submission_group,evidence_kind,capture_method,status) VALUES (?,'Philippine National ID',?,?,?,'manual_upload','pending')")
            ->execute([$workerId,$path,$group,$kind]);
        if (!$firstId) $firstId=(int)$pdo->lastInsertId();
    }
    $cases[$case]=['user'=>$userId,'worker'=>$workerId,'id'=>$firstId];
}
$counts=workerIdentityPendingReviewCounts($pdo);
identityAdminCheck($counts['pending']===$baseline['pending']+3 && $counts['not_checked']===$baseline['not_checked']+3,
    'new grouped submissions counted once as not checked');
$_SESSION['user_id']=$cases['resubmit']['user']; $_SESSION['user_role']='worker';
try { moderateWorkerSubmission($pdo,$adminId,'verification',$cases['resubmit']['id'],'approve',''); throw new RuntimeException('Unauthorized approval succeeded.'); }
catch (DomainException $expected) { identityAdminCheck(true,'worker session cannot approve identity'); }
try { moderateWorkerSubmission($pdo,$adminId,'verification',$cases['resubmit']['id'],'resubmit','Synthetic correction'); throw new RuntimeException('Unauthorized resubmission succeeded.'); }
catch (DomainException $expected) { identityAdminCheck(true,'worker session cannot request resubmission'); }
$_SESSION['user_id']=$adminId; $_SESSION['user_role']='admin';
try { moderateWorkerSubmission($pdo,$adminId,'verification',$cases['resubmit']['id'],'resubmit',''); throw new RuntimeException('Empty reason accepted.'); }
catch (DomainException $expected) { identityAdminCheck(true,'resubmission requires a reason'); }
moderateWorkerSubmission($pdo,$adminId,'verification',$cases['resubmit']['id'],'resubmit','Synthetic image was unreadable.');
$q=$pdo->prepare('SELECT status,reviewed_by,reviewed_at FROM worker_verifications WHERE worker_id=? ORDER BY id');
$q->execute([$cases['resubmit']['worker']]); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
identityAdminCheck(count($rows)===3 && count(array_filter($rows,static fn($r)=>$r['status']==='rejected' && $r['reviewed_by']===$adminId && $r['reviewed_at']!==null))===3,
    'resubmission request closes complete group with reviewer and timestamp');
$q=$pdo->prepare('SELECT is_verified FROM users WHERE id=?');$q->execute([$cases['resubmit']['user']]);
identityAdminCheck((int)$q->fetchColumn()===0,'resubmission does not verify worker');
$q=$pdo->prepare("SELECT COUNT(*) FROM admin_audit_log WHERE target_type='verification' AND target_id=? AND action='verification.resubmission_requested'");
$q->execute([$cases['resubmit']['id']]);identityAdminCheck((int)$q->fetchColumn()===1,'distinct resubmission decision audited');
$q=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=?');$q->execute([$cases['resubmit']['user']]);
identityAdminCheck((int)$q->fetchColumn()===1,'one resubmission notification recorded');
try { moderateWorkerSubmission($pdo,$adminId,'verification',$cases['resubmit']['id'],'resubmit','Retry'); throw new RuntimeException('Duplicate decision succeeded.'); }
catch (DomainException $expected) { identityAdminCheck(true,'duplicate resubmission decision rejected'); }
moderateWorkerSubmission($pdo,$adminId,'verification',$cases['reject']['id'],'reject','Synthetic evidence is incomplete.');
$q=$pdo->prepare("SELECT COUNT(*) FROM worker_verifications WHERE worker_id=? AND status='rejected'");
$q->execute([$cases['reject']['worker']]);
identityAdminCheck((int)$q->fetchColumn()===3,'rejection covers complete evidence group');
$q=$pdo->prepare('SELECT is_verified FROM users WHERE id=?');$q->execute([$cases['reject']['user']]);
identityAdminCheck((int)$q->fetchColumn()===0,'rejection cannot verify worker');
$q=$pdo->prepare("SELECT COUNT(*) FROM admin_audit_log WHERE target_type='verification' AND target_id=? AND action='verification.rejected'");
$q->execute([$cases['reject']['id']]);
identityAdminCheck((int)$q->fetchColumn()===1,'rejection reason and decision audited');
$child=$pdo->prepare("SELECT id FROM worker_verifications WHERE worker_id=? AND evidence_kind='back'");
$child->execute([$cases['approve']['worker']]); $approveChildId=(int)$child->fetchColumn();
moderateWorkerSubmission($pdo,$adminId,'verification',$approveChildId,'approve','');
$q=$pdo->prepare('SELECT is_verified FROM users WHERE id=?');$q->execute([$cases['approve']['user']]);
identityAdminCheck((int)$q->fetchColumn()===1,'only administrator approval grants Verified status');
$q=$pdo->prepare("SELECT COUNT(*) FROM worker_verifications WHERE worker_id=? AND status='approved'");$q->execute([$cases['approve']['worker']]);
identityAdminCheck((int)$q->fetchColumn()===3,'approval covers complete evidence group');
try { moderateWorkerSubmission($pdo,$adminId,'verification',$cases['approve']['id'],'reject','Retry'); throw new RuntimeException('Conflicting decision succeeded.'); }
catch (DomainException $expected) { identityAdminCheck(true,'conflicting later decision rejected'); }
$counts=workerIdentityPendingReviewCounts($pdo);
identityAdminCheck($counts['pending']===$baseline['pending'],'reviewed submissions leave the pending queue');
$pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,'worker',1,0,NOW())")
    ->execute(['Synthetic Warning Worker','identity-review-warning-'.$tag.'@example.test',password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
$warningUser=(int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$warningUser]);
$warningWorker=(int)$pdo->lastInsertId(); $warningGroup=bin2hex(random_bytes(16));
foreach (['front'=>'phase2synthetic_clear.png','back'=>'phase2synthetic_blank.png','selfie'=>'phase2synthetic_blank.png'] as $kind=>$filename) {
    $pdo->prepare("INSERT INTO worker_verifications(worker_id,document_type,file_path,submission_group,evidence_kind,capture_method,status) VALUES (?,'Philippine National ID',?,?,?,'manual_upload','pending')")
        ->execute([$warningWorker,'assets/uploads/verifications/'.$filename,$warningGroup,$kind]);
}
recordWorkerIdentityPrecheck($pdo,$warningWorker,$warningGroup,'processing');
recordWorkerIdentityPrecheck($pdo,$warningWorker,$warningGroup,'ready_for_review',[
    'image_quality_results'=>['status'=>'not_checked'],
    'ocr_results'=>['images'=>['front'=>['status'=>'ok','text'=>'NAME: SYNTHETIC WARNING']]],
    'recommendation'=>'review',
]);
$saved=saveWorkerIdentityAutomatedChecks($pdo,$warningWorker,$warningGroup,[
    'version'=>1,'recommendation'=>'needs_manual_review',
    'name'=>['status'=>'unable_to_determine','reason'=>'no_reliable_name_text'],
    'duplicate'=>['possible_duplicate'=>false,'signals'=>['recent_scan_limit_reached'],'scan_complete'=>false],
    'image_quality'=>['front'=>['status'=>'unavailable','reasons'=>['pixel_screening_unavailable']]],
    'reasons'=>['recent_scan_limit_reached','image_quality_warning'],
]);
identityAdminCheck($saved,'synthetic unavailable-screening warning persisted for display');
