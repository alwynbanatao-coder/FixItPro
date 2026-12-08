-- FixItPro — Service-Based Worker Eligibility with Skills Profiling (Category-Level)
-- Migration: db/migration_category_service_eligibility.sql
-- Revision: 3.1-hardened
-- Purpose: Schema extensions for Category-Level Eligibility, Structured Skills Profiling,
--          Multi-Part Regulatory Credential Scope, and Audited Credential Verification.
-- Safety Invariant: Safe & additive. Fails closed. Does NOT modify live database automatically.

-- 1. Extend `categories` table with eligibility classification and scope definitions
ALTER TABLE `categories`
  ADD COLUMN IF NOT EXISTS `eligibility_tier` ENUM('general','credential_restricted','unclassified') NOT NULL DEFAULT 'unclassified' AFTER `icon`,
  ADD COLUMN IF NOT EXISTS `required_credential_type` VARCHAR(100) DEFAULT NULL AFTER `eligibility_tier`,
  ADD COLUMN IF NOT EXISTS `permitted_scope` TEXT DEFAULT NULL AFTER `required_credential_type`,
  ADD COLUMN IF NOT EXISTS `excluded_scope` TEXT DEFAULT NULL AFTER `permitted_scope`;

-- Configure the 8 canonical categories
UPDATE `categories` SET
  `eligibility_tier` = 'credential_restricted',
  `required_credential_type` = 'prc_lmp_or_supervised_tesda_plumbing_nc2',
  `permitted_scope` = 'Surface fixture repairs/replacements (faucets, washers, aerators, sink strainers, flexible hoses, slip-joint P-traps), toilet tank mechanisms (flush valves, flappers, fill levers, wax ring resealing), drain clearing via manual plungers and drum augers (up to 25 ft), PPR heat fusion potable water lines, residential sanitary PVC sewer stacks.',
  `excluded_scope` = 'Central LPG/gas distribution piping, tankless gas water heater installations, municipal water main meter bypassing without BACIWA permit, structural septic vault demolition.'
WHERE `id` = 1;

UPDATE `categories` SET
  `eligibility_tier` = 'credential_restricted',
  `required_credential_type` = 'prc_rme_or_supervised_tesda_eim_nc2',
  `permitted_scope` = 'Portable appliance cord and plug repair, surface-mounted luminaire installations, residential single-phase 220V branch circuits in conduit, convenience outlets, switches, ceiling fans, distribution panels and miniature circuit breakers up to 100A.',
  `excluded_scope` = 'Three-phase 480V commercial/industrial service entrances, utility primary lines (CENECO coordination required), live busbar work without main service disconnect, electric meter tampering or bypassing.'
WHERE `id` = 2;

UPDATE `categories` SET
  `eligibility_tier` = 'general',
  `required_credential_type` = NULL,
  `permitted_scope` = 'Sweeping, vacuuming, mopping all residential floors, surface dusting, countertop sanitizing, deep kitchen degreasing, bathroom descaling, interior window/mirror washing, post-renovation dust cleaning, mattress/upholstery shampoo extraction.',
  `excluded_scope` = 'Asbestos or lead paint abatement, toxic chemical spill remediation, biohazard/medical waste cleanup, exterior multi-storey window washing above 2 storeys without scaffolding certification.'
WHERE `id` = 3;

UPDATE `categories` SET
  `eligibility_tier` = 'general',
  `required_credential_type` = NULL,
  `permitted_scope` = 'Flat-pack / knockdown furniture assembly and disassembly, interior door knobs, deadbolts, hinges, drawer slides, decorative floating wall shelves, measuring and cutting baseboards/trims, non-structural cabinet alignment.',
  `excluded_scope` = 'Structural timber framing, load-bearing partition wall removal or modification (Building Code PD 1096 / PCAB requirement), roof truss alterations, modular scaffolding erection over 3m.'
WHERE `id` = 4;

UPDATE `categories` SET
  `eligibility_tier` = 'general',
  `required_credential_type` = NULL,
  `permitted_scope` = 'Surface preparation, scraping, masonry puttying, drywall patching, sanding, interior latex/acrylic wall and ceiling painting, ground-level exterior walls and metal gates up to 8 ft.',
  `excluded_scope` = 'Multi-storey building facade painting requiring suspended scaffolding / swing stages (DOLE Work-at-Heights mandate), sandblasting, toxic chemical lead paint stripping.'
