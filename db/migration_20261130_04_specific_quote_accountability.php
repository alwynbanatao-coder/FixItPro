<?php
declare(strict_types=1);
require_once __DIR__ . '/migration_20261130_03_specific_quote_mutual_completion.php';

/** Phase 5A two-way cancellation, no-show and 30-day rolling accountability table. Test target only. */
function migrateSpecificQuoteAccountability(PDO $p): void {
    if ($p->inTransaction() || $p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
        throw new RuntimeException('Accountability migration is restricted to the isolated test database on port 3307.');
    }
    $version = '20261130_04_specific_quote_accountability';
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
        ] as $priorVersion) {
            $q = $p->prepare('SELECT checksum,state FROM schema_migrations WHERE version=?');
            $q->execute([$priorVersion]);
            $prior = $q->fetch(PDO::FETCH_ASSOC);
            if (!$prior || $prior['state'] !== 'applied'
                || !hash_equals((string)$prior['checksum'], hash_file('sha256', __DIR__ . '/migration_' . $priorVersion . '.php'))) {
                throw new RuntimeException('Trusted travel migration dependency is missing or changed.');
            }
        }
        $q = $p->prepare('SELECT * FROM schema_migrations WHERE version=?');
        $q->execute([$version]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $tblExists = (int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_accountability_incidents'")->fetchColumn();
        if ($row) {
            $ddl = $tblExists === 1 ? preg_replace('/ AUTO_INCREMENT=\d+/', '', (string)$p->query('SHOW CREATE TABLE booking_accountability_incidents')->fetch(PDO::FETCH_NUM)[1]) : '';
            $trusted = json_decode((string)$row['completed_steps'], true)['booking_accountability_incidents'] ?? null;
            if ($row['state'] !== 'applied' || !hash_equals((string)$row['checksum'], $checksum)
                || !is_string($trusted) || !hash_equals($trusted, hash('sha256', $ddl))) {
                throw new RuntimeException('Accountability migration checksum or schema drift detected.');
            }
            return;
        }
        if ($tblExists > 0) {
            throw new RuntimeException('Untracked booking_accountability_incidents table exists.');
        }
        $p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
            ->execute([$version, $checksum]);
        $p->exec("CREATE TABLE booking_accountability_incidents (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            booking_id INT(11) NOT NULL,
            user_id INT(11) NOT NULL,
            user_role ENUM('customer','worker') NOT NULL,
            reported_by_id INT(11) NOT NULL,
            reported_by_role ENUM('customer','worker','system') NOT NULL,
            incident_type ENUM('late_cancellation','customer_no_show','worker_no_show','false_arrival') NOT NULL,
            status ENUM('reported','disputed','confirmed_qualifying','justified_excluded','dismissed') NOT NULL DEFAULT 'reported',
            dedupe_key VARCHAR(120) NOT NULL,
            reason TEXT NOT NULL,
            evidence_summary TEXT NULL,
            dispute_text TEXT NULL,
            disputed_at DATETIME NULL,
            admin_id INT(11) NULL,
            admin_notes TEXT NULL,
            resolved_at DATETIME NULL,
            rolling_30d_count TINYINT UNSIGNED NULL,
            threshold_action ENUM('none','reminder','warning','admin_review','case_updated') NOT NULL DEFAULT 'none',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_5a_incident_dedupe (dedupe_key),
            KEY idx_5a_booking (booking_id, status),
            KEY idx_5a_user_rolling (user_id, status, created_at),
            CONSTRAINT fk_5a_inc_booking FOREIGN KEY (booking_id) REFERENCES bookings(id),
            CONSTRAINT fk_5a_inc_user FOREIGN KEY (user_id) REFERENCES users(id),
            CONSTRAINT fk_5a_inc_reporter FOREIGN KEY (reported_by_id) REFERENCES users(id),
            CONSTRAINT ck_5a_incident_state CHECK (
                CHAR_LENGTH(TRIM(reason)) >= 5
                AND (disputed_at IS NULL OR (dispute_text IS NOT NULL AND CHAR_LENGTH(TRIM(dispute_text)) >= 5))
                AND (status <> 'confirmed_qualifying' OR resolved_at IS NOT NULL)
                AND (status NOT IN ('justified_excluded','dismissed') OR resolved_at IS NOT NULL)
            )
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ddl = preg_replace('/ AUTO_INCREMENT=\d+/', '', (string)$p->query('SHOW CREATE TABLE booking_accountability_incidents')->fetch(PDO::FETCH_NUM)[1]);
        $steps = json_encode(['booking_accountability_incidents' => hash('sha256', $ddl)], JSON_THROW_ON_ERROR);
        $p->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=NOW(),last_error=NULL WHERE version=?")
            ->execute([$steps, $version]);
    } finally {
        $q = $p->prepare('SELECT RELEASE_LOCK(?)');
        $q->execute(['phase4a:skilledworker_backupdb_test']);
    }
}
