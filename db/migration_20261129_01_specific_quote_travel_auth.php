<?php
declare(strict_types=1);

function phase4aTravelAuthTableDdl(): string {
    return <<<'SQL'
CREATE TABLE booking_travel_authorizations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 booking_id INT(11) NOT NULL,
 quotation_id BIGINT UNSIGNED NOT NULL,
 worker_id INT(11) NOT NULL,
 customer_id INT(11) NOT NULL,
 status ENUM('requested','confirmed','departed','invalidated','withdrawn') NOT NULL DEFAULT 'requested',
 estimated_travel_minutes SMALLINT UNSIGNED NOT NULL,
 request_key CHAR(32) NOT NULL,
 request_fingerprint CHAR(64) NOT NULL,
 schedule_snapshot DATETIME NOT NULL,
 address_snapshot TEXT NOT NULL,
 lat_snapshot DECIMAL(10,8) NULL,
 lng_snapshot DECIMAL(11,8) NULL,
 recipient_readiness_confirmed TINYINT(1) NOT NULL DEFAULT 0,
 requested_at DATETIME NOT NULL,
 confirmed_at DATETIME NULL,
 confirmed_by INT(11) NULL,
 departed_at DATETIME NULL,
 departed_at_ms BIGINT NULL,
 invalidated_at DATETIME NULL,
 invalidated_by INT(11) NULL,
 invalidation_reason VARCHAR(255) NULL,
 withdrawn_at DATETIME NULL,
 withdrawn_by INT(11) NULL,
 withdrawal_reason VARCHAR(500) NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uq_4a_travel_req_key (booking_id, request_key),
 KEY idx_4a_travel_booking_status (booking_id, status, id),
 CONSTRAINT fk_4a_travel_booking FOREIGN KEY (booking_id) REFERENCES bookings(id),
 CONSTRAINT fk_4a_travel_quote FOREIGN KEY (quotation_id, booking_id) REFERENCES booking_quotations(id, booking_id),
 CONSTRAINT fk_4a_travel_worker FOREIGN KEY (worker_id) REFERENCES users(id),
 CONSTRAINT fk_4a_travel_customer FOREIGN KEY (customer_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
}

function migrateSpecificQuoteTravelAuth(PDO $p, string $target, bool $authorizeDevelopment = false): void {
    if (!in_array($target, ['skilledworker_backupdb_test', 'skilledworker_backupdb'], true)
        || ($target === 'skilledworker_backupdb' && !$authorizeDevelopment)
        || $p->query('SELECT DATABASE()')->fetchColumn() !== $target
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307
        || $p->inTransaction()) {
        throw new RuntimeException('Unauthorized migration target.');
    }

    $version = '20261129_01_specific_quote_travel_auth';
    $hash = hash_file('sha256', __FILE__);
    $lock = 'phase4a:' . $target;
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

        $tblExists = (int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_travel_authorizations'")->fetchColumn();
        if (!$r) {
            if ($tblExists > 0) {
                throw new RuntimeException('Untracked booking_travel_authorizations table exists.');
            }
            $p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
                ->execute([$version, $hash]);
        }

        if ($tblExists === 0) {
            $p->exec(phase4aTravelAuthTableDdl());
        }

        $ddl = preg_replace('/ AUTO_INCREMENT=\d+/', '', $p->query('SHOW CREATE TABLE booking_travel_authorizations')->fetch(PDO::FETCH_NUM)[1]);
        $steps = ['booking_travel_authorizations' => hash('sha256', $ddl)];
        $p->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=COALESCE(applied_at,NOW()),last_error=NULL WHERE version=?")
            ->execute([json_encode($steps), $version]);
    } finally {
        $q = $p->prepare('SELECT RELEASE_LOCK(?)');
        $q->execute([$lock]);
    }
}