WHERE `id` = 5;

UPDATE `categories` SET
  `eligibility_tier` = 'credential_restricted',
  `required_credential_type` = 'tesda_rac_nc2_and_denr_emb',
  `permitted_scope` = 'Washable nylon mesh filter cleaning, condensate drain flushing, deep coil chemical washing with bib wash bags, split-unit AC installation, refrigerant diagnostics, vacuuming, leak repair, and precision charging of R-32 and R-410A refrigerants.',
  `excluded_scope` = 'Commercial centrifugal chiller plants, industrial ammonia refrigeration, central ducted building systems exceeding 10 tons capacity, atmospheric venting of fluorinated refrigerants (criminal violation under RA 8749 Clean Air Act).'
WHERE `id` = 6;

UPDATE `categories` SET
  `eligibility_tier` = 'general',
  `required_credential_type` = NULL,
  `permitted_scope` = 'Lawn mowing with push mowers or nylon string trimmers, lawn walkway edging, green-waste bagging, ornamental hedge and shrub trimming up to 8 ft, flower bed weeding, soil cultivation, mulching, minor drip emitter cleaning/replacement.',
  `excluded_scope` = 'Felling trees taller than 15 ft near CENECO overhead power lines, commercial brush clearing using circular steel saw blades near roads, restricted agricultural chemical pesticide fumigation.'
WHERE `id` = 7;

UPDATE `categories` SET
  `eligibility_tier` = 'general',
  `required_credential_type` = NULL,
  `permitted_scope` = 'Household goods box packing, fragile glassware wrapping, furniture moving-blanket padding, residential cargo loading/unloading, indoor appliance positioning via appliance hand trucks with straps.',
  `excluded_scope` = 'Commercial heavy machinery rigging, industrial manufacturing equipment moving, commercial bank safes exceeding 500 lbs up stairways, commercial transport of flammable bulk chemicals or hazardous materials.'
WHERE `id` = 8;


-- 2. Extend `worker_certifications` table with credential classification, regulatory scope, and multi-part authorizations
ALTER TABLE `worker_certifications`
  ADD COLUMN IF NOT EXISTS `credential_type` ENUM('prc_license','tesda_nc2','tesda_nc3','denr_emb_clearance','contractor_license','other_unclassified') DEFAULT NULL AFTER `category_id`,
  ADD COLUMN IF NOT EXISTS `regulatory_scope` VARCHAR(100) DEFAULT NULL AFTER `credential_type`,
  ADD COLUMN IF NOT EXISTS `certificate_number` VARCHAR(100) DEFAULT NULL AFTER `issuing_body`,
  ADD COLUMN IF NOT EXISTS `supervising_license_number` VARCHAR(100) DEFAULT NULL AFTER `certificate_number`,
  ADD COLUMN IF NOT EXISTS `supervision_status` ENUM('not_required','pending','verified','rejected') NOT NULL DEFAULT 'not_required' AFTER `supervising_license_number`,
  ADD COLUMN IF NOT EXISTS `accredited_entity_name` VARCHAR(150) DEFAULT NULL AFTER `supervision_status`,
  ADD COLUMN IF NOT EXISTS `environmental_clearance_status` ENUM('not_required','pending','verified','rejected') NOT NULL DEFAULT 'not_required' AFTER `accredited_entity_name`,
  ADD COLUMN IF NOT EXISTS `issued_date` DATE DEFAULT NULL AFTER `environmental_clearance_status`,
  ADD COLUMN IF NOT EXISTS `expiry_date` DATE DEFAULT NULL AFTER `issued_date`,
  ADD COLUMN IF NOT EXISTS `requires_expiry_date` TINYINT(1) NOT NULL DEFAULT 1 AFTER `expiry_date`,
  ADD COLUMN IF NOT EXISTS `verified_registry_url` VARCHAR(255) DEFAULT NULL AFTER `requires_expiry_date`,
  ADD COLUMN IF NOT EXISTS `rejection_reason` VARCHAR(255) DEFAULT NULL AFTER `admin_notes`,
  ADD KEY IF NOT EXISTS `idx_cert_expiry` (`expiry_date`),
  ADD KEY IF NOT EXISTS `idx_cert_type` (`credential_type`),
  ADD KEY IF NOT EXISTS `idx_cert_regulatory_scope` (`regulatory_scope`),
  ADD KEY IF NOT EXISTS `idx_cert_supervision` (`supervision_status`);


