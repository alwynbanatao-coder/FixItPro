<?php
declare(strict_types=1);

require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../db/migration_20261125_01_service_catalog.php';

// Database-only suite: no auth/session bootstrap, uploads, email, HTTP or jobs.
$pdo = getDB();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
    || (int)$pdo->query('SELECT @@port')->fetchColumn() !== 3307) throw new RuntimeException('Isolation failure.');
$pdo->exec("SET time_zone = '+08:00'");
$pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION'");
$checks = 0;
function catalogCheck(bool $ok, string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL: ' . $message);
    ++$checks;
    echo "PASS: $message\n";
}
function catalogReject(PDO $pdo, string $sql, array $args, string $message): void {
    try { $pdo->prepare($sql)->execute($args); }
    catch (PDOException $e) {
        catalogCheck(in_array((int)($e->errorInfo[1] ?? 0), [1062,1451,1452,4025], true), $message);
        return;
    }
    throw new RuntimeException('FAIL: accepted invalid data: ' . $message);
}
function catalogLegacySnapshot(PDO $pdo, bool $development = false): array {
    $pdo->exec('SET TRANSACTION READ ONLY'); $pdo->beginTransaction();
    try {
        $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
        $result = [];
        foreach ($tables as $table) {
            if (!$development && in_array($table, ['schema_migrations','service_catalog','worker_specific_services','worker_specific_service_credentials'],true)) continue;
            $rows = $pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
            $hashes = array_map(static fn(array $r): string => hash('sha256',serialize($r)), $rows); sort($hashes);
            $result[$table] = ['count'=>count($rows),'hash'=>hash('sha256',serialize($hashes))];
            if ($development) $result[$table]['schema'] = phase2aObjectFingerprint($pdo,$table);
        }
        return $result;
    } finally { $pdo->rollBack(); }
}

