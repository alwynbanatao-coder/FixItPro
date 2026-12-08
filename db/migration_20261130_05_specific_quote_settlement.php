<?php
declare(strict_types=1);
require_once __DIR__ . '/migration_20261130_04_specific_quote_accountability.php';

/** Phase 5B mutually approved cash settlements and customer-paid tracking. Test target only. */
function migrateSpecificQuoteSettlement(PDO $p): void {
    if ($p->inTransaction() || $p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
        throw new RuntimeException('Settlement migration is restricted to the isolated test database on port 3307.');
    }
    $version = '20261130_05_specific_quote_settlement';
    $checksum = hash_file('sha256', __FILE__);
    $q = $p->prepare('SELECT GET_LOCK(?,0)');
    $q->execute(['phase4a:skilledworker_backupdb_test']);
    if ((int)$q->fetchColumn() !== 1) throw new RuntimeException('Migration lock unavailable.');
    try {
        foreach ([
            '20261129_01_specific_quote_travel_auth',
            '20261129_02_specific_quote_travel_integrity',
            '20261129_03_specific_quote_travel_delay',
            '20261130_01_specific_quote_mutual_arrival',
            '20261130_02_specific_quote_mutual_safety',
            '20261130_03_specific_quote_mutual_completion',
            '20261130_04_specific_quote_accountability',
        ] as $priorVersion) {
            $q = $p->prepare('SELECT checksum,state FROM schema_migrations WHERE version=?');
            $q->execute([$priorVersion]);
            $prior = $q->fetch(PDO::FETCH_ASSOC);
            if (!$prior || $prior['state'] !== 'applied'
                || !hash_equals((string)$prior['checksum'], hash_file('sha256', __DIR__ . '/migration_' . $priorVersion . '.php'))) {
                throw new RuntimeException('Trusted migration dependency is missing or changed.');
            }
        }
        $q = $p->prepare('SELECT * FROM schema_migrations WHERE version=?');
        $q->execute([$version]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $tblExists = (int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_settlements'")->fetchColumn();
        if ($row) {
            $ddl = $tblExists === 1 ? preg_replace('/ AUTO_INCREMENT=\d+/', '', (string)$p->query('SHOW CREATE TABLE booking_settlements')->fetch(PDO::FETCH_NUM)[1]) : '';
            $trusted = json_decode((string)$row['completed_steps'], true)['booking_settlements'] ?? null;
            if ($row['state'] !== 'applied' || !hash_equals((string)$row['checksum'], $checksum)
                || !is_string($trusted) || !hash_equals($trusted, hash('sha256', $ddl))) {
                throw new RuntimeException('Settlement migration checksum or schema drift detected.');
            }
            return;
        }
        if ($tblExists > 0) {
            throw new RuntimeException('Untracked booking_settlements table exists.');
        }
        $p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
            ->execute([$version, $checksum]);
        $p->exec("CREATE TABLE booking_settlements (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            booking_id INT(11) NOT NULL,
            accepted_quotation_id BIGINT UNSIGNED NOT NULL,
            agreed_quote_total DECIMAL(12,2) NOT NULL,
            proposed_settlement_amount DECIMAL(12,2) NOT NULL,
            approved_settlement_amount DECIMAL(12,2) NULL,
            settlement_type ENUM('full','partial','disputed_adjustment','withdrawal_adjustment') NOT NULL,
            status ENUM('proposed','approved','rejected','disputed','admin_resolved') NOT NULL DEFAULT 'proposed',
            proposed_by_id INT(11) NOT NULL,
            proposed_by_role ENUM('customer','worker','admin') NOT NULL,
            adjustment_notes TEXT NOT NULL,
            itemized_breakdown_json LONGTEXT NOT NULL,
            customer_decided_by INT(11) NULL,
            customer_decided_at DATETIME NULL,
            worker_decided_by INT(11) NULL,
            worker_decided_at DATETIME NULL,
            dispute_reason TEXT NULL,
            disputed_at DATETIME NULL,
            admin_id INT(11) NULL,
            admin_notes TEXT NULL,
            admin_resolved_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_5b_settlement_booking (booking_id, status),
            CONSTRAINT fk_5b_set_booking FOREIGN KEY (booking_id) REFERENCES bookings(id),
            CONSTRAINT fk_5b_set_quote FOREIGN KEY (accepted_quotation_id, booking_id) REFERENCES booking_quotations(id, booking_id),
            CONSTRAINT fk_5b_set_proposer FOREIGN KEY (proposed_by_id) REFERENCES users(id),
            CONSTRAINT ck_5b_settlement CHECK (
                agreed_quote_total >= 0
                AND proposed_settlement_amount >= 0
                AND (approved_settlement_amount IS NULL OR approved_settlement_amount >= 0)
                AND CHAR_LENGTH(TRIM(adjustment_notes)) >= 5
                AND (status <> 'approved' OR (approved_settlement_amount IS NOT NULL AND approved_settlement_amount = proposed_settlement_amount))
                AND (status <> 'disputed' OR (disputed_at IS NOT NULL AND dispute_reason IS NOT NULL AND CHAR_LENGTH(TRIM(dispute_reason)) >= 10))
                AND (status <> 'admin_resolved' OR (admin_id IS NOT NULL AND admin_resolved_at IS NOT NULL AND approved_settlement_amount IS NOT NULL))
            )
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $p->exec("ALTER TABLE booking_payment_acknowledgments
            ADD customer_reported_amount DECIMAL(10,2) NULL AFTER confirmed_amount,
            ADD customer_reported_at DATETIME(3) NULL AFTER customer_responded_at,
            ADD customer_payment_note VARCHAR(500) NULL AFTER customer_reported_at");
        $p->exec("ALTER TABLE booking_quotations
            DROP CONSTRAINT ck_3a_quote_window,
            ADD CONSTRAINT ck_3a_quote_window CHECK (expires_at>created_at AND expires_at<=DATE_ADD(created_at,INTERVAL 24 HOUR) AND (expires_at<=proposed_scheduled_at OR supersedes_quotation_id IS NOT NULL))");
        $ddl = preg_replace('/ AUTO_INCREMENT=\d+/', '', (string)$p->query('SHOW CREATE TABLE booking_settlements')->fetch(PDO::FETCH_NUM)[1]);
        $steps = json_encode(['booking_settlements' => hash('sha256', $ddl)], JSON_THROW_ON_ERROR);
        $p->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=NOW(),last_error=NULL WHERE version=?")
            ->execute([$steps, $version]);
    } finally {
        $q = $p->prepare('SELECT RELEASE_LOCK(?)');
        $q->execute(['phase4a:skilledworker_backupdb_test']);
    }
}
