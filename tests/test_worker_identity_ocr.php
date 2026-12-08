<?php
// Synthetic OCR integration test against the exact Phase 1 test schema only.
if (PHP_SAPI !== 'cli' || !in_array($argv[1] ?? '', ['seed','verify'], true)) exit(2);
require_once __DIR__.'/../includes/config.php';
$pdo=new PDO('mysql:host=127.0.0.1;port=3307;dbname=fixitpro_identity_phase1_test;charset=utf8mb4',DB_USER,DB_PASS,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
function ocrTestGuard(PDO $pdo): void {
    $id=$pdo->query('SELECT DATABASE() db,@@port port,@@datadir dir')->fetch(PDO::FETCH_ASSOC);
    if ($id['db']!=='fixitpro_identity_phase1_test' || (int)$id['port']!==3307
        || strcasecmp(rtrim(str_replace('/','\\',$id['dir']),'\\'),'C:\\xampp\\mysql\\data')!==0)
        throw new RuntimeException('Refusing OCR test database write.');
}
function ocrTestCheck(bool $result,string $label): void {
    if (!$result) throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label."\n";
}
ocrTestGuard($pdo);
if ($argv[1]==='seed') {
    $tag=bin2hex(random_bytes(5));
    foreach (['clear'=>['front'=>'phase2synthetic_clear.png','back'=>'phase2synthetic_blank.png','selfie'=>'phase2synthetic_blank.png'],
              'blank'=>['front'=>'phase2synthetic_blank.png','selfie'=>'phase2synthetic_clear.png'],
              'unsupported'=>['front'=>'phase2synthetic_unsupported.png','selfie'=>'phase2synthetic_clear.png']] as $case=>$files) {
        ocrTestGuard($pdo);
        $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,'worker',1,0,NOW())")
            ->execute(['Synthetic OCR '.$case,'identity-ocr-'.$case.'-'.$tag.'@example.test',password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
        $userId=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$userId]);
        $profileId=(int)$pdo->lastInsertId();
        $group=bin2hex(random_bytes(16));
        foreach ($files as $kind=>$filename) {
            $path='assets/uploads/verifications/'.$filename;
            if (!is_file(__DIR__.'/../'.$path)) throw new RuntimeException('Synthetic OCR fixture missing.');
            $pdo->prepare("INSERT INTO worker_verifications(worker_id,document_type,file_path,submission_group,evidence_kind,capture_method,status) VALUES (?,?,?,?,?,'manual_upload','pending')")
                ->execute([$profileId,$case==='clear'?'Philippine National ID':'Philippine Passport',$path,$group,$kind]);
        }
    }
    echo "Synthetic OCR groups seeded.\n";
    exit;
}
$q=$pdo->query("SELECT u.id,v.worker_id,v.submission_group,u.name,p.id AS precheck_id,p.status,p.ocr_results,p.name_comparison,p.possible_duplicate,p.authenticity_status
    FROM users u JOIN worker_profiles wp ON wp.user_id=u.id JOIN worker_verifications v ON v.worker_id=wp.id AND v.evidence_kind='front'
    JOIN worker_identity_prechecks p ON p.worker_id=v.worker_id AND p.submission_group=v.submission_group
    WHERE u.email LIKE 'identity-ocr-%@example.test' ORDER BY u.id DESC LIMIT 3");
$rows=$q->fetchAll(PDO::FETCH_ASSOC);
ocrTestCheck(count($rows)===3,'three synthetic OCR groups persisted');
$seen=[];
foreach ($rows as $row) {
    $case=substr($row['name'],strlen('Synthetic OCR '));
    $seen[$case]=true;
    $stored=json_decode($row['ocr_results'],true,512,JSON_THROW_ON_ERROR);
    $results=$stored['images'];
    ocrTestCheck(!isset($results['selfie']),'selfie never OCR processed: '.$case);
    ocrTestCheck($row['authenticity_status']==='not_checked'
        && (isset($stored['automated_checks']) || ($row['name_comparison']==='not_checked' && $row['possible_duplicate']===null)),
        'OCR does not claim other checks or authenticity: '.$case);
    $v=$pdo->prepare('SELECT is_verified FROM users WHERE id=?');$v->execute([$row['id']]);
    ocrTestCheck((int)$v->fetchColumn()===0,'OCR cannot verify worker: '.$case);
    $events=$pdo->prepare('SELECT old_status,new_status FROM worker_identity_precheck_events WHERE precheck_id=? ORDER BY id');
    $events->execute([$row['precheck_id']]);
    $transitions=$events->fetchAll(PDO::FETCH_ASSOC);
    $hasChecks=isset($stored['automated_checks']);
    $validHistory=count($transitions)===($hasChecks?3:2)
        && $transitions[0]['old_status']==='pending' && $transitions[0]['new_status']==='processing'
        && $transitions[1]['old_status']==='processing'
        && in_array($transitions[1]['new_status'],['ready_for_review','needs_resubmission'],true);
    if ($hasChecks) $validHistory=$validHistory
        && $transitions[2]['old_status']===$transitions[1]['new_status']
        && $transitions[2]['new_status']===$row['status'];
    else $validHistory=$validHistory && $transitions[1]['new_status']===$row['status'];
    ocrTestCheck($validHistory,'OCR and advisory state transitions remain single-run: '.$case);
    if ($case==='clear') ocrTestCheck($row['status']==='ready_for_review'
        && $results['front']['status']==='ok'
        && str_contains($results['front']['text'],'SYNTHETIC TEST ID'),'clear ID text stored for review');
    if ($case==='blank') {
        $checks=$stored['automated_checks'] ?? [];
        $expected=!empty($checks['duplicate']['possible_duplicate']) ? 'needs_manual_review' : 'resubmission_recommended';
        ocrTestCheck($results['front']['status']==='unreadable'
            && ($checks['recommendation'] ?? '')===$expected,
            'unreadable image routes to correction unless duplicate evidence requires review');
    }
    if ($case==='unsupported') ocrTestCheck(in_array($row['status'],['ready_for_review','needs_resubmission'],true)
        && $results['front']['status']==='unsupported_image'
        && in_array(($stored['automated_checks']['recommendation'] ?? ''),['resubmission_recommended','needs_manual_review'],true)
        && ($stored['automated_checks']['image_quality']['front']['status'] ?? '')==='invalid',
        'unsupported image cannot pass; quality or duplicate signals route to correction/review');
}
ocrTestCheck(count($seen)===3,'all OCR scenarios present');
