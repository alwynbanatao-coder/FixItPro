<?php
declare(strict_types=1);

require_once __DIR__ . '/phasec_migration_authorization.php';

function phaseAApprovedCatalog(): array {
    return [
        ['catalog_2026_plumbing_repair', 1, 'Plumbing Repair', 'Faucets, valves, fittings and general household fixture repairs or replacements.', 'No major plumbing construction; do not duplicate separately quoted leak or toilet repairs.', 'technical_competency', '500.00', '2500.00', 'Job', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_declogging', 1, 'Declogging', 'Clearing accessible sink, toilet and household drain blockages.', 'No septic siphoning or major sewer work.', 'technical_competency', '800.00', '3500.00', 'Job', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_leak_repair', 1, 'Leak Repair', 'Repair of leaking accessible pipes, joints and connections.', 'No major excavation or concealed pipeline reconstruction.', 'technical_competency', '700.00', '4000.00', 'Job', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_toilet_repair_installation', 1, 'Toilet Repair & Installation', 'Flush mechanism repairs, fixture replacement and toilet installation.', 'No new sanitation system construction; applicable authorization must be verified for the work.', 'technical_competency', '700.00', '3500.00', 'Job', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_electrical_repair', 2, 'Electrical Repair', 'Assess and repair household electrical faults.', 'No industrial or high-voltage work; regulated work requires lawful authorization.', 'technical_competency', '600.00', '3500.00', 'Job', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_wiring_installation', 2, 'Wiring Installation', 'Manageable residential wiring installation or replacement.', 'No projects beyond safe individual capacity; applicable supervision and permits must be verified.', 'technical_competency', '3000.00', '25000.00', 'Job', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_outlets_switches', 2, 'Outlets & Switches', 'Install, replace or repair household outlets and switches.', 'No unrelated panel work; one point is one agreed outlet or switch location.', 'technical_competency', '400.00', '1500.00', 'Point', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_lighting_installation', 2, 'Lighting Installation', 'Install or replace residential lighting fixtures.', 'No industrial or large-scale systems; safe access is required.', 'technical_competency', '400.00', '2500.00', 'Fixture', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_general_cleaning', 3, 'General Cleaning', 'Routine sweeping, mopping, dusting and cleaning of agreed rooms, bathrooms and kitchens.', 'No hazardous waste or specialized upholstery cleaning.', 'practical_experience', '900.00', '2500.00', 'Visit', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_deep_cleaning', 3, 'Deep Cleaning', 'Intensive dirt and grease removal, hard-to-reach areas and manageable move-in or move-out cleaning.', 'No major post-construction or hazardous contamination cleanup; no team-sized jobs.', 'practical_experience', '2500.00', '7000.00', 'Visit', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_carpentry_repair', 4, 'Carpentry Repair', 'Minor wooden furniture, cabinet and household woodwork repairs.', 'No structural construction or duplicated door and window charges.', 'technical_competency', '800.00', '4000.00', 'Job', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_door_window_repair', 4, 'Door & Window Repair', 'Repair hinges, handles, locks, alignment and minor door or window frames.', 'No structural opening changes or unsafe glazing work.', 'technical_competency', '600.00', '3500.00', 'Job', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_ceiling_repair', 4, 'Ceiling Repair', 'Minor non-structural ceiling panel repairs and replacement.', 'No structural roof repairs, suspected hazardous materials or unsafe access.', 'technical_competency', '450.00', '1100.00', 'sqm', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_furniture_assembly', 4, 'Furniture Assembly', 'Assemble or disassemble beds, tables, shelves, desks and wardrobes.', 'No custom fabrication or items requiring an additional worker.', 'technical_competency', '500.00', '2500.00', 'Item', 'T1 (Handyman) — benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_interior_painting', 5, 'Interior Painting', 'Indoor painting, repainting and ordinary surface preparation.', 'No structural repairs or hazardous coating removal.', 'technical_competency', '120.00', '250.00', 'sqm', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_exterior_painting', 5, 'Exterior Painting', 'Exterior wall, fence and gate painting with ordinary preparation.', 'No unsafe elevated work; appropriate access and fall protection are required.', 'technical_competency', '150.00', '300.00', 'sqm', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_waterproofing', 5, 'Waterproofing', 'Apply protective coatings to suitable accessible walls, bathrooms and agreed surfaces.', 'No structural water-damage reconstruction or unsafe roof work.', 'technical_competency', '350.00', '900.00', 'sqm', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_aircon_cleaning', 6, 'Aircon Cleaning', 'Clean domestic window or split-type filters, coils and drainage; chemical wash only when agreed and qualified.', 'No unrelated repair; equipment type must match verified competency.', 'technical_competency', '500.00', '1800.00', 'Unit', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_aircon_repair', 6, 'Aircon Repair', 'Diagnose and repair domestic cooling, leakage and component faults; refrigerant work only when needed and authorized.', 'No industrial or commercial systems and no unauthorized refrigerant work.', 'technical_competency', '800.00', '5000.00', 'Job', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_aircon_installation', 6, 'Aircon Installation', 'Install domestic window or split-type equipment with suitable mounting and connections.', 'No commercial systems, unsafe lifting or unauthorized electrical modifications.', 'technical_competency', '2500.00', '8000.00', 'Unit', 'T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_refrigerator_repair', 6, 'Refrigerator Repair', 'Diagnose and repair domestic cooling, freezer, thermostat and component faults.', 'No commercial or industrial refrigeration; refrigerant and electrical requirements apply.', 'technical_competency', '800.00', '5000.00', 'Job', 'T1 (Appliance Repair) — benchmark cited by the owner-approved guide; local labor-only validation pending.'],
        ['catalog_2026_garden_lawn_maintenance', 7, 'Garden & Lawn Maintenance', 'Grass cutting, weeding, small plant pruning, hedge trimming and garden-bed maintenance.', 'No large tree removal or major land clearing.', 'practical_experience', '300.00', '1200.00', 'Job', 'G1 — Workermo gardening benchmarks; project-adapted range, not a verified Bacolod labor rate.'],
        ['catalog_2026_full_yard_cleanup', 7, 'Full Yard Cleanup', 'Remove overgrowth, leaves and ordinary garden debris.', 'No hazardous waste, major land clearing or unsafe work.', 'practical_experience', '1000.00', '2000.00', 'Job', 'G1 — Workermo gardening benchmarks; project-adapted range, not a verified Bacolod labor rate.'],
        ['catalog_2026_moving_assistance', 8, 'Moving Assistance', 'Carry household items and furniture, rearrange furniture, and assist with loading or unloading.', 'No vehicle supply, transportation or items beyond safe individual lifting capacity.', 'practical_experience', '500.00', '1500.00', 'Job', 'M1 — Kahon packing and moving labor benchmark; project estimate, not a provider fixed-rate quote.'],
        ['catalog_2026_packing_unpacking_assistance', 8, 'Packing & Unpacking Assistance', 'Pack, label, organize and unpack household belongings.', 'No transport or hazardous materials.', 'practical_experience', '500.00', '1000.00', 'Job', 'M1 — Kahon packing and moving labor benchmark; project estimate, not a provider fixed-rate quote.'],
    ];
}

