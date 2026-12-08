<?php
declare(strict_types=1);

/** Phase 2A data and DDL. No connection, filesystem, email or workflow side effects on include. */
function phase2aCatalog(): array {
    // Stable public identifiers; numeric IDs are deliberately not inferred from insertion order.
    // Prices are owner-approved preliminary benchmarks, NOT locally validated market rates.
    return [
        ['general_house_cleaning',3,'General house cleaning','Routine cleaning of residential floors and reachable surfaces.','No hazardous waste, specialist remediation or work at height.', 'practical_experience',800,2000,'Small residence'],
        ['bathroom_cleaning',3,'Bathroom cleaning','Cleaning of accessible bathroom surfaces and fixtures.','No plumbing repairs, hazardous waste or specialist remediation.', 'practical_experience',null,null,null],
        ['kitchen_cleaning',3,'Kitchen cleaning','Cleaning of accessible kitchen surfaces.','No appliance repair, commercial exhaust systems or hazardous materials.', 'practical_experience',null,null,null],
        ['deep_house_cleaning',3,'Deep house cleaning','Agreed detailed cleaning of residential surfaces.','No biohazards, asbestos, lead remediation or exterior work at height.', 'practical_experience',2500,7000,'Package'],
        ['grass_cutting',7,'Grass cutting','Cutting grass within an agreed yard boundary.','No tree felling, hazardous slopes or work near exposed utilities.', 'practical_experience',300,1200,'Defined yard'],
        ['general_garden_maintenance',7,'General garden maintenance','Agreed routine weeding, tidying and garden care.','No restricted chemicals, tree felling or landscape construction.', 'practical_experience',1000,2000,'Package'],
        ['small_plant_pruning',7,'Small plant pruning','Pruning reachable small plants and shrubs.','No tree surgery, climbing or work near overhead electrical lines.', 'practical_experience',500,1000,'Defined workload'],
        ['garden_debris_collection',7,'Garden debris collection','Gathering and bagging ordinary garden debris.','No hazardous waste, tree removal or off-site transport unless separately agreed.', 'practical_experience',null,null,null],
        ['furniture_moving_assistance',8,'Furniture moving assistance','Manual assistance moving ordinary household furniture.','No industrial rigging, heavy safes, hazardous loads or transport service.', 'practical_experience',null,null,null],
        ['household_loading_unloading',8,'Household item loading and unloading','Manual loading and unloading of agreed household items.','No industrial equipment, hazardous cargo or vehicle operation.', 'practical_experience',null,null,null],
        ['household_packing_assistance',8,'Household packing assistance','Assistance packing ordinary household belongings.','No hazardous goods, specialist art handling or transport service.', 'practical_experience',null,null,null],
        ['furniture_assembly',4,'Furniture assembly','Assembly of ordinary non-structural household furniture.','No load-bearing construction or electrical installation.', 'technical_competency',300,700,'Item'],
        ['cabinet_repair',4,'Cabinet repair','Minor non-structural cabinet alignment and hardware repair.','No structural alterations or utility relocation.', 'technical_competency',500,2500,'Job'],
        ['door_adjustment_minor_repair',4,'Door adjustment and minor repair','Minor adjustment and repair of ordinary interior doors.','No structural openings, fire-door certification or security system work.', 'technical_competency',350,800,'Door'],
        ['minor_furniture_repair',4,'Minor furniture repair','Minor non-structural household furniture repairs.','No structural building work or specialist restoration.', 'technical_competency',null,null,null],
        ['interior_wall_painting',5,'Interior wall painting','Painting an agreed accessible interior wall area.','No work at height, hazardous coatings or lead/asbestos abatement.', 'technical_competency',800,2000,'Limited area'],
        ['interior_wall_repainting',5,'Interior wall repainting','Repainting an agreed accessible interior wall area.','No structural repair, hazardous coatings or lead/asbestos abatement.', 'technical_competency',800,2000,'Limited area'],
        ['minor_surface_preparation',5,'Minor surface preparation','Minor cleaning, sanding and filling before painting.','No structural repair, hazardous dust or lead/asbestos abatement.', 'technical_competency',null,null,null],
        ['window_aircon_cleaning',6,'Window-type aircon cleaning','Cleaning accessible components of a window-type air conditioner.','No refrigerant handling, rewiring, installation or sealed-system repair.', 'technical_competency',500,900,'Unit'],
        ['split_aircon_cleaning',6,'Split-type aircon cleaning','Cleaning accessible components of a split-type air conditioner.','No refrigerant handling, rewiring, installation or unsafe elevated access.', 'technical_competency',800,1500,'Unit'],
        ['routine_aircon_maintenance',6,'Routine preventive aircon maintenance','Routine inspection and cleaning within documented competency.','No refrigerant work, rewiring, installation or sealed-system repair.', 'technical_competency',null,null,null],
        ['faucet_replacement',1,'Faucet replacement','Replacement of an accessible domestic faucet with water isolated.','No concealed pipes, mains, gas lines or structural alteration. Applicable authorization must be verified; exact legal requirements pending external validation.', 'professional_authorization',350,1500,'Fixture'],
        ['drain_unclogging',1,'Drain unclogging','Clearing a minor accessible domestic drain blockage.','No sewer excavation, confined spaces or hazardous chemicals. Applicable authorization must be verified; exact legal requirements pending external validation.', 'professional_authorization',500,2500,'Job'],
        ['toilet_fixture_repair',1,'Toilet fixture repair','Minor repair of accessible toilet fixture components.','No sewer reconstruction, concealed piping or structural work. Applicable authorization must be verified; exact legal requirements pending external validation.', 'professional_authorization',350,1500,'Fixture'],
        ['minor_accessible_pipe_repair',1,'Minor accessible pipe repair','Minor repair of accessible domestic water piping with supply isolated.','No gas, mains, concealed networks or excavation. Applicable authorization must be verified; exact legal requirements pending external validation.', 'professional_authorization',350,1500,'Job'],
        ['light_fixture_replacement',2,'Light fixture replacement','Replacement of an accessible domestic light fixture with power safely isolated.','No live work, rewiring, panels or new circuits. Applicable authorization must be verified; exact legal requirements pending external validation.', 'professional_authorization',400,900,'Fixture'],
        ['electrical_outlet_replacement',2,'Electrical outlet replacement','Replacement of an accessible domestic outlet with power safely isolated.','No live work, rewiring, panels or new circuits. Applicable authorization must be verified; exact legal requirements pending external validation.', 'professional_authorization',300,700,'Outlet'],
        ['light_switch_replacement',2,'Light switch replacement','Replacement of an accessible domestic light switch with power safely isolated.','No live work, rewiring, panels or new circuits. Applicable authorization must be verified; exact legal requirements pending external validation.', 'professional_authorization',300,700,'Switch'],
    ];
}

