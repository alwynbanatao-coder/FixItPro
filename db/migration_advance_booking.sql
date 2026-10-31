-- ============================================================
-- Migration: Advance Booking & Worker Visibility Separation
-- Applies to: skilledworkers database
-- Safe to run multiple times (uses IF NOT EXISTS / MODIFY)
-- Run against: mysql -u root -P 3307 skilledworkers < migration_advance_booking.sql
-- ============================================================

-- ── 1. worker_profiles — add advance booking preference ─────
ALTER TABLE `worker_profiles`
    ADD COLUMN IF NOT EXISTS `accepts_advance_booking` TINYINT(1) NOT NULL DEFAULT 1
        COMMENT '1 = worker accepts advance booking requests while offline';

-- ── 2. worker_profiles — saved service location (stable pin) ─
--      Distinct from lat/lng which are updated by live GPS.
--      Workers set this once from their profile; it is used as
--      the map pin when they are offline.
ALTER TABLE `worker_profiles`
    ADD COLUMN IF NOT EXISTS `service_lat` DECIMAL(10,8) NULL DEFAULT NULL
        COMMENT 'Worker-defined saved service location latitude';

ALTER TABLE `worker_profiles`
    ADD COLUMN IF NOT EXISTS `service_lng` DECIMAL(11,8) NULL DEFAULT NULL
        COMMENT 'Worker-defined saved service location longitude';

-- ── 3. worker_profiles — missing column used by DSS ─────────
--      experience_years was referenced in dss.php but may be absent.
ALTER TABLE `worker_profiles`
    ADD COLUMN IF NOT EXISTS `experience_years` TINYINT UNSIGNED NOT NULL DEFAULT 0;

--      certifications text block (used in dss.php result mapping)
ALTER TABLE `worker_profiles`
    ADD COLUMN IF NOT EXISTS `certifications` TEXT NULL DEFAULT NULL;

-- ── 4. bookings — fix ENUM to include all statuses used in code
--      MySQL requires re-listing ALL enum values when modifying.
--      We add: reschedule_requested, declined
ALTER TABLE `bookings`
    MODIFY COLUMN `status` ENUM(
        'pending',
        'accepted',
        'arrived',
        'in_progress',
        'completed',
        'cancelled',
        'reschedule_requested',
        'declined',
        'overdue'
    ) NOT NULL DEFAULT 'pending';

ALTER TABLE `bookings`
    ADD COLUMN IF NOT EXISTS `title` VARCHAR(200) NULL DEFAULT NULL
    COMMENT 'Legacy nullable field; new booking descriptions are stored in notes'
        AFTER `category_id`;

ALTER TABLE `bookings`
    ADD COLUMN IF NOT EXISTS `job_photo` VARCHAR(255) NULL DEFAULT NULL
        COMMENT 'Path to optional photo of the job uploaded by customer'
        AFTER `proof_image`;

ALTER TABLE `bookings`
    ADD COLUMN IF NOT EXISTS `proposed_time` DATETIME NULL DEFAULT NULL
        COMMENT 'Worker-proposed reschedule time, pending customer acceptance'
        AFTER `scheduled_at`;

-- ── 6. bookings — advance booking flag ───────────────────────
ALTER TABLE `bookings`
    ADD COLUMN IF NOT EXISTS `is_advance_booking` TINYINT(1) NOT NULL DEFAULT 0
        COMMENT '1 = booking was submitted while worker was offline (advance booking)'
        AFTER `status`;

-- ── 7. Backfill service_lat/service_lng from existing lat/lng ─
--      Workers who already have a saved GPS position get that
--      as their initial saved service location, so they appear
--      on the map immediately after migration.
UPDATE `worker_profiles`
SET
    `service_lat` = `lat`,
    `service_lng` = `lng`
WHERE
    `lat` IS NOT NULL
    AND `lng` IS NOT NULL
    AND `service_lat` IS NULL;

-- ── 8. Worker working hours and unavailable dates ────────────
CREATE TABLE IF NOT EXISTS `worker_schedule` (
    `worker_id` INT NOT NULL,
    `weekday` TINYINT UNSIGNED NOT NULL COMMENT '0=Sunday through 6=Saturday',
    `is_working` TINYINT(1) NOT NULL DEFAULT 1,
    `start_time` TIME NOT NULL DEFAULT '08:00:00',
    `end_time` TIME NOT NULL DEFAULT '18:00:00',
    PRIMARY KEY (`worker_id`, `weekday`),
    CONSTRAINT `fk_worker_schedule_profile` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_unavailable_dates` (
    `worker_id` INT NOT NULL,
    `unavailable_date` DATE NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`worker_id`, `unavailable_date`),
    CONSTRAINT `fk_worker_unavailable_profile` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `worker_schedule` (`worker_id`, `weekday`, `is_working`, `start_time`, `end_time`)
SELECT `id`, `weekday`, 1, '08:00:00', '18:00:00'
FROM `worker_profiles`
CROSS JOIN (
    SELECT 0 AS `weekday` UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL
    SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6
) AS `weekdays`;

-- ── 9. Confirm ───────────────────────────────────────────────
SELECT 'Migration advance_booking applied successfully.' AS result;
