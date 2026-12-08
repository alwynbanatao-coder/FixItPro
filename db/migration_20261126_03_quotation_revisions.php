<?php
declare(strict_types=1);

function phase3dRevisionQuotesDdl(): string {
    return <<<'SQL'
ALTER TABLE booking_quotations
 ADD supersedes_quotation_id BIGINT UNSIGNED NULL AFTER booking_model,
 ADD proposed_address TEXT NULL AFTER proposed_scheduled_at,
 ADD proposed_barangay VARCHAR(100) NULL AFTER proposed_address,
 ADD proposed_street VARCHAR(500) NULL AFTER proposed_barangay,
 ADD proposed_house_or_landmark VARCHAR(250) NULL AFTER proposed_street,
 ADD proposed_lat DECIMAL(10,8) NULL AFTER proposed_house_or_landmark,
 ADD proposed_lng DECIMAL(11,8) NULL AFTER proposed_lat,
 ADD revision_note TEXT NULL AFTER decision_reason,
 ADD CONSTRAINT fk_3d_supersedes_quote FOREIGN KEY (supersedes_quotation_id) REFERENCES booking_quotations(id),
 ADD CONSTRAINT ck_3d_proposed_coords CHECK ((proposed_lat IS NULL AND proposed_lng IS NULL) OR (proposed_lat IS NOT NULL AND proposed_lng IS NOT NULL AND proposed_address IS NOT NULL))
SQL;
}

function phase3dRevisionServicesDdl(): string {
    return <<<'SQL'
CREATE TABLE booking_quotation_services (
 quotation_id BIGINT UNSIGNED NOT NULL,
 booking_id INT(11) NOT NULL,
 service_id INT(11) NOT NULL,
 service_name_snapshot VARCHAR(150) NOT NULL,
 quantity DECIMAL(10,3) NOT NULL DEFAULT 1.000 CHECK (quantity > 0),
 quantity_unit VARCHAR(80) NOT NULL,
 PRIMARY KEY (quotation_id, service_id),
 KEY idx_3d_qsvc_booking (booking_id, service_id),
 CONSTRAINT fk_3d_qsvc_quote FOREIGN KEY (quotation_id, booking_id) REFERENCES booking_quotations(id, booking_id),
 CONSTRAINT fk_3d_qsvc_catalog FOREIGN KEY (service_id) REFERENCES service_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
}

function migrateQuotationRevisions(PDO $p, string $target, bool $authorizeDevelopment = false): void {
    if (!in_array($target, ['skilledworker_backupdb_test', 'skilledworker_backupdb'], true)
        || ($target === 'skilledworker_backupdb' && !$authorizeDevelopment)
        || $p->query('SELECT DATABASE()')->fetchColumn() !== $target
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307
        || $p->inTransaction()) {
        throw new RuntimeException('Unauthorized migration target.');
    }

    $version = '20261126_03_quotation_revisions';
    $hash = hash_file('sha256', __FILE__);
    $lock = 'phase3d:' . $target;
    $q = $p->prepare('SELECT GET_LOCK(?,0)');
    $q->execute([$lock]);
    if ((int)$q->fetchColumn() !== 1) {
        throw new RuntimeException('Migration locked');
    }

    try {
        $q = $p->prepare('SELECT * FROM schema_migrations WHERE version=?');
        $q->execute([$version]);
        $r = $q->fetch();
        if ($r && !hash_equals($r['checksum'], $hash)) {
            throw new RuntimeException('Migration checksum mismatch');
        }

        $colCount = (int)$p->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_quotations' AND COLUMN_NAME IN ('supersedes_quotation_id','proposed_address','proposed_barangay','proposed_street','proposed_house_or_landmark','proposed_lat','proposed_lng','revision_note')")->fetchColumn();
        $tblExists = (int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_quotation_services'")->fetchColumn();

        if (!$r) {
            if ($colCount > 0 || $tblExists > 0) {
                throw new RuntimeException('Untracked Phase 3D revision objects exist.');
            }
            $p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
                ->execute([$version, $hash]);
        }

        if ($colCount === 0) {
            $p->exec(phase3dRevisionQuotesDdl());
        }
        if ($tblExists === 0) {
            $p->exec(phase3dRevisionServicesDdl());
        }

        // Backfill booking_quotation_services idempotently for any existing quotations
        $p->exec("INSERT IGNORE INTO booking_quotation_services (quotation_id, booking_id, service_id, service_name_snapshot, quantity, quantity_unit)
                  SELECT bq.id, bq.booking_id, brs.service_id, brs.service_name_snapshot, brs.quantity, brs.quantity_unit
                  FROM booking_quotations bq
                  JOIN booking_requested_services brs ON brs.booking_id = bq.booking_id");

        $qDdl = preg_replace('/ AUTO_INCREMENT=\d+/', '', $p->query('SHOW CREATE TABLE booking_quotations')->fetch(PDO::FETCH_NUM)[1]);
        $sDdl = preg_replace('/ AUTO_INCREMENT=\d+/', '', $p->query('SHOW CREATE TABLE booking_quotation_services')->fetch(PDO::FETCH_NUM)[1]);
        $steps = ['quotes' => hash('sha256', $qDdl), 'services' => hash('sha256', $sDdl)];

        $p->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=COALESCE(applied_at,NOW()),last_error=NULL WHERE version=?")
            ->execute([json_encode($steps), $version]);
    } finally {
        $q = $p->prepare('SELECT RELEASE_LOCK(?)');
        $q->execute([$lock]);
    }
}