function phaseAOldCatalogCategories(): array {
    return [
        'general_house_cleaning' => 3,
        'bathroom_cleaning' => 3,
        'kitchen_cleaning' => 3,
        'deep_house_cleaning' => 3,
        'grass_cutting' => 7,
        'general_garden_maintenance' => 7,
        'small_plant_pruning' => 7,
        'garden_debris_collection' => 7,
        'furniture_moving_assistance' => 8,
        'household_loading_unloading' => 8,
        'household_packing_assistance' => 8,
        'furniture_assembly' => 4,
        'cabinet_repair' => 4,
        'door_adjustment_minor_repair' => 4,
        'minor_furniture_repair' => 4,
        'interior_wall_painting' => 5,
        'interior_wall_repainting' => 5,
        'minor_surface_preparation' => 5,
        'window_aircon_cleaning' => 6,
        'split_aircon_cleaning' => 6,
        'routine_aircon_maintenance' => 6,
        'faucet_replacement' => 1,
        'drain_unclogging' => 1,
        'toilet_fixture_repair' => 1,
        'minor_accessible_pipe_repair' => 1,
        'light_fixture_replacement' => 2,
        'electrical_outlet_replacement' => 2,
        'light_switch_replacement' => 2,
    ];
}

function phaseAIndexDefinitions(PDO $pdo): array {
    $q = $pdo->query("SELECT INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='service_catalog'
          AND INDEX_NAME IN ('uq_service_category_name','uq_service_category_name_bookable')
        ORDER BY INDEX_NAME,SEQ_IN_INDEX");
    $indexes = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = (string)$row['INDEX_NAME'];
        $indexes[$name]['unique'] = (int)$row['NON_UNIQUE'] === 0;
        $indexes[$name]['columns'][] = (string)$row['COLUMN_NAME'];
    }
    return $indexes;
}

