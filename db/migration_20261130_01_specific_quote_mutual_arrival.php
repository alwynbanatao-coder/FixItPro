<?php
declare(strict_types=1);
require_once __DIR__ . '/migration_20261129_03_specific_quote_travel_delay.php';

/** Independent arrival evidence on the existing travel authorization. Test target only. */
function migrateSpecificQuoteMutualArrival(PDO $p): void {
    if ($p->inTransaction() || $p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
        throw new RuntimeException('Mutual arrival migration is restricted to the isolated test database on port 3307.');
    }
    $version = '20261130_01_specific_quote_mutual_arrival';
    $checksum = hash_file('sha256', __FILE__);
    $q = $p->prepare('SELECT GET_LOCK(?,0)');
    $q->execute(['phase4a:skilledworker_backupdb_test']);
    if ((int)$q->fetchColumn() !== 1) throw new RuntimeException('Migration lock unavailable.');
    try {
        foreach (['20261129_01_specific_quote_travel_auth', '20261129_02_specific_quote_travel_integrity', '20261129_03_specific_quote_travel_delay'] as $priorVersion) {
            $q = $p->prepare('SELECT checksum,state,completed_steps FROM schema_migrations WHERE version=?');
            $q->execute([$priorVersion]);
            $prior = $q->fetch(PDO::FETCH_ASSOC);
            if (!$prior || $prior['state'] !== 'applied'
                || !hash_equals((string)$prior['checksum'], hash_file('sha256', __DIR__ . '/migration_' . $priorVersion . '.php'))) {
                throw new RuntimeException('Trusted travel migration dependency is missing or changed.');
            }
            if ($priorVersion === '20261129_03_specific_quote_travel_delay') {
                $trusted = json_decode((string)$prior['completed_steps'], true)['booking_travel_authorizations'] ?? null;
                $expectedPrior = $trusted;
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
                throw new RuntimeException('Mutual arrival migration checksum or schema drift detected.');
            }
            return;
        }
        if (!is_string($expectedPrior) || !hash_equals($expectedPrior, $fingerprint)) {
            throw new RuntimeException('Travel delay schema drift detected before mutual arrival migration.');
        }
        $p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
            ->execute([$version, $checksum]);
        $p->exec("ALTER TABLE booking_travel_authorizations
            ADD worker_arrival_confirmed_at DATETIME NULL,
            ADD worker_arrival_method ENUM('gps','manual') NULL,
            ADD worker_arrival_reason VARCHAR(1000) NULL,
            ADD worker_gps_failure VARCHAR(2000) NULL,
            ADD worker_fix_lat DECIMAL(10,8) NULL,
            ADD worker_fix_lng DECIMAL(11,8) NULL,
            ADD worker_fix_accuracy_m DECIMAL(8,2) NULL,
            ADD worker_fix_distance_m DECIMAL(10,2) NULL,
            ADD worker_fix_timestamp_ms BIGINT NULL,
            ADD customer_arrival_confirmed_at DATETIME NULL,
            ADD arrival_verified_at DATETIME NULL,
            ADD CONSTRAINT ck_4b_worker_arrival CHECK (
                (worker_arrival_confirmed_at IS NULL AND worker_arrival_method IS NULL AND worker_arrival_reason IS NULL
                 AND worker_gps_failure IS NULL AND worker_fix_lat IS NULL AND worker_fix_lng IS NULL
                 AND worker_fix_accuracy_m IS NULL AND worker_fix_distance_m IS NULL AND worker_fix_timestamp_ms IS NULL)
                OR (worker_arrival_confirmed_at IS NOT NULL AND departed_at IS NOT NULL AND worker_arrival_confirmed_at >= departed_at
                    AND worker_arrival_method IS NOT NULL
                    AND ((worker_arrival_method='gps' AND worker_arrival_reason IS NULL AND worker_gps_failure IS NULL
                          AND worker_fix_lat IS NOT NULL AND worker_fix_lng IS NOT NULL
                          AND worker_fix_lat BETWEEN -90 AND 90 AND worker_fix_lng BETWEEN -180 AND 180
                          AND worker_fix_accuracy_m IS NOT NULL AND worker_fix_accuracy_m>0
                          AND worker_fix_distance_m IS NOT NULL AND worker_fix_distance_m>=0
                          AND worker_fix_timestamp_ms IS NOT NULL AND worker_fix_timestamp_ms>=departed_at_ms)
                     OR (worker_arrival_method='manual' AND worker_arrival_reason IS NOT NULL
                          AND worker_gps_failure IS NOT NULL AND CHAR_LENGTH(TRIM(worker_arrival_reason))>=10
                          AND CHAR_LENGTH(TRIM(worker_gps_failure))>=5 AND worker_fix_lat IS NULL AND worker_fix_lng IS NULL
                          AND worker_fix_accuracy_m IS NULL AND worker_fix_distance_m IS NULL AND worker_fix_timestamp_ms IS NULL)))
            ),
            ADD CONSTRAINT ck_4b_mutual_arrival CHECK (
                (customer_arrival_confirmed_at IS NULL OR (departed_at IS NOT NULL AND customer_arrival_confirmed_at>=departed_at))
                AND (arrival_verified_at IS NULL OR (worker_arrival_confirmed_at IS NOT NULL
                    AND customer_arrival_confirmed_at IS NOT NULL AND arrival_verified_at>=worker_arrival_confirmed_at
                    AND arrival_verified_at>=customer_arrival_confirmed_at))
            )");
        $steps = json_encode(['booking_travel_authorizations' => phase4aTravelDdlFingerprint($p)], JSON_THROW_ON_ERROR);
        $p->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=NOW(),last_error=NULL WHERE version=?")
            ->execute([$steps, $version]);
    } finally {
        $q = $p->prepare('SELECT RELEASE_LOCK(?)');
        $q->execute(['phase4a:skilledworker_backupdb_test']);
    }
}
