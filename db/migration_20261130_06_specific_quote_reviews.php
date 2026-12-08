<?php
declare(strict_types=1);
require_once __DIR__ . '/migration_20261130_05_specific_quote_settlement.php';

/** Phase 5C dual-blind two-way ratings and reviews on reviews table. Test target only. */
function migrateSpecificQuoteReviews(PDO $p): void {
    if ($p->inTransaction() || $p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
        throw new RuntimeException('Reviews migration is restricted to the isolated test database on port 3307.');
    }
    $version = '20261130_06_specific_quote_reviews';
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
            '20261130_05_specific_quote_settlement',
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
        $colExists = (int)$p->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reviews' AND COLUMN_NAME='reviewer_role'")->fetchColumn();
        if ($row) {
            $ddl = preg_replace('/ AUTO_INCREMENT=\d+/', '', (string)$p->query('SHOW CREATE TABLE reviews')->fetch(PDO::FETCH_NUM)[1]);
            $trusted = json_decode((string)$row['completed_steps'], true)['reviews'] ?? null;
            if ($row['state'] !== 'applied' || !hash_equals((string)$row['checksum'], $checksum)
                || $colExists !== 1 || !is_string($trusted) || !hash_equals($trusted, hash('sha256', $ddl))) {
                throw new RuntimeException('Reviews migration checksum or schema drift detected.');
            }
            return;
        }
        if ($colExists > 0) {
            throw new RuntimeException('Untracked Phase 5C columns already exist on reviews.');
        }
        $p->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
            ->execute([$version, $checksum]);
        $p->exec("ALTER TABLE reviews
            ADD reviewer_role ENUM('customer','worker') NOT NULL DEFAULT 'customer' AFTER worker_id,
            ADD is_published TINYINT(1) NOT NULL DEFAULT 1 AFTER is_hidden,
            ADD review_deadline_at DATETIME NULL AFTER is_published,
            ADD published_at DATETIME NULL AFTER review_deadline_at,
            ADD edited_at DATETIME NULL AFTER published_at,
            DROP INDEX booking_id,
            ADD UNIQUE KEY uq_5c_booking_reviewer (booking_id, reviewer_role),
            ADD KEY idx_5c_worker_pub (worker_id, reviewer_role, is_published, is_hidden),
            ADD KEY idx_5c_deadline (is_published, review_deadline_at),
            ADD CONSTRAINT ck_5c_review_pub CHECK ((is_published = 0 AND published_at IS NULL) OR is_published = 1)");
        $ddl = preg_replace('/ AUTO_INCREMENT=\d+/', '', (string)$p->query('SHOW CREATE TABLE reviews')->fetch(PDO::FETCH_NUM)[1]);
        $steps = json_encode(['reviews' => hash('sha256', $ddl)], JSON_THROW_ON_ERROR);
        $p->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=NOW(),last_error=NULL WHERE version=?")
            ->execute([$steps, $version]);
    } finally {
        $q = $p->prepare('SELECT RELEASE_LOCK(?)');
        $q->execute(['phase4a:skilledworker_backupdb_test']);
    }
}
