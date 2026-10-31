-- ============================================================
-- FixItPro — Consolidated Schema Synchronization Migration
-- Safe to run multiple times on any existing or new database.
-- ============================================================

-- Categories: suggested pricing ranges
ALTER TABLE `categories`
    ADD COLUMN IF NOT EXISTS `suggested_min_rate` DECIMAL(10,2) DEFAULT 0.00,
    ADD COLUMN IF NOT EXISTS `suggested_max_rate` DECIMAL(10,2) DEFAULT 0.00;

-- Worker Profiles: advance booking, coordinates, verification document
ALTER TABLE `worker_profiles`
    ADD COLUMN IF NOT EXISTS `id_document` VARCHAR(255) DEFAULT NULL AFTER `bio`,
    ADD COLUMN IF NOT EXISTS `service_radius_km` INT DEFAULT 10,
    ADD COLUMN IF NOT EXISTS `accepts_advance_booking` TINYINT(1) NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS `service_lat` DECIMAL(10,8) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `service_lng` DECIMAL(11,8) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `experience_years` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS `certifications` TEXT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `total_earnings` DECIMAL(12,2) DEFAULT 0.00;

-- Bookings: billing times, proof image, job photo, proposed time, status enum
ALTER TABLE `bookings`
    MODIFY COLUMN `status` ENUM('pending','accepted','arrived','in_progress','completed','cancelled','reschedule_requested','declined') NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS `started_at` DATETIME NULL AFTER `status`,
    ADD COLUMN IF NOT EXISTS `completed_at` DATETIME NULL AFTER `started_at`,
    ADD COLUMN IF NOT EXISTS `proof_image` VARCHAR(255) NULL AFTER `completed_at`,
    ADD COLUMN IF NOT EXISTS `job_photo` VARCHAR(255) NULL AFTER `proof_image`,
    ADD COLUMN IF NOT EXISTS `proposed_time` DATETIME NULL AFTER `scheduled_at`;

-- Notifications: deduplication key
ALTER TABLE `notifications`
    ADD COLUMN IF NOT EXISTS `dedupe_key` VARCHAR(190) NULL;

-- Tables: worker verifications, certifications, portfolio, status history, admin audit
CREATE TABLE IF NOT EXISTS `worker_verifications` (
    `id` INT PRIMARY KEY AUTO_INCREMENT,
    `worker_id` INT NOT NULL,
    `document_type` VARCHAR(50) NOT NULL,
    `file_path` VARCHAR(255) NOT NULL,
    `status` ENUM('pending','approved','rejected','archived') NOT NULL DEFAULT 'pending',
    `admin_notes` TEXT DEFAULT NULL,
    `reviewed_by` INT DEFAULT NULL,
    `reviewed_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`reviewed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_certifications` (
    `id` INT PRIMARY KEY AUTO_INCREMENT,
    `worker_id` INT NOT NULL,
    `category_id` INT DEFAULT NULL,
    `cert_name` VARCHAR(150) NOT NULL,
    `issuing_body` VARCHAR(150) DEFAULT NULL,
    `file_path` VARCHAR(255) NOT NULL,
    `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    `admin_notes` TEXT DEFAULT NULL,
    `reviewed_by` INT DEFAULT NULL,
    `reviewed_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`category_id`) REFERENCES `categories`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`reviewed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `portfolio_images` (
    `id` INT PRIMARY KEY AUTO_INCREMENT,
    `worker_id` INT NOT NULL,
    `file_path` VARCHAR(255) NOT NULL,
    `caption` VARCHAR(200) DEFAULT NULL,
    `status` ENUM('pending','approved','rejected','archived') NOT NULL DEFAULT 'pending',
    `admin_notes` TEXT DEFAULT NULL,
    `reviewed_by` INT DEFAULT NULL,
    `reviewed_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`reviewed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_status_history` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `booking_id` INT NOT NULL,
    `from_status` VARCHAR(40) DEFAULT NULL,
    `to_status` VARCHAR(40) NOT NULL,
    `changed_by` INT DEFAULT NULL,
    `actor_role` VARCHAR(20) NOT NULL,
    `reason` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_booking_history` (`booking_id`, `created_at`),
    FOREIGN KEY (`booking_id`) REFERENCES `bookings`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`changed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `admin_audit_log` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `admin_id` INT NOT NULL,
    `action` VARCHAR(80) NOT NULL,
    `target_type` VARCHAR(40) NOT NULL,
    `target_id` BIGINT UNSIGNED NOT NULL,
    `reason` TEXT DEFAULT NULL,
    `before_state` JSON DEFAULT NULL,
    `after_state` JSON DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_admin_audit_target` (`target_type`, `target_id`, `created_at`),
    INDEX `idx_admin_audit_admin` (`admin_id`, `created_at`),
    CONSTRAINT `fk_admin_audit_admin` FOREIGN KEY (`admin_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
