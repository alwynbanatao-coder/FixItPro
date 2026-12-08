<?php
declare(strict_types=1);

require_once __DIR__ . '/phasec_migration_authorization.php';

function partialQuantityCompletionColumns(PDO $pdo): array {
    $rows = $pdo->query("SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_requested_services'
          AND COLUMN_NAME IN ('completion_actual_quantity','completion_completed_scope','completion_incomplete_scope','completion_fixed_labor_adjustment')")
        ->fetchAll(PDO::FETCH_ASSOC);
    $found = [];
    foreach ($rows as $row) {
        $default = $row['COLUMN_DEFAULT'];
        if ($default === 'NULL') {
            $default = null;
        }
        $found[(string)$row['COLUMN_NAME']] = [
            strtolower((string)$row['COLUMN_TYPE']),
            (string)$row['IS_NULLABLE'],
            $default,
        ];
    }
    ksort($found);
    return $found;
}

function partialQuantityCompletionSchemaMatches(array $columns): bool {
    return $columns === [
        'completion_actual_quantity' => ['decimal(10,3)', 'YES', null],
        'completion_completed_scope' => ['text', 'YES', null],
        'completion_fixed_labor_adjustment' => ['decimal(12,2)', 'YES', null],
        'completion_incomplete_scope' => ['text', 'YES', null],
    ];
}

function partialQuantityCompletionRequirePrerequisites(PDO $pdo): void {
    $previousChecksums = [
        '20261204_01_approved_service_catalog' => '0ae4e65385769a3ac83683084dae75ceef039b9966575d0197f74020b272aa4d',
        '20261204_02_general_cleaning_qualification_mapping' => 'f4f6c3e2180742028eeba9aee588c5ff653dc3c5cda186288ce98f1aaa5c952e',
        '20261204_03_hybrid_quotation_model' => 'e9e3cf1e771483f09bf9d953931f555618d6031f7f1dbfd291bfd5f5ebf86f83',
        '20261205_01_flexible_scheduling' => 'afbe530b67b8be2576435e0bafe655afc6d48f8a9766fa351b648b2b96024f17',
    ];
    foreach ($previousChecksums as $version => $previousChecksum) {
        $q = $pdo->prepare('SELECT checksum,state FROM schema_migrations WHERE version=?');
        $q->execute([$version]);
        $record = $q->fetch(PDO::FETCH_ASSOC);
        $file = __DIR__ . '/migration_' . substr($version, 0, 8) . '_' . substr($version, 9) . '.php';
        $currentChecksum = is_file($file) ? hash_file('sha256', $file) : false;
        if (!$record || $record['state'] !== 'applied'
            || (!hash_equals((string)$record['checksum'], (string)$currentChecksum)
                && !hash_equals((string)$record['checksum'], $previousChecksum))) {
            throw new RuntimeException('Catalog, hybrid quotation, and flexible-scheduling migrations must be verified before partial-quantity completion.');
        }
    }
}

function migratePartialQuantityCompletion(PDO $pdo, string $target): void {
    $allowedTargets = ['skilledworker_backupdb_test', 'fixitpro_phasec_migration_rehearsal_test', 'fixitpro_phasec_legacy_rehearsal_test', 'fixitpro_phasec_legacy_final_test'];
    if (!phaseCMigrationTargetAuthorized($pdo, $target, $allowedTargets)) {
        throw new RuntimeException('Unauthorized partial-quantity completion migration target.');
    }
    partialQuantityCompletionRequirePrerequisites($pdo);

    $version = '20261205_02_partial_quantity_completion';
    $checksum = hash_file('sha256', __FILE__);
    $lockName = 'phaseC_partial_quantity:' . $target;
    $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) {
        throw new RuntimeException('Partial-quantity completion migration is already running.');
    }

    $tracked = false;
    try {
        $ledger = $pdo->prepare('SELECT * FROM schema_migrations WHERE version=?');
        $ledger->execute([$version]);
        $record = $ledger->fetch(PDO::FETCH_ASSOC);
        if ($record && !hash_equals((string)$record['checksum'], $checksum)) {
            throw new RuntimeException('Partial-quantity completion migration checksum mismatch.');
        }

        $columns = partialQuantityCompletionColumns($pdo);
        $expectedCount = 4;
        if ($record && $record['state'] === 'applied' && !partialQuantityCompletionSchemaMatches($columns)) {
            throw new RuntimeException('Applied partial-quantity completion schema is incomplete or inconsistent.');
        }
        if (!$record && $columns && !partialQuantityCompletionSchemaMatches($columns)) {
            throw new RuntimeException('Untracked partial-quantity completion columns are partial or inconsistent.');
        }

        if (!$record) {
            $pdo->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at)
                VALUES (?,?,'running','{}',NOW())")->execute([$version, $checksum]);
            $tracked = true;
        } else {
            $tracked = true;
        }

        if (!$columns) {
            $pdo->exec("ALTER TABLE booking_requested_services
                ADD COLUMN completion_actual_quantity DECIMAL(10,3) NULL,
                ADD COLUMN completion_completed_scope TEXT NULL,
                ADD COLUMN completion_incomplete_scope TEXT NULL,
                ADD COLUMN completion_fixed_labor_adjustment DECIMAL(12,2) NULL");
        }

        $columns = partialQuantityCompletionColumns($pdo);
        if (count($columns) !== $expectedCount || !partialQuantityCompletionSchemaMatches($columns)) {
            throw new RuntimeException('Partial-quantity completion columns failed post-migration verification.');
        }
        $signature = hash('sha256', json_encode($columns, JSON_THROW_ON_ERROR));
        if ($record && $record['state'] === 'applied') {
            $previous = json_decode((string)$record['completed_steps'], true, 512, JSON_THROW_ON_ERROR);
            if (($previous['completion_columns'] ?? null) !== $signature) {
                throw new RuntimeException('Applied partial-quantity completion column signature changed.');
            }
        }
        $pdo->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=COALESCE(applied_at,NOW()),last_error=NULL WHERE version=?")
            ->execute([json_encode(['completion_columns' => $signature], JSON_THROW_ON_ERROR), $version]);
    } catch (Throwable $e) {
        if ($tracked) {
            $pdo->prepare("UPDATE schema_migrations SET state='failed',last_error=? WHERE version=? AND checksum=?")
                ->execute([substr($e->getMessage(), 0, 1500), $version, $checksum]);
        }
        throw $e;
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    }
}
