-- ============================================================
-- Migration: Complaints System Enhancements
-- Adds complaint_type, evidence_file, customer_reply, geofence, and outcome statuses
-- ============================================================

ALTER TABLE `complaints`
    ADD COLUMN IF NOT EXISTS `complaint_type` ENUM('ghosting', 'scam', 'other') NOT NULL DEFAULT 'other' AFTER `subject`,
    ADD COLUMN IF NOT EXISTS `evidence_file` VARCHAR(255) NULL AFTER `description`,
    ADD COLUMN IF NOT EXISTS `customer_reply` TEXT NULL AFTER `admin_notes`,
    ADD COLUMN IF NOT EXISTS `customer_replied_at` DATETIME NULL AFTER `customer_reply`,
    ADD COLUMN IF NOT EXISTS `arrival_geofence_verified` TINYINT(1) NOT NULL DEFAULT 0 AFTER `customer_replied_at`,
    ADD COLUMN IF NOT EXISTS `geofence_distance_m` DECIMAL(10,2) NULL AFTER `arrival_geofence_verified`,
    MODIFY COLUMN `status` ENUM('open', 'under_review', 'upheld', 'not_upheld', 'resolved', 'dismissed') NOT NULL DEFAULT 'open';

-- Ensure unique complaint per booking per complainant
ALTER TABLE `complaints`
    ADD UNIQUE KEY IF NOT EXISTS `uq_complaint_booking_complainant` (`booking_id`, `complainant_id`);
