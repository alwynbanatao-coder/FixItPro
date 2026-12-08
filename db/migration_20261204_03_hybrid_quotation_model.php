<?php
declare(strict_types=1);

require_once __DIR__ . '/phasec_migration_authorization.php';

function phaseBHybridQuotationDdl(): array {
    return [
        'booking_quotation_items' => <<<'SQL'
ALTER TABLE booking_quotation_items
 ADD pricing_method ENUM('unit_based','fixed') NULL
SQL,
        'booking_quotation_services' => <<<'SQL'
ALTER TABLE booking_quotation_services
 ADD requested_quantity DECIMAL(10,3) NULL,
 ADD included_work_snapshot TEXT NULL,
 ADD scope_limitations_snapshot TEXT NULL,
 ADD scope_note TEXT NULL
SQL,
    ];
}

function phaseBHybridSchemaMatches(PDO $pdo): bool {
    $expected = [
        'booking_quotation_items' => [
            'pricing_method' => ['enum(\'unit_based\',\'fixed\')', 'YES'],
        ],
        'booking_quotation_services' => [
            'requested_quantity' => ['decimal(10,3)', 'YES'],
            'included_work_snapshot' => ['text', 'YES'],
            'scope_limitations_snapshot' => ['text', 'YES'],
            'scope_note' => ['text', 'YES'],
        ],
    ];
    foreach ($expected as $table => $columns) {
        $query = $pdo->prepare("SELECT COLUMN_NAME,LOWER(COLUMN_TYPE) AS column_type,IS_NULLABLE
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
        $query->execute([$table]);
        $actual = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $actual[(string)$row['COLUMN_NAME']] = [(string)$row['column_type'], (string)$row['IS_NULLABLE']];
        }
        foreach ($columns as $name => $definition) {
            if (($actual[$name] ?? null) !== $definition) {
                return false;
            }
        }
    }
    $invalidMethods = (int)$pdo->query("SELECT COUNT(*) FROM booking_quotation_items
        WHERE pricing_method IS NOT NULL AND pricing_method NOT IN ('unit_based','fixed')")->fetchColumn();
    return $invalidMethods === 0;
}

function phaseBRequireCatalogPrerequisites(PDO $pdo): void {
    $expected = [
        '20261204_01_approved_service_catalog' => '0ae4e65385769a3ac83683084dae75ceef039b9966575d0197f74020b272aa4d',
        '20261204_02_general_cleaning_qualification_mapping' => 'f4f6c3e2180742028eeba9aee588c5ff653dc3c5cda186288ce98f1aaa5c952e',
    ];
    foreach ($expected as $version => $previousChecksum) {
        $q = $pdo->prepare('SELECT checksum,state FROM schema_migrations WHERE version=?');
        $q->execute([$version]);
        $record = $q->fetch(PDO::FETCH_ASSOC);
        $file = __DIR__ . '/migration_' . substr($version, 0, 8) . '_' . substr($version, 9) . '.php';
        $currentChecksum = is_file($file) ? hash_file('sha256', $file) : false;
        if (!$record || $record['state'] !== 'applied'
            || (!hash_equals((string)$record['checksum'], (string)$currentChecksum)
                && !hash_equals((string)$record['checksum'], $previousChecksum))) {
            throw new RuntimeException('Verified catalog and qualification migrations must be applied before hybrid quotations.');
        }
    }
}

function migrateHybridQuotationModel(PDO $pdo, string $target): void {
    if (!phaseCMigrationTargetAuthorized($pdo, $target, ['skilledworker_backupdb_test', 'fixitpro_phasec_migration_rehearsal_test', 'fixitpro_phasec_legacy_rehearsal_test', 'fixitpro_phasec_legacy_final_test'])) {
        throw new RuntimeException('Unauthorized Phase B migration target.');
    }
    phaseBRequireCatalogPrerequisites($pdo);

    $version = '20261204_03_hybrid_quotation_model';
    $checksum = hash_file('sha256', __FILE__);
    $previousChecksum = 'e9e3cf1e771483f09bf9d953931f555618d6031f7f1dbfd291bfd5f5ebf86f83';
    $lockName = 'phaseB_hybrid_quotation_test';
    $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) {
        throw new RuntimeException('Phase B quotation migration is already running.');
    }

    $tracked = false;
    try {
        $ledger = $pdo->prepare('SELECT * FROM schema_migrations WHERE version=?');
        $ledger->execute([$version]);
        $record = $ledger->fetch(PDO::FETCH_ASSOC);
        if ($record && !hash_equals((string)$record['checksum'], $checksum)
            && !hash_equals((string)$record['checksum'], $previousChecksum)) {
            throw new RuntimeException('Phase B migration checksum mismatch.');
        }

        $columns = [
            'booking_quotation_items' => ['pricing_method'],
            'booking_quotation_services' => ['requested_quantity', 'included_work_snapshot', 'scope_limitations_snapshot', 'scope_note'],
        ];
        $present = [];
        foreach ($columns as $table => $names) {
            $marks = implode(',', array_fill(0, count($names), '?'));
            $query = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME IN ($marks)");
            $query->execute(array_merge([$table], $names));
            $present[$table] = (int)$query->fetchColumn();
        }
        $anyPresent = array_sum($present) > 0;
        $schemaMatches = phaseBHybridSchemaMatches($pdo);
        $allPresent = $present['booking_quotation_items'] === 1 && $present['booking_quotation_services'] === 4;
        if (!$schemaMatches && ($anyPresent || ($record && $record['state'] === 'applied'))) {
            throw new RuntimeException('Untracked or applied Phase B quotation schema is partial or inconsistent.');
        }
        if (!$record && $anyPresent && !$allPresent) {
            throw new RuntimeException('Partial untracked Phase B quotation columns exist; manual reconciliation is required.');
        }
        if ($record && $record['state'] === 'applied' && !$allPresent) {
            throw new RuntimeException('Applied Phase B quotation schema is incomplete.');
        }
        if (!$record) {
            $pdo->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
                ->execute([$version, $checksum]);
            $tracked = true;
        } else {
            $tracked = true;
        }

        foreach (phaseBHybridQuotationDdl() as $table => $ddl) {
            $expected = count($columns[$table]);
            if ($present[$table] === 0) {
                $pdo->exec($ddl);
            } elseif ($present[$table] !== $expected) {
                throw new RuntimeException('Partial Phase B quotation schema detected; reconcile explicitly.');
            }
        }
        if (!phaseBHybridSchemaMatches($pdo)) {
            throw new RuntimeException('Phase B quotation columns or data failed post-migration verification.');
        }

        $signatures = [];
        foreach (array_keys($columns) as $table) {
            $ddl = preg_replace('/ AUTO_INCREMENT=\d+/', '', $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1]);
            $signatures[$table] = hash('sha256', $ddl);
        }
        if ($record && $record['state'] === 'applied') {
            $previous = json_decode((string)$record['completed_steps'], true, 512, JSON_THROW_ON_ERROR);
            if ($previous !== $signatures) {
                throw new RuntimeException('Applied Phase B quotation table definition changed.');
            }
        }
        $pdo->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=COALESCE(applied_at,NOW()),last_error=NULL WHERE version=?")
            ->execute([json_encode($signatures, JSON_THROW_ON_ERROR), $version]);
    } catch (Throwable $e) {
        if ($tracked) {
            $pdo->prepare("UPDATE schema_migrations SET state='failed',last_error=? WHERE version=? AND checksum=?")
                ->execute([substr($e->getMessage(), 0, 1500), $version, $checksum]);
        }
        throw $e;
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}
