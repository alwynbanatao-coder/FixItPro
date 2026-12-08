<?php
declare(strict_types=1);
require_once __DIR__ . '/migration_20261130_02_specific_quote_mutual_safety.php';

/** Per-service completion report and mutual completion confirmation. Test target only. */
function migrateSpecificQuoteMutualCompletion(PDO $p): void {
    if ($p->inTransaction() || $p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
        throw new RuntimeException('Mutual completion migration is restricted to the isolated test database on port 3307.');
    }
    $version = '20261130_03_specific_quote_mutual_completion';
    $checksum = hash_file('sha256', __FILE__);
    $q = $p->prepare('SELECT GET_LOCK(?,0)');
    $q->execute(['phase4a:skilledworker_backupdb_test']);
    if ((int)$q->fetchColumn() !== 1) throw new RuntimeException('Migration lock unavailable.');
    try {
        $expectedPrior = null;
        foreach ([
            '20261129_01_specific_quote_travel_auth',
            '20261129_02_specific_quote_travel_integrity',
            '20261129_03_specific_quote_travel_delay',
            '20261130_01_specific_quote_mutual_arrival',
            '20261130_02_specific_quote_mutual_safety',
        ] as $priorVersion) {
            $q = $p->prepare('SELECT checksum,state,completed_steps FROM schema_migrations WHERE version=?');
            $q->execute([$priorVersion]);
            $prior = $q->fetch(PDO::FETCH_ASSOC);
            if (!$prior || $prior['state'] !== 'applied'
                || !hash_equals((string)$prior['checksum'], hash_file('sha256', __DIR__ . '/migration_' . $priorVersion . '.php'))) {
                throw new RuntimeException('Trusted travel migration dependency is missing or changed.');
            }
            if ($priorVersion === '20261130_02_specific_quote_mutual_safety') {
                $expectedPrior = json_decode((string)$prior['completed_steps'], true)['booking_travel_authorizations'] ?? null;
            }
        }
        $q = $p->prepare('SELECT * FROM schema_migrations WHERE version=?');
        $q->execute([$version]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $fingerprint = phase4aTravelDdlFingerprint($p);
        if ($row) {
            $trusted = json_decode((string)$row['completed_steps'], true)['booking_travel_authorizations'] ?? null;
            if ($row['state'] !== 'applied' || !hash_equals((string)$row['checksum'], $checksum)
                || !is_string($trusted) || !hash_equals($trusted, $fingerprint)) {
                throw new RuntimeException('Mutual completion migration checksum or schema drift detected.');
            }
            return;
        }
        if (!is_string($expectedPrior) || !hash_equals($expectedPrior, $fingerprint)) {
            throw new RuntimeException('Mutual safety schema drift detected before mutual completion migration.');
        }
        $p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
            ->execute([$version, $checksum]);
        $p->exec("ALTER TABLE booking_travel_authorizations
            ADD completion_status ENUM('none','submitted','confirmed','disputed') NOT NULL DEFAULT 'none',
            ADD worker_completion_submitted_at DATETIME NULL,
            ADD worker_completion_notes TEXT NULL,
            ADD worker_completion_evidence VARCHAR(255) NULL,
            ADD customer_completion_confirmed_at DATETIME NULL,
            ADD customer_completion_recipient_checked TINYINT(1) NOT NULL DEFAULT 0,
            ADD customer_completion_disputed_at DATETIME NULL,
            ADD customer_completion_dispute_reason TEXT NULL,
            ADD completion_verified_at DATETIME NULL,
            ADD CONSTRAINT ck_4d_mutual_completion CHECK (
                customer_completion_recipient_checked IN (0,1)
                AND (
                    (completion_status='none' AND worker_completion_submitted_at IS NULL AND worker_completion_notes IS NULL
                     AND worker_completion_evidence IS NULL AND customer_completion_confirmed_at IS NULL
                     AND customer_completion_disputed_at IS NULL AND customer_completion_dispute_reason IS NULL AND completion_verified_at IS NULL)
                    OR (completion_status='submitted' AND work_started_at IS NOT NULL AND worker_completion_submitted_at IS NOT NULL
                        AND worker_completion_submitted_at>=work_started_at AND customer_completion_confirmed_at IS NULL
                        AND customer_completion_disputed_at IS NULL AND completion_verified_at IS NULL)
                    OR (completion_status='confirmed' AND work_started_at IS NOT NULL AND worker_completion_submitted_at IS NOT NULL
                        AND customer_completion_confirmed_at IS NOT NULL AND completion_verified_at IS NOT NULL
                        AND customer_completion_confirmed_at>=worker_completion_submitted_at
                        AND completion_verified_at>=customer_completion_confirmed_at AND customer_completion_disputed_at IS NULL)
                    OR (completion_status='disputed' AND work_started_at IS NOT NULL AND worker_completion_submitted_at IS NOT NULL
                        AND customer_completion_disputed_at IS NOT NULL AND customer_completion_disputed_at>=worker_completion_submitted_at
                        AND customer_completion_dispute_reason IS NOT NULL AND CHAR_LENGTH(TRIM(customer_completion_dispute_reason))>=10
                        AND customer_completion_confirmed_at IS NULL AND completion_verified_at IS NULL)
                )
            )");
        $steps = json_encode(['booking_travel_authorizations' => phase4aTravelDdlFingerprint($p)], JSON_THROW_ON_ERROR);
        $p->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=NOW(),last_error=NULL WHERE version=?")
            ->execute([$steps, $version]);
    } finally {
        $q = $p->prepare('SELECT RELEASE_LOCK(?)');
        $q->execute(['phase4a:skilledworker_backupdb_test']);
    }
}
