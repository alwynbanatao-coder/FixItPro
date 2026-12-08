<?php
ini_set('session.save_path', sys_get_temp_dir());
$argv[1] = 'library';
require __DIR__ . '/test_specific_quote_travel_phase4a.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';

$pdo = getDB();
if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
    || (int)$pdo->query('SELECT @@port')->fetchColumn() !== 3307)
    throw new RuntimeException('Worker journey requires the isolated test database on port 3307.');
$electricalService = ['service_code' => 'catalog_2026_electrical_repair', 'qualification_class' => 'technical_competency'];
$eimCredential = [
    'credential_type' => 'tesda_nc2',
    'cert_name' => 'Electrical Installation and Maintenance NC II',
    'issuing_body' => 'TESDA',
    'regulatory_scope' => 'Electrical',
];
$plumbingCredential = [
    'credential_type' => 'tesda_nc2',
    'cert_name' => 'Plumbing NC II',
    'issuing_body' => 'TESDA',
    'regulatory_scope' => 'Plumbing',
];
if (!WorkerSpecificServiceManagement::credentialMatchesServiceCompetency($electricalService, $eimCredential, 'technical_competency')
    || WorkerSpecificServiceManagement::credentialMatchesServiceCompetency($electricalService, $plumbingCredential, 'technical_competency')) {
    throw new RuntimeException('Electrical evidence mapping must accept EIM and reject unrelated Plumbing credentials.');
}
echo "PASS: Electrical applications accept EIM and reject unrelated Plumbing credentials.\n";
$before = p4asnapshot($pdo);
$triggers = p4atriggers($pdo);
$fx = null;
$uploadedPath = null;
$tempFile = null;
try {
    $pdo->beginTransaction();
    $fx = p4afixture($pdo);
    $pdo->commit();
    $manager = new WorkerSpecificServiceManagement($pdo);
    $practicalStmt = $pdo->prepare("SELECT s.* FROM service_catalog s WHERE s.is_active=1 AND s.available_for_new_bookings=1 AND s.qualification_class='practical_experience' AND s.id NOT IN (?,?,?) ORDER BY s.id LIMIT 1");
    $practicalStmt->execute($fx['services']);
    $practical = $practicalStmt->fetch(PDO::FETCH_ASSOC);
    if (!$practical) throw new RuntimeException('No current practical-evidence service available.');
    $practicalCert = (int)$fx['certs'][0];
    p4alogin($fx['worker'], 'worker');
    $manager->submit($fx['worker'], (int)$practical['id'], [
        'starting_price'=>(string)$practical['reference_price_lower'],
        'starting_price_unit'=>(string)$practical['reference_price_unit'],
        'evidence_summary'=>'Synthetic documented practical experience and worker references.',
        'credentials'=>[$practicalCert],
    ]);
    p4alogin($fx['admin'], 'admin');
    $manager->review($fx['admin'],$fx['profile'],(int)$practical['id'],'approved','Practical evidence matches the selected service.',[$practicalCert=>'Verified document demonstrates relevant practical work.']);
    p4alogin($fx['worker'], 'worker');
    $manager->activate($fx['worker'],(int)$practical['id'],true);
    if (!$manager->eligibility($fx['profile'],(int)$practical['id'])['eligible']) throw new RuntimeException('Practical service did not become active and eligible.');
    echo "PASS: practical-evidence application approved and activated.\n";

    $technical = $pdo->query("SELECT * FROM service_catalog WHERE service_code='catalog_2026_plumbing_repair' AND is_active=1 AND available_for_new_bookings=1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$technical) throw new RuntimeException('Current plumbing service unavailable.');
    $tempFile = tempnam(sys_get_temp_dir(), 'fixitpro-credential-');
    file_put_contents($tempFile, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/lXcAAAAASUVORK5CYII='));
    p4alogin($fx['worker'], 'worker');
    $certId=submitWorkerDocument($pdo,$fx['worker'],'certification',[
        'category_id'=>(string)$technical['category_id'], 'credential_type'=>'tesda_nc2',
    ],['name'=>'synthetic.png','tmp_name'=>$tempFile,'error'=>UPLOAD_ERR_OK,'size'=>filesize($tempFile),'type'=>'image/png']);
    $certStmt=$pdo->prepare('SELECT * FROM worker_certifications WHERE id=?');$certStmt->execute([$certId]);$pending=$certStmt->fetch(PDO::FETCH_ASSOC);
    $uploadedPath=$pending['file_path']??null;
    if (!$pending || $pending['status']!=='pending') throw new RuntimeException('Credential upload did not enter pending review (id '.$certId.', status '.($pending['status']??'missing').').');
    p4alogin($fx['admin'], 'admin');
    try {
        moderateWorkerSubmission($pdo,$fx['admin'],'certification',$certId,'approve','Synthetic credential review',[
            'cert_name'=>'Plumbing NC II','issuing_body'=>'TESDA','regulatory_scope'=>'Plumbing',
        ]);
        throw new RuntimeException('Credential without verified expiry was approved.');
    } catch (DomainException $expected) {
        if (!str_contains($expected->getMessage(),'expiry')) throw $expected;
    }
    moderateWorkerSubmission($pdo,$fx['admin'],'certification',$certId,'approve','Synthetic credential review',[
        'cert_name'=>'Plumbing NC II','issuing_body'=>'TESDA','regulatory_scope'=>'Plumbing',
        'issued_date'=>date('Y-m-d',strtotime('-1 month')),
        'expiry_date'=>date('Y-m-d',strtotime('+1 year')),
        'requires_expiry_date'=>1,'verify_supervision'=>1,
    ]);
    $certStmt->execute([$certId]);$approved=$certStmt->fetch(PDO::FETCH_ASSOC);
    if ($approved['status']!=='approved' || $approved['regulatory_scope']!=='Plumbing' || !$approved['expiry_date']) throw new RuntimeException('Administrator metadata was not verified and saved.');
    p4alogin($fx['worker'], 'worker');
    $manager->submit($fx['worker'],(int)$technical['id'],[
        'starting_price'=>(string)$technical['reference_price_lower'],
        'starting_price_unit'=>(string)$technical['reference_price_unit'],
        'evidence_summary'=>'Synthetic TESDA Plumbing NC II documents technical competency.',
        'credentials'=>[$certId],
    ]);
    p4alogin($fx['admin'], 'admin');
    $manager->review($fx['admin'],$fx['profile'],(int)$technical['id'],'approved','TESDA Plumbing NC II matches required trade.',[$certId=>'Verified TESDA Plumbing NC II matches this service.']);
    p4alogin($fx['worker'], 'worker');
    $manager->activate($fx['worker'],(int)$technical['id'],true);
    if (!$manager->eligibility($fx['profile'],(int)$technical['id'])['eligible']) throw new RuntimeException('Credential-backed service did not become active and eligible.');
    echo "PASS: certificate upload, administrator metadata verification, service approval and activation.\n";
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($tempFile && is_file($tempFile)) unlink($tempFile);
    if ($fx) {
        $auditCleanup=$pdo->prepare("DELETE FROM admin_audit_log WHERE admin_id=? AND action='certification.approved' AND target_type='certification'");
        $auditCleanup->execute([(int)$fx['admin']]);
        $proc=proc_open([PHP_BINARY,__DIR__.'/test_specific_quote_travel_phase4a.php','browser_recover'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($proc)) throw new RuntimeException('Could not start isolated fixture cleanup.');
        fwrite($pipes[0],json_encode(['before'=>$before,'triggers'=>$triggers,'fx'=>$fx,'bid'=>0],JSON_THROW_ON_ERROR));fclose($pipes[0]);
        $output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        if (proc_close($proc)!==0) throw new RuntimeException('Fixture cleanup failed: '.$error.$output);
        if ($uploadedPath && preg_match('~^assets/uploads/certifications/[a-f0-9]{32}\.png$~D',$uploadedPath)) {
            $absolute=profileUploadFile($uploadedPath,'certifications');
            if (is_file($absolute)) unlink($absolute);
        }
        echo trim($output)."\n";
    }
}
