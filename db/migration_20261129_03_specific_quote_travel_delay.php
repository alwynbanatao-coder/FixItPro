<?php
declare(strict_types=1);
require_once __DIR__ . '/migration_20261129_02_specific_quote_travel_integrity.php';

/** Persist worker-reported ETA without changing the original agreed travel duration. */
function migrateSpecificQuoteTravelDelay(PDO $p): void {
    if ($p->inTransaction() || $p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
        throw new RuntimeException('Travel delay migration is restricted to the isolated test database on port 3307.');
    }
    $version = '20261129_03_specific_quote_travel_delay';
    $checksum = hash_file('sha256', __FILE__);
    $lock = $p->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute(['phase4a:skilledworker_backupdb_test']);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Migration lock unavailable.');
    try {
        foreach (['20261129_01_specific_quote_travel_auth', '20261129_02_specific_quote_travel_integrity'] as $priorVersion) {
            $q = $p->prepare('SELECT checksum,state FROM schema_migrations WHERE version=?');
            $q->execute([$priorVersion]);
            $prior = $q->fetch(PDO::FETCH_ASSOC);
            $file = __DIR__ . '/migration_' . $priorVersion . '.php';
            if (!$prior || $prior['state'] !== 'applied' || !hash_equals((string)$prior['checksum'], hash_file('sha256', $file))) {
                throw new RuntimeException('Trusted Phase 4A migration dependency is missing or changed.');
            }
        }
        $q = $p->prepare('SELECT * FROM schema_migrations WHERE version=?');
        $q->execute([$version]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if ($row['state'] !== 'applied' || !hash_equals((string)$row['checksum'], $checksum)) {
                throw new RuntimeException('Travel delay migration state or checksum mismatch.');
            }
            $steps = json_decode((string)$row['completed_steps'], true);
            $trusted = $steps['booking_travel_authorizations'] ?? null;
            if (!is_string($trusted) || !hash_equals($trusted, phase4aTravelDdlFingerprint($p))) {
                throw new RuntimeException('Travel delay schema drift detected.');
            }
            return;
        }
        $p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
            ->execute([$version, $checksum]);
        $p->exec("ALTER TABLE booking_travel_authorizations
            ADD reported_expected_arrival_at DATETIME NULL,
            ADD eta_updated_at DATETIME NULL,
            ADD delay_notified_at DATETIME NULL,
            ADD CONSTRAINT ck_4a_delay_report CHECK (
                (reported_expected_arrival_at IS NULL AND eta_updated_at IS NULL AND delay_notified_at IS NULL)
                OR (reported_expected_arrival_at IS NOT NULL AND eta_updated_at IS NOT NULL
                    AND departed_at IS NOT NULL AND reported_expected_arrival_at >= eta_updated_at
                    AND (delay_notified_at IS NULL OR delay_notified_at >= departed_at))
            )");
        $steps = json_encode(['booking_travel_authorizations' => phase4aTravelDdlFingerprint($p)], JSON_THROW_ON_ERROR);
        $p->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=NOW(),last_error=NULL WHERE version=?")
            ->execute([$steps, $version]);
    } finally {
        $release = $p->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute(['phase4a:skilledworker_backupdb_test']);
    }
}
