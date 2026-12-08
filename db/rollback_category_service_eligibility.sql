-- FixItPro — Service-Based Worker Eligibility Rollback Script
-- File: db/rollback_category_service_eligibility.sql
-- Revision: 3.1-hardened
-- Purpose: Safely roll back the schema extensions introduced by migration_category_service_eligibility.sql
-- Safety Invariant: Run ONLY when authorized on the target database.
-- WARNING: A rollback of database columns is DESTRUCTIVE once new data has been written to these columns.
--          Always create a verified database dump before executing rollback.

-- 1. Drop foreign keys and columns from worker_services
ALTER TABLE `worker_services`
  DROP FOREIGN KEY IF EXISTS `fk_ws_cert`,
  DROP FOREIGN KEY IF EXISTS `fk_ws_reviewer`;

ALTER TABLE `worker_services`
  DROP INDEX IF EXISTS `idx_ws_status`,
  DROP INDEX IF EXISTS `fk_ws_cert`,
  DROP INDEX IF EXISTS `fk_ws_reviewer`;

ALTER TABLE `worker_services`
  DROP COLUMN IF EXISTS `status`,
  DROP COLUMN IF EXISTS `approved_cert_id`,
  DROP COLUMN IF EXISTS `declared_skills`,
  DROP COLUMN IF EXISTS `declared_tools`,
  DROP COLUMN IF EXISTS `safety_pledged_at`,
  DROP COLUMN IF EXISTS `admin_notes`,
  DROP COLUMN IF EXISTS `reviewed_by`,
  DROP COLUMN IF EXISTS `reviewed_at`,
  DROP COLUMN IF EXISTS `updated_at`;

-- 2. Drop columns and indexes from worker_certifications
ALTER TABLE `worker_certifications`
  DROP INDEX IF EXISTS `idx_cert_expiry`,
  DROP INDEX IF EXISTS `idx_cert_type`,
  DROP INDEX IF EXISTS `idx_cert_regulatory_scope`,
  DROP INDEX IF EXISTS `idx_cert_supervision`;

ALTER TABLE `worker_certifications`
  DROP COLUMN IF EXISTS `credential_type`,
  DROP COLUMN IF EXISTS `regulatory_scope`,
  DROP COLUMN IF EXISTS `certificate_number`,
  DROP COLUMN IF EXISTS `supervising_license_number`,
  DROP COLUMN IF EXISTS `supervision_status`,
  DROP COLUMN IF EXISTS `accredited_entity_name`,
  DROP COLUMN IF EXISTS `environmental_clearance_status`,
  DROP COLUMN IF EXISTS `issued_date`,
  DROP COLUMN IF EXISTS `expiry_date`,
  DROP COLUMN IF EXISTS `requires_expiry_date`,
  DROP COLUMN IF EXISTS `verified_registry_url`,
  DROP COLUMN IF EXISTS `rejection_reason`;

-- 3. Drop columns from worker_profiles
ALTER TABLE `worker_profiles`
  DROP COLUMN IF EXISTS `education_level`,
  DROP COLUMN IF EXISTS `education_institution`,
  DROP COLUMN IF EXISTS `resume_file_path`,
  DROP COLUMN IF EXISTS `work_history_json`,
  DROP COLUMN IF EXISTS `references_json`,
  DROP COLUMN IF EXISTS `tools_declared_json`,
  DROP COLUMN IF EXISTS `safety_pledge_agreed_at`,
  DROP COLUMN IF EXISTS `resume_completed_at`;

-- 4. Reset categories and drop eligibility columns
UPDATE `categories` SET
  `permitted_scope` = NULL,
  `excluded_scope` = NULL,
  `required_credential_type` = NULL
WHERE `id` BETWEEN 1 AND 8;

ALTER TABLE `categories`
  DROP COLUMN IF EXISTS `eligibility_tier`,
  DROP COLUMN IF EXISTS `required_credential_type`,
  DROP COLUMN IF EXISTS `permitted_scope`,
  DROP COLUMN IF EXISTS `excluded_scope`;