-- 3. Extend `worker_services` table with status, credential links, tool declarations, and safety pledges
ALTER TABLE `worker_services`
  ADD COLUMN IF NOT EXISTS `status` ENUM('incomplete','pending_review','eligible','correction_needed','not_eligible','suspended') NOT NULL DEFAULT 'incomplete' AFTER `category_id`,
  ADD COLUMN IF NOT EXISTS `approved_cert_id` INT(11) DEFAULT NULL AFTER `status`,
  ADD COLUMN IF NOT EXISTS `declared_skills` TEXT DEFAULT NULL AFTER `approved_cert_id`,
  ADD COLUMN IF NOT EXISTS `declared_tools` TEXT DEFAULT NULL AFTER `declared_skills`,
  ADD COLUMN IF NOT EXISTS `safety_pledged_at` DATETIME DEFAULT NULL AFTER `declared_tools`,
  ADD COLUMN IF NOT EXISTS `admin_notes` TEXT DEFAULT NULL AFTER `safety_pledged_at`,
  ADD COLUMN IF NOT EXISTS `reviewed_by` INT(11) DEFAULT NULL AFTER `admin_notes`,
  ADD COLUMN IF NOT EXISTS `reviewed_at` DATETIME DEFAULT NULL AFTER `reviewed_by`,
  ADD COLUMN IF NOT EXISTS `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  ADD KEY IF NOT EXISTS `idx_ws_status` (`status`),
  ADD KEY IF NOT EXISTS `fk_ws_cert` (`approved_cert_id`),
  ADD KEY IF NOT EXISTS `fk_ws_reviewer` (`reviewed_by`);

-- Add foreign key constraints if not present
SET @add_fk_ws_cert := (
  SELECT IF(
    NOT EXISTS(
      SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
      WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'worker_services'
        AND CONSTRAINT_NAME = 'fk_ws_cert'
    ),
    'ALTER TABLE `worker_services` ADD CONSTRAINT `fk_ws_cert` FOREIGN KEY (`approved_cert_id`) REFERENCES `worker_certifications` (`id`) ON DELETE SET NULL',
    'SELECT 1'
  )
);
PREPARE stmt_ws_cert FROM @add_fk_ws_cert;
EXECUTE stmt_ws_cert;
DEALLOCATE PREPARE stmt_ws_cert;

SET @add_fk_ws_rev := (
  SELECT IF(
    NOT EXISTS(
      SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
      WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'worker_services'
        AND CONSTRAINT_NAME = 'fk_ws_reviewer'
    ),
    'ALTER TABLE `worker_services` ADD CONSTRAINT `fk_ws_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL',
    'SELECT 1'
  )
);
PREPARE stmt_ws_rev FROM @add_fk_ws_rev;
EXECUTE stmt_ws_rev;
DEALLOCATE PREPARE stmt_ws_rev;


-- 4. Extend `worker_profiles` with structured resume, references, and privacy fields
ALTER TABLE `worker_profiles`
  ADD COLUMN IF NOT EXISTS `education_level` VARCHAR(50) DEFAULT NULL AFTER `experience_years`,
  ADD COLUMN IF NOT EXISTS `education_institution` VARCHAR(150) DEFAULT NULL AFTER `education_level`,
  ADD COLUMN IF NOT EXISTS `resume_file_path` VARCHAR(255) DEFAULT NULL AFTER `education_institution`,
  ADD COLUMN IF NOT EXISTS `work_history_json` JSON DEFAULT NULL COMMENT 'Array of [{job_title, employer, period, description}]' AFTER `resume_file_path`,
  ADD COLUMN IF NOT EXISTS `references_json` JSON DEFAULT NULL COMMENT 'Array of [{name, relation, phone}] - PRIVATE TO ADMIN' AFTER `work_history_json`,
  ADD COLUMN IF NOT EXISTS `tools_declared_json` JSON DEFAULT NULL COMMENT 'Aggregate tool checklist' AFTER `references_json`,
  ADD COLUMN IF NOT EXISTS `safety_pledge_agreed_at` DATETIME DEFAULT NULL AFTER `tools_declared_json`,
  ADD COLUMN IF NOT EXISTS `resume_completed_at` DATETIME DEFAULT NULL AFTER `safety_pledge_agreed_at`;