function phase2aDdl(): array {
    return [
        'service_catalog' => <<<'SQL'
CREATE TABLE `service_catalog` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `service_code` varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `category_id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL,
  `description` text NOT NULL,
  `scope_limitations` text NOT NULL,
  `qualification_class` enum('practical_experience','technical_competency','professional_authorization') NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `authorization_validation_status` enum('not_required','pending_external_validation','validated') NOT NULL DEFAULT 'pending_external_validation',
  `authorization_validation_notes` text DEFAULT NULL,
  `authorization_validated_by` int(11) DEFAULT NULL,
  `authorization_validated_at` datetime DEFAULT NULL,
  `reference_price_lower` decimal(10,2) DEFAULT NULL,
  `reference_price_upper` decimal(10,2) DEFAULT NULL,
  `reference_price_unit` varchar(80) DEFAULT NULL,
  `reference_currency` char(3) NOT NULL DEFAULT 'PHP',
  `reference_status` enum('pending_reference','preliminary_unvalidated','validated') NOT NULL DEFAULT 'pending_reference',
  `reference_source` text DEFAULT NULL,
  `reference_source_url` varchar(2048) DEFAULT NULL,
  `reference_validated_at` datetime DEFAULT NULL,
  `reference_validation_notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_service_code` (`service_code`),
  UNIQUE KEY `uq_service_category_name` (`category_id`,`name`),
  CONSTRAINT `fk_catalog_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_catalog_legal_reviewer` FOREIGN KEY (`authorization_validated_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `ck_catalog_active` CHECK (`is_active` IN (0,1)),
  CONSTRAINT `ck_catalog_reference` CHECK (
    (`reference_status` = 'pending_reference' AND `reference_price_lower` IS NULL AND `reference_price_upper` IS NULL AND `reference_validated_at` IS NULL)
    OR (`reference_status` IN ('preliminary_unvalidated','validated') AND `reference_price_lower` IS NOT NULL AND `reference_price_upper` IS NOT NULL
      AND `reference_price_lower` > 0 AND `reference_price_upper` >= `reference_price_lower` AND COALESCE(CHAR_LENGTH(TRIM(`reference_price_unit`)),0) > 0
      AND COALESCE(CHAR_LENGTH(TRIM(`reference_source`)),0) > 0
      AND ((`reference_status` = 'preliminary_unvalidated' AND `reference_validated_at` IS NULL)
        OR (`reference_status` = 'validated' AND `reference_validated_at` IS NOT NULL AND COALESCE(CHAR_LENGTH(TRIM(`reference_validation_notes`)),0) > 0)))),
  CONSTRAINT `ck_catalog_authorization` CHECK (
    (`qualification_class` <> 'professional_authorization' AND `authorization_validation_status` = 'not_required')
    OR (`qualification_class` = 'professional_authorization' AND (`authorization_validation_status` = 'pending_external_validation'
      OR (`authorization_validation_status` = 'validated' AND `authorization_validated_by` IS NOT NULL AND `authorization_validated_at` IS NOT NULL
        AND COALESCE(CHAR_LENGTH(TRIM(`authorization_validation_notes`)),0) > 0))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        // The existing credential store already owns validity dates, review state and files.
        // Composite key lets relationships enforce credential ownership without copying documents.
        'worker_certifications' => 'ALTER TABLE `worker_certifications` ADD UNIQUE KEY `uq_certification_owner` (`id`,`worker_id`)',
        'worker_specific_services' => <<<'SQL'
CREATE TABLE `worker_specific_services` (
  `worker_id` int(11) NOT NULL COMMENT 'worker_profiles.id, not users.id',
  `service_id` int(11) NOT NULL,
  `starting_price` decimal(10,2) DEFAULT NULL COMMENT 'Worker defined; independent of advisory reference prices',
  `starting_price_unit` varchar(80) DEFAULT NULL,
  `approval_status` enum('incomplete','pending_review','approved','rejected','suspended') NOT NULL DEFAULT 'incomplete',
  `evidence_summary` text DEFAULT NULL,
  `review_notes` text DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `approval_valid_until` date DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`worker_id`,`service_id`),
  CONSTRAINT `fk_specific_worker` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_specific_service` FOREIGN KEY (`service_id`) REFERENCES `service_catalog` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_specific_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `ck_specific_price` CHECK ((`starting_price` IS NULL AND `starting_price_unit` IS NULL)
    OR (`starting_price` IS NOT NULL AND `starting_price` > 0 AND COALESCE(CHAR_LENGTH(TRIM(`starting_price_unit`)),0) > 0)),
  CONSTRAINT `ck_specific_approval` CHECK (`approval_status` <> 'approved' OR (`reviewed_by` IS NOT NULL AND `reviewed_at` IS NOT NULL
    AND COALESCE(CHAR_LENGTH(TRIM(`evidence_summary`)),0) > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        'worker_specific_service_credentials' => <<<'SQL'
CREATE TABLE `worker_specific_service_credentials` (
  `worker_id` int(11) NOT NULL,
  `service_id` int(11) NOT NULL,
  `certification_id` int(11) NOT NULL,
  `evidence_role` enum('practical_experience','technical_competency','professional_authorization') NOT NULL,
  `review_status` enum('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `review_notes` text DEFAULT NULL COMMENT 'Service relevance and applicable evidence basis; no automatic credential conversion',
  PRIMARY KEY (`worker_id`,`service_id`,`certification_id`,`evidence_role`),
  CONSTRAINT `fk_specific_evidence_service` FOREIGN KEY (`worker_id`,`service_id`) REFERENCES `worker_specific_services` (`worker_id`,`service_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_specific_evidence_owner` FOREIGN KEY (`certification_id`,`worker_id`) REFERENCES `worker_certifications` (`id`,`worker_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_specific_evidence_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `ck_specific_evidence_review` CHECK (`review_status` <> 'verified' OR (`reviewed_by` IS NOT NULL AND `reviewed_at` IS NOT NULL
    AND COALESCE(CHAR_LENGTH(TRIM(`review_notes`)),0) > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        // Foundation/reporting only. Existing booking and DSS workflows do not consume this view.
        // No worker becomes eligible through an old category approval or a credential badge alone.
        'worker_specific_service_eligibility' => <<<'SQL'
CREATE SQL SECURITY INVOKER VIEW `worker_specific_service_eligibility` AS
SELECT ws.worker_id, ws.service_id,
  (ws.approval_status = 'approved' AND ws.reviewed_at <= CURRENT_TIMESTAMP
    AND (ws.approval_valid_until IS NULL OR ws.approval_valid_until >= CURRENT_DATE)
    AND s.is_active = 1 AND c.is_active = 1 AND u.is_active = 1 AND u.is_verified = 1 AND u.email_verified_at IS NOT NULL
    AND (s.qualification_class <> 'professional_authorization' OR s.authorization_validation_status = 'validated')
    AND EXISTS (
      SELECT 1 FROM worker_specific_service_credentials e JOIN worker_certifications wc ON wc.id = e.certification_id AND wc.worker_id = e.worker_id
      WHERE e.worker_id = ws.worker_id AND e.service_id = ws.service_id AND e.review_status = 'verified' AND e.reviewed_at <= CURRENT_TIMESTAMP
        AND e.evidence_role = IF(s.qualification_class = 'professional_authorization','technical_competency',s.qualification_class)
        AND wc.status = 'approved' AND wc.reviewed_by IS NOT NULL AND wc.reviewed_at IS NOT NULL AND wc.reviewed_at <= CURRENT_TIMESTAMP
        AND (wc.issued_date IS NULL OR wc.issued_date <= CURRENT_DATE)
        AND (wc.expiry_date >= CURRENT_DATE OR (wc.expiry_date IS NULL AND wc.requires_expiry_date = 0)))
    AND (s.qualification_class <> 'professional_authorization' OR EXISTS (
      SELECT 1 FROM worker_specific_service_credentials e JOIN worker_certifications wc ON wc.id = e.certification_id AND wc.worker_id = e.worker_id
      WHERE e.worker_id = ws.worker_id AND e.service_id = ws.service_id AND e.review_status = 'verified' AND e.reviewed_at <= CURRENT_TIMESTAMP
        AND e.evidence_role = 'professional_authorization' AND wc.status = 'approved' AND wc.reviewed_by IS NOT NULL AND wc.reviewed_at IS NOT NULL AND wc.reviewed_at <= CURRENT_TIMESTAMP
        AND wc.issued_date IS NOT NULL AND wc.issued_date <= CURRENT_DATE AND wc.expiry_date >= CURRENT_DATE))) AS is_eligible
FROM worker_specific_services ws JOIN service_catalog s ON s.id = ws.service_id JOIN categories c ON c.id = s.category_id
JOIN worker_profiles wp ON wp.id = ws.worker_id JOIN users u ON u.id = wp.user_id
SQL,
    ];
}

function phase2aSeedSql(): string {
    $quote = static fn($v): string => $v === null ? 'NULL' : "'" . str_replace("'", "''", (string)$v) . "'";
    $rows = [];
    foreach (phase2aCatalog() as $s) {
        $pending = $s[6] === null;
        $rows[] = '(' . implode(',', array_map($quote, array_merge($s, [
            $s[5] === 'professional_authorization' ? 'pending_external_validation' : 'not_required',
            $pending ? 'pending_reference' : 'preliminary_unvalidated',
            $pending ? null : 'Owner-approved Phase 2A preliminary benchmark; original market source not supplied; locally unvalidated.',
        ]))) . ')';
    }
    return "INSERT INTO service_catalog (service_code,category_id,name,description,scope_limitations,qualification_class,reference_price_lower,reference_price_upper,reference_price_unit,authorization_validation_status,reference_status,reference_source) VALUES\n"
        . implode(",\n", $rows);
}

function phase2aObjectFingerprint(PDO $pdo, string $name): string {
    $ddl = $pdo->query('SHOW CREATE TABLE `' . $name . '`')->fetch(PDO::FETCH_NUM)[1];
    // InnoDB sequence allocation changes on rolled-back inserts. It is not schema drift.
    return hash('sha256', preg_replace('/ AUTO_INCREMENT=\d+/', '', $ddl));
}

function applyPhase2aServiceCatalog(PDO $pdo, bool $allowDevPromotion = false): string {
    $identity = $pdo->query('SELECT DATABASE() db, @@port port')->fetch(PDO::FETCH_ASSOC);
    $authorizedDb = $allowDevPromotion ? 'skilledworker_backupdb' : 'skilledworker_backupdb_test';
    if ($identity['db'] !== $authorizedDb || (int)$identity['port'] !== 3307) {
        throw new RuntimeException('Phase 2A migration is restricted to ' . $authorizedDb . ' on port 3307.');
    }
    if ($pdo->inTransaction()) throw new RuntimeException('Do not wrap MariaDB DDL in a transaction: it implicitly commits.');
    $lock = 'phase2a:' . $identity['db'];
    $stmt = $pdo->prepare('SELECT GET_LOCK(?,0)'); $stmt->execute([$lock]);
    if ((int)$stmt->fetchColumn() !== 1) throw new RuntimeException('Another catalog migration is running.');
    $version = '20261125_01_service_catalog';
    $checksum = hash_file('sha256', __FILE__);
    $steps = [];
    $tracked = false;
    try {
        $categories = $pdo->query('SELECT id,name FROM categories ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        if ($categories !== [1=>'Plumbing',2=>'Electrical',3=>'House Cleaning',4=>'Carpentry',5=>'Painting',6=>'HVAC',7=>'Gardening',8=>'Moving']) {
            throw new RuntimeException('Canonical category IDs/names differ; review before migrating.');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
            version varchar(100) NOT NULL PRIMARY KEY, checksum char(64) NOT NULL,
            state enum('running','failed','applied') NOT NULL,
            completed_steps longtext NOT NULL, last_error text DEFAULT NULL,
            started_at datetime NOT NULL, applied_at datetime DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $find = $pdo->prepare('SELECT * FROM schema_migrations WHERE version=?'); $find->execute([$version]); $record = $find->fetch(PDO::FETCH_ASSOC);
        if ($record) {
            if (!hash_equals($record['checksum'], $checksum)) throw new RuntimeException('Migration checksum changed; refusing silent revision of a tracked migration.');
            $steps = json_decode($record['completed_steps'], true, 512, JSON_THROW_ON_ERROR);
        } else {
            $pdo->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")->execute([$version,$checksum]);
        }
        $tracked = true;
        foreach (phase2aDdl() as $object => $sql) {
            if (isset($steps[$object])) {
                if (!hash_equals($steps[$object], phase2aObjectFingerprint($pdo, $object))) throw new RuntimeException('Schema drift in tracked step: ' . $object);
                continue;
            }
            $exists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?'); $exists->execute([$object]);
            if ($object !== 'worker_certifications' && (int)$exists->fetchColumn() !== 0) {
                throw new RuntimeException('Untracked object exists (possible interrupted DDL); explicit reconciliation required: ' . $object);
            }
            // Every DDL commits independently. Persist completion immediately; never claim rollback.
            $pdo->exec($sql);
            $steps[$object] = phase2aObjectFingerprint($pdo, $object);
            $pdo->prepare("UPDATE schema_migrations SET state='running',completed_steps=?,last_error=NULL WHERE version=?")->execute([json_encode($steps,JSON_THROW_ON_ERROR),$version]);
        }
        if ($record && $record['state'] === 'applied') return 'already_applied';
        // All catalog seeds and the applied marker are one DML transaction after DDL.
        $pdo->beginTransaction();
        if ((int)$pdo->query('SELECT COUNT(*) FROM service_catalog')->fetchColumn() !== 0) throw new RuntimeException('Unexpected pre-existing seed rows; refusing to overwrite.');
        $pdo->exec(phase2aSeedSql());
        if ((int)$pdo->query('SELECT COUNT(*) FROM service_catalog')->fetchColumn() !== 28) throw new RuntimeException('Catalog seed verification failed.');
        $pdo->prepare("UPDATE schema_migrations SET state='applied',last_error=NULL,applied_at=NOW() WHERE version=?")->execute([$version]);
        $pdo->commit();
        return 'applied';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($tracked) $pdo->prepare("UPDATE schema_migrations SET state='failed',last_error=? WHERE version=?")->execute([substr($e->getMessage(),0,2000),$version]);
        throw $e;
    } finally {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $stmt->execute([$lock]);
    }
}
