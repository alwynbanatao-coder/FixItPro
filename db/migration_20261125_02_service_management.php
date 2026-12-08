<?php
declare(strict_types=1);
// CLI rehearsal only. DDL commits independently; recorded steps are checked on retry.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__.'/../tests/test_guard.php';
require_once __DIR__.'/../includes/db.php';
$pdo=getDB();
if ($pdo->query('SELECT DATABASE()')->fetchColumn()!=='skilledworker_backupdb_test' || (int)$pdo->query('SELECT @@port')->fetchColumn()!==3307 || $pdo->inTransaction()) throw new RuntimeException('Unsafe migration connection.');
$version='20261125_02_service_management'; $checksum=hash_file('sha256',__FILE__);
if ((int)$pdo->query("SELECT GET_LOCK('phase2b:service_management',0)")->fetchColumn()!==1) throw new RuntimeException('Migration already running.');
try {
    $q=$pdo->prepare('SELECT * FROM schema_migrations WHERE version=?');$q->execute([$version]);$row=$q->fetch();
    if ($row && !hash_equals($row['checksum'],$checksum)) throw new RuntimeException('Migration checksum mismatch.');
    if (!$row) $pdo->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")->execute([$version,$checksum]);
    $steps=$row?json_decode($row['completed_steps'],true,512,JSON_THROW_ON_ERROR):[];
    foreach ([
        'worker_specific_services.is_active'=>"ALTER TABLE worker_specific_services ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 0 CHECK (is_active IN (0,1))",
        'worker_specific_service_credentials.credential_fingerprint'=>"ALTER TABLE worker_specific_service_credentials ADD COLUMN credential_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL",
        'service_catalog.reference_researched_at'=>"ALTER TABLE service_catalog ADD COLUMN reference_researched_at DATE DEFAULT NULL",
    ] as $key=>$sql) {
        [$table,$column]=explode('.',$key);
        $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');$q->execute([$table,$column]);$exists=(int)$q->fetchColumn();
        if (isset($steps[$key])) { if (!$exists) throw new RuntimeException('Missing tracked column: '.$key); continue; }
        if ($exists) throw new RuntimeException('Untracked column; reconcile interrupted DDL: '.$key);
        $pdo->exec($sql);$steps[$key]=true;
        $pdo->prepare('UPDATE schema_migrations SET completed_steps=? WHERE version=?')->execute([json_encode($steps),$version]);
    }
    $pdo->prepare("UPDATE schema_migrations SET state='applied',applied_at=COALESCE(applied_at,NOW()),last_error=NULL WHERE version=?")->execute([$version]);
    echo "Phase 2B schema applied to test database.\n";
} catch(Throwable $e) {
    $pdo->prepare("UPDATE schema_migrations SET state='failed',last_error=? WHERE version=? AND checksum=?")->execute([substr($e->getMessage(),0,1000),$version,$checksum]);throw $e;
} finally { $pdo->query("SELECT RELEASE_LOCK('phase2b:service_management')"); }