function phaseAColumn(PDO $pdo): ?array {
    $q = $pdo->query("SELECT COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='service_catalog'
          AND COLUMN_NAME='available_for_new_bookings'");
    $column = $q->fetch(PDO::FETCH_ASSOC);
    return $column ?: null;
}

function phaseACategoryRows(PDO $pdo): array {
    return $pdo->query('SELECT id,name FROM categories ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
}

function phaseACurrentCatalogMatches(PDO $pdo, array $catalog): bool {
    $rows = $pdo->query("SELECT service_code,category_id,name,description,scope_limitations,qualification_class,
            is_active,available_for_new_bookings,authorization_validation_status,reference_price_lower,
            reference_price_upper,reference_price_unit,reference_currency,reference_status,reference_source,
            reference_source_url,reference_researched_at,reference_validated_at,reference_validation_notes
        FROM service_catalog WHERE service_code LIKE 'catalog_2026_%' ORDER BY service_code")->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== count($catalog)) {
        return false;
    }
    $actual = [];
    foreach ($rows as $row) {
        $actual[$row['service_code']] = $row;
    }
    foreach ($catalog as $service) {
        [$code,$categoryId,$name,$description,$scope,$qualification,$lower,$upper,$unit,$source] = $service;
        $row = $actual[$code] ?? null;
        if (!$row
            || (int)$row['category_id'] !== $categoryId
            || $row['name'] !== $name
            || $row['description'] !== $description
            || $row['scope_limitations'] !== $scope
            || $row['qualification_class'] !== $qualification
            || (int)$row['is_active'] !== 1
            || (int)$row['available_for_new_bookings'] !== 1
            || $row['authorization_validation_status'] !== 'not_required'
            || number_format((float)$row['reference_price_lower'], 2, '.', '') !== $lower
            || number_format((float)$row['reference_price_upper'], 2, '.', '') !== $upper
            || $row['reference_price_unit'] !== $unit
            || $row['reference_currency'] !== 'PHP'
            || $row['reference_status'] !== 'preliminary_unvalidated'
            || $row['reference_source'] !== $source
            || $row['reference_source_url'] !== null
            || $row['reference_researched_at'] !== '2026-12-03'
            || $row['reference_validated_at'] !== null
            || $row['reference_validation_notes'] !== null) {
            return false;
        }
    }
    return true;
}

function applyPhaseAApprovedServiceCatalog(PDO $pdo): string {
    if ($pdo->inTransaction()) {
        throw new RuntimeException('Do not run the Phase A DDL migration inside a transaction.');
    }
    $identity = $pdo->query('SELECT DATABASE() db,@@port port')->fetch(PDO::FETCH_ASSOC);
    $target = getenv('DB_NAME');
    $isolatedTargets = ['skilledworker_backupdb_test', 'fixitpro_phasec_migration_rehearsal_test', 'fixitpro_phasec_legacy_rehearsal_test', 'fixitpro_phasec_legacy_final_test'];
    if (!is_string($target) || !phaseCMigrationTargetAuthorized($pdo, $target, $isolatedTargets)) {
        throw new RuntimeException('Phase A catalog migration requires an isolated test target or the explicit CLI deployment approval for skilledworker_backupdb:3307.');
    }

    $table = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='schema_migrations' AND TABLE_TYPE='BASE TABLE'")->fetchColumn();
    if (!(int)$table) {
        $pdo->exec("CREATE TABLE schema_migrations (
            version varchar(100) NOT NULL PRIMARY KEY, checksum char(64) NOT NULL,
            state enum('running','failed','applied') NOT NULL,
            completed_steps longtext NOT NULL, last_error text DEFAULT NULL,
            started_at datetime NOT NULL, applied_at datetime DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    $lockName = 'catalog_phase_a:' . (string)$identity['db'];
    $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) {
        throw new RuntimeException('Another catalog migration is running.');
    }

    $version = '20261204_01_approved_service_catalog';
    $checksum = hash_file('sha256', __FILE__);
    $previousChecksum = '0ae4e65385769a3ac83683084dae75ceef039b9966575d0197f74020b272aa4d';
    $recorded = false;
    $wasApplied = false;
    try {
        $find = $pdo->prepare('SELECT * FROM schema_migrations WHERE version=?');
        $find->execute([$version]);
        $record = $find->fetch(PDO::FETCH_ASSOC);
        if ($record) {
            if (!hash_equals((string)$record['checksum'], $checksum)
                && !hash_equals((string)$record['checksum'], $previousChecksum)) {
                throw new RuntimeException('Phase A migration checksum changed; refusing a silent revision.');
            }
            $wasApplied = $record['state'] === 'applied';
            $steps = json_decode((string)$record['completed_steps'], true, 512, JSON_THROW_ON_ERROR);
        } else {
            $steps = [];
            $pdo->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at)
                VALUES (?,?,'running','{}',NOW())")->execute([$version,$checksum]);
        }
        $recorded = true;

        $column = phaseAColumn($pdo);
        if ($column === null) {
            if ($wasApplied) {
                throw new RuntimeException('Applied Phase A catalog column is missing; manual reconciliation is required.');
            }
            $pdo->exec("ALTER TABLE service_catalog
                ADD COLUMN available_for_new_bookings TINYINT(1) NOT NULL DEFAULT 0
                CHECK (available_for_new_bookings IN (0,1)) AFTER is_active");
            $column = phaseAColumn($pdo);
        }
        if (!$column || stripos((string)$column['COLUMN_TYPE'], 'tinyint') !== 0
            || $column['IS_NULLABLE'] !== 'NO' || (string)$column['COLUMN_DEFAULT'] !== '0') {
            throw new RuntimeException('Unexpected available_for_new_bookings column definition.');
        }
        if (!isset($steps['service_catalog.available_for_new_bookings'])) {
            $steps['service_catalog.available_for_new_bookings'] = 'tinyint(1) not null default 0';
            $pdo->prepare('UPDATE schema_migrations SET completed_steps=? WHERE version=?')
                ->execute([json_encode($steps, JSON_THROW_ON_ERROR),$version]);
        }

        $indexes = phaseAIndexDefinitions($pdo);
        if (isset($indexes['uq_service_category_name_bookable'])) {
            if (!$indexes['uq_service_category_name_bookable']['unique']
                || $indexes['uq_service_category_name_bookable']['columns'] !== ['category_id','name','available_for_new_bookings']
                || isset($indexes['uq_service_category_name'])) {
                throw new RuntimeException('Unexpected service catalog name index; manual reconciliation is required.');
            }
        } elseif (isset($indexes['uq_service_category_name'])) {
            if ($wasApplied) {
                throw new RuntimeException('Applied Phase A catalog index is missing; manual reconciliation is required.');
            }
            if (!$indexes['uq_service_category_name']['unique']
                || $indexes['uq_service_category_name']['columns'] !== ['category_id','name']) {
                throw new RuntimeException('Unexpected legacy service catalog name index; manual reconciliation is required.');
            }
            $pdo->exec('ALTER TABLE service_catalog DROP INDEX uq_service_category_name, ADD UNIQUE KEY uq_service_category_name_bookable (category_id,name,available_for_new_bookings)');
            $indexes = phaseAIndexDefinitions($pdo);
            if (!isset($indexes['uq_service_category_name_bookable'])
                || !$indexes['uq_service_category_name_bookable']['unique']
                || $indexes['uq_service_category_name_bookable']['columns'] !== ['category_id','name','available_for_new_bookings']) {
                throw new RuntimeException('Could not verify the revised service catalog name index.');
            }
        } else {
            throw new RuntimeException('Service catalog name index is missing; manual reconciliation is required.');
        }
        if (!isset($steps['service_catalog.name_bookable_index'])) {
            $steps['service_catalog.name_bookable_index'] = 'unique(category_id,name,available_for_new_bookings)';
            $pdo->prepare('UPDATE schema_migrations SET completed_steps=? WHERE version=?')
                ->execute([json_encode($steps, JSON_THROW_ON_ERROR),$version]);
        }

        $researchedColumn = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='service_catalog' AND COLUMN_NAME='reference_researched_at'")->fetchColumn();
        if (!(int)$researchedColumn) {
            throw new RuntimeException('Phase 2B reference_researched_at is required before the approved catalog migration.');
        }

        $catalog = phaseAApprovedCatalog();
        $newCodes = array_column($catalog, 0);
        $oldCategories = phaseAOldCatalogCategories();
        $categories = phaseACategoryRows($pdo);
        $expectedCategories = [1=>'Plumbing',2=>'Electrical',3=>'House Cleaning',4=>'Carpentry',5=>'Painting',7=>'Gardening',8=>'Moving'];
        foreach ($expectedCategories as $id=>$name) {
            if (($categories[$id] ?? null) !== $name) {
                throw new RuntimeException('Canonical category IDs or names differ; catalog migration stopped.');
            }
        }
        if (!in_array($categories[6] ?? null, ['HVAC','Refrigeration & Air Conditioning'], true)) {
            throw new RuntimeException('Category 6 is not the expected existing HVAC/RAC category.');
        }

        $q = $pdo->query('SELECT service_code,category_id,available_for_new_bookings FROM service_catalog');
        $existing = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(string)$row['service_code']] = $row;
        }
        $newPresent = array_values(array_intersect($newCodes, array_keys($existing)));
        $oldPresent = array_values(array_intersect(array_keys($oldCategories), array_keys($existing)));
        $isLegacyCatalog = count($newPresent) === 0 && count($oldPresent) === count($oldCategories);
        $isCurrentCatalog = count($newPresent) === count($newCodes);
        $hasCompleteLegacySet = count($oldPresent) === 0 || count($oldPresent) === count($oldCategories);
        if ((!$isLegacyCatalog && !$isCurrentCatalog)
            || ($isCurrentCatalog && !$hasCompleteLegacySet)) {
            throw new RuntimeException('Catalog is partially migrated or contains conflicting service codes; no catalog data was changed.');
        }
        if ($wasApplied && !$isCurrentCatalog) {
            throw new RuntimeException('Applied Phase A catalog data no longer matches its required postconditions.');
        }
        if ($oldPresent) {
            foreach ($oldCategories as $code=>$categoryId) {
                if (!isset($existing[$code])) {
                    throw new RuntimeException('A historical service code is missing: ' . $code);
                }
                if ((int)$existing[$code]['category_id'] !== $categoryId) {
                    throw new RuntimeException('A historical service changed category: ' . $code);
                }
            }
        }
        foreach ($existing as $code=>$row) {
            if ($isLegacyCatalog && !isset($oldCategories[$code]) && (int)$row['available_for_new_bookings'] === 1) {
                throw new RuntimeException('An unrecognized service is currently bookable: ' . $code);
            }
            if ($isCurrentCatalog && !in_array($code, $newCodes, true) && (int)$row['available_for_new_bookings'] === 1) {
                throw new RuntimeException('A non-catalog service remains available for new bookings: ' . $code);
            }
        }

        if (!$isLegacyCatalog) {
            if (($categories[6] ?? null) !== 'Refrigeration & Air Conditioning'
                || !phaseACurrentCatalogMatches($pdo, $catalog)) {
                throw new RuntimeException('Existing Phase A catalog does not match the approved data; no catalog data was changed.');
            }
            $pdo->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,last_error=NULL,applied_at=COALESCE(applied_at,NOW()) WHERE version=?")
                ->execute([json_encode($steps, JSON_THROW_ON_ERROR),$version]);
            return 'already_current';
        }

        $pdo->beginTransaction();
        $pdo->prepare("UPDATE categories SET name='Refrigeration & Air Conditioning' WHERE id=6")->execute();
        $insert = $pdo->prepare("INSERT INTO service_catalog
            (service_code,category_id,name,description,scope_limitations,qualification_class,is_active,available_for_new_bookings,
             authorization_validation_status,reference_price_lower,reference_price_upper,reference_price_unit,reference_currency,
             reference_status,reference_source,reference_source_url,reference_researched_at,reference_validated_at,reference_validation_notes)
            VALUES (?,?,?,?,?,?,1,1,'not_required',?,?,?,'PHP','preliminary_unvalidated',?,NULL,'2026-12-03',NULL,NULL)");
        foreach ($catalog as $service) {
            $insert->execute($service);
        }

        if (!phaseACurrentCatalogMatches($pdo, $catalog)) {
            throw new RuntimeException('Approved catalog rows failed post-insert verification.');
        }
        $bookableCount = (int)$pdo->query("SELECT COUNT(*) FROM service_catalog
            WHERE is_active=1 AND available_for_new_bookings=1")->fetchColumn();
        if ($bookableCount !== 25) {
            throw new RuntimeException('Expected exactly 25 active bookable services.');
        }
        $oldBookable = (int)$pdo->query("SELECT COUNT(*) FROM service_catalog
            WHERE service_code NOT LIKE 'catalog_2026_%' AND available_for_new_bookings=1")->fetchColumn();
        if ($oldBookable !== 0) {
            throw new RuntimeException('Historical catalog rows must not remain available for new bookings.');
        }

        $steps['approved_catalog_data'] = '25 services inserted; historical services retained and not bookable';
        $pdo->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,last_error=NULL,applied_at=NOW() WHERE version=?")
            ->execute([json_encode($steps, JSON_THROW_ON_ERROR),$version]);
        $pdo->commit();
        return 'applied';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($recorded) {
            $pdo->prepare("UPDATE schema_migrations SET state='failed',last_error=? WHERE version=?")
                ->execute([substr($e->getMessage(),0,2000),$version]);
        }
        throw $e;
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}
