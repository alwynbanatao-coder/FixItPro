<?php
declare(strict_types=1);

/** Add database-enforced active-authorization and transition invariants. */
function phase4aTravelIntegrityDdl(): string {
    return <<<'SQL'
ALTER TABLE booking_travel_authorizations
 ADD active_booking_id INT(11) GENERATED ALWAYS AS (CASE WHEN status IN ('requested','confirmed') THEN booking_id ELSE NULL END) PERSISTENT,
 ADD UNIQUE KEY uq_4a_active_booking (active_booking_id),
 ADD CONSTRAINT ck_4a_eta CHECK (estimated_travel_minutes BETWEEN 1 AND 240 AND recipient_readiness_confirmed IN (0,1)),
 ADD CONSTRAINT ck_4a_confirmation_pair CHECK ((confirmed_at IS NULL AND confirmed_by IS NULL) OR (confirmed_at IS NOT NULL AND confirmed_by=customer_id)),
 ADD CONSTRAINT ck_4a_auth_state CHECK (
  (status='requested' AND confirmed_at IS NULL AND departed_at IS NULL AND departed_at_ms IS NULL AND invalidated_at IS NULL AND withdrawn_at IS NULL)
  OR (status='confirmed' AND confirmed_at IS NOT NULL AND departed_at IS NULL AND departed_at_ms IS NULL AND invalidated_at IS NULL AND withdrawn_at IS NULL)
  OR (status='departed' AND confirmed_at IS NOT NULL AND departed_at IS NOT NULL AND departed_at_ms>0 AND departed_at>=confirmed_at AND invalidated_at IS NULL AND withdrawn_at IS NULL)
  OR (status='invalidated' AND invalidated_at IS NOT NULL AND departed_at IS NULL AND departed_at_ms IS NULL AND withdrawn_at IS NULL)
  OR (status='withdrawn' AND withdrawn_at IS NOT NULL AND withdrawn_by IS NOT NULL AND invalidated_at IS NULL
      AND ((departed_at IS NULL AND departed_at_ms IS NULL) OR (departed_at IS NOT NULL AND departed_at_ms>0 AND confirmed_at IS NOT NULL AND withdrawn_at>=departed_at)))
 )
SQL;
}

function phase4aTravelDdlFingerprint(PDO $p): string {
    $ddl = (string)$p->query('SHOW CREATE TABLE booking_travel_authorizations')->fetch(PDO::FETCH_NUM)[1];
    return hash('sha256', preg_replace('/ AUTO_INCREMENT=\d+/', '', $ddl));
}

function migrateSpecificQuoteTravelIntegrity(PDO $p): void {
    if ($p->inTransaction() || $p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
        throw new RuntimeException('Corrective migration is restricted to the isolated test database on port 3307.');
    }
    $version = '20261129_02_specific_quote_travel_integrity';
    $checksum = hash_file('sha256', __FILE__);
    $lockName = 'phase4a:skilledworker_backupdb_test';
    $lock = $p->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Migration lock unavailable.');
    try {
        $prior = $p->prepare('SELECT checksum,state FROM schema_migrations WHERE version=?');
        $prior->execute(['20261129_01_specific_quote_travel_auth']);
        $base = $prior->fetch(PDO::FETCH_ASSOC);
        if (!$base || $base['state'] !== 'applied'
            || !hash_equals((string)$base['checksum'], hash_file('sha256', __DIR__ . '/migration_20261129_01_specific_quote_travel_auth.php'))) {
            throw new RuntimeException('Applied Phase 4A base migration and its original checksum are required.');
        }
        $q = $p->prepare('SELECT * FROM schema_migrations WHERE version=?');
        $q->execute([$version]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if (!hash_equals((string)$row['checksum'], $checksum)) throw new RuntimeException('Corrective migration checksum mismatch.');
            if ($row['state'] === 'applied') {
                $steps = json_decode((string)$row['completed_steps'], true);
                $trusted = $steps['booking_travel_authorizations'] ?? null;
                if (!is_string($trusted) || !hash_equals($trusted, phase4aTravelDdlFingerprint($p))) {
                    throw new RuntimeException('Travel authorization table drift detected.');
                }
                return;
            }
            throw new RuntimeException('Incomplete corrective migration requires manual schema review.');
        }
        $p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
            ->execute([$version, $checksum]);
        $p->exec(phase4aTravelIntegrityDdl());
        $steps = json_encode(['booking_travel_authorizations' => phase4aTravelDdlFingerprint($p)], JSON_THROW_ON_ERROR);
        $p->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=NOW(),last_error=NULL WHERE version=?")
            ->execute([$steps, $version]);
    } finally {
        $release = $p->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}
