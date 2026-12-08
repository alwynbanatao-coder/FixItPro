<?php
declare(strict_types=1);

function phase3dImmutabilityStatements(): array {
    return [
        'staged_enum' => "ALTER TABLE booking_requested_services MODIFY COLUMN progress_status ENUM('requested','staged','in_progress','completed','not_completed','cancelled') NOT NULL DEFAULT 'requested'",
        'trg_3d_quote_rev_update' => "CREATE TRIGGER trg_3d_quote_rev_update BEFORE UPDATE ON booking_quotations FOR EACH ROW\nBEGIN\n IF OLD.status<>'draft' AND (NOT(NEW.supersedes_quotation_id<=>OLD.supersedes_quotation_id)\n  OR NOT(NEW.proposed_address<=>OLD.proposed_address) OR NOT(NEW.proposed_barangay<=>OLD.proposed_barangay)\n  OR NOT(NEW.proposed_street<=>OLD.proposed_street) OR NOT(NEW.proposed_house_or_landmark<=>OLD.proposed_house_or_landmark)\n  OR NOT(NEW.proposed_lat<=>OLD.proposed_lat) OR NOT(NEW.proposed_lng<=>OLD.proposed_lng)\n  OR NOT(NEW.revision_note<=>OLD.revision_note)) THEN\n  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation revision payload is immutable; create a new version.';\n END IF;\nEND",
        'trg_3d_qsvc_insert' => "CREATE TRIGGER trg_3d_qsvc_insert BEFORE INSERT ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=NEW.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots are immutable.'; END IF; END",
        'trg_3d_qsvc_update' => "CREATE TRIGGER trg_3d_qsvc_update BEFORE UPDATE ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=LEAST(OLD.quotation_id,NEW.quotation_id) FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots are immutable.'; END IF; SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=GREATEST(OLD.quotation_id,NEW.quotation_id) FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots are immutable.'; END IF; IF NOT(NEW.quotation_id<=>OLD.quotation_id) OR NOT(NEW.booking_id<=>OLD.booking_id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Quotation service snapshots cannot move across quotations.'; END IF; END",
        'trg_3d_qsvc_delete' => "CREATE TRIGGER trg_3d_qsvc_delete BEFORE DELETE ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots cannot be deleted.'; END IF; END",
    ];
}

function migrateQuotationRevisionImmutability(PDO $p, string $target, bool $authorizeDevelopment = false): void {
    if (!in_array($target, ['skilledworker_backupdb_test', 'skilledworker_backupdb'], true)
        || ($target === 'skilledworker_backupdb' && !$authorizeDevelopment)
        || $p->query('SELECT DATABASE()')->fetchColumn() !== $target
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307
        || $p->inTransaction()) {
        throw new RuntimeException('Unauthorized migration target.');
    }

    $version = '20261126_04_quotation_revision_immutability';
    $hash = hash_file('sha256', __FILE__);
    $lock = 'phase3d_imm:' . $target;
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
        if (!$r) {
            $p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
                ->execute([$version, $hash]);
        }

        $stmts = phase3dImmutabilityStatements();

        // 1. Add 'staged' to booking_requested_services.progress_status (resolves never-approved vs cancelled)
        $colType = (string)$p->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_requested_services' AND COLUMN_NAME='progress_status'")->fetchColumn();
        if (!str_contains($colType, "'staged'")) {
            $p->exec($stmts['staged_enum']);
        }

        // 2. Backfill initial address snapshots ONLY for unrevised quotations where booking has no accepted revision
        $p->exec("UPDATE booking_quotations bq
                  JOIN bookings b ON b.id = bq.booking_id
                  LEFT JOIN booking_quotations rev ON rev.booking_id = b.id AND rev.supersedes_quotation_id IS NOT NULL AND rev.status IN ('accepted','superseded')
                  SET bq.proposed_address = b.address,
                      bq.proposed_barangay = b.service_barangay,
                      bq.proposed_street = b.service_street,
                      bq.proposed_house_or_landmark = b.service_house_or_landmark,
                      bq.proposed_lat = b.lat,
                      bq.proposed_lng = b.lng
                  WHERE bq.status = 'draft'
                    AND bq.proposed_address IS NULL
                    AND bq.supersedes_quotation_id IS NULL
                    AND rev.id IS NULL
                    AND b.lat IS NOT NULL AND b.lng IS NOT NULL AND b.address IS NOT NULL");

        // 3. Create immutability triggers idempotently
        foreach (['trg_3d_quote_rev_update', 'trg_3d_qsvc_insert', 'trg_3d_qsvc_update', 'trg_3d_qsvc_delete'] as $trg) {
            $exists = (int)$p->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=" . $p->quote($trg))->fetchColumn();
            if ($exists === 0) {
                $p->exec($stmts[$trg]);
            }
        }

        $steps = [];
        foreach (['trg_3d_quote_rev_update', 'trg_3d_qsvc_insert', 'trg_3d_qsvc_update', 'trg_3d_qsvc_delete'] as $trg) {
            $stmtSql = (string)$p->query("SELECT ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=" . $p->quote($trg))->fetchColumn();
            $steps[$trg] = hash('sha256', $stmtSql);
        }
        $reqDdl = preg_replace('/ AUTO_INCREMENT=\d+/', '', $p->query('SHOW CREATE TABLE booking_requested_services')->fetch(PDO::FETCH_NUM)[1]);
        $steps['requested_services'] = hash('sha256', $reqDdl);

        $p->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=COALESCE(applied_at,NOW()),last_error=NULL WHERE version=?")
            ->execute([json_encode($steps), $version]);
    } finally {
        $q = $p->prepare('SELECT RELEASE_LOCK(?)');
        $q->execute([$lock]);
    }
}
