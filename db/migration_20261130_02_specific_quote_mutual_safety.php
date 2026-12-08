<?php
declare(strict_types=1);
require_once __DIR__ . '/migration_20261130_01_specific_quote_mutual_arrival.php';

/** Mutual safety acknowledgment and work-start gate on travel authorizations. Test target only. */
function migrateSpecificQuoteMutualSafety(PDO $p): void {
    if ($p->inTransaction() || $p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
        throw new RuntimeException('Mutual safety migration is restricted to the isolated test database on port 3307.');
    }
    $version = '20261130_02_specific_quote_mutual_safety';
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
        ] as $priorVersion) {
            $q = $p->prepare('SELECT checksum,state,completed_steps FROM schema_migrations WHERE version=?');
            $q->execute([$priorVersion]);
            $prior = $q->fetch(PDO::FETCH_ASSOC);
            if (!$prior || $prior['state'] !== 'applied'
                || !hash_equals((string)$prior['checksum'], hash_file('sha256', __DIR__ . '/migration_' . $priorVersion . '.php'))) {
                throw new RuntimeException('Trusted travel migration dependency is missing or changed.');
            }
            if ($priorVersion === '20261130_01_specific_quote_mutual_arrival') {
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
                throw new RuntimeException('Mutual safety migration checksum or schema drift detected.');
            }
            return;
        }
        if (!is_string($expectedPrior) || !hash_equals($expectedPrior, $fingerprint)) {
            throw new RuntimeException('Mutual arrival schema drift detected before mutual safety migration.');
        }
        $p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
            ->execute([$version, $checksum]);
        $p->exec("ALTER TABLE booking_travel_authorizations
            ADD customer_safety_acknowledged_at DATETIME NULL,
            ADD customer_safety_recipient_checked TINYINT(1) NOT NULL DEFAULT 0,
            ADD worker_safety_acknowledged_at DATETIME NULL,
            ADD safety_verified_at DATETIME NULL,
            ADD work_started_at DATETIME NULL,
            ADD CONSTRAINT ck_4c_mutual_safety CHECK (
                customer_safety_recipient_checked IN (0,1)
                AND (customer_safety_acknowledged_at IS NULL OR (arrival_verified_at IS NOT NULL AND customer_safety_acknowledged_at>=arrival_verified_at))
                AND (worker_safety_acknowledged_at IS NULL OR (arrival_verified_at IS NOT NULL AND worker_safety_acknowledged_at>=arrival_verified_at))
                AND (safety_verified_at IS NULL OR (customer_safety_acknowledged_at IS NOT NULL
                    AND worker_safety_acknowledged_at IS NOT NULL AND safety_verified_at>=customer_safety_acknowledged_at
                    AND safety_verified_at>=worker_safety_acknowledged_at))
                AND (work_started_at IS NULL OR (safety_verified_at IS NOT NULL AND work_started_at>=safety_verified_at))
            )");
        $steps = json_encode(['booking_travel_authorizations' => phase4aTravelDdlFingerprint($p)], JSON_THROW_ON_ERROR);
        $p->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=NOW(),last_error=NULL WHERE version=?")
            ->execute([$steps, $version]);
    } finally {
        $q = $p->prepare('SELECT RELEASE_LOCK(?)');
        $q->execute(['phase4a:skilledworker_backupdb_test']);
    }
}
