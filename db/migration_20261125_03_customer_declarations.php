<?php
declare(strict_types=1);
function migrateCustomerDeclarations(PDO $pdo,string $target,bool $authorizedDevelopment=false): void {
    if(!in_array($target,['skilledworker_backupdb_test','skilledworker_backupdb'],true)||($target==='skilledworker_backupdb'&&!$authorizedDevelopment)
       ||$pdo->query('SELECT DATABASE()')->fetchColumn()!==$target||(int)$pdo->query('SELECT @@port')->fetchColumn()!==3307||$pdo->inTransaction())throw new RuntimeException('Unauthorized migration target.');
    $version='20261125_03_customer_declarations';$hash=hash_file('sha256',__FILE__);
    if((int)$pdo->query("SELECT GET_LOCK('fixitpro:customer_declarations',0)")->fetchColumn()!==1)throw new RuntimeException('Migration locked.');
    try{
        $q=$pdo->prepare('SELECT * FROM schema_migrations WHERE version=?');$q->execute([$version]);$r=$q->fetch(PDO::FETCH_ASSOC);
        if($r&&!hash_equals($r['checksum'],$hash))throw new RuntimeException('Migration checksum mismatch.');
        if(!$r)$pdo->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")->execute([$version,$hash]);
        $exists=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customer_declarations'")->fetchColumn();
        if(!$exists)$pdo->exec("CREATE TABLE customer_declarations(user_id INT(11) NOT NULL PRIMARY KEY,policy_version VARCHAR(40) NOT NULL,declared_at DATETIME NOT NULL,CONSTRAINT fk_customer_declaration_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE RESTRICT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ddl=$pdo->query('SHOW CREATE TABLE customer_declarations')->fetch(PDO::FETCH_NUM)[1];$fingerprint=hash('sha256',$ddl);
        $steps=$r?json_decode($r['completed_steps'],true):[];
        if($exists&&(!isset($steps['table'])||$steps['table']!==$fingerprint))throw new RuntimeException('Untracked or changed declaration schema; reconcile before retry.');
        $pdo->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=COALESCE(applied_at,NOW()),last_error=NULL WHERE version=?")->execute([json_encode(['table'=>$fingerprint]),$version]);
    }finally{$pdo->query("SELECT RELEASE_LOCK('fixitpro:customer_declarations')");}
}