// Read-only connection only; never route development through migration/test helpers.
$dev = new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname=skilledworker_backupdb;charset=utf8mb4',DB_USER,DB_PASS,[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false,
]);
if ($dev->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb' || (int)$dev->query('SELECT @@port')->fetchColumn() !== 3307) throw new RuntimeException('Development read-only identity failure.');
$beforeDev = catalogLegacySnapshot($dev,true);
$before = catalogLegacySnapshot($pdo);
catalogCheck(count($before) === 33, '33 legacy InnoDB table baselines captured without exposing row contents');
echo 'Migration: ' . applyPhase2aServiceCatalog($pdo) . "\n";
catalogCheck(catalogLegacySnapshot($pdo) === $before, 'All legacy rows unchanged immediately after migration');
$initial = $pdo->query('SELECT * FROM service_catalog ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
catalogCheck(applyPhase2aServiceCatalog($pdo) === 'already_applied', 'Tracked migration re-execution is a no-op');
catalogCheck($initial === $pdo->query('SELECT * FROM service_catalog ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'Re-execution preserves all service identifiers, prices and timestamps');
catalogCheck($pdo->query("SELECT state FROM schema_migrations WHERE version='20261125_01_service_catalog'")->fetchColumn() === 'applied', 'Migration ledger records applied state after independent DDL steps');

$expected = [
    1=>['professional_authorization',['Faucet replacement','Drain unclogging','Toilet fixture repair','Minor accessible pipe repair']],
    2=>['professional_authorization',['Light fixture replacement','Electrical outlet replacement','Light switch replacement']],
    3=>['practical_experience',['General house cleaning','Bathroom cleaning','Kitchen cleaning','Deep house cleaning']],
    4=>['technical_competency',['Furniture assembly','Cabinet repair','Door adjustment and minor repair','Minor furniture repair']],
    5=>['technical_competency',['Interior wall painting','Interior wall repainting','Minor surface preparation']],
    6=>['technical_competency',['Window-type aircon cleaning','Split-type aircon cleaning','Routine preventive aircon maintenance']],
    7=>['practical_experience',['Grass cutting','General garden maintenance','Small plant pruning','Garden debris collection']],
    8=>['practical_experience',['Furniture moving assistance','Household item loading and unloading','Household packing assistance']],
];
$prices = [
    'Faucet replacement'=>[350,1500,'Fixture'], 'Drain unclogging'=>[500,2500,'Job'],
    'Toilet fixture repair'=>[350,1500,'Fixture'], 'Minor accessible pipe repair'=>[350,1500,'Job'],
    'Light fixture replacement'=>[400,900,'Fixture'], 'Electrical outlet replacement'=>[300,700,'Outlet'],
    'Light switch replacement'=>[300,700,'Switch'], 'General house cleaning'=>[800,2000,'Small residence'],
    'Deep house cleaning'=>[2500,7000,'Package'], 'Furniture assembly'=>[300,700,'Item'],
    'Cabinet repair'=>[500,2500,'Job'], 'Door adjustment and minor repair'=>[350,800,'Door'],
    'Interior wall painting'=>[800,2000,'Limited area'], 'Interior wall repainting'=>[800,2000,'Limited area'],
    'Window-type aircon cleaning'=>[500,900,'Unit'], 'Split-type aircon cleaning'=>[800,1500,'Unit'],
    'Grass cutting'=>[300,1200,'Defined yard'], 'General garden maintenance'=>[1000,2000,'Package'],
    'Small plant pruning'=>[500,1000,'Defined workload'],
];
catalogCheck((int)$pdo->query('SELECT COUNT(*) FROM categories WHERE is_active=1')->fetchColumn() === 8
    && (int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn() === 8, 'Exactly eight active categories retain approved IDs/names');
catalogCheck(count($initial) === 28, 'Exactly 28 specific services exist');
foreach ($expected as $category => [$class,$names]) {
    $actual = array_values(array_filter($initial,static fn($s)=>(int)$s['category_id']===$category));
    $actualNames = array_column($actual,'name'); sort($actualNames); sort($names);
    catalogCheck($actualNames===$names && array_unique(array_column($actual,'qualification_class'))===[$class], 'Correct catalog and qualification classification for category '.$category);
}
foreach ($initial as $s) {
    $p = $prices[$s['name']] ?? null;
    catalogCheck($s['description'] !== '' && $s['scope_limitations'] !== '' && (int)$s['is_active']===1 && $s['service_code'] !== '', 'Stable identity, description and scope: '.$s['name']);
    if ($p) {
        catalogCheck((float)$s['reference_price_lower']===$p[0]*1.0 && (float)$s['reference_price_upper']===$p[1]*1.0
            && $s['reference_price_unit']===$p[2] && $s['reference_status']==='preliminary_unvalidated'
            && str_contains($s['reference_source'],'locally unvalidated') && $s['reference_source_url']===null
            && $s['reference_validated_at']===null && $s['reference_currency']==='PHP', 'Preliminary unvalidated benchmark: '.$s['name']);
    } else {
        catalogCheck($s['reference_price_lower']===null && $s['reference_price_upper']===null && $s['reference_status']==='pending_reference'
            && $s['reference_validated_at']===null && $s['reference_source_url']===null, 'Unknown benchmark remains NULL/pending: '.$s['name']);
    }
}
catalogCheck((int)$pdo->query("SELECT COUNT(*) FROM service_catalog WHERE reference_status='preliminary_unvalidated'")->fetchColumn()===19
    && (int)$pdo->query("SELECT COUNT(*) FROM service_catalog WHERE reference_status='pending_reference'")->fetchColumn()===9, '19 preliminary and 9 pending benchmarks in actual database');
catalogCheck((int)$pdo->query("SELECT COUNT(*) FROM service_catalog WHERE qualification_class='professional_authorization' AND authorization_validation_status='pending_external_validation'")->fetchColumn()===7, 'All seven regulated services await external legal validation');
catalogCheck((int)$pdo->query("SELECT COUNT(*) FROM service_catalog WHERE qualification_class='practical_experience'")->fetchColumn()===11
    && (int)$pdo->query("SELECT COUNT(*) FROM service_catalog WHERE qualification_class='technical_competency'")->fetchColumn()===17
    && (int)$pdo->query("SELECT COUNT(*) FROM service_catalog WHERE qualification_class='professional_authorization'")->fetchColumn()===0, 'Approved qualification distribution: 11 practical experience, 17 technical competency, 0 professional authorization');
catalogCheck((int)$pdo->query('SELECT COUNT(*) FROM worker_specific_services')->fetchColumn()===0
    && (int)$pdo->query('SELECT COUNT(*) FROM worker_specific_service_credentials')->fetchColumn()===0, 'No legacy worker approvals or credentials automatically converted');

$pdo->beginTransaction();
try {
    $sid=(int)$initial[0]['id'];
    catalogReject($pdo,'UPDATE service_catalog SET service_code=? WHERE id=?',[$initial[1]['service_code'],$sid],'Duplicate stable service code rejected');
    catalogReject($pdo,'UPDATE service_catalog SET name=? WHERE id=?',[$initial[1]['name'],$sid],'Duplicate service name within category rejected');
    foreach (['reference_price_upper=1','reference_price_lower=-1','reference_price_lower=0','reference_price_lower=NULL',"reference_price_unit=''","reference_status='validated'","reference_status='pending_reference'"] as $set) {
        catalogReject($pdo,'UPDATE service_catalog SET '.$set.' WHERE id=?',[$sid],'Invalid advisory reference rejected: '.$set);
    }
    catalogReject($pdo,"UPDATE service_catalog SET reference_price_lower=0 WHERE service_code='bathroom_cleaning'",[],'Unknown price cannot be replaced with zero');
    catalogReject($pdo,'DELETE FROM categories WHERE id=8',[],'Referenced category deletion rejected');
    // Synthetic database rows only. They are all rolled back, including approval exercises.
    $tag=bin2hex(random_bytes(6));
    $ids=[];
    foreach (['admin','worker','worker'] as $i=>$role) {
        $pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?, ?,1,1,NOW())')->execute(['Synthetic Phase2A',$tag.$i.'@example.test','unusable',$role]);
        $ids[]=(int)$pdo->lastInsertId();
    }
    $admin=$ids[0]; $workers=[];
    foreach (array_slice($ids,1) as $uid) {
        $pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$uid]); $workers[]=(int)$pdo->lastInsertId();
    }
    $worker=$workers[0];
    $pdo->prepare("INSERT INTO worker_services(worker_id,category_id,status,hourly_rate) VALUES (?,3,'eligible',500)")->execute([$worker]);
    catalogCheck((int)$pdo->query('SELECT COUNT(*) FROM worker_specific_service_eligibility WHERE is_eligible=1')->fetchColumn()===0,'Category approval alone grants no specific-service eligibility');
    $pdo->prepare('INSERT INTO worker_specific_services(worker_id,service_id) VALUES (?,?)')->execute([$worker,$sid]);
    catalogCheck($pdo->query('SELECT approval_status FROM worker_specific_services')->fetchColumn()==='incomplete','New application defaults to incomplete');
    catalogReject($pdo,"UPDATE worker_specific_services SET approval_status='approved'",[],'Service approval requires recorded reviewer and evidence');
    catalogReject($pdo,'UPDATE worker_specific_services SET starting_price=-1,starting_price_unit=?',['Job'],'Negative starting price rejected');
    $pdo->exec("UPDATE worker_specific_services SET starting_price=1,starting_price_unit='Job'");
    catalogCheck((float)$pdo->query('SELECT starting_price FROM worker_specific_services')->fetchColumn()===1.0,'Worker starting price can be below advisory reference');
    $pdo->exec('UPDATE worker_specific_services SET starting_price=99999');
    catalogCheck((float)$pdo->query('SELECT starting_price FROM worker_specific_services')->fetchColumn()===99999.0,'Worker starting price can exceed advisory reference');
    $pdo->prepare("UPDATE worker_specific_services SET approval_status='approved',evidence_summary='Synthetic relevance review',reviewed_by=?,reviewed_at=NOW()")->execute([$admin]);
    catalogCheck((int)$pdo->query('SELECT is_eligible FROM worker_specific_service_eligibility')->fetchColumn()===0,'Service review without verified relevant evidence remains ineligible');
    $pdo->prepare("INSERT INTO worker_certifications(worker_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date) VALUES (?,'Synthetic evidence','synthetic:no-file','other_unclassified','approved',?,NOW(),CURRENT_DATE - INTERVAL 1 DAY,CURRENT_DATE + INTERVAL 1 YEAR)")->execute([$worker,$admin]);
    $cert=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO worker_specific_service_credentials(worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,reviewed_at,review_notes) VALUES (?,?,?,'practical_experience','verified',?,NOW(),'Synthetic relevance evidence')")->execute([$worker,$sid,$cert,$admin]);
    catalogCheck((int)$pdo->query('SELECT is_eligible FROM worker_specific_service_eligibility')->fetchColumn()===1,'Explicit approval plus verified practical evidence supports eligibility');
    $pdo->prepare('UPDATE worker_certifications SET expiry_date=CURRENT_DATE - INTERVAL 1 DAY WHERE id=?')->execute([$cert]);
    catalogCheck((int)$pdo->query('SELECT is_eligible FROM worker_specific_service_eligibility')->fetchColumn()===0,'Expired reused credential dynamically blocks eligibility');
    $pdo->prepare('UPDATE worker_certifications SET expiry_date=CURRENT_DATE + INTERVAL 1 YEAR WHERE id=?')->execute([$cert]);
    $pdo->prepare('UPDATE worker_certifications SET expiry_date=NULL WHERE id=?')->execute([$cert]);
    catalogCheck((int)$pdo->query('SELECT is_eligible FROM worker_specific_service_eligibility')->fetchColumn()===0,'Missing required credential expiry blocks eligibility');
    $pdo->prepare('UPDATE worker_certifications SET requires_expiry_date=0 WHERE id=?')->execute([$cert]);
    catalogCheck((int)$pdo->query('SELECT is_eligible FROM worker_specific_service_eligibility')->fetchColumn()===1,'Explicitly non-expiring practical evidence can remain valid');
    $pdo->prepare('UPDATE worker_certifications SET expiry_date=CURRENT_DATE + INTERVAL 1 YEAR,requires_expiry_date=1,issued_date=CURRENT_DATE + INTERVAL 1 DAY WHERE id=?')->execute([$cert]);
    catalogCheck((int)$pdo->query('SELECT is_eligible FROM worker_specific_service_eligibility')->fetchColumn()===0,'Future-issued credential blocks eligibility');
    $pdo->prepare('UPDATE worker_certifications SET issued_date=CURRENT_DATE - INTERVAL 1 DAY WHERE id=?')->execute([$cert]);
    $pdo->prepare("UPDATE worker_certifications SET status='archived' WHERE id=?")->execute([$cert]);
    catalogCheck((int)$pdo->query('SELECT is_eligible FROM worker_specific_service_eligibility')->fetchColumn()===0,'Archived credential dynamically blocks eligibility');
    $pdo->prepare("UPDATE worker_certifications SET status='approved' WHERE id=?")->execute([$cert]);
    $regulated=(int)$pdo->query("SELECT id FROM service_catalog WHERE service_code='faucet_replacement'")->fetchColumn();
    $pdo->prepare("INSERT INTO worker_specific_services(worker_id,service_id,approval_status,evidence_summary,reviewed_by,reviewed_at) VALUES (?,?,'approved','Synthetic review',?,NOW())")->execute([$worker,$regulated,$admin]);
    foreach (['technical_competency','professional_authorization'] as $role) {
        $pdo->prepare("INSERT INTO worker_specific_service_credentials(worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,reviewed_at,review_notes) VALUES (?,?,?,?,'verified',?,NOW(),'Synthetic applicability review')")->execute([$worker,$regulated,$cert,$role,$admin]);
    }
    catalogCheck((int)$pdo->query('SELECT is_eligible FROM worker_specific_service_eligibility WHERE service_id='.$regulated)->fetchColumn()===0,'Regulated service stays blocked despite approval/evidence while legal validation is pending');
    // This is a rolled-back synthetic legal-review scenario, not validation of real legal requirements.
    $pdo->prepare("UPDATE service_catalog SET authorization_validation_status='validated',authorization_validated_by=?,authorization_validated_at=NOW(),authorization_validation_notes='SYNTHETIC TEST ONLY' WHERE id=?")->execute([$admin,$regulated]);
    catalogCheck((int)$pdo->query('SELECT is_eligible FROM worker_specific_service_eligibility WHERE service_id='.$regulated)->fetchColumn()===1,'Synthetic validated-policy scenario requires both approved evidence roles');
    $pdo->prepare("UPDATE worker_specific_service_credentials SET review_status='pending' WHERE service_id=? AND evidence_role='professional_authorization'")->execute([$regulated]);
    catalogCheck((int)$pdo->query('SELECT is_eligible FROM worker_specific_service_eligibility WHERE service_id='.$regulated)->fetchColumn()===0,'Technical competency alone cannot authorize regulated service');
    $technical=(int)$pdo->query("SELECT id FROM service_catalog WHERE service_code='furniture_assembly'")->fetchColumn();
    $pdo->prepare("INSERT INTO worker_specific_services(worker_id,service_id,approval_status,evidence_summary,reviewed_by,reviewed_at) VALUES (?,?,'approved','Synthetic documented equivalent competency',?,NOW())")->execute([$worker,$technical,$admin]);
    $pdo->prepare("INSERT INTO worker_specific_service_credentials(worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,reviewed_at,review_notes) VALUES (?,?,?,'technical_competency','verified',?,NOW(),'Synthetic documented equivalent competency relevance')")->execute([$worker,$technical,$cert,$admin]);
    catalogCheck((int)$pdo->query('SELECT is_eligible FROM worker_specific_service_eligibility WHERE service_id='.$technical)->fetchColumn()===1,'Existing credential store supports reviewed documented technical competency');
    catalogCheck((int)$pdo->query('SELECT COUNT(DISTINCT service_id) FROM worker_specific_service_credentials WHERE certification_id='.$cert)->fetchColumn()===3,'One credential can be reused with independently reviewed service relationships');
    $pdo->prepare('INSERT INTO worker_specific_services(worker_id,service_id) VALUES (?,?)')->execute([$workers[1],$sid]);
    catalogReject($pdo,"INSERT INTO worker_specific_service_credentials(worker_id,service_id,certification_id,evidence_role) VALUES (?,?,?,'practical_experience')",[$workers[1],$sid,$cert],'Credential ownership enforced across worker/service relationships');
    catalogReject($pdo,'DELETE FROM worker_certifications WHERE id=?',[$cert],'Linked credential cannot be deleted, preserving service evidence references');
    $pdo->prepare('UPDATE service_catalog SET is_active=0 WHERE id=?')->execute([$sid]);
    catalogCheck((int)$pdo->query('SELECT is_eligible FROM worker_specific_service_eligibility WHERE service_id='.$sid)->fetchColumn()===0,'Service deactivation retains references and blocks eligibility');
} finally { $pdo->rollBack(); }
catalogCheck(catalogLegacySnapshot($pdo)===$before, 'All 33 legacy table row hashes preserved after rolled-back constraint/eligibility tests');
catalogCheck(catalogLegacySnapshot($dev,true)===$beforeDev, 'Development table schemas and every row hash unchanged');
catalogCheck($initial===$pdo->query('SELECT * FROM service_catalog ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'Synthetic price, legal, activation and evidence changes fully rolled back');
echo 'Preserved test baseline counts: '.json_encode(array_map(static fn($v)=>$v['count'],$before))."\n";
echo "$checks checks passed. No uploads, sessions, email or background jobs invoked.\n";
