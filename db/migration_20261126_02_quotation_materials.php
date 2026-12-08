<?php
declare(strict_types=1);
function phase3bMaterialDdl(): string { return <<<'SQL'
ALTER TABLE booking_quotation_items
 ADD unit_label VARCHAR(80) NULL,
 ADD supplied_by ENUM('worker','customer') NOT NULL DEFAULT 'worker',
 ADD CONSTRAINT ck_3b_material_supply CHECK (supplied_by IN ('worker','customer') AND (supplied_by='worker' OR (item_type='material' AND unit_amount=0))),
 ADD CONSTRAINT ck_3b_material_unit CHECK (unit_label IS NULL OR CHAR_LENGTH(TRIM(unit_label))>0)
SQL;
}
function migrateQuotationMaterials(PDO $p,string $target,bool $authorizeDevelopment=false):void {
    if(!in_array($target,['skilledworker_backupdb_test','skilledworker_backupdb'],true)||($target==='skilledworker_backupdb'&&!$authorizeDevelopment)||$p->query('SELECT DATABASE()')->fetchColumn()!==$target||(int)$p->query('SELECT @@port')->fetchColumn()!==3307||$p->inTransaction())throw new RuntimeException('Unauthorized migration target.');
    $version='20261126_02_quotation_materials';$hash=hash_file('sha256',__FILE__);$lock='phase3b:'.$target;
    $q=$p->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if((int)$q->fetchColumn()!==1)throw new RuntimeException('Migration locked');
    try{
        $q=$p->prepare('SELECT * FROM schema_migrations WHERE version=?');$q->execute([$version]);$r=$q->fetch();
        if($r&&!hash_equals($r['checksum'],$hash))throw new RuntimeException('Migration checksum mismatch');
        $exists=(int)$p->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_quotation_items' AND COLUMN_NAME IN ('unit_label','supplied_by')")->fetchColumn();
        if(!$r){if($exists)throw new RuntimeException('Untracked material columns');$p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")->execute([$version,$hash]);}
        if(!$exists)$p->exec(phase3bMaterialDdl());
        $ddl=preg_replace('/ AUTO_INCREMENT=\d+/','',$p->query('SHOW CREATE TABLE booking_quotation_items')->fetch(PDO::FETCH_NUM)[1]);$signature=hash('sha256',$ddl);$steps=$r?json_decode($r['completed_steps'],true):[];
        if($exists&&($exists!==2||($steps['materials']??null)!==$signature))throw new RuntimeException('Interrupted or changed material schema; reconcile explicitly.');
        $p->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=COALESCE(applied_at,NOW()),last_error=NULL WHERE version=?")->execute([json_encode(['materials'=>$signature]),$version]);
    }finally{$q=$p->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
}
